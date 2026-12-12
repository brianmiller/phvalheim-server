<?php
/**
 * Admin Dashboard API
 * Provides JSON endpoints for AJAX-powered admin interface
 *
 * NOTE: This is separate from /public/api.php which serves phvalheim-client
 */

include '/opt/stateless/nginx/www/includes/config_env_puller.php';
include '/opt/stateless/nginx/www/includes/phvalheim-frontend-config.php';
include '../includes/db_sets.php';
include '../includes/db_gets.php';
# Owns the permittedlist/adminlist/bannedlist files. Absolute path to match db_sets.php's
# include of bosses.php -- a relative include here would redeclare its functions fatally.
require_once '/opt/stateless/nginx/www/includes/accesslists.php';
# The 2.43 multi-source catalogue (mods / mod_versions / world_mods). Absolute +
# require_once for the same reason as accesslists.php above.
require_once '/opt/stateless/nginx/www/includes/modcatalog.php';
# The 2.45 AI Helper: provider registry + live model discovery + the read-only tool
# surface. Absolute + require_once for the same reason as the two includes above.
require_once '/opt/stateless/nginx/www/includes/aiproviders.php';
require_once '/opt/stateless/nginx/www/includes/aicontext.php';
# The 2.55 mod config editor (mod_config_overrides). Absolute + require_once for the same
# reason as the three includes above; it requires modcatalog.php itself for worldIdByName().
require_once '/opt/stateless/nginx/www/includes/modconfigs.php';
# 2.56 server health: one list of checks for the dashboard. health.php reads (and refreshes) the
# client release cache, which lives in git.php.
require_once '/opt/stateless/nginx/www/includes/git.php';
require_once '/opt/stateless/nginx/www/includes/health.php';
require_once '/opt/stateless/nginx/www/includes/events.php';

header('Content-Type: application/json');

$action = $_GET['action'] ?? '';

