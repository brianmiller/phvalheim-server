<?php
// #170. Real Hugin tools with an isolated world, editor and in-memory database.
$root = getenv('PHV_CONFIG_ROOT') ?: dirname(__DIR__);
$module = $root . '/container/nginx/www/includes/aimodconfig.php';
if (!is_file($module)) {
    fwrite(STDERR, "FAIL: missing includes/aimodconfig.php\n");
    exit(1);
}
require_once $module;

$checks = 0;
function check($ok, $message) {
    global $checks;
    if (!$ok) throw new RuntimeException($message);
    $checks++;
}

function setting($key, $type, $value, $extra = []) {
    return $extra + [
        'section' => 'General', 'key' => $key, 'type' => $type, 'description' => '',
        'file_value' => $value, 'value' => $value, 'range' => null, 'acceptable' => null,
        'origin' => null, 'overridden' => false, 'server_only' => 0, 'overridable' => 1, 'locked' => 0,
    ];
}

class ConfigFixture {
    public $world = ['id' => 7, 'name' => 'Meadow', 'mode' => 'running', 'vanilla' => 0];
    public $saved = '4';
    public $writes = [];
    public $deliverServer = true;
    public $persist = true;
    public $reads = 0;
    public $proposals = [];

    function prepare($sql) {
        return new ConfigStatement($this, $sql);
    }
}

class ConfigStatement {
    private $row = false;
    private $affected = 0;
    function __construct(private $db, private $sql) {}

    function execute($args) {
        $sql = $this->sql;
        $rows = &$this->db->proposals;
        if (str_contains($sql, 'FROM worlds WHERE name = ?')) {
            $this->row = $args[0] === 'Meadow' ? $this->db->world : false;
        } elseif (str_starts_with($sql, 'INSERT INTO ai_proposals')) {
            [$token, $action, $world, $params_json, $summary, $typed_name, $ttl] = $args;
            $rows[$token] = compact('token', 'action', 'world', 'params_json', 'summary', 'typed_name')
                + ['id' => $token, 'status' => 'pending', 'expires_at' => date('Y-m-d H:i:s', time() + $ttl)];
        } elseif (str_starts_with($sql, 'SELECT * FROM ai_proposals')) {
            $this->row = $rows[$args[0]] ?? false;
        } elseif (str_starts_with($sql, 'UPDATE ai_proposals')) {
            $id = end($args);
            if (str_contains($sql, "AND status='pending'") && $rows[$id]['status'] !== 'pending') return true;
            $rows[$id]['status'] = preg_match("/SET status='(\w+)'/", $sql, $m) ? $m[1] : $args[0];
            $this->affected = 1;
        } elseif (!preg_match('/^INSERT INTO (ai_usage|phv_events) /', $sql)) {
            throw new LogicException("Unexpected SQL: $sql");
        }
        return true;
    }

    function fetch($mode) {
        $row = $this->row;
        $this->row = false;
        return $row;
    }

    function rowCount() { return $this->affected; }
}

function modConfigExcludedFiles() {
    return ['BepInEx.cfg', 'ZeroBandwidth.CustomSeed.cfg', 'quick_connect_servers.cfg'];
}

function modConfigEditorPayload($db, $world) {
    $db->reads++;
    $file = [
        'file' => 'Orchard.cfg', 'mod_name' => 'Orchard', 'mod_id' => 23,
        'push_server' => $db->deliverServer, 'push_client' => true,
        'entries' => [
            setting('Count', 'Int32', '2', ['range' => ['1', '8'], 'value' => $db->saved, 'overridden' => true]),
            setting('Enabled', 'Boolean', 'false'),
            setting('Scale', 'Single', '1.5'),
            setting('Season', 'SeasonMode', 'Spring', ['acceptable' => ['Spring', 'Summer']]),
            setting('Rate', 'Byte', '1', ['acceptable' => ['1', '3']]),
            setting('Caption', 'String', 'private fixture text'),
            setting('Api_Key', 'Int32', '731'),
            setting('Access', 'Int32', '732', ['description' => 'Webhook token']),
            setting('Reserved', 'Int32', '733', ['locked' => 1]),
        ],
    ];
    return ['world' => $world, 'world_id' => 7, 'readable' => true, 'files' => [
        $file, ['file' => 'Old.cfg', 'remembered' => true] + $file,
        ['file' => 'Absent.cfg'] + $file, ['file' => 'BepInEx.cfg'] + $file,
    ]];
}

