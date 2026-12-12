<?php
require_once __DIR__ . '/aicontext.php';

function aiModConfigSensitive($text) {
    $flat = strtolower(preg_replace('/[^a-z0-9]/i', '', $text));
    return preg_match('/password|passwd|passphrase|passcode|pwd|secret|token|credential|auth|bearer|cookie|session'
        . '|(?:api|private|access|license|client|server|signing|encryption|master)key|webhook|discord|connectionstring'
        . '|steamid|playerid|email|ipaddress|hostname|serverip|endpoint|url|seed|adminlist|allowlist|banlist|whitelist/', $flat)
        || preg_match('/\b(?:pass|key|pin|ip|login|rcon|address|host|port|user|username)\b|(?:\d{1,3}\.){3}\d{1,3}|\d{15}|[a-f0-9]{24}/i', $text);
}

function aiModConfigLabel($text, $max = 128) {
    return is_string($text) && strlen($text) <= $max && $text === trim($text)
        && preg_match('/\A[A-Za-z0-9_ .,+()%-]*\z/', $text)
        && !aiModConfigSensitive($text);
}

function aiModConfigFileAllowed($file) {
    return aiModConfigLabel($file, 160) && preg_match('/\A[\w-].*\.cfg\z/', $file)
        && !str_contains($file, '..')
        && !in_array(strtolower($file), array_map('strtolower', modConfigExcludedFiles()), true);
}

// --parse-dir opens every .cfg, including links, before the editor returns a payload.
function aiModConfigFiles($world) {
    clearstatcache(true);
    $dir = MODCONFIG_WORLDS_ROOT . "/$world/game/BepInEx/config";
    if (realpath($dir) !== $dir || !is_dir($dir)) return null;

    $files = [];
    $bytes = 0;
    foreach (new DirectoryIterator($dir) as $item) {
        $name = $item->getFilename();
        if (!str_ends_with($name, '.cfg') || in_array($name, modConfigExcludedFiles(), true)) continue;
        if ($item->isLink() || !$item->isFile() || $item->getRealPath() !== $dir . '/' . $name
            || !$item->isReadable() || $item->getSize() > 1048576
            || ($bytes += $item->getSize()) > 8388608 || count($files) >= 512) return null;
        $files[$name] = [$item->getInode(), $item->getSize(), $item->getMTime(), $item->getCTime()];
    }
    ksort($files);
    return $files;
}

function aiModConfigList($pdo, $args) {
    return aiModConfigPage($pdo, $args, false);
}

function aiModConfigRead($pdo, $args) {
    return aiModConfigPage($pdo, $args, true);
}