switch($action) {
    case 'getRemoteNetwork':
        header('Cache-Control: no-store');
        require_once __DIR__ . '/../includes/remote_network.php';
        try { echo json_encode(phvRemoteNetwork($pdo)); }
        catch (Throwable $e) { http_response_code(503); echo json_encode(['success'=>false,'error'=>'Network settings are unavailable. Retry in a moment.']); }
        break;

    case 'getWorlds':
        getWorldsJson($pdo);
        break;

    case 'getSystemStats':
        getSystemStatsJson($pdo);
        break;

    case 'getServerHealth':
        $health = phvServerHealth($pdo, ['clientRepo' => $phValheimClientGitRepo]);
        $health['success'] = true;
        echo json_encode($health);
        break;

    // ---- The event log (2.56) ----
    case 'getEvents':
        echo json_encode(['success' => true, 'events' => phvEvents($pdo, [
            'world' => $_GET['world'] ?? '', 'source' => $_GET['source'] ?? '', 'min_level' => $_GET['min_level'] ?? '',
            'op_id' => $_GET['op_id'] ?? '', 'since_id' => $_GET['since_id'] ?? 0, 'before_id' => $_GET['before_id'] ?? 0,
            'q' => $_GET['q'] ?? '', 'limit' => $_GET['limit'] ?? 200,
        ])]);
        break;

    case 'getOperations':
        echo json_encode(['success' => true, 'operations' => phvOperations($pdo, $_GET['world'] ?? null, $_GET['limit'] ?? 20)]);
        break;

    case 'getOperation':
        $op = phvOperation($pdo, $_GET['op_id'] ?? '');
        echo json_encode($op ? ['success' => true, 'operation' => $op] : ['success' => false, 'error' => 'No such operation']);
        break;

    case 'getEventsSummary':
        echo json_encode(['success' => true] + phvEventsSummary($pdo));
        break;

    case 'startModSync':
        // Force a catalogue sync now (2.56: was a ?manual_mod_sync= GET on index.php that
        // redirected, so every click reloaded the dashboard). Detached, as before: the panel's
        // 2-second poll shows the run; this call only launches it.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { echo json_encode(['success' => false, 'error' => 'POST required']); break; }
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $syncSource = (string)($input['source'] ?? '');
        if (!in_array($syncSource, ['all', 'thunderstore', 'hexium'], true)) { echo json_encode(['success' => false, 'error' => 'Unknown catalogue']); break; }
        // The log is appended to only when this user may: a root-owned modSync.log (every
        // install before 2.56 has one) made the shell fail on the redirect and the sync never
        // ran, with nothing to say so. The run's own lines are in the database either way.
        $syncLog = '/opt/stateful/logs/modSync.log';
        $syncOut = (is_writable($syncLog) || (!file_exists($syncLog) && is_writable(dirname($syncLog)))) ? escapeshellarg($syncLog) : '/dev/null';
        exec("/opt/stateless/engine/tools/modSync.py --source " . escapeshellarg($syncSource)
            . " --trigger manual --force >> $syncOut 2>&1 &");
        phvEvent($pdo, 'notice', "Manual sync of the " . ($syncSource === 'all' ? 'mod catalogues' : "$syncSource catalogue") . " requested");
        echo json_encode(['success' => true, 'source' => $syncSource]);
        break;

    case 'ackEvents':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            // world (optional): the world log view acks only that world's events (2.58).
            phvEventsAck($pdo, (int)($input['id'] ?? 0), isset($input['world']) ? (string)$input['world'] : null);
            echo json_encode(['success' => true] + phvEventsSummary($pdo));
        } else {
            echo json_encode(['success' => false, 'error' => 'POST required']);
        }
        break;

    case 'getLogFiles':
        echo json_encode(['success' => true, 'files' => phvLogFiles()]);
        break;

    // The world log view: PhValheim's events for the world, the Valheim log (this boot by
    // default), or both merged by time. 'since_id' lets the follow mode fetch only new events.
    case 'getWorldTimeline':
        $world = (string)($_GET['world'] ?? '');
        $mode = $_GET['mode'] ?? 'both';
        $thisBoot = ($_GET['boot'] ?? '1') !== '0';
        if ($world === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $world)) { echo json_encode(['success' => false, 'error' => 'World name required']); break; }
        $events = $mode === 'valheim' ? [] : phvEvents($pdo, ['world' => $world, 'limit' => 500, 'since_id' => $_GET['since_id'] ?? 0]);
        $maxBytes = max(20000, min(4000000, (int)($_GET['max_bytes'] ?? 2000000)));
        $vl = $mode === 'activity' ? ['lines' => [], 'size' => 0, 'from_offset' => 0, 'truncated' => false, 'exists' => false] : phvValheimLog($pdo, $world, $thisBoot, $maxBytes);
        echo json_encode([
            'success' => true, 'world' => $world, 'mode' => $mode, 'this_boot' => $thisBoot,
            'timeline' => phvMergeTimeline($events, $vl['lines']),
            'valheim' => ['size' => $vl['size'], 'from_offset' => $vl['from_offset'], 'truncated' => $vl['truncated'], 'exists' => $vl['exists']],
            // Always, whichever tab asked: the Valheim tab used to get [] here, and the viewer
            // rendered that as "No operations recorded for this world yet" -- for a world whose
            // operations were one click away on the next tab.
            'operations' => phvOperations($pdo, $world, 10),
            'max_event_id' => $events ? end($events)['id'] : 0,
        ]);
        break;

    case 'getWorldMods':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldModsJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'getSyncStatus':
        getSyncStatusJson($pdo);
        break;

    case 'getWorldSettings':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldSettingsJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'getWorldStats':
        getWorldStatsJson($pdo);
        break;

    case 'getWorldHealth':
        getWorldHealthJson($pdo);
        break;

    case 'getCitizens':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getCitizensJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'saveCitizens':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $citizens = $input['citizens'] ?? '';
            $isPublic = isset($input['public']) ? (int)$input['public'] : 0;
            if ($world) {
                saveCitizensJson($pdo, $world, $citizens, $isPublic);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getAdmins':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getAdminsJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'saveAdmins':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $admins = $input['admins'] ?? '';
            if ($world) {
                saveAdminsJson($pdo, $world, $admins);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getBanned':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getBannedJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'saveBanned':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $banned = $input['banned'] ?? '';
            if ($world) {
                saveBannedJson($pdo, $world, $banned);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getWorldOptions':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldOptionsJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'saveWorldOptions':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            if ($world) {
                saveWorldOptionsJson($pdo, $world, $input);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'fetchSteamID':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $vanityURL = $input['vanityURL'] ?? '';
            if ($vanityURL) {
                fetchSteamIDJson($vanityURL);
            } else {
                echo json_encode(['error' => 'Vanity URL required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getWorldModUUIDs':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldModUUIDsJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'getWorldModsWithNames':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldModsWithNamesJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'getAllWorlds':
        getAllWorldsJson($pdo);
        break;

    case 'getWorldFolderContents':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldFolderContentsJson($world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'cloneWorldFolders':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $sourceWorld = $input['sourceWorld'] ?? '';
            $targetWorld = $input['targetWorld'] ?? '';
            $cloneConfigs = isset($input['cloneConfigs']) ? (bool)$input['cloneConfigs'] : false;
            $clonePlugins = isset($input['clonePlugins']) ? (bool)$input['clonePlugins'] : false;
            if ($sourceWorld && $targetWorld) {
                cloneWorldFoldersJson($sourceWorld, $targetWorld, $cloneConfigs, $clonePlugins);
            } else {
                echo json_encode(['error' => 'Source and target world names required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getAllModsWithDeps':
        getAllModsWithDepsJson($pdo);
        break;

    case 'getWorldModSelection':
        $world = $_GET['world'] ?? '';
        if ($world) {
            getWorldModSelectionJson($pdo, $world);
        } else {
            echo json_encode(['error' => 'World name required']);
        }
        break;

    case 'saveWorldMods':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $mods = $input['mods'] ?? [];
            $cloneSource = $input['cloneSourceWorld'] ?? '';
            $cloneConfigs = isset($input['cloneConfigs']) ? (bool)$input['cloneConfigs'] : false;
            $clonePlugins = isset($input['clonePlugins']) ? (bool)$input['clonePlugins'] : false;
            $modSources = isset($input['modSources']) && is_array($input['modSources'])
                ? $input['modSources'] : null;
            if ($world) {
                saveWorldModsJson($pdo, $world, $mods, $cloneSource, $cloneConfigs,
                                  $clonePlugins, $modSources);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'getModVersions':
        $modId = (int)($_GET['modId'] ?? 0);
        if ($modId > 0) {
            getModVersionsJson($pdo, $modId);
        } else {
            echo json_encode(['success' => false, 'error' => 'modId required']);
        }
        break;

    case 'getModSyncLog':
        $logSource = $_GET['source'] ?? '';
        if (!array_key_exists($logSource, catalogSources($pdo))) {
            echo json_encode(['success' => false, 'error' => 'unknown source']);
            break;
        }
        echo json_encode(array_merge(
            ['success' => true, 'source' => $logSource],
            modSyncLog(
                $pdo,
                $logSource,
                (int)($_GET['afterId'] ?? 0),
                ($_GET['detail'] ?? '1') !== '0',
                isset($_GET['runId']) && $_GET['runId'] !== '' ? (int)$_GET['runId'] : null
            )
        ));
        break;

    case 'getModSyncStatus':
        require_once __DIR__ . '/../includes/vibes_summary.php';
        echo json_encode([
            'success' => true,
            'sources' => array_values(catalogSources($pdo)),
            'stats'   => catalogStats($pdo),
            'runs'    => modSyncStatus($pdo),
            'vibes'   => phvVibesLibrarySummary($pdo),
            'cache'   => modCacheStats()
        ]);
        break;

    case 'createWorld':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $seed = $input['seed'] ?? '';
            $mods = $input['mods'] ?? [];
            $cloneSource = $input['cloneSourceWorld'] ?? '';
            $cloneConfigs = isset($input['cloneConfigs']) ? (bool)$input['cloneConfigs'] : false;
            $clonePlugins = isset($input['clonePlugins']) ? (bool)$input['clonePlugins'] : false;
            $vanillaOptions = [
                'vanilla'   => isset($input['vanilla'])   ? (int)$input['vanilla']   : 0,
                'password'  => $input['password'] ?? '',
                'crossplay' => isset($input['crossplay']) ? (int)$input['crossplay'] : 0,
                'listed'    => isset($input['listed'])    ? (int)$input['listed']    : 0
            ];
            # The CITIZENS access flag, not Valheim's -public browser argument ('listed').
            # Absent means RESTRICTED: an older client, a script, or a replayed request must
            # never be able to create an open world by simply omitting the field.
            $accessOpen   = isset($input['accessOpen']) ? (int)$input['accessOpen'] : 0;
            $accessFirstId = trim((string)($input['accessFirstId'] ?? ''));

            # Validated HERE and not only in the browser. The form checks this too, for a fast
            # message, but the endpoint is reachable directly -- and a restricted world with an
            # empty list is precisely the state Valheim reads as "anyone may join".
            if (!$accessOpen) {
                if ($accessFirstId === '') {
                    echo json_encode(['error' => 'A restricted world needs at least one player ID. An empty access list lets everyone in rather than nobody.']);
                    break;
                }
                # Validated with canonicalAccessId() rather than a bare-digits regex, so this
                # accepts exactly what the Access tab accepts -- the V_ form the player page
                # now shows, a bare SteamID64, or a console prefix. A digits-only check here
                # would have rejected the very string the form's own example tells you to use.
                $canonicalFirstId = canonicalAccessId($accessFirstId);
                if ($canonicalFirstId === null) {
                    echo json_encode(['error' => "Not a valid player ID: $accessFirstId. Use the V_ form (V_76561197960287930) or a bare 17-digit SteamID64."]);
                    break;
                }
                # Store the canonical form, matching what partitionSteamIds() stores.
                $accessFirstId = $canonicalFirstId;
            }
            $modSources = isset($input['modSources']) && is_array($input['modSources'])
                ? $input['modSources'] : null;
            if ($world) {
                createWorldJson($pdo, $world, $seed, $mods, $cloneSource, $cloneConfigs, $clonePlugins, $vanillaOptions, $accessOpen, $accessFirstId, $modSources);
            } else {
                echo json_encode(['error' => 'World name required']);
            }
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    // --- AI Helper (2.45) ---------------------------------------------------------
    // Streaming chat lives in aiStream.php, not here: this file sets a JSON content
    // type for every action and a stream needs text/event-stream plus incremental
    // flushing.
    case 'getAiProviders':
        getAiProvidersJson($pdo, (int)($_GET['refresh'] ?? 0));
        break;

    case 'saveAiProvider':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            aiSaveProviderJson($pdo, json_decode(file_get_contents('php://input'), true) ?: []);
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'deleteAiProvider':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            aiDeleteProviderJson($pdo, $input['id'] ?? 0);
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'setDefaultAiProvider':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            echo json_encode(aiProviderSetDefault($pdo, $input['id'] ?? 0));
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    case 'testAiProvider':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            aiTestProviderJson($pdo, json_decode(file_get_contents('php://input'), true) ?: []);
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    // Discovery ONLY, for an unsaved draft. The wizard asks the operator to choose a model
    // before it runs the chat round trip, so it needs the catalogue one step earlier than
    // testAiProvider can supply it.
    case 'discoverAiModels':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            aiDiscoverModelsJson($pdo, json_decode(file_get_contents('php://input'), true) ?: []);
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    // No provider needed — this is the deterministic scan.
    case 'aiDiagnostics':
        aiDiagnosticsJson($pdo, $_GET['world'] ?? '');
        break;

    case 'aiHistory':
        header('Cache-Control: no-store');
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            aiHistoryJson();
        } else {
            echo json_encode(['success' => false, 'error' => 'GET required']);
        }
        break;

    case 'aiHelper':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            aiHelperJson($pdo, json_decode(file_get_contents('php://input'), true) ?: []);
        } else {
            echo json_encode(['error' => 'POST method required']);
        }
        break;

    // "What can Hugin do for me?" -- answered from the catalogue, not by the model.
    // No provider, no key, no tokens, and it still works when the operator's endpoint
    // cannot do tool calling at all.
    case 'aiCapabilities':
        require_once __DIR__ . '/../includes/aiactions.php';
        echo json_encode(['success' => true, 'markdown' => aiCapabilityCard($pdo)]);
        break;

    // Confirm or dismiss one of Hugin's proposed changes.
    //
    // The body carries a TOKEN and nothing else that decides what runs. The parameters
    // were validated and stored server-side when the proposal was written, so a crafted
    // request cannot substitute a different world or a different action -- the worst it
    // can do is confirm a change the operator can already see on screen.
    case 'applyAiProposal':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            require_once __DIR__ . '/../includes/aiactions.php';
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            echo json_encode(aiActionApply($pdo, $input['token'] ?? '', $input['typed'] ?? ''));
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissAiProposal':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            require_once __DIR__ . '/../includes/aiactions.php';
            $input = json_decode(file_get_contents('php://input'), true) ?: [];
            echo json_encode(aiActionDismiss($pdo, $input['token'] ?? ''));
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'worldAction':
        $world = $_GET['world'] ?? '';
        $cmd = $_GET['cmd'] ?? '';
        if ($world && in_array($cmd, ['start', 'stop', 'update', 'delete'])) {
            switch ($cmd) {
                case 'start':  startWorld($pdo, $world); break;
                case 'stop':   stopWorld($pdo, $world); break;
                case 'update': updateWorld($pdo, $world); break;
                case 'delete': deleteWorld($pdo, $world); break;
            }
            echo json_encode(['success' => true, 'world' => $world, 'action' => $cmd]);
        } else {
            echo json_encode(['success' => false, 'error' => 'World name and valid cmd (start/stop/update/delete) required']);
        }
        break;

    case 'getServerSettings':
        getServerSettingsJson($pdo);
        break;

    case 'saveServerSettings':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            if ($input) {
                phvEvent($pdo, 'notice', 'Server settings saved (' . implode(', ', array_slice(array_keys($input), 0, 12)) . (count($input) > 12 ? ', ...' : '') . ')');
                saveServerSettingsJson($pdo, $input);
            } else {
                echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'completeSetup':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            if ($input) {
                completeSetupJson($pdo, $input);
            } else {
                echo json_encode(['success' => false, 'error' => 'Invalid JSON input']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissHuginNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare("UPDATE settings SET huginNoticeShown = 1");
            echo json_encode(['success' => (bool)$stmt->execute()]);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissConnectNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare("UPDATE settings SET connectNoticeShown = 1");
            echo json_encode(['success' => (bool)$stmt->execute()]);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    // 2 = dismissed, NOT 0. The state is a tri-state (0 not triggered, 1 pending, 2 dismissed)
    // and writing 0 here would put it back to "not triggered" -- so the next world update would
    // promote it to pending again and the operator would meet this dialog once per world.
    case 'dismissClientUpdateNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare("UPDATE settings SET clientUpdateNoticeState = 2");
            echo json_encode(['success' => (bool)$stmt->execute()]);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissAiOllamaNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            dismissAiOllamaNoticeJson($pdo);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissMigrationNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            dismissMigrationNoticeJson($pdo);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissWhatsNew':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            dismissWhatsNewJson($pdo, $phvalheimVersion);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissAccessIdNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            dismissAccessIdNoticeJson($pdo);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'dismissAccessSwitchNotice':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            dismissAccessSwitchNoticeJson($pdo);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'getBackupDiskStats':
        $mounted = isBackupPathMounted();
        $info = getBackupDiskInfo();
        $count = getTotalBackupCount($pdo);
        $totalSize = getTotalBackupSize($pdo);
        echo json_encode([
            'success' => true,
            'mounted' => $mounted,
            'total' => $info['total'],
            'used' => $info['used'],
            'free' => $info['free'],
            'perc' => $info['perc'],
            'backupCount' => $count,
            'backupTotalSize' => $totalSize,
        ]);
        break;

    case 'getVolumeStats':
        $volumes = getVolumeStats();
        $backupCount = getTotalBackupCount($pdo);
        $backupTotalSize = getTotalBackupSize($pdo);
        $orphanedCount = getOrphanedBackupCount($pdo);
        echo json_encode([
            'success' => true,
            'volumes' => $volumes,
            'backupCount' => $backupCount,
            'backupTotalSize' => $backupTotalSize,
            'backupMounted' => isBackupPathMounted(),
            'orphanedCount' => $orphanedCount,
        ]);
        break;

    case 'getBackupPreflight':
        $world = $_GET['world'] ?? '';
        if ($world) {
            $mounted = isBackupPathMounted();
            $worldSize = getWorldDirSize($world);
            $freeBytes = getBackupDiskFreeBytes();
            $worldMode = getWorldMode($pdo, $world);
            $transitional = isWorldTransitional($worldMode);
            echo json_encode([
                'success' => true,
                'mounted' => $mounted,
                'worldSize' => $worldSize,
                'freeBytes' => $freeBytes,
                'worldMode' => $worldMode,
                'transitional' => $transitional,
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => 'World name required']);
        }
        break;

    case 'getWorldBackups':
        $world = $_GET['world'] ?? '';
        if ($world) {
            $backups = getWorldBackups($pdo, $world);
            echo json_encode(['success' => true, 'backups' => $backups]);
        } else {
            echo json_encode(['success' => false, 'error' => 'World name required']);
        }
        break;

    case 'createManualBackup':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            echo json_encode(startManualBackupJob($input['world'] ?? '', $input['compression'] ?? ''));
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'restoreBackup':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            echo json_encode(startRestoreBackupJob((int)($input['backupId'] ?? 0)));
        } else {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'getJobProgress':
        $jobId = preg_replace('/[^a-f0-9]/', '', $_GET['jobId'] ?? '');
        $offset = max(0, (int)($_GET['offset'] ?? 0));
        if (!$jobId) {
            echo json_encode(['error' => 'Job ID required']);
            break;
        }
        $progressFile = "/tmp/phv_job_{$jobId}.log";
        $doneFile = "/tmp/phv_job_{$jobId}.done";
        if (!file_exists($progressFile)) {
            echo json_encode(['error' => 'Job not found']);
            break;
        }
        // Read new lines from the progress file starting at offset
        $lines = [];
        $fp = fopen($progressFile, 'r');
        if ($fp) {
            fseek($fp, $offset);
            while (($line = fgets($fp)) !== false) {
                $trimmed = trim($line);
                if ($trimmed !== '') $lines[] = $trimmed;
            }
            $newOffset = ftell($fp);
            fclose($fp);
        } else {
            $newOffset = $offset;
        }
        $done = file_exists($doneFile);
        $exitCode = $done ? (int)trim(file_get_contents($doneFile)) : null;
        $result = ['lines' => $lines, 'offset' => $newOffset, 'done' => $done];
        if ($done) {
            $result['exitCode'] = $exitCode;
            // Clean up temp files
            @unlink($progressFile);
            @unlink($doneFile);
        }
        echo json_encode($result);
        break;

    case 'deleteBackup':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $backupId = (int)($input['backupId'] ?? 0);
            if ($backupId > 0) {
                $backup = getBackupById($pdo, $backupId);
                if ($backup) {
                    if (!empty($backup['file_path']) && file_exists($backup['file_path'])) {
                        unlink($backup['file_path']);
                    }
                    deleteBackupRecord($pdo, $backupId);
                    echo json_encode(['success' => true, 'message' => 'Backup deleted']);
                } else {
                    echo json_encode(['success' => false, 'error' => 'Backup not found']);
                }
            } else {
                echo json_encode(['success' => false, 'error' => 'Valid backup ID required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'deleteBackups':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $backupIds = $input['backupIds'] ?? [];
            if (!empty($backupIds) && is_array($backupIds)) {
                $deleted = 0;
                foreach ($backupIds as $bid) {
                    $bid = (int)$bid;
                    if ($bid <= 0) continue;
                    $backup = getBackupById($pdo, $bid);
                    if ($backup) {
                        if (!empty($backup['file_path']) && file_exists($backup['file_path'])) {
                            unlink($backup['file_path']);
                        }
                        deleteBackupRecord($pdo, $bid);
                        $deleted++;
                    }
                }
                echo json_encode(['success' => true, 'deleted' => $deleted]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Backup IDs array required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'downloadBackup':
        $backupId = (int)($_GET['backupId'] ?? 0);
        if ($backupId > 0) {
            $backup = getBackupById($pdo, $backupId);
            if ($backup && !empty($backup['file_path']) && file_exists($backup['file_path'])) {
                $filePath = $backup['file_path'];
                $fileName = basename($filePath);
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . $fileName . '"');
                header('Content-Length: ' . filesize($filePath));
                header('Cache-Control: no-cache, must-revalidate');
                readfile($filePath);
                exit;
            } else {
                echo json_encode(['success' => false, 'error' => 'Backup file not found']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'Valid backup ID required']);
        }
        break;

    case 'getWorldBackupSettings':
        $world = $_GET['world'] ?? '';
        if ($world) {
            $settings = getWorldBackupSettings($pdo, $world);
            if ($settings) {
                echo json_encode(['success' => true, 'settings' => $settings]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World not found']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'World name required']);
        }
        break;

    case 'saveWorldBackupSettings':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $settings = $input['settings'] ?? [];
            if ($world && !empty($settings)) {
                $result = saveWorldBackupSettings($pdo, $world, $settings);
                echo json_encode(['success' => $result ? true : false]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World name and settings required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'getWorldAutoUpdateSettings':
        $world = $_GET['world'] ?? '';
        if ($world) {
            $settings = getWorldAutoUpdateSettings($pdo, $world);
            if ($settings) {
                echo json_encode([
                    'success'  => true,
                    'settings' => $settings,
                    'mods'     => getWorldModPinState($pdo, $world),
                ]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World not found']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'World name required']);
        }
        break;

    case 'saveWorldAutoUpdateSettings':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            $settings = $input['settings'] ?? [];
            if ($world && !empty($settings)) {
                $result = saveWorldAutoUpdateSettings($pdo, $world, $settings);
                echo json_encode(['success' => $result ? true : false]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World name and settings required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'checkForUpdates':
        // Started DETACHED, not run inline.
        //
        // A cold check takes about 31 seconds, essentially all of it steamcmd starting up
        // and logging into Steam -- measured, and app_info_update accounts for none of it.
        // Running that inside the request meant half a minute of a dead button, and on a
        // slower host it would outlive the php-fpm timeout and look like a failure.
        //
        // The checker marks the world 'checking' before the slow part, so the UI polls
        // getWorldAutoUpdateSettings and shows real progress instead of guessing.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            if ($world) {
                $safe = escapeshellarg($world);

                // Mark it here as well as in the checker. The process takes a moment to
                // start, and without this the first poll can land before it has marked
                // anything and conclude the check already finished.
                $stmt = $pdo->prepare("UPDATE worlds SET update_check_state='checking' WHERE name = ?");
                $stmt->execute([$world]);

                // --refresh-build when the operator asked: pressing Check Now twice because
                // you doubt the answer should actually re-ask Steam, not hand back the same
                // cached number faster.
                $flag = !empty($input['refresh']) ? ' --refresh-build' : '';
                exec("setsid nohup /opt/stateless/engine/tools/updateChecker.py --world $safe$flag >> /opt/stateful/logs/phvalheim.log 2>&1 &");

                echo json_encode(['success' => true, 'started' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World name required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'updateWorldNow':
        // The operator has decided, so this skips the idle and window gates -- but NOT the
        // backup. Backgrounded because the game download can run for minutes and the
        // request would otherwise time out mid-update, leaving the world stopped with
        // nothing watching it.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            if ($world) {
                $safe = escapeshellarg($world);
                exec("setsid nohup /opt/stateless/engine/tools/updateApplier $safe now >> /opt/stateful/logs/phvalheim.log 2>&1 &");
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'World name required']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'getConfigMigrationReport':
        // What the 2.55 import did and which originals are safe to remove. Read-only.
        echo json_encode(modConfigMigrationReport($pdo));
        break;

    case 'deleteConfigMigrationBackups':
        // POST only, and it deletes files. The operator chooses which, in the review modal --
        // nothing here deletes on its own, because three parked files on a real server held
        // settings the database had lost and rm is not reversible.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['error' => 'POST method required']);
            break;
        }
        $in = json_decode(file_get_contents('php://input'), true);
        $world = $in['world'] ?? '';
        $files = $in['files'] ?? [];
        if (!$world) { echo json_encode(['error' => 'World name required']); break; }
        echo json_encode(modConfigDeleteMigrationBackups($pdo, $world, $files));
        break;

    case 'importConfigMigrationFile':
        // POST only -- it writes override rows. The repair for "the database does not have
        // these settings", which the review used to report with no way to act on it.
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['error' => 'POST method required']);
            break;
        }
        $in = json_decode(file_get_contents('php://input'), true);
        $world = $in['world'] ?? '';
        $file  = $in['file'] ?? '';
        if (!$world || !$file) { echo json_encode(['error' => 'World and file required']); break; }
        echo json_encode(modConfigImportParkedFile($pdo, $world, $file));
        break;

    case 'getWorldConfigMods':
        // One row per mod for the Configs picker. Read-only, GET is fine.
        // modconfigs.php is already required at the top of this file -- a second require_once
        // here is a no-op at runtime but tripped the v55m marker, which counts the includes.
        $world = $_GET['world'] ?? '';
        if (!$world) {
            echo json_encode(['error' => 'World name required']);
            break;
        }
        echo json_encode(modConfigModSummary($pdo, $world));
        break;

    case 'repackageWorldNow':
        // Rebuild the client payload so players receive saved config changes (2.55).
        //
        // This only sets worlds.mode; the engine's main loop picks it up within 2 seconds.
        // No backgrounded helper, unlike updateWorldNow above -- there is no game download
        // to outlive the request, and the engine already owns world state transitions.
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $input = json_decode(file_get_contents('php://input'), true);
            $world = $input['world'] ?? '';
            if (!$world) {
                echo json_encode(['success' => false, 'error' => 'World name required']);
                break;
            }
            if (repackageWorld($pdo, $world)) {
                echo json_encode(['success' => true]);
            } else {
                // repackageWorld()'s whitelist refused. Report what the operator can act on
                // instead of "failed": the overwhelmingly likely cause is that the world is
                // mid-update, and the fix is to wait rather than to click again.
                echo json_encode([
                    'success' => false,
                    'error'   => 'Could not start a repackage. The world must be a modded world and must be idle (running or stopped) -- if it is updating, wait for that to finish and try again.'
                ]);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'reconcileBackups':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $output = trim(shell_exec('/opt/stateless/engine/tools/worldBackupReconcile --json 2>&1'));
            $result = json_decode($output, true);
            if ($result && isset($result['success'])) {
                echo json_encode($result);
            } else {
                echo json_encode(['success' => false, 'error' => 'Reconcile failed', 'raw' => $output]);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'purgeOrphanedBackups':
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $purged = purgeOrphanedBackups($pdo);
            echo json_encode(['success' => true, 'purged' => $purged]);
        } else {
            echo json_encode(['success' => false, 'error' => 'POST method required']);
        }
        break;

    case 'getOrphanedBackupCount':
        $count = getOrphanedBackupCount($pdo);
        echo json_encode(['success' => true, 'count' => $count]);
        break;

    // --- 2.55: the mod config editor ------------------------------------------------
    //
    // The write endpoints are POST-only. A config change restarts-to-apply and is stored per
    // key, so a GET that mutated would be replayable from a browser history entry or a
    // prefetch -- and the thing it would silently re-apply is a value the operator may have
    // deliberately reset since.
    case 'getModConfigs':
        $world = $_GET['world'] ?? '';
        if ($world === '') {
            echo json_encode(['error' => 'World name required']);
        } else {
            echo json_encode(modConfigEditorPayload($pdo, $world));
        }
        break;

    case 'getModConfigSummary':
        $world = $_GET['world'] ?? '';
        if ($world === '') {
            echo json_encode(['error' => 'World name required']);
        } else {
            echo json_encode(['success' => true, 'counts' => modConfigSummary($pdo, $world)]);
        }
        break;

    case 'saveModConfigs':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['ok' => false, 'error' => 'POST method required']);
            break;
        }
        $body  = json_decode(file_get_contents('php://input'), true);
        $world = $body['world'] ?? '';
        if ($world === '') {
            echo json_encode(['ok' => false, 'error' => 'World name required']);
        } else {
            echo json_encode(modConfigSaveOverrides($pdo, $world, $body['items'] ?? null));
        }
        break;

    case 'resetModConfigFile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['ok' => false, 'error' => 'POST method required']);
            break;
        }
        $body  = json_decode(file_get_contents('php://input'), true);
        $world = $body['world'] ?? '';
        $file  = $body['file'] ?? '';
        if ($world === '' || $file === '') {
            echo json_encode(['ok' => false, 'error' => 'World name and config file required']);
        } else {
            echo json_encode(modConfigResetFile($pdo, $world, $file));
        }
        break;

    case 'matchModConfigFile':
    case 'unmatchModConfigFile':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['ok' => false, 'error' => 'POST method required']);
            break;
        }
        $body  = json_decode(file_get_contents('php://input'), true);
        $world = $body['world'] ?? '';
        $file  = $body['file'] ?? '';
        if ($world === '' || $file === '') {
            echo json_encode(['ok' => false, 'error' => 'World name and config file required']);
        } elseif ($action === 'matchModConfigFile') {
            if (!isset($body['mod_id']) || !is_numeric($body['mod_id'])) {
                echo json_encode(['ok' => false, 'error' => 'Choose a mod to match this file to']);
            } else {
                echo json_encode(modConfigMatchFile($pdo, $world, $file, (int)$body['mod_id']));
            }
        } else {
            echo json_encode(modConfigUnmatchFile($pdo, $world, $file));
        }
        break;

    case 'importClientConfigShape':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['ok'=>false,'error'=>'POST method required']);
            break;
        }
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        echo json_encode(modConfigImportClientShape($pdo, $body['world'] ?? '', (int)($body['mod_id'] ?? 0),
            $body['file'] ?? '', $body['text'] ?? ''));
        break;

    case 'diffPastedModConfig':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['ok' => false, 'error' => 'POST method required']);
            break;
        }
        $body  = json_decode(file_get_contents('php://input'), true);
        $world = $body['world'] ?? '';
        $file  = $body['file'] ?? '';
        if ($world === '' || $file === '') {
            echo json_encode(['ok' => false, 'error' => 'World name and config file required']);
        } else {
            echo json_encode(modConfigDiffPasted($pdo, $world, $file, $body['text'] ?? ''));
        }
        break;

    default:
        // Preserve original behavior for backwards compatibility
        echo "true";
}

/**
 * Returns all worlds with their current status
 */
function getWorldsJson($pdo) {
    global $gameDNS, $phvalheimHost;

    // HTTP(S) detector
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == "https") {
        $httpScheme = "https";
    } else {
        $httpScheme = "http";
    }

    // Must stay in step with getWorldsData() in admin/index.php: the page renders the table
    // once from that, then this endpoint redraws it every 5 seconds. A column present in
    // only one of them shows up on load and disappears on the first poll.
    $stmt = $pdo->query("SELECT status, mode, name, port, external_endpoint, seed, autostart, beta, date_updated, IFNULL(vanilla,0) AS vanilla, password, IFNULL(player_count,0) AS player_count, player_count_at, IFNULL(player_count_source,'none') AS player_count_source, IFNULL(update_available_game,0) AS update_available_game, IFNULL(update_available_mods,0) AS update_available_mods, IFNULL(update_state,'idle') AS update_state, update_phase, IFNULL(update_mods_list,'') AS update_mods_list FROM worlds ORDER BY name");
    $worlds = [];

    foreach ($stmt as $row) {
        // Built by phvBuildLaunchString() in db_gets.php, shared with the dashboard's PHP
        // render and the public card, so the string the poll hands back cannot drift from
        // the one the page loaded with.
        $vanilla = (int)$row['vanilla'];
        // The REAL password for any world as of 2.53, exactly as index.php:123 and
        // getLaunchString() in db_gets.php send it. This was the THIRD caller, and it was
        // the one left behind: the dashboard's PHP render was fixed, the public card was
        // fixed, and this 5-second poll went on shipping "hammertime" -- so the Launch link
        // was correct on page load and silently wrong from the first refresh onwards. The
        // Companion pre-fills whatever arrives here, Valheim rejects the handshake with no
        // prompt shown, and the player gets "wrong password" on a world they are a citizen
        // of. Reported against 2.53 by an operator the day it shipped.
        $password = $row['password'] ?: "";
        list($lsCrossplay, $lsJoinCode) =
            phvLaunchCrossplayFields($pdo, $row['name'], $row['mode'] === 'running');
        $launchString = phvBuildLaunchString($row['name'], $password, $gameDNS, $row['port'],
                                             $phvalheimHost, $httpScheme, $vanilla,
                                             $lsCrossplay, $lsJoinCode, phvWorldOverlay($pdo, $row['name'])['disabled']);

        // Shared with the dashboard's PHP render and the public card, so a crossplay world
        // gets a join code rather than a +connect that can never reach a PlayFab server.
        //
        // Both branches are shared functions as of 2.53. The modded branch used to be an
        // inline literal that ignored crossplay entirely -- correct while crossplay was
        // vanilla-only, and silently wrong the moment it was not.
        $isRunning = ($row['mode'] === 'running');
        $joinInfo = $vanilla
            ? getVanillaJoinInfo($pdo, $row['name'], $gameDNS, $row['port'], $isRunning)
            : getModdedJoinInfo($pdo, $row['name'], $launchString, $isRunning);

        $worlds[] = [
            'name' => $row['name'],
            'status' => $row['status'],
            'mode' => $row['mode'],
            'port' => $row['port'],
            'endpoint' => $row['external_endpoint'],
            'seed' => $row['seed'],
            'autostart' => (int)$row['autostart'],
            'beta' => (int)$row['beta'],
            'vanilla' => $vanilla,
            'player_count' => (int)$row['player_count'],
            'player_count_at' => $row['player_count_at'],
            'player_count_source' => $row['player_count_source'],
            'update_available_game' => (int)$row['update_available_game'],
            'update_available_mods' => (int)$row['update_available_mods'],
            'update_state' => $row['update_state'],
            'update_mods_list' => (string)($row['update_mods_list'] ?? ''),
            'update_phase' => $row['update_phase'],
            'modCount' => getTotalModCountOfWorld($pdo, $row['name']),
            'launchString' => $launchString,
            // MUST stay in step with getWorldsData() in index.php: the dashboard renders
            // Launch from PHP on load and then re-renders it from this payload on every
            // poll. If only one of them knows about vanilla worlds, the button is correct
            // on load and wrong a few seconds later. Both now call getVanillaJoinInfo().
            'launchHref' => $joinInfo['href'],
            'launchPlayfab' => $joinInfo['playfab'],
            'launchJoinCode' => $joinInfo['joinCode'],
            // Same contract note as launchHref above: the dashboard renders this badge from PHP
            // on load and from this payload on every poll. Saving an option has to light it
            // within a poll, and restarting the world has to clear it.
            //
            // MUST stay identical to index.php's version of this line, mod settings included.
            // The page renders the badge server-side on load and from this payload every five
            // seconds after; a merge in one place and not the other is a badge that appears on
            // load and vanishes on the first poll -- which is precisely how 2.53's hammertime
            // bug presented.
            'restartPending' => array_merge(
                worldRestartPending($pdo, $row['name'], $isRunning),
                modConfigPendingLabels($pdo, $row['name'], $isRunning)),
            'dateUpdated' => $row['date_updated']
        ];
    }

    echo json_encode([
        'success' => true,
        'worlds' => $worlds,
        'events' => phvEventsSummary($pdo),   // 2.56: unseen warnings/errors + open operations, for the pulses
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}

/**
 * Returns system resource statistics
 */
function getSystemStatsJson($pdo) {
    // Get memory percentage (used/total * 100)
    $memUsedRaw = trim(exec("free | grep Mem: | tr -s ' ' | cut -d ' ' -f3"));
    $memTotalRaw = trim(exec("free | grep Mem: | tr -s ' ' | cut -d ' ' -f2"));
    $memPercent = ($memTotalRaw > 0) ? round(($memUsedRaw / $memTotalRaw) * 100, 1) : 0;

    // Get CPU utilization directly using mpstat for real-time data
    $cpuIdle = trim(exec("mpstat 1 1 2>/dev/null | tail -1 | awk '{print \$NF}'"));
    if (is_numeric($cpuIdle)) {
        $cpuPercent = round(100 - (float)$cpuIdle, 1);
    } else {
        // Fallback to /proc/stat calculation
        $stat1 = file_get_contents('/proc/stat');
        usleep(100000); // 100ms
        $stat2 = file_get_contents('/proc/stat');

        preg_match('/^cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $stat1, $m1);
        preg_match('/^cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $stat2, $m2);

        if ($m1 && $m2) {
            $idle1 = $m1[4];
            $idle2 = $m2[4];
            $total1 = $m1[1] + $m1[2] + $m1[3] + $m1[4];
            $total2 = $m2[1] + $m2[2] + $m2[3] + $m2[4];
            $idleDiff = $idle2 - $idle1;
            $totalDiff = $total2 - $total1;
            $cpuPercent = ($totalDiff > 0) ? round((1 - $idleDiff / $totalDiff) * 100, 1) : 0;
        } else {
            $cpuPercent = 0;
        }
    }

    $cpuUtilization = $cpuPercent . '%';

    echo json_encode([
        'success' => true,
        'memory' => [
            'total' => getTotalMemory(),
            'used' => getUsedMemory(),
            'free' => getFreeMemory(),
            'percent' => $memPercent
        ],
        'disk' => [
            'total' => getTotalDisk('/opt/stateful'),
            'used' => getUsedDisk('/opt/stateful'),
            'free' => getFreeDisk('/opt/stateful'),
            'percent' => getUsedDiskPerc('/opt/stateful')
        ],
        'cpu' => [
            'model' => getCpuModel($pdo),
            'utilization' => $cpuUtilization,
            'percent' => $cpuPercent
        ],
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}

/**
 * Returns mods list for a specific world
 */
function getWorldModsJson($pdo, $world) {
    $modsJson = getModViewerJsonForWorld($pdo, $world);
    $mods = json_decode($modsJson, true) ?? [];

    // Filter out placeholder entries
    $mods = array_filter($mods, function($mod) {
        return isset($mod['uuid']) && $mod['uuid'] !== 'placeholder' && !empty($mod['uuid']);
    });

    // Sort by name
    usort($mods, fn($a, $b) => strcasecmp($a['name'], $b['name']));

    echo json_encode([
        'success' => true,
        'world' => $world,
        'mods' => array_values($mods),
        'count' => count($mods)
    ]);
}

/**
 * Returns settings for a specific world
 */
function getWorldSettingsJson($pdo, $world) {
    // Get autostart, endpoint, and port
    $stmt = $pdo->prepare("SELECT autostart, external_endpoint, port FROM worlds WHERE name = ?");
    $stmt->execute([$world]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $autostart = (int)($row['autostart'] ?? 0);
    $endpoint = $row['external_endpoint'] ?? '';
    $port = $row['port'] ?? '';

    echo json_encode([
        'success' => true,
        'world' => $world,
        'seed' => getSeed($pdo, $world),
        'md5' => getMd5($pdo, $world),
        'endpoint' => $endpoint,
        'port' => $port,
        'dateDeployed' => getDateDeployed($pdo, $world),
        'dateUpdated' => getDateUpdated($pdo, $world),
        'hideSeed' => GetHideSeed($pdo, $world),
        'autostart' => $autostart
    ]);
}

/**
 * Returns sync and maintenance status
 */
/**
 * Sync and maintenance status for the non-catalogue jobs.
 *
 * The `thunderstore` block is gone: it read systemstats columns the pre-2.43 bash sync
 * wrote, which nothing updates any more, so it reported a frozen timestamp and a permanent
 * "idle" forever. Catalogue state comes from `getModSyncStatus` (mod_sync_runs) instead.
 */
function getSyncStatusJson($pdo) {
    echo json_encode([
        'success' => true,
        'worldBackup' => [
            'time' => getLastWorldBackupExecTime($pdo),
            'status' => getLastWorldBackupExecStatus($pdo)
        ],
        'logRotate' => [
            'time' => getLastLogRotateExecTime($pdo),
            'status' => getLastLogRotateExecStatus($pdo)
        ],
        'utilization' => [
            'time' => getLastUtilizationMonitorExecTime($pdo),
            'status' => getLastUtilizationMonitorExecStatus($pdo)
        ],
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}
/**
 * Returns resource stats for each running world
 */
function getWorldStatsJson($pdo) {
    $stmt = $pdo->query("SELECT name, mode FROM worlds WHERE mode = 'running' ORDER BY name");
    $stats = [];

    foreach ($stmt as $row) {
        $worldName = $row['name'];

        // Get the PID of the valheim_server process for this world
        $pid = trim(exec("pgrep -f 'valheim_server.*-world $worldName' 2>/dev/null | head -1"));

        if (!empty($pid) && is_numeric($pid)) {
            // Calculate real-time CPU usage using /proc/[pid]/stat
            // Read process stat twice with a small interval
            $stat1 = @file_get_contents("/proc/$pid/stat");
            $cpuInfo1 = @file_get_contents('/proc/stat');
            usleep(100000); // 100ms
            $stat2 = @file_get_contents("/proc/$pid/stat");
            $cpuInfo2 = @file_get_contents('/proc/stat');

            $cpu = 0;
            if ($stat1 && $stat2 && $cpuInfo1 && $cpuInfo2) {
                // Parse process CPU times (utime + stime)
                $parts1 = explode(' ', $stat1);
                $parts2 = explode(' ', $stat2);
                if (count($parts1) > 14 && count($parts2) > 14) {
                    $procTime1 = (int)$parts1[13] + (int)$parts1[14]; // utime + stime
                    $procTime2 = (int)$parts2[13] + (int)$parts2[14];

                    // Parse total CPU time
                    preg_match('/^cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $cpuInfo1, $m1);
                    preg_match('/^cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $cpuInfo2, $m2);

                    if ($m1 && $m2) {
                        $total1 = array_sum(array_slice($m1, 1));
                        $total2 = array_sum(array_slice($m2, 1));
                        $totalDiff = $total2 - $total1;
                        $procDiff = $procTime2 - $procTime1;

                        if ($totalDiff > 0) {
                            // Get number of CPU cores for accurate percentage
                            $numCores = (int)trim(exec("nproc 2>/dev/null")) ?: 1;
                            $cpu = round(($procDiff / $totalDiff) * 100 * $numCores, 1);
                            // Cap at 100%
                            $cpu = min($cpu, 100);
                        }
                    }
                }
            }

            // Get memory percentage and RSS
            $memOutput = trim(exec("ps -p $pid -o %mem,rss --no-headers 2>/dev/null"));
            $memParts = preg_split('/\s+/', trim($memOutput));
            $mem = isset($memParts[0]) ? round((float)$memParts[0], 1) : 0;
            $rss = isset($memParts[1]) && is_numeric($memParts[1]) ? round((int)$memParts[1] / 1024) : 0;

            $stats[] = [
                'name' => $worldName,
                'cpu' => $cpu,
                'mem' => $mem,
                'memFormatted' => $rss . 'M'
            ];
        } else {
            // World is marked as running but no process found
            $stats[] = [
                'name' => $worldName,
                'cpu' => 0,
                'mem' => 0,
                'memFormatted' => '—'
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'stats' => $stats,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}

/**
 * Returns tick health data from PhValheim.TickMonitor plugin
 */
function getWorldHealthJson($pdo) {
    $stmt = $pdo->query("SELECT name FROM worlds WHERE mode = 'running' ORDER BY name");
    $results = [];

    foreach ($stmt as $row) {
        $worldName = $row['name'];
        $path = "/opt/stateful/games/valheim/worlds/$worldName/game/BepInEx/data/PhValheim.TickMonitor/tick_stats.json";

        // Only return data if file exists and is fresh (< 30 seconds old)
        if (file_exists($path) && (time() - filemtime($path)) < 30) {
            $data = json_decode(file_get_contents($path), true);
            if ($data) {
                $results[$worldName] = $data;
            }
        }
    }

    echo json_encode([
        'success' => true,
        'health' => $results,
        'timestamp' => date('Y-m-d H:i:s')
    ]);
}

/**
 * Returns citizens list for a specific world
 */
function getCitizensJson($pdo, $world) {
    $citizensStr = getCitizens($pdo, $world);
    $isPublic = getPublic($pdo, $world);

    echo json_encode([
        'success' => true,
        'world' => $world,
        'citizens' => $citizensStr ?: '',
        'public' => (int)$isPublic
    ]);
}

/**
 * Save citizens for a specific world
 *
 * A public world writes an EMPTY permittedlist, which is Valheim's "everyone may join".
 * The citizens are still stored, so turning public back off restores the previous list.
 */
function saveCitizensJson($pdo, $world, $citizens, $isPublic) {
    $citizens = normaliseIdList($citizens);

    list($valid, $rejected) = partitionSteamIds($citizens);
    if (!empty($rejected)) {
        echo json_encode([
            'success' => false,
            'error'   => 'Not a valid player ID: ' . implode(', ', $rejected) . '. Use the V_ form (V_76561197960287930) or a bare 17-digit SteamID64, which is upgraded automatically.'
        ]);
        return;
    }
    $citizens = implode(' ', $valid);

    # An ENFORCED but EMPTY list is not a restriction -- it is an open server wearing a lock.
    # Valheim only applies permittedlist.txt when it has entries, so writing an empty one lets
    # anyone in while the Access tab reads "Use Access List: on". Observed on production: a
    # world with public=0 and no citizens, which a player joined without being on any list.
    #
    # Refused rather than silently corrected: the two sane intents ("let anyone in" and "let
    # these people in") are both one click away, and guessing which one was meant is how a
    # server ends up open when its owner believed otherwise.
    #
    # A placeholder entry was briefly written at render time to make this state fail closed,
    # which made the wording below temporarily false. That placeholder was dropped, so an
    # enforced-but-empty list is once again genuinely OPEN and the original wording is correct.
    # This is a SECURITY guard, not a lockout one -- with nothing else standing between an
    # empty list and an open server, it must not be relaxed to a confirmation.
    if (!$isPublic && $citizens === '') {
        echo json_encode([
            'success' => false,
            'error'   => 'The access list is empty, so it would let everyone in rather than nobody. Add at least one player ID, or switch "Use Access List" off to open the world deliberately.'
        ]);
        return;
    }

    setCitizens($pdo, $world, $citizens);
    setPublic($pdo, $world, $isPublic);

    $result = writeAccessList($world, 'citizens', $isPublic ? '' : $citizens);
    if (!$result['ok']) {
        echo json_encode([
            'success' => false,
            'error'   => 'Saved to the database, but permittedlist.txt could not be written: ' . $result['error']
        ]);
        return;
    }

    # Valheim re-reads these files while running -- verified on a live server, where a player
    # rejected at 18:39 was admitted at 18:41 with no restart in between. No restart prompt.
    echo json_encode([
        'success' => true,
        'message' => 'Citizens saved.'
    ]);
}

/**
 * Returns the admin list for a specific world
 */
function getAdminsJson($pdo, $world) {
    $adminsStr = getAdmins($pdo, $world);

    echo json_encode([
        'success' => true,
        'admins'  => $adminsStr ?: ''
    ]);
}

/**
 * Save the admin list for a specific world.
 *
 * Mirrors saveCitizensJson(), but writes adminlist.txt instead of permittedlist.txt.
 * Valheim reads adminlist.txt at world start, so changes need a world restart.
 */
function saveAdminsJson($pdo, $world, $admins) {
    saveAccessListJson($pdo, $world, 'admins', $admins);
}

/**
 * Returns the banned list for a specific world
 */
function getBannedJson($pdo, $world) {
    $bannedStr = getBanned($pdo, $world);

    echo json_encode([
        'success' => true,
        'banned'  => $bannedStr ?: ''
    ]);
}

/**
 * Save the banned list for a specific world
 */
function saveBannedJson($pdo, $world, $banned) {
    saveAccessListJson($pdo, $world, 'banned', $banned);
}

/**
 * Shared save path for the admin and banned lists.
 *
 * Citizens keeps its own function only because it also carries the `public` toggle.
 *
 * SteamID64 only. Anything else in these files is silently ignored by Valheim, which
 * from the operator's side looks exactly like "I added them and it did nothing".
 */
function saveAccessListJson($pdo, $world, $kind, $raw) {
    global $PHVALHEIM_ACCESS_LISTS;
    $label = $PHVALHEIM_ACCESS_LISTS[$kind]['label'];
    $file  = $PHVALHEIM_ACCESS_LISTS[$kind]['file'];

    list($valid, $rejected) = partitionSteamIds(normaliseIdList($raw));
    if (!empty($rejected)) {
        echo json_encode([
            'success' => false,
            'error'   => 'Not a valid player ID: ' . implode(', ', $rejected) . '. Use the V_ form (V_76561197960287930) or a bare 17-digit SteamID64, which is upgraded automatically.'
        ]);
        return;
    }

    $ids = implode(' ', $valid);
    if ($kind === 'admins') {
        setAdmins($pdo, $world, $ids);
    } else {
        setBanned($pdo, $world, $ids);
    }

    $result = writeAccessList($world, $kind, $ids);
    if (!$result['ok']) {
        echo json_encode([
            'success' => false,
            'error'   => "Saved to the database, but $file could not be written: " . $result['error']
        ]);
        return;
    }

    # Valheim re-reads these files while running, so no restart is needed. The one caveat is
    # admin status, which a connected client caches from the list pushed to it on connect.
    $note = ($kind === 'admins')
        ? ' Players already connected keep their previous admin status until they reconnect.'
        : '';

    echo json_encode([
        'success' => true,
        'message' => "$label saved.$note"
    ]);
}

/**
 * Per-world options: vanilla flag, password, crossplay, server browser listing,
 * and custom launch parameters.
 */
function getWorldOptionsJson($pdo, $world) {
    $passwordPublic = getPasswordPublic($pdo, $world);
    echo json_encode([
        'success'        => true,
        'vanilla'        => (int)getVanilla($pdo, $world),
        'password'       => getWorldPassword($pdo, $world) ?: '',
        'crossplay'      => (int)getCrossplay($pdo, $world),
        'listed'         => (int)getListed($pdo, $world),
        // NULL for a row that predates the column -- default to visible, matching
        // the column default, or the toggle would read as "off" on every old world.
        'passwordPublic' => ($passwordPublic === NULL || $passwordPublic === false) ? 1 : (int)$passwordPublic,
        'overlay' => phvWorldOverlay($pdo, $world),
        'launchParams'   => getLaunchParams($pdo, $world) ?: ''
    ]);
}

/**
 * Validate a Valheim server password.
 *
 * These are Valheim's own rules -- break any of them and the server refuses to boot,
 * which surfaces to the operator as a world that restart-loops with the reason buried
 * in the world log. Rejecting here makes it a form error instead.
 */
function validateWorldPassword($password, $world, $seed = '') {
    if ($password === '') {
        return NULL;
    }
    if (strlen($password) < 5) {
        return 'Password must be at least 5 characters.';
    }

    // Not Valheim's rule -- ours. The client launch payload is a '?'-delimited POSITIONAL
    // string and the password is field 2, so a '?' inside it shifts gameDNS, port, vanilla,
    // crossplay and joinCode by one for every client and Companion that parses it. Nothing
    // would error; they would each hand the wrong value to the wrong name. Rejecting the
    // character here is the whole fix and leaves the wire format alone.
    // See phvBuildLaunchString() in includes/db_gets.php and the Companion's LaunchPayload.cs.
    if (strpos($password, '?') !== false) {
        return 'Password cannot contain a question mark (?).';
    }

    if (stripos($world, $password) !== false) {
        return 'Password cannot be part of the world name.';
    }

    // Valheim's THIRD rule, which this function missed until 2.53.
    // FejdStartup.IsPublicPasswordValid rejects a password contained in the world name OR in
    // the SEED name, and ParseServerArguments answers a failure with Application.Quit(). That
    // is a clean exit, so supervisor restart-loops the world with the reason buried in its
    // log -- exactly the outcome this function exists to prevent.
    //
    // An empty seed means Valheim has not written the .fwl yet (the engine reads the real seed
    // back out of it after first start), so there is nothing to compare against. The rule is
    // applied again on every later save, by which time the seed is known.
    //
    // stripos, not a case-sensitive match: Valheim's Contains is ordinal, so this rejects a
    // little more than Valheim does. Stricter is the safe direction for a rule whose failure
    // mode is a restart loop.
    if ($seed !== '' && stripos($seed, $password) !== false) {
        return 'Password cannot be part of the world seed.';
    }

    return NULL;
}

/**
 * Validate custom launch parameters.
 *
 * startWorld.sh splits these with globbing disabled and never evals them, so a shell
 * metacharacter cannot execute. We still reject them: they can only ever be a mistake
 * here, and letting them through would leave the safety resting entirely on one line
 * of shell staying correct forever.
 */
function validateLaunchParams($params) {
    if ($params === '') {
        return NULL;
    }
    if (preg_match('/[;&|`$<>\n\r]/', $params)) {
        return 'Launch parameters cannot contain shell metacharacters ( ; & | ` $ < > ).';
    }
    if (strlen($params) > 512) {
        return 'Launch parameters are limited to 512 characters.';
    }
    return NULL;
}

function saveWorldOptionsJson($pdo, $world, $input) {
    if (array_key_exists('disableSteamOverlay', $input) && !in_array($input['disableSteamOverlay'], [null, 0, 1], true)) {
        echo json_encode(['success' => false, 'error' => 'Choose inherit, enabled or disabled for Steam overlay.']); return;
    }
    $vanilla        = isset($input['vanilla'])        ? (int)$input['vanilla']        : 0;
    $crossplay      = isset($input['crossplay'])      ? (int)$input['crossplay']      : 0;
    $listed         = isset($input['listed'])         ? (int)$input['listed']         : 0;
    $passwordPublic = isset($input['passwordPublic']) ? (int)$input['passwordPublic'] : 1;
    $password       = trim($input['password'] ?? '');
    $launchParams   = trim($input['launchParams'] ?? '');

    if ($err = validateWorldPassword($password, $world, (string)getSeed($pdo, $world))) {
        echo json_encode(['success' => false, 'error' => $err]);
        return;
    }
    if ($err = validateLaunchParams($launchParams)) {
        echo json_encode(['success' => false, 'error' => $err]);
        return;
    }

    // Valheim requires a password on a server that is listed in the browser. Catch it
    // here so the operator sees why, rather than at boot.
    if ($listed && $password === '') {
        echo json_encode([
            'success' => false,
            'error'   => 'A world listed in the server browser must have a password.'
        ]);
        return;
    }

    // There is NO listed+crossplay gate here, and adding one back would be a regression.
    // 2.53 briefly refused the combination on the theory that -public only lists on the STEAM
    // browser and a PlayFab world has no host:port to advertise. That theory was never
    // measured, and it is wrong: Brian ran crossplay worlds listed in the in-game browser
    // before 2.53 and the listing worked. A password is the ONLY gate on listing -- that one
    // is real, because Valheim dies on "bad password: The password is too short".
    //
    // 2.53: password and listing are NO LONGER vanilla-only. Access control is decoupled from
    // whether a world runs mods, so a modded world can have a real -password and appear in the
    // server browser, composing with the CITIZENS allowlist rather than replacing it --
    // permittedlist.txt is enforced server-side regardless of what the client runs.
    //
    // What made this possible is the Companion: until 2.53 a modded world's password could not
    // reach the player, because nothing on the client side could answer Valheim's password
    // prompt. The Companion pre-fills FejdStartup.ServerPassword from field 2 of the launch
    // payload, so the player joins without being asked.
    //
    // Crossplay stopped being vanilla-only in the first half of 2.53, for a different reason:
    // QuickConnect's config file was host:port and had nowhere to put a join code. The
    // Companion replaced QuickConnect, so that constraint went with it.

    $wasVanilla = (int)getVanilla($pdo, $world);

    setVanilla($pdo, $world, $vanilla);
    setWorldPassword($pdo, $world, $password);
    setCrossplay($pdo, $world, $crossplay);
    setListed($pdo, $world, $listed);
    setPasswordPublic($pdo, $world, $passwordPublic);
    setLaunchParams($pdo, $world, $launchParams);
    if (array_key_exists('disableSteamOverlay', $input)) {
        $q = $pdo->prepare('UPDATE worlds SET disableSteamOverlay = ? WHERE name = ?');
        $q->execute([$input['disableSteamOverlay'], $world]);
    }

    // Switching a modded world to vanilla means ZERO mods. Clear the selection here as
    // well as gating the UI -- otherwise the mods stay in the database, the Mods column
    // keeps showing them, and flipping back later silently resurrects a mod list the
    // operator thinks they removed.
    // Says where the reminder now lives. The old wording told you a restart was needed and then
    // vanished with the dialog, while the public card had already started advertising the new
    // setting -- so the only lasting evidence pointed the wrong way.
    $message = 'World options saved. Overlay preferences apply on the next client launch. Server launch options take effect when the world restarts; until then it is '
             . 'marked "restart pending" in the Worlds table and players still see its current settings.';
    if ($vanilla && !$wasVanilla) {
        deleteAllWorldMods($pdo, $world);
        $message = 'World is now vanilla. Its mod selection has been cleared — run an Update to rebuild it without mods.';
    } elseif (!$vanilla && $wasVanilla) {
        $message = 'World is now modded. Use Edit Mods to choose mods, then run an Update.';
    }

    echo json_encode([
        'success' => true,
        'vanilla' => $vanilla,
        'message' => $message
    ]);
}

/**
 * Fetch SteamID from vanity URL
 */
function fetchSteamIDJson($vanityURL) {
    global $steamAPIKey;
    $apiKey = $steamAPIKey;
    if (empty($apiKey)) {
        echo json_encode(['success' => false, 'error' => 'Steam API key not configured']);
        return;
    }

    $url = "https://api.steampowered.com/ISteamUser/ResolveVanityURL/v1/?key=$apiKey&vanityurl=" . urlencode($vanityURL);
    $curl = curl_init($url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($curl, CURLOPT_TIMEOUT, 10);
    $response = curl_exec($curl);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($curlError) {
        echo json_encode(['success' => false, 'error' => 'Failed to contact Steam API']);
        return;
    }

    $data = json_decode($response, true);

    if (!isset($data['response']) || $data['response']['success'] != 1) {
        echo json_encode(['success' => false, 'error' => 'Invalid username or private profile']);
        return;
    }

    $steamid = $data['response']['steamid'];

    # Valheim 1.0 matches on the PlatformUserID display form, so the id an operator is
    # about to paste into an access list has to carry the V_ prefix. `steamid` stays the
    # BARE id for anything that wants the raw Steam value; `accessId` is what belongs in
    # permittedlist/adminlist/bannedlist. Derived with canonicalAccessId() rather than
    # string-concatenating 'V_' here, so there is one definition of the format.
    echo json_encode([
        'success'  => true,
        'steamid'  => $steamid,
        'accessId' => canonicalAccessId($steamid) ?? $steamid
    ]);
}

/**
 * Returns mods with names for a specific world
 */
function getWorldModsWithNamesJson($pdo, $world) {
    $mods = getAllWorldMods($pdo, $world);
    // Filter out empty strings and "placeholder" entries
    $mods = array_filter($mods, function($mod) {
        return !empty($mod) && $mod !== 'placeholder';
    });
    $mods = array_unique($mods);

    $modList = [];
    foreach ($mods as $uuid) {
        $name = getModNameByUuid($pdo, $uuid);
        if ($name) {
            $modList[] = ['uuid' => $uuid, 'name' => $name];
        }
    }

    // Sort by name
    usort($modList, function($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });

    echo json_encode([
        'success' => true,
        'world' => $world,
        'mods' => $modList,
        'count' => count($modList)
    ]);
}

/**
 * Returns mod UUIDs for a specific world
 */
function getWorldModUUIDsJson($pdo, $world) {
    $mods = getAllWorldMods($pdo, $world);
    // Filter out empty strings and "placeholder" entries
    $mods = array_filter($mods, function($mod) {
        return !empty($mod) && $mod !== 'placeholder';
    });

    // Remove duplicates (selected mods + their dependencies may overlap)
    $mods = array_unique($mods);

    echo json_encode([
        'success' => true,
        'world' => $world,
        'modUUIDs' => array_values($mods)
    ]);
}

/**
 * Returns all worlds (for dropdown)
 */
function getAllWorldsJson($pdo) {
    $stmt = $pdo->query("SELECT name FROM worlds ORDER BY name");
    $worlds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    echo json_encode([
        'success' => true,
        'worlds' => $worlds
    ]);
}

/**
 * Get contents of custom_configs and custom_plugins folders for a world
 */
function getWorldFolderContentsJson($world) {
    $basePath = '/opt/stateful/games/valheim/worlds/' . $world;
    $results = [
        'success' => true,
        'world' => $world,
        'configs' => [],
        'plugins' => []
    ];

    $configsPath = $basePath . '/custom_configs';
    $pluginsPath = $basePath . '/custom_plugins';

    if (is_dir($configsPath)) {
        $files = scandir($configsPath);
        $results['configs'] = array_values(array_filter($files, function($f) {
            return $f !== '.' && $f !== '..';
        }));
    }

    if (is_dir($pluginsPath)) {
        $files = scandir($pluginsPath);
        $results['plugins'] = array_values(array_filter($files, function($f) {
            return $f !== '.' && $f !== '..';
        }));
    }

    echo json_encode($results);
}

/**
 * Returns all latest-version mods with resolved dependency UUIDs
 */
/**
 * The picker's catalogue: every mod from every enabled source, with its resolved
 * dependencies and source marker.
 *
 * Mods are identified by `mods.id`, not by the source's uuid. Hexium mirrors Thunderstore
 * packages carrying their original uuid4 -- 600 collide -- so a uuid cannot tell the two
 * catalogues' copies apart, which is exactly the conflation the old `moduuid` key would
 * have produced here.
 */
function getAllModsWithDepsJson($pdo) {
    $sources = catalogSources($pdo);
    $enabled = array_keys(array_filter($sources, fn($s) => $s['enabled']));

    $mods = catalogMods($pdo, $enabled ?: null);
    $deps = catalogDeps($pdo);
    $missing = catalogMissingDeps($pdo);

    foreach ($mods as &$m) {
        $m['deps'] = $deps[$m['id']] ?? [];
        $m['missing_deps'] = $missing[$m['id']] ?? [];
    }
    unset($m);

    echo json_encode([
        'success' => true,
        'mods' => $mods,
        'count' => count($mods),
        'sources' => array_values($sources),
        'stats' => catalogStats($pdo)
    ]);
}

/** Every published version of one mod, for the version selector. */
function getModVersionsJson($pdo, $modId) {
    $versions = modVersions($pdo, $modId);
    if (!$versions) {
        echo json_encode(['success' => false, 'error' => 'no versions for that mod']);
        return;
    }
    echo json_encode([
        'success' => true,
        'modId' => (int)$modId,
        'versions' => $versions,
        'count' => count($versions)
    ]);
}

/**
 * Returns the selected and dependency mod UUIDs for a world
 */
function getWorldModSelectionJson($pdo, $world) {
    $sel = worldModSelection($pdo, $world);

    echo json_encode([
        'success' => true,
        'world' => $world,
        'selected' => $sel['selected'],
        'deps' => $sel['deps'],
        // Empty means "every source the server has enabled" -- which is what every
        // pre-2.43 world wants, so it stays the default rather than an empty filter that
        // would show nothing.
        'modSources' => $sel['sources'] === '' ? [] : explode(',', $sel['sources'])
    ]);
}

/**
 * Save mod selection for an existing world (edit)
 */
function saveWorldModsJson($pdo, $world, $mods, $cloneSource, $cloneConfigs, $clonePlugins,
                          $modSources = null) {
    // Handle clone folder operations if requested
    if (!empty($cloneSource)) {
        handleCloneFolders($cloneSource, $world, $cloneConfigs, $clonePlugins);
    }

    if (is_array($modSources)) {
        saveWorldModSources($pdo, $world, $modSources);
    }

    // Writes only the operator's own picks. The dependency rows are rebuilt by
    // `worldMods.py --resolve` during the engine's update, because resolution must follow
    // the version that will actually be installed -- the pin, where there is one -- and
    // not whatever happens to be newest.
    $res = saveWorldModSelection($pdo, $world, $mods);
    if (!$res['ok']) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $res['error']]);
        return;
    }

    // Set world to update mode to trigger engine processing
    updateWorld($pdo, $world);

    echo json_encode([
        'success' => true,
        'count' => $res['count'],
        // Surfaced, not swallowed: a rejected pin means the world is about to run a
        // different version from the one the operator asked for, and the old code's
        // silence about a mod it could not store is how a world ends up missing a plugin
        // with nothing in the UI to explain it.
        'warnings' => $res['warnings'],
        'message' => $res['warnings']
            ? 'Mods saved with warnings'
            : 'Mods saved successfully'
    ]);
}

/**
 * Create a new world with optional mod selection
 */
function createWorldJson($pdo, $world, $seed, $mods, $cloneSource, $cloneConfigs, $clonePlugins, $vanillaOptions = NULL, $accessOpen = 0, $accessFirstId = '', $modSources = NULL) {
    global $gameDNS, $defaultSeed;

    $isVanilla = !empty($vanillaOptions['vanilla']);

    if ($isVanilla) {
        // A vanilla world has no CustomSeed mod and Valheim's dedicated server has no
        // seed argument, so whatever we pick here can never reach the game -- Valheim
        // generates its own seed when it first creates the .fwl.
        //
        // Store nothing rather than a value we invented. Storing one would put a
        // fabricated seed on the public world card that does not match the actual
        // world, which is worse than showing nothing: it looks authoritative and is
        // wrong. The engine reads the real seed out of the .fwl after first start.
        $seed = '';
    } else {
        if (empty($seed)) {
            $seed = $defaultSeed;
        }
        if (empty($seed)) {
            $seed = (string)random_int(0, 4294967295);
        }
    }

    // Validate before creating anything, so a bad password doesn't leave a half made world.
    //
    // No longer gated on $isVanilla (2.53): password and listing apply to any world now, so
    // the validation has to run for any world too. A modded world that supplies neither lands
    // on the same empty password it always had -- validateWorldPassword() returns NULL for ''.
    $pw = trim($vanillaOptions['password'] ?? '');
    if ($err = validateWorldPassword($pw, $world, (string)$seed)) {
        echo json_encode(['success' => false, 'error' => $err]);
        return;
    }
    if (!empty($vanillaOptions['listed']) && $pw === '') {
        echo json_encode([
            'success' => false,
            'error'   => 'A world listed in the server browser must have a password.'
        ]);
        return;
    }
    // No listed+crossplay gate on this path either -- see the note in saveWorldOptions().

    try {
        $result = addWorld($pdo, $world, $gameDNS, $seed);
    } catch (RuntimeException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        return;
    }

    if ($result === 0) {
        // World created successfully
        // Handle clone folder operations if requested
        if (!empty($cloneSource)) {
            handleCloneFolders($cloneSource, $world, $cloneConfigs, $clonePlugins);
        }

        // Crossplay applies to any world, modded or not -- no longer gated on $isVanilla
        // (2.53). See the note in saveWorldOptionsJson for why the client limitation that
        // used to gate this turned out not to be one.
        setCrossplay($pdo, $world, !empty($vanillaOptions['crossplay']) ? 1 : 0);

        // Set the access model EXPLICITLY. Before this, create wrote no `public` value at all
        // and the world silently inherited the column default -- which is 0, "enforce the
        // access list", with an empty list Valheim ignores. Every world was therefore born
        // open while its Access tab called it restricted. Writing the chosen value here means
        // the row says what the operator picked, not what the schema happened to default to.
        setPublic($pdo, $world, $accessOpen ? 1 : 0);

        // Seed the access list with the first player, so a restricted world is restricted the
        // moment it exists. Storing the bare SteamID64 matches what the operator typed and what
        // the Access tab shows; the V_ prefix Valheim requires is applied when the file is
        // rendered, by canonicalAccessId()/canonicalId().
        if (!$accessOpen && $accessFirstId !== '') {
            setCitizens($pdo, $world, $accessFirstId);
            $seedResult = writeAccessList($world, 'citizens', $accessFirstId);
            if (!$seedResult['ok']) {
                // Not fatal: the world exists and the database is correct, and
                // syncAccessLists.sh re-renders the file at every world start anyway.
                error_log("createWorld: could not write permittedlist.txt for '$world': " . $seedResult['error']);
            }
        }

        // Password and listing apply to any world as of 2.53, so they are written outside the
        // $isVanilla branch. A modded world that supplied neither gets '' and 0 -- byte for
        // byte what every modded world has had until now.
        setWorldPassword($pdo, $world, trim($vanillaOptions['password'] ?? ''));
        setListed($pdo, $world, !empty($vanillaOptions['listed']) ? 1 : 0);

        if ($isVanilla) {
            // A vanilla world means ZERO mods -- ignore any mod selection outright
            // rather than storing mods the build path will never install.
            setVanilla($pdo, $world, 1);
            $mods = [];
        }

        // Add mods if any selected. Goes through the same validated path as an edit, so a
        // pin that does not belong to its mod is rejected at create time too rather than
        // only when the world is later edited.
        $modWarnings = [];
        if (is_array($mods) && !empty($mods)) {
            $saved = saveWorldModSelection($pdo, $world, $mods);
            if (!$saved['ok']) {
                echo json_encode([
                    'success' => false,
                    'error' => "World '$world' was created but its mods could not be saved: "
                               . $saved['error']
                ]);
                return;
            }
            $modWarnings = $saved['warnings'];
        }

        if (is_array($modSources)) {
            saveWorldModSources($pdo, $world, $modSources);
        }

        echo json_encode([
            'success' => true,
            'warnings' => $modWarnings,
            'message' => "World '$world' created"
        ]);
    } elseif ($result === 2) {
        echo json_encode([
            'success' => false,
            'error' => "World '$world' already exists"
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'error' => "Failed to create world '$world'"
        ]);
    }
}

/**
 * Handle cloning custom_configs and custom_plugins folders between worlds
 */
function handleCloneFolders($sourceWorld, $targetWorld, $cloneConfigs, $clonePlugins) {
    $basePath = '/opt/stateful/games/valheim/worlds';
    $sourcePath = $basePath . '/' . $sourceWorld;
    $targetPath = $basePath . '/' . $targetWorld;

    if (!is_dir($targetPath)) {
        mkdir($targetPath, 0775, true);
    }

    if ($cloneConfigs) {
        $sourceConfigs = $sourcePath . '/custom_configs';
        $targetConfigs = $targetPath . '/custom_configs';

        if (!is_dir($targetConfigs)) {
            mkdir($targetConfigs, 0775, true);
        }

        if (is_dir($sourceConfigs)) {
            exec("rsync -av --delete --exclude='ZeroBandwidth.CustomSeed.cfg' --filter='P ZeroBandwidth.CustomSeed.cfg' " . escapeshellarg($sourceConfigs . '/') . " " . escapeshellarg($targetConfigs . '/'));
        } else {
            exec("find " . escapeshellarg($targetConfigs) . " -mindepth 1 ! -name 'ZeroBandwidth.CustomSeed.cfg' -delete");
        }
    }

    if ($clonePlugins) {
        $sourcePlugins = $sourcePath . '/custom_plugins';
        $targetPlugins = $targetPath . '/custom_plugins';

        if (!is_dir($targetPlugins)) {
            mkdir($targetPlugins, 0775, true);
        }

        if (is_dir($sourcePlugins)) {
            exec("rsync -av --delete --exclude='ZeroBandwidth-CustomSeed' --filter='P ZeroBandwidth-CustomSeed' " . escapeshellarg($sourcePlugins . '/') . " " . escapeshellarg($targetPlugins . '/'));
        } else {
            exec("find " . escapeshellarg($targetPlugins) . " -mindepth 1 ! -name 'ZeroBandwidth-CustomSeed' -delete");
        }
    }
}

/**
 * Clone custom_configs and/or custom_plugins folders from one world to another
 */
function cloneWorldFoldersJson($sourceWorld, $targetWorld, $cloneConfigs, $clonePlugins) {
    $basePath = '/opt/stateful/games/valheim/worlds';
    $sourcePath = $basePath . '/' . $sourceWorld;
    $targetPath = $basePath . '/' . $targetWorld;
    $results = [];

    // Create target world folder if it doesn't exist
    if (!is_dir($targetPath)) {
        mkdir($targetPath, 0775, true);
    }

    if ($cloneConfigs) {
        $sourceConfigs = $sourcePath . '/custom_configs';
        $targetConfigs = $targetPath . '/custom_configs';

        // Create target directory if it doesn't exist
        if (!is_dir($targetConfigs)) {
            mkdir($targetConfigs, 0775, true);
        }

        if (is_dir($sourceConfigs)) {
            // Use rsync to copy all contents, excluding world-specific seed config
            // --exclude prevents copying from source, --filter protects existing files in dest from deletion
            exec("rsync -av --delete --exclude='ZeroBandwidth.CustomSeed.cfg' --filter='P ZeroBandwidth.CustomSeed.cfg' " . escapeshellarg($sourceConfigs . '/') . " " . escapeshellarg($targetConfigs . '/'));
            $results['configs'] = 'cloned';
        } else {
            // Source doesn't exist, empty the target but preserve seed config
            exec("find " . escapeshellarg($targetConfigs) . " -mindepth 1 ! -name 'ZeroBandwidth.CustomSeed.cfg' -delete");
            $results['configs'] = 'source not found';
        }
    }

    if ($clonePlugins) {
        $sourcePlugins = $sourcePath . '/custom_plugins';
        $targetPlugins = $targetPath . '/custom_plugins';

        // Create target directory if it doesn't exist
        if (!is_dir($targetPlugins)) {
            mkdir($targetPlugins, 0775, true);
        }

        if (is_dir($sourcePlugins)) {
            // Use rsync to copy all contents, excluding world-specific seed plugin
            // --exclude prevents copying from source, --filter protects existing files in dest from deletion
            exec("rsync -av --delete --exclude='ZeroBandwidth-CustomSeed' --filter='P ZeroBandwidth-CustomSeed' " . escapeshellarg($sourcePlugins . '/') . " " . escapeshellarg($targetPlugins . '/'));
            $results['plugins'] = 'cloned';
        } else {
            // Source doesn't exist, empty the target but preserve seed plugin
            exec("find " . escapeshellarg($targetPlugins) . " -mindepth 1 ! -name 'ZeroBandwidth-CustomSeed' -delete");
            $results['plugins'] = 'source not found';
        }
    }

    echo json_encode([
        'success' => true,
        'results' => $results
    ]);
}

/* ====================================================================================
 * AI Helper (2.45)
 *
 * Everything here delegates to includes/aiproviders.php and includes/aicontext.php.
 * The 2.44 implementation that lived at these lines -- getAiProvidersJson() with its
 * hardcoded model tables, aiHelperDispatch() with a second copy of those tables used to
 * silently rewrite the operator's chosen model, and four near-identical curl functions --
 * is gone. Issue #83 was a retired Gemini id in one of those tables; the fix is that no
 * table exists to go stale.
 * ==================================================================================== */

/**
 * Providers, their live-discovered models, and the kind metadata the wizard needs.
 *
 * Discovery is cached (6h) and a failure is reported per-provider rather than failing
 * the whole response: one unreachable Ollama box must not blank out a working OpenAI
 * provider, which is exactly what 2.44's inline getOllamaModels() call did.
 */
function getAiProvidersJson($pdo, $refreshId = 0) {
    $out = [];
    foreach (aiProviders($pdo, false) as $p) {
        $models = aiCachedModels($pdo, $p, $refreshId && (int)$refreshId === $p['id']);
        $out[] = [
            'id'           => $p['id'],
            'kind'         => $p['kind'],
            'label'        => $p['label'],
            'base_url'     => $p['base_url'],
            // Presence only. The secret itself never crosses back to the browser.
            'has_key'      => ($p['api_key'] ?? '') !== '',
            'model'        => $p['model'],
            'enabled'      => $p['enabled'],
            'is_default'   => $p['is_default'],
            'extra_headers'=> $p['headers'],
            'models'       => $models['models'],
            'models_error' => $models['error'],
            'models_cached'=> !empty($models['cached']),
            'models_fetched_at'=> $models['fetched_at'] ?? 0,
            'runtime_limits'=>aiLimits($p),
        ];
    }

    echo json_encode([
        'success'   => true,
        'providers' => $out,
        'kinds'     => aiProviderKinds(),
        'limit_spec'=>aiLimitSpec(),
    ]);
}

function aiSaveProviderJson($pdo, $input) {
    echo json_encode(aiSaveProvider($pdo, $input));
}

function aiDeleteProviderJson($pdo, $id) {
    echo json_encode(aiDeleteProvider($pdo, (int)$id));
}

/**
 * Wizard step 4 and the settings "Test" button.
 *
 * Accepts an unsaved draft so the operator finds out the key is wrong BEFORE committing
 * it, rather than discovering it as a chat error three screens later. When `id` is given
 * and `api_key` is blank, the stored key is used -- that is how "test an existing
 * provider" works without the UI ever holding the secret.
 */
// Shared by the test and discovery endpoints so the two can never disagree about which
// endpoint, key or headers a half-filled wizard is actually talking to. Returns a string
// on refusal, the draft array otherwise.
function aiDraftFromInput($pdo, $input) {
    $draft = [
        'id'       => (int)($input['id'] ?? 0),
        'kind'     => $input['kind'] ?? '',
        'label'    => $input['label'] ?? '',
        'base_url' => rtrim(trim($input['base_url'] ?? ''), '/'),
        'api_key'  => (string)($input['api_key'] ?? ''),
        'model'    => trim($input['model'] ?? ''),
        'headers'  => aiDecodeHeaders(json_encode($input['extra_headers'] ?? [])),
    ];

    try { $draft['runtime_limits']=aiValidateLimits($input['runtime_limits'] ?? (aiProvider($pdo,$draft['id'])['runtime_limits'] ?? [])); }
    catch (InvalidArgumentException $e) { return $e->getMessage(); }
    if ($draft['id'] && $draft['api_key'] === '') {
        $existing = aiProvider($pdo, $draft['id']);
        if ($existing) $draft['api_key'] = $existing['api_key'];
    }

    if (!aiKnownKind($draft['kind'])) return 'Choose a provider type first.';

    if ($draft['base_url'] === '') {
        $draft['base_url'] = rtrim(aiProviderKinds()[$draft['kind']]['base_url'], '/');
    }
    return $draft;
}

function aiTestProviderJson($pdo, $input) {
    $draft = aiDraftFromInput($pdo, $input);
    if (is_string($draft)) { echo json_encode(['success' => false, 'error' => $draft]); return; }
    echo json_encode(aiTestProvider($draft));
}

function aiDiscoverModelsJson($pdo, $input) {
    $draft = aiDraftFromInput($pdo, $input);
    if (is_string($draft)) { echo json_encode(['success' => false, 'error' => $draft]); return; }
    $saved=$draft['id'] ? aiProvider($pdo,$draft['id']) : null;
    $same=$saved && $saved['kind']===$draft['kind'] && rtrim($saved['base_url'],'/')===$draft['base_url'] && $saved['api_key']===$draft['api_key'] && $saved['headers']===$draft['headers'];
    $disc = $same ? aiCachedModels($pdo,$draft,true) : aiDiscoverModels($draft);
    aiLog($disc['success'] ? 'NOTICE' : 'ERROR', sprintf(
        'Model discovery: %s at %s — %s',
        $draft['kind'], $draft['base_url'],
        $disc['success'] ? count($disc['models']) . ' models' : 'FAILED: ' . $disc['error']
    ));
    $disc['fetched_at']=$disc['fetched_at'] ?? ($disc['success'] ? time() : 0);
    echo json_encode($disc);
}

/** The deterministic scan. Deliberately usable with no provider configured at all. */
function aiDiagnosticsJson($pdo, $world = '') {
    require_once '/opt/stateless/nginx/www/includes/aidiagnose.php';
    echo json_encode(['success' => true, 'findings' => aiDiagnose($pdo, $world)]);
}

function aiHistoryJson() {
    require_once __DIR__ . '/../includes/aihistory.php';
    $cursor = static function ($key): ?int {
        $value = $_GET[$key] ?? '0';
        $offset = (int)$value;
        if ($offset < 0 || (string)$offset !== $value) {
            throw new InvalidArgumentException('Invalid history cursor.');
        }
        return $offset === 0 ? null : $offset;
    };

    try {
        aiHistoryInit();
        $page = AiHistory::page($_GET['chat_id'] ?? null, $cursor('offset'));
        $list = AiHistory::chats($cursor('list_offset'));
        $turns = [];
        foreach (array_chunk($page['messages'], 2) as [$user, $assistant]) {
            $turns[] = ['user' => $user['content'], 'assistant' => $assistant['content']];
        }
        echo json_encode([
            'success'          => true,
            'chats'            => array_map(fn($chat) => ['id' => $chat['id'], 'title' => $chat['title']], $list['chats']),
            'more_chats'       => $list['next'] !== null,
            'next_list_offset' => $list['next'],
            'chat_id'          => $page['id'],
            'turns'            => $turns,
            'more'             => $page['next'] !== null,
            'next_offset'      => $page['next'],
        ], JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => 'Could not load Hugin chat history.']);
    }
}

/**
 * Non-streaming chat.
 *
 * aiStream.php is the path the UI uses. This exists for clients that cannot consume a
 * streamed body, and as the fallback when the stream fails to open.
 */
function aiHelperJson($pdo, $input) {
    $message = trim((string)($input['message'] ?? ''));
    if ($message === '') {
        echo json_encode(['success' => false, 'error' => 'No message']);
        return;
    }

    $providerId = (int)($input['provider_id'] ?? 0);
    $provider   = $providerId ? aiProvider($pdo, $providerId) : aiDefaultProvider($pdo);
    if (!$provider) {
        echo json_encode(['success' => false, 'error' => 'No AI provider is configured. Add one from Server Settings.']);
        return;
    }

    $modelOver = trim((string)($input['model'] ?? ''));
    if ($modelOver !== '') $provider['model'] = $modelOver;

    if (trim($provider['model']) === '') {
        echo json_encode(['success' => false, 'error' => "No model selected for '{$provider['label']}'."]);
        return;
    }

    // Same rule as the streaming path: only plain turns are trusted from the browser.
    // Tool calls and results are produced server-side so a crafted history cannot feed
    // the model a fabricated log excerpt.
    $messages = [];
    foreach (array_slice((array)($input['history'] ?? []), -500) as $h) {
        $role = $h['role'] ?? '';
        $text = trim((string)($h['content'] ?? ''));
        if ($text === '' || !in_array($role, ['user', 'assistant'], true)) continue;
        $messages[] = ['role' => $role, 'content' => $text];
    }
    $messages[] = ['role' => 'user', 'content' => $message];

    $summary=null;
    $provider['_onRuntime']=function($e) use (&$summary) {if ($e['type']==='memory') $summary=$e['summary'];};
    $res = aiConverse($pdo, $provider, $messages, (string)($input['world'] ?? ''));

    $response = [
        'success' => $res['success'],
        'reply'   => $res['content'] ?? '',
        'summary' => $summary,
        'error'   => $res['error'] ?? '',
        'trace'   => $res['trace'] ?? [],
        'usage'   => $res['usage'] ?? null,
        'model'   => $res['model'] ?? $provider['model'],
        'proposals' => $res['proposals'] ?? (function_exists('aiProposalsCollect') ? aiProposalsCollect() : []),
    ];
    if ($res['success']) {
        require_once __DIR__ . '/../includes/aihistory.php';
        $chatId = $input['chat_id'] ?? null;
        try {
            aiHistoryInit();
            $response['chat_id'] = AiHistory::append($chatId, $message, $response['reply']);
        } catch (Throwable $e) {
            $response['chat_id'] = null;
            $response['history_error'] = 'Hugin chat history is unavailable.';
        }
    }
    echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
}

/**
 * Returns all server settings from the settings table
 */
function getServerSettingsJson($pdo) {
    $stmt = $pdo->query("SELECT * FROM settings LIMIT 1");
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$settings) {
        echo json_encode(['success' => false, 'error' => 'No settings found']);
        return;
    }

    echo json_encode([
        'success' => true,
        'settings' => [
            'basePort' => (int)(phvGamePortPolicy()['start'] ?? $settings['basePort']),
            'gamePortRange' => phvGamePortStatus($pdo),
            'defaultSeed' => $settings['defaultSeed'] ?? '',
            'gameDNS' => $settings['gameDNS'] ?? '',
            'steamAPIKey' => $settings['steamApiKey'] ?? '',
            'backupsToKeep' => (int)$settings['backupsToKeep'],
            'maxLogSize' => (int)$settings['maxLogSize'],
            'sessionTimeout' => (int)$settings['sessionTimeout'],
            'timezone' => $settings['timezone'] ?? 'Etc/UTC',
            'setupComplete' => (int)$settings['setupComplete'],
            'migrationNoticeShown' => (int)$settings['migrationNoticeShown'],
            'publicTheme' => phvPublicTheme($settings['publicTheme'] ?? 'reforged'),
            'loginTheme' => phvPublicTheme($settings['loginTheme'] ?? 'reforged'),
            'disableSteamOverlay' => (int)($settings['disableSteamOverlay'] ?? 0),
            'analyticsEnabled' => (int)($settings['analyticsEnabled'] ?? 1),
            // Mod catalogues (2.43). NEITHER key is required: both
            // thunderstore.io/c/valheim/api/v1/package/ and
            // valheim.hexium.gg/api/v1/package/ are public and unauthenticated. The fields
            // exist so an operator CAN supply one if a source starts demanding or
            // rate-limiting it, and the UI says as much rather than implying setup is
            // incomplete without them.
            'thunderstoreApiKey' => $settings['thunderstoreApiKey'] ?? '',
            'hexiumApiKey' => $settings['hexiumApiKey'] ?? '',
            'thunderstoreEnabled' => (int)($settings['thunderstoreEnabled'] ?? 1),
            'hexiumEnabled' => (int)($settings['hexiumEnabled'] ?? 1),
            'modSyncIntervalHours' => (int)($settings['modSyncIntervalHours'] ?? 6),
            'backupIntervalMinutes' => (int)($settings['backupIntervalMinutes'] ?? 30),
            'backupRequireActivity' => (int)($settings['backupRequireActivity'] ?? 1),
            'backupCompression' => $settings['backupCompression'] ?? 'none',
            'backupCompressionHour' => (int)($settings['backupCompressionHour'] ?? 3),
            'backupRetainAllHours' => (int)($settings['backupRetainAllHours'] ?? 24),
            'backupRetainDailyDays' => (int)($settings['backupRetainDailyDays'] ?? 7),
            'backupRetainWeeklyDays' => (int)($settings['backupRetainWeeklyDays'] ?? 30),
            'backupRetainMonthlyMonths' => (int)($settings['backupRetainMonthlyMonths'] ?? 6),
            'backupCpuPriority' => (int)($settings['backupCpuPriority'] ?? 10),
            'backupIoPriority' => $settings['backupIoPriority'] ?? 'low',
            'backupCompressionLevel' => (int)($settings['backupCompressionLevel'] ?? 0),
            // Automatic updates (2.47, issue #87). autoUpdateMode defaults to 0 so an
            // upgrade never starts restarting worlds on its own.
            'autoUpdateMode' => (int)($settings['autoUpdateMode'] ?? 0),
            'autoUpdateScope' => $settings['autoUpdateScope'] ?? 'both',
            'autoUpdateCheckIntervalHours' => (int)($settings['autoUpdateCheckIntervalHours'] ?? 6),
            'autoUpdateIdleMinutes' => (int)($settings['autoUpdateIdleMinutes'] ?? 30),
            'autoUpdateMaxWaitHours' => (int)($settings['autoUpdateMaxWaitHours'] ?? 24),
            'autoUpdateOnTimeout' => $settings['autoUpdateOnTimeout'] ?? 'wait',
            'autoUpdateBackupFirst' => (int)($settings['autoUpdateBackupFirst'] ?? 1),
            'autoUpdateWindowStart' => (int)($settings['autoUpdateWindowStart'] ?? -1),
            'autoUpdateWindowHours' => (int)($settings['autoUpdateWindowHours'] ?? 0),
            // Backup disk info
            'backupPath' => '/opt/stateful/backups',
            'backupPathMounted' => isBackupPathMounted(),
            'backupDiskTotal' => getTotalDisk('/opt/stateful/backups'),
            'backupDiskUsed' => getUsedDisk('/opt/stateful/backups'),
            'backupDiskFree' => getFreeDisk('/opt/stateful/backups'),
            'backupDiskPerc' => getUsedDiskPerc('/opt/stateful/backups'),
            'backupCount' => getTotalBackupCount($pdo),
            'backupTotalSize' => getTotalBackupSize($pdo),
        ]
    ]);
}

/**
 * Save server settings
 */
function saveServerSettingsJson($pdo, $input) {
    foreach (['publicTheme' => 'public UI', 'loginTheme' => 'login screen'] as $field => $label) {
        if (array_key_exists($field, $input) && (!is_string($input[$field]) || !isset(phvPublicThemes()[$input[$field]]))) {
            echo json_encode(['success' => false, 'error' => "Choose a valid $label theme."]); return;
        }
    }
    if (array_key_exists('disableSteamOverlay', $input) && !in_array($input['disableSteamOverlay'], [0, 1], true)) {
        echo json_encode(['success' => false, 'error' => 'Invalid Steam overlay setting.']); return;
    }
    try { $input = phvManagedSettingsInput($input); }
    catch (RuntimeException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        return;
    }
    $allowedFields = [
        'basePort' => 'int',
        'defaultSeed' => 'string',
        'gameDNS' => 'string',
        'steamAPIKey' => 'string',
        'backupsToKeep' => 'int',
        'maxLogSize' => 'int',
        'sessionTimeout' => 'int',
        'timezone' => 'string',
        'publicTheme' => 'string',
        'loginTheme' => 'string',
        'disableSteamOverlay' => 'int',
        'analyticsEnabled' => 'int',
        // Mod catalogues (2.43)
        'thunderstoreApiKey' => 'string',
        'hexiumApiKey' => 'string',
        'thunderstoreEnabled' => 'int',
        'hexiumEnabled' => 'int',
        'modSyncIntervalHours' => 'int',
        'backupIntervalMinutes' => 'int',
        'backupRequireActivity' => 'int',
        'backupCompression' => 'string',
        'backupCompressionHour' => 'int',
        'backupRetainAllHours' => 'int',
        'backupRetainDailyDays' => 'int',
        'backupRetainWeeklyDays' => 'int',
        'backupRetainMonthlyMonths' => 'int',
        'backupCpuPriority' => 'int',
        'backupIoPriority' => 'string',
        'backupCompressionLevel' => 'int',
        // Automatic updates (2.47, issue #87)
        'autoUpdateMode' => 'int',
        'autoUpdateScope' => 'string',
        'autoUpdateCheckIntervalHours' => 'int',
        'autoUpdateIdleMinutes' => 'int',
        'autoUpdateMaxWaitHours' => 'int',
        'autoUpdateOnTimeout' => 'string',
        'autoUpdateBackupFirst' => 'int',
        'autoUpdateWindowStart' => 'int',
        'autoUpdateWindowHours' => 'int',
    ];

    // The two auto-update string settings are enums in all but column type. A value outside
    // the set saves cleanly and then matches nothing in updateApplier, which presents as
    // "automatic updates silently never run" -- so reject it here instead.
    $enumFields = [
        'publicTheme' => array_keys(phvPublicThemes()),
        'loginTheme' => array_keys(phvPublicThemes()),
        'autoUpdateScope' => ['game', 'mods', 'both'],
        'autoUpdateOnTimeout' => ['wait', 'force'],
    ];
    foreach ($enumFields as $field => $valid) {
        if (isset($input[$field]) && !in_array((string)$input[$field], $valid, true)) {
            unset($input[$field]);
        }
    }

    // Map input field names to actual DB column names where they differ
    $columnMap = ['steamAPIKey' => 'steamApiKey'];

    // Detect analytics being switched off: send one final opt-out notice before saving
    if (isset($input['analyticsEnabled']) && (int)$input['analyticsEnabled'] === 0) {
        $row = $pdo->query("SELECT analyticsEnabled FROM settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ((int)($row['analyticsEnabled'] ?? 1) === 1) {
            // Fire in background — do not block the settings save response
            exec('nohup /opt/stateless/engine/tools/pushAnalytics.sh --disabled > /dev/null 2>&1 &');
        }
    }

    $updates = [];
    $params = [];
    foreach ($input as $key => $value) {
        if (!isset($allowedFields[$key])) continue;
        $col = $columnMap[$key] ?? $key;
        if ($allowedFields[$key] === 'int') {
            $updates[] = "$col = ?";
            $params[] = (int)$value;
        } else {
            $updates[] = "$col = ?";
            $params[] = (string)$value;
        }
    }

    if (empty($updates)) {
        echo json_encode(['success' => false, 'error' => 'No valid fields to update']);
        return;
    }

    $sql = "UPDATE settings SET " . implode(', ', $updates);
    $stmt = $pdo->prepare($sql);
    $result = $stmt->execute($params);

    // Re-export settings to /etc/environment so engine/cron picks them up
    if ($result) {
        $settings = $pdo->query("SELECT * FROM settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $tz = $settings['timezone'] ?? 'Etc/UTC';
        $envVars = [
            'basePort' => phvGamePortPolicy()['start'] ?? $settings['basePort'],
            'defaultSeed' => $settings['defaultSeed'],
            'gameDNS' => $settings['gameDNS'],
            'steamAPIKey' => $settings['steamApiKey'],
            'backupsToKeep' => $settings['backupsToKeep'],
            'maxLogSize' => $settings['maxLogSize'],
            'sessionTimeout' => $settings['sessionTimeout'],
            'TZ' => $tz,
        ];

        // Read existing /etc/environment and update/add our vars
        $envFile = '/etc/environment';
        $envLines = file_exists($envFile) ? file($envFile, FILE_IGNORE_NEW_LINES) : [];
        $envMap = [];
        foreach ($envLines as $line) {
            if (preg_match('/^([^=]+)=(.*)$/', $line, $m)) {
                $envMap[$m[1]] = $m[2];
            }
        }
        foreach ($envVars as $k => $v) {
            $envMap[$k] = $v;
        }
        $output = '';
        foreach ($envMap as $k => $v) {
            $output .= "$k=$v\n";
        }
        @file_put_contents($envFile, $output);

        // Apply timezone to the running system via helper script (needs sudo for /etc files)
        $tzSafe = escapeshellarg($tz);
        exec("sudo /opt/stateless/engine/tools/applyTimezone.sh $tzSafe 2>&1", $tzOutput, $tzResult);
        if ($tzResult === 0) {
            date_default_timezone_set($tz);
            // Also update MariaDB session timezone so NOW() uses new timezone
            $offset = (new DateTime('now', new DateTimeZone($tz)))->format('P');
            $pdo->exec("SET time_zone = '$offset'");
        }
    }

    echo json_encode([
        'success' => $result ? true : false,
        'message' => $result ? 'Settings saved successfully' : 'Failed to save settings'
    ]);
}

/**
 * Complete the setup wizard (fresh install)
 */
function completeSetupJson($pdo, $input) {
    // Save all provided settings first
    try { saveServerSettingsJson_internal($pdo, $input); }
    catch (RuntimeException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        return;
    }

    // Mark setup as complete
    $stmt = $pdo->prepare("UPDATE settings SET setupComplete = 2");
    $stmt->execute();

    echo json_encode([
        'success' => true,
        'message' => 'Setup complete'
    ]);
}

/**
 * Internal helper to save settings without JSON output
 */
function saveServerSettingsJson_internal($pdo, $input) {
    $input = phvManagedSettingsInput($input);
    $allowedFields = [
        'basePort' => 'int',
        'defaultSeed' => 'string',
        'gameDNS' => 'string',
        'steamAPIKey' => 'string',
        'backupsToKeep' => 'int',
        'maxLogSize' => 'int',
        'sessionTimeout' => 'int',
        'timezone' => 'string',
    ];

    $columnMap = ['steamAPIKey' => 'steamApiKey'];

    $updates = [];
    $params = [];
    foreach ($input as $key => $value) {
        if (!isset($allowedFields[$key])) continue;
        $col = $columnMap[$key] ?? $key;
        if ($allowedFields[$key] === 'int') {
            $updates[] = "$col = ?";
            $params[] = (int)$value;
        } else {
            $updates[] = "$col = ?";
            $params[] = (string)$value;
        }
    }

    if (!empty($updates)) {
        $sql = "UPDATE settings SET " . implode(', ', $updates);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
    }
}

/**
 * Dismiss the one-shot "What's New" modal.
 *
 * Records the RUNNING version as seen, so the modal stays gone until the next upgrade
 * changes what it is compared against. Refuses an empty version rather than writing '',
 * which would mean "never shown" and re-raise the modal on every page load.
 */
function dismissWhatsNewJson($pdo, $currentVersion) {
    $currentVersion = trim((string)$currentVersion);
    if ($currentVersion === '') {
        echo json_encode(['success' => false, 'error' => 'Running version unknown']);
        return;
    }

    $stmt = $pdo->prepare("UPDATE settings SET whatsNewShownVersion = ?");
    $result = $stmt->execute([$currentVersion]);

    echo json_encode([
        'success' => $result ? true : false,
        'message' => $result ? "Release notes for v$currentVersion dismissed" : 'Failed to dismiss release notes'
    ]);
}

/**
 * Dismiss the one-time migration notice
 */
// Clears the Ollama-conversion notice. Separate from the 2.31 settings notice on purpose:
// they fire on different upgrades and an operator can hit both on the same boot.
function dismissAiOllamaNoticeJson($pdo) {
    try {
        $pdo->prepare("UPDATE settings SET aiOllamaNotice = 0")->execute();
        echo json_encode(['success' => true]);
    } catch (Exception $e) {
        // Column absent means the 2.45 migration has not run, so there is no notice to
        // clear and nothing is wrong. Do not turn that into a red error in the console.
        echo json_encode(['success' => true, 'note' => 'nothing to dismiss']);
    }
}

function dismissMigrationNoticeJson($pdo) {
    $stmt = $pdo->prepare("UPDATE settings SET migrationNoticeShown = 1, setupComplete = 2");
    $result = $stmt->execute();

    echo json_encode([
        'success' => $result ? true : false,
        'message' => $result ? 'Migration notice dismissed' : 'Failed to dismiss notice'
    ]);
}

/**
 * Dismiss the one-time "your ids were converted to V_ form" notice on the Access tab.
 *
 * Set by migrateAccessIds.php only on a server where ids were actually converted, so a
 * fresh install never sees it.
 */
function dismissAccessIdNoticeJson($pdo) {
    $stmt = $pdo->prepare("UPDATE settings SET accessIdNoticeShown = 1");
    $result = $stmt->execute();

    echo json_encode([
        'success' => $result ? true : false,
        'message' => $result ? 'Access id notice dismissed' : 'Failed to dismiss notice'
    ]);
}

/* ====================================================================================
 * Backup jobs
 *
 * Extracted from the switch above so BOTH the admin UI and Hugin's action executor run the
 * same code. A second implementation for the assistant would be a second place for the
 * quoting, the detachment and the job-id contract to drift -- and the one that drifts is
 * always the one nobody is looking at.
 * ==================================================================================== */

/**
 * Launch a long job fully detached and return its id for polling.
 *
 * Every FD is redirected because PHP-FPM will otherwise hold the request open until the
 * child closes stdout, which for a multi-gigabyte backup means an admin page that appears
 * to hang for minutes.
 */
function startDetachedJob($cmd) {
    $jobId        = bin2hex(random_bytes(8));
    $progressFile = "/tmp/phv_job_{$jobId}.log";
    $doneFile     = "/tmp/phv_job_{$jobId}.done";
    touch($progressFile);

    $shell = "nohup bash -c '($cmd) > " . escapeshellarg($progressFile)
           . " 2>&1; echo \$? > " . escapeshellarg($doneFile) . "' > /dev/null 2>&1 < /dev/null &";
    exec($shell);

    return ['success' => true, 'jobId' => $jobId];
}

function startManualBackupJob($world, $compression = '') {
    if (!$world) return ['success' => false, 'error' => 'World name required'];
    // Anything not in the known set is dropped rather than passed through: this string
    // reaches a shell.
    if (!in_array($compression, ['none', 'gzip', 'zstd'], true)) $compression = '';

    $compArg = $compression ? ' ' . escapeshellarg($compression) : '';
    return startDetachedJob(
        "/opt/stateless/engine/tools/worldBackup " . escapeshellarg($world) . " manual" . $compArg);
}

function startRestoreBackupJob($backupId) {
    $backupId = (int)$backupId;
    if ($backupId <= 0) return ['success' => false, 'error' => 'Valid backup ID required'];
    return startDetachedJob("/opt/stateless/engine/tools/worldRestore " . escapeshellarg($backupId));
}

function dismissAccessSwitchNoticeJson($pdo) {
    $stmt = $pdo->prepare("UPDATE settings SET accessSwitchNoticeShown = 1");
    $result = $stmt->execute();

    echo json_encode([
        'success' => $result ? true : false,
        'message' => $result ? 'Access switch notice dismissed' : 'Failed to dismiss notice'
    ]);
}

?>