function modConfigPending($db, $world, $online) {
    return ['state' => 'pending', 'settings' => [
        ['file' => 'Orchard.cfg', 'section' => 'General', 'key' => 'Count', 'action' => 'changed'],
    ]];
}

function modConfigReachMap($db, $worldId) {
    return $worldId === 7 ? [23 => ['client' => true, 'config_client' => true, 'server' => $db->deliverServer]] : [];
}

function modConfigSaveOverrides($db, $world, $items) {
    $db->writes[] = [$world, $items];
    if ($db->persist) $db->saved = $items[0]['value'];
    return ['ok' => true, 'saved' => 1, 'refused' => [], 'tally' => ['server' => 1],
            'worldMode' => 'running', 'needsPush' => true];
}

function modConfigOverrides($db, $worldId) {
    return $worldId === 7 ? ["Orchard.cfg\x1fGeneral\x1fCount" => [
        'cvalue' => $db->saved, 'mod_id' => 23, 'server_only' => 0, 'overridable' => 1,
    ]] : [];
}

function tool($db, $name, $args) {
    return json_decode(aiRunTool($db, $name, $args), true, 512, JSON_THROW_ON_ERROR);
}

function propose($db, $args) {
    $writes = $db->writes;
    $result = tool($db, 'set_mod_config', $args);
    $cards = aiProposalsCollect();
    check($result['proposed'] === true && $result['done'] === false && count($cards) === 1
        && $db->writes === $writes, 'set_mod_config only proposes');
    $token = $cards[0]['token'];
    check($db->proposals[$token]['status'] === 'pending' && !str_contains(json_encode($result), $token),
        'pending confirmation stays outside the model reply');
    $summary = $cards[0]['summary'];
    check(str_contains($summary, 'Orchard.cfg') && str_contains($summary, '[General] Count')
        && str_contains($summary, $db->saved . ' → ' . $args['value']) && str_contains($summary, 'Shared'),
        'confirmation shows the exact setting, saved and proposed values, and delivery');
    return $token;
}