function aiModConfigPage($pdo, $args, $read, $planning = false) {
    $allowed = $read ? ['world', 'file', 'section', 'key', 'query', 'offset', 'limit']
                     : ['world', 'query', 'offset', 'limit'];
    if (!is_array($args) || array_diff(array_keys($args), $allowed)
        || !is_string($args['world'] ?? null) || !preg_match('/\A[A-Za-z0-9_-]{1,190}\z/', $args['world'])
        || !aiModConfigLabel($args['query'] ?? '', 80)
        || !aiModConfigLabel($args['section'] ?? '') || !aiModConfigLabel($args['key'] ?? '')
        || (isset($args['key']) && $args['key'] === '') || in_array(null, $args, true)) {
        return ['error' => 'Use an exact world name and valid setting filters.'];
    }
    $world = $args['world'];
    $offset = $args['offset'] ?? 0;
    $limit = $args['limit'] ?? 10;
    $query = $args['query'] ?? '';
    if (!is_int($offset) || $offset < 0 || !is_int($limit) || $limit < 1 || $limit > 20) {
        return ['error' => 'Use a nonnegative integer offset and an integer limit from 1 to 20.'];
    }

    try {
        if (!function_exists('modConfigEditorPayload')) require_once __DIR__ . '/modconfigs.php';
        if ($read && !aiModConfigFileAllowed($args['file'] ?? null)) {
            return ['error' => 'Choose an accessible .cfg filename from the list.'];
        }
        $st = $pdo->prepare('SELECT id, name, mode, vanilla FROM worlds WHERE name = ?');
        $st->execute([$world]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['name'] !== $world || $st->fetch(PDO::FETCH_ASSOC) || !empty($row['vanilla'])) {
            return ['error' => 'An exact, known modded world is required.'];
        }

        $files = aiModConfigFiles($world);
        if ($files === null || ($read && !isset($files[$args['file']]))) {
            return ['error' => 'No safe, active config source is available for that request.'];
        }
        $payload = modConfigEditorPayload($pdo, $world);
        if (empty($payload['readable']) || $payload['world'] !== $world
            || $payload['world_id'] !== (int)$row['id'] || $files !== aiModConfigFiles($world)) {
            return ['error' => 'The active configs changed or could not be read.'];
        }

        $pending = ['state' => 'na', 'settings' => []];
        if (aiWorldIsRunning($row)) {
            $snapshot = MODCONFIG_WORLDS_ROOT . "/$world/.applied-configs";
            $pending = is_file($snapshot) && realpath($snapshot) === $snapshot && filesize($snapshot) <= 8388608
                ? modConfigPending($pdo, $world, true) : ['state' => 'unknown', 'settings' => []];
        }
        $waiting = [];
        foreach ($pending['settings'] as $change) {
            $waiting[$change['file']][$change['section']][$change['key']] = $change['action'];
        }

        $entries = [];
        $total = 0;
        $exactMatches = 0;
        foreach ($payload['files'] as $f) {
            $file = $f['file'];
            if (!empty($f['remembered']) || !isset($files[$file]) || !aiModConfigFileAllowed($file)
                || ($read && $file !== $args['file'])) continue;
            $mod = $f['mod_name'];
            if (!aiModConfigLabel($mod)) $mod = null;
            foreach ($f['entries'] as $e) {
                $section = $e['section'];
                $key = $e['key'];
                if ((isset($args['section']) && $args['section'] !== $section)
                    || (isset($args['key']) && $args['key'] !== $key)) continue;
                if (isset($args['section'], $args['key']) && ++$exactMatches > 1) {
                    return ['error' => 'This file contains a duplicate setting. Use the editor to investigate.'];
                }
                if (!aiModConfigLabel($section) || !aiModConfigLabel($key) || $key === ''
                    || !empty($e['locked']) || aiModConfigSensitive((string)$e['description'])
                    || stripos("$mod $file $section $key", $query) === false) continue;
                if ($total++ < $offset || count($entries) >= $limit) continue;

                $entry = compact('mod', 'file', 'section', 'key');
                $entry['mod_id'] = $f['mod_id'];
                $entry['pending_restart'] = $waiting[$file][$section][$key]
                    ?? (in_array($pending['state'], ['clean', 'pending'], true) ? 'none' : $pending['state']);
                $entry['overridden'] = (bool)$e['overridden'];
                $entry['saved_differs_from_disk'] = $e['overridden'] && $e['value'] !== $e['file_value'];
                $entry['server_only'] = (bool)$e['server_only'];
                $entry['overridable'] = (bool)$e['overridable'];
                $entry['server_delivery'] = !empty($f['push_server']);
                $entry['client_delivery'] = !empty($f['push_client']) && !$e['server_only'];
                $entry += aiModConfigValues($e);
                if ($planning) {
                    $entry['world_id'] = $payload['world_id'];
                    $entry['revision'] = $files[$file];
                    $entry['origin'] = $e['origin'];
                }
                $entries[] = $entry;
            }
        }
        if ($read && !$total) return ['error' => 'No accessible active setting matches this request.'];
        return compact('world', 'entries', 'total', 'offset') + [
            'next_offset' => $offset + count($entries) < $total ? $offset + count($entries) : null,
            'note' => 'Effective means saved override or disk value. Restart status compares saved overrides with the last server start. Runtime values are not inspected.',
        ];
    } catch (Throwable $e) {
        return ['error' => 'Could not verify the active mod configs.'];
    }
}

// Only typed scalars and short, declared choices may cross the model boundary.
function aiModConfigScalar($type, $value) {
    if (!is_string($value) || strlen($value) > 48) return false;
    if ($type === 'boolean') return in_array(strtolower($value), ['true', 'false'], true);

    $bounds = [
        'byte' => [0, 255], 'sbyte' => [-128, 127], 'int16' => [-32768, 32767],
        'uint16' => [0, 65535], 'int32' => [-2147483648, 2147483647],
        'uint32' => [0, 4294967295], 'int64' => [PHP_INT_MIN, PHP_INT_MAX],
        'uint64' => [0, PHP_INT_MAX],
    ];
    if (isset($bounds[$type])) {
        $n = filter_var($value, FILTER_VALIDATE_INT);
        return $n !== false && (string)$n === $value && $n >= $bounds[$type][0] && $n <= $bounds[$type][1];
    }
    if (in_array($type, ['single', 'double'], true)) {
        if (!preg_match('/\A[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,3})?\z/', $value)) return false;
        $n = (float)$value;
        if ($type === 'single') $n = unpack('f', pack('f', $n))[1];
        return is_finite($n) && ($n != 0 || !preg_match('/[1-9]/', preg_split('/[eE]/', $value)[0]));
    }
    return false;
}

function aiModConfigValidValue($spec, $value) {
    if (!is_string($value) || strlen($value) > 48 || aiModConfigSensitive($value)) return false;
    $type = strtolower($spec['type']);
    if ($spec['acceptable'] !== null && !in_array($value, $spec['acceptable'], true)) return false;
    if ($spec['range'] !== null) {
        [$min, $max] = $spec['range'];
        if ($value < $min || $value > $max) return false;
    }
    return aiModConfigScalar($type, $value) || ($spec['acceptable'] !== null && $spec['enum']);
}

function aiModConfigValues($e) {
    $hidden = ['redacted' => true];
    $type = $e['type'];
    if (!aiModConfigLabel($type, 48) || !preg_match('/\A[A-Za-z_]\w*\z/', $type)) return $hidden;
    $choices = $e['acceptable'];
    $range = $e['range'];
    $kind = strtolower($type);
    $enum = !in_array($kind, ['boolean', 'byte', 'sbyte', 'int16', 'uint16', 'int32', 'uint32',
                            'int64', 'uint64', 'single', 'double', 'decimal'], true);
    if ($choices !== null) {
        if (!is_array($choices) || !array_is_list($choices) || !$choices || count($choices) > 16) return $hidden;
        foreach ($choices as $choice) {
            if (!aiModConfigLabel($choice, 32) || ($enum
                ? !preg_match('/\A[A-Za-z][A-Za-z _-]{0,23}\z/', $choice)
                : !aiModConfigScalar($kind, $choice))) return $hidden;
        }
        if (count(array_unique($choices)) !== count($choices)) return $hidden;
    }
    if ($range !== null && (!is_array($range) || !array_is_list($range) || count($range) !== 2
        || $kind === 'boolean' || !aiModConfigScalar($kind, $range[0])
        || !aiModConfigScalar($kind, $range[1]) || $range[0] > $range[1]
        || aiModConfigSensitive($range[0]) || aiModConfigSensitive($range[1]))) return $hidden;

    $spec = ['type' => $type, 'acceptable' => $choices, 'range' => $range, 'enum' => $enum];
    if (!aiModConfigValidValue($spec, $e['value']) || !aiModConfigValidValue($spec, $e['file_value'])) {
        return $hidden;
    }
    return $spec + ['effective' => $e['value'], 'saved' => $e['overridden'] ? $e['value'] : null,
                    'disk' => $e['file_value']];
}

// The editor attributes the file to its current owner. An older override can still
// belong to a different mod, and saving would silently reassign that row.
function aiModConfigOverrideMatches($pdo, $worldId, $setting, $expected) {
    $id = implode("\x1f", [$setting['file'], $setting['section'], $setting['key']]);
    $saved = modConfigOverrides($pdo, $worldId)[$id] ?? null;
    if ($expected === null) return $saved === null;
    return $saved && empty($saved['locked']) && $saved['cvalue'] === $expected
        && (int)$saved['mod_id'] === $setting['mod_id']
        && (int)$saved['server_only'] === (int)$setting['server_only']
        && (int)$saved['overridable'] === (int)$setting['overridable'];
}