define('MODCONFIG_WORLDS_ROOT', __DIR__ . '/.hugin-config-' . bin2hex(random_bytes(8)));
$worldDir = MODCONFIG_WORLDS_ROOT . '/Meadow';
$config = $worldDir . '/game/BepInEx/config';
if (!mkdir($config, 0700, true)) throw new RuntimeException('Cannot create test world');
try {
    $db = new ConfigFixture();
    $readTools = array_column(aiToolDefinitions(false), 'name');
    $tools = array_column(aiToolDefinitions(true), 'parameters', 'name');
    check(in_array('list_mod_configs', $readTools, true) && in_array('read_mod_config', $readTools, true)
        && !in_array('set_mod_config', $readTools, true)
        && $tools['set_mod_config']['required'] === ['world', 'file', 'section', 'key', 'value'],
        'read tools are always available and the action requires one complete target');
    $world = ['world' => 'Meadow'];
    $target = $world + ['file' => 'Orchard.cfg', 'section' => 'General', 'key' => 'Count'];
    $change = $target + ['value' => '6'];
    file_put_contents("$config/Orchard.cfg", "[General]\nCount = 2\n");
    touch("$config/Old.cfg");
    touch("$config/BepInEx.cfg");

    $read = tool($db, 'read_mod_config', $target);
    check(($read['total'] ?? 0) === 1 && $read['entries'][0]['pending_restart'] === 'unknown',
        'running without a snapshot has unknown restart status');
    file_put_contents("$worldDir/.applied-configs", '{}');
    $list = tool($db, 'list_mod_configs', $world);
    check(array_column($list['entries'], 'key') === ['Count', 'Enabled', 'Scale', 'Season', 'Rate', 'Caption'],
        'only active unlocked non-sensitive settings are listed');
    $entries = array_column($list['entries'], null, 'key');
    check($entries['Caption']['redacted'] && !str_contains(json_encode($list), 'private fixture text'),
        'free text is redacted');
    check($entries['Season']['acceptable'] === ['Spring', 'Summer'] && $entries['Season']['effective'] === 'Spring',
        'declared choices are visible');
    check($entries['Enabled']['saved'] === null && $entries['Enabled']['effective'] === 'false'
        && $entries['Enabled']['pending_restart'] === 'none', 'unmodified setting uses disk');
    $entry = tool($db, 'read_mod_config', $target)['entries'][0];
    check($entry['disk'] === '2' && $entry['saved'] === '4' && $entry['effective'] === '4'
        && $entry['saved_differs_from_disk'] && $entry['pending_restart'] === 'changed', 'saved override pending restart');
    $filtered = tool($db, 'list_mod_configs', $world + ['query' => 'eAsOn']);
    check($filtered['total'] === 1 && $filtered['entries'] === [$entries['Season']], 'case-insensitive query');

    foreach ([['world' => '../Meadow'], ['file' => '../config/Orchard.cfg'], ['file' => 'BepInEx.cfg'],
              ['file' => 'Old.cfg'], ['key' => 'Api_Key'], ['key' => 'Access'], ['key' => 'Reserved']] as $bad) {
        check(isset(tool($db, 'read_mod_config', $bad + $target)['error'])
            && isset(aiModConfigPlan($db, $bad + $change)['error']), 'blocked read and plan for ' . current($bad));
    }
    $reads = $db->reads;
    symlink('Orchard.cfg', "$config/Link.cfg");
    check(isset(tool($db, 'list_mod_configs', $world)['error']) && $db->reads === $reads,
        'a linked cfg blocks directory parsing before the editor is called');
    unlink("$config/Link.cfg");

    foreach (['Enabled' => true, 'Scale' => 2.5, 'Season' => 'Summer', 'Rate' => 3, 'Count' => 8] as $key => $value) {
        $plan = aiModConfigPlan($db, compact('key', 'value') + $target);
        check(($plan['item']['value'] ?? null) === ($value === true ? 'true' : (string)$value), "valid $key");
    }
    foreach (['Enabled' => ['yes'], 'Scale' => ['1e99'], 'Season' => ['Winter'], 'Rate' => ['2'], 'Caption' => ['text'],
              'Count' => ['0', '9', '2.5', true, '4']] as $key => $invalid) {
        foreach ($invalid as $value) {
            $reply = aiActionRun($db, 'set_mod_config', compact('key', 'value') + $target);
            check(str_starts_with($reply, 'Cannot do that') && !$db->proposals, "reject $key = $value");
        }
    }

    $token = propose($db, $change);
    aiActionDismiss($db, $token);
    check($db->proposals[$token]['status'] === 'dismissed' && !aiActionApply($db, $token)['success']
        && !$db->writes, 'dismissed confirmation cannot save');

    $token = propose($db, $change);
    $db->saved = '5';
    $result = aiActionApply($db, $token);
    check(!$result['success'] && str_contains($result['error'], 'stale') && !$db->writes && $db->saved === '5',
        'changed effective value invalidates the fingerprint');

    $token = propose($db, $change);
    $db->deliverServer = false;
    $result = aiActionApply($db, $token);
    check(!$result['success'] && str_contains($result['error'], 'stale') && !$db->writes,
        'delivery changes invalidate an otherwise valid proposal');
    $db->deliverServer = true;

    $token = propose($db, $change);
    $result = aiActionApply($db, $token);
    $expected = ['file' => 'Orchard.cfg', 'section' => 'General', 'key' => 'Count', 'value' => '6',
                 'mod_id' => 23, 'server_only' => 0, 'overridable' => 1];
    check($result['success'] && $db->proposals[$token]['status'] === 'applied'
        && $db->writes === [['Meadow', [$expected]]], 'confirmed save preserves delivery and player preferences');
    $after = tool($db, 'read_mod_config', $target)['entries'][0];
    check($after['effective'] === '6' && $after['disk'] === '2' && $after['pending_restart'] === 'changed'
        && file_get_contents("$config/Orchard.cfg") === "[General]\nCount = 2\n",
        'verified saved override leaves disk unchanged');
    check(!aiActionApply($db, $token)['success'] && count($db->writes) === 1, 'confirmation is single-use');

    $db->persist = false;
    $token = propose($db, ['value' => '7'] + $target);
    $result = aiActionApply($db, $token);
    check(!$result['success'] && count($db->writes) === 2 && $db->saved === '6',
        'editor success without matching readback is a failed save');
} finally {
    if (is_link("$config/Link.cfg")) unlink("$config/Link.cfg");
    foreach (["$worldDir/.applied-configs", "$config/Orchard.cfg", "$config/Old.cfg", "$config/BepInEx.cfg"] as $file) {
        if (is_file($file)) unlink($file);
    }
    foreach ([$config, dirname($config), dirname($config, 2), $worldDir, MODCONFIG_WORLDS_ROOT] as $dir) rmdir($dir);
}
echo "$checks Hugin mod config assertions passed\n";