// Keep input (including its fingerprint) intact when replaying a stored confirmation.
function aiModConfigPlan($pdo, $args) {
    $required = ['world', 'file', 'section', 'key', 'value'];
    if (!is_array($args) || array_diff($required, array_keys($args))
        || array_diff(array_keys($args), [...$required, 'fingerprint'])
        || (array_key_exists('fingerprint', $args) && !is_string($args['fingerprint']))) {
        return ['error' => 'Specify one world, file, section, key and value.'];
    }
    $target = array_diff_key($args, ['value' => true, 'fingerprint' => true]);
    $page = aiModConfigPage($pdo, $target, true, true);
    if (isset($page['error'])) return $page;
    $entry = $page['entries'][0];
    if ($page['total'] !== 1 || !empty($entry['redacted']) || !$entry['mod_id'] || !$entry['mod']) {
        return ['error' => 'Choose one unambiguous, supported setting with a known mod.'];
    }

    $value = $args['value'];
    $boolean = strtolower($entry['type']) === 'boolean';
    if (is_bool($value) && $boolean) $value = $value ? 'true' : 'false';
    if (is_int($value)) $value = (string)$value;
    if (is_float($value) && in_array(strtolower($entry['type']), ['single', 'double'], true)) {
        $value = json_encode($value);
    }
    if (!aiModConfigValidValue($entry, $value)) {
        return ['error' => 'The value must match the setting type, range and declared choices.'];
    }
    $before = $entry['effective'];
    if ($value === $before || ($boolean && strcasecmp($before, $value) === 0)
        || (!$entry['enum'] && !$boolean && $value == $before)) {
        return ['error' => 'The setting already has that value.'];
    }

    try {
        $reach = modConfigReachMap($pdo, $entry['world_id'])[$entry['mod_id']] ?? null;
        if (!$reach) return ['error' => 'The mod is no longer selected for this world.'];

        if (!aiModConfigOverrideMatches($pdo, $entry['world_id'], $entry, $entry['saved'])) {
            return ['error' => 'The saved setting or its owner no longer matches the editor. Check Mod Configs.'];
        }

        // Saving a shared value with Config Client off would turn it on for the entire mod.
        $private = $entry['overridden'] ? $entry['server_only'] : !$reach['config_client'];
        if (!$private && !$reach['config_client']) {
            return ['error' => 'Saving this shared setting would enable Config Client for the whole mod. Use the editor.'];
        }
        $players = !$private && $reach['client'];
        if (!$players && !$reach['server']) {
            return ['error' => 'Delivery is disabled for this setting. Check the mod in the editor.'];
        }
        $overridable = $entry['overridden'] && $entry['overridable'];
        $scope = $private ? 'Server only.' : 'Shared.';
        if ($players) $scope .= $overridable ? ' Keeps existing player choices.' : ' Overrides player choices.';
        if ($reach['server']) $scope .= ' Takes effect on the next world start.';
        if ($players) $scope .= ' Apply to players separately.';

        $fingerprint = hash('sha256', json_encode([$page['world'], $entry, $reach, $value], JSON_THROW_ON_ERROR));
        if (isset($args['fingerprint']) && !hash_equals($fingerprint, $args['fingerprint'])) {
            return ['error' => 'This proposal is stale. Read the setting and propose the change again.'];
        }

        $world = $page['world'];
        $summary = "$world / {$entry['mod']} / {$entry['file']} [{$entry['section']}] {$entry['key']} "
                 . "$before → $value. $scope";
        $input = $target + compact('value', 'fingerprint');
        $item = [
            'file' => $entry['file'], 'section' => $entry['section'], 'key' => $entry['key'],
            'value' => $value, 'mod_id' => $entry['mod_id'],
            'server_only' => (int)$private, 'overridable' => (int)$overridable,
        ];
        return compact('world', 'summary', 'fingerprint', 'input', 'item') + ['world_id' => $entry['world_id']];
    } catch (Throwable $e) {
        return ['error' => 'Could not verify delivery for this setting.'];
    }
}

// Called only after the proposal has been confirmed and claimed by aiActionApply().
function aiModConfigApply($pdo, $plan) {
    if (!is_array($plan) || !is_array($plan['input'] ?? null) || !is_string($plan['fingerprint'] ?? null)
        || ($plan['input']['fingerprint'] ?? null) !== $plan['fingerprint']) {
        return ['success' => false, 'error' => 'Missing or invalid mod setting proposal.'];
    }
    $fresh = aiModConfigPlan($pdo, $plan['input']);
    if (isset($fresh['error'])) return ['success' => false, 'error' => $fresh['error']];

    $item = $fresh['item'];
    $failed = ['success' => false, 'error' => 'Could not verify the saved override. Check Mod Configs before retrying.'];
    try {
        $result = modConfigSaveOverrides($pdo, $fresh['world'], [$item]);
        if (empty($result['ok']) || !empty($result['refused']) || ($result['saved'] ?? 0) !== 1) {
            return ['success' => false, 'error' => 'The editor did not accept this override.'];
        }
        if (!aiModConfigOverrideMatches($pdo, $fresh['world_id'], $item, $item['value'])) return $failed;

        $message = 'Saved one override.';
        if (!empty($result['tally']['server'])) {
            $message .= aiWorldIsRunning(['mode' => $result['worldMode']])
                ? ' Restart the world to load it on the server.' : ' The server loads it at the next world start.';
        }
        if (!empty($result['needsPush'])) {
            $message .= ' Use Apply to players to refresh client settings for their next launch.';
        }
        return ['success' => true, 'message' => $message, 'saved' => 1,
                'needsPush' => (bool)$result['needsPush'], 'serverChange' => !empty($result['tally']['server'])];
    } catch (Throwable $e) {
        return $failed;
    }
}
