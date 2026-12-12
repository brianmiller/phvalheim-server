<?php
$settingsPage = defined('PHV_SETTINGS_PAGE') && PHV_SETTINGS_PAGE;
include '/opt/stateless/nginx/www/includes/config_env_puller.php';
include '/opt/stateless/nginx/www/includes/phvalheim-frontend-config.php';
include '../includes/db_sets.php';
include '../includes/db_gets.php';
# Absolute + require_once: a relative include would redeclare its functions fatally.
require_once '/opt/stateless/nginx/www/includes/whatsnew.php';
require_once '/opt/stateless/nginx/www/includes/hugin.php';
# For modConfigPendingLabels() in the worlds loop below. Without this the dashboard -- the
# admin UI's front page -- dies with "Call to undefined function" before rendering anything.
require_once '/opt/stateless/nginx/www/includes/modconfigs.php';

// Release notes, resolved up here because the header button (rendered long before the modal)
// has to know whether there is anything to open.
//
// $whatsNewAuto -- unseen notes, which auto-open the modal once. Gated on setupComplete == 2
// so it queues BEHIND the setup wizard and the migration notice rather than stacking on top
// of them; dismissing those is what sets 2.
//
// $whatsNew -- what the modal actually contains. On an upgrade that is everything since the
// version last dismissed, which may span several releases. Otherwise it is the running
// version's notes alone: passing '' as the shown version is exactly the "never seen this
// before" case whatsNewSince() already handles, so there is no second code path to keep in
// step with it.
$whatsNewAuto = ($setupComplete == 2)
    ? whatsNewSince($whatsNewShownVersion, $phvalheimVersion)
    : [];
$whatsNew = !empty($whatsNewAuto)
    ? $whatsNewAuto
    : whatsNewSince('', $phvalheimVersion);

// Redirect to setup wizard if fresh install (but not for upgrades)
if ($setupComplete === 0) {
    $worldCheck = $pdo->query("SELECT COUNT(*) FROM worlds")->fetchColumn();
    if ((int)$worldCheck > 0) {
        // Upgrade in progress — engine migration hasn't completed yet
        // Show a brief auto-refreshing page instead of the setup wizard
        http_response_code(200);
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<meta http-equiv="refresh" content="3">';
        echo '<link rel="icon" type="image/svg+xml" href="/images/phvalheim_favicon.svg">';
        echo '<link rel="stylesheet" href="/css/phvalheimStyles.css">';
        echo '<style>@keyframes pulse{0%,100%{opacity:1}50%{opacity:.4}}.startup-logo{animation:pulse 2s ease-in-out infinite}</style>';
        echo '</head>';
        echo '<body style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:var(--bg-primary);color:var(--text-primary);">';
        echo '<div style="text-align:center;max-width:400px;padding:2rem;">';
        echo '<img src="/images/phvalheim_favicon.svg" class="startup-logo" style="width:64px;height:64px;margin-bottom:1.5rem;" alt="PhValheim">';
        echo '<h2 style="margin-bottom:0.75rem;">Migrating Settings&hellip;</h2>';
        echo '<p style="color:var(--text-muted);">PhValheim is upgrading your configuration. This page will refresh automatically.</p>';
        echo '</div></body></html>';
        exit;
    }
    header('Location: setup.php');
    exit;
}

// Handle world actions via traditional GET (preserving existing behavior)
if (!$settingsPage && !empty($_GET['delete_world'])) {
    $world = $_GET['delete_world'];
    deleteWorld($pdo, $world);
    header('Location: /');
    exit;
}

if (!$settingsPage && !empty($_GET['stop_world'])) {
    $world = $_GET['stop_world'];
    stopWorld($pdo, $world);
    header('Location: /');
    exit;
}

if (!$settingsPage && !empty($_GET['start_world'])) {
    $world = $_GET['start_world'];
    startWorld($pdo, $world);
    header('Location: /');
    exit;
}

if (!$settingsPage && !empty($_GET['update_world'])) {
    $world = $_GET['update_world'];
    updateWorld($pdo, $world);
    header('Location: /');
    exit;
}


// Per-source manual sync, from the Sync panel's individual buttons.
// HTTP(S) detector
if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == "https") {
    $httpScheme = "https";
} else {
    $httpScheme = "http";
}

// Time now with server timezone
$timeNow = date("Y-m-d H:i:s T");
$serverTimezone = date_default_timezone_get();

// Get initial world data for page load
function getWorldsData($pdo, $gameDNS, $phvalheimHost, $httpScheme) {
    // player_count / update_* travel with the world row because BOTH the server-rendered
    // table and the 5-second poll's JS template draw them. Adding them to only one reader
    // means the count appears on load and vanishes at the first refresh.
    $stmt = $pdo->query("SELECT status, mode, name, port, external_endpoint, seed, autostart, beta, date_updated, IFNULL(vanilla,0) AS vanilla, password, IFNULL(player_count,0) AS player_count, player_count_at, IFNULL(player_count_source,'none') AS player_count_source, IFNULL(update_available_game,0) AS update_available_game, IFNULL(update_available_mods,0) AS update_available_mods, IFNULL(update_state,'idle') AS update_state, update_phase, IFNULL(update_mods_list,'') AS update_mods_list FROM worlds ORDER BY name");
    $worlds = [];

    foreach ($stmt as $row) {
        // Built by phvBuildLaunchString() in db_gets.php, which all three callers now share.
        // This used to be a hand-assembled copy kept in step by comment; the Companion's
        // crossplay fields made that a third place to forget.
        $vanilla = (int)$row['vanilla'];
        // The REAL password for any world as of 2.53 -- see the note on getLaunchString() in
        // db_gets.php. The "hammertime" literal that used to go out for modded worlds would
        // now pre-fill the WRONG password through the Companion.
        $password = $row['password'] ?: "";
        list($lsCrossplay, $lsJoinCode) =
            phvLaunchCrossplayFields($pdo, $row['name'], $row['mode'] === 'running');
        $launchString = phvBuildLaunchString($row['name'], $password, $gameDNS, $row['port'],
                                             $phvalheimHost, $httpScheme, $vanilla,
                                             $lsCrossplay, $lsJoinCode, phvWorldOverlay($pdo, $row['name'])['disabled']);

        // A vanilla world has no client payload and no BepInEx, so phvalheim:// is
        // meaningless for it -- handing that link to the client makes it try to sync mods
        // that do not exist. Join it the way the public card does.
        //
        // This used to be an unconditional +connect, which is wrong for a crossplay world:
        // crossplay opens a PlayFab server that cannot be joined by IP at all, so the button
        // failed silently. getVanillaJoinInfo() follows the RUNNING backend and is shared with
        // the public card, so the two can no longer disagree.
        // A MODDED world keeps its phvalheim:// link even with crossplay on (2.53) -- the
        // client still has to install the mods, and the connect step was never its job.
        // getModdedJoinInfo() adds the join code so the button can say how to finish.
        $isRunning = ($row['mode'] === 'running');
        $joinInfo = $vanilla
            ? getVanillaJoinInfo($pdo, $row['name'], $gameDNS, $row['port'], $isRunning)
            : getModdedJoinInfo($pdo, $row['name'], $launchString, $isRunning);

        $worlds[] = [
            // May be NULL: a crossplay world that is up but has not registered its lobby yet
            // has no code to pass. Both render paths show a non-link state for that.
            'launchHref' => $joinInfo['href'],
            'launchPlayfab' => $joinInfo['playfab'],
            'launchJoinCode' => $joinInfo['joinCode'],
            'name' => $row['name'],
            'status' => $row['status'],
            'mode' => $row['mode'],
            'port' => $row['port'],
            'endpoint' => $row['external_endpoint'],
            'seed' => $row['seed'],
            'autostart' => (int)$row['autostart'],
            'beta' => (int)$row['beta'],
            'vanilla' => $vanilla,
            'launchString' => $launchString,
            'modCount' => getTotalModCountOfWorld($pdo, $row['name']),
            // Saved settings that Valheim will not see until the world restarts. Empty for a
            // stopped world -- there is nothing running for them to be pending against.
            //
            // TWO sources, merged into one badge: the launch options Valheim was handed, and
            // the mod settings its plugins were handed. Kept as separate checks because they
            // are mirrored against different files -- see modConfigPendingLabels().
            'restartPending' => array_merge(
                worldRestartPending($pdo, $row['name'], $isRunning),
                modConfigPendingLabels($pdo, $row['name'], $isRunning)),
            'dateUpdated' => $row['date_updated'],
            // The comment at the top of this function promised these travel with the row,
            // and the SELECT fetched them -- but this literal never copied them, so the
            // server-rendered PLAYERS/UPDATE items (and, in 2.58, the pill count and the
            // Settings badge) were empty on every page load and only appeared when the 5s
            // poll's JSON arrived. Found by a test that read the served HTML instead of the
            // page after a poll (2026-10-23).
            'player_count' => (int)$row['player_count'],
            'player_count_at' => $row['player_count_at'],
            'player_count_source' => $row['player_count_source'],
            'update_available_game' => (int)$row['update_available_game'],
            'update_available_mods' => (int)$row['update_available_mods'],
            'update_state' => $row['update_state'],
            'update_mods_list' => (string)($row['update_mods_list'] ?? ''),
        ];
    }

    return $worlds;
}

if (!defined('PHV_PLAYER_GLYPH')) define('PHV_PLAYER_GLYPH', '<svg class="status-players-glyph" viewBox="0 0 16 16" width="10" height="10" aria-hidden="true"><circle cx="8" cy="4.5" r="3" fill="currentColor"/><path d="M2 14.5c0-3.3 2.7-5.5 6-5.5s6 2.2 6 5.5z" fill="currentColor"/></svg>');

$worlds = getWorldsData($pdo, $gameDNS, $phvalheimHost, $httpScheme);
$runningCount = count(array_filter($worlds, fn($w) => $w['mode'] === 'running'));
$totalCount = count($worlds);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $settingsPage ? 'Server Settings · ' : '' ?>PhValheim Admin</title>
    <link rel="icon" type="image/svg+xml" href="/images/phvalheim_favicon.svg">
    <link rel="stylesheet" type="text/css" href="/css/bootstrap.min.css">
    <link rel="stylesheet" type="text/css" href="/css/phvalheimStyles.css?v=<?php echo time()?>">
    <script type="text/javascript" charset="utf8" src="/js/jquery-3.6.0.js"></script>
    <script type="text/javascript" charset="utf8" src="/js/bootstrap.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<?php if ($settingsPage): ?>
    <link rel="stylesheet" href="/css/server-settings.css?v=<?= filemtime(__DIR__ . '/../css/server-settings.css') ?>">
    <script defer src="/js/server-settings.js?v=<?= filemtime(__DIR__ . '/../js/server-settings.js') ?>"></script>
    <?php endif; ?>
</head>
<body class="<?= $settingsPage ? 'server-settings-page' : '' ?>">
    <div class="admin-layout">
        <!-- Sidebar -->
        <aside class="admin-sidebar" id="sidebar">
            <div class="sidebar-header">
                <div class="sidebar-logo"><img src="/images/phvalheim_favicon.svg" alt="PhValheim" style="width:100%;height:100%;"></div>
                <span class="sidebar-title">PhValheim</span>
            </div>

            <nav class="sidebar-nav">
                <div class="nav-section">
                    <div class="nav-section-title">Main</div>
                    <a href="/" class="nav-item<?= $settingsPage ? '' : ' active' ?>">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>
                        </svg>
                        Dashboard
                    </a>
                    <a href="new_world.php" class="nav-item">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6v6m0 0v6m0-6h6m-6 0H6"/>
                        </svg>
                        Add World
                    </a>
                    <?php
                    // The migration review's PERMANENT door. Rendered only while there is
                    // something parked to review, and it disappears once the operator has
                    // cleared it -- but while it exists it is always here, not only in a
                    // one-shot notice they can dismiss and never find again.
                    // Counted with glob() rather than by asking the report: this runs on every
                    // dashboard render and the report shells out a parser per unaccounted file.
                    // Also counted PER WORLD, because the review is offered as a gate in front
                    // of Mods / Start / Settings and that gate must only fire for a world that
                    // actually has something parked.
                    $cfgMigPending = 0;
                    $cfgMigByWorld = [];
                    foreach (glob('/opt/stateful/games/valheim/worlds/*/custom_configs*/.imported-pre-2.55/*.cfg') ?: [] as $__f) {
                        $cfgMigPending++;
                        // .../worlds/<world>/custom_configs*/.imported-pre-2.55/<file>
                        $__w = basename(dirname(dirname(dirname($__f))));
                        $cfgMigByWorld[$__w] = ($cfgMigByWorld[$__w] ?? 0) + 1;
                    }
                    ?>
                    <?php if ($cfgMigPending > 0): ?>
                    <a href="#" onclick="showConfigMigration(); return false;" class="nav-item" data-nav="cfg-migration">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10a2 2 0 002 2h12a2 2 0 002-2V9a2 2 0 00-2-2h-5l-2-2H6a2 2 0 00-2 2z"/>
                        </svg>
                        Config Migration
                        <span class="mods-count-badge"><?php echo $cfgMigPending; ?></span>
                    </a>
                    <?php endif; ?>
                </div>

                <?php // Sidebar groups (2.56): Main is the work, Server is the server's own
                      // state (health, logs, settings), Tools are the raw doors (supervisor,
                      // database, files). Logs had a section of its own with one entry, and
                      // Server Health and Server Settings sat among the raw tools. ?>
                <div class="nav-section">
                    <div class="nav-section-title">Server</div>
                    <a href="logs.php" target="_blank" class="nav-item" id="logsNavItem" title="Activity and log files">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                        </svg>
                        Logs
                        <span id="logsNavBadge" style="display:none; margin-left:auto; min-width:1.3rem; padding:0 0.4rem; border-radius:999px; font-size:0.7rem; font-weight:700; line-height:1.3rem; text-align:center; color:#fff; background:var(--warning);"></span>
                    </a>
                    <a href="#" onclick="showServerHealthModal(); return false;" class="nav-item" data-nav="server-health">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4.5 12.75l6 6 9-13.5"/>
                        </svg>
                        Server Health
                        <span id="healthNavBadge" style="display:none; margin-left:auto; min-width:1.3rem; padding:0 0.4rem; border-radius:999px; font-size:0.7rem; font-weight:700; line-height:1.3rem; text-align:center; color:#fff; background:var(--warning);"></span>
                    </a>
                    <a href="#" onclick="showRemoteAccessModal(); return false;" class="nav-item" data-nav="remote-access">
                        <svg class="nav-icon" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a17 17 0 010 18 17 17 0 010-18z"/></svg>
                        <span>Remote Access</span>
                    </a>
                    <a href="settings.php" class="nav-item<?= $settingsPage ? ' active' : '' ?>">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/>
                        </svg>
                        Server Settings
                    </a>
                </div>

                <div class="nav-section">
                    <div class="nav-section-title">Tools</div>
                    <?php // Hugin's Vibes (2.59) -- FIRST in Tools by design; docs/HUGINS-VIBES-DESIGN.md 11.
                          // Its own page like the other tools. The dot lights while a Vibes job runs. ?>
                    <a href="hugins_vibes.php" target="_blank" class="nav-item nav-item-vibes" data-nav="hugins-vibes" title="Vibe code Valheim mods with Hugin, build them here, and publish them to your own mod catalogue">
                        <?php echo huginSvg('idle ai-btn-hugin', 20); ?>
                        Hugin&rsquo;s Vibes
                        <span id="vibesNavDot" class="vibes-nav-dot" style="display:none;" title="Hugin is working on a Vibe"></span>
                    </a>
                    <a href="fileBrowser.php" target="_blank" class="nav-item">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z"/>
                        </svg>
                        File Browser
                    </a>
                    <a href="gridphp/" target="_blank" class="nav-item" onclick="return confirm('I hope you know what you\'re doing. \nAre you sure?')">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"/>
                        </svg>
                        Database Browser
                    </a>
                    <a href="/supervisor/" target="_blank" class="nav-item">
                        <svg class="nav-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                        </svg>
                        Supervisor
                    </a>
<?php
                    # The manual catalogue-sync nav item lived here until 2.43: a
                    # warning-coloured button with a confirm dialog, a spinner and a stop
                    # button, because the old sync was a 12-hourly job that ran for hours and
                    # could be left half-finished.
                    #
                    # None of that holds now. A sync of an unchanged catalogue is about two
                    # seconds, it runs hourly on its own, and Sync & Maintenance shows live
                    # per-catalogue state with its own per-source sync link. A prominent
                    # manual trigger for a job needing no intervention was an invitation to
                    # interrupt something harmless.
                    #
                    # PHP comment, not HTML: an HTML comment would ship this to every page
                    # load, and the removed identifiers would keep turning up in the served
                    # markup for anyone grepping to check they were gone.
?>
                </div>
                <div class="nav-section">
                    <div class="nav-section-title">Help</div>
                    <a href="https://brianmiller.github.io/phvalheim-server/" target="_blank" rel="noopener noreferrer" class="nav-item" title="PhValheim Field Guide — setup, worlds, mods and players">
                        <svg class="nav-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M12 5v15M3 4c3-1 6-1 9 1 3-2 6-2 9-1v15c-3-1-6-1-9 1-3-2-6-2-9-1V4Z"/></svg>
                        Field Guide
                    </a>
                </div>
            </nav>

            <!-- Footer with social links -->
            <div class="admin-footer">
                <a href="https://github.com/brianmiller/phvalheim-server" target="_blank" rel="noopener" class="social-link" title="View on GitHub">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M12 0c-6.626 0-12 5.373-12 12 0 5.302 3.438 9.8 8.207 11.387.599.111.793-.261.793-.577v-2.234c-3.338.726-4.033-1.416-4.033-1.416-.546-1.387-1.333-1.756-1.333-1.756-1.089-.745.083-.729.083-.729 1.205.084 1.839 1.237 1.839 1.237 1.07 1.834 2.807 1.304 3.492.997.107-.775.418-1.305.762-1.604-2.665-.305-5.467-1.334-5.467-5.931 0-1.311.469-2.381 1.236-3.221-.124-.303-.535-1.524.117-3.176 0 0 1.008-.322 3.301 1.23.957-.266 1.983-.399 3.003-.404 1.02.005 2.047.138 3.006.404 2.291-1.552 3.297-1.23 3.297-1.23.653 1.653.242 2.874.118 3.176.77.84 1.235 1.911 1.235 3.221 0 4.609-2.807 5.624-5.479 5.921.43.372.823 1.102.823 2.222v3.293c0 .319.192.694.801.576 4.765-1.589 8.199-6.086 8.199-11.386 0-6.627-5.373-12-12-12z"/>
                    </svg>
                </a>
                <a href="https://discord.gg/8RMMrJVQgy" target="_blank" rel="noopener" class="social-link" title="Join our Discord">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M20.317 4.37a19.791 19.791 0 0 0-4.885-1.515.074.074 0 0 0-.079.037c-.21.375-.444.864-.608 1.25a18.27 18.27 0 0 0-5.487 0 12.64 12.64 0 0 0-.617-1.25.077.077 0 0 0-.079-.037A19.736 19.736 0 0 0 3.677 4.37a.07.07 0 0 0-.032.027C.533 9.046-.32 13.58.099 18.057a.082.082 0 0 0 .031.057 19.9 19.9 0 0 0 5.993 3.03.078.078 0 0 0 .084-.028 14.09 14.09 0 0 0 1.226-1.994.076.076 0 0 0-.041-.106 13.107 13.107 0 0 1-1.872-.892.077.077 0 0 1-.008-.128 10.2 10.2 0 0 0 .372-.292.074.074 0 0 1 .077-.01c3.928 1.793 8.18 1.793 12.062 0a.074.074 0 0 1 .078.01c.12.098.246.198.373.292a.077.077 0 0 1-.006.127 12.299 12.299 0 0 1-1.873.892.077.077 0 0 0-.041.107c.36.698.772 1.362 1.225 1.993a.076.076 0 0 0 .084.028 19.839 19.839 0 0 0 6.002-3.03.077.077 0 0 0 .032-.054c.5-5.177-.838-9.674-3.549-13.66a.061.061 0 0 0-.031-.03zM8.02 15.33c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.956-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.956 2.418-2.157 2.418zm7.975 0c-1.183 0-2.157-1.085-2.157-2.419 0-1.333.955-2.419 2.157-2.419 1.21 0 2.176 1.096 2.157 2.42 0 1.333-.946 2.418-2.157 2.418z"/>
                    </svg>
                </a>
                <span class="footer-version">v<?php echo $phvalheimVersion; ?></span>
            </div>
        </aside>

        <!-- Mobile Sidebar Toggle -->
        <button class="sidebar-toggle" onclick="document.getElementById('sidebar').classList.toggle('show')">
            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
            </svg>
        </button>

        <!-- Main Content -->
        <main class="admin-main">
            <header class="admin-header">
                <button class="sidebar-collapse-btn" id="sidebarCollapseBtn" onclick="toggleSidebarCollapse()" title="Toggle sidebar">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" class="collapse-icon">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/>
                    </svg>
                </button>
                <h1>PhValheim Administrator Interface</h1>
                <div class="header-actions">
                    <div id="remoteConnectionPills" class="ra-header-connections" role="group" aria-label="Public website connections"></div>
<?php
                    // 2.45: no longer hidden until a credential exists. The panel's
                    // health scan is deterministic PHP and needs no provider at all, so
                    // hiding the entry point meant the one operator who most needed the
                    // diagnostics -- the one who had configured nothing -- could not
                    // reach them.
                    ?>
                    <button class="ai-helper-btn" id="aiHelperBtn" onclick="toggleAiPanel()" title="Ask Hugin">
                        <?php echo huginSvg('idle ai-btn-hugin', 20); ?>
                        Ask Hugin
                    </button>
                    <?php // Hidden when this version ships no notes, so the button can never
                          // open nothing. check-whatsnew.sh makes that impossible for a real
                          // release, but a work-in-progress version bump hits it. ?>
                    <?php if (!empty($whatsNew)): ?>
                    <?php // Icon only. The label is on title/aria-label rather than on screen,
                          // so the control still announces itself to a screen reader and on
                          // hover without taking header width from the things that need it. ?>
                    <button class="whatsnew-btn" id="whatsNewBtn" onclick="openWhatsNew()"
                            aria-label="What's New in v<?php echo htmlspecialchars($phvalheimVersion); ?>"
                            title="What's New in v<?php echo htmlspecialchars($phvalheimVersion); ?>">
                        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                        </svg>
                    </button>
                    <?php endif; ?>
                    <span class="live-indicator">
                        <span class="live-indicator-dot"></span>
                        Live
                    </span>
                    <span class="header-time" id="currentTime"><?php echo $timeNow; ?></span>
                </div>
            </header>

            <?php
            // Check for missing critical configuration
            $missingSettings = [];
            if (empty($steamAPIKey)) $missingSettings[] = 'Steam API Key';
            if (empty($gameDNS)) $missingSettings[] = 'Game DNS';
            if (empty($basePort)) $missingSettings[] = 'Base Port';
            ?>
            <!-- Server health (2.56). Filled by fetchServerHealth() from adminAPI.php?action=getServerHealth;
                 shows only checks that need attention, and stays hidden while every check is OK.
                 The "Critical Configuration Missing" banner that was here is the first of those checks. -->
            <div id="serverHealthStrip" style="display:none; margin: 0.75rem 0; padding: 0.75rem 1.1rem 0.4rem; background: var(--bg-secondary); border: 1px solid var(--border-color); border-radius: 8px;"></div>

            <?php if ($settingsPage): ?>
            <section class="settings-page" id="serverSettingsOverlay" aria-label="Server Settings">
                <div class="settings-heading"><div><p class="settings-eyebrow">Administration</p><h2>Server Settings</h2><p>Configure your server, your players’ experience, and everyday maintenance.</p></div>
                    <a href="https://brianmiller.github.io/phvalheim-server/" target="_blank" rel="noopener">Field Guide ↗</a></div>
                <div id="serverSettingsBody" aria-live="polite">Loading settings…</div>
                <noscript>JavaScript is required to edit server settings.</noscript>
            </section>
            <?php else: ?>
            <!-- Stats Cards -->
            <div class="stats-grid" id="statsGrid">
                <div class="stat-card">
                    <div class="stat-icon worlds">
                        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/>
                        </svg>
                    </div>
                    <div class="stat-content">
                        <div class="stat-label">Worlds</div>
                        <div class="stat-value" id="statWorlds"><?php echo $runningCount; ?> / <?php echo $totalCount; ?></div>
                        <div class="stat-subtext">running / total</div>
                    </div>
                </div>

                <div class="stat-card stat-card-chart">
                    <div class="stat-card-top">
                        <div class="stat-icon memory">
                            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 6v12a1 1 0 001 1h14a1 1 0 001-1V6M4 6l1-2h14l1 2M8 10v4m4-4v4m4-4v4"/>
                            </svg>
                        </div>
                        <div class="stat-content">
                            <div class="stat-label">Memory</div>
                            <div class="stat-value" id="statMemory"><?php echo getUsedMemory(); ?></div>
                            <div class="stat-subtext" id="statMemoryDetail">of <?php echo getTotalMemory(); ?> total</div>
                        </div>
                    </div>
                    <div class="stat-chart-container">
                        <canvas id="memoryChart"></canvas>
                    </div>
                </div>

                <div class="stat-card stat-card-chart">
                    <div class="stat-card-top">
                        <div class="stat-icon cpu">
                            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/>
                            </svg>
                        </div>
                        <div class="stat-content">
                            <div class="stat-label">CPU</div>
                            <div class="stat-value" id="statCpu"><?php echo getCpuUtilization($pdo); ?></div>
                            <div class="stat-subtext" id="statCpuModel"><?php echo getCpuModel($pdo); ?></div>
                        </div>
                    </div>
                    <div class="stat-chart-container">
                        <canvas id="cpuChart"></canvas>
                    </div>
                </div>

                <div class="stat-card" id="storageCard">
                    <div class="stat-icon disk" id="storageIcon">
                        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4"/>
                        </svg>
                    </div>
                    <div class="stat-content" id="storageContent" style="flex:1;min-width:0;">
                        <div class="stat-label">Storage</div>
                        <div id="storageVolumes" style="margin-top:0.25rem;">
                            <div class="stat-subtext">Loading...</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Worlds Table -->
            <div class="dashboard-card">
                <div class="card-header">
                    <h2 class="card-title">
                        <svg class="card-title-icon" width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 12a9 9 0 01-9 9m9-9a9 9 0 00-9-9m9 9H3m9 9a9 9 0 01-9-9m9 9c1.657 0 3-4.03 3-9s-1.343-9-3-9m0 18c-1.657 0-3-4.03-3-9s1.343-9 3-9m-9 9a9 9 0 019-9"/>
                        </svg>
                        Worlds
                    </h2>
                    <a href="new_world.php" class="action-btn primary">+ Add World</a>
                </div>
                <div class="card-body no-padding">
                    <?php
                    // Separate worlds into online (any status except stopped) and offline (stopped)
                    $onlineWorlds = array_filter($worlds, fn($w) => $w['mode'] !== 'stopped');
                    $offlineWorlds = array_filter($worlds, fn($w) => $w['mode'] === 'stopped');

                    // Sort offline worlds by date_updated (most recent first)
                    usort($offlineWorlds, function($a, $b) {
                        return strtotime($b['dateUpdated'] ?? '1970-01-01') - strtotime($a['dateUpdated'] ?? '1970-01-01');
                    });

                    $onlineCount = count($onlineWorlds);
                    $offlineCount = count($offlineWorlds);

                    // Map mode to display text
                    $modeDisplayMap = [
                        'running' => 'Running',
                        'stopped' => 'Stopped',
                        'create' => 'Creating',
                        'update' => 'Updating',
                        'delete' => 'Deleting',
                        'start' => 'Starting',
                        'stop' => 'Stopping',
                        'starting' => 'Starting',
                        'stopping' => 'Stopping',
                        'backup' => 'Backup',
                        // 2.55. Both the command and the in-flight state, mapped to one label
                        // so the operator sees a single word rather than two. The JS copy of
                        // this map below and the .status-badge rules in phvalheimStyles.css
                        // need every mode listed here -- 2.53 shipped a bug that was exactly
                        // a third caller nobody updated.
                        'repackage' => 'Repackaging',
                        'repackaging' => 'Repackaging',
                        // The in-flight twins of create/update, and the engine's terminal
                        // "a human should look at this" state. All three were MISSING, and
                        // the fallback below is the raw column value -- so a world the engine
                        // had set to 'updating' showed a pulsing lowercase "updating" pill
                        // with no capital letter and no explanation. That is precisely what
                        // the operator whose container restarted mid-update reported as
                        // "stuck updating". The mode is now cleared at boot by
                        // reconcileStrandedWorlds(), but it is still a legitimate live state
                        // for the minutes an update actually takes, so it needs a label.
                        'creating' => 'Creating',
                        'updating' => 'Updating',
                        'broken' => 'Needs attention'
                    ];
                    ?>
                    <?php
                    // An update in flight owns the status pill. worlds.mode only reads 'backup'
                    // for the brief window worldBackup itself holds it, so without this the row
                    // said "Running" through the stop, the Steam download and the mod rebuild --
                    // an operator could see an update happening in the Updates tab and nothing at
                    // all on the row they were actually looking at.
                    //
                    // Maps onto modes that already have a badge style and a display label; this
                    // invents no new pill.
                    function phaseToMode($phase) {
                        switch ($phase) {
                            case 'backup':   return 'backup';
                            case 'stopping': return 'stopping';
                            case 'starting': return 'starting';
                            case 'game':
                            case 'mods':     return 'update';
                        }
                        return '';
                    }

                    function effectiveMode($world) {
                        if (($world['update_state'] ?? '') === 'updating' && !empty($world['update_phase'])) {
                            $m = phaseToMode($world['update_phase']);
                            if ($m !== '') return $m;
                        }
                        return $world['mode'];
                    }

                    // 2.58: the player count rides in the Status pill and an available update rides
                    // on the Settings button (its tab lives there), so the Resources cell holds the
                    // two readouts that ARE resources -- memory and tick health -- and a running row
                    // is the same height as a stopped one. PLAYERS and UPDATE used to be a third and
                    // fourth stacked item there: 82px and 105px rows next to 60px stopped ones, and
                    // the table reflowed on every start and stop. Measured 2026-10-23, 1500px wide.
                    // The JS twins (playersPillHtml / updateBadgeHtml below the row template) must
                    // stay in step: the 5-second poll replaces every row.
                    function playersPillHtml($world) {
                        // RUNNING only. A world mid-update sits in the online section with its last
                        // observation still on the row, and the pill showed that count under an
                        // "Updating" label (the maintainer, 2026-10-23). The count means nothing
                        // unless the server is up.
                        if (($world['mode'] ?? '') !== 'running') return '';
                        $pcAt = $world['player_count_at'] ?? null;
                        if (!$pcAt) return '';
                        // The count is the dedicated server's own roster, written by the PhValheim
                        // Companion and read by playerMonitor every two minutes. The title says where it
                        // came from and when, so a two-minute-old figure is never mistaken for live.
                        $n = (int)$world['player_count'];
                        $title = $n . ' player' . ($n === 1 ? '' : 's') . ' online. Reported by the PhValheim Companion running on this world\'s server. Last read ' . htmlspecialchars($pcAt) . ' (source: ' . htmlspecialchars($world['player_count_source'] ?? 'none') . '); refreshed every two minutes.';
                        return '<span class="status-players world-players-value" title="' . $title . '" aria-label="' . $n . ' players online">' . PHV_PLAYER_GLYPH . $n . '</span>';
                    }
                    // The glyph that marks the pill's number as a PLAYER count (2.58): "Running · 0" said
                    // nothing about what the 0 was. One literal, used by the PHP render and its JS twin.
                    function updateBadgeHtml($world) {
                        $game = !empty($world['update_available_game']) ? 1 : 0;
                        $mods = (int)($world['update_available_mods'] ?? 0);
                        if (!$game && !$mods) return '';
                        $what = [];
                        if ($game) $what[] = 'Valheim server';
                        if ($mods) $what[] = $mods . ' mod' . ($mods === 1 ? '' : 's');
                        $state = (($world['update_state'] ?? '') === 'pending') ? 'Update pending' : 'Update available';
                        // The mods by name (2.58): a bare "1" told the operator nothing about WHICH
                        // mod. updateChecker.py writes one "name installed -> available" per line.
                        $list = trim((string)($world['update_mods_list'] ?? ''));
                        $title = $state . ': ' . implode(', ', $what) . '.'
                            . ($list !== '' ? "\n" . htmlspecialchars($list, ENT_QUOTES) : '')
                            . "\nOpen Settings &rarr; Updates for this world.";
                        return '<span class="update-badge" title="' . $title . '">' . ($game + $mods) . '</span>';
                    }
                    ?>
                    <div class="table-responsive">
                        <table class="worlds-table" id="worldsTable">
                            <!-- Active Worlds Section -->
                            <tbody id="onlineWorldsHeader">
                                <tr class="worlds-section-header" onclick="toggleWorldsSection('online')" id="onlineSectionHeader">
                                    <td colspan="7">
                                        <div class="worlds-section-toggle">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                            </svg>
                                            Active Worlds
                                            <span class="worlds-section-count online" id="onlineWorldsCount"><?php echo $onlineCount; ?></span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <!-- Scrollable active worlds container -->
                        <div id="onlineWorldsWrapper" class="worlds-scroll-wrapper">
                            <table class="worlds-table">
                                <thead>
                                    <tr>
                                        <th>Status</th>
                                        <th>World</th>
                                        <th>Actions</th>
                                        <th>Resources</th>
                                    </tr>
                                </thead>
                                <tbody id="onlineWorldsBody" class="worlds-section-body">
                                    <?php foreach ($onlineWorlds as $world): ?>
                                    <?php $effMode = effectiveMode($world); $modeDisplay = $modeDisplayMap[$effMode] ?? $effMode; ?>
                                    <tr data-world="<?php echo htmlspecialchars($world['name']); ?>" data-section="online">
                                        <td>
                                            <span class="status-badge <?php echo $effMode; ?>">
                                                <span class="status-dot"></span>
                                                <?php echo $modeDisplay; ?><?php echo playersPillHtml($world); ?>
                                            </span>
                                            <?php if ($world['beta']): ?>
                                            <span class="status-badge" style="background: rgba(248,113,113,0.15); color: var(--danger); margin-left: 0.25rem;">BETA</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="world-name"><?php echo htmlspecialchars($world['name']); ?></span>
                                            <?php // Saved settings Valheim has not seen yet. Named, not just flagged:
                                                  // "restart pending" alone leaves you guessing which change is waiting. ?>
                                            <?php if (!empty($world['restartPending'])): ?>
                                            <span class="restart-pending-badge"
                                                  title="Saved, but not applied until the world restarts: <?php echo htmlspecialchars(implode(', ', $world['restartPending'])); ?>">restart
                                                pending</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="action-group">
                                                <?php if ($world['mode'] === 'running'): ?>
                                                <?php if ($world['launchHref'] === NULL): ?>
                                                <?php // No launch link. TWO different worlds land here and they need
                                                      // different things said about them, which is what this branch got
                                                      // wrong: it showed "starting..." for both.
                                                      //
                                                      // A VANILLA crossplay world has href === NULL *permanently*, by
                                                      // design -- getVanillaJoinInfo() returns no href because there is
                                                      // no address to connect to and no Companion to join with (see
                                                      // docs/RELEASE-2.53-DESIGN.md section 13). Its join code is the
                                                      // ONLY way in, so hiding the code is the one thing this branch
                                                      // must not do. It used to, and the world sat on "starting..."
                                                      // forever while the modded worlds beside it showed their codes.
                                                      //
                                                      // The genuinely-waiting case is the same world in its first ~30s,
                                                      // before the lobby registers a code. That is the ONLY time
                                                      // "starting..." is true. ?>
                                                <?php // A real Launch button, matching the public page. It cannot start the
                                                      // game -- a crossplay world has no address and -joincode would land the
                                                      // player as "Odev (Developer)" -- so it opens the how-to-join modal with
                                                      // the code, which is the same thing Launch! does on the public card.
                                                      //
                                                      // data-joincode carries the code so the modal reads it at CLICK time; the
                                                      // 5s poll rewrites this row on every restart. ?>
                                                <?php if ($world['launchJoinCode'] !== NULL): ?>
                                                <a href="#" class="action-btn success" data-action="launch"
                                                   data-joincode="<?php echo htmlspecialchars($world['launchJoinCode'], ENT_QUOTES); ?>"
                                                   onclick="showJoinCodeModal(this); return false;"
                                                   title="Crossplay world: shows the join code and how to use it. There is no address to launch.">Launch</a>
                                                <span class="join-code-chip" data-action="joincode"
                                                      title="Crossplay join code. Enter it in Valheim's Join by code box.">code <?php echo htmlspecialchars($world['launchJoinCode']); ?></span>
                                                <?php else: ?>
                                                <?php // Starting: the world is up but its lobby has not registered a code
                                                      // yet. Show the pending CHIP as well as the label, the same way the
                                                      // modded branch below does. Without the chip there is nothing in the
                                                      // row to say a code is coming, so the cell looks like a world that
                                                      // simply has no join code -- and then one silently appears. ?>
                                                <span class="action-btn disabled" data-action="launch" title="Crossplay world: waiting for its join code. It usually appears within 30 seconds of the world starting.">Launch</span>
                                                <span class="join-code-chip pending" data-action="joincode"
                                                      title="Crossplay world: the lobby has not registered its join code yet. It usually appears within 30 seconds.">code waiting&hellip;</span>
                                                <?php endif; ?>
                                                <?php elseif (!empty($world['launchPlayfab'])): ?>
                                                <?php // MODDED + crossplay (2.53). The link still runs -- the client has to
                                                      // install the mods and inject BepInEx -- but it cannot connect, because
                                                      // a PlayFab server has no host:port and -joincode lands the player as
                                                      // "Odev (Developer)". So the button launches and the code sits beside
                                                      // it for the in-game "Join by code" box.
                                                      //
                                                      // The code is NULL for the ~30s before the lobby registers one. Show
                                                      // that as "waiting", never as an empty code: an operator who reads a
                                                      // blank chip as the code has been handed a wrong answer, not a pending
                                                      // one. Launching early is still useful, it installs the mods. ?>
                                                <a href="<?php echo htmlspecialchars($world['launchHref']); ?>" class="action-btn success" data-action="launch"
                                                   title="Installs mods and starts Valheim. This world is crossplay, so it cannot be joined by IP -- use Join by code in Valheim once it is running.">Launch</a>
                                                <?php if ($world['launchJoinCode'] !== NULL): ?>
                                                <span class="join-code-chip" data-action="joincode"
                                                      title="Crossplay join code. Enter it in Valheim's Join by code box -- QuickConnect's server entry cannot reach a crossplay world.">code <?php echo htmlspecialchars($world['launchJoinCode']); ?></span>
                                                <?php else: ?>
                                                <span class="join-code-chip pending" data-action="joincode"
                                                      title="Crossplay world: the lobby has not registered its join code yet. It usually appears within 30 seconds.">code waiting&hellip;</span>
                                                <?php endif; ?>
                                                <?php else: ?>
                                                <a href="<?php echo htmlspecialchars($world['launchHref']); ?>" class="action-btn success" data-action="launch">Launch</a>
                                                <?php endif; ?>
                                                <span class="action-btn disabled" data-action="start">Start</span>
                                                <a href="?stop_world=<?php echo urlencode($world['name']); ?>" class="action-btn" data-action="stop">Stop</a>
                                                <?php else: ?>
                                                <span class="action-btn disabled" data-action="launch">Launch</span>
                                                <span class="action-btn disabled" data-action="start">Start</span>
                                                <span class="action-btn disabled" data-action="stop">Stop</span>
                                                <?php endif; ?>
                                                <?php /* ONE Mods door, for a RUNNING world. Edit Mods / Configs / View N
                                                   were three buttons on one subject with three different availability
                                                   rules, and the row could not say which rule was greying which button.
                                                   The hub behind this button states both rules on its two cards: the mod
                                                   LIST rebuilds the modpack and needs the world stopped, a mod's CONFIG
                                                   only rewrites cfg files and repackages the payload, which accepts
                                                   mode IN ('running','stopped'). Keep this branch in step with the JS
                                                   modsButtonHtml() -- the server renders the row once and the 5-second
                                                   poll replaces it, so a button in only one of them flickers. */ ?>
                                                <?php if ($world['vanilla']): ?>
                                                <span class="action-btn disabled" data-action="mods" title="This is a vanilla world — it runs no mods. Turn off &quot;Vanilla world&quot; in Settings to add mods.">Mods</span>
                                                <?php else: ?>
                                                <a href="#" onclick="showModsHub('<?php echo htmlspecialchars($world['name'], ENT_QUOTES); ?>'); return false;" class="action-btn primary" data-action="mods">Mods <span class="mods-count-badge"><?php echo $world['modCount']; ?></span></a>
                                                <?php endif; ?>
                                                <?php /* 2.58: a RUNNING world can be updated from here. The engine has stopped,
                                                   updated and restarted a running world since 2.55; the row just never offered it.
                                                   The click opens a modal that says so (showUpdateWorldModal). In-flight modes
                                                   keep the button off. Keep in step with the JS twins (two templates + updateWorldRow). */ ?>
                                                <?php if ($world['mode'] === 'running'): ?>
                                                <a href="?update_world=<?php echo urlencode($world['name']); ?>" class="action-btn" data-action="update">Update</a>
                                                <?php else: ?>
                                                <span class="action-btn disabled" data-action="update">Update</span>
                                                <?php endif; ?>
                                                <a href="#" onclick="showSettingsModal('<?php echo htmlspecialchars($world['name']); ?>'); return false;" class="action-btn" data-action="settings">Settings<?php echo updateBadgeHtml($world); ?></a>
                                                <a href="#" onclick="window.open('world_logs.php?world=<?php echo urlencode($world['name']); ?>','worldLogs_<?php echo preg_replace('/[^A-Za-z0-9_]/', '_', $world['name']); ?>','resizable,height=820,width=1500'); return false;" class="action-btn" data-action="logs" title="PhValheim's activity on this world and the Valheim log">Logs</a>
                                                <span class="action-btn disabled" data-action="delete">Delete</span>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="world-resources" data-world="<?php echo htmlspecialchars($world['name']); ?>">
                                                <div class="world-resource-item">
                                                    <span class="resource-label">MEM</span>
                                                    <canvas class="world-mem-chart" width="60" height="20"></canvas>
                                                    <span class="resource-value world-mem-value">—</span>
                                                </div>
                                                <?php if (!$world['vanilla']): /* tick health comes from the TickMonitor BepInEx plugin, which a vanilla world does not run */ ?>
                                                <div class="world-resource-item">
                                                    <span class="resource-label">HEALTH</span>
                                                    <div class="world-load-bar" title="Server tick rate (target: 50 TPS). 45-50 = healthy, 35-44 = busy, below 35 = lagging. Low TPS means the server can't keep up with game updates.">
                                                        <div class="world-load-fill" style="width:0%"></div>
                                                    </div>
                                                    <span class="resource-value world-load-value">—</span>
                                                </div>
                                                <?php endif; ?>
                                                <?php /* players: in the Status pill; an update: on the Settings button (2.58) */ ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($onlineWorlds)): ?>
                                    <tr class="no-worlds-row" data-section="online">
                                        <td colspan="7" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">
                                            No online worlds
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <table class="worlds-table">
                            <!-- Offline Worlds Section -->
                            <tbody id="offlineWorldsHeader">
                                <tr class="worlds-section-header" onclick="toggleWorldsSection('offline')" id="offlineSectionHeader">
                                    <td colspan="7">
                                        <div class="worlds-section-toggle">
                                            <svg fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                            </svg>
                                            Offline Worlds
                                            <span class="worlds-section-count offline" id="offlineWorldsCount"><?php echo $offlineCount; ?></span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <!-- Scrollable offline worlds container -->
                        <div id="offlineWorldsWrapper" class="offline-worlds-scroll-wrapper">
                            <table class="worlds-table offline-worlds-table">
                                <thead>
                                    <tr>
                                        <th>Status</th>
                                        <th>World</th>
                                        <th>Actions</th>
                                        <th>Resources</th>
                                    </tr>
                                </thead>
                                <tbody id="offlineWorldsBody" class="worlds-section-body">
                                    <?php foreach ($offlineWorlds as $world): ?>
                                    <?php $modeDisplay = $modeDisplayMap[$world['mode']] ?? $world['mode']; ?>
                                    <tr data-world="<?php echo htmlspecialchars($world['name']); ?>" data-section="offline">
                                        <td>
                                            <span class="status-badge <?php echo $world['mode']; ?>">
                                                <span class="status-dot"></span>
                                                <?php echo $modeDisplay; ?>
                                            </span>
                                            <?php if ($world['beta']): ?>
                                            <span class="status-badge" style="background: rgba(248,113,113,0.15); color: var(--danger); margin-left: 0.25rem;">BETA</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="world-name"><?php echo htmlspecialchars($world['name']); ?></span>
                                        </td>
                                        <td>
                                            <div class="action-group">
                                                <span class="action-btn disabled" data-action="launch">Launch</span>
                                                <a href="?start_world=<?php echo urlencode($world['name']); ?>" class="action-btn success" data-action="start">Start</a>
                                                <span class="action-btn disabled" data-action="stop">Stop</span>
                                                <?php /* ONE Mods door, for a STOPPED world -- see the matching comment on
                                                   the online card above. Both cards in the hub are available here. */ ?>
                                                <?php if ($world['vanilla']): ?>
                                                <span class="action-btn disabled" data-action="mods" title="This is a vanilla world — it runs no mods. Turn off &quot;Vanilla world&quot; in Settings to add mods.">Mods</span>
                                                <?php else: ?>
                                                <a href="#" onclick="showModsHub('<?php echo htmlspecialchars($world['name'], ENT_QUOTES); ?>'); return false;" class="action-btn primary" data-action="mods">Mods <span class="mods-count-badge"><?php echo $world['modCount']; ?></span></a>
                                                <?php endif; ?>
                                                <a href="?update_world=<?php echo urlencode($world['name']); ?>" class="action-btn" data-action="update">Update</a>
                                                <a href="#" onclick="showSettingsModal('<?php echo htmlspecialchars($world['name']); ?>'); return false;" class="action-btn" data-action="settings">Settings<?php echo updateBadgeHtml($world); ?></a>
                                                <a href="#" onclick="window.open('world_logs.php?world=<?php echo urlencode($world['name']); ?>','worldLogs_<?php echo preg_replace('/[^A-Za-z0-9_]/', '_', $world['name']); ?>','resizable,height=820,width=1500'); return false;" class="action-btn" data-action="logs" title="PhValheim's activity on this world and the Valheim log">Logs</a>
                                                <a href="?delete_world=<?php echo urlencode($world['name']); ?>" class="action-btn danger" data-action="delete">Delete</a>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="world-resources" data-world="<?php echo htmlspecialchars($world['name']); ?>">
                                                <div class="world-resource-item">
                                                    <span class="resource-label">MEM</span>
                                                    <canvas class="world-mem-chart" width="60" height="20"></canvas>
                                                    <span class="resource-value world-mem-value">—</span>
                                                </div>
                                                <?php if (!$world['vanilla']): /* tick health comes from the TickMonitor BepInEx plugin, which a vanilla world does not run */ ?>
                                                <div class="world-resource-item">
                                                    <span class="resource-label">HEALTH</span>
                                                    <div class="world-load-bar" title="Server tick rate (target: 50 TPS). 45-50 = healthy, 35-44 = busy, below 35 = lagging. Low TPS means the server can't keep up with game updates.">
                                                        <div class="world-load-fill" style="width:0%"></div>
                                                    </div>
                                                    <span class="resource-value world-load-value">—</span>
                                                </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                    <?php if (empty($offlineWorlds)): ?>
                                    <tr class="no-worlds-row" data-section="offline">
                                        <td colspan="7" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">
                                            No offline worlds
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <table class="worlds-table" style="display: none;">
                            <?php if (empty($worlds)): ?>
                            <tbody>
                                <tr>
                                    <td colspan="7" style="text-align: center; padding: 3rem; color: var(--text-muted);">
                                        No worlds yet. <a href="new_world.php" style="color: var(--accent-primary);">Create your first world</a>
                                    </td>
                                </tr>
                            </tbody>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Bottom Cards Grid -->
            <div class="dashboard-grid" style="margin-top: 1.5rem;">
                <!-- Sync Status -->
                <div class="dashboard-card">
                    <div class="card-header">
                        <h2 class="card-title">
                            <svg class="card-title-icon" width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                            </svg>
                            Mod Catalogues
                        </h2>
                    </div>
                    <div class="card-body">
                        <!-- Mod catalogues (2.43). One block per source, filled in by
                             refreshModSyncPanel() from mod_sync_runs. Replaces the three
                             Thunderstore-only rows that could only ever say "idle" and a
                             timestamp -- they had no counts, no phase, and no way to
                             describe a second catalogue. -->
                        <div id="modSyncPanel" class="mod-sync-panel"></div>
                        <!-- The "Last World Backup" / "Last Log Rotation" rows that sat under the
                             panel until 2.56 are gone: Server Health reports a backup or
                             housekeeping run that is late, which is the only time either mattered. -->
                    </div>
                </div>

                <!-- The "Additional Logs" card that was here moved to logs.php (2.56). -->
            </div>

            <?php endif; ?>
        </main>
    </div>

    <!-- Mods Modal -->
    <!-- Join code modal. The admin counterpart of the public UI's #crossplayJoinModal, opened
         by Launch on a VANILLA crossplay world, which has no launchable URL at all.

         Built on the admin's own mods-modal-overlay pattern rather than copied across as a
         Bootstrap modal. The public page is a Bootstrap page; this one is not, and there is a
         pre-Bootstrap `.modal` rule in phvalheimStyles.css whose z-index ties the backdrop --
         dropping a Bootstrap modal in here is a known way to get a dialog you cannot click.
         Same words and same three steps as the public modal; same mechanism as its neighbours. -->
    <div class="mods-modal-overlay" id="joinCodeModalOverlay" onclick="closeJoinCodeModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 520px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">Join this crossplay world</h3>
                <button class="mods-modal-close" onclick="closeJoinCodeModal()">&times;</button>
            </div>
            <div class="mods-modal-body">
                <p>A crossplay world is joined with a <strong>join code</strong>, not an address &mdash; so it cannot be started from this page.</p>
                <div class="joincode-wrap">
                    <code class="joincode-value" id="joinCodeModalValue">&nbsp;</code>
                    <button type="button" class="action-btn" id="joinCodeCopyBtn" onclick="copyAdminJoinCode()" title="Copy join code">copy</button>
                </div>
                <ol class="joincode-steps">
                    <li>Start Valheim and <strong>pick your character</strong> as usual.</li>
                    <li>On the world screen choose <strong>Join by code</strong>.</li>
                    <li>Paste the code above and join.</li>
                </ol>
                <p class="joincode-note">The code changes every time the world restarts &mdash; come back here for the current one.</p>
            </div>
        </div>
    </div>

    <!-- The 2.55 config migration review.
         The import lifted each world's custom_configs into the database and parked the
         originals. Whether those originals get deleted is the OPERATOR's call, not ours: on a
         real server three parked files held 12 non-default settings the database had since
         lost, so a blanket cleanup would have destroyed the only copy. This modal shows what
         came across, flags per file anything the database cannot account for, and deletes only
         what is ticked.
         Reachable from the sidebar permanently, not only as a one-shot notice -- a dialog an
         operator dismisses once and can never find again is a feature with no door. -->
    <div class="mods-modal-overlay" id="cfgMigOverlay" onclick="closeConfigMigration(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 780px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">Mod config migration (2.55)</h3>
                <button class="mods-modal-close" onclick="closeConfigMigration()">&times;</button>
            </div>
            <div class="mods-modal-body">
                <div id="cfgMigIntro"></div>
                <div id="cfgMigBody"><div style="opacity:.7;">Loading&hellip;</div></div>
            </div>
            <div class="mods-modal-footer">
                <span id="cfgMigMsg" style="font-size:.82rem;opacity:.8;"></span>
                <!-- Both decisions sit side by side, destructive one first, so the operator reads
                     them as the two answers to the same question rather than finding the delete
                     at the bottom of a scrolling list and Continue down here. cfgMigMsg is text
                     ONLY now -- Continue has its own slot, so a status note and the button no
                     longer overwrite each other. -->
                <div style="display:flex;align-items:center;gap:.5rem;flex:0 0 auto;">
                    <button id="cfgMigDeleteBtn" class="btn btn-sm btn-danger" style="display:none;"
                            onclick="deleteConfigMigrationBackups()">Delete ticked originals</button>
                    <span id="cfgMigContinueWrap"></span>
                    <button class="btn btn-sm btn-secondary" onclick="closeConfigMigration()">Close</button>
                </div>
            </div>
        </div>
    </div>

    <!-- The Mods hub: ONE door per world for everything mod-related.
         Replaces three buttons on every row (Edit Mods / Configs / View N) with one, because
         the three were indistinguishable at a glance and two of them were usually greyed out.
         The two cards say what they do and when they can be used, which the greyed-out buttons
         never did -- an operator could not tell whether Edit Mods was disabled because of the
         world's state or because the world was vanilla.
         The installed list stays here rather than being deleted with the old View modal: it is
         the only read-only view of what a world actually runs, and it is the only caller of
         getWorldMods. -->
    <div class="mods-modal-overlay" id="modsHubOverlay" onclick="closeModsHub(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 720px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title" id="modsHubTitle">Mods</h3>
                <button class="mods-modal-close" onclick="closeModsHub()">&times;</button>
            </div>
            <div class="mods-modal-body">
                <div id="modsHubCards" class="mods-hub-cards">
                    <div style="opacity:.7;">Loading&hellip;</div>
                </div>
                <details id="modsHubInstalled" class="mods-hub-installed">
                    <summary id="modsHubInstalledSummary">Installed mods</summary>
                    <ul class="mods-list" id="modsHubList">
                        <li style="opacity:.7;">Loading&hellip;</li>
                    </ul>
                </details>
            </div>
        </div>
    </div>

    <!-- Configs: pick a mod first.
         The editor has accepted ?mod=<id> since 2.55; what was missing was any way to choose.
         Opening it unfiltered renders every setting of every mod at once, which on a real
         modpack is hundreds of rows and unusable as a starting point. -->
    <div class="mods-modal-overlay" id="cfgModalOverlay" onclick="closeConfigsModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title" id="cfgModalTitle">Mod Configs</h3>
                <button class="mods-modal-close" onclick="closeConfigsModal()">&times;</button>
            </div>
            <div class="mods-modal-body">
                <!-- Coverage FIRST, above the list. A picker showing 6 of 29 installed mods is
                     telling the truth about the config files on disk and lying by omission
                     about the world; the operator reads it as a broken feature. This banner is
                     what makes the list's own scope visible. -->
                <div id="cfgModalCoverage"></div>
                <input type="text" id="cfgModalFilter" placeholder="Filter mods&hellip;"
                       oninput="filterConfigMods()" autocomplete="off"
                       style="width:100%;margin-bottom:10px;padding:7px 10px;background:var(--bg-tertiary);
                              border:1px solid var(--border-color);border-radius:4px;color:var(--text-primary);">
                <ul class="mods-list" id="cfgModalList">
                    <li>Loading&hellip;</li>
                </ul>
                <div id="cfgModalWaiting"></div>
                <div id="cfgModalAll" style="margin-top:12px;"></div>
            </div>
        </div>
    </div>

    <!-- Settings Modal (includes Citizens + Backups) -->
    <div class="mods-modal-overlay" id="settingsModalOverlay" onclick="closeSettingsModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 950px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title" id="settingsModalTitle">World Settings</h3>
                <button class="mods-modal-close" onclick="closeSettingsModal()">&times;</button>
            </div>
            <div class="backup-tab-bar" id="settingsTabBar" style="display:none;">
                <button class="backup-tab active" data-tab="settingsTab" onclick="switchSettingsTab('settingsTab', this)">General</button>
                <button class="backup-tab" data-tab="optionsTab" onclick="switchSettingsTab('optionsTab', this)">Options</button>
                <button class="backup-tab" data-tab="accessTab" onclick="switchSettingsTab('accessTab', this)">Access</button>
                <button class="backup-tab" data-tab="backupsTab" onclick="switchSettingsTab('backupsTab', this)">Backups</button>
                <button class="backup-tab" data-tab="updatesTab" onclick="switchSettingsTab('updatesTab', this)">Updates</button>
            </div>
            <div class="mods-modal-body" id="settingsModalBody">
                <div style="text-align: center; padding: 2rem; color: var(--text-muted);">Loading...</div>
            </div>
        </div>
    </div>

    <!-- Backup Restore Confirmation Modal -->
    <div class="mods-modal-overlay" id="restoreConfirmOverlay" onclick="closeRestoreConfirm(event)" style="z-index:1060;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width:520px;">
            <div class="mods-modal-header" style="background:var(--bg-secondary);border-bottom:2px solid var(--warning);">
                <h3 class="mods-modal-title" style="color:var(--warning);">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/>
                    </svg>
                    Restore Backup
                </h3>
                <button class="mods-modal-close" onclick="closeRestoreConfirm()">&times;</button>
            </div>
            <div class="mods-modal-body" id="restoreConfirmBody">
            </div>
        </div>
    </div>

    <!-- Backup Restore Progress Modal -->
    <div class="mods-modal-overlay" id="restoreProgressOverlay" style="z-index:1070;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width:520px;">
            <div class="mods-modal-header" style="background:var(--bg-secondary);border-bottom:2px solid var(--accent-primary);">
                <h3 class="mods-modal-title" style="color:var(--accent-primary);">
                    <svg width="20" height="20" fill="none" stroke="var(--accent-primary)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                    </svg>
                    Restoring World
                </h3>
            </div>
            <div class="mods-modal-body" id="restoreProgressBody">
                <div style="text-align:center;padding:2rem;color:var(--text-muted)">
                    <div class="backup-spinner"></div>
                    <div style="margin-top:1rem;">Initializing restore...</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Backup Delete Confirmation Modal -->
    <div class="mods-modal-overlay" id="deleteConfirmOverlay" onclick="closeDeleteConfirm(event)" style="z-index:1060;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width:420px;">
            <div class="mods-modal-header" style="background:var(--bg-secondary);border-bottom:2px solid var(--danger);">
                <h3 class="mods-modal-title" style="color:var(--danger);">
                    <svg width="20" height="20" fill="none" stroke="var(--danger)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                    </svg>
                    Delete Backup
                </h3>
                <button class="mods-modal-close" onclick="closeDeleteConfirm()">&times;</button>
            </div>
            <div class="mods-modal-body" id="deleteConfirmBody">
            </div>
        </div>
    </div>

    <!-- Backup Create Confirmation Modal -->
    <div class="mods-modal-overlay" id="backupConfirmOverlay" onclick="document.getElementById('backupConfirmOverlay').classList.remove('show')" style="z-index:1060;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width:520px;">
            <div class="mods-modal-header" style="background:var(--bg-secondary);border-bottom:2px solid var(--success);">
                <h3 class="mods-modal-title" style="color:var(--success);">
                    <svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"/>
                    </svg>
                    Create Backup
                </h3>
                <button class="mods-modal-close" onclick="document.getElementById('backupConfirmOverlay').classList.remove('show')">&times;</button>
            </div>
            <div class="mods-modal-body" id="backupConfirmBody">
            </div>
        </div>
    </div>

    <!-- Backup View Details Modal -->
    <div class="mods-modal-overlay" id="backupViewOverlay" onclick="document.getElementById('backupViewOverlay').classList.remove('show')" style="z-index:1060;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width:560px;">
            <div class="mods-modal-header" style="background:var(--bg-secondary);border-bottom:2px solid var(--accent-primary);">
                <h3 class="mods-modal-title" style="color:var(--accent-primary);">
                    <svg width="20" height="20" fill="none" stroke="var(--accent-primary)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                    </svg>
                    Backup Details
                </h3>
                <button class="mods-modal-close" onclick="document.getElementById('backupViewOverlay').classList.remove('show')">&times;</button>
            </div>
            <div class="mods-modal-body" id="backupViewBody">
            </div>
        </div>
    </div>

    <!-- SteamID Lookup Modal -->
    <div class="mods-modal-overlay" id="steamIdModalOverlay" onclick="closeSteamIdModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 400px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">SteamID Lookup</h3>
                <button class="mods-modal-close" onclick="closeSteamIdModal()">&times;</button>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); font-size: 0.875rem; margin-bottom: 1rem;">Enter a Steam username to look up their SteamID:</p>
                <input type="text" id="steamIdLookupInput" class="form-control" placeholder="Steam username" style="margin-bottom: 1rem;" onkeypress="if(event.key==='Enter'){lookupSteamId();}">
                <button class="action-btn primary" onclick="lookupSteamId()" style="width: 100%; margin-bottom: 1rem;">Look Up</button>
                <div id="steamIdResult" style="background: var(--bg-primary); padding: 0.75rem; border-radius: 0.375rem; font-family: var(--font-mono); font-size: 0.875rem; color: var(--accent-secondary); min-height: 2.5rem; display: flex; align-items: center; justify-content: space-between;">
                    <span id="steamIdResultText">—</span>
                    <button id="steamIdCopyBtn" class="action-btn" onclick="copySteamId()" style="display: none; padding: 0.25rem 0.5rem; font-size: 0.75rem;">Copy</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Valheim 1.0 access-id notice. Rendered hidden and shown by the Access tab, not on
         page load -- it is explaining the list the admin is about to look at. -->
    <?php if ($accessIdNoticeShown == 0): ?>
    <div class="mods-modal-overlay" id="accessIdNoticeOverlay">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 620px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    Player IDs updated for Valheim 1.0
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    Valheim 1.0 stopped matching players on the bare SteamID64 and now uses a
                    platform-prefixed form. A Steam id needs a <code style="color: var(--accent-primary);">V_</code>
                    in front of it; a player whose id is missing the prefix is refused with a
                    <strong>&ldquo;Banned&rdquo;</strong> message, even though nothing banned them.
                </p>
                <div class="pv-note" style="margin-bottom: 1rem;">
                    <div style="font-family: var(--font-mono); font-size: 0.85rem;">
                        <span style="color: var(--text-muted);">before</span>&nbsp;&nbsp;76561198012345678<br>
                        <span style="color: var(--text-muted);">after</span>&nbsp;&nbsp;&nbsp;<span style="color: var(--accent-primary);">V_</span>76561198012345678
                    </div>
                </div>
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    <strong>Your existing Citizens, Admins and Banned lists have already been
                    converted</strong> &mdash; there is nothing for you to do. Entries that were
                    already prefixed, and console ids, were left alone.
                </p>
                <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 0;">
                    You can still paste a plain SteamID64 into any of these lists. It gets the
                    prefix added for you when you save.
                </p>
            </div>
            <div style="display: flex; justify-content: center; padding: 1rem;">
                <button class="action-btn success" onclick="dismissAccessIdNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Access switch rename/inversion notice.
         Kept SEPARATE from the id notice above rather than folded into it: that one
         states the lists "have already been converted", which is only true for a server
         that actually had ids to convert. This one is true for every upgrader. When both
         are armed they are shown one after the other, see maybeShowAccessNotices(). -->
    <!--
        Shown when Settings is opened on a world whose access list is ON but empty. That state
        is not merely untidy: Valheim enforces permittedlist.txt only when it has entries, so an
        empty one restricts nobody. New worlds can no longer be created this way, but worlds
        made before that check still exist, and this is where their owner will see it.

        Not dismissible-forever on purpose -- it reflects a live condition, so it stops
        appearing when the condition is fixed rather than when someone clicks "don't show me".
    -->
    <div class="mods-modal-overlay" id="emptyAccessListOverlay">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 600px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0L3.16 16.25A2 2 0 005 19z"/>
                    </svg>
                    This world&rsquo;s access list is empty
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    <strong id="emptyAccessListWorld"></strong> has <strong>Use Access List</strong>
                    switched on, but there is nobody on the list.
                </p>
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    Valheim only applies a permitted list when it has entries, so an empty list is
                    not &ldquo;nobody may join&rdquo; &mdash; it is <strong>no restriction at
                    all</strong>. Add at least one player, or switch the access list off if the
                    world is meant to be open.
                </p>
            </div>
            <div class="mods-modal-footer">
                <button class="btn-modal btn-modal-secondary" onclick="dismissEmptyAccessList()">Later</button>
                <button class="btn-modal btn-modal-primary" onclick="dismissEmptyAccessList(true)">Take me to Access</button>
            </div>
        </div>
    </div>

    <?php if ($accessSwitchNoticeShown == 0): ?>
    <div class="mods-modal-overlay" id="accessSwitchNoticeOverlay">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 620px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0L3.16 16.25A2 2 0 005 19z"/>
                    </svg>
                    The world access switch changed name
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    <strong>Public World</strong> is now <strong>Use Access List</strong>, and it reads
                    the opposite way round. It never had anything to do with the Valheim server
                    browser &mdash; it only decides whether your Citizens list is enforced &mdash; so
                    the old name kept being read as the separate
                    <strong>List in server browser</strong> option.
                </p>
                <div class="pv-note" style="margin-bottom: 1rem;">
                    <div style="font-size: 0.85rem;">
                        <span style="color: var(--text-muted);">before</span>&nbsp;&nbsp;Public World <strong>on</strong> &nbsp;&mdash;&nbsp; anyone may join<br>
                        <span style="color: var(--text-muted);">after</span>&nbsp;&nbsp;&nbsp;Use Access List <strong>off</strong> &nbsp;&mdash;&nbsp; anyone may join
                    </div>
                </div>
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    <strong>Nothing about your worlds changed</strong> &mdash; not who can join, not
                    your lists, nothing stored. Only the wording on the switch. A world that read
                    &ldquo;Public World: on&rdquo; now reads &ldquo;Use Access List: off&rdquo;.
                </p>
                <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 0;">
                    So if a switch looks backwards to you, it is showing the same setting you
                    already had. Flipping it <em>will</em> change who can join.
                </p>
            </div>
            <div style="display: flex; justify-content: center; padding: 1rem;">
                <button class="action-btn success" onclick="dismissAccessSwitchNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ================================================================================
         Game DNS changed notice (2.49)

         Changing Game DNS does NOT rewrite anything on disk. Each world's
         quick_connect_servers.cfg is written only when that world is created or updated, so
         until a world is updated its players keep being handed the OLD hostname by
         QuickConnect -- while the Steam launch button, which reads the setting live, already
         uses the new one. Those two disagreeing is the whole reported bug.

         Shown only when the value actually changed, and it blocks the reload rather than
         riding on the status line, which the reload would wipe before it could be read.
         ================================================================================ -->
    <div class="mods-modal-overlay" id="gameDnsNoticeOverlay">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 620px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.48 0L3.16 16.25A2 2 0 005 19z"/>
                    </svg>
                    Your worlds need updating
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    Game DNS is now <strong><span id="gameDnsNoticeNew" style="font-family: var(--font-mono);"></span></strong>.
                    The setting is saved, but <strong>your worlds are still handing players the old
                    address</strong>.
                </p>
                <p style="color: var(--text-secondary); margin-bottom: 1rem;">
                    Each world writes the address into its own QuickConnect file, and that file is
                    only rewritten when the world is updated. Until then players who join through
                    QuickConnect will still be sent to the previous hostname.
                </p>
                <div class="pv-note" style="margin-bottom: 1rem;">
                    <div style="font-size: 0.85rem;">
                        <strong>Update every world</strong> to finish the change. Any world you do not
                        update keeps the old address.
                    </div>
                </div>
                <p style="color: var(--text-muted); font-size: 0.85rem; margin-bottom: 0;">
                    Nothing else about your worlds changes, and players already connected are not
                    disconnected.
                </p>
            </div>
            <div style="display: flex; justify-content: center; padding: 1rem;">
                <button class="action-btn success" onclick="dismissGameDnsNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
            </div>
        </div>
    </div>
    <script>
    function dismissGameDnsNotice() {
        document.getElementById('gameDnsNoticeOverlay').classList.remove('show');
        window.location.reload();
    }
    </script>

    <!-- Migration Notice Dialog -->
    <?php if ($setupComplete == 1 && $migrationNoticeShown == 0): ?>
    <div class="mods-modal-overlay show" id="migrationNoticeOverlay">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 600px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    Settings Migration Complete
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1rem;">
                    Your server settings have been migrated from environment variables to the PhValheim database. You can now manage all settings directly from the Admin UI using <strong>Server Settings</strong> in the sidebar.
                </p>
                <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1rem;">
                    You may remove the following environment variables from your Docker run command, Compose file, or Unraid template &mdash; they are no longer needed:
                </p>
                <div style="background: var(--bg-primary); border-radius: 6px; padding: 0.75rem 1rem; margin-bottom: 1rem; font-family: var(--font-mono); font-size: 0.8rem; color: var(--text-muted);">
                    basePort, backupsToKeep, gameDNS, steamAPIKey, phvalheimClientURL, sessionTimeout, openaiApiKey, geminiApiKey, claudeApiKey, ollamaUrl
                </div>
                <p style="color: var(--text-muted); font-size: 0.8rem; margin-bottom: 1.25rem;">
                    Port mappings (<code>-p</code>) and volume mounts (<code>-v</code>) must remain in your Docker configuration.
                </p>

                <h6 style="color: var(--text-secondary); margin-bottom: 0.75rem; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em;">Migrated Values</h6>
                <table style="width: 100%; font-size: 0.8rem; margin-bottom: 1.25rem;">
                    <tbody id="migrationValuesTable"></tbody>
                </table>

                <div style="text-align: center;">
                    <button class="action-btn success" onclick="dismissMigrationNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Ollama provider conversion (one shot, only when the migration actually converted
         something). z-index 1070: this must sit ABOVE the What's New dialog below, because
         both can fire on the same boot and this one describes a change to the operator's
         own configuration rather than a list of features. -->
    <!-- Meet Hugin (one shot) ------------------------------------------------------
         z-index 1075 puts him ABOVE the Ollama notice (1070) and What's New, so on an
         upgrade the operator is introduced to the bird first and the technical notes
         follow underneath as each is dismissed. Gated on setupComplete == 2 so a fresh
         install meets him after the setup wizard rather than on top of it. -->
    <?php // ?? 1 is load-bearing: an UNDEFINED $huginNoticeShown is null, and null == 0 is
      // TRUE in PHP -- so a missing variable would show this dialog on every single page
      // load forever. Defaulting to 1 means "already seen" when we cannot tell.
      if ($setupComplete == 2 && ($huginNoticeShown ?? 1) == 0): ?>
    <div class="mods-modal-overlay show" id="huginNoticeOverlay" style="z-index:1075;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 560px;">
            <div class="mods-modal-body" style="padding-top: 1.75rem;">

                <div style="text-align: center; margin-bottom: 1.25rem;">
                    <?php echo huginSvg('idle hugin-hello', 92); ?>
                    <h3 style="margin: 0.75rem 0 0.25rem; font-size: 1.35rem; color: var(--text-primary);">
                        Hello, I&rsquo;m Hugin.
                    </h3>
                    <p style="margin: 0; color: var(--text-secondary); font-size: 0.9rem;">
                        Odin had two ravens. You get one, and he watches your server.
                    </p>
                </div>

                <div style="background: var(--bg-primary); border-radius: 8px; padding: 1rem 1.15rem; margin-bottom: 1.1rem;">
                    <p style="margin: 0 0 0.7rem; color: var(--text-secondary); font-size: 0.88rem; line-height: 1.55;">
                        <strong style="color: var(--text-primary);">Ask me anything about your worlds.</strong>
                        I can read your logs, work out why a world will not start, check who is
                        allowed to join, and tell you what needs attention &mdash; in plain words,
                        no log-diving required.
                    </p>
                    <p style="margin: 0; color: var(--text-secondary); font-size: 0.88rem; line-height: 1.55;">
                        <strong style="color: var(--text-primary);">I can do things too.</strong>
                        Start a world, take a backup, change settings, fix an access list. Anything
                        with consequences I hand you a card first &mdash; <em>you</em> press Apply.
                        I never change your server behind your back.
                    </p>
                </div>

                <p style="color: var(--text-muted); font-size: 0.82rem; line-height: 1.55; margin-bottom: 1.25rem; text-align: center;">
                    I need a brain to borrow &mdash; bring your own AI provider (OpenAI, Anthropic,
                    Gemini, or your own local model).<br>
                    Set one up in <strong style="color: var(--text-secondary);">Server Settings &rarr; Hugin Setup</strong>,
                    or press <strong style="color: var(--text-secondary);">Ask Hugin</strong> and
                    click <strong style="color: var(--text-secondary);">+ Provider</strong>.
                </p>

                <p style="color: var(--text-muted); font-size: 0.78rem; text-align: center; margin-bottom: 1.25rem;">
                    No provider yet? I still run a health check on your server for free.
                </p>

                <div style="text-align: center; display: flex; gap: 0.6rem; justify-content: center;">
                    <button class="action-btn success" onclick="dismissHuginNotice(true)"
                            style="padding: 0.5rem 1.5rem; font-size: 0.9rem;">Set up an AI provider</button>
                    <button class="action-btn" onclick="dismissHuginNotice(false)"
                            style="padding: 0.5rem 1.5rem; font-size: 0.9rem;">Maybe later</button>
                </div>
            </div>
        </div>
    </div>
    <script>
    async function dismissHuginNotice(openSettings) {
        const el = document.getElementById('huginNoticeOverlay');
        if (el) el.classList.remove('show');
        // Fire and forget, but close regardless: the operator has read it, and a dialog that
        // will not go away is worse than a flag that clears on the next page load.
        try { await fetch('adminAPI.php?action=dismissHuginNotice', { method: 'POST' }); }
        catch (e) { /* dismissed visually either way */ }

        // Take them straight there rather than making them hunt for it.
        //
        // showServerSettingsModal, NOT openServerSettings -- the latter does not exist. A
        // `typeof x === "function"` guard around a name that is never defined is silently
        // dead code that reads as working, and the only symptom would be a button in the
        // welcome dialog that quietly does nothing.
        if (openSettings) showServerSettingsModal();
    }
    </script>
    <?php endif; ?>

    <!-- How players join modded worlds has changed (one shot, 2.53) --------------------
         z-index 1072 sits between Hugin (1075) and the Ollama notice (1070), so on an
         upgrade the operator meets the bird first and then reads this, which is the one
         that asks them to go and do something. -->
    <?php // ?? 1 is load-bearing here for the same reason it is on the Hugin notice above:
      // an UNDEFINED $connectNoticeShown is null, and null == 0 is TRUE in PHP, so a server
      // that has not yet run dbUpdate_2.53.sh would show this on every page load forever.
      if ($setupComplete == 2 && ($connectNoticeShown ?? 1) == 0): ?>
    <div class="mods-modal-overlay show" id="connectNoticeOverlay" style="z-index:1072;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 620px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                    How players join your modded worlds has changed
                </h3>
            </div>
            <div class="mods-modal-body">
                <!-- Wording note: this described a CATALOGUE lookup -- "once a Companion that can
                     do the job is available in your mod catalogue" -- which was true of the
                     design where the Companion was still a Thunderstore package resolved at
                     build time. It is not true of what shipped: the Companion is inside this
                     image, so there is no catalogue, no version to wait for, and no condition
                     left to satisfy. The old text told the operator to wait for something that
                     had already happened. -->
                <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1rem;">
                    The <strong>PhValheim Companion</strong> now handles connecting players to your
                    modded worlds, and it <strong>ships inside PhValheim itself</strong> &mdash;
                    there is nothing to download and no version to keep an eye on.
                    <strong>QuickConnect</strong> is retired: it is no longer installed on any
                    world, and it is removed from the worlds that have it as you update them.
                </p>

                <div style="background: var(--bg-tertiary); border-left: 3px solid var(--warning); padding: 0.75rem 1rem; margin-bottom: 1rem;">
                    <p style="color: var(--text-secondary); font-size: 0.85rem; margin: 0 0 0.5rem;">
                        <strong style="color: var(--text-primary);">Each existing modded world must be updated once</strong>
                        to move to the new join path.
                    </p>
                    <p style="color: var(--text-secondary); font-size: 0.85rem; margin: 0;">
                        Until you update a world it keeps working exactly as it does now.
                        <strong>Nothing breaks by waiting.</strong>
                    </p>
                </div>

                <p style="color: var(--text-secondary); font-size: 0.85rem; margin-bottom: 1rem;">
                    <strong style="color: var(--warning);">Updating a world stops it.</strong>
                    A world is left stopped when its update finishes and you start it again yourself,
                    so do this at a quiet time rather than while people are playing.
                </p>

                <p style="color: var(--text-muted); font-size: 0.8rem; margin-bottom: 1.25rem;">
                    After a world has been updated, its players should download its client payload
                    again so they pick up the matching mods.
                </p>

                <div style="text-align: center;">
                    <button class="action-btn success" onclick="dismissConnectNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <script>
    async function dismissConnectNotice() {
        const el = document.getElementById('connectNoticeOverlay');
        if (el) el.classList.remove('show');
        // Fire and forget, but close regardless: the operator has read it, and a dialog that
        // will not go away is worse than a flag that clears on the next page load.
        try { await fetch('adminAPI.php?action=dismissConnectNotice', { method: 'POST' }); }
        catch (e) { /* dismissed visually either way */ }
    }
    </script>
    <?php endif; ?>

    <!-- "Your players need the new client", raised by the FIRST world UPDATE rather than by
         the upgrade. The connect notice above fires at upgrade and explains what is coming;
         this one fires when it has actually happened to a world, and is the one with a job
         for the operator that only they can do.

         Gated on == 1, not == 0, because the state is a tri-state: 0 not triggered, 1 pending,
         2 dismissed. A missing column reads 0 through config_env_puller's `?? 0`, so the
         null == 0 trap that the gates above need `?? 1` to dodge cannot arise here at all.

         z-index 1073 puts it above the connect notice (1072) and below Hugin (1075). The two
         2.53 notices should not normally coexist -- the other is dismissed at upgrade, long
         before a world is updated -- but if they do, the one describing something that has
         already happened belongs in front. -->
    <?php if ($setupComplete == 2 && ($clientUpdateNoticeState ?? 0) == 1): ?>
    <div class="mods-modal-overlay show" id="clientUpdateNoticeOverlay" style="z-index:1073;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 640px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.5 0L3.2 16.25A2 2 0 005 19z"/>
                    </svg>
                    Your players must update the PhValheim client
                </h3>
            </div>
            <div class="mods-modal-body">
                <p>Worlds rebuilt manually or through automatic updates now require <strong>PhValheim Client 2.0.17 or newer</strong>
                   to preserve personal mod settings and apply the operator's config rules.</p>
                <p>Upgrade the client before launching an updated world. Older clients are stopped
                   before they can replace personal configs; some display this as “world not found”.</p>
                <p>Install the matching client build, then launch normally. The client downloads the
                   world's changes and keeps settings marked <strong>Overridable</strong>.</p>
                <p style="color: var(--text-muted); font-size: 0.8rem; margin-bottom: 1.25rem;">
                    This is shown once, for the first world you update. Every world you update from
                    here on behaves the same way, so it will not be repeated.
                </p>

                <div style="text-align: center;">
                    <button class="action-btn success" onclick="dismissClientUpdateNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <script>
    async function dismissClientUpdateNotice() {
        const el = document.getElementById('clientUpdateNoticeOverlay');
        if (el) el.classList.remove('show');
        // Fire and forget, but close regardless -- same reasoning as the connect notice: a
        // dialog that will not go away is worse than a flag that clears on the next page load.
        try { await fetch('adminAPI.php?action=dismissClientUpdateNotice', { method: 'POST' }); }
        catch (e) { /* dismissed visually either way */ }
    }
    </script>
    <?php endif; ?>

    <?php if ($aiOllamaNotice > 0): ?>
    <div class="mods-modal-overlay show" id="aiOllamaNoticeOverlay" style="z-index:1070;">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 620px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M5 19h14a2 2 0 001.84-2.75L13.74 4a2 2 0 00-3.5 0L3.2 16.25A2 2 0 005 19z"/>
                    </svg>
                    <?php echo $aiOllamaNotice === 1 ? 'Your Ollama provider was updated' : 'Your Ollama providers were updated'; ?>
                </h3>
            </div>
            <div class="mods-modal-body">
                <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1rem;">
                    PhValheim no longer has a separate <strong>Ollama</strong> provider type. Ollama serves an
                    OpenAI-compatible API, so it is now one of the endpoint presets on the
                    <strong>OpenAI-compatible</strong> type &mdash; one adapter instead of two.
                </p>
                <p style="color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1rem;">
                    <?php echo $aiOllamaNotice === 1 ? 'One existing provider was' : $aiOllamaNotice . ' existing providers were'; ?>
                    converted automatically. Because the two APIs live at different paths, the base URL changed:
                </p>
                <div style="background: var(--bg-primary); border-radius: 6px; padding: 0.75rem 1rem; margin-bottom: 1rem; font-family: var(--font-mono); font-size: 0.8rem; color: var(--text-muted);">
                    http://your-host:11434 &nbsp;&rarr;&nbsp; http://your-host:11434<span style="color: var(--accent-secondary);">/v1</span>
                </div>
                <p style="color: var(--text-secondary); font-size: 0.85rem; margin-bottom: 1.25rem;">
                    Nothing else changed &mdash; same host, same models, no API key needed. Check it under
                    <strong>Server Settings &rarr; Hugin Setup</strong>, or open Hugin and use
                    <strong>Refresh models</strong>. If the model list comes back empty, confirm the
                    <code>/v1</code> path is reachable from this container.
                </p>
                <div style="text-align: center;">
                    <button class="action-btn success" onclick="dismissAiOllamaNotice()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <script>
    async function dismissAiOllamaNotice() {
        const el = document.getElementById('aiOllamaNoticeOverlay');
        if (el) el.classList.remove('show');
        // Fire and forget, but never leave the modal up if the POST fails: the operator has
        // read it, and a dialog that will not close is worse than a flag cleared next boot.
        try { await fetch('adminAPI.php?action=dismissAiOllamaNotice', { method: 'POST' }); }
        catch (e) { /* cleared visually either way */ }
    }
    </script>
    <?php endif; ?>

    <!-- What's New Dialog: auto-shown once after an upgrade, and openable any time from the
         header button. $whatsNew / $whatsNewAuto are resolved at the top of this file.
         Rendered whenever there are notes at all, not only when there are UNSEEN ones -- that
         is why there was previously no way to re-read the notes for the version you run. -->
    <?php if (!empty($whatsNew)): ?>
    <div class="mods-modal-overlay<?php echo empty($whatsNewAuto) ? '' : ' show'; ?>" id="whatsNewOverlay" onclick="closeWhatsNew(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 560px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">
                    <svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align: middle; margin-right: 0.5rem;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                    What's New in v<?php echo htmlspecialchars($phvalheimVersion); ?>
                </h3>
            </div>
            <div class="mods-modal-body">
                <?php foreach ($whatsNew as $version => $items): ?>
                <?php if (count($whatsNew) > 1): ?>
                <h6 style="color: var(--text-secondary); margin-bottom: 0.5rem; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.05em;">v<?php echo htmlspecialchars($version); ?></h6>
                <?php endif; ?>
                <ul style="color: var(--text-secondary); font-size: 0.9rem; line-height: 1.6; margin-bottom: 1.25rem; padding-left: 1.1rem;">
                    <?php foreach ($items as $item): ?>
                    <li style="margin-bottom: 0.5rem;"><?php echo $item; ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endforeach; ?>

                <div style="text-align: center;">
                    <button class="action-btn success" onclick="closeWhatsNew()" style="padding: 0.5rem 2rem; font-size: 0.9rem;">Got it</button>
                </div>
            </div>
        </div>
    </div>
    <script>
        // Whether these notes are still unacknowledged. Only then does closing need to tell
        // the server; opening the modal from the header button later must not depend on a
        // round trip to be closable again.
        var whatsNewPending = <?php echo empty($whatsNewAuto) ? 'false' : 'true'; ?>;
    </script>
    <?php endif; ?>

    <!-- Server Health Modal (2.56): every check, including the ones that are OK -->
    <!-- Update a world (2.58): what will happen, then the engine's own event stream while it does. -->
    <div class="mods-modal-overlay" id="updateWorldOverlay" onclick="closeUpdateWorldModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 640px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title" id="uwTitle">Update world</h3>
                <button class="mods-modal-close" onclick="closeUpdateWorldModal()">&times;</button>
            </div>
            <div class="mods-modal-body uw-body" id="uwBody"></div>
        </div>
    </div>
    <!-- Delete a world (2.58): what goes, and the name typed back before the button works. -->
    <div class="mods-modal-overlay" id="deleteWorldOverlay" onclick="closeDeleteWorldModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 560px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title" id="dwTitle">Delete world</h3>
                <button class="mods-modal-close" onclick="closeDeleteWorldModal()">&times;</button>
            </div>
            <div class="mods-modal-body uw-body" id="dwBody"></div>
        </div>
    </div>
    <div class="mods-modal-overlay" id="serverHealthOverlay" onclick="closeServerHealthModal(event)">
        <div class="mods-modal" onclick="event.stopPropagation()" style="max-width: 760px;">
            <div class="mods-modal-header">
                <h3 class="mods-modal-title">Server Health</h3>
                <div style="display:flex;align-items:center;gap:0.75rem;">
                    <button class="action-btn" onclick="fetchServerHealth(true)" style="padding:0.3rem 0.8rem;font-size:0.78rem;">Re-check</button>
                    <button class="mods-modal-close" onclick="closeServerHealthModal()">&times;</button>
                </div>
            </div>
            <div class="mods-modal-body" id="serverHealthBody">
                <div style="text-align: center; padding: 2rem; color: var(--text-muted);">Checking...</div>
            </div>
        </div>
    </div>

    <script>
    // Live update interval (5 seconds)
    const POLL_INTERVAL = 5000;
    const STATS_POLL_INTERVAL = 2000; // 2 seconds for smoother charts
    const MAX_DATA_POINTS = 30; // Keep 30 data points (1 minute of history at 2s intervals)
    const SERVER_TIMEZONE = '<?php echo $serverTimezone; ?>';
    let pollTimer = null;
    let statsPollTimer = null;

    // Chart data storage
    let memoryData = [];
    let cpuData = [];
    let memoryChart = null;
    let cpuChart = null;

    // World resource charts storage
    let worldCharts = {};

    // Cookie helper functions
    function setCookie(name, value, days = 365) {
        const expires = new Date(Date.now() + days * 864e5).toUTCString();
        document.cookie = name + '=' + encodeURIComponent(value) + '; expires=' + expires + '; path=/; SameSite=Lax';
    }

    function getCookie(name) {
        return document.cookie.split('; ').reduce((r, v) => {
            const parts = v.split('=');
            return parts[0] === name ? decodeURIComponent(parts[1]) : r;
        }, '');
    }

    // Toggle worlds section collapse/expand
    function toggleWorldsSection(section) {
        const header = document.getElementById(section + 'SectionHeader');
        const body = document.getElementById(section + 'WorldsBody');

        if (header && body) {
            const isCollapsed = header.classList.toggle('collapsed');
            body.classList.toggle('collapsed', isCollapsed);

            // Also toggle the wrapper for both sections
            const wrapper = document.getElementById(section + 'WorldsWrapper');
            if (wrapper) {
                wrapper.classList.toggle('collapsed', isCollapsed);
            }

            // Save preference to cookie
            const prefs = JSON.parse(getCookie('worldsSectionPrefs') || '{}');
            prefs[section] = !isCollapsed; // true = expanded, false = collapsed
            setCookie('worldsSectionPrefs', JSON.stringify(prefs));
        }
    }

    // Initialize section collapse state from cookies
    function initSectionCollapse() {
        const prefs = JSON.parse(getCookie('worldsSectionPrefs') || '{"online": true, "offline": true}');

        ['online', 'offline'].forEach(section => {
            const header = document.getElementById(section + 'SectionHeader');
            const body = document.getElementById(section + 'WorldsBody');

            if (header && body && prefs[section] === false) {
                header.classList.add('collapsed');
                body.classList.add('collapsed');

                // Also collapse the wrapper for both sections
                const wrapper = document.getElementById(section + 'WorldsWrapper');
                if (wrapper) {
                    wrapper.classList.add('collapsed');
                }
            }
        });
    }

    const isServerSettingsPage = <?= $settingsPage ? 'true' : 'false' ?>;

    // Start polling on page load
    document.addEventListener('DOMContentLoaded', function() {
        if (!isServerSettingsPage) {
        initSectionCollapse();
        initCharts();
        initWorldCharts();
        startPolling();
        startStatsPolling();
        }
        fetchServerHealth();
        setInterval(fetchServerHealth, 60000);
        updateTime();
        setInterval(updateTime, 1000);

    });

    // Initialize charts
    function initCharts() {
        const chartOptions = {
            responsive: true,
            maintainAspectRatio: false,
            animation: {
                duration: 300,
                easing: 'easeOutQuart'
            },
            plugins: {
                legend: { display: false },
                tooltip: { enabled: false }
            },
            scales: {
                x: {
                    display: false,
                    grid: { display: false }
                },
                y: {
                    display: false,
                    min: 0,
                    max: 100,
                    grid: { display: false }
                }
            },
            elements: {
                point: { radius: 0 },
                line: {
                    tension: 0.4,
                    borderWidth: 2
                }
            }
        };

        // Memory chart
        const memoryCtx = document.getElementById('memoryChart').getContext('2d');
        memoryChart = new Chart(memoryCtx, {
            type: 'line',
            data: {
                labels: Array(MAX_DATA_POINTS).fill(''),
                datasets: [{
                    data: Array(MAX_DATA_POINTS).fill(null),
                    borderColor: '#4ade80',
                    backgroundColor: 'rgba(74, 222, 128, 0.1)',
                    fill: true
                }]
            },
            options: chartOptions
        });

        // CPU chart
        const cpuCtx = document.getElementById('cpuChart').getContext('2d');
        cpuChart = new Chart(cpuCtx, {
            type: 'line',
            data: {
                labels: Array(MAX_DATA_POINTS).fill(''),
                datasets: [{
                    data: Array(MAX_DATA_POINTS).fill(null),
                    borderColor: '#a78bfa',
                    backgroundColor: 'rgba(167, 139, 250, 0.1)',
                    fill: true
                }]
            },
            options: chartOptions
        });
    }

    // Backup disk stats
    // Global tooltip system — appends to <body> to escape overflow:hidden containers
    (function() {
        const tip = document.createElement('div');
        tip.id = 'phvTooltip';
        tip.style.cssText = 'position:fixed;z-index:99999;background:var(--bg-primary,#1a1a2e);color:var(--text-primary,#e0e0e0);border:1px solid var(--border-color,#333);border-radius:0.375rem;padding:0.4rem 0.6rem;font-size:0.7rem;font-weight:400;line-height:1.4;max-width:280px;pointer-events:none;box-shadow:0 4px 12px rgba(0,0,0,0.4);display:none;';
        document.body.appendChild(tip);

        document.addEventListener('mouseover', function(e) {
            const el = e.target.closest('[data-tip]');
            if (!el) { tip.style.display = 'none'; return; }
            tip.textContent = el.getAttribute('data-tip');
            tip.style.display = 'block';
            const r = el.getBoundingClientRect();
            let top = r.top - tip.offsetHeight - 6;
            let left = r.left + r.width / 2 - tip.offsetWidth / 2;
            // keep within viewport
            if (top < 4) top = r.bottom + 6;
            if (left < 4) left = 4;
            if (left + tip.offsetWidth > window.innerWidth - 4) left = window.innerWidth - tip.offsetWidth - 4;
            tip.style.top = top + 'px';
            tip.style.left = left + 'px';
        });
        document.addEventListener('mouseout', function(e) {
            const el = e.target.closest('[data-tip]');
            if (el) tip.style.display = 'none';
        });
    })();

    function fmtBytes(bytes) {
        if (bytes >= 1099511627776) return (bytes / 1099511627776).toFixed(1) + ' TB';
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(1) + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
        return (bytes / 1024).toFixed(0) + ' KB';
    }

    async function fetchVolumeStats() {
        try {
            const res = await fetch('adminAPI.php?action=getVolumeStats');
            const data = await res.json();
            if (!data.success) return;

            const volContainer = document.getElementById('storageVolumes');
            const card = document.getElementById('storageCard');
            const icon = document.getElementById('storageIcon');
            let html = '';
            let worstPerc = 0;
            let hasWarning = false;

            data.volumes.forEach((vol, idx) => {
                const perc = vol.perc;
                if (perc > worstPerc) worstPerc = perc;

                let barColor, warnHtml = '';
                if (perc > 90) {
                    barColor = 'var(--danger)';
                    warnHtml = ' <span style="color:var(--danger);font-weight:600;">&#9888;</span>';
                    hasWarning = true;
                } else if (perc > 75) {
                    barColor = 'var(--warning)';
                    warnHtml = ' <span style="color:var(--warning);font-weight:600;">&#9888;</span>';
                    hasWarning = true;
                } else {
                    barColor = 'var(--success)';
                }

                // Extra detail for backup info
                let extraDetail = '';
                if (vol.name === 'Backups') {
                    extraDetail = data.backupCount + ' backup' + (data.backupCount !== 1 ? 's' : '') + ' (' + fmtBytes(data.backupTotalSize) + ')';
                }
                if (vol.name === 'Data' && !data.backupMounted) {
                    extraDetail = data.backupCount + ' backup' + (data.backupCount !== 1 ? 's' : '') + ' (' + fmtBytes(data.backupTotalSize) + ')';
                }

                // One line per volume (2.56): name, bar, usage. The mount path and the free
                // space moved to the title -- they were two more lines per volume in a card
                // that is glanced at, not read.
                const title = escapeAttr(`${vol.path} — ${vol.freeH} free${extraDetail ? ' — ' + extraDetail : ''}`);
                html += `<div class="vol-row" title="${title}">
                        <span class="vol-name">${vol.name}</span>
                        <div class="vol-bar"><div class="vol-fill" style="width:${perc}%;background:${barColor};"></div></div>
                        <span class="vol-use">${vol.usedH}/${vol.totalH}${warnHtml}</span>
                    </div>`;
                if (extraDetail && vol.name === 'Backups') html += `<div class="vol-note">${extraDetail}</div>`;
            });

            // Warnings — compact single line each
            if (!data.backupMounted) {
                html += '<div class="vol-warn" style="color:var(--danger);" title="Backups are being written to the data volume. Mount a separate volume at /opt/stateful/backups.">&#9888; No dedicated backup volume</div>';
                hasWarning = true;
            }

            if (data.orphanedCount > 0) {
                html += `<div class="vol-warn" style="color:var(--warning);">&#9888; ${data.orphanedCount} orphaned record${data.orphanedCount !== 1 ? 's' : ''} <button onclick="purgeOrphanedBackups()">Clean up</button></div>`;
                hasWarning = true;
            }

            volContainer.innerHTML = html;

            // Card border + icon color based on worst status
            if (worstPerc > 90 || (!data.backupMounted)) {
                card.style.borderLeft = '3px solid var(--danger)';
                icon.style.background = 'rgba(var(--danger-rgb,220,53,69),0.15)';
                icon.style.color = 'var(--danger)';
            } else if (worstPerc > 75) {
                card.style.borderLeft = '3px solid var(--warning)';
                icon.style.background = 'rgba(var(--warning-rgb,255,193,7),0.15)';
                icon.style.color = 'var(--warning)';
            } else {
                card.style.borderLeft = 'none';
                icon.className = 'stat-icon disk';
                icon.style.background = '';
                icon.style.color = '';
            }
        } catch(e) {}
    }

    // Start stats polling for charts
    function startStatsPolling() {
        fetchSystemStats();
        fetchVolumeStats();
        statsPollTimer = setInterval(fetchSystemStats, STATS_POLL_INTERVAL);
        setInterval(fetchVolumeStats, 60000); // refresh volume stats every 60s
    }

    // Fetch system stats and update charts
    async function fetchSystemStats() {
        try {
            const response = await fetch('adminAPI.php?action=getSystemStats');
            const data = await response.json();

            if (data.success) {
                // Update memory display
                document.getElementById('statMemory').textContent = data.memory.used;
                document.getElementById('statMemoryDetail').textContent = `of ${data.memory.total} total`;

                // Update CPU display
                document.getElementById('statCpu').textContent = data.cpu.utilization;

                // Update charts
                updateChart(memoryChart, data.memory.percent);
                updateChart(cpuChart, data.cpu.percent);
            }
        } catch (error) {
            console.error('Failed to fetch system stats:', error);
        }
    }

    // Update chart with new data point
    function updateChart(chart, value) {
        const data = chart.data.datasets[0].data;
        data.push(value);
        if (data.length > MAX_DATA_POINTS) {
            data.shift();
        }
        chart.update('none'); // 'none' for smooth animation
    }

    function startPolling() {
        fetchWorldStatus();
        pollTimer = setInterval(fetchWorldStatus, POLL_INTERVAL);
    }

    function updateTime() {
        const now = new Date();
        const timeStr = now.toLocaleString('en-US', {
            timeZone: SERVER_TIMEZONE,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false
        }).replace(',', '');
        // Get timezone abbreviation
        const tzAbbr = now.toLocaleString('en-US', { timeZone: SERVER_TIMEZONE, timeZoneName: 'short' }).split(' ').pop();
        document.getElementById('currentTime').textContent = `${timeStr} ${tzAbbr}`;
    }

    async function fetchWorldStatus() {
        try {
            const response = await fetch('adminAPI.php?action=getWorlds');
            const data = await response.json();

            if (data.success) {
                updateWorldsDisplay(data.worlds);
                updateLogsPulse(data.events);
                updateStats(data.worlds);
                updateAiContextWorlds(data.worlds);
            }
        } catch (error) {
            console.error('Failed to fetch world status:', error);
        }
    }

    // Worlds Hugin's "About" picker can offer.
    //
    // 2.45: this used to build an <optgroup> of "world:<name>" context values, one per
    // world log, and it ran only ONCE (a `populated` latch) -- so a world created after
    // the page loaded never appeared. It is now just a name list, re-rendered on every
    // poll, because the panel's picker is a hint about what the operator is asking about
    // rather than a selector for which log gets pasted into the prompt.
    function updateAiContextWorlds(worlds) {
        aiKnownWorlds = (worlds || []).map(function (w) { return w.name; });
        if (typeof aiRenderContextOptions === 'function') aiRenderContextOptions();
    }

    // Convert mode to display text (e.g., "create" -> "Creating")
    function getModeDisplayText(mode) {
        const modeMap = {
            'running': 'Running',
            'stopped': 'Stopped',
            'create': 'Creating',
            'update': 'Updating',
            'delete': 'Deleting',
            'start': 'Starting',
            'stop': 'Stopping',
            'starting': 'Starting',
            'stopping': 'Stopping',
            'backup': 'Backup',
            // 2.55 -- keep in step with the PHP map above and the .status-badge rules in
            // phvalheimStyles.css. This is the copy the 5-second dashboard poll uses, so a
            // mode missing HERE only shows up after the first refresh.
            'repackage': 'Repackaging',
            'repackaging': 'Repackaging',
            // Same three additions as the PHP map. This is the copy the 5-second poll uses,
            // so omitting them here would put the capitalised label on the page and then
            // replace it with the raw lowercase mode on the first refresh.
            'creating': 'Creating',
            'updating': 'Updating',
            'broken': 'Needs attention'
        };
        return modeMap[mode] || mode;
    }

    function updateWorldsDisplay(worlds) {
        const onlineBody = document.getElementById('onlineWorldsBody');
        const offlineBody = document.getElementById('offlineWorldsBody');
        const existingWorldNames = new Set(worlds.map(w => w.name));

        // Remove rows for deleted worlds from both sections
        [onlineBody, offlineBody].forEach(tbody => {
            const rows = tbody.querySelectorAll('tr[data-world]');
            rows.forEach(row => {
                const worldName = row.getAttribute('data-world');
                if (!existingWorldNames.has(worldName)) {
                    row.remove();
                }
            });
        });

        // Separate and sort worlds
        const onlineWorlds = worlds.filter(w => w.mode !== 'stopped');
        const offlineWorlds = worlds.filter(w => w.mode === 'stopped')
            .sort((a, b) => new Date(b.dateUpdated || '1970-01-01') - new Date(a.dateUpdated || '1970-01-01'));

        // Process online worlds
        onlineWorlds.forEach(world => {
            let row = document.querySelector(`tr[data-world="${world.name}"]`);
            if (row) {
                const currentSection = row.getAttribute('data-section');
                if (currentSection !== 'online') {
                    row.setAttribute('data-section', 'online');
                    onlineBody.appendChild(row);
                }
                updateWorldRow(row, world);
            } else {
                // Create new row
                const newRow = createWorldRow(world, 'online');
                onlineBody.appendChild(newRow);
                initWorldChartsForRow(newRow, world.name);
            }
        });

        // Process offline worlds (sorted by dateUpdated)
        //
        // Update in place FIRST, and only reorder if the order actually changed.
        //
        // This used to call offlineBody.appendChild(row) for every offline world on every
        // poll, to force sorted order. appendChild on a node that is already in the document
        // MOVES it -- detach plus re-insert -- so every five seconds the entire tbody was
        // torn down and rebuilt. That resets the scroll position, drops any text selection,
        // and cancels a hover. With a few dozen offline worlds the table was effectively
        // unscrollable: you would get about four seconds before being thrown back to the top.
        //
        // The sort key is dateUpdated, which changes rarely, so in the normal case the order
        // is already correct and the right number of DOM moves is zero.
        offlineWorlds.forEach(world => {
            let row = document.querySelector(`tr[data-world="${world.name}"]`);
            if (row) {
                if (row.getAttribute('data-section') !== 'offline') {
                    row.setAttribute('data-section', 'offline');
                    offlineBody.appendChild(row);
                }
                updateWorldRow(row, world);
            } else {
                const newRow = createWorldRow(world, 'offline');
                offlineBody.appendChild(newRow);
                initWorldChartsForRow(newRow, world.name);
            }
        });

        reorderRowsIfChanged(offlineBody, offlineWorlds.map(w => w.name));

        // Update section counts
        document.getElementById('onlineWorldsCount').textContent = onlineWorlds.length;
        document.getElementById('offlineWorldsCount').textContent = offlineWorlds.length;

        // Handle "no worlds" rows
        updateNoWorldsRow(onlineBody, onlineWorlds.length, 'online');
        updateNoWorldsRow(offlineBody, offlineWorlds.length, 'offline');

        // Reflow overflow menus after DOM updates
        reflowActionGroups();
    }

    // Put a tbody's rows into `desiredNames` order, doing NOTHING when they are already in
    // it. The check is the whole point: an unconditional reorder is indistinguishable from a
    // needed one to the DOM, and both reset the user's scroll position.
    //
    // When a reorder IS needed, it is done in one DocumentFragment so the table reflows once
    // rather than once per row.
    function reorderRowsIfChanged(tbody, desiredNames) {
        if (!tbody) return;

        const rows = Array.from(tbody.querySelectorAll('tr[data-world]'));
        const current = rows.map(tr => tr.getAttribute('data-world'));

        // Joined on NUL, which a world name cannot contain -- a comma or a space could
        // appear in a name and make two different orderings compare equal, skipping a
        // reorder that was genuinely needed.
        //
        // Written as the ESCAPE \u0000, never a literal NUL byte. A raw NUL in a source
        // file makes grep treat the whole file as binary and report nothing at all, which
        // is exactly how this line hid from three searches after it was first written.
        if (current.join('\u0000') === desiredNames.join('\u0000')) return;

        const byName = new Map(rows.map(tr => [tr.getAttribute('data-world'), tr]));
        const frag = document.createDocumentFragment();
        desiredNames.forEach(name => {
            const tr = byName.get(name);
            if (tr) { frag.appendChild(tr); byName.delete(name); }
        });
        // Anything the caller did not name keeps its place at the end rather than being
        // dropped -- losing a row here would silently remove a world from the table.
        byName.forEach(tr => frag.appendChild(tr));

        tbody.appendChild(frag);
    }

    function updateWorldRow(row, world) {
        // Update status badge
        const statusCell = row.querySelector('td:first-child');
        const badge = statusCell.querySelector('.status-badge');
        if (badge) {
            const effMode = effectiveWorldMode(world);
            badge.className = `status-badge ${effMode}`;
            badge.innerHTML = `<span class="status-dot"></span>${getModeDisplayText(effMode)}${row.getAttribute('data-section') === 'online' ? playersPillHtml(world) : ''}`;
        }

        // Update mod count badge
        const modCountBadge = row.querySelector('.mods-count-badge');
        if (modCountBadge) {
            modCountBadge.textContent = world.modCount;
        }

        // 2.58: the update badge on Settings follows the poll too, or a badge the PHP rendered
        // would outlive the update it announced, and one that appeared mid-session never show.
        const settingsBtn = row.querySelector('[data-action="settings"]');
        if (settingsBtn) {
            const oldBadge = settingsBtn.querySelector('.update-badge');
            if (oldBadge) oldBadge.remove();
            settingsBtn.insertAdjacentHTML('beforeend', updateBadgeHtml(world));
        }

        updateRestartPendingBadge(row, world);

        // Update action buttons
        updateActionButtons(row, world);
    }

    // "restart pending" has to be ADDED and REMOVED here, not just added: the badge clears
    // when the world restarts, and a poll that can only ever set it would leave the dashboard
    // claiming a restart was still owed on a world that had just had one.
    function updateRestartPendingBadge(row, world) {
        const nameCell = row.querySelector('.world-name');
        if (!nameCell) { return; }
        const existing = nameCell.parentNode.querySelector('.restart-pending-badge');
        const pending = Array.isArray(world.restartPending) ? world.restartPending : [];

        if (!pending.length) {
            if (existing) { existing.remove(); }
            return;
        }
        const title = 'Saved, but not applied until the world restarts: ' + pending.join(', ');
        if (existing) {
            existing.title = title;
            return;
        }
        const badge = document.createElement('span');
        badge.className = 'restart-pending-badge';
        badge.title = title;
        badge.textContent = 'restart pending';
        nameCell.insertAdjacentElement('afterend', badge);
    }

    // A vanilla world may run with no password at all -- verified against the game: with
    // `-public 0` and no `-password` it reports "Opened Steam server / Game server connected"
    // and serves normally. What it will NOT do is start LISTED without one; `-public 1` with an
    // empty password dies on "Error bad password: The password is too short".
    //
    // So the listing toggle is the thing that depends on the password, not the other way round.
    // Rather than let someone switch listing on and meet that error at boot -- or a save that
    // bounces off the endpoint -- the toggle is disabled and says why while the field is empty.
    // The server re-checks regardless: saveWorldOptions() and createWorld() both refuse
    // listed=1 with no password.
    function syncListedAvailability() {
        const pw = document.getElementById('settingsWorldPassword');
        const listed = document.getElementById('settingsListedToggle');
        const note = document.getElementById('settingsListedBlocked');
        if (!pw || !listed) { return; }

        // A MISSING PASSWORD IS THE ONLY THING THAT BLOCKS LISTING. Do not OR a crossplay
        // term into the condition below: a pre-release of 2.53 did exactly that, reasoned
        // from "a PlayFab world has no address for the Steam browser to advertise" and never
        // measured. Crossplay worlds listed fine before 2.53, so that gate took away a
        // working feature. The password gate stays because Valheim genuinely refuses to boot
        // `-public 1` with an empty one.
        //
        // The build's cpfb marker pins that term out of this file -- keep the prose free of
        // the pattern it greps for, or the comment itself fails the check.
        const blocked = pw.value.trim() === '';

        listed.disabled = blocked;
        if (note) { note.style.display = blocked ? '' : 'none'; }
        const row = document.getElementById('settingsListedRow');
        if (row) { row.style.opacity = blocked ? '0.6' : ''; }

        // Untick on the way out, don't just grey it. A disabled-but-ticked box still posts
        // listed:1 from a form that is telling the operator it cannot be listed, and the save
        // would then fail with an error the UI had already claimed to prevent.
        if (blocked && listed.checked) { listed.checked = false; }
    }

    // Used by the row builder below, which writes the whole <tr> at once rather than patching it.
    function restartPendingBadgeHtml(world) {
        const pending = Array.isArray(world.restartPending) ? world.restartPending : [];
        if (!pending.length) { return ''; }
        const title = escapeAttr('Saved, but not applied until the world restarts: ' + pending.join(', '));
        return `<span class="restart-pending-badge" title="${title}">restart pending</span>`;
    }

    function escapeAttr(s) {
        return String(s).replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                        .replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    // The Launch button for a RUNNING world. launchHref is null when the world is a VANILLA
    // crossplay one whose lobby has not registered a join code yet -- interpolating that
    // straight into the markup produced href="null", a link that silently goes nowhere.
    //
    // MUST mirror the PHP render in getWorldsData() branch for branch. That render runs once on
    // load and this one replaces it on every 5-second poll, so a branch that exists in only one
    // of them is a control that appears and then disappears a few seconds later -- which is how
    // the vanilla crossplay button was wrong before, and it is not obvious from either file
    // alone. Both take their values from the same get*JoinInfo() pair.
    // One place that renders the code chip, so the three call sites below cannot disagree about
    // what a present-vs-absent code looks like.
    function joinCodeChipHtml(code) {
        if (code) {
            return `<span class="join-code-chip" data-action="joincode" title="${escapeAttr('Crossplay join code. Enter it in Valheim’s Join by code box.')}">code ${escapeAttr(code)}</span>`;
        }
        return `<span class="join-code-chip pending" data-action="joincode" title="${escapeAttr('Crossplay world: the lobby has not registered its join code yet. It usually appears within 30 seconds.')}">code waiting&hellip;</span>`;
    }

    // The single Mods entry point. ONE definition, used by all three row branches and by the
    // poll updater, because hand-copied ternaries are how a gate like this goes stale.
    //
    // This replaces three separate buttons -- Edit Mods, Configs and View N. They were three
    // doors to one subject, sitting next to each other, with different availability rules and
    // no way to tell from the row why any of them was grey. Now the row has one door and the
    // modal behind it explains the rules.
    //
    // `reachable` is passed in rather than derived from world.mode here so each caller states
    // its own case: running and stopped both reach the hub, every transitional mode does not.
    // Mid-update there is nothing coherent to show or change -- the mod list is being rewritten
    // and there is nothing to repackage -- so the button is disabled rather than lying.
    // 2.58 twins of the PHP playersPillHtml() / updateBadgeHtml() above the table. Three render
    // sites share them: the online template, the Settings button, and updateWorldRow() -- which
    // rewrites the pill and the button on every poll, so a count or badge the PHP rendered would
    // otherwise be wiped by the first tick (the 5s poll clobbers markup: a known trap here).
    const PLAYER_GLYPH = <?php echo json_encode(PHV_PLAYER_GLYPH); ?>;   // the PHP twin's literal
    function playersPillHtml(world) {
        if (world.mode !== 'running') return '';   // see the PHP twin: running only
        if (!world.player_count_at) return '';
        const n = parseInt(world.player_count, 10) || 0;
        const title = `${n} player${n === 1 ? '' : 's'} online. Reported by the PhValheim Companion running on this world's server. Last read ${escapeAttr(String(world.player_count_at))} (source: ${escapeAttr(String(world.player_count_source || 'none'))}); refreshed every two minutes.`;
        return `<span class="status-players world-players-value" title="${title}" aria-label="${n} players online">${PLAYER_GLYPH}${n}</span>`;
    }
    function updateBadgeHtml(world) {
        const game = world.update_available_game ? 1 : 0;
        const mods = parseInt(world.update_available_mods, 10) || 0;
        if (!game && !mods) return '';
        const what = [];
        if (game) what.push('Valheim server');
        if (mods) what.push(`${mods} mod${mods === 1 ? '' : 's'}`);
        const state = world.update_state === 'pending' ? 'Update pending' : 'Update available';
        const list = String(world.update_mods_list || '').trim();
        const title = `${state}: ${what.join(', ')}.`
            + (list ? '&#10;' + escapeAttr(list).replace(/\n/g, '&#10;') : '')
            + '&#10;Open Settings &rarr; Updates for this world.';
        return `<span class="update-badge" title="${title}">${game + mods}</span>`;
    }

    function modsButtonHtml(world, reachable) {
        if (world.vanilla) {
            return `<span class="action-btn disabled" data-action="mods" title="This is a vanilla world — it runs no mods. Turn off &quot;Vanilla world&quot; in Settings to add mods.">Mods</span>`;
        }
        if (!reachable) {
            return `<span class="action-btn disabled" data-action="mods" title="This world is mid-operation. Mods can be viewed and changed once it is running or stopped.">Mods</span>`;
        }
        return `<a href="#" onclick="showModsHub('${escapeAttr(world.name)}'); return false;" class="action-btn primary" data-action="mods">`
             + `Mods <span class="mods-count-badge">${world.modCount}</span></a>`;
    }

    function launchButtonHtml(world) {
        if (!world.launchHref) {
            // No launch link, and TWO different worlds land here -- see the long comment on the
            // matching PHP branch. A VANILLA crossplay world has no href permanently and by
            // design, so its join code is the only way in and must be shown. Only a world whose
            // lobby has not registered a code yet is genuinely "starting".
            // With a code: a real Launch button that opens the how-to-join modal, exactly as
            // the public card does. Without one: nothing to show yet, so the button stays
            // disabled and the chip says the code is coming. This branch MUST agree with the
            // PHP above -- the server renders the row once and this replaces it five seconds
            // later, so a button that exists in only one of them appears and then vanishes.
            if (world.launchJoinCode) {
                const t = escapeAttr('Crossplay world: shows the join code and how to use it. There is no address to launch.');
                return `<a href="#" class="action-btn success" data-action="launch" data-joincode="${escapeAttr(world.launchJoinCode)}"`
                     + ` onclick="showJoinCodeModal(this); return false;" title="${t}">Launch</a>${joinCodeChipHtml(world.launchJoinCode)}`;
            }

            const waiting = escapeAttr('Crossplay world: waiting for its join code. It usually appears within 30 seconds of the world starting.');
            return `<span class="action-btn disabled" data-action="launch" title="${waiting}">Launch</span>${joinCodeChipHtml(null)}`;
        }

        // MODDED + crossplay (2.53): the link installs mods and starts Valheim, but cannot
        // connect. The code goes beside it for Valheim's "Join by code" box. A null code is
        // shown as waiting rather than as an empty code.
        if (world.launchPlayfab) {
            const launchTitle = escapeAttr('Installs mods and starts Valheim. This world is crossplay, '
                + 'so it cannot be joined by IP -- use Join by code in Valheim once it is running.');
            return `<a href="${world.launchHref}" class="action-btn success" data-action="launch" title="${launchTitle}">Launch</a>${joinCodeChipHtml(world.launchJoinCode)}`;
        }

        return `<a href="${world.launchHref}" class="action-btn success" data-action="launch">Launch</a>`;
    }

    function createWorldRow(world, section) {
        const row = document.createElement('tr');
        row.setAttribute('data-world', world.name);
        row.setAttribute('data-section', section);

        const isOnline = section === 'online';
        const betaBadge = world.beta ? '<span class="status-badge" style="background: rgba(248,113,113,0.15); color: var(--danger); margin-left: 0.25rem;">BETA</span>' : '';

        // ONE action group per row (2.56), in a fixed order whatever the state, so a button is
        // always in the same place: Launch Start Stop | Mods Update Settings | Logs Delete.
        // Disabled ones are hidden by CSS, never reordered. Actions and Configure used to be
        // two cells, each too narrow for its buttons at common widths, so Settings and Delete
        // sat behind a "..." menu on every stopped world. Keep this in step with the two PHP
        // render sites above: the server renders the row once and this replaces it in 5s.
        const logsHtml = `<a href="#" onclick="window.open('world_logs.php?world=${encodeURIComponent(world.name)}','worldLogs_' + world.name.replace(/[^A-Za-z0-9_]/g, '_'),'resizable,height=820,width=1500'); return false;" class="action-btn" data-action="logs" title="PhValheim's activity on this world and the Valheim log">Logs</a>`;
        const settingsHtml = `<a href="#" onclick="showSettingsModal('${world.name}'); return false;" class="action-btn" data-action="settings">Settings${updateBadgeHtml(world)}</a>`;
        let actionsHtml;
        if (world.mode === 'running') {
            actionsHtml = `
                ${launchButtonHtml(world)}
                <span class="action-btn disabled" data-action="start">Start</span>
                <a href="?stop_world=${encodeURIComponent(world.name)}" class="action-btn" data-action="stop">Stop</a>
                ${modsButtonHtml(world, true)}
                <a href="?update_world=${encodeURIComponent(world.name)}" class="action-btn" data-action="update">Update</a>
                ${settingsHtml}
                ${logsHtml}
                <span class="action-btn disabled" data-action="delete">Delete</span>`;
        } else if (world.mode === 'stopped') {
            actionsHtml = `
                <span class="action-btn disabled" data-action="launch">Launch</span>
                <a href="?start_world=${encodeURIComponent(world.name)}" class="action-btn success" data-action="start">Start</a>
                <span class="action-btn disabled" data-action="stop">Stop</span>
                ${modsButtonHtml(world, true)}
                <a href="?update_world=${encodeURIComponent(world.name)}" class="action-btn" data-action="update">Update</a>
                ${settingsHtml}
                ${logsHtml}
                <a href="?delete_world=${encodeURIComponent(world.name)}" class="action-btn danger" data-action="delete">Delete</a>`;
        } else {
            actionsHtml = `
                <span class="action-btn disabled" data-action="launch">Launch</span>
                <span class="action-btn disabled" data-action="start">Start</span>
                <span class="action-btn disabled" data-action="stop">Stop</span>
                ${modsButtonHtml(world, false)}
                <span class="action-btn disabled" data-action="update">Update</span>
                ${settingsHtml}
                ${logsHtml}
                <span class="action-btn disabled" data-action="delete">Delete</span>`;
        }

        row.innerHTML = `
            <td>
                <span class="status-badge ${effectiveWorldMode(world)}">
                    <span class="status-dot"></span>
                    ${getModeDisplayText(effectiveWorldMode(world))}${isOnline ? playersPillHtml(world) : ''}
                </span>
                ${betaBadge}
            </td>
            <td><span class="world-name">${world.name}</span>${restartPendingBadgeHtml(world)}</td>
            <td><div class="action-group">${actionsHtml}</div></td>
            <td>
                <div class="world-resources" data-world="${world.name}">
                    <div class="world-resource-item">
                        <span class="resource-label">MEM</span>
                        <canvas class="world-mem-chart" width="60" height="20"></canvas>
                        <span class="resource-value world-mem-value">—</span>
                    </div>
                    ${world.vanilla ? '' : `
                    <div class="world-resource-item">
                        <span class="resource-label">HEALTH</span>
                        <div class="world-load-bar" title="Server tick rate (target: 50 TPS). 45-50 = healthy, 35-44 = busy, below 35 = lagging. Low TPS means the server can't keep up with game updates.">
                            <div class="world-load-fill" style="width:0%"></div>
                        </div>
                        <span class="resource-value world-load-value">—</span>
                    </div>`}
                    ${'' /* players: in the Status pill; an update: on the Settings button (2.58) */}
                </div>
            </td>`;

        return row;
    }

    function initWorldChartsForRow(row, worldName) {
        const container = row.querySelector('.world-resources');
        if (!container) return;

        const memCanvas = container.querySelector('.world-mem-chart');

        if (memCanvas) {
            const miniChartOptions = {
                responsive: false,
                maintainAspectRatio: false,
                animation: { duration: 200 },
                plugins: { legend: { display: false }, tooltip: { enabled: false } },
                scales: {
                    x: { display: false },
                    y: { display: false, min: 0, max: 100 }
                },
                elements: {
                    point: { radius: 0 },
                    line: { tension: 0.3, borderWidth: 1.5 }
                }
            };

            worldCharts[worldName] = {
                mem: new Chart(memCanvas, {
                    type: 'line',
                    data: {
                        labels: Array(15).fill(''),
                        datasets: [{ data: [], borderColor: '#22d3ee', backgroundColor: 'rgba(34, 211, 238, 0.1)', fill: true }]
                    },
                    options: miniChartOptions
                }),
                memData: []
            };
        }
    }

    function updateNoWorldsRow(tbody, count, section) {
        let noWorldsRow = tbody.querySelector('.no-worlds-row');

        if (count === 0) {
            if (!noWorldsRow) {
                noWorldsRow = document.createElement('tr');
                noWorldsRow.className = 'no-worlds-row';
                noWorldsRow.setAttribute('data-section', section);
                noWorldsRow.innerHTML = `<td colspan="7" style="text-align: center; padding: 1.5rem; color: var(--text-muted);">No ${section} worlds</td>`;
                tbody.appendChild(noWorldsRow);
            }
        } else if (noWorldsRow) {
            noWorldsRow.remove();
        }
    }

    function updateActionButtons(row, world) {
        // Find buttons by data-action attribute (works regardless of position — inline or in overflow menu)
        const findBtn = (attr) => row.querySelector(`[data-action="${attr}"]`);

        const launchBtn = findBtn('launch');
        const startBtn = findBtn('start');
        const stopBtn = findBtn('stop');

        if (launchBtn && startBtn && stopBtn) {
            // The join-code chip is a SIBLING of the launch button, not part of it.
            //
            // launchButtonHtml() returns the anchor AND the chip for a crossplay world, so
            // assigning it to launchBtn.outerHTML re-inserts a chip every time -- while
            // findBtn('launch') only ever matches the anchor, so the previous chip is left
            // behind. At a 5s poll that stacked one more copy of the join code every five
            // seconds until the row was unreadable.
            //
            // Remove it up front, unconditionally: the branches below then either re-add
            // exactly one (running + crossplay) or none. Doing it here rather than only in
            // the running branch also clears a stale code off a world that has just stopped,
            // which would otherwise sit there advertising a lobby that no longer exists.
            const staleChip = findBtn('joincode');
            if (staleChip) { staleChip.remove(); }

            if (world.mode === 'running') {
                launchBtn.outerHTML = launchButtonHtml(world);
                startBtn.outerHTML = `<span class="action-btn disabled" data-action="start">Start</span>`;
                stopBtn.outerHTML = `<a href="?stop_world=${encodeURIComponent(world.name)}" class="action-btn" data-action="stop">Stop</a>`;
            } else if (world.mode === 'stopped') {
                launchBtn.outerHTML = `<span class="action-btn disabled" data-action="launch">Launch</span>`;
                startBtn.outerHTML = `<a href="?start_world=${encodeURIComponent(world.name)}" class="action-btn success" data-action="start">Start</a>`;
                stopBtn.outerHTML = `<span class="action-btn disabled" data-action="stop">Stop</span>`;
            } else {
                launchBtn.outerHTML = `<span class="action-btn disabled" data-action="launch">Launch</span>`;
                startBtn.outerHTML = `<span class="action-btn disabled" data-action="start">Start</span>`;
                stopBtn.outerHTML = `<span class="action-btn disabled" data-action="stop">Stop</span>`;
            }
        }

        const updateBtn = findBtn('update');
        const deleteBtn = findBtn('delete');

        if (updateBtn && deleteBtn) {
            // Update: stopped OR running (2.58; the engine restarts a running world it updated).
            // Delete: stopped only.
            if (world.mode === 'stopped' || world.mode === 'running') {
                updateBtn.outerHTML = `<a href="?update_world=${encodeURIComponent(world.name)}" class="action-btn" data-action="update">Update</a>`;
            } else {
                updateBtn.outerHTML = `<span class="action-btn disabled" data-action="update">Update</span>`;
            }
            if (world.mode === 'stopped') {
                deleteBtn.outerHTML = `<a href="?delete_world=${encodeURIComponent(world.name)}" class="action-btn danger" data-action="delete">Delete</a>`;
            } else {
                deleteBtn.outerHTML = `<span class="action-btn disabled" data-action="delete">Delete</span>`;
            }
        }

        // Deliberately its own block, NOT folded into the && guard above: a page rendered
        // before this button existed (a tab left open across an upgrade) has no mods button,
        // and widening that guard would make Update and Delete stop updating on such a page
        // instead of just this one button.
        //
        // Unlike Update and Delete, the hub stays reachable while the world is RUNNING -- its
        // Mod Configs card is the whole point, and that is the state the editor's own wording
        // promises. The hub decides per-card what a running world may do.
        const modsBtn = findBtn('mods');
        if (modsBtn) {
            modsBtn.outerHTML = modsButtonHtml(
                world, world.mode === 'running' || world.mode === 'stopped');
        }

        // Re-run reflow after button state changes
        reflowActionGroups();
    }

    function updateStats(worlds) {
        const running = worlds.filter(w => w.mode === 'running').length;
        const total = worlds.length;
        document.getElementById('statWorlds').textContent = `${running} / ${total}`;
    }

    // ==========================================
    // Responsive overflow menu for action buttons
    // ==========================================
    function reflowActionGroups() {
        document.querySelectorAll('.worlds-table .action-group').forEach(group => {
            // Ensure overflow container exists
            let overflow = group.querySelector('.action-overflow');
            if (!overflow) {
                overflow = document.createElement('div');
                overflow.className = 'action-overflow';
                overflow.innerHTML = '<span class="action-overflow-trigger" onclick="toggleOverflow(event, this)">&#x22EF;</span><div class="action-overflow-menu"></div>';
                group.appendChild(overflow);
            }
            const menu = overflow.querySelector('.action-overflow-menu');

            // Skip groups whose layout inputs have not changed.
            //
            // Everything below this point MUTATES the DOM -- buttons are pulled out of the
            // overflow menu, the trigger is shown and hidden, and scrollWidth is read back
            // between moves, which forces a synchronous layout each time. Doing that to
            // every row of the table on every five-second poll is what made Active Worlds
            // impossible to scroll: the work is identical each tick, but the browser still
            // reflows and the scroll position still goes.
            //
            // The signature covers the only two things that can change the answer: how wide
            // the group is, and which buttons exist and are enabled. A window resize changes
            // the width, and an action appearing or greying out changes the button list, so
            // both still trigger a genuine reflow -- there is no need for callers to force one.
            const sigBtns = Array.from(group.querySelectorAll('.action-btn'))
                .map(b => (b.textContent || '').trim() + (b.classList.contains('disabled') ? '!' : ''))
                .join(',');
            const sig = group.clientWidth + '|' + sigBtns;
            if (group.dataset.reflowSig === sig) return;
            group.dataset.reflowSig = sig;

            // Move all buttons back from menu to inline (before the overflow div)
            while (menu.firstChild) {
                group.insertBefore(menu.firstChild, overflow);
            }

            // Hide overflow trigger
            overflow.style.display = 'none';

            // Get visible inline buttons (not disabled/hidden, not inside overflow)
            const allBtns = Array.from(group.querySelectorAll(':scope > .action-btn'));
            const visibleBtns = allBtns.filter(btn => !btn.classList.contains('disabled'));

            // Check if content overflows: compare scrollWidth to clientWidth
            if (group.scrollWidth <= group.clientWidth) return;

            // Show overflow trigger and measure its impact
            overflow.style.display = '';

            // Move visible buttons right-to-left into menu until it fits (keep at least 1)
            for (let i = visibleBtns.length - 1; i >= 1; i--) {
                if (group.scrollWidth <= group.clientWidth) break;
                menu.insertBefore(visibleBtns[i], menu.firstChild);
            }
        });
    }

    function toggleOverflow(event, trigger) {
        event.stopPropagation();
        const menu = trigger.nextElementSibling;
        const wasOpen = menu.classList.contains('show');
        document.querySelectorAll('.action-overflow-menu.show').forEach(m => m.classList.remove('show'));
        if (!wasOpen) {
            menu.classList.add('show');
        }
    }

    // Close overflow menus on outside click
    document.addEventListener('click', function(e) {
        if (!e.target.closest('.action-overflow')) {
            document.querySelectorAll('.action-overflow-menu.show').forEach(m => m.classList.remove('show'));
        }
    });

    // Back from world_configs.php lands here as a normal page load carrying the picker's hash.
    // Re-open it so the operator returns to the list they were working through rather than a
    // bare dashboard. Deferred to DOMContentLoaded because the modal's elements and
    // restoreConfigsFromHash() are both defined further down this script.
    document.addEventListener('DOMContentLoaded', restoreConfigsFromHash);

    // Run reflow on load and resize
    reflowActionGroups();
    let reflowTimer;
    window.addEventListener('resize', function() {
        clearTimeout(reflowTimer);
        reflowTimer = setTimeout(reflowActionGroups, 100);
    });

    // Autostart toggle
    function toggleAutostart(worldName, checked) {
        const value = checked ? 1 : 0;
        fetch(`setters.php?type=autostart&value=${value}&worldName=${encodeURIComponent(worldName)}`);
    }

    // ---- The Mods hub ----
    // Two cards, because there are exactly two things an operator does with a world's mods and
    // they have different rules. The cards state those rules; the old row buttons only greyed
    // out, which told the operator nothing about why.
    //
    // The world's mode is read LIVE from getWorlds when the hub opens rather than being passed
    // in from the clicked button. The button's own availability is refreshed by the 5-second
    // poll, but a hub left open across a state change would otherwise keep offering Mod Catalog
    // on a world that has since started -- and saving a mod list calls updateWorld(), which
    // sets mode='update'. That path ALWAYS ends stopped, so it would silently drop every
    // connected player. The row button is the only thing enforcing that rule today, so this
    // must not become a second, weaker copy of it.
    async function showModsHub(worldName) {
        document.getElementById('modsHubTitle').textContent = `Mods - ${worldName}`;
        document.getElementById('modsHubCards').innerHTML = '<div style="opacity:.7;">Loading&hellip;</div>';
        document.getElementById('modsHubList').innerHTML = '<li style="opacity:.7;">Loading&hellip;</li>';
        document.getElementById('modsHubInstalled').open = false;
        document.getElementById('modsHubOverlay').classList.add('show');

        renderModsHubCards(worldName, null);
        loadModsHubInstalled(worldName);

        try {
            const r = await fetch('adminAPI.php?action=getWorlds');
            const d = await r.json();
            const list = d.worlds || d || [];
            const w = (Array.isArray(list) ? list : []).find(x => x.name === worldName);
            renderModsHubCards(worldName, w || null);
        } catch (e) {
            // Keep the cards from the unknown-state render rather than blanking the hub: the
            // Mod Configs card is safe in every state, and Mod Catalog stays closed.
            renderModsHubCards(worldName, null);
        }
    }

    // `world` null means "state not known yet, or could not be read". Mod Catalog is closed in
    // that case -- fail closed, since the whole point of the gate is that it must not open on a
    // running world.
    function renderModsHubCards(worldName, world) {
        const mode    = world ? world.mode : null;
        const stopped = mode === 'stopped';
        const live    = mode === 'running' || mode === 'stopped';

        const catalogBody =
            'Choose which mods this world runs, and pin versions. Saving rebuilds the modpack, '
          + 'so the world has to be stopped first &mdash; and it stays stopped when the rebuild '
          + 'finishes.';
        const catalogWhy = stopped
            ? ''
            : (mode === null
                ? '<div class="mods-hub-why">Checking this world&rsquo;s state&hellip;</div>'
                : `<div class="mods-hub-why">Unavailable: this world is <b>${escapeHtmlBasic(getModeDisplayText(mode))}</b>. Stop it first.</div>`);

        const configsBody =
            'Change the settings inside the mods this world already runs &mdash; one mod at a '
          + 'time. Nothing is reinstalled and nobody is disconnected; players pick the new '
          + 'settings up the next time they launch through PhValheim.';
        const configsWhy = live
            ? ''
            : '<div class="mods-hub-why">Unavailable until this world is running or stopped.</div>';

        const card = (enabled, onclick, icon, title, body, why) => enabled
            ? `<a href="#" class="mods-hub-card" onclick="${onclick}">`
              + `<div class="mods-hub-card-title">${icon} ${title}</div>`
              + `<div class="mods-hub-card-body">${body}</div></a>`
            : `<div class="mods-hub-card disabled">`
              + `<div class="mods-hub-card-title">${icon} ${title}</div>`
              + `<div class="mods-hub-card-body">${body}</div>${why}</div>`;

        document.getElementById('modsHubCards').innerHTML =
            card(stopped,
                 `location.href='edit_world.php?world=${encodeURIComponent(worldName)}'; return false;`,
                 '&#128230;', 'Mod Catalog', catalogBody, catalogWhy)
          + card(live,
                 `closeModsHub(); showConfigsModal('${escapeAttr(worldName)}'); return false;`,
                 '&#9881;&#65039;', 'Mod Configs', configsBody, configsWhy);
    }

    // The installed list -- what the old View modal showed, kept because it is the only
    // read-only answer to "what does this world actually run".
    async function loadModsHubInstalled(worldName) {
        const list = document.getElementById('modsHubList');
        const sum  = document.getElementById('modsHubInstalledSummary');
        try {
            const response = await fetch(`adminAPI.php?action=getWorldMods&world=${encodeURIComponent(worldName)}`);
            const data = await response.json();

            if (data.success && data.mods.length > 0) {
                sum.textContent = `Installed mods (${data.mods.length})`;
                list.innerHTML = data.mods.map(mod =>
                    `<li><a href="${mod.url}" target="_blank" rel="noopener">${escapeHtmlBasic(mod.name)}</a></li>`
                ).join('');
            } else {
                sum.textContent = 'Installed mods (0)';
                list.innerHTML = '<li style="color: var(--text-muted);">No mods installed</li>';
            }
        } catch (error) {
            list.innerHTML = '<li style="color: var(--danger);">Error loading mods</li>';
        }
    }

    // Which worlds still have pre-2.55 originals parked, and how many. Rendered by PHP because
    // it is a filesystem fact, and the gate below needs it before any fetch completes.
    const cfgMigByWorld = <?php echo json_encode($cfgMigByWorld ?? [], JSON_UNESCAPED_SLASHES); ?>;

    // Worlds whose review the operator has already seen this page-load. The gate is a prompt,
    // not a lock: it must never stand between an operator and starting their world twice.
    const cfgMigSeen = {};

    // THE GATE. Clicking Mods, Start or Settings on a world with parked originals shows the
    // review first, then continues to what was clicked.
    //
    // ONE delegated listener rather than an onclick on each control. Those three actions are
    // rendered in five places between the PHP cards, the three JS row branches and the poll
    // updater, and threading a handler through all of them is exactly the enumeration that
    // shipped 2.53's hammertime bug -- a caller nobody updated. A listener on document also
    // survives the 5-second poll replacing every row, which an attached handler would not.
    //
    // CAPTURE phase, deliberately: the controls carry inline onclick attributes, which fire at
    // the target during bubbling. A capture listener on document runs first, so stopPropagation
    // here prevents the inline handler ever seeing the click. Bubble phase would be too late --
    // the modal would open on top of the thing it was supposed to come before.
    document.addEventListener('click', function (e) {
        const el = e.target.closest('[data-action="start"], [data-action="mods"], [data-action="settings"]');
        if (!el || el.classList.contains('disabled')) { return; }

        const row = el.closest('tr[data-world]');
        const world = row ? row.getAttribute('data-world') : null;
        if (!world || !cfgMigByWorld[world] || cfgMigSeen[world]) { return; }

        e.preventDefault();
        e.stopPropagation();

        // Re-click the SAME element to continue. Re-implementing what each action does would
        // be a second copy of three behaviours -- including the Start link's href and the two
        // modal openers -- and the copy is what goes stale. cfgMigSeen lets the second click
        // through this gate untouched.
        showConfigMigration(world, function () {
            cfgMigSeen[world] = true;
            el.click();
        });
    }, true);

    // ---- The 2.55 config migration review ----
    //
    // Three states per parked file, and they are NOT interchangeable:
    //   accounted  the database holds rows for it -> safe, pre-ticked
    //   empty      it has no non-default values left to lose -> safe, pre-ticked
    //   at_risk    it holds settings the database does not have -> NOT pre-ticked, and the
    //              reason is spelled out. This is the case that made the whole modal
    //              necessary: on a real server three files held 12 such settings, so a
    //              "delete everything" button would have destroyed the only copy.
    //   unreadable the parser failed. Also not pre-ticked -- a file we cannot read is not a
    //              file we can call empty.
    // `onlyWorld` scopes the review to the world the operator was acting on, so a gate in front
    // of Start does not confront them with every other world's leftovers. `onContinue` is the
    // gate's "carry on to what I clicked" -- present only when it was a gate, so the sidebar
    // entry point does not grow a button that continues to nothing.
    let cfgMigContinue = null;
    let cfgMigScope = null;
    // Is there anything left to delete? Drives the Continue label: "Continue without deleting"
    // is only meaningful while a delete is still on the table. Once the last original is gone
    // there is nothing to not-do, and the qualifier reads as an unfinished chore.
    // Starts true (pessimistic): an unread report has not deleted anything, so the explicit
    // wording is the honest one until renderConfigMigration says otherwise.
    let cfgMigHasFiles = true;

    async function showConfigMigration(onlyWorld, onContinue) {
        cfgMigContinue = onContinue || null;
        cfgMigScope = onlyWorld || null;
        cfgMigHasFiles = true;
        document.getElementById('cfgMigOverlay').classList.add('show');
        document.getElementById('cfgMigMsg').textContent = '';
        document.getElementById('cfgMigIntro').innerHTML = '';
        // Hide Delete while loading, and again on every re-render: the report decides whether
        // there is anything left to delete, so an unconditionally visible button would offer
        // to destroy a list that is empty or not yet known.
        document.getElementById('cfgMigDeleteBtn').style.display = 'none';
        // Continue lived in cfgMigMsg before, so clearing that text also cleared the button.
        // With its own slot it has to be cleared explicitly, or a gated visit would leave a
        // Continue behind that a later sidebar visit shows with nothing to continue to.
        document.getElementById('cfgMigContinueWrap').innerHTML = '';
        document.getElementById('cfgMigBody').innerHTML = '<div style="opacity:.7;">Loading&hellip;</div>';
        try {
            const r = await fetch('adminAPI.php?action=getConfigMigrationReport');
            const d = await r.json();
            if (onlyWorld && d && d.worlds) {
                const kept = d.worlds.filter(w => w.world === onlyWorld);
                // Recount the totals for the narrowed set. Passing the server's global totals
                // with a filtered world list would print "3 files cannot be accounted for"
                // above a world that has none -- a true number about the wrong thing.
                d.worlds = kept;
                d.totals = {
                    files: kept.reduce((a, w) => a + w.files.length, 0),
                    at_risk: kept.reduce((a, w) => a + w.at_risk, 0),
                    orphaned: kept.reduce((a, w) => a + (w.orphaned || 0), 0),
                };
            }
            renderConfigMigration(d, onlyWorld);
        } catch (e) {
            document.getElementById('cfgMigBody').innerHTML =
                '<div class="cfg-coverage warn">Could not read the migration report.</div>';
            // A failed report must not strand the operator behind the gate.
            if (cfgMigContinue) { renderConfigMigrationContinue(); }
        }
    }

    function renderConfigMigrationContinue() {
        if (!cfgMigContinue) { return; }
        // "Continue without deleting" ONLY while a delete is still on offer: next to a live
        // delete button the safe choice has to say which of the two decisions it is. With
        // nothing left to delete the qualifier describes a choice that no longer exists, and
        // after a successful delete it reads as though the job is unfinished.
        const wrap = document.getElementById('cfgMigContinueWrap');
        wrap.innerHTML = '<button class="btn btn-sm btn-primary" onclick="continueAfterConfigMigration()">'
                       + (cfgMigHasFiles ? 'Continue without deleting' : 'Continue') + '</button>';
    }

    function continueAfterConfigMigration() {
        const go = cfgMigContinue;
        cfgMigContinue = null;
        document.getElementById('cfgMigOverlay').classList.remove('show');
        if (go) { go(); }
    }

    function renderConfigMigration(d, onlyWorld) {
        const intro = document.getElementById('cfgMigIntro');
        const body  = document.getElementById('cfgMigBody');
        const worlds = (d && d.worlds) || [];
        // Set BEFORE renderConfigMigrationContinue() below, which reads it to pick its label.
        cfgMigHasFiles = worlds.length > 0;

        intro.innerHTML =
            '<p style="font-size:.85rem;line-height:1.5;opacity:.85;margin:0 0 .8rem 0;">'
          + (onlyWorld
                ? `Before you carry on with <b>${escapeHtmlBasic(onlyWorld)}</b>: this world still `
                  + 'has pre-2.55 config files set aside. '
                : '')
          // Short. Three facts and no history lesson: where the settings live now, what these
          // files are, and that the comparison is against the database AS IT STANDS -- which is
          // why a file can show as missing (reset in the editor, forgotten from the stale
          // panel, dropped with its mod). Do NOT claim every setting was migrated and then
          // list counter-examples underneath.
          + '2.55 moved your <code>custom_configs</code> settings into the database, one row '
          + 'per setting, so a mod update cannot wipe them. These are the original files, kept '
          + 'aside. Each is checked against the database <b>as it stands now</b> &mdash; '
          + 'anything missing can be imported here.'
          + '</p>';

        renderConfigMigrationContinue();

        if (!worlds.length) {
            // Nothing parked any more, so the intro above is describing files that do not
            // exist. Replace it rather than leaving "these are the original files, kept aside"
            // over an empty list.
            intro.innerHTML = '';
            body.innerHTML = '<div class="cfg-coverage ok"><b>Migration complete.</b> No '
                           + 'pre-2.55 originals are left on disk, and your settings are in '
                           + 'the database.</div>';
            return;
        }

        const risk   = (d.totals && d.totals.at_risk) || 0;
        const orphan = (d.totals && d.totals.orphaned) || 0;
        let html = '';
        // ONE banner for the whole "database is missing settings" case, not one per state. The
        // states differ in urgency, not in what to do: Import, on the row, for either. Two
        // paragraphs explaining two flavours of the same repair is what made this unreadable.
        const missing = risk + orphan;
        if (missing > 0) {
            const it = missing === 1;
            html += `<div class="cfg-coverage ${risk > 0 ? 'warn' : 'ok'}">`
                  + `<b>${missing} file${it ? '' : 's'} hold${it ? 's' : ''} settings the `
                  + `database does not have.</b> Press <b>Import</b> to save `
                  + `${it ? 'them' : 'those'} &mdash; then the file is a duplicate and deleting `
                  + 'it loses nothing.'
                  + (risk > 0
                        ? ` ${risk} ${risk === 1 ? 'is' : 'are'} for a mod still installed here,`
                          + ' so left unticked.'
                        : '')
                  + (orphan > 0
                        ? ` ${orphan} belong${orphan === 1 ? 's' : ''} to a mod this world no `
                          + 'longer has: nothing reads '
                          + (orphan === 1 ? 'it' : 'them') + ', so ticked as safe.'
                        : '')
                  + '</div>';
        } else {
            html += '<div class="cfg-coverage ok">Every setting in these files is in the '
                  + 'database. Deleting them loses nothing.</div>';
        }

        for (const w of worlds) {
            html += `<div class="cfg-mig-world"><div class="cfg-mig-world-head">`
                  + `<b>${escapeHtmlBasic(w.world)}</b>`
                  + `<span style="opacity:.7;font-size:.8rem;"> &mdash; ${w.db_rows} setting`
                  + `${w.db_rows === 1 ? '' : 's'} in the database across ${w.db_files} file`
                  + `${w.db_files === 1 ? '' : 's'}</span></div><ul class="cfg-mig-list">`;

            for (const f of w.files) {
                // orphaned is SAFE and pre-ticked: no mod in this world owns the file, so the
                // settings in it cannot be applied by anything. Leaving it unticked alongside
                // the genuinely risky ones is what made three files on a real server look like
                // settings the migration had dropped.
                const safe = f.state === 'accounted' || f.state === 'empty'
                          || f.state === 'orphaned';
                // One short clause each. The long versions said the same thing three ways.
                let why;
                if (f.state === 'accounted') {
                    why = `${f.rows_in_db} setting${f.rows_in_db === 1 ? '' : 's'} in the database`;
                } else if (f.state === 'empty') {
                    why = 'nothing differs from the mod&rsquo;s defaults';
                } else if (f.state === 'orphaned') {
                    why = `${f.changed} setting${f.changed === 1 ? '' : 's'} not in the database `
                        + '&mdash; no mod here reads this file';
                } else if (f.changed === -1) {
                    why = '<b>could not be read</b>';
                } else {
                    why = `<b>${f.changed} setting${f.changed === 1 ? '' : 's'} not in the `
                        + 'database</b> &mdash; '
                        + (f.owner ? `${escapeHtmlBasic(f.owner)} is installed` : 'its mod is installed')
                        + ', this file is the only copy';
                }
                // Import is offered for exactly the files the database is missing. There was
                // never a reason to withhold it: these parse, they carry their own documented
                // defaults, and the upgrade already imported them once by the same rule.
                // Reporting a repairable gap with no way to repair it is what made the operator
                // ask why the settings "can't" be migrated -- they can.
                const canImport = f.state === 'at_risk' || f.state === 'orphaned';
                html += `<li><label class="cfg-mig-row">`
                      + `<input type="checkbox" data-mig-world="${escapeAttr(w.world)}" `
                      + `data-mig-file="${escapeAttr(f.file)}"${safe ? ' checked' : ''}>`
                      + `<span><code>${escapeHtmlBasic(f.file)}</code>`
                      + (canImport
                            ? ` <button class="btn btn-sm btn-primary cfg-mig-import"`
                              + ` style="padding:0 .45rem;font-size:.72rem;"`
                              + ` onclick="importConfigMigrationFile(this, '${escapeAttr(w.world)}',`
                              + ` '${escapeAttr(f.file)}'); return false;">Import</button>`
                            : '')
                      + `<span class="cfg-mig-why ${safe ? '' : 'risk'}">${why}</span></span>`
                      + `</label></li>`;
            }
            html += '</ul></div>';
        }

        html += '<div style="margin-top:.8rem;font-size:.78rem;opacity:.7;">Deleting ticked '
              + 'files cannot be undone.</div>';

        body.innerHTML = html;
        // The button is in the footer next to Continue, but it is this render that knows there
        // is something to delete -- so this is where it is revealed.
        document.getElementById('cfgMigDeleteBtn').style.display = '';
    }

    // Save one parked original's settings into the database, right here. The review knew the
    // database was missing them and could do nothing about it, which left the operator with a
    // choice between losing the values and keeping a file forever.
    async function importConfigMigrationFile(btn, world, file) {
        const msg = document.getElementById('cfgMigMsg');
        btn.disabled = true;
        btn.textContent = 'Importing…';
        try {
            const r = await fetch('adminAPI.php?action=importConfigMigrationFile', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ world, file }),
            });
            const d = await r.json();
            if (d.error) {
                msg.textContent = d.error;
                btn.disabled = false;
                btn.textContent = 'Import';
                return;
            }
            // Re-read the report rather than patching the row: the import changed what the
            // database holds, so the file's state, its tick and the banner counts all move
            // together. A hand-patched row would be a second opinion that can drift.
            const note = `${d.imported} setting(s) imported from ${d.file}. ${d.note || ''}`;
            await showConfigMigration(cfgMigScope, cfgMigContinue);
            document.getElementById('cfgMigMsg').textContent = note;
            renderConfigMigrationContinue();
        } catch (e) {
            msg.textContent = 'Import failed.';
            btn.disabled = false;
            btn.textContent = 'Import';
        }
    }

    async function deleteConfigMigrationBackups() {
        const boxes = Array.from(document.querySelectorAll('#cfgMigBody input[data-mig-file]:checked'));
        const msg = document.getElementById('cfgMigMsg');
        if (!boxes.length) { msg.textContent = 'Nothing ticked.'; return; }

        // Name the count AND the risky ones in the confirm. An operator who ticked an at-risk
        // file deserves to be told again at the point of no return, not only in the list above.
        const risky = boxes.filter(b => b.closest('label').querySelector('.cfg-mig-why.risk'));
        let prompt = `Delete ${boxes.length} original file(s)? This cannot be undone.`;
        if (risky.length) {
            prompt += `\n\n${risky.length} of them hold settings that are NOT in the database:\n`
                    + risky.slice(0, 8).map(b => '  ' + b.dataset.migFile).join('\n')
                    + '\n\nThose settings will be gone for good.';
        }
        if (!confirm(prompt)) { return; }

        const byWorld = {};
        for (const b of boxes) {
            (byWorld[b.dataset.migWorld] = byWorld[b.dataset.migWorld] || []).push(b.dataset.migFile);
        }

        msg.textContent = 'Deleting…';
        let deleted = 0, failed = 0;
        for (const [world, files] of Object.entries(byWorld)) {
            try {
                const r = await fetch('adminAPI.php?action=deleteConfigMigrationBackups', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ world, files }),
                });
                const d = await r.json();
                if (d.error) { failed += files.length; continue; }
                deleted += d.deleted || 0;
                failed  += (d.results || []).filter(x => !x.deleted).length;
            } catch (e) {
                failed += files.length;
            }
        }

        // Keep the gate's own bookkeeping honest: cfgMigByWorld came from the page load, so
        // without this the gate would keep firing for a world the operator has just cleared.
        for (const [world, files] of Object.entries(byWorld)) {
            if (cfgMigByWorld[world]) {
                cfgMigByWorld[world] = Math.max(0, cfgMigByWorld[world] - files.length);
                if (!cfgMigByWorld[world]) { delete cfgMigByWorld[world]; }
            }
        }

        const note = `${deleted} deleted${failed ? `, ${failed} failed` : ''}.`;
        // Re-read rather than patching the list in place: the report is the authority on what
        // is still on disk, and a hand-patched list would be a second opinion that can drift.
        // The scope and the gate's Continue are both carried through -- re-rendering without
        // them would drop an operator's "carry on to what I clicked" on the floor.
        await showConfigMigration(cfgMigScope, cfgMigContinue);
        document.getElementById('cfgMigMsg').textContent = note;
        renderConfigMigrationContinue();
    }

    // Closing is a CANCEL, not a dismissal: it does not mark the world seen, so the gate
    // offers the review again next time. Continue is the only way past it, and Continue also
    // performs the action that was clicked -- so there is no path that silently swallows it.
    function closeConfigMigration(event) {
        if (!event || event.target === document.getElementById('cfgMigOverlay')) {
            document.getElementById('cfgMigOverlay').classList.remove('show');
            cfgMigContinue = null;
            cfgMigScope = null;
        }
    }

    // ---- Configs: choose a mod, then edit only that mod's settings ----
    let cfgModalWorld = '';

    // The picker is a HISTORY ENTRY, not just a div with a class on it.
    //
    // Opening a mod from it navigates away to world_configs.php, so Back from that page
    // returns to the dashboard -- and without this it returned to a bare dashboard, losing the
    // list the operator was working through. On a 29-mod world that means re-opening Mods,
    // re-opening Mod Configs and re-finding your place for every single mod you want to edit.
    //
    // Done with a URL hash rather than only history.state, because Back from world_configs.php
    // is a fresh page LOAD (or a bfcache restore) of index.php, and state attached to the entry
    // we pushed is not reliably readable then -- the hash always is. That also makes the picker
    // linkable and survives a reload, which a state-only approach does not.
    const CFG_HASH = '#mods-configs=';

    function cfgHashWorld() {
        const h = location.hash || '';
        return h.startsWith(CFG_HASH) ? decodeURIComponent(h.slice(CFG_HASH.length)) : null;
    }

    // The public entry point: opens the picker AND records it in history.
    async function showConfigsModal(worldName) {
        if (cfgHashWorld() !== worldName) {
            history.pushState({ phvConfigs: worldName }, '', CFG_HASH + encodeURIComponent(worldName));
        }
        return openConfigsModal(worldName);
    }

    // Restore the picker from the URL on a page load -- which is what Back from
    // world_configs.php actually is. Deliberately does NOT push a history entry: it is
    // reflecting the current entry, and pushing here would need two Backs to leave.
    function restoreConfigsFromHash() {
        const w = cfgHashWorld();
        if (w) { openConfigsModal(w); }
    }

    // Back/Forward within the dashboard. Leaving the picker's entry closes it; returning to it
    // re-opens it, so the two buttons stay symmetric.
    window.addEventListener('popstate', function () {
        const w = cfgHashWorld();
        if (w) {
            openConfigsModal(w);
        } else {
            document.getElementById('cfgModalOverlay').classList.remove('show');
        }
    });

    // A page restored from the back/forward cache does not re-run its scripts, so the modal
    // would be whatever it was when the operator left. Re-sync it to the URL.
    window.addEventListener('pageshow', function (e) {
        if (e.persisted) { restoreConfigsFromHash(); }
    });

    async function openConfigsModal(worldName) {
        cfgModalWorld = worldName;
        document.getElementById('cfgModalTitle').textContent = `Mod Configs - ${worldName}`;
        document.getElementById('cfgModalList').innerHTML = '<li>Loading&hellip;</li>';
        document.getElementById('cfgModalAll').innerHTML = '';
        // Cleared on open, not just rewritten on success: the coverage banner names a count and
        // a world, so leaving the previous world's one on screen while this one loads would
        // state a specific falsehood rather than merely being stale.
        document.getElementById('cfgModalCoverage').innerHTML = '';
        document.getElementById('cfgModalWaiting').innerHTML = '';
        document.getElementById('cfgModalFilter').value = '';
        document.getElementById('cfgModalOverlay').classList.add('show');

        try {
            const r = await fetch(`adminAPI.php?action=getWorldConfigMods&world=${encodeURIComponent(worldName)}`);
            const d = await r.json();

            if (d.error) {
                document.getElementById('cfgModalList').innerHTML =
                    `<li style="color: var(--danger);">${escapeHtmlBasic(d.error)}</li>`;
                return;
            }
            renderConfigCoverage(worldName, d);

            // "No configs yet" is NOT an error and must not read like one: most mods write
            // their config file the first time they load, so a world that has never started
            // legitimately has nothing to show.
            if (!d.mods || d.mods.length === 0) {
                document.getElementById('cfgModalList').innerHTML =
                    '<li style="color: var(--text-muted);">No mod configs yet. Most mods write their '
                  + 'settings file the first time they load &mdash; start this world once, then look again.</li>';
                return;
            }

            document.getElementById('cfgModalList').innerHTML = d.mods.map(m => {
                // mod_id null IS the unmatched bucket -- it cannot be expressed as &mod=, and
                // sending no filter at all made that row open the whole world's configs, the
                // opposite of what it says. &unmatched=1 narrows to exactly those files.
                const href = 'world_configs.php?world=' + encodeURIComponent(worldName)
                           + (m.mod_id === null ? '&unmatched=1'
                                                : '&mod=' + encodeURIComponent(m.mod_id));
                const changed = m.modified_count > 0
                    ? `<span class="mods-count-badge" title="settings you have changed">${m.modified_count} changed</span>`
                    : '';
                // Per-mod, not only in the banner. A mod shown from its remembered shape is
                // fully editable, but the operator deserves to know on the row they are about
                // to click that these entries are the ones it had before the last update, not
                // ones it has confirmed since.
                const memory = m.remembered
                    ? `<span class="mods-count-badge" title="These settings are the ones this `
                      + `mod had before the last world update. It has not written its config `
                      + `file again yet, so this is the last shape PhValheim saw. Editing is `
                      + `safe -- your changes are stored per setting and re-applied whenever `
                      + `the mod next writes.">from memory</span>`
                    : '';
                return `<li data-cfgname="${escapeAttr(m.name.toLowerCase())}">`
                     + `<a href="${href}">${escapeHtmlBasic(m.name)}</a> ${changed}${memory}`
                     + `<div style="font-size:.78rem;opacity:.6;">${m.entry_count} setting${m.entry_count === 1 ? '' : 's'}`
                     + ` in ${m.files} file${m.files === 1 ? '' : 's'}</div></li>`;
            }).join('');

            // Deliberately kept: the unfiltered view is still the only way to see everything
            // at once, which is what you want when hunting a setting whose mod you cannot name.
            document.getElementById('cfgModalAll').innerHTML =
                `<a href="world_configs.php?world=${encodeURIComponent(worldName)}"
                    class="action-btn" style="font-size:.8rem;">Show all settings (${d.total} mods)</a>`;
        } catch (e) {
            document.getElementById('cfgModalList').innerHTML =
                '<li style="color: var(--danger);">Error loading mod configs</li>';
        }
    }

    // What this list does and does NOT cover, stated before the list itself.
    //
    // The case that made this necessary: 29 mods installed, 6 in the picker. Both numbers were
    // correct -- a world update purges BepInEx/config, materialise rebuilt only the 8 files it
    // had saved settings for, and the world had not been restarted since, so 23 mods had
    // written nothing. The picker showed 6 with no hint that it was a partial view, and the
    // feature read as broken. The advice depends on the world's live mode, which is why the
    // endpoint sends it rather than the browser assuming.
    function renderConfigCoverage(worldName, d) {
        const cov  = document.getElementById('cfgModalCoverage');
        const wait = document.getElementById('cfgModalWaiting');
        cov.innerHTML = '';
        wait.innerHTML = '';

        // Older servers' payloads have no coverage fields. Say nothing rather than render
        // "undefined of undefined" -- a tab left open across an upgrade hits this.
        if (typeof d.installed !== 'number' || typeof d.configured !== 'number') { return; }

        const waiting = d.waiting || [];
        const full = waiting.length === 0;

        // The unmatched bucket is a row in the list but not an installed mod, so the counts
        // below would otherwise be one short of what the operator can see and count.
        const unmatched = d.unmatched_files > 0
            ? ` One extra row covers <b>${d.unmatched_files}</b> config file`
              + `${d.unmatched_files === 1 ? '' : 's'} PhValheim could not match to an installed `
              + `mod &mdash; still editable, still sent to players. Open it to match them to their mod.`
            : '';

        // Mods whose settings are on offer from their REMEMBERED shape -- the one they had
        // before the last update, kept so a purge does not empty this list. Named separately
        // from the written count in every branch below: folding them in would claim the world
        // is running settings it has not regenerated yet, and that is the exact
        // partial-answer-as-a-complete-one shape this banner was added to kill.
        const remembered = (typeof d.remembered === 'number') ? d.remembered : 0;
        const fromMemory = remembered > 0
            ? ` <b>${remembered}</b> of them ${remembered === 1 ? 'is' : 'are'} shown from the `
              + `settings it had before the last update, because the mod has not written its `
              + `file again yet &mdash; editing those is safe, and your changes apply either way.`
            : '';

        if (full) {
            cov.innerHTML = `<div class="cfg-coverage ok">All <b>${d.installed}</b> of this `
                          + `world&rsquo;s mods have settings you can edit.${fromMemory}`
                          + `${unmatched}</div>`;
            return;
        }

        // Two genuinely different situations, and the wrong advice for either is worse than
        // none. Stopped: the mods have not had the chance to write yet, so starting the world
        // fixes it. Running: they HAVE had the chance, so the honest answer is that some mods
        // simply have no settings -- telling an operator to restart a live world to chase
        // configs that will never appear would be a disconnect for nothing.
        const advice = d.mode === 'stopped'
            ? '<b>Start this world once</b> and the rest will appear &mdash; most mods write '
              + 'their settings file the first time they load. A world update clears these '
              + 'files, so this is normal right after one.'
            : (d.mode === 'running'
                ? 'This world is running, so these have already had the chance to write one. '
                  + 'Some mods genuinely have no settings; the rest will appear after their '
                  + 'next load.'
                : 'They will appear once this world has started and the mods have loaded.');

        cov.innerHTML = `<div class="cfg-coverage warn">`
                      + `<b>${d.configured + remembered} of ${d.installed}</b> installed mods have `
                      + `settings you can edit.${fromMemory} ${advice}${unmatched}</div>`;

        wait.innerHTML = `<details class="cfg-waiting"><summary>`
                       + `${waiting.length} mod${waiting.length === 1 ? '' : 's'} with no config file yet`
                       + `</summary><ul class="mods-list">`
                       + waiting.map(m => `<li style="opacity:.75;">${escapeHtmlBasic(m.name)}</li>`).join('')
                       + `</ul></details>`;
    }

    function filterConfigMods() {
        const q = document.getElementById('cfgModalFilter').value.toLowerCase().trim();
        document.querySelectorAll('#cfgModalList li[data-cfgname]').forEach(li => {
            li.style.display = (!q || li.dataset.cfgname.includes(q)) ? '' : 'none';
        });
    }

    function closeConfigsModal(event) {
        if (!event || event.target === document.getElementById('cfgModalOverlay')) {
            document.getElementById('cfgModalOverlay').classList.remove('show');
            // Leave history consistent with what is on screen. Closing the picker by hand is
            // the same outcome as pressing Back from it, so it should consume that entry --
            // otherwise the hash stays behind, and a reload or a later Back re-opens a modal
            // the operator had already dismissed.
            if (cfgHashWorld()) { history.back(); }
        }
    }

    function closeModsHub(event) {
        if (!event || event.target === document.getElementById('modsHubOverlay')) {
            document.getElementById('modsHubOverlay').classList.remove('show');
        }
    }

    // Read the code off the CLICKED element, never off a variable captured at page load.
    // The 5s poll rewrites these rows whenever a world restarts and its lobby reissues a
    // code, so a modal populated once at load would hand the operator a dead code with
    // nothing marking it dead. Same reasoning as the public UI's showCrossplayJoin().
    function showJoinCodeModal(el) {
        const code = (el && el.dataset ? el.dataset.joincode : '') || '';
        const slot = document.getElementById('joinCodeModalValue');
        if (slot) slot.textContent = code || '—';
        const overlay = document.getElementById('joinCodeModalOverlay');
        if (overlay) overlay.classList.add('show');
    }

    function closeJoinCodeModal(event) {
        if (!event || event.target === document.getElementById('joinCodeModalOverlay')) {
            const overlay = document.getElementById('joinCodeModalOverlay');
            if (overlay) overlay.classList.remove('show');
        }
    }

    function copyAdminJoinCode() {
        const slot = document.getElementById('joinCodeModalValue');
        const btn = document.getElementById('joinCodeCopyBtn');
        if (!slot) return;
        const code = slot.textContent.trim();
        if (!code || code === '—') return;

        // Report the OUTCOME, not the attempt. navigator.clipboard rejects on an insecure
        // origin, and the admin UI is routinely reached over plain http on a LAN address --
        // so "copied" printed unconditionally would be a lie exactly where it is most likely
        // to be wrong.
        const done = (ok) => {
            if (!btn) return;
            const original = btn.textContent;
            btn.textContent = ok ? 'copied' : 'copy failed';
            setTimeout(() => { btn.textContent = original; }, 1500);
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(code).then(() => done(true), () => done(false));
        } else {
            done(false);
        }
    }

    // Close modal on Escape key
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeModsHub();
            // The Configs picker was missing from this list when it shipped -- it is opened
            // from the hub, so Escape has to close it too or the operator is stuck behind it.
            closeConfigsModal();
            closeSettingsModal();
            closeSteamIdModal();
            closeJoinCodeModal();
        }
    });

    // (Citizens functionality merged into Settings modal below)

    // SteamID Lookup Modal
    // Which list asked for the lookup. It used to always append to Citizens, so the
    // Admins and Banned lists had no lookup at all and a result found while editing
    // them landed in the wrong list.
    let steamIdLookupTarget = 'settingsCitizensTextarea';

    function openSteamIdLookup(targetId) {
        steamIdLookupTarget = targetId || 'settingsCitizensTextarea';
        document.getElementById('steamIdLookupInput').value = '';
        document.getElementById('steamIdResultText').textContent = '—';
        document.getElementById('steamIdCopyBtn').style.display = 'none';
        document.getElementById('steamIdModalOverlay').classList.add('show');
        setTimeout(() => document.getElementById('steamIdLookupInput').focus(), 100);
    }

    function closeSteamIdModal(event) {
        if (!event || event.target === document.getElementById('steamIdModalOverlay')) {
            document.getElementById('steamIdModalOverlay').classList.remove('show');
        }
    }

    async function lookupSteamId() {
        const vanityURL = document.getElementById('steamIdLookupInput').value.trim();
        if (!vanityURL) return;

        document.getElementById('steamIdResultText').textContent = 'Looking up...';
        document.getElementById('steamIdCopyBtn').style.display = 'none';

        try {
            const response = await fetch('adminAPI.php?action=fetchSteamID', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ vanityURL: vanityURL })
            });
            const data = await response.json();

            if (data.success) {
                // Show the ACCESS-LIST form (V_...), not the bare SteamID64. What the
                // lookup hands back gets pasted straight into a list Valheim reads, and
                // Valheim 1.0 refuses a bare id with a misleading "Banned".
                document.getElementById('steamIdResultText').textContent = data.accessId || data.steamid;
                document.getElementById('steamIdCopyBtn').style.display = 'block';
            } else {
                document.getElementById('steamIdResultText').textContent = data.error || 'Not found';
            }
        } catch (error) {
            document.getElementById('steamIdResultText').textContent = 'Error looking up SteamID';
        }
    }

    function copySteamId() {
        const steamId = document.getElementById('steamIdResultText').textContent;
        if (steamId && steamId !== '—') {
            navigator.clipboard.writeText(steamId).then(() => {
                // Append to the list that opened the lookup, not always Citizens.
                const textarea = document.getElementById(steamIdLookupTarget);
                if (textarea) {
                    const currentValue = textarea.value.trim();
                    textarea.value = currentValue ? currentValue + '\n' + steamId : steamId;
                    // The heading count is derived from the textarea, and setting .value
                    // in script fires no input event -- so it would have gone stale here.
                    textarea.dispatchEvent(new Event('input'));
                }
                closeSteamIdModal();
            });
        }
    }

    // The three sidebar catalogue-sync helpers were removed in 2.43 along with the nav item
    // they drove. The Sync & Maintenance panel owns catalogue state now, and its
    // per-catalogue link is the manual trigger.

    // Settings Modal (includes Citizens)
    let currentSettingsWorld = '';

    // The enforced-but-empty heads-up. Driven by the citizens payload showSettingsModal()
    // already fetches, so it costs no extra request and cannot disagree with what the Access
    // tab is about to render.
    function maybeWarnEmptyAccessList(worldName, citizens) {
        // citizens.public is the CITIZENS access flag: 1 = list OFF (world deliberately open),
        // 0 = list ENFORCED. Not Valheim's -public server browser argument.
        const enforced = String(citizens.public) !== '1';
        const empty = !citizens.citizens || citizens.citizens.trim() === '';
        if (!enforced || !empty) return;

        document.getElementById('emptyAccessListWorld').textContent = worldName;
        document.getElementById('emptyAccessListOverlay').classList.add('show');
    }

    function dismissEmptyAccessList(goToAccess) {
        document.getElementById('emptyAccessListOverlay').classList.remove('show');
        if (!goToAccess) return;
        const btn = document.querySelector('#settingsTabBar .backup-tab[data-tab="accessTab"]');
        if (btn) switchSettingsTab('accessTab', btn);
    }

    function switchSettingsTab(tabId, btn) {
        document.querySelectorAll('#settingsTabBar .backup-tab').forEach(t => t.classList.remove('active'));
        btn.classList.add('active');
        document.querySelectorAll('.settings-tab-pane').forEach(p => p.style.display = 'none');
        document.getElementById(tabId).style.display = 'block';
        // The dialog body is the scroll container now, so a tab switch must reset it --
        // otherwise you arrive at a new tab already scrolled to the middle of it.
        const body = document.getElementById('settingsModalBody');
        if (body) body.scrollTop = 0;
        if (tabId === 'backupsTab' && !document.getElementById('backupsTab').dataset.loaded) {
            loadWorldBackups(currentSettingsWorld);
        }
        if (tabId === 'accessTab') {
            maybeShowAccessNotices();
        }
        if (tabId === 'updatesTab') {
            // Reloaded on every visit rather than cached behind a dataset.loaded flag like
            // the Backups tab: this pane shows live state (pending / updating / failed) that
            // changes underneath the operator, and a stale "Update pending" is exactly the
            // thing they opened the tab to check.
            loadWorldUpdateSettings(currentSettingsWorld);
        }
    }

    // ---- Updates tab (2.47, issue #87) ----------------------------------------------

    let updatePhasePoll = null;

    // Mirrors effectiveMode() / phaseToMode() in the PHP render above. Both paths draw the
    // same rows -- the page renders once from PHP and this redraws every five seconds -- so
    // a rule in only one of them shows on load and vanishes at the first poll.
    function effectiveWorldMode(world) {
        if (world.update_state === 'updating' && world.update_phase) {
            switch (world.update_phase) {
                case 'backup':   return 'backup';
                case 'stopping': return 'stopping';
                case 'starting': return 'starting';
                case 'game':
                case 'mods':     return 'update';
            }
        }
        return world.mode;
    }


    function escapeHtmlBasic(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[c]);
    }

    // The phases updateApplier walks, in order. Kept in step with setPhase() in that script.
    const UPDATE_PHASES = [
        { key: 'backup',   label: 'Backup' },
        { key: 'stopping', label: 'Stopping world' },
        { key: 'game',     label: 'Valheim server' },
        { key: 'mods',     label: 'Mods and client payload' },
        { key: 'starting', label: 'Starting world' },
    ];

    function renderUpdatePhases(phase, phaseAt) {
        // No phase recorded yet -- the applier writes one within a second of starting, so
        // this is the brief gap right after the button, not an error.
        if (!phase) {
            return '<span style="color:var(--text-muted)">starting&hellip;</span>';
        }

        const current = UPDATE_PHASES.findIndex(p => p.key === phase);

        // A phase this UI does not know about must not silently render as "everything is
        // done" -- say so instead of drawing five full bars.
        if (current === -1) {
            return `<span style="color:var(--text-muted)">${escapeHtmlBasic(phase)}</span>`;
        }

        const bars = UPDATE_PHASES.map((p, i) => {
            let fill, colour, note;
            if (i < current)       { fill = '100%'; colour = 'var(--success)'; note = 'done'; }
            else if (i === current){ fill = '100%'; colour = 'var(--warning)'; note = phaseAt ? `since ${escapeHtmlBasic(phaseAt)}` : 'running'; }
            else                   { fill = '0%';   colour = 'var(--text-muted)'; note = ''; }

            // The running phase is striped and animated: these steps have no percentage to
            // report (steamcmd and the mod install do not stream progress), so a bar that
            // merely sat at 100% would look finished. Motion is the honest signal that
            // something is in flight without inventing a number.
            const stripe = i === current
                ? 'background-image:linear-gradient(45deg,rgba(255,255,255,.25) 25%,transparent 25%,transparent 50%,rgba(255,255,255,.25) 50%,rgba(255,255,255,.25) 75%,transparent 75%,transparent);background-size:0.75rem 0.75rem;animation:auProgress 1s linear infinite;'
                : '';

            return `
                <div style="display:flex;align-items:center;gap:0.5rem;padding:0.1rem 0;">
                    <div style="min-width:10rem;font-size:0.78rem;color:${i <= current ? 'var(--text-primary)' : 'var(--text-muted)'}">${p.label}</div>
                    <div style="flex:1;height:6px;background:var(--bg-secondary);border-radius:3px;overflow:hidden;">
                        <div style="height:100%;width:${fill};background:${colour};${stripe}"></div>
                    </div>
                    <div style="min-width:9rem;font-size:0.7rem;color:var(--text-muted)">${note}</div>
                </div>`;
        }).join('');

        return `<div style="margin-top:0.25rem;">${bars}</div>`;
    }

    // The mods an update would change, by name (2.58). updateChecker.py writes one
    // "name installed -> available" per line into worlds.update_mods_list.
    function modUpdateListHtml(s) {
        const list = String(s.update_mods_list || '').trim();
        if (!list) return '';
        return '<div style="font-size:0.78rem;color:var(--text-muted);margin-top:0.15rem;line-height:1.5;">'
            + list.split('\n').map(l => escapeHtmlBasic(l).replace(' -> ', ' &rarr; ')).join('<br>')
            + '</div>';
    }

    function renderUpdateStatus(s, mods, worldName) {
        const el = document.getElementById('au-status');
        if (!el) return;

        const rows = [];

        // A check in flight owns the top of the block. The build and mod rows below are
        // still last-run values, and presenting them plainly while a check is running reads
        // as the current answer.
        if (s.update_check_state === 'checking') {
            rows.push(['Checking',
                '<span style="display:inline-flex;align-items:center;gap:0.5rem;color:var(--warning)">'
                + '<span class="backup-spinner" style="width:12px;height:12px;border-width:2px;"></span>'
                + 'asking Steam for the published build&hellip;</span>'
                + '<div style="color:var(--text-muted);font-size:0.78rem;margin-top:0.15rem;">'
                + 'Takes up to a minute the first time &mdash; almost all of it is steamcmd signing in. '
                + 'The result is cached for 15 minutes, so checking other worlds straight after is instant.'
                + '</div>']);
        }

        // Player count. The Companion on the world's server writes its roster every few seconds
        // and playerMonitor reads it every two minutes, so the honest phrasing is the figure, when
        // it was read, and where it came from -- never "empty" as if it were live.
        let players;
        if (parseInt(s.vanilla, 10) === 1) {
            // A vanilla world runs no Companion, so nothing can count its players. Say what
            // that means for automatic updates and what to do instead, right here where the
            // operator is looking (2.58).
            players = '<span style="color:var(--text-muted)">not available on a vanilla world</span>'
                    + '<div style="color:var(--text-muted);font-size:0.78rem;margin-top:0.15rem;line-height:1.5;">'
                    + 'A vanilla world runs no PhValheim Companion, so its players cannot be counted and it is never seen as '
                    + 'quiet. To update it automatically, give it a <b>maintenance window</b> below and set '
                    + '&ldquo;If players never leave&rdquo; to <b>Update anyway</b>: it is then updated on that schedule.'
                    + '</div>';
        } else if (!s.player_count_at) {
            players = '<span style="color:var(--text-muted)">not yet observed</span>';
        } else {
            const n = parseInt(s.player_count, 10) || 0;
            players = `<b>${n}</b> at last check (${escapeHtmlBasic(s.player_count_at)})`
                    + `<span style="color:var(--text-muted)"> &middot; from ${escapeHtmlBasic(s.player_count_source || 'none')}</span>`;
        }
        rows.push(['Players', players]);

        // NOTHING on this panel goes green unless a check actually produced that answer.
        //
        // Three separate ways this went wrong, all the same mistake -- absence of data
        // rendered as the most reassuring possible result:
        //   1. steamcmd could not run, so no published build -> "up to date"
        //   2. the world's mod record predates version tracking -> "up to date"
        //   3. the world had never been checked at all, and the columns default to 0
        //      -> "up to date". On a real server that was 26 of 35 worlds.
        //
        // So the never-checked case is handled FIRST, before either row is drawn.
        const neverChecked = !s.update_checked_at;

        const waiting = (label, detail, action) => [label,
            `<span style="color:var(--text-muted)">waiting for data</span>`
            + `<div style="color:var(--text-muted);font-size:0.78rem;margin-top:0.15rem;">${detail}</div>`
            + (action || '')];

        // Offered only where it is the actual remedy. A world whose mods have no recorded
        // versions cannot be fixed by checking again -- there is nothing on disk to read the
        // versions from -- so pointing at Check Now would send the operator round in a
        // circle. Rebuilding the mods is what writes the record.
        //
        // No world name in the onclick attribute. escapeHtmlBasic turns an apostrophe into
        // &#39;, the HTML parser turns it back into ' before JS ever sees the attribute, and
        // the string literal it was supposed to be quoting ends early -- so a world called
        // Bjorn's Hall would render a button that throws instead of one that works. The
        // handler is bound below against the name from this closure instead.
        const rebuildAction = worldName
            ? `<div style="margin-top:0.35rem;"><button type="button" class="btn btn-sm btn-secondary"
                   data-rebuild-mods="1"
                   style="font-size:0.72rem;padding:0.15rem 0.5rem;">Rebuild Mods</button></div>`
            : '';

        if (neverChecked) {
            rows.push(waiting('Valheim server',
                'This world has not been checked yet. Press <b>Check Now</b>, or wait for the next scheduled check.'));
            rows.push(waiting('Mods',
                'This world has not been checked yet. Press <b>Check Now</b>, or wait for the next scheduled check.'));
        } else {
            const gameAvail = parseInt(s.update_available_game, 10) === 1;
            if (s.update_check_error) {
                rows.push(['Valheim server',
                    `<span style="color:var(--danger)">could not check</span>`
                    + `<div style="color:var(--text-muted);font-size:0.78rem;margin-top:0.15rem;">${escapeHtmlBasic(s.update_check_error)}</div>`]);
            } else {
                rows.push(['Valheim server', gameAvail
                    ? `<span style="color:var(--warning)">update available</span> <span style="color:var(--text-muted)">(installed build ${escapeHtmlBasic(s.installed_buildid || 'unknown')})</span>`
                    : `<span style="color:var(--success)">up to date</span> <span style="color:var(--text-muted)">(build ${escapeHtmlBasic(s.installed_buildid || 'unknown')})</span>`]);
            }

            const modCount = parseInt(s.update_available_mods, 10) || 0;
            if (s.update_mods_error) {
                // Deliberately NOT styled as an error. Nothing is broken -- the versions
                // simply were not recorded when this world was last built, and they will be
                // the next time its mods are. It is a pending state, so it reads as one.
                // The count is still worth showing when it is nonzero: a mod we CAN see is
                // out of date is out of date, and the note explains what is missing beside
                // it rather than suppressing the part we do know.
                const seen = modCount > 0
                    ? `<div style="color:var(--warning);font-size:0.78rem;margin-top:0.15rem;">${modCount} of the mods we can compare can be updated.</div>${modUpdateListHtml(s)}`
                    : '';
                rows.push(waiting('Mods', escapeHtmlBasic(s.update_mods_error) + seen, rebuildAction));
            } else {
                rows.push(['Mods', modCount > 0
                    ? `<span style="color:var(--warning)">${modCount} can be updated</span>${modUpdateListHtml(s)}`
                    : '<span style="color:var(--success)">up to date</span>']);
            }
        }

        if (s.update_checked_at) {
            rows.push(['Last checked', `<span style="color:var(--text-muted)">${escapeHtmlBasic(s.update_checked_at)}</span>`]);
        }

        // There was a SECOND, unconditional Mods row here -- a leftover from before the
        // never-checked gate above was added. It re-rendered the same value in red "could
        // not check" styling, and on a never-checked world it printed a green "up to date"
        // directly underneath the muted "waiting for data" one. Two contradictory answers to
        // the same question, in the same panel, one of them the exact claim 2.47 exists to
        // stop making. Removed; the gated block above is the only place that draws it.

        // Pinned mods get their own line, always -- including when the count above is zero.
        // "3 mods can be updated" otherwise reads as "all my mods", and an operator who
        // pinned a version deserves to see that the pin is being honoured.
        const pinned = (mods && mods.pinned) || [];
        if (pinned.length) {
            rows.push(['Pinned (never updated)',
                `<span style="color:var(--text-muted)">${pinned.map(escapeHtmlBasic).join(', ')}</span>`]);
        }

        let stateText;
        switch (s.update_state) {
            case 'pending':
                stateText = s.update_pending_since
                    ? `<span style="color:var(--warning)">waiting for the world to go quiet</span> <span style="color:var(--text-muted)">(since ${escapeHtmlBasic(s.update_pending_since)})</span>`
                    : '<span style="color:var(--warning)">waiting for the world to go quiet</span>';
                if (parseInt(s.vanilla, 10) === 1) {
                    stateText += '<div style="color:var(--text-muted);font-size:0.78rem;margin-top:0.15rem;">A vanilla world never reports quiet; it proceeds at its maximum wait, or in its window with &ldquo;Update anyway&rdquo;.</div>';
                }
                break;
            case 'updating': stateText = '<span style="color:var(--warning)">updating now</span>'; break;
            case 'failed':   stateText = '<span style="color:var(--danger)">last attempt failed</span>'; break;
            default:         stateText = '<span style="color:var(--text-muted)">idle</span>';
        }
        rows.push(['State', stateText]);

        // When an update is actually running, show WHICH PART. "updating" on its own meant
        // several minutes of backup looked identical to a stuck job.
        if (s.update_state === 'updating') {
            rows.push(['Progress', renderUpdatePhases(s.update_phase, s.update_phase_at)]);
        }

        // What the world itself last did, as opposed to when we last looked for updates.
        rows.push(['World last updated', s.date_updated
            ? escapeHtmlBasic(s.date_updated)
            : '<span style="color:var(--text-muted)">unknown</span>']);

        if (s.update_last_result) {
            rows.push(['Last result', `<span style="color:var(--text-muted)">${escapeHtmlBasic(s.update_last_result)}</span>`]);
        }
        el.innerHTML = rows.map(([k, v]) =>
            `<div style="display:flex;gap:0.75rem;padding:0.15rem 0;">
                <div style="min-width:11rem;color:var(--text-secondary);">${k}</div>
                <div>${v}</div>
             </div>`).join('');

        // Bound after the markup exists, and re-bound on every render because innerHTML
        // above discards the previous button along with its listener.
        const rebuildBtn = el.querySelector('[data-rebuild-mods]');
        if (rebuildBtn) rebuildBtn.onclick = () => rebuildWorldMods(worldName);
    }

    async function loadWorldUpdateSettings(worldName) {
        if (!worldName) return;
        try {
            const r = await fetch(`adminAPI.php?action=getWorldAutoUpdateSettings&world=${encodeURIComponent(worldName)}`);
            const d = await r.json();
            if (!d.success) return;

            const s = d.settings;
            renderUpdateStatus(s, d.mods, worldName);

            const useGlobal = parseInt(s.autoupdate_use_global, 10) === 1;
            document.getElementById('au-useGlobal').checked = useGlobal;
            document.getElementById('au-overrideFields').style.display = useGlobal ? 'none' : 'block';

            document.getElementById('au-mode').value = String(parseInt(s.autoupdate_mode, 10) || 0);
            document.getElementById('au-scope').value = s.autoupdate_scope || 'both';
            document.getElementById('au-idleMinutes').value = s.autoupdate_idle_minutes ?? 30;
            document.getElementById('au-maxWaitHours').value = s.autoupdate_max_wait_hours ?? 24;
            document.getElementById('au-onTimeout').value = s.autoupdate_on_timeout || 'wait';
            document.getElementById('au-backupFirst').value = String(parseInt(s.autoupdate_backup_first, 10) === 0 ? 0 : 1);
            document.getElementById('au-windowStart').value = s.autoupdate_window_start ?? -1;
            document.getElementById('au-windowHours').value = s.autoupdate_window_hours ?? 0;

            const pub = document.getElementById('opt-showPlayersPublic');
            if (pub) pub.checked = parseInt(s.show_players_public, 10) === 1;

            // While an update is actually running, keep the phase bars moving. One timer
            // only: re-entering here clears the previous one, so opening the tab repeatedly
            // cannot stack pollers. It stops as soon as the state leaves 'updating'.
            // Disable the buttons while a check is in flight -- a second click would start a
            // second checker over the same world.
            const busy = (s.update_check_state === 'checking') || (s.update_state === 'updating');
            ['auCheckBtn', 'auRecheckBtn', 'auUpdateBtn'].forEach(id => {
                const b = document.getElementById(id);
                if (b) { b.disabled = busy; b.style.opacity = busy ? '0.5' : ''; b.style.pointerEvents = busy ? 'none' : ''; }
            });

            // Retire the "Update started…" / "Mod rebuild started…" banner once the work is
            // over. Those two set it and nothing ever took it down, so it sat there claiming
            // an update was in progress long after the panel below said idle -- reported from
            // a real server, with the job finished and the banner still up.
            //
            // Age-gated rather than cleared on the first not-busy read, because the engine
            // only picks the world up on its next 2s tick: an immediate refresh legitimately
            // sees 'idle' before the update has begun, and clearing there would wipe the
            // banner a second after the operator clicked. Anything still not busy 10s later
            // is genuinely done -- or never started, which this should not keep claiming
            // either. Errors carry no timestamp, so they are never cleared here.
            const actionStatus = document.getElementById('updateActionStatus');
            if (actionStatus && actionStatus.dataset.transientAt && !busy
                && (Date.now() - parseInt(actionStatus.dataset.transientAt, 10)) > 10000) {
                actionStatus.textContent = '';
                actionStatus.style.color = '';
                delete actionStatus.dataset.transientAt;
            }

            if (updatePhasePoll) { clearTimeout(updatePhasePoll); updatePhasePoll = null; }
            const stillWorking = busy;
            if (stillWorking
                && document.getElementById('updatesTab')
                && document.getElementById('settingsModalOverlay').classList.contains('show')) {
                // 2s while checking (it finishes in one step and the wait is the whole UX
                // complaint), 4s while updating (phases last minutes).
                const every = s.update_check_state === 'checking' ? 2000 : 4000;
                updatePhasePoll = setTimeout(() => loadWorldUpdateSettings(worldName), every);
            }
        } catch (e) {
            const el = document.getElementById('au-status');
            if (el) el.innerHTML = '<div style="color:var(--danger)">Could not load update status.</div>';
        }
    }

    async function saveWorldUpdateSettings(worldName) {
        const status = document.getElementById('auSettingsStatus');
        const settings = {
            autoupdate_use_global:    document.getElementById('au-useGlobal').checked ? 1 : 0,
            autoupdate_mode:          parseInt(document.getElementById('au-mode').value, 10) || 0,
            autoupdate_scope:         document.getElementById('au-scope').value,
            autoupdate_idle_minutes:  parseInt(document.getElementById('au-idleMinutes').value, 10) || 30,
            autoupdate_max_wait_hours: parseInt(document.getElementById('au-maxWaitHours').value, 10) || 24,
            autoupdate_on_timeout:    document.getElementById('au-onTimeout').value,
            autoupdate_backup_first:  parseInt(document.getElementById('au-backupFirst').value, 10) || 0,
            autoupdate_window_start:  parseInt(document.getElementById('au-windowStart').value, 10),
            autoupdate_window_hours:  parseInt(document.getElementById('au-windowHours').value, 10) || 0,
        };
        // parseInt of "-1" is fine, but an empty box gives NaN, which JSON-encodes to null
        // and would be written as 0 -- turning "any time of day" into a window starting at
        // midnight. Fall back explicitly.
        if (Number.isNaN(settings.autoupdate_window_start)) settings.autoupdate_window_start = -1;

        try {
            const r = await fetch('adminAPI.php?action=saveWorldAutoUpdateSettings', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ world: worldName, settings })
            });
            const d = await r.json();
            status.textContent = d.success ? 'Saved.' : ('Save failed: ' + (d.error || 'unknown error'));
            status.style.color = d.success ? 'var(--success)' : 'var(--danger)';
        } catch (e) {
            status.textContent = 'Save failed.';
            status.style.color = 'var(--danger)';
        }
        setTimeout(() => { status.textContent = ''; }, 4000);
    }

    async function checkWorldUpdates(worldName, forceRefresh) {
        const status = document.getElementById('updateActionStatus');
        status.innerHTML = '<span style="color:var(--text-muted)">Starting check&hellip;</span>';
        try {
            const r = await fetch('adminAPI.php?action=checkForUpdates', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                // No refresh flag: use the cached published build when it is under 15
                // minutes old. That is the whole point -- a check that reuses it finishes in
                // 0.4s instead of 32s (measured). "Re-check Steam" below forces a real
                // fetch for when the cached answer is the thing in doubt.
                body: JSON.stringify({ world: worldName, refresh: !!forceRefresh })
            });
            const d = await r.json();
            if (!d.success) {
                status.innerHTML = '<span style="color:var(--danger)">Could not start the check.</span>';
                setTimeout(() => { status.innerHTML = ''; }, 5000);
                return;
            }
            status.innerHTML = '';
            // The status block and the poller take it from here: loadWorldUpdateSettings
            // sees update_check_state='checking', shows the spinner and schedules itself.
            loadWorldUpdateSettings(worldName);
        } catch (e) {
            status.innerHTML = '<span style="color:var(--danger)">Could not start the check.</span>';
            setTimeout(() => { status.innerHTML = ''; }, 5000);
        }
    }

    // Reinstall a world's mods so PhValheim records which version of each one it put down.
    //
    // This is the remedy for the 28-of-35 case: worlds built before per-mod version
    // tracking have nothing on disk to read a version from, so no amount of checking will
    // ever answer the question. Reinstalling is what writes the record.
    //
    // Deliberately per-world and manual rather than a batch job at upgrade time. A rebuild
    // stops the world, and a world whose mod list contains something the catalogue can no
    // longer resolve is left stopped on purpose -- so doing this to 28 worlds unattended
    // could take a server down overnight. One world, when the operator chooses, is the
    // safe shape. Worlds also fix themselves the next time their mods change anyway.
    function rebuildWorldMods(worldName) {
        if (!confirm(`Rebuild the mods for "${worldName}"?\n\nThe world will be stopped, its mods reinstalled, and then restarted. This is the same thing that happens when you edit its mod list. Anyone playing will be disconnected.`)) return;

        const status = document.getElementById('updateActionStatus');
        if (status) {
            status.textContent = 'Mod rebuild started…';
            status.style.color = 'var(--warning)';
            status.dataset.transientAt = String(Date.now());
        }

        fetch(`adminAPI.php?action=worldAction&cmd=update&world=${encodeURIComponent(worldName)}`)
            .then(r => r.json()).then(d => {
                if (!d.success) {
                    if (status) {
                        status.textContent = 'Could not start the rebuild.';
                        status.style.color = 'var(--danger)';
                        delete status.dataset.transientAt;
                    }
                    return;
                }
                // The engine picks the world up on its next 2s tick and the install takes a
                // while, so re-read rather than leave a message that never changes.
                setTimeout(() => loadWorldUpdateSettings(worldName), 5000);
                setTimeout(() => loadWorldUpdateSettings(worldName), 30000);
            }).catch(() => {
                if (status) {
                    status.textContent = 'Could not start the rebuild.';
                    status.style.color = 'var(--danger)';
                    delete status.dataset.transientAt;
                }
            });
    }

    function confirmUpdateNow(worldName) {
        // Spell out that this ignores the quiet check. Update Now is the one path that will
        // stop a world with players on it, and the button sits next to settings whose whole
        // purpose is to avoid exactly that.
        if (!confirm(`Update "${worldName}" now?\n\nThe world will be stopped, updated and restarted immediately, whether or not anyone is playing on it. A backup is taken first unless you have turned that off.`)) return;

        const status = document.getElementById('updateActionStatus');
        status.textContent = 'Update started…';
        status.style.color = 'var(--warning)';
        // Stamped, so the refresh above knows this is a progress message to retire rather
        // than an error to leave up.
        status.dataset.transientAt = String(Date.now());

        fetch('adminAPI.php?action=updateWorldNow', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ world: worldName })
        }).then(r => r.json()).then(d => {
            if (!d.success) {
                status.textContent = 'Could not start the update.';
                status.style.color = 'var(--danger)';
                delete status.dataset.transientAt;
                return;
            }
            // The applier runs detached and takes minutes, so poll the status block rather
            // than leaving the operator looking at a message that never changes.
            setTimeout(() => loadWorldUpdateSettings(worldName), 3000);
            setTimeout(() => loadWorldUpdateSettings(worldName), 15000);
        }).catch(() => {
            status.textContent = 'Could not start the update.';
            status.style.color = 'var(--danger)';
            delete status.dataset.transientAt;
        });
    }

    // One-time explanation of the Valheim 1.0 id format change, fired the first time the
    // admin opens the Access tab after upgrading. It is deliberately NOT a page-load modal:
    // it only makes sense next to the list it is talking about.
    //
    // PHP seeds this from the settings row. Flipping it in JS before the request completes
    // keeps a fast second click on another world from opening a second copy.
    let accessIdNoticePending = <?php echo $accessIdNoticeShown === 0 ? 'true' : 'false'; ?>;
    let accessSwitchNoticePending = <?php echo $accessSwitchNoticeShown === 0 ? 'true' : 'false'; ?>;

    // Both can be armed on the same upgrade. Show ONE at a time -- stacking two overlays
    // puts them on top of each other and only the last is readable. The switch notice goes
    // first: it is the one where acting on the confusion changes who can join a world.
    function maybeShowAccessNotices() {
        if (accessSwitchNoticePending) {
            accessSwitchNoticePending = false;
            const overlay = document.getElementById('accessSwitchNoticeOverlay');
            if (overlay) { overlay.classList.add('show'); return; }
            // No markup (PHP did not render it) -- fall through rather than swallow the
            // id notice behind a modal that does not exist.
        }
        maybeShowAccessIdNotice();
    }

    function maybeShowAccessIdNotice() {
        if (!accessIdNoticePending) return;
        accessIdNoticePending = false;
        const overlay = document.getElementById('accessIdNoticeOverlay');
        if (overlay) overlay.classList.add('show');
    }

    async function dismissAccessIdNotice() {
        const overlay = document.getElementById('accessIdNoticeOverlay');
        if (overlay) overlay.classList.remove('show');
        try {
            await fetch('adminAPI.php?action=dismissAccessIdNotice', { method: 'POST' });
        } catch (e) {
            // Losing the dismissal is harmless -- the notice reappears next time rather
            // than the admin losing anything.
        }
    }

    async function dismissAccessSwitchNotice() {
        const overlay = document.getElementById('accessSwitchNoticeOverlay');
        if (overlay) overlay.classList.remove('show');
        try {
            await fetch('adminAPI.php?action=dismissAccessSwitchNotice', { method: 'POST' });
        } catch (e) {
            // As above -- worst case it is shown again.
        }
        // If the id notice is also armed, it follows this one now rather than waiting for
        // the admin to leave the tab and come back.
        maybeShowAccessIdNotice();
    }

    function formatBytes(bytes) {
        if (!bytes || bytes == 0) return '0 B';
        const k = 1024;
        const sizes = ['B', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
    }

    async function loadWorldBackups(worldName) {
        const container = document.getElementById('backupsList');
        container.innerHTML = '<div style="text-align:center;padding:1rem;color:var(--text-muted)">Loading backups...</div>';

        try {
            const [backupsRes, bkSettingsRes] = await Promise.all([
                fetch(`adminAPI.php?action=getWorldBackups&world=${encodeURIComponent(worldName)}`),
                fetch(`adminAPI.php?action=getWorldBackupSettings&world=${encodeURIComponent(worldName)}`)
            ]);
            const backupsData = await backupsRes.json();
            const bkSettings = await bkSettingsRes.json();

            if (bkSettings.success) {
                const bs = bkSettings.settings;
                const useGlobal = bs.backup_use_global == 1;
                document.getElementById('bk-useGlobal').checked = useGlobal;
                document.getElementById('bk-overrideFields').style.display = useGlobal ? 'none' : 'block';
                document.getElementById('bk-interval').value = bs.backup_interval_minutes;
                document.getElementById('bk-requireActivity').value = bs.backup_require_activity;
                document.getElementById('bk-retainAllHours').value = bs.backup_retain_all_hours;
                document.getElementById('bk-retainDailyDays').value = bs.backup_retain_daily_days;
                document.getElementById('bk-retainWeeklyDays').value = bs.backup_retain_weekly_days;
                document.getElementById('bk-retainMonthlyMonths').value = bs.backup_retain_monthly_months;
                document.getElementById('bk-compression').value = bs.backup_compression || 'none';
                document.getElementById('bk-compressionHour').value = bs.backup_compression_hour !== undefined ? bs.backup_compression_hour : 3;
                document.getElementById('bk-cpuPriority').value = bs.backup_cpu_priority !== undefined ? bs.backup_cpu_priority : 10;
                document.getElementById('bk-ioPriority').value = bs.backup_io_priority || 'low';
                document.getElementById('bk-compressionLevel').value = bs.backup_compression_level || 0;
            }

            if (backupsData.success && backupsData.backups) {
                if (backupsData.backups.length === 0) {
                    container.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted)">No backups yet</div>';
                } else {
                    let html = '<table class="backup-table"><thead><tr>'
                        + '<th><input type="checkbox" id="bkSelectAll" onchange="toggleAllBackupCheckboxes(this)"></th>'
                        + '<th>Date</th><th>Type</th><th>Size</th><th>Compressed</th><th>Actions</th>'
                        + '</tr></thead><tbody>';
                    backupsData.backups.forEach(b => {
                        const isOrphaned = b.orphaned == 1;
                        const rowStyle = isOrphaned ? ' style="opacity:0.6;background:rgba(var(--warning-rgb,255,193,7),0.05);"' : '';
                        const typeBadge = b.type === 'manual'
                            ? '<span class="backup-badge backup-badge-manual">manual</span>'
                            : '<span class="backup-badge backup-badge-scheduled">scheduled</span>';
                        const orphanBadge = isOrphaned ? ' <span class="backup-badge" style="background:var(--warning);color:#000;font-size:0.6rem">missing</span>' : '';
                        const compBadge = b.compressed == 1
                            ? '<span class="backup-badge backup-badge-compressed">' + (b.compression_type || 'yes') + '</span>'
                            : '<span style="color:var(--text-muted);font-size:0.75rem">no</span>';
                        const meta = b.metadata ? JSON.parse(b.metadata) : {};
                        const preRestore = meta.pre_restore ? ' <span class="backup-badge" style="background:var(--warning);color:#000;font-size:0.6rem">pre-restore</span>' : '';
                        // size display: show both if compressed
                        let sizeDisplay = formatBytes(b.file_size);
                        if (b.compressed == 1 && b.uncompressed_size > 0) {
                            sizeDisplay = formatBytes(b.file_size) + '<br><span style="color:var(--text-muted);font-size:0.65rem">' + formatBytes(b.uncompressed_size) + ' uncompressed</span>';
                        } else if (b.uncompressed_size > 0 && b.uncompressed_size != b.file_size) {
                            sizeDisplay = formatBytes(b.file_size) + '<br><span style="color:var(--text-muted);font-size:0.65rem">' + formatBytes(b.uncompressed_size) + ' uncompressed</span>';
                        }
                        // Actions: orphaned backups can only be removed (no restore/download)
                        let actionsHtml;
                        if (isOrphaned) {
                            actionsHtml = '<button class="action-btn danger" style="padding:0.2rem 0.5rem;font-size:0.7rem" onclick="deleteSingleBackup(' + b.id + ')">Remove record</button>';
                        } else {
                            actionsHtml = '<button class="action-btn" style="padding:0.2rem 0.5rem;font-size:0.7rem" onclick="viewBackupDetails(' + b.id + ',\'' + b.created_at + '\',\'' + b.type + '\',' + b.file_size + ',' + (b.uncompressed_size||0) + ',' + b.compressed + ',\'' + (b.compression_type||'none') + '\',\'' + encodeURIComponent(b.metadata||'{}') + '\')">View</button> '
                                + '<button class="action-btn" style="padding:0.2rem 0.5rem;font-size:0.7rem" onclick="restoreBackup(' + b.id + ',\'' + b.created_at + '\',\'' + currentSettingsWorld + '\')">Restore</button> '
                                + '<a href="adminAPI.php?action=downloadBackup&backupId=' + b.id + '" class="action-btn" style="padding:0.2rem 0.5rem;font-size:0.7rem;text-decoration:none">Download</a> '
                                + '<button class="action-btn danger" style="padding:0.2rem 0.5rem;font-size:0.7rem" onclick="deleteSingleBackup(' + b.id + ')">Delete</button>';
                        }
                        html += '<tr' + rowStyle + '>'
                            + '<td><input type="checkbox" class="bk-check" value="' + b.id + '"></td>'
                            + '<td style="font-family:var(--font-mono);font-size:0.8rem;white-space:nowrap">' + b.created_at + preRestore + orphanBadge + '</td>'
                            + '<td>' + typeBadge + '</td>'
                            + '<td style="font-family:var(--font-mono);font-size:0.8rem">' + sizeDisplay + '</td>'
                            + '<td>' + compBadge + '</td>'
                            + '<td class="backup-actions">' + actionsHtml + '</td></tr>';
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                }
            } else {
                container.innerHTML = '<div style="text-align:center;padding:1rem;color:var(--danger)">Error loading backups</div>';
            }

            document.getElementById('backupsTab').dataset.loaded = '1';
        } catch(e) {
            container.innerHTML = '<div style="text-align:center;padding:1rem;color:var(--danger)">Error loading backups</div>';
        }
    }

    function toggleAllBackupCheckboxes(master) {
        document.querySelectorAll('.bk-check').forEach(cb => cb.checked = master.checked);
    }

    function viewBackupDetails(id, createdAt, type, fileSize, uncompressedSize, compressed, compressionType, metadataEncoded) {
        const meta = JSON.parse(decodeURIComponent(metadataEncoded));
        const body = document.getElementById('backupViewBody');

        // build info rows
        let html = '<div style="padding:0.25rem 0;">';

        // General info section
        html += '<div style="font-size:0.75rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">General</div>';
        html += '<div style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-bottom:1rem;">';
        html += detailRow('Backup ID', '#' + id);
        html += detailRow('Created', createdAt);
        html += detailRow('Type', type === 'manual' ? '<span class="backup-badge backup-badge-manual">manual</span>' : '<span class="backup-badge backup-badge-scheduled">scheduled</span>');
        if (meta.pre_restore) {
            html += detailRow('Pre-Restore', 'Safety backup before restoring from #' + meta.restored_from_id);
        }
        html += '</div>';

        // Size info
        html += '<div style="font-size:0.75rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Size &amp; Compression</div>';
        html += '<div style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-bottom:1rem;">';
        html += detailRow('File Size', formatBytes(fileSize));
        if (uncompressedSize > 0 && uncompressedSize !== fileSize) {
            html += detailRow('Uncompressed Size', formatBytes(uncompressedSize));
            const ratio = ((fileSize / uncompressedSize) * 100).toFixed(1);
            html += detailRow('Compression Ratio', ratio + '%');
        }
        html += detailRow('Compressed', compressed == 1 ? '<span class="backup-badge backup-badge-compressed">' + compressionType + '</span>' : 'No');
        html += '</div>';

        // World info (from metadata)
        if (meta.seed || meta.port) {
            html += '<div style="font-size:0.75rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">World Settings</div>';
            html += '<div style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-bottom:1rem;">';
            if (meta.seed) html += detailRow('Seed', '<code>' + meta.seed + '</code>');
            if (meta.port !== undefined) html += detailRow('Port', meta.port);
            if (meta.beta !== undefined) html += detailRow('Beta', meta.beta == 1 ? 'Yes' : 'No');
            html += '</div>';
        }

        // Contents info
        if (meta.file_count || meta.top_dirs) {
            html += '<div style="font-size:0.75rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Contents</div>';
            html += '<div style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-bottom:1rem;">';
            if (meta.file_count) html += detailRow('Files', meta.file_count + ' files in ' + (meta.dir_count||0) + ' directories');
            if (meta.has_game !== undefined) html += detailRow('Game Data', meta.has_game ? '<span style="color:var(--success)">&#10003;</span> Present' : '<span style="color:var(--text-muted)">&#10007;</span> Missing');
            if (meta.has_custom_configs !== undefined) html += detailRow('Custom Configs', meta.has_custom_configs ? '<span style="color:var(--success)">&#10003;</span> Present' : '<span style="color:var(--text-muted)">&#10007;</span> Not used');
            if (meta.has_mods !== undefined) html += detailRow('BepInEx Mods', meta.has_mods ? '<span style="color:var(--success)">&#10003;</span> Present' : '<span style="color:var(--text-muted)">&#10007;</span> None');
            if (meta.top_dirs) {
                const dirs = meta.top_dirs.split(',');
                const dirSummary = dirs.length + ' director' + (dirs.length === 1 ? 'y' : 'ies');
                const dirId = 'bkDirs_' + id;
                html += '<div style="display:flex;justify-content:space-between;padding:0.3rem 0;border-bottom:1px solid var(--border-light);"><span style="color:var(--text-muted);font-size:0.8rem;">Directories</span><span style="font-size:0.8rem;color:var(--text-primary);"><a href="#" onclick="event.preventDefault();document.getElementById(\'' + dirId + '\').style.display=document.getElementById(\'' + dirId + '\').style.display===\'none\'?\'block\':\'none\'" style="color:var(--accent-primary);text-decoration:none;font-size:0.8rem;">' + dirSummary + ' &#9662;</a></span></div>';
                html += '<div id="' + dirId + '" style="display:none;padding:0.5rem 0;"><div style="display:flex;flex-wrap:wrap;gap:0.3rem;">';
                dirs.forEach(d => {
                    html += '<code style="font-size:0.7rem;background:var(--bg-secondary);padding:0.1rem 0.4rem;border-radius:0.25rem;border:1px solid var(--border-light);">' + d.trim() + '/</code>';
                });
                html += '</div></div>';
            }
            html += '</div>';
        }

        // Mods
        if (meta.mod_names && meta.mod_names.length > 0) {
            const modId = 'bkMods_' + id;
            html += '<div style="font-size:0.75rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">'
                + '<a href="#" onclick="event.preventDefault();document.getElementById(\'' + modId + '\').style.display=document.getElementById(\'' + modId + '\').style.display===\'none\'?\'block\':\'none\'" style="color:var(--text-muted);text-decoration:none;">Mods (' + meta.mod_names.length + ') &#9662;</a>'
                + '</div>';
            html += '<div id="' + modId + '" style="display:none;background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-bottom:0.5rem;">';
            html += '<div style="display:flex;flex-direction:column;gap:0.25rem;">';
            meta.mod_names.forEach((m, i) => {
                html += '<div style="display:flex;align-items:center;gap:0.5rem;padding:0.25rem 0.4rem;background:var(--bg-secondary);border-radius:0.25rem;border:1px solid var(--border-light);font-size:0.75rem;">'
                    + '<span style="color:var(--text-muted);font-family:var(--font-mono);font-size:0.65rem;width:1.5rem;text-align:right;">' + (i+1) + '</span>'
                    + '<span style="color:var(--text-primary);">' + m + '</span></div>';
            });
            html += '</div></div>';
        }

        html += '<div style="text-align:center;margin-top:1rem;"><button class="action-btn" onclick="document.getElementById(\'backupViewOverlay\').classList.remove(\'show\')" style="padding:0.4rem 1.5rem;">Close</button></div>';
        html += '</div>';
        body.innerHTML = html;
        document.getElementById('backupViewOverlay').classList.add('show');
    }

    function detailRow(label, value) {
        return '<div style="display:flex;justify-content:space-between;padding:0.3rem 0;border-bottom:1px solid var(--border-light);"><span style="color:var(--text-muted);font-size:0.8rem;">' + label + '</span><span style="font-size:0.8rem;color:var(--text-primary);">' + value + '</span></div>';
    }

    async function confirmCreateBackup(worldName) {
        const body = document.getElementById('backupConfirmBody');
        body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted);"><div class="backup-spinner" style="width:24px;height:24px;border-width:3px;margin:0 auto 1rem;"></div>Checking disk space...</div>';
        document.getElementById('backupConfirmOverlay').classList.add('show');

        // Fetch preflight data
        let preflight = { mounted: false, worldSize: 0, freeBytes: 0 };
        try {
            const res = await fetch(`adminAPI.php?action=getBackupPreflight&world=${encodeURIComponent(worldName)}`);
            const data = await res.json();
            if (data.success) preflight = data;
        } catch(e) {}

        const worldSize = preflight.worldSize;
        const freeBytes = preflight.freeBytes;
        const isMounted = preflight.mounted;
        const isTransitional = preflight.transitional || false;
        const worldMode = preflight.worldMode || '';

        // Block if world is in a transitional state
        if (isTransitional) {
            body.innerHTML = `
                <div style="margin-bottom:1.25rem;">
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:1rem;font-size:0.85rem;text-align:center;">
                        <div style="font-size:1.5rem;margin-bottom:0.5rem;">&#9888;</div>
                        <strong style="color:var(--danger);">Cannot backup while world is ${worldMode}</strong>
                        <div style="color:var(--text-secondary);margin-top:0.5rem;">The world is currently in a transitional state (<strong>${worldMode}</strong>). Backups cannot run while files are being modified by another operation. Please wait for it to complete and try again.</div>
                    </div>
                </div>
                <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                    <button class="action-btn" onclick="document.getElementById('backupConfirmOverlay').classList.remove('show')" style="padding:0.4rem 1rem;">Close</button>
                </div>`;
            return;
        }

        function fmtSize(bytes) {
            if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(1) + ' GB';
            return (bytes / 1048576).toFixed(1) + ' MB';
        }

        // Calculate space needed based on compression choice
        // none: world_size * 1.1 (tar + headroom)
        // compressed: world_size * 2.1 (tar + compressed output coexist during compression + headroom)
        function getSpaceNeeded(comp) {
            return comp === 'none' ? worldSize * 1.1 : worldSize * 2.1;
        }

        function updateDiskStatus(comp) {
            const needed = getSpaceNeeded(comp);
            const hasSpace = freeBytes > needed;
            const el = document.getElementById('backupDiskStatus');
            const btn = document.getElementById('startBackupBtn');

            if (!isMounted) {
                el.innerHTML = `
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;">
                        <strong style="color:var(--danger);">&#9888; No dedicated backup volume</strong>
                        <div style="color:var(--text-secondary);margin-top:0.25rem;">No separate backup mount detected. Backups will write to the main data volume which is not recommended.</div>
                    </div>`;
                btn.disabled = false; btn.style.opacity = '1'; btn.style.cursor = 'pointer';
            } else if (!hasSpace) {
                const extra = comp !== 'none' ? ' Compression requires ~2x world size since both the archive and compressed file exist simultaneously during the process.' : '';
                el.innerHTML = `
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;">
                        <strong style="color:var(--danger);">&#9888; Insufficient disk space</strong>
                        <div style="color:var(--text-secondary);margin-top:0.25rem;">Need <strong>~${fmtSize(needed)}</strong> but only <strong>${fmtSize(freeBytes)}</strong> free on the backup volume.${extra}</div>
                    </div>`;
                btn.disabled = true; btn.style.opacity = '0.5'; btn.style.cursor = 'not-allowed';
            } else {
                el.innerHTML = `
                    <div style="background:rgba(var(--success-rgb,25,135,84),0.1);border:1px solid var(--success);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;">
                        <strong style="color:var(--success);">&#10003; Disk space OK</strong>
                        <div style="color:var(--text-secondary);margin-top:0.25rem;">World: <strong>${fmtSize(worldSize)}</strong> &nbsp;|&nbsp; Required: <strong>~${fmtSize(needed)}</strong> &nbsp;|&nbsp; Free: <strong>${fmtSize(freeBytes)}</strong></div>
                    </div>`;
                btn.disabled = false; btn.style.opacity = '1'; btn.style.cursor = 'pointer';
            }
        }

        body.innerHTML = `
            <div style="margin-bottom:1.25rem;">
                <p style="color:var(--text-primary);font-size:0.9rem;margin-bottom:1rem;">
                    This will create a <strong>full snapshot</strong> of world <strong>"${worldName}"</strong>.
                </p>
                <div id="backupDiskStatus" style="margin-bottom:1rem;"></div>
                <div style="background:var(--bg-primary);border-radius:0.5rem;padding:1rem;margin-bottom:1rem;">
                    <div style="font-size:0.8rem;font-weight:600;color:var(--text-secondary);margin-bottom:0.5rem;">What will be backed up:</div>
                    <ul style="margin:0 0 0 1.25rem;padding:0;color:var(--text-secondary);font-size:0.8rem;line-height:1.8;">
                        <li><strong>Game save data</strong> — world files, player data, map exploration</li>
                        <li><strong>BepInEx mods &amp; plugins</strong> — all installed server-side mods</li>
                        <li><strong>Custom configs</strong> — any custom configuration overrides</li>
                        <li><strong>World settings</strong> — seed, port, mod list (stored as metadata)</li>
                    </ul>
                </div>
                <div style="display:flex;align-items:center;gap:0.75rem;background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem 1rem;margin-bottom:1rem;">
                    <label style="font-size:0.8rem;color:var(--text-secondary);font-weight:600;white-space:nowrap;">Compression:</label>
                    <select id="manualBackupCompression" class="form-control form-control-sm" style="max-width:160px;font-size:0.8rem;">
                        <option value="none">None (fastest)</option>
                        <option value="gzip">Gzip</option>
                        <option value="zstd">Zstd (recommended)</option>
                    </select>
                </div>
                <div style="background:rgba(var(--accent-primary-rgb,13,110,253),0.08);border:1px solid var(--accent-primary);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;color:var(--text-secondary);">
                    <strong style="color:var(--accent-primary);">Note:</strong> The client payload ZIP is excluded to save space.
                </div>
            </div>
            <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                <button class="action-btn" onclick="document.getElementById('backupConfirmOverlay').classList.remove('show')" style="padding:0.4rem 1rem;">Cancel</button>
                <button class="action-btn success" id="startBackupBtn" style="padding:0.4rem 1rem;font-weight:600;" onclick="document.getElementById('backupConfirmOverlay').classList.remove('show');createManualBackup('${worldName}', document.getElementById('manualBackupCompression').value)">Start Backup</button>
            </div>
        `;

        // Initial disk status check and reactive update on compression change
        updateDiskStatus('none');
        document.getElementById('manualBackupCompression').addEventListener('change', function() {
            updateDiskStatus(this.value);
        });
    }

    // Shared progress bar helper
    function createProgressUI(titleEl, bodyEl, title, icon, stepLabels) {
        titleEl.innerHTML = icon + ' ' + title;
        const totalSteps = stepLabels.length;
        bodyEl.innerHTML = `
            <div style="padding:1rem;">
                <div id="pgCurrentStep" style="display:flex;align-items:center;gap:0.5rem;margin-bottom:0.5rem;">
                    <div class="backup-spinner" style="width:16px;height:16px;border-width:2px;"></div>
                    <span style="color:var(--text-primary);font-weight:600;font-size:0.85rem;" id="pgStepLabel">Initializing...</span>
                    <span id="pgPct" style="margin-left:auto;font-family:var(--font-mono);font-size:0.8rem;color:var(--accent-primary);font-weight:600;">0%</span>
                </div>
                <div class="backup-progress-track"><div class="backup-progress-fill pulsing" id="pgBar" style="width:0%"></div></div>
                <div id="pgSteps" style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem;margin-top:0.75rem;max-height:220px;overflow-y:auto;"></div>
                <div id="pgResult" style="margin-top:1rem;"></div>
            </div>
        `;

        let stepCount = 0;
        let hadWarnings = false;
        const stepsEl = document.getElementById('pgSteps');

        function addStep(text, status) {
            if (status === 'warn') hadWarnings = true;
            stepCount++;
            const pct = Math.min(Math.round((stepCount / totalSteps) * 100), 99);
            const bar = document.getElementById('pgBar');
            const pctEl = document.getElementById('pgPct');
            const labelEl = document.getElementById('pgStepLabel');

            bar.style.width = pct + '%';
            pctEl.textContent = pct + '%';
            labelEl.textContent = text.length > 50 ? text.substring(0, 50) + '...' : text;

            const icon = status === 'ok' ? '<span style="color:var(--success);">&#10003;</span>'
                       : status === 'warn' ? '<span style="color:var(--warning);">&#9888;</span>'
                       : status === 'fail' ? '<span style="color:var(--danger);">&#10007;</span>'
                       : '<span style="color:var(--accent-primary);">&#9679;</span>';
            stepsEl.innerHTML += `<div class="backup-step${status==='active'?' active':''}"><span class="backup-step-icon">${icon}</span><span>${text}</span><span class="backup-step-pct">${pct}%</span></div>`;
            stepsEl.scrollTop = stepsEl.scrollHeight;
        }

        function complete(state) {
            // state: true=success, false=failed, 'warn'=completed with warnings
            const bar = document.getElementById('pgBar');
            const pctEl = document.getElementById('pgPct');
            const stepRow = document.getElementById('pgCurrentStep');
            bar.style.width = '100%';
            bar.classList.remove('pulsing');
            if (state === 'warn') {
                bar.classList.add('complete');
                bar.style.background = 'var(--warning)';
                pctEl.textContent = '100%';
                pctEl.style.color = 'var(--warning)';
                stepRow.innerHTML = `<svg width="18" height="18" fill="none" stroke="var(--warning)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4.5c-.77-.833-2.694-.833-3.464 0L3.34 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg><span style="color:var(--warning);font-weight:600;font-size:0.85rem;">Completed with warnings</span><span style="margin-left:auto;font-family:var(--font-mono);font-size:0.8rem;color:var(--warning);font-weight:600;">100%</span>`;
            } else {
                bar.classList.add(state ? 'complete' : 'failed');
                pctEl.textContent = '100%';
                pctEl.style.color = state ? 'var(--success)' : 'var(--danger)';
                stepRow.innerHTML = state
                    ? `<svg width="18" height="18" fill="none" stroke="var(--success)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg><span style="color:var(--success);font-weight:600;font-size:0.85rem;">Complete</span><span style="margin-left:auto;font-family:var(--font-mono);font-size:0.8rem;color:var(--success);font-weight:600;">100%</span>`
                    : `<svg width="18" height="18" fill="none" stroke="var(--danger)" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M15 9l-6 6m0-6l6 6"/></svg><span style="color:var(--danger);font-weight:600;font-size:0.85rem;">Failed</span><span style="margin-left:auto;font-family:var(--font-mono);font-size:0.8rem;color:var(--danger);font-weight:600;">100%</span>`;
            }
        }

        return { addStep, complete, stepsEl, get hadWarnings() { return hadWarnings; } };
    }

    // Stream lines from a fetch response, calling onLine for each
    async function pollJobProgress(jobId, onLine) {
        let offset = 0;
        while (true) {
            await new Promise(r => setTimeout(r, 800));
            try {
                const res = await fetch(`adminAPI.php?action=getJobProgress&jobId=${jobId}&offset=${offset}`);
                const data = await res.json();
                if (data.error) { onLine(JSON.stringify({progress: data.error})); return; }
                for (const line of data.lines) {
                    onLine(line);
                }
                offset = data.offset;
                if (data.done) return;
            } catch(e) {
                onLine(JSON.stringify({progress: 'Connection error: ' + e.message}));
                return;
            }
        }
    }

    async function createManualBackup(worldName, compression) {
        compression = compression || 'none';
        const progressBody = document.getElementById('restoreProgressBody');
        const titleEl = document.querySelector('#restoreProgressOverlay .mods-modal-title');
        const svgBackup = '<svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-3m-1 4l-3 3m0 0l-3-3m3 3V4"/></svg>';

        const expectedSteps = compression !== 'none' ? 14 : 9; // more steps with compression polling
        const pg = createProgressUI(titleEl, progressBody, 'Creating Backup', svgBackup, Array(expectedSteps));
        document.getElementById('restoreProgressOverlay').classList.add('show');

        pg.addStep('Sending backup request...', 'ok');

        try {
            const res = await fetch('adminAPI.php?action=createManualBackup', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({world: worldName, compression: compression})
            });
            const startData = await res.json();
            if (!startData.success || !startData.jobId) {
                pg.addStep(startData.error || 'Failed to start backup', 'warn');
                pg.complete(false);
                return;
            }

            let finalResult = null;
            await pollJobProgress(startData.jobId, line => {
                try {
                    const obj = JSON.parse(line);
                    if (obj.progress) {
                        const lc = obj.progress.toLowerCase();
                        const status = (lc.includes('failed') || lc.includes('error')) ? 'warn' : 'ok';
                        pg.addStep(obj.progress, status);
                    } else if (obj.success !== undefined) {
                        finalResult = obj;
                    }
                } catch(e) {
                    if (line.trim()) pg.addStep(line.trim(), 'ok');
                }
            });

            if (finalResult && finalResult.success) {
                const svgWarn = '<svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4.5c-.77-.833-2.694-.833-3.464 0L3.34 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>';
                if (pg.hadWarnings) {
                    pg.complete('warn');
                    titleEl.innerHTML = svgWarn + ' Backup Saved (with warnings)';
                    document.getElementById('pgResult').innerHTML = `
                        <div style="background:rgba(var(--warning-rgb,255,193,7),0.1);border:1px solid var(--warning);border-radius:0.375rem;padding:0.75rem;text-align:center;margin-bottom:0.75rem;">
                            <div style="color:var(--text-secondary);font-size:0.8rem;">The backup was saved <strong>uncompressed</strong> because compression could not complete. Check the log above for details.</div>
                        </div>
                        <div style="text-align:center;">
                            <button class="action-btn" style="padding:0.4rem 1.5rem;border-color:var(--warning);color:var(--warning);" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');document.getElementById('backupsTab').dataset.loaded='';loadWorldBackups('${worldName}');fetchVolumeStats();">Done</button>
                        </div>`;
                } else {
                    pg.complete(true);
                    titleEl.innerHTML = svgBackup + ' Backup Complete';
                    document.getElementById('pgResult').innerHTML = `
                        <div style="text-align:center;margin-top:0.75rem;">
                            <button class="action-btn success" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');document.getElementById('backupsTab').dataset.loaded='';loadWorldBackups('${worldName}');fetchVolumeStats();" style="padding:0.4rem 1.5rem;">Done</button>
                        </div>`;
                }
            } else {
                pg.complete(false);
                titleEl.innerHTML = '<svg width="20" height="20" fill="none" stroke="var(--danger)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><circle cx="12" cy="12" r="10" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M15 9l-6 6m0-6l6 6"/></svg> Backup Failed';
                document.getElementById('pgResult').innerHTML = `
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:0.75rem;text-align:center;">
                        <div style="color:var(--text-secondary);font-size:0.8rem;">${finalResult ? (finalResult.error || 'Unknown error') : 'No result from server'}</div>
                    </div>
                    <div style="text-align:center;margin-top:0.75rem;">
                        <button class="action-btn" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');" style="padding:0.4rem 1.5rem;">Close</button>
                    </div>`;
            }
        } catch(e) {
            pg.addStep('Connection error: ' + e.message, 'fail');
            pg.complete(false);
            document.getElementById('pgResult').innerHTML = `
                <div style="text-align:center;margin-top:0.75rem;">
                    <button class="action-btn" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');" style="padding:0.4rem 1.5rem;">Close</button>
                </div>`;
        }
    }

    // --- Restore Confirmation Modal ---
    let pendingRestoreId = null;
    let pendingRestoreWorld = null;

    async function restoreBackup(backupId, backupDate, worldName) {
        pendingRestoreId = backupId;
        pendingRestoreWorld = worldName;

        const confirmBody = document.getElementById('restoreConfirmBody');
        confirmBody.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted);"><div class="backup-spinner" style="width:24px;height:24px;border-width:3px;margin:0 auto 1rem;"></div>Checking disk space...</div>';
        document.getElementById('restoreConfirmOverlay').classList.add('show');

        // Fetch preflight — safety backup needs world_size of free space
        let preflight = { mounted: false, worldSize: 0, freeBytes: 0 };
        try {
            const res = await fetch(`adminAPI.php?action=getBackupPreflight&world=${encodeURIComponent(worldName)}`);
            const data = await res.json();
            if (data.success) preflight = data;
        } catch(e) {}

        function fmtSize(bytes) {
            if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(1) + ' GB';
            return (bytes / 1048576).toFixed(1) + ' MB';
        }

        // Block if world is in a transitional state
        const isTransitional = preflight.transitional || false;
        const worldModeRestore = preflight.worldMode || '';
        if (isTransitional) {
            confirmBody.innerHTML = `
                <div style="margin-bottom:1.25rem;">
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:1rem;font-size:0.85rem;text-align:center;">
                        <div style="font-size:1.5rem;margin-bottom:0.5rem;">&#9888;</div>
                        <strong style="color:var(--danger);">Cannot restore while world is ${worldModeRestore}</strong>
                        <div style="color:var(--text-secondary);margin-top:0.5rem;">The world is currently in a transitional state (<strong>${worldModeRestore}</strong>). Restores cannot run while files are being modified by another operation. Please wait for it to complete and try again.</div>
                    </div>
                </div>
                <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                    <button class="action-btn" onclick="closeRestoreConfirm()" style="padding:0.4rem 1rem;">Close</button>
                </div>`;
            return;
        }

        const worldSize = preflight.worldSize;
        const freeBytes = preflight.freeBytes;
        const needed = worldSize * 1.1; // safety backup = world size + 10% headroom
        const canSafetyBackup = freeBytes > needed;

        // Disk space warning for safety backup
        let diskStatusHtml = '';
        if (worldSize > 0 && !canSafetyBackup) {
            diskStatusHtml = `
                <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;margin-bottom:1rem;">
                    <strong style="color:var(--danger);">&#9888; Insufficient space for safety backup</strong>
                    <div style="color:var(--text-secondary);margin-top:0.25rem;">A pre-restore safety backup requires <strong>~${fmtSize(needed)}</strong> but only <strong>${fmtSize(freeBytes)}</strong> is free on the backup volume. The safety backup will be <strong>skipped</strong> — you will not be able to undo this restore.</div>
                </div>`;
        } else if (worldSize > 0) {
            diskStatusHtml = `
                <div style="background:rgba(var(--success-rgb,25,135,84),0.1);border:1px solid var(--success);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;margin-bottom:1rem;">
                    <strong style="color:var(--success);">&#10003; Disk space OK</strong>
                    <div style="color:var(--text-secondary);margin-top:0.25rem;">Safety backup: <strong>~${fmtSize(needed)}</strong> &nbsp;|&nbsp; Free: <strong>${fmtSize(freeBytes)}</strong></div>
                </div>`;
        }

        confirmBody.innerHTML = `
            <div style="margin-bottom:1.25rem;">
                <p style="color:var(--text-primary);font-size:0.9rem;margin-bottom:1rem;">
                    This will <strong style="color:var(--warning)">replace the entire current state</strong> of world
                    <strong>"${worldName}"</strong> with the selected backup.
                </p>
                ${diskStatusHtml}
                <div style="background:var(--bg-primary);border-radius:0.5rem;padding:1rem;margin-bottom:1rem;">
                    <div style="display:flex;justify-content:space-between;padding:0.35rem 0;border-bottom:1px solid var(--border-light);">
                        <span style="color:var(--text-muted);font-size:0.8rem;">Backup Date</span>
                        <code style="font-size:0.8rem;color:var(--accent-primary);">${backupDate}</code>
                    </div>
                    <div style="display:flex;justify-content:space-between;padding:0.35rem 0;border-bottom:1px solid var(--border-light);">
                        <span style="color:var(--text-muted);font-size:0.8rem;">World</span>
                        <span style="font-size:0.8rem;color:var(--text-primary);">${worldName}</span>
                    </div>
                    <div style="display:flex;justify-content:space-between;padding:0.35rem 0;">
                        <span style="color:var(--text-muted);font-size:0.8rem;">Backup ID</span>
                        <code style="font-size:0.8rem;color:var(--text-secondary);">#${backupId}</code>
                    </div>
                </div>
                <div style="background:rgba(var(--warning-rgb,255,193,7),0.1);border:1px solid var(--warning);border-radius:0.375rem;padding:0.75rem;font-size:0.8rem;">
                    <strong style="color:var(--warning);">What will happen:</strong>
                    <ul style="margin:0.5rem 0 0 1.25rem;padding:0;color:var(--text-secondary);line-height:1.6;">
                        <li>The world process will be <strong>stopped</strong></li>
                        <li>${canSafetyBackup || worldSize === 0 ? 'A <strong>safety backup</strong> of the current state will be created' : '<strong style="color:var(--danger);">Safety backup will be SKIPPED</strong> (not enough disk space)'}</li>
                        <li>Current world files will be <strong>replaced</strong> with backup contents</li>
                        <li>World will be set to <strong>rebuild</strong> and restarted</li>
                    </ul>
                </div>
            </div>
            <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                <button class="action-btn" onclick="closeRestoreConfirm()" style="padding:0.4rem 1rem;">Cancel</button>
                <button class="action-btn" onclick="executeRestore()" style="padding:0.4rem 1rem;background:var(--warning);border-color:var(--warning);color:#000;font-weight:600;">Restore Backup</button>
            </div>
        `;
    }

    function closeRestoreConfirm(event) {
        if (!event || event.target === document.getElementById('restoreConfirmOverlay')) {
            document.getElementById('restoreConfirmOverlay').classList.remove('show');
            pendingRestoreId = null;
            pendingRestoreWorld = null;
        }
    }

    async function executeRestore() {
        const backupId = pendingRestoreId;
        const worldName = pendingRestoreWorld;
        closeRestoreConfirm();

        const progressBody = document.getElementById('restoreProgressBody');
        const titleEl = document.querySelector('#restoreProgressOverlay .mods-modal-title');
        const svgRestore = '<svg width="20" height="20" fill="none" stroke="var(--accent-primary)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>';

        // Expected steps: request, validate, stop, safety backup, clear, extract, extracted stats, ownership, rebuild, start, verify
        const pg = createProgressUI(titleEl, progressBody, 'Restoring World', svgRestore, Array(12));
        document.getElementById('restoreProgressOverlay').classList.add('show');

        pg.addStep('Sending restore request...', 'ok');

        try {
            const res = await fetch('adminAPI.php?action=restoreBackup', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify({backupId: backupId})
            });
            const startData = await res.json();
            if (!startData.success || !startData.jobId) {
                pg.addStep(startData.error || 'Failed to start restore', 'warn');
                pg.complete(false);
                return;
            }

            let finalResult = null;
            await pollJobProgress(startData.jobId, line => {
                try {
                    const obj = JSON.parse(line);
                    if (obj.progress) {
                        const lc = obj.progress.toLowerCase();
                        const status = (lc.includes('warning') || lc.includes('failed') || lc.includes('error') || lc.includes('skipping')) ? 'warn' : 'ok';
                        pg.addStep(obj.progress, status);
                    } else if (obj.success !== undefined) {
                        finalResult = obj;
                    }
                } catch(e) {
                    if (line.trim()) pg.addStep(line.trim(), 'ok');
                }
            });

            if (finalResult && finalResult.success) {
                const svgWarnRestore = '<svg width="20" height="20" fill="none" stroke="var(--warning)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4.5c-.77-.833-2.694-.833-3.464 0L3.34 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>';
                if (pg.hadWarnings) {
                    pg.complete('warn');
                    titleEl.innerHTML = svgWarnRestore + ' Restored (with warnings)';
                    document.getElementById('pgResult').innerHTML = `
                        <div style="background:rgba(var(--warning-rgb,255,193,7),0.1);border:1px solid var(--warning);border-radius:0.375rem;padding:0.75rem;text-align:center;margin-bottom:0.75rem;">
                            <div style="color:var(--text-secondary);font-size:0.8rem;">The world was restored but the <strong>pre-restore safety backup was skipped</strong> due to insufficient disk space. This restore cannot be undone.</div>
                        </div>
                        <div style="text-align:center;">
                            <button class="action-btn" style="padding:0.4rem 1.5rem;border-color:var(--warning);color:var(--warning);" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');document.getElementById('backupsTab').dataset.loaded='';loadWorldBackups('${worldName}');fetchVolumeStats();">Done</button>
                        </div>`;
                } else {
                    pg.complete(true);
                    titleEl.innerHTML = '<svg width="20" height="20" fill="none" stroke="var(--success)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> Restore Complete';
                    document.getElementById('pgResult').innerHTML = `
                        <div style="background:rgba(var(--success-rgb,40,167,69),0.1);border:1px solid var(--success);border-radius:0.375rem;padding:0.75rem;text-align:center;">
                            <div style="color:var(--text-secondary);font-size:0.8rem;">${finalResult.message}</div>
                            ${finalResult.safetyBackupId ? '<div style="color:var(--text-muted);font-size:0.75rem;margin-top:0.35rem;">Safety backup created (ID #' + finalResult.safetyBackupId + ')</div>' : ''}
                        </div>
                        <div style="text-align:center;margin-top:0.75rem;">
                            <button class="action-btn success" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');document.getElementById('backupsTab').dataset.loaded='';loadWorldBackups('${worldName}');fetchVolumeStats();" style="padding:0.4rem 1.5rem;">Done</button>
                        </div>`;
                }
            } else {
                pg.complete(false);
                titleEl.innerHTML = '<svg width="20" height="20" fill="none" stroke="var(--danger)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><circle cx="12" cy="12" r="10" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M15 9l-6 6m0-6l6 6"/></svg> Restore Failed';
                document.getElementById('pgResult').innerHTML = `
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.1);border:1px solid var(--danger);border-radius:0.375rem;padding:0.75rem;text-align:center;">
                        <div style="color:var(--text-secondary);font-size:0.8rem;">${finalResult ? (finalResult.error || 'Unknown error') : 'No response from server'}</div>
                    </div>
                    <div style="text-align:center;margin-top:0.75rem;">
                        <button class="action-btn" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');" style="padding:0.4rem 1.5rem;">Close</button>
                    </div>`;
            }
        } catch(e) {
            pg.addStep('Connection error: ' + e.message, 'fail');
            pg.complete(false);
            titleEl.innerHTML = '<svg width="20" height="20" fill="none" stroke="var(--danger)" viewBox="0 0 24 24" style="vertical-align:middle;margin-right:0.5rem;"><circle cx="12" cy="12" r="10" stroke-width="2"/><path stroke-linecap="round" stroke-width="2" d="M15 9l-6 6m0-6l6 6"/></svg> Restore Failed';
            document.getElementById('pgResult').innerHTML = `
                <div style="text-align:center;margin-top:0.75rem;">
                    <button class="action-btn" onclick="document.getElementById('restoreProgressOverlay').classList.remove('show');" style="padding:0.4rem 1.5rem;">Close</button>
                </div>`;
        }
    }

    // --- Delete Confirmation Modal ---
    let pendingDeleteIds = [];

    function deleteSingleBackup(backupId) {
        pendingDeleteIds = [backupId];
        document.getElementById('deleteConfirmBody').innerHTML = `
            <div style="margin-bottom:1.25rem;">
                <p style="color:var(--text-primary);font-size:0.9rem;">
                    Permanently delete backup <strong>#${backupId}</strong>?
                </p>
                <p style="color:var(--text-muted);font-size:0.8rem;">This action cannot be undone. The backup file will be removed from disk.</p>
            </div>
            <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                <button class="action-btn" onclick="closeDeleteConfirm()" style="padding:0.4rem 1rem;">Cancel</button>
                <button class="action-btn danger" onclick="executeDelete()" style="padding:0.4rem 1rem;font-weight:600;">Delete</button>
            </div>
        `;
        document.getElementById('deleteConfirmOverlay').classList.add('show');
    }

    function deleteSelectedBackups() {
        const checked = Array.from(document.querySelectorAll('.bk-check:checked')).map(cb => parseInt(cb.value));
        if (checked.length === 0) {
            document.getElementById('backupActionStatus').innerHTML = '<span style="color:var(--warning);font-size:0.8rem;">No backups selected</span>';
            setTimeout(() => { document.getElementById('backupActionStatus').innerHTML = ''; }, 2000);
            return;
        }
        pendingDeleteIds = checked;
        document.getElementById('deleteConfirmBody').innerHTML = `
            <div style="margin-bottom:1.25rem;">
                <p style="color:var(--text-primary);font-size:0.9rem;">
                    Permanently delete <strong>${checked.length}</strong> selected backup${checked.length > 1 ? 's' : ''}?
                </p>
                <p style="color:var(--text-muted);font-size:0.8rem;">This action cannot be undone. All selected backup files will be removed from disk.</p>
            </div>
            <div style="display:flex;gap:0.75rem;justify-content:flex-end;">
                <button class="action-btn" onclick="closeDeleteConfirm()" style="padding:0.4rem 1rem;">Cancel</button>
                <button class="action-btn danger" onclick="executeDelete()" style="padding:0.4rem 1rem;font-weight:600;">Delete ${checked.length} Backup${checked.length > 1 ? 's' : ''}</button>
            </div>
        `;
        document.getElementById('deleteConfirmOverlay').classList.add('show');
    }

    function closeDeleteConfirm(event) {
        if (!event || event.target === document.getElementById('deleteConfirmOverlay')) {
            document.getElementById('deleteConfirmOverlay').classList.remove('show');
            pendingDeleteIds = [];
        }
    }

    async function purgeOrphanedBackups() {
        if (!confirm('Remove all orphaned backup records? This only removes database entries for backups whose files no longer exist on disk.')) return;
        try {
            const res = await fetch('adminAPI.php?action=purgeOrphanedBackups', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'}
            });
            const data = await res.json();
            if (data.success) {
                fetchVolumeStats();
                // Refresh backup table if open
                if (currentSettingsWorld && document.getElementById('backupsTab')?.dataset.loaded === '1') {
                    loadWorldBackups(currentSettingsWorld);
                }
            }
        } catch(e) {}
    }

    async function executeDelete() {
        const ids = [...pendingDeleteIds];
        closeDeleteConfirm();

        try {
            const action = ids.length === 1 ? 'deleteBackup' : 'deleteBackups';
            const body = ids.length === 1 ? {backupId: ids[0]} : {backupIds: ids};
            const res = await fetch('adminAPI.php?action=' + action, {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(body)
            });
            const data = await res.json();
            if (data.success) {
                document.getElementById('backupsTab').dataset.loaded = '';
                loadWorldBackups(currentSettingsWorld);
                fetchVolumeStats();
            } else {
                document.getElementById('backupActionStatus').innerHTML = '<span style="color:var(--danger);font-size:0.8rem;">Delete failed: ' + (data.error || 'Unknown error') + '</span>';
                setTimeout(() => { document.getElementById('backupActionStatus').innerHTML = ''; }, 4000);
            }
        } catch(e) {
            document.getElementById('backupActionStatus').innerHTML = '<span style="color:var(--danger);font-size:0.8rem;">Delete failed: ' + e.message + '</span>';
            setTimeout(() => { document.getElementById('backupActionStatus').innerHTML = ''; }, 4000);
        }
    }

    async function saveWorldBackupSettings(worldName) {
        const statusEl = document.getElementById('bkSettingsStatus');
        statusEl.innerHTML = '<span style="color:var(--text-secondary)">Saving...</span>';

        const payload = {
            world: worldName,
            settings: {
                backup_use_global: document.getElementById('bk-useGlobal').checked ? 1 : 0,
                backup_interval_minutes: parseInt(document.getElementById('bk-interval').value) || 30,
                backup_require_activity: parseInt(document.getElementById('bk-requireActivity').value),
                backup_retain_all_hours: parseInt(document.getElementById('bk-retainAllHours').value) || 24,
                backup_retain_daily_days: parseInt(document.getElementById('bk-retainDailyDays').value) || 7,
                backup_retain_weekly_days: parseInt(document.getElementById('bk-retainWeeklyDays').value) || 30,
                backup_retain_monthly_months: parseInt(document.getElementById('bk-retainMonthlyMonths').value) || 6,
                backup_compression: document.getElementById('bk-compression').value,
                backup_compression_hour: parseInt(document.getElementById('bk-compressionHour').value),
                backup_cpu_priority: parseInt(document.getElementById('bk-cpuPriority').value),
                backup_io_priority: document.getElementById('bk-ioPriority').value,
                backup_compression_level: parseInt(document.getElementById('bk-compressionLevel').value) || 0,
            }
        };

        try {
            const res = await fetch('adminAPI.php?action=saveWorldBackupSettings', {
                method: 'POST',
                headers: {'Content-Type': 'application/json'},
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.success) {
                statusEl.innerHTML = '<span style="color:var(--success)">Saved!</span>';
                setTimeout(() => { statusEl.innerHTML = ''; }, 2000);
            } else {
                statusEl.innerHTML = '<span style="color:var(--danger)">Error saving settings</span>';
            }
        } catch(e) {
            statusEl.innerHTML = '<span style="color:var(--danger)">Error saving settings</span>';
        }
    }

    async function showSettingsModal(worldName) {
        currentSettingsWorld = worldName;
        document.getElementById('settingsModalTitle').textContent = `Settings - ${worldName}`;
        document.getElementById('settingsModalBody').innerHTML = '<div style="text-align: center; padding: 2rem; color: var(--text-muted);">Loading...</div>';
        document.getElementById('settingsTabBar').style.display = 'flex';
        // Reset to Settings tab
        document.querySelectorAll('#settingsTabBar .backup-tab').forEach(t => t.classList.remove('active'));
        document.querySelector('#settingsTabBar .backup-tab[data-tab="settingsTab"]').classList.add('active');
        document.getElementById('settingsModalOverlay').classList.add('show');

        try {
            const [settingsRes, citizensRes, optionsRes, adminsRes, bannedRes] = await Promise.all([
                fetch(`adminAPI.php?action=getWorldSettings&world=${encodeURIComponent(worldName)}`),
                fetch(`adminAPI.php?action=getCitizens&world=${encodeURIComponent(worldName)}`),
                fetch(`adminAPI.php?action=getWorldOptions&world=${encodeURIComponent(worldName)}`),
                fetch(`adminAPI.php?action=getAdmins&world=${encodeURIComponent(worldName)}`),
                fetch(`adminAPI.php?action=getBanned&world=${encodeURIComponent(worldName)}`)
            ]);
            const settings = await settingsRes.json();
            const citizens = await citizensRes.json();
            const options = await optionsRes.json();
            const admins = await adminsRes.json();
            const banned = await bannedRes.json();

            if (settings.success && citizens.success) {
                const hideSeedChecked = settings.hideSeed == 1 ? 'checked' : '';
                const autostartChecked = settings.autostart == 1 ? 'checked' : '';
                const citizensText = citizens.citizens ? citizens.citizens.replace(/ /g, '\n') : '';
                // The switch reads "Use Access List", which is the inverse of the stored
                // worlds.public flag. Invert on the way in, and once more on the way out.
                const useAccessList = citizens.public ? '' : 'checked';
                const adminsText = (admins.admins || '').replace(/ /g, '\n');
                const bannedText = (banned.banned || '').replace(/ /g, '\n');

                // ONE copy, above all three lists, collapsed by default. This used to be
                // stamped over every list; an admin only needs to learn "press F2" once, and
                // a screen reader had to read the whole procedure out three times per visit.
                // Valheim 1.0 matches on the Platform User ID, not the SteamID64, and console
                // players have no SteamID64 at all -- so F2 is the only universal method.
                const idHelpDisclosure = `
                    <details class="pv-disclosure">
                        <summary>How do I find a player's ID?</summary>
                        <div class="pv-disclosure-body">
                            <p>
                                Have them join any world and press <kbd>F2</kbd>. The panel shows their
                                <em>Platform User ID</em> &mdash; paste that into any of the lists below.
                            </p>
                            <p>
                                A plain SteamID64 (17 digits) also works &mdash; PhValheim converts it to the
                                <code>V_</code> form Valheim actually matches. Xbox, PlayStation, Nintendo and
                                GameCenter players have no SteamID64, so for them F2 is the only way.
                            </p>
                        </div>
                    </details>`;
                // Same example in all three hints. A format that is shown but never explained
                // is how people ended up pasting bare SteamID64s that matched nothing.
                const idExample = 'One ID per line. For example <code>V_76561198012345678</code>.';
                const idCount = (t) => String(t || '').split('\n').filter(l => l.trim() !== '').length;
                const isVanilla = options.vanilla == 1;
                const vanillaChecked = isVanilla ? 'checked' : '';
                const crossplayChecked = options.crossplay == 1 ? 'checked' : '';
                const listedChecked = options.listed == 1 ? 'checked' : '';
                const passwordPublicChecked = options.passwordPublic != 0 ? 'checked' : '';
                const worldPassword = options.password || '';
                const launchParams = options.launchParams || '';

                document.getElementById('settingsModalBody').innerHTML = `
                    <!-- General Tab -->
                    <div class="settings-tab-pane" id="settingsTab" style="display:block;">
                    <div class="pv-section">
                        <h6 class="pv-section-title">World Information</h6>
                        <dl class="pv-panel">
                            <div class="pv-kv"><dt>Endpoint</dt><dd><code style="color: var(--accent-primary);">${settings.endpoint}:${settings.port}</code></dd></div>
                            <div class="pv-kv"><dt>MD5 Hash</dt><dd><code style="color: var(--accent-secondary); font-size: 0.72rem;">${settings.md5 || 'N/A'}</code></dd></div>
                            <div class="pv-kv"><dt>Seed</dt><dd><code style="color: var(--accent-primary);">${settings.seed || 'N/A'}</code></dd></div>
                            <div class="pv-kv"><dt>Date Deployed</dt><dd>${settings.dateDeployed || 'N/A'}</dd></div>
                            <div class="pv-kv"><dt>Date Updated</dt><dd>${settings.dateUpdated || 'N/A'}</dd></div>
                        </dl>
                    </div>
                    <div class="pv-section">
                        <h6 class="pv-section-title">Behaviour</h6>
                        <div class="pv-panel">
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Auto-Start</span>
                                    <span class="pv-row-desc">Automatically start this world when the PhValheim server starts.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" ${autostartChecked} onchange="toggleAutostart('${worldName}', this.checked)">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Hide seed from public UI</span>
                                    <span class="pv-row-desc">When enabled, the world seed is not shown on the public player interface.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" ${hideSeedChecked} onchange="toggleHideSeed('${worldName}', this.checked)">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                        <p class="pv-section-hint">These two apply immediately &mdash; there is no Save for this tab.</p>
                    </div>
                    </div>

                    <!-- Options Tab -->
                    <div class="settings-tab-pane" id="optionsTab" style="display:none;">
                    <div class="pv-section">
                        <h6 class="pv-section-title">Server Type</h6>
                        <div class="pv-panel">
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Vanilla world (no mods)</span>
                                    <span class="pv-row-desc">Runs stock Valheim with zero mods and no BepInEx. Players join with the normal Valheim client. Requires a world update to take effect.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="settingsVanillaToggle" ${vanillaChecked} onchange="toggleVanillaFields(this.checked)">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                            <!--
                                Available on ANY world as of 2.53, so this row is no longer
                                gated on isVanilla. It was, because a crossplay world is a
                                PlayFab server with no host:port and QuickConnect's config file
                                is host:port -- but connecting was never the client's job on a
                                modded world. See getModdedJoinInfo() in db_gets.php.

                                The two consequences below are SEPARATE controls on purpose.
                                The first applies to every crossplay world and belongs in the
                                row description. The second only bites a MODDED one, is the one
                                that can ruin a world, and is loud accordingly.
                            -->
                            <div class="pv-row" id="crossplayRow">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Enable crossplay</span>
                                    <span class="pv-row-desc">Let Xbox, PlayStation and Nintendo players join. This changes how <em>everyone</em> connects: Valheim opens a PlayFab server instead of a Steam one, so direct IP connections through your firewall stop working entirely and every player joins with the world's <strong>crossplay join code</strong> instead. The code is shown next to Launch once the world is running. Requires a restart to take effect.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="settingsCrossplayToggle" ${crossplayChecked} onchange="syncCrossplayWarning()">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                            <!--
                                Shown only for a MODDED world with crossplay on. Not a
                                description under the label: the operator has just turned on a
                                switch whose cost lands on players they cannot see, and the one
                                thing they need to know is that console players will be running
                                NO mods. Kept out of the row so it cannot be read as a caption
                                for the switch's label.
                            -->
                            <div class="pv-callout pv-callout-warning" id="crossplayModdedWarning" style="display:none;">
                                <strong>This world is modded and crossplay is on.</strong>
                                Only Steam players can load mods. Xbox, PlayStation and Nintendo Switch players
                                <em>can join</em>, but BepInEx cannot run on those platforms &mdash; they will be
                                playing unmodded against a modded server. Whether that works at all depends on
                                which mods you load: server-side mods are fine, but anything that adds items,
                                creatures or recipes, or changes the network protocol, can make the game
                                unplayable or crash them on join. <strong>Use mods sparingly in this
                                configuration.</strong> Server-side networking mods, commonly run to improve
                                playability for a full server on high-latency connections, are a good fit.
                            </div>
                        </div>
                    </div>
                    <!--
                        Shown on ANY world as of 2.53. This whole block used to be hidden
                        unless "Vanilla world" was on, because startWorld.sh ignored password
                        and listing for a modded world and showing settings the engine throws
                        away is worse than not offering them.

                        What changed is the Companion. A modded world's password had nowhere to
                        go: the client cannot answer Valheim's password prompt, so the player
                        would have been asked for something the UI had never shown them. The
                        Companion pre-fills it from field 2 of the launch payload, so Launch
                        joins without a prompt and the password composes with CITIZENS instead
                        of replacing it.

                        The id is left as vanillaOptionsBlock deliberately -- it is referenced
                        from the settings JS below, and renaming it across every reference is a
                        bigger change than this comment.
                    -->
                    <div class="pv-section" id="vanillaOptionsBlock">
                        <h6 class="pv-section-title">Server Access</h6>
                        <div class="pv-panel">
                            <div class="pv-row pv-row-stack">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Server Password</span>
                                    <span class="pv-row-desc">Optional. Leave it blank and anyone who can reach the server may join &mdash; but a world with no password cannot be listed in the server browser. At least 5 characters. It cannot contain a question mark, and it cannot appear inside the world name or the world seed &mdash; Valheim refuses to start a listed server in any of those cases.</span>
                                    <span class="pv-row-desc" id="settingsPasswordModdedNote" style="display:none;">On a modded world, players who join with the <strong>Launch</strong> button never see a password prompt &mdash; the PhValheim Companion fills it in for them. Anyone joining by address or join code needs it by hand. Changing it requires a restart, and players need the world&rsquo;s payload again.</span>
                                </div>
                                <div class="pv-row-control" style="width: 100%;">
                                    <input type="text" id="settingsWorldPassword" class="form-control pv-input" style="font-family: var(--font-mono);" value="${worldPassword.replace(/"/g, '&quot;')}" placeholder="(no password)" oninput="syncListedAvailability()">
                                </div>
                            </div>
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Show password on public UI</span>
                                    <span class="pv-row-desc">When off, the password row is removed from the world card entirely. Players joining by hand will need it from you another way.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="settingsPasswordPublicToggle" ${passwordPublicChecked}>
                                    <span class="slider round"></span>
                                </label>
                            </div>
                            <div class="pv-row" id="settingsListedRow">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">List in server browser</span>
                                    <span class="pv-row-desc">Publish to the public Valheim community server list. The CITIZENS access list still applies &mdash; Valheim enforces it server-side, so a listed world with a restricted list is advertised to everyone and joinable only by the players on it.</span>
                                    <span class="pv-row-desc" id="settingsListedBlocked" style="display:none; color: var(--warning, #fbbf24);">Unavailable without a password &mdash; Valheim refuses to start a listed server that has none (&ldquo;bad password: the password is too short&rdquo;). Set one above to enable this.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="settingsListedToggle" ${listedChecked}>
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="pv-section">
                        <h6 class="pv-section-title">Player Count</h6>
                        <div class="pv-panel">
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Show players on the public page</span>
                                    <span class="pv-row-desc">Display how many people are on this world to anyone who can see its card. The admin UI always shows the count regardless of this setting.</span>
                                    <span class="pv-row-desc">The count is reported by the PhValheim Companion running on this world&rsquo;s server and refreshed every two minutes. A vanilla world runs no Companion and shows no count.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="opt-showPlayersPublic">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                    </div>
                    <div class="pv-section">
                        <h6 class="pv-section-title">Steam overlay</h6>
                        <label for="settingsOverlay">Overlay preference for this world</label>
                        <select id="settingsOverlay" class="form-control pv-input">
                            <option value="inherit" ${options.overlay?.override == null ? 'selected' : ''}>Use server setting (${options.overlay?.serverDisabled ? 'disabled' : 'enabled'})</option>
                            <option value="0" ${options.overlay?.override === 0 ? 'selected' : ''}>Enabled</option>
                            <option value="1" ${options.overlay?.override === 1 ? 'selected' : ''}>Disabled</option>
                        </select>
                        <p class="pv-field-hint">Optional troubleshooting for hangs or lockups. Requires PhValheim Client 2.0.18 or newer for modded Linux launches. Other platforms and vanilla launches use Steam's own overlay settings. Applies on the next client launch, without a server restart.</p>
                    </div>
                    <div class="pv-section">
                        <h6 class="pv-section-title">Custom Launch Parameters</h6>
                        <div class="pv-panel" style="padding: 0.9rem;">
                            <label class="pv-field-label" for="settingsLaunchParams">Appended to the Valheim server command line, after everything PhValheim generates.</label>
                            <input type="text" id="settingsLaunchParams" class="form-control pv-input" style="font-family: var(--font-mono);" value="${launchParams.replace(/"/g, '&quot;')}" placeholder="-saveinterval 900">
                            <span class="pv-field-hint">An invalid value stops the world booting, with the reason only in the world log.</span>
                        </div>
                    </div>
                    <div class="pv-actions">
                        <p class="pv-section-hint pv-actions-hint">World launch options need a world restart. The overlay setting applies on the next client launch.</p>
                        <span class="pv-status" id="settingsOptionsSaveStatus"></span>
                        <button class="action-btn success" onclick="saveWorldOptions()">Save World Options</button>
                    </div>
                    </div>

                    <!-- Access Tab -->
                    <div class="settings-tab-pane" id="accessTab" style="display:none;">
                    <!-- This comes FIRST because it decides whether the Citizens list is
                         consulted at all. Reading the list, then finding out underneath
                         that it is switched off, was backwards. -->
                    <div class="pv-section">
                        <h6 class="pv-section-title">World Access</h6>
                        <div class="pv-panel">
                            <div class="pv-row">
                                <div class="pv-row-text">
                                    <span class="pv-row-label">Use Access List</span>
                                    <span class="pv-row-desc">Only the players on the Citizens list below may join this world. Switch this off to let anyone in &mdash; the list is kept, not cleared, and comes back when you switch it on again.</span>
                                </div>
                                <label class="switch pv-row-control">
                                    <input type="checkbox" id="settingsAccessListToggle" ${useAccessList} onchange="toggleAccessCitizens(this.checked)">
                                    <span class="slider round"></span>
                                </label>
                            </div>
                        </div>
                        <!-- This needs its OWN save. It used to share the Citizens one,
                             which is why that button had to stay on screen after the
                             editor hid -- a lone save button with nothing above it that
                             answered "Citizens saved." -->
                        <div class="pv-actions">
                            <span class="pv-status" id="settingsAccessSaveStatus"></span>
                            <button class="action-btn success" onclick="saveAccessPublic()">Save Access</button>
                        </div>
                    </div>
                    <!-- The one copy of the ID help, above all three lists. -->
                    ${idHelpDisclosure}

                    <!-- The textarea stays in the DOM while hidden so both save paths
                         round-trip the list instead of posting an empty one and wiping it. -->
                    <div class="pv-section" id="settingsCitizensBlock" style="display: ${citizens.public ? 'none' : 'block'};">
                        <h6 class="pv-section-title">Citizens <span class="pv-count" id="citizensCount">${idCount(citizensText)}</span></h6>
                        <p class="pv-field-hint" style="margin-bottom: 0.6rem;">Only these players may join this world. ${idExample}</p>
                        <textarea id="settingsCitizensTextarea" class="form-control pv-list-area" style="min-height: 150px;" oninput="updateAccessCount('citizens')">${citizensText}</textarea>
                        <!-- INSIDE the block: these belong to the Citizens editor and go
                             away with it. A lone save button answering "Citizens saved."
                             for a list that was no longer on screen is what this fixed. -->
                        <div class="pv-list-actions">
                            <button type="button" class="action-btn pv-list-lookup" onclick="openSteamIdLookup('settingsCitizensTextarea')">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-right: 0.375rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                </svg>
                                Look Up SteamID
                            </button>
                            <button class="action-btn success" onclick="saveSettingsCitizens()">Save Citizens</button>
                        </div>
                        <div id="settingsCitizensSaveStatus" class="pv-list-status"></div>
                    </div>

                    <div class="pv-section">
                        <h6 class="pv-section-title">Admins <span class="pv-count" id="adminsCount">${idCount(adminsText)}</span></h6>
                        <p class="pv-field-hint" style="margin-bottom: 0.6rem;">These players can use in-game admin commands. ${idExample}<br>Anyone already connected keeps their previous admin status until they reconnect.</p>
                        <textarea id="settingsAdminsTextarea" class="form-control pv-list-area" oninput="updateAccessCount('admins')">${adminsText}</textarea>
                        <div class="pv-list-actions">
                            <button type="button" class="action-btn pv-list-lookup" onclick="openSteamIdLookup('settingsAdminsTextarea')">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-right: 0.375rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                </svg>
                                Look Up SteamID
                            </button>
                            <button class="action-btn success" onclick="saveSettingsAdmins()">Save Admins</button>
                        </div>
                        <div id="settingsAdminsSaveStatus" class="pv-list-status"></div>
                    </div>

                    <div class="pv-section">
                        <h6 class="pv-section-title">Banned <span class="pv-count" id="bannedCount">${idCount(bannedText)}</span></h6>
                        <!-- The one list here that locks people out. It gets a warning line
                             rather than a red panel -- tinting the whole section would
                             compete with the danger save button for the same signal. -->
                        <p class="pv-warn">A ban applies <strong>even when the access list is switched off</strong>, and takes effect without a restart.</p>
                        <p class="pv-field-hint" style="margin-bottom: 0.6rem;">These players cannot join this world. ${idExample}</p>
                        <textarea id="settingsBannedTextarea" class="form-control pv-list-area" oninput="updateAccessCount('banned')">${bannedText}</textarea>
                        <div class="pv-list-actions">
                            <button type="button" class="action-btn pv-list-lookup" onclick="openSteamIdLookup('settingsBannedTextarea')">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="margin-right: 0.375rem;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                                </svg>
                                Look Up SteamID
                            </button>
                            <button class="action-btn danger" onclick="saveSettingsBanned()">Save Banned</button>
                        </div>
                        <div id="settingsBannedSaveStatus" class="pv-list-status"></div>
                    </div>
                    </div>

                    <!-- Updates Tab (2.47, issue #87) -->
                    <div class="settings-tab-pane" id="updatesTab" style="display:none;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
                            <div style="display:flex;gap:0.5rem;">
                                <button class="action-btn" id="auCheckBtn" style="padding:0.3rem 0.75rem;font-size:0.8rem" onclick="checkWorldUpdates('${worldName}')">Check Now</button>
                                <button class="action-btn" id="auRecheckBtn" style="padding:0.3rem 0.75rem;font-size:0.8rem" title="Ignore the cached published build and ask Steam again. Takes about half a minute." onclick="checkWorldUpdates('${worldName}', true)">Re-check Steam</button>
                                <button class="action-btn success" id="auUpdateBtn" style="padding:0.3rem 0.75rem;font-size:0.8rem" onclick="confirmUpdateNow('${worldName}')">Update Now</button>
                            </div>
                            <div id="updateActionStatus" style="font-size:0.8rem;"></div>
                        </div>

                        <div id="au-status" style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem 1rem;margin-bottom:1rem;font-size:0.85rem;">
                            <div style="color:var(--text-muted);">Loading&hellip;</div>
                        </div>

                        <details style="margin-bottom:1rem;background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem 1rem;">
                            <summary style="cursor:pointer;font-size:0.85rem;font-weight:600;color:var(--text-secondary);user-select:none;">Per-World Update Settings</summary>
                            <div style="margin-top:0.75rem;">
                                <!-- The second of the two places auto-updates can be switched on, so it
                                     says the same as the Server Settings modal (2.58: the count is the
                                     Companion's; a vanilla world has none and needs a schedule). -->
                                <div style="font-size:0.7rem;color:var(--text-muted);line-height:1.5;margin-bottom:0.75rem;">
                                    This world is updated automatically only once the PhValheim Companion on its
                                    server has reported <b>zero</b> players for the Quiet For period. A world whose
                                    count never clears waits instead of restarting; &ldquo;If players never leave&rdquo;
                                    puts a ceiling on that wait. A vanilla world runs no Companion and is never seen
                                    as quiet &mdash; give it a window and &ldquo;Update anyway&rdquo; instead.
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.75rem;">
                                    <div>
                                        <span style="font-size:0.85rem;">Use Global Defaults</span>
                                        <small style="display:block;color:var(--text-muted);font-size:0.7rem;">When enabled, this world uses the server-wide update settings.</small>
                                    </div>
                                    <label class="switch"><input type="checkbox" id="au-useGlobal" checked onchange="document.getElementById('au-overrideFields').style.display=this.checked?'none':'block'"><span class="slider round"></span></label>
                                </div>
                                <div id="au-overrideFields" style="display:none;">
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Automatic Updates <span class="backup-info-icon" data-tip="BETA. When on, this world is updated on its own once it has recently reported zero players. When off (the default), nothing is applied automatically and you can still use Update Now.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="au-mode">
                                                <option value="0">Off (default)</option>
                                                <option value="1">On (beta)</option>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">What To Update <span class="backup-info-icon" data-tip="Pinned mods are never updated, whichever option you choose.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="au-scope">
                                                <option value="both">Game and mods</option>
                                                <option value="game">Game only</option>
                                                <option value="mods">Mods only</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Quiet For (min) <span class="backup-info-icon" data-tip="How long a world must show no players before it is updated. The count is refreshed every two minutes, so values under a few minutes are unreliable.">&#9432;</span></label>
                                            <input type="number" min="5" max="1440" class="form-control form-control-sm" id="au-idleMinutes" value="30" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Max Wait (hours) <span class="backup-info-icon" data-tip="How long to keep waiting for a world to go quiet before falling back to the choice below.">&#9432;</span></label>
                                            <input type="number" min="1" max="720" class="form-control form-control-sm" id="au-maxWaitHours" value="24" style="font-family:var(--font-mono)">
                                        </div>
                                    </div>
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">After Max Wait <span class="backup-info-icon" data-tip="Keep waiting never interrupts anyone: a world that is always busy is simply never updated. Update anyway will restart the world with players connected.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="au-onTimeout">
                                                <option value="wait">Keep waiting</option>
                                                <option value="force">Update anyway</option>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Back Up First <span class="backup-info-icon" data-tip="Take a backup before stopping the world. If the backup fails the update is abandoned and nothing is changed.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="au-backupFirst">
                                                <option value="1">Yes</option>
                                                <option value="0">No</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Window Start (hour) <span class="backup-info-icon" data-tip="Server-local hour, 0-23. Leave at -1 to allow updates at any time of day.">&#9432;</span></label>
                                            <input type="number" min="-1" max="23" class="form-control form-control-sm" id="au-windowStart" value="-1" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Window Length (hours) <span class="backup-info-icon" data-tip="How many hours the window lasts. 0 means no window.">&#9432;</span></label>
                                            <input type="number" min="0" max="24" class="form-control form-control-sm" id="au-windowHours" value="0" style="font-family:var(--font-mono)">
                                        </div>
                                    </div>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;margin-top:0.75rem;">
                                    <div id="auSettingsStatus" style="font-size:0.8rem;"></div>
                                    <button class="action-btn success" style="padding:0.3rem 1rem;font-size:0.8rem" onclick="saveWorldUpdateSettings('${worldName}')">Save</button>
                                </div>
                            </div>
                        </details>
                    </div>

                    <!-- Backups Tab -->
                    <div class="settings-tab-pane" id="backupsTab" style="display:none;">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
                            <div style="display:flex;gap:0.5rem;">
                                <button class="action-btn success" style="padding:0.3rem 0.75rem;font-size:0.8rem" onclick="confirmCreateBackup('${worldName}')">Start Manual Backup</button>
                                <button class="action-btn danger" style="padding:0.3rem 0.75rem;font-size:0.8rem" onclick="deleteSelectedBackups()">Delete Selected</button>
                            </div>
                            <div id="backupActionStatus" style="font-size:0.8rem;"></div>
                        </div>

                        <details style="margin-bottom:1rem;background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem 1rem;">
                            <summary style="cursor:pointer;font-size:0.85rem;font-weight:600;color:var(--text-secondary);user-select:none;">Per-World Backup Settings</summary>
                            <div style="margin-top:0.75rem;">
                                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:0.75rem;">
                                    <div>
                                        <span style="font-size:0.85rem;">Use Global Defaults</span>
                                        <small style="display:block;color:var(--text-muted);font-size:0.7rem;">When enabled, this world uses the server-wide backup settings.</small>
                                    </div>
                                    <label class="switch"><input type="checkbox" id="bk-useGlobal" checked onchange="document.getElementById('bk-overrideFields').style.display=this.checked?'none':'block'"><span class="slider round"></span></label>
                                </div>
                                <div id="bk-overrideFields" style="display:none;">
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Interval (min) <span class="backup-info-icon" data-tip="How often scheduled backups run for this world. Backups only trigger when conditions are met.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-interval" value="30" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Require Activity <span class="backup-info-icon" data-tip="When enabled, backups only occur if players have connected since the last backup.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="bk-requireActivity">
                                                <option value="1" selected>Yes</option>
                                                <option value="0">No</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="row mb-2">
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Compression <span class="backup-info-icon" data-tip="Compression algorithm for this world's backups. 'none' stores as uncompressed tar. Gzip is widely compatible. Zstd is faster with better ratios.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="bk-compression">
                                                <option value="none">None</option>
                                                <option value="gzip">Gzip</option>
                                                <option value="zstd">Zstd</option>
                                            </select>
                                        </div>
                                        <div class="col-6">
                                            <label style="font-size:0.75rem;color:var(--text-secondary)">Compression Schedule <span class="backup-info-icon" data-tip="Hour (0-23) to run deferred compression, or Immediate to compress right after backup. Only applies if compression is not 'none'.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="bk-compressionHour">
                                                <option value="-1">Immediate</option>
                                                ${Array.from({length:24}, (_,i) => '<option value="'+i+'">'+String(i).padStart(2,'0')+':00</option>').join('')}
                                            </select>
                                        </div>
                                    </div>
                                    <div style="font-size:0.7rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.35rem;">Performance Tuning</div>
                                    <div class="row mb-2">
                                        <div class="col-4">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">CPU Priority <span class="backup-info-icon" data-tip="CPU scheduling priority. Higher nice value = lower priority = less impact on players.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="bk-cpuPriority">
                                                <option value="0">Normal (0)</option>
                                                <option value="10" selected>Low (10)</option>
                                                <option value="19">Lowest (19)</option>
                                            </select>
                                        </div>
                                        <div class="col-4">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">I/O Priority <span class="backup-info-icon" data-tip="Disk I/O class. Idle = backups only use disk when game server isn't reading/writing.">&#9432;</span></label>
                                            <select class="form-control form-control-sm" id="bk-ioPriority">
                                                <option value="normal">Normal</option>
                                                <option value="low" selected>Low</option>
                                                <option value="idle">Idle</option>
                                            </select>
                                        </div>
                                        <div class="col-4">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">Comp. Level <span class="backup-info-icon" data-tip="Compression level (0=default). Lower = faster, higher = smaller files but more CPU.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-compressionLevel" value="0" min="0" max="19" style="font-family:var(--font-mono)">
                                        </div>
                                    </div>
                                    <div style="font-size:0.7rem;font-weight:600;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.35rem;">Retention Override</div>
                                    <div class="row mb-2">
                                        <div class="col-3">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">All (hrs) <span class="backup-info-icon" data-tip="Keep every backup created within this many hours. Default: 24 hours.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-retainAllHours" value="24" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-3">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">Daily (days) <span class="backup-info-icon" data-tip="After the keep-all window, retain one backup per day for this many days. Default: 7 days.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-retainDailyDays" value="7" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-3">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">Weekly (days) <span class="backup-info-icon" data-tip="After the daily tier, retain one backup per week for this many days. Default: 30 days.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-retainWeeklyDays" value="30" style="font-family:var(--font-mono)">
                                        </div>
                                        <div class="col-3">
                                            <label style="font-size:0.7rem;color:var(--text-secondary)">Monthly (mo) <span class="backup-info-icon" data-tip="After the weekly tier, retain one backup per month for this many months. Default: 6 months.">&#9432;</span></label>
                                            <input type="number" class="form-control form-control-sm" id="bk-retainMonthlyMonths" value="6" style="font-family:var(--font-mono)">
                                        </div>
                                    </div>
                                </div>
                                <div style="display:flex;gap:0.75rem;justify-content:flex-end;padding-top:0.75rem;border-top:1px solid var(--border-light);">
                                    <button class="action-btn success" style="padding:0.3rem 0.75rem;font-size:0.8rem" onclick="saveWorldBackupSettings('${worldName}')">Save Backup Settings</button>
                                </div>
                                <div id="bkSettingsStatus" style="text-align:center;margin-top:0.5rem;font-size:0.8rem;"></div>
                            </div>
                        </details>

                        <div id="backupsList">
                            <div style="text-align:center;padding:2rem;color:var(--text-muted)">Switch to this tab to load backups</div>
                        </div>
                    </div>
                `;

                // After the body exists, so "Take me to Access" has a tab bar to switch to.
                maybeWarnEmptyAccessList(worldName, citizens);
                // And so the listing toggle reflects the password the world ALREADY has, not
                // just what gets typed afterwards. Opening the modal on a passwordless world
                // has to show the toggle blocked straight away.
                syncListedAvailability();
                // Same reason -- and this one matters on OPEN, not just on change: a world
                // that is already modded+crossplay must show the console-mods warning the
                // moment its settings are looked at, without anyone touching a switch.
                syncCrossplayWarning();
                // Same again: the Companion fills-in-the-password note has to be right on
                // open, because a modded world shows it and a vanilla one must not.
                syncModdedPasswordNote();
                // Same reason: the Options tab's "show players publicly" switch and the
                // Updates tab's fields only exist once the body above has been written.
                loadWorldUpdateSettings(worldName);
            } else {
                document.getElementById('settingsModalBody').innerHTML = '<div style="text-align: center; padding: 2rem; color: var(--danger);">Error loading settings</div>';
            }
        } catch (error) {
            document.getElementById('settingsModalBody').innerHTML = '<div style="text-align: center; padding: 2rem; color: var(--danger);">Error loading settings</div>';
        }
    }

    // Password and listing apply to ANY world as of 2.53, so this no longer hides the Server
    // Access block -- it stays on screen for a modded world too, and startWorld.sh now honours
    // both. The function is kept because the Vanilla switch still has two dependants: the
    // crossplay modded-only warning, and the Companion note under the password field.
    //
    // It is called from the switch's onchange and must stay callable, so do not inline it.
    function toggleVanillaFields(checked) {
        syncCrossplayWarning();
        syncModdedPasswordNote();
    }

    // The Launch-button-fills-it-in note, shown only for a MODDED world. On a vanilla world
    // there is no BepInEx, so no Companion, so nothing can pre-fill the password and the note
    // would be a promise the world cannot keep.
    //
    // Driven from the switch rather than set when the modal is built, for the same reason as
    // syncCrossplayWarning(): the operator can flip Vanilla before saving, and a note that
    // only describes the state the modal opened in is wrong exactly when it matters.
    function syncModdedPasswordNote() {
        const note = document.getElementById('settingsPasswordModdedNote');
        if (!note) return;
        const vanillaToggle = document.getElementById('settingsVanillaToggle');
        const isModded = vanillaToggle ? !vanillaToggle.checked : false;
        note.style.display = isModded ? '' : 'none';
    }

    // The console-players-cannot-load-mods warning, shown only when BOTH are true: the world
    // is modded and crossplay is on. Driven from the two switches rather than set once when
    // the modal is built, because either can be flipped before Save and the warning has to
    // follow -- a warning that only reflects the state the modal OPENED in is worse than none,
    // since it is then wrong exactly when the operator is making the change it warns about.
    function syncCrossplayWarning() {
        const warning = document.getElementById('crossplayModdedWarning');
        if (!warning) return;

        const vanillaToggle = document.getElementById('settingsVanillaToggle');
        const crossplayToggle = document.getElementById('settingsCrossplayToggle');
        // Missing elements mean the modal body is not built yet. Default to hidden rather
        // than shown: guessing wrong in the loud direction trains people to ignore it.
        const isModded = vanillaToggle ? !vanillaToggle.checked : false;
        const isCrossplay = crossplayToggle ? crossplayToggle.checked : false;

        warning.style.display = (isModded && isCrossplay) ? '' : 'none';

        // Deliberately does NOT touch the listing row. Crossplay has no bearing on whether a
        // world can be listed -- 2.53 wrongly made it a blocker and this function called
        // syncListedAvailability() to keep the two in step. Listing depends on the password
        // alone, so the password field is the only thing that drives that row.
    }

    // A public world does not consult permittedlist.txt at all, so showing an editor for
    // it invites someone to curate a list that has no effect. Hide the EDITOR only --
    // the textarea stays in the DOM, so saveSettingsCitizens() still posts the existing
    // list back and the ids survive a trip through public and out again.
    // ON means the access list is enforced, so the Citizens editor belongs on screen.
    // That is the opposite of the stored worlds.public flag -- see saveAccessPublic().
    function toggleAccessCitizens(useAccessList) {
        const block = document.getElementById('settingsCitizensBlock');
        if (block) block.style.display = useAccessList ? 'block' : 'none';
    }

    // Keeps the count in a list heading honest while the admin types. Blank lines do
    // not count -- the engine ignores them, so counting them would overstate the list.
    function updateAccessCount(which) {
        const areas = {
            citizens: ['settingsCitizensTextarea', 'citizensCount'],
            admins:   ['settingsAdminsTextarea',   'adminsCount'],
            banned:   ['settingsBannedTextarea',   'bannedCount']
        };
        const pair = areas[which];
        if (!pair) return;
        const ta = document.getElementById(pair[0]);
        const badge = document.getElementById(pair[1]);
        if (!ta || !badge) return;
        badge.textContent = ta.value.split('\n').filter(l => l.trim() !== '').length;
    }

    async function saveWorldOptions() {
        const statusEl = document.getElementById('settingsOptionsSaveStatus');
        statusEl.innerHTML = '<span style="color: var(--text-secondary);">Saving...</span>';

        try {
            const response = await fetch('adminAPI.php?action=saveWorldOptions', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    world: currentSettingsWorld,
                    vanilla: document.getElementById('settingsVanillaToggle').checked ? 1 : 0,
                    password: document.getElementById('settingsWorldPassword').value,
                    crossplay: document.getElementById('settingsCrossplayToggle').checked ? 1 : 0,
                    listed: document.getElementById('settingsListedToggle').checked ? 1 : 0,
                    passwordPublic: document.getElementById('settingsPasswordPublicToggle').checked ? 1 : 0,
                    disableSteamOverlay: document.getElementById('settingsOverlay').value === 'inherit' ? null : Number(document.getElementById('settingsOverlay').value),
                    launchParams: document.getElementById('settingsLaunchParams').value
                })
            });
            const data = await response.json();

            // show_players_public lives on the auto-update settings endpoint, which is where
            // its column is allow-listed. Saved alongside rather than inside saveWorldOptions
            // so there is exactly one writer for that column.
            const pub = document.getElementById('opt-showPlayersPublic');
            if (pub) {
                await fetch('adminAPI.php?action=saveWorldAutoUpdateSettings', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        world: currentSettingsWorld,
                        settings: { show_players_public: pub.checked ? 1 : 0 }
                    })
                });
            }

            if (data.success) {
                statusEl.innerHTML = `<span style="color: var(--success);">${data.message || 'Saved successfully!'}</span>`;
                // Flipping vanilla changes whether Edit Mods is available on the world
                // row, so the dashboard behind the modal is now stale. Refresh it.
                if (typeof fetchWorldStatus === 'function') { fetchWorldStatus(); }
                setTimeout(() => { statusEl.innerHTML = ''; }, 6000);
            } else {
                statusEl.innerHTML = `<span style="color: var(--danger);">Error: ${data.error || 'Failed to save'}</span>`;
            }
        } catch (error) {
            statusEl.innerHTML = '<span style="color: var(--danger);">Error saving world options</span>';
        }
    }

    async function saveSettingsBanned() {
        const statusEl = document.getElementById('settingsBannedSaveStatus');
        statusEl.innerHTML = '<span style="color: var(--text-secondary);">Saving...</span>';

        try {
            const response = await fetch('adminAPI.php?action=saveBanned', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    world: currentSettingsWorld,
                    banned: document.getElementById('settingsBannedTextarea').value
                })
            });
            const data = await response.json();

            if (data.success) {
                statusEl.innerHTML = `<span style="color: var(--success);">${data.message || 'Saved successfully!'}</span>`;
                setTimeout(() => { statusEl.innerHTML = ''; }, 4000);
            } else {
                statusEl.innerHTML = `<span style="color: var(--danger);">Error: ${data.error || 'Failed to save'}</span>`;
            }
        } catch (error) {
            statusEl.innerHTML = '<span style="color: var(--danger);">Error saving banned list</span>';
        }
    }

    async function saveSettingsAdmins() {
        const statusEl = document.getElementById('settingsAdminsSaveStatus');
        statusEl.innerHTML = '<span style="color: var(--text-secondary);">Saving...</span>';

        try {
            const response = await fetch('adminAPI.php?action=saveAdmins', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    world: currentSettingsWorld,
                    admins: document.getElementById('settingsAdminsTextarea').value
                })
            });
            const data = await response.json();

            if (data.success) {
                statusEl.innerHTML = `<span style="color: var(--success);">${data.message || 'Saved successfully!'}</span>`;
                setTimeout(() => { statusEl.innerHTML = ''; }, 4000);
            } else {
                statusEl.innerHTML = `<span style="color: var(--danger);">Error: ${data.error || 'Failed to save'}</span>`;
            }
        } catch (error) {
            statusEl.innerHTML = '<span style="color: var(--danger);">Error saving admins</span>';
        }
    }

    async function saveSettingsCitizens() {
        const citizens = document.getElementById('settingsCitizensTextarea').value;
        // Switch ON = list enforced = NOT public. The column stores the inverse.
        const isPublic = document.getElementById('settingsAccessListToggle').checked ? 0 : 1;
        const statusEl = document.getElementById('settingsCitizensSaveStatus');

        statusEl.innerHTML = '<span style="color: var(--text-secondary);">Saving...</span>';

        try {
            const response = await fetch('adminAPI.php?action=saveCitizens', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    world: currentSettingsWorld,
                    citizens: citizens,
                    public: isPublic
                })
            });
            const data = await response.json();

            if (data.success) {
                statusEl.innerHTML = `<span style="color: var(--success);">${data.message || 'Saved successfully!'}</span>`;
                setTimeout(() => { statusEl.innerHTML = ''; }, 4000);
            } else {
                statusEl.innerHTML = `<span style="color: var(--danger);">Error: ${data.error || 'Failed to save'}</span>`;
            }
        } catch (error) {
            statusEl.innerHTML = '<span style="color: var(--danger);">Error saving citizens</span>';
        }
    }

    // Saves the access-list flag on its own. It posts the citizens textarea UNCHANGED
    // alongside it -- saveCitizens writes both columns, so sending an empty list here
    // would wipe the ids the moment someone switched the list off.
    async function saveAccessPublic() {
        const ta = document.getElementById('settingsCitizensTextarea');
        // "Use Access List" ON means the list is enforced, which is worlds.public = 0.
        const isPublic = document.getElementById('settingsAccessListToggle').checked ? 0 : 1;
        const statusEl = document.getElementById('settingsAccessSaveStatus');

        statusEl.innerHTML = '<span style="color: var(--text-secondary);">Saving...</span>';

        try {
            const response = await fetch('adminAPI.php?action=saveCitizens', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    world: currentSettingsWorld,
                    citizens: ta ? ta.value : '',
                    public: isPublic
                })
            });
            const data = await response.json();

            if (data.success) {
                statusEl.innerHTML = `<span style="color: var(--success);">${isPublic ? 'Access list off &mdash; anyone may join.' : 'Access list on &mdash; Citizens only.'}</span>`;
                setTimeout(() => { statusEl.innerHTML = ''; }, 4000);
            } else {
                statusEl.innerHTML = `<span style="color: var(--danger);">Error: ${data.error || 'Failed to save'}</span>`;
            }
        } catch (error) {
            statusEl.innerHTML = '<span style="color: var(--danger);">Error saving world access</span>';
        }
    }

    function closeSettingsModal(event) {
        if (!event || event.target === document.getElementById('settingsModalOverlay')) {
            document.getElementById('settingsModalOverlay').classList.remove('show');
        }
    }

    function toggleHideSeed(worldName, checked) {
        const value = checked ? 1 : 0;
        fetch(`setters.php?type=hideseed&value=${value}&worldName=${encodeURIComponent(worldName)}`);
    }

    // Sidebar collapse toggle
    function toggleSidebarCollapse() {
        const layout = document.querySelector('.admin-layout');
        layout.classList.toggle('sidebar-collapsed');
        localStorage.setItem('sidebarCollapsed', layout.classList.contains('sidebar-collapsed') ? '1' : '0');
    }

    // Restore sidebar state on page load
    (function() {
        if (localStorage.getItem('sidebarCollapsed') === '1') {
            document.querySelector('.admin-layout').classList.add('sidebar-collapsed');
        }
    })();

    // Sync & Maintenance status polling
    // ---------------------------------------------------------------- mod catalogue sync
    //
    // Two cadences on purpose. An idle catalogue changes at most hourly, so polling it
    // every two seconds would be the same defeated-throttle request storm that made
    // /api/state cost 474ms in 2.36. While a sync is actually RUNNING the phase and
    // counts move, so the panel tightens to 2s and drops back the moment it finishes.
    const MODSYNC_IDLE_POLL = 30000;
    const MODSYNC_ACTIVE_POLL = 2000;
    let modSyncTimer = null;
    let modSyncPollMs = MODSYNC_IDLE_POLL;

    function fmtBytesMS(n) {
        n = parseInt(n, 10) || 0;
        if (!n) return '0 B';
        if (n < 1024) return n + ' B';
        if (n < 1048576) return (n / 1024).toFixed(0) + ' KB';
        if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
        return (n / 1073741824).toFixed(2) + ' GB';
    }

    function fmtDuration(ms) {
        ms = parseInt(ms, 10) || 0;
        if (ms < 1000) return ms + ' ms';
        if (ms < 60000) return (ms / 1000).toFixed(1) + ' s';
        return Math.floor(ms / 60000) + 'm ' + Math.round((ms % 60000) / 1000) + 's';
    }

    // A delta is only meaningful next to the run it is being compared with, so the
    // previous run's number is shown rather than just an arrow.
    function deltaSpan(now, before) {
        const a = parseInt(now, 10) || 0, b = parseInt(before, 10) || 0;
        if (a === b) return '';
        const d = a - b;
        const cls = d > 0 ? 'ms-up' : 'ms-down';
        return ` <span class="${cls}">${d > 0 ? '+' : ''}${d}</span>`;
    }

    const MODSYNC_STATUS_CLASS = {
        ok: 'ms-ok', unchanged: 'ms-idle', running: 'ms-run',
        error: 'ms-err', stopped: 'ms-warn', stale: 'ms-warn', disabled: 'ms-idle'
    };

    function renderVibesLibrary(v) {
        const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const count = value => Math.max(0, Number(value) || 0).toLocaleString();
        if (!v?.available) return `<div class="ms-src vibes-library"><div class="ms-head"><span class="src-pill src-vibes">HUGIN’S VIBES</span><span class="ms-state ms-warn">Unavailable</span></div><p>${esc(v?.detail || 'Local library status unavailable.')}</p><a href="hugins_vibes.php" target="_blank">Open Hugin’s Vibes →</a></div>`;
        const label = !v.installed ? 'Not installed' : v.jobs?.length ? 'Working' : v.state === 'ok' ? 'Ready to build' : v.state === 'warn' ? 'Needs attention' : 'Setup needed';
        const lib = v.libs || {}, pak = v.pak || {};
        const noun = (value, one, many = one + 's') => Number(value) === 1 ? one : many;
        const harvested = lib.harvestedAt ? new Date(lib.harvestedAt) : null;
        const harvestLabel = harvested && !Number.isNaN(harvested.getTime()) ? harvested.toLocaleString() : lib.harvestedAt;
        return `<div class="ms-src vibes-library">
            <div class="ms-head"><span class="src-pill src-vibes">HUGIN’S VIBES</span><span class="ms-state ${v.state === 'ok' && v.installed ? 'ms-ok' : v.state === 'warn' ? 'ms-warn' : 'ms-idle'}">${label}</span><span class="ms-trigger">LOCAL LIBRARY</span><a class="vibes-library-open" href="hugins_vibes.php" target="_blank">Open workshop ↗</a></div>
            <div class="vibes-library-counts"><span><b>${count(v.projects)}</b> ${noun(v.projects, 'project')}</span><span><b>${count(v.mods)}</b> published ${noun(v.mods, 'mod')}</span><span><b>${count(v.versions)}</b> ${noun(v.versions, 'version')}</span><span><b>${count(v.worlds)}</b> ${noun(v.worlds, 'world')} using Vibes</span></div>
            <div class="vibes-library-tools"><span>Build Pak <b>${esc(pak.version || 'Not installed')}</b></span><span>Game references <b>${lib.ready ? count(lib.assemblies) + ' assemblies' : 'Not ready'}</b></span>${lib.gameBuild ? `<span>Steam build <b>${esc(lib.gameBuild)}</b></span>` : ''}</div>
            ${lib.harvestedAt ? `<div class="ms-note">Harvested ${esc(harvestLabel)}${lib.sourceWorld ? ' from ' + esc(lib.sourceWorld) : ''}.</div>` : ''}
            <div class="ms-note">${esc(v.detail)}</div>
            ${v.jobs?.length ? `<div class="vibes-library-jobs">${v.jobs.map(j => `<span>${esc(j.kind)} · ${esc(j.step || j.status)} · ${count(j.progress)}%</span>`).join('')}</div>` : ''}
        </div>`;
    }

    function renderModSyncSource(src, def, stats, runs, cache) {
        const r = runs || {};
        const live = r.running;
        const last = r.last;
        const prev = r.previous;
        const st = stats || { mods: 0, versions: 0 };

        const pill = `<span class="src-pill src-${def.colour}">${def.label}</span>`;

        if (!def.enabled) {
            return `<div class="ms-src ms-src-off">
                <div class="ms-head">${pill}
                    <span class="ms-state ms-idle">disabled</span></div>
                <div class="ms-note">Not synced. Its mods are hidden from the picker;
                    worlds that already selected them keep them.</div>
            </div>`;
        }

        // Running: phase + progress. The bar is driven by the engine's own phase_pct
        // rather than a spinner, so a stuck phase is visible as a stuck number.
        if (live) {
            // The log pane belongs here as much as in the idle block below. Until 2.58 only
            // the idle markup carried it, so the pane VANISHED for the whole of every sync --
            // the one time an operator wants to read it -- and reappeared, complete, when the
            // run finished. Measured in a real browser: 0 lines rendered for a 40-second run
            // while the API served 8, then 53 the moment it ended.
            const pct = parseInt(live.phase_pct, 10) || 0;
            return `<div class="ms-src ms-src-live">
                <div class="ms-head">${pill}
                    <span class="ms-state ms-run">${live.phase || 'running'}</span>
                    <span class="ms-trigger">${live.trigger_kind || ''}</span></div>
                <div class="ms-bar"><div class="ms-bar-fill" style="width:${pct}%"></div></div>
                <div class="ms-grid">
                    <span>packages</span><b>${(+live.pkgs_seen || 0).toLocaleString()}</b>
                    <span>versions</span><b>${(+live.vers_seen || 0).toLocaleString()}</b>
                    <span>fetched</span><b>${fmtBytesMS(live.bytes_fetched)}</b>
                    <span>started</span><b>${live.started || ''}</b>
                </div>
                        ${logPaneHtml(src)}
            </div>`;
        }

        const cls = MODSYNC_STATUS_CLASS[last ? last.status : 'idle'] || 'ms-idle';
        const label = last ? last.status : 'never run';

        let body;
        if (!last) {
            body = `<div class="ms-note">No sync has run yet. Use
                    <b>Sync Catalogues</b> to fetch this catalogue now.</div>`;
        } else if (last.status === 'error') {
            // The error text is shown, not hidden behind a log file. A sync that failed
            // silently is a catalogue quietly going stale.
            body = `<div class="ms-err-box">${(last.error || 'unknown error')
                        .replace(/[<>&]/g, c => ({'<':'&lt;','>':'&gt;','&':'&amp;'}[c]))}</div>`;
        } else if (last.status === 'unchanged') {
            body = `<div class="ms-note">Catalogue unchanged
                    (HTTP ${last.http_status || '—'}, ${fmtDuration(last.duration_ms)}).
                    Nothing needed rewriting.</div>`;
        } else {
            body = `<div class="ms-grid">
                <span>mods</span><b>+${+last.mods_added || 0} ~${+last.mods_updated || 0} −${+last.mods_removed || 0}${prev ? deltaSpan(last.mods_added, prev.mods_added) : ''}</b>
                <span>versions</span><b>+${+last.vers_added || 0} ~${+last.vers_updated || 0} −${+last.vers_removed || 0}</b>
                <span>fetched</span><b>${fmtBytesMS(last.bytes_fetched)}</b>
                <span>took</span><b>${fmtDuration(last.duration_ms)}${prev ? ' <span class="ms-prev">was ' + fmtDuration(prev.duration_ms) + '</span>' : ''}</b>
                <span>deps</span><b>${(+last.deps_resolved || 0).toLocaleString()} resolved${(+last.deps_unresolved) ? ', <span class="ms-warn">' + last.deps_unresolved + ' unresolved</span>' : ''}</b>
            </div>`;
        }

        // One full-width row per catalogue (2.56): identity, state, totals and the last run's
        // time on one line with the links at the right; the run's counts on the next, laid
        // across the width; then timings and the log pane.
        return `<div class="ms-src">
            <div class="ms-head">${pill}
                <span class="ms-state ${cls}">${label}</span>
                <span class="ms-trigger">${last ? (last.trigger_kind || '') : ''}</span>
                <span class="ms-totals">${st.mods.toLocaleString()} mods ·
                     ${st.versions.toLocaleString()} versions on disk</span>
                <span class="ms-when">${last ? ('finished ' + (last.finished || '')) : ''}</span>
                <span class="ms-links">
                <a class="ms-sync-one" href="#" data-sync="${src}" onclick="startModSync('${src}'); return false;"
                   title="Force a sync of this catalogue now">sync</a>
                <a class="ms-sync-one ms-log-link" href="readLog.php?logfile=modSync.log#bottom" target="_blank"
                   title="The full catalogue sync log (both catalogues write to it)">log</a></span></div>
            ${body}
            ${timingsHtml(last)}
            ${logPaneHtml(src)}
        </div>`;
    }

    // Where a slow sync spent its time. From the run's own phase_timings, so it does not
    // have to be inferred by subtracting log timestamps.
    function timingsHtml(last) {
        if (!last || !last.phase_timings) return '';
        let t;
        try { t = JSON.parse(last.phase_timings); } catch (e) { return ''; }
        const parts = Object.entries(t).filter(([, v]) => v >= 0.01);
        if (!parts.length) return '';
        const total = parts.reduce((a, [, v]) => a + v, 0) || 1;
        return '<div class="ms-timings">'
            + parts.map(([k, v]) =>
                `<span class="ms-timing" title="${k}: ${v.toFixed(2)}s">`
                + `<i style="width:${Math.max(2, (v / total) * 100).toFixed(1)}%"></i>`
                + `${k} ${v.toFixed(2)}s</span>`).join('')
            + '</div>';
    }

    // The log pane is rendered EMPTY here and filled by pollModSyncLog(). renderModSyncSource()
    // runs on every status refresh, so building the lines here would discard the operator's
    // scroll position and their show-detail choice every couple of seconds.
    function logPaneHtml(src) {
        const st = modSyncLogState[src] || (modSyncLogState[src] = {
            open: false, afterId: 0, runId: null, detail: true, lines: []
        });
        return `<div class="ms-log-wrap">
            <div class="ms-log-bar">
                <button type="button" class="ms-log-toggle" data-source="${src}">
                    <span class="ms-log-caret">${st.open ? '▾' : '▸'}</span> sync log
                    <span class="ms-log-count" id="ms-log-count-${src}"></span>
                </button>
                <label class="ms-log-detail" style="${st.open ? '' : 'display:none'}">
                    <input type="checkbox" class="ms-log-detail-cb" data-source="${src}"
                           ${st.detail ? 'checked' : ''}> per-mod detail
                </label>
            </div>
            <pre class="ms-log" id="ms-log-${src}" style="${st.open ? '' : 'display:none'}"></pre>
        </div>`;
    }

    const modSyncLogState = {};

    function renderModSyncLogLines(src) {
        const st = modSyncLogState[src];
        const el = document.getElementById('ms-log-' + src);
        if (!st || !el) return;
        const shown = st.detail ? st.lines : st.lines.filter(l => !l.detail);
        // Pinned to the bottom unless the operator has scrolled up to read something.
        const atBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 24;
        el.innerHTML = shown.length
            ? shown.map(l =>
                `<span class="msl msl-${l.level}${l.detail ? ' msl-detail' : ''}">`
                + `<span class="msl-t">${l.at}</span>`
                + escapeHtmlMs(l.message) + '</span>').join('\n')
            : '<span class="msl msl-info">no log lines for this run</span>';
        if (atBottom) el.scrollTop = el.scrollHeight;
        const c = document.getElementById('ms-log-count-' + src);
        if (c) c.textContent = shown.length ? `(${shown.length})` : '';
    }

    function escapeHtmlMs(s) {
        return String(s).replace(/[<>&]/g, c => ({ '<': '&lt;', '>': '&gt;', '&': '&amp;' }[c]));
    }

    // One poll in flight per source. The panel timer, the toggle handler and any caller of
    // refreshModSyncPanel() all poll the same state; two overlapping polls with the same
    // afterId appended the same lines twice (a 53-line run rendered as 83), and a run change
    // inside one of them emptied the lines the other was about to render -- the pane read 0
    // for the whole of a 40-second sync in a real browser (2026-10-22). A second caller now
    // waits on the poll already running instead of starting its own.
    const modSyncLogInflight = {};
    function pollModSyncLog(src) {
        const st = modSyncLogState[src];
        if (!st || !st.open) return Promise.resolve(false);
        if (modSyncLogInflight[src]) return modSyncLogInflight[src];
        modSyncLogInflight[src] = (async () => {
            try {
                // Deliberately WITHOUT runId: the server decides which run the panel should be
                // showing (the one in flight, else the newest finished one). Pinning the request
                // to the run we already know -- which the first version of this did -- means the
                // pane latches onto whatever run it saw first and never follows a later sync. The
                // symptom is a log that looks fine and quietly describes the wrong run.
                const r = await fetch('adminAPI.php?action=getModSyncLog&source='
                    + encodeURIComponent(src) + '&afterId=' + (st.runId ? st.afterId : 0));
                const d = await r.json();
                if (!d.success) return false;
                if (st.runId !== d.runId) {
                    // A different run: fetch its log from the start and swap it in WHOLE.
                    // Appending would splice two syncs into one impossibly long one; resetting
                    // the lines first and filling them after the second fetch (the previous
                    // shape) left nothing to render for a round-trip.
                    const again = await fetch('adminAPI.php?action=getModSyncLog&source='
                        + encodeURIComponent(src) + '&afterId=0&runId=' + d.runId);
                    const d2 = await again.json();
                    if (!d2.success) return !!d.running;
                    st.runId = d.runId;
                    st.lines = d2.lines;
                    st.afterId = d2.lastId;
                } else if (d.lines.length) {
                    st.lines = st.lines.concat(d.lines);
                    st.afterId = d.lastId;
                }
                renderModSyncLogLines(src);
                return !!d.running;
            } catch (e) {
                console.error('mod sync log', e);
                return false;
            } finally {
                delete modSyncLogInflight[src];
            }
        })();
        return modSyncLogInflight[src];
    }
    // Delegated: the panel is re-rendered on every status refresh, so handlers bound to the
    // buttons themselves would be lost on the first repaint.
    document.addEventListener('click', function (ev) {
        const btn = ev.target.closest && ev.target.closest('.ms-log-toggle');
        if (!btn) return;
        ev.preventDefault();
        const src = btn.dataset.source;
        const st = modSyncLogState[src] || (modSyncLogState[src] = {
            open: false, afterId: 0, runId: null, detail: true, lines: []
        });
        st.open = !st.open;
        const pane = document.getElementById('ms-log-' + src);
        const caret = btn.querySelector('.ms-log-caret');
        const detailLbl = btn.parentElement.querySelector('.ms-log-detail');
        if (pane) pane.style.display = st.open ? '' : 'none';
        if (caret) caret.textContent = st.open ? '▾' : '▸';
        if (detailLbl) detailLbl.style.display = st.open ? '' : 'none';
        if (st.open) pollModSyncLog(src).then(() => renderModSyncLogLines(src));
    });

    document.addEventListener('change', function (ev) {
        if (!ev.target.classList || !ev.target.classList.contains('ms-log-detail-cb')) return;
        const src = ev.target.dataset.source;
        if (modSyncLogState[src]) {
            modSyncLogState[src].detail = ev.target.checked;
            renderModSyncLogLines(src);
        }
    });

    // Force a sync of one catalogue without leaving the page (2.56). The link used to be a GET
    // on this page that redirected back, so every click reloaded the dashboard and dropped the
    // operator's open sync log and scroll position. The state word flips to "starting" at once;
    // the next poll (pulled forward, and tightened to the running cadence) shows the real run.
    async function startModSync(src) {
        const state = document.querySelector(`#modSyncPanel a[data-sync="${src}"]`)?.closest('.ms-src')?.querySelector('.ms-state');
        if (state) { state.textContent = 'starting'; state.className = 'ms-state ms-run'; }
        try {
            const r = await fetch('adminAPI.php?action=startModSync', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ source: src }) });
            const d = await r.json();
            if (!d.success) { if (state) { state.textContent = 'not started'; state.className = 'ms-state ms-err'; } console.error('startModSync', d.error); return; }
        } catch (e) { console.error('startModSync', e); return; }
        modSyncPollMs = MODSYNC_ACTIVE_POLL;
        if (modSyncTimer) clearInterval(modSyncTimer);
        modSyncTimer = setInterval(refreshModSyncPanel, modSyncPollMs);
        setTimeout(refreshModSyncPanel, 1500);
    }

    async function refreshModSyncPanel() {
        const el = document.getElementById('modSyncPanel');
        if (!el) return;
        let anyRunning = false;
        try {
            const res = await fetch('adminAPI.php?action=getModSyncStatus');
            const d = await res.json();
            if (!d.success) return;

            let html = '';
            (d.sources || []).forEach(def => {
                const runs = (d.runs || {})[def.key] || {};
                if (def.key === 'vibes') {
                    html += renderVibesLibrary(d.vibes);
                    if (d.vibes?.jobs?.length) anyRunning = true;
                    return;
                }
                if (runs.running) anyRunning = true;
                html += renderModSyncSource(def.key, def,
                    (d.stats || {})[def.key], runs, d.cache);
            });

            const c = d.cache || { files: 0, bytes: 0 };
            html += `<div class="ms-cache">Local mod cache:
                <b>${c.files}</b> archive${c.files === 1 ? '' : 's'},
                <b>${fmtBytesMS(c.bytes)}</b>
                <span class="ms-prev">${c.dir || ''}</span></div>`;
            el.innerHTML = html;
            // The repaint above rendered every log pane EMPTY (logPaneHtml), and until 2.58 the
            // lines came back only when the un-awaited poll below returned: one fetch round-trip
            // of blank pane on every status refresh, a blink every two seconds while a sync ran,
            // and a pane left reading "no log lines" if that fetch was slow or failed. Measured
            // in a real browser: 53 lines, 0 immediately after refresh, 53 again 400 ms later.
            // Re-render each open pane from the lines it already holds FIRST -- synchronous, no
            // network -- then pull it forward, and await the pulls so a caller that refreshes
            // (the sync-log test, a future button) sees current lines when this resolves.
            const pulls = [];
            (d.sources || []).forEach(def => {
                const st = modSyncLogState[def.key];
                if (!st || !st.open) return;
                renderModSyncLogLines(def.key);
                pulls.push(pollModSyncLog(def.key));
            });
            await Promise.all(pulls);
        } catch (e) {
            // Leave the last good render in place; blanking the panel on a transient
            // fetch failure reads as "the sync data is gone".
            console.error('mod sync status', e);
        }

        const want = anyRunning ? MODSYNC_ACTIVE_POLL : MODSYNC_IDLE_POLL;
        if (want !== modSyncPollMs || modSyncTimer === null) {
            modSyncPollMs = want;
            if (modSyncTimer) clearInterval(modSyncTimer);
            modSyncTimer = setInterval(refreshModSyncPanel, modSyncPollMs);
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        if (!isServerSettingsPage) refreshModSyncPanel();
    });

    // Initialize world resource mini charts
    function initWorldCharts() {
        document.querySelectorAll('.world-resources').forEach(container => {
            const worldName = container.dataset.world;
            const memCanvas = container.querySelector('.world-mem-chart');

            if (memCanvas) {
                const miniChartOptions = {
                    responsive: false,
                    maintainAspectRatio: false,
                    animation: { duration: 200 },
                    plugins: { legend: { display: false }, tooltip: { enabled: false } },
                    scales: {
                        x: { display: false },
                        y: { display: false, min: 0, max: 100 }
                    },
                    elements: {
                        point: { radius: 0 },
                        line: { tension: 0.3, borderWidth: 1.5 }
                    }
                };

                worldCharts[worldName] = {
                    mem: new Chart(memCanvas, {
                        type: 'line',
                        data: {
                            labels: Array(15).fill(''),
                            datasets: [{ data: [], borderColor: '#22d3ee', backgroundColor: 'rgba(34, 211, 238, 0.1)', fill: true }]
                        },
                        options: miniChartOptions
                    }),
                    memData: []
                };
            }
        });
    }

    // Update world resource charts
    function updateWorldCharts(worldStats) {
        if (!worldStats) return;

        // Which worlds this poll actually reported on. The API only returns worlds that
        // are running, so anything MISSING here has stopped -- and nothing else will ever
        // tell us that. Without the sweep below, a world that goes down (or into an
        // update) keeps its last drawn memory bar on screen indefinitely.
        const reported = new Set();

        worldStats.forEach(stat => {
            const worldName = stat.name;
            reported.add(worldName);
            const charts = worldCharts[worldName];
            if (!charts) return;

            const container = document.querySelector(`.world-resources[data-world="${worldName}"]`);
            if (!container) return;

            // Update Memory
            if (stat.mem !== undefined) {
                charts.memData.push(stat.mem);
                if (charts.memData.length > 15) charts.memData.shift();
                charts.mem.data.datasets[0].data = [...charts.memData];
                charts.mem.update('none');
                container.querySelector('.world-mem-value').textContent = stat.memFormatted || (stat.mem + '%');
            }

        });

        clearUnreportedWorlds(reported);
    }

    // Blank the resource readouts for every world the last poll did not report on.
    // Shared by the stats and health pollers so a world cannot be cleared by one and
    // left stale by the other.
    function clearUnreportedWorlds(reported) {
        document.querySelectorAll('.world-resources[data-world]').forEach(container => {
            const worldName = container.dataset.world;
            if (reported.has(worldName)) return;

            const charts = worldCharts[worldName];
            if (charts && charts.mem) {
                charts.memData.length = 0;
                charts.mem.data.datasets[0].data = [];
                charts.mem.update('none');
            }
            const memValue = container.querySelector('.world-mem-value');
            if (memValue) memValue.textContent = '—';
        });
    }

    // Update world tick health indicators
    function updateWorldHealth(healthData) {
        if (!healthData) return;

        // Same problem as the memory chart: getWorldHealth only reports worlds that are
        // running AND whose tick_stats.json is under 30s old. A world that stops -- or
        // whose plugin stops writing -- simply drops out of the payload, so its last
        // tick reading sat there looking live. Blank those first, then draw the rest.
        const reported = new Set(Object.keys(healthData));
        document.querySelectorAll('.world-resources[data-world]').forEach(container => {
            if (reported.has(container.dataset.world)) return;
            const fill = container.querySelector('.world-load-fill');
            const value = container.querySelector('.world-load-value');
            if (fill) { fill.style.width = '0%'; fill.style.backgroundColor = ''; }
            if (value) value.textContent = '—';
        });

        Object.entries(healthData).forEach(([worldName, health]) => {
            const container = document.querySelector(`.world-resources[data-world="${worldName}"]`);
            if (!container) return;

            const loadFill = container.querySelector('.world-load-fill');
            const loadValue = container.querySelector('.world-load-value');

            if (loadFill && health.tick_health_pct !== undefined) {
                // Set bar width to health percentage
                const healthPct = Math.min(health.tick_health_pct, 100);
                loadFill.style.width = healthPct + '%';

                // Color based on health threshold
                let color;
                if (healthPct >= 90) {
                    color = '#4ade80';  // green — healthy
                } else if (healthPct >= 70) {
                    color = '#fb923c';  // amber — busy
                } else {
                    color = '#f87171';  // red — lagging
                }
                loadFill.style.backgroundColor = color;
            }

            if (loadValue && health.measured_tps !== undefined) {
                // Show measured TPS
                loadValue.textContent = Math.round(health.measured_tps) + ' TPS';
            }
        });
    }

    // Fetch world stats and update charts
    async function fetchWorldStats() {
        try {
            const response = await fetch('adminAPI.php?action=getWorldStats');
            const data = await response.json();
            if (data.success && data.stats) {
                updateWorldCharts(data.stats);
            }
        } catch (error) {
            console.error('Failed to fetch world stats:', error);
        }
    }

    // Fetch world health data from plugin
    async function fetchWorldHealth() {
        try {
            const response = await fetch('adminAPI.php?action=getWorldHealth');
            const data = await response.json();
            if (data.success && data.health) {
                updateWorldHealth(data.health);
            }
        } catch (error) {
            console.error('Failed to fetch world health:', error);
        }
    }

    // Poll world stats every 3 seconds
    if (!isServerSettingsPage) setInterval(fetchWorldStats, 3000);

    // Poll world health every 5 seconds (matches plugin flush interval)
    if (!isServerSettingsPage) setInterval(fetchWorldHealth, 5000);

    // Intercept world action links (start/stop/update/delete) and use AJAX instead of page reload
    document.addEventListener('click', function(e) {
        const link = e.target.closest('a[href]');
        if (!link) return;

        const href = link.getAttribute('href');
        const actionMap = {
            'start_world': 'start',
            'stop_world': 'stop',
            'update_world': 'update',
            'delete_world': 'delete'
        };

        let matched = null;
        for (const [param, cmd] of Object.entries(actionMap)) {
            if (href && href.includes(param + '=')) {
                const url = new URL(href, window.location.origin);
                matched = { cmd: cmd, world: url.searchParams.get(param) };
                break;
            }
        }

        if (!matched) return;

        e.preventDefault();

        // Update and Delete are decided in a modal that says what will happen (2.58); the
        // modal sends the command itself. Start and Stop are sent straight away, as before.
        if (matched.cmd === 'delete') { showDeleteWorldModal(matched.world); return; }
        if (matched.cmd === 'update') { showUpdateWorldModal(matched.world); return; }

        fetch(`adminAPI.php?action=worldAction&cmd=${matched.cmd}&world=${encodeURIComponent(matched.world)}`)
            .then(r => r.json())
            .then(() => fetchWorldStatus())
            .catch(err => console.error('World action failed:', err));
    });

    // ===== Migration Notice =====
    <?php if ($setupComplete == 1 && $migrationNoticeShown == 0): ?>
    (async function loadMigrationValues() {
        try {
            const res = await fetch('adminAPI.php?action=getServerSettings');
            const data = await res.json();
            if (data.success) {
                const s = data.settings;
                const rows = [
                    ['Base Port', s.basePort],
                    ['Game DNS', s.gameDNS || '(empty)'],
                    ['Steam API Key', s.steamAPIKey ? s.steamAPIKey.substring(0, 8) + '...' : '(empty)'],
                    ['Session Timeout', s.sessionTimeout + 's'],
                ];
                const tbody = document.getElementById('migrationValuesTable');
                tbody.innerHTML = rows.map(([k, v]) =>
                    `<tr><td style="padding:0.3rem 0;color:var(--text-muted);width:40%">${k}</td><td style="padding:0.3rem 0;color:var(--text-primary);font-family:var(--font-mono)">${v}</td></tr>`
                ).join('');
            }
        } catch(e) { console.error('Failed to load migration values:', e); }
    })();
    <?php endif; ?>

    // ===== Auto-open Server Settings when critical config is missing =====
    <?php if (!$settingsPage && !empty($missingSettings)): ?>
    document.addEventListener('DOMContentLoaded', function() {
        // Small delay so migration notice (if present) renders first
        setTimeout(function() { showServerSettingsModal(); }, 500);
    });
    <?php endif; ?>

    async function dismissMigrationNotice() {
        try {
            await fetch('adminAPI.php?action=dismissMigrationNotice', { method: 'POST' });
            document.getElementById('migrationNoticeOverlay').classList.remove('show');
        } catch(e) { console.error('Failed to dismiss notice:', e); }
    }

    function openWhatsNew() {
        const overlay = document.getElementById('whatsNewOverlay');
        if (overlay) overlay.classList.add('show');
    }

    // Closing splits on whether these notes are still unacknowledged.
    //
    // Unacknowledged: record the dismissal FIRST and only close if the server took it.
    // Closing first would look dismissed and then reappear on the next page load.
    //
    // Already acknowledged (opened from the header button): just close. Making that path
    // wait on a round trip would mean a failed request leaves the operator unable to shut a
    // dialog they opened themselves -- and there is nothing to record, since the version has
    // been marked seen already.
    async function closeWhatsNew(event) {
        if (event && event.target !== event.currentTarget) return;  // ignore clicks inside
        const overlay = document.getElementById('whatsNewOverlay');

        if (!window.whatsNewPending) {
            if (overlay) overlay.classList.remove('show');
            return;
        }

        try {
            const res = await fetch('adminAPI.php?action=dismissWhatsNew', { method: 'POST' });
            const data = await res.json();
            if (!data.success) { console.error('Failed to dismiss release notes:', data.error); return; }
            window.whatsNewPending = false;
            if (overlay) overlay.classList.remove('show');
        } catch(e) { console.error('Failed to dismiss release notes:', e); }
    }

    // ===== Server Settings Modal =====
    // ===== Log pulses (2.56) =====
    // The sidebar Logs entry pulses while there are warnings (amber) or errors (red) the operator
    // has not looked at; a world's Logs button pulses while an operation on it is in flight.
    // Both come from the same 5-second poll as the world table (getWorlds -> events).
    function updateLogsPulse(ev) {
        if (!ev) return;
        const nav = document.getElementById('logsNavItem');
        const badge = document.getElementById('logsNavBadge');
        const n = (ev.unseen_error || 0) + (ev.unseen_warn || 0);
        if (nav) {
            nav.classList.remove('pulse-danger', 'pulse-warning');
            if (n > 0) nav.classList.add(ev.unseen_error ? 'pulse-danger' : 'pulse-warning');
            nav.title = n > 0 ? (ev.unseen_error || 0) + ' error(s) and ' + (ev.unseen_warn || 0) + ' warning(s) not yet looked at' : 'Activity and log files';
        }
        if (badge) {
            badge.textContent = n > 0 ? String(n) : '';
            badge.style.display = n > 0 ? 'inline-block' : 'none';
            badge.style.background = ev.unseen_error ? 'var(--danger)' : 'var(--warning)';
        }
        const open = ev.open_ops || {};
        document.querySelectorAll('tr[data-world]').forEach(row => {
            const btn = row.querySelector('[data-action="logs"]');
            if (!btn) return;
            const op = open[row.getAttribute('data-world')];
            btn.classList.toggle('pulse-info', !!op);
            if (op) btn.title = op.kind + ' in progress: PhValheim is writing to this log now';
        });
    }

    // ===== Server health (2.56) =====
    // One list of checks from adminAPI.php?action=getServerHealth: {id, name, state, detail, action, since}.
    // The strip under the header shows warnings and problems only; the modal (sidebar: Server Health)
    // shows every check, including the OK and unknown ones. Built with DOM calls, never innerHTML
    // from the payload: detail text can quote a sync error straight from a catalogue's response.
    let serverHealthData = null;
    const HEALTH_STATE = {
        ok:      { label: 'OK',        color: 'var(--success)' },
        warn:    { label: 'Warning',   color: 'var(--warning)' },
        fail:    { label: 'Problem',   color: 'var(--danger)' },
        unknown: { label: 'Not known', color: 'var(--text-muted)' }
    };
    function healthActionButton(action) {
        if (!action) return null;
        const b = document.createElement('button');
        b.className = 'action-btn';
        b.style.cssText = 'padding:0.3rem 0.8rem;font-size:0.78rem;white-space:nowrap;flex-shrink:0;';
        if (action === 'settings') {
            b.textContent = 'Open Server Settings';
            b.onclick = function () { closeServerHealthModal(); showServerSettingsModal(); };
            return b;
        }
        if (action === 'remote-access') {
            b.textContent = 'Open Remote Access';
            b.onclick = function () { closeServerHealthModal(); showRemoteAccessModal(); };
            return b;
        }
        if (action === 'vibes') {
            b.textContent = 'Open Hugin’s Vibes';
            b.onclick = function () { window.open('hugins_vibes.php', '_blank'); };
            return b;
        }
        if (action === 'logs') {
            b.textContent = 'Open Logs';
            b.onclick = function () { window.open('logs.php', '_blank'); };
            return b;
        }
        if (action.indexOf('log:') === 0) {
            const file = action.slice(4);
            if (!/^[A-Za-z0-9_.-]+$/.test(file)) return null;
            b.textContent = 'View ' + file;
            b.onclick = function () { window.open('readLog.php?logfile=' + encodeURIComponent(file) + '#bottom', '_blank'); };
            return b;
        }
        return null;
    }
    function healthRow(c, withPill) {
        const st = HEALTH_STATE[c.state] || HEALTH_STATE.unknown;
        const row = document.createElement('div');
        row.className = 'health-row';
        row.dataset.state = c.state;
        row.style.cssText = 'display:flex;align-items:flex-start;gap:0.7rem;padding:0.55rem 0;border-top:1px solid var(--border-color);';
        const dot = document.createElement('span');
        dot.style.cssText = 'flex-shrink:0;width:10px;height:10px;border-radius:50%;margin-top:0.4rem;background:' + st.color + ';';
        const text = document.createElement('div');
        text.style.cssText = 'flex:1;min-width:0;';
        const name = document.createElement('div');
        name.style.cssText = 'font-weight:600;font-size:0.88rem;color:var(--text-primary);display:flex;align-items:center;gap:0.5rem;';
        name.textContent = c.name;
        if (withPill) {
            const pill = document.createElement('span');
            pill.style.cssText = 'font-size:0.68rem;font-weight:700;letter-spacing:0.03em;text-transform:uppercase;padding:0.1rem 0.45rem;border-radius:999px;color:#fff;background:' + st.color + ';';
            pill.textContent = st.label;
            name.appendChild(pill);
        }
        const detail = document.createElement('div');
        detail.style.cssText = 'font-size:0.82rem;color:var(--text-secondary);line-height:1.4;';
        detail.textContent = c.detail;
        text.appendChild(name);
        text.appendChild(detail);
        row.appendChild(dot);
        row.appendChild(text);
        const btn = healthActionButton(c.action);
        if (btn) row.appendChild(btn);
        return row;
    }
    function renderServerHealthStrip() {
        const d = serverHealthData;
        const strip = document.getElementById('serverHealthStrip');
        if (!d || !strip) return;
        const issues = d.checks.filter(c => c.state === 'fail' || c.state === 'warn');
        const badge = document.getElementById('healthNavBadge');
        if (badge) {
            badge.textContent = issues.length ? String(issues.length) : '';
            badge.style.display = issues.length ? 'inline-block' : 'none';
            badge.style.background = d.counts.fail ? 'var(--danger)' : 'var(--warning)';
        }
        strip.innerHTML = '';
        if (issues.length === 0) { strip.style.display = 'none'; return; }
        const head = document.createElement('div');
        head.style.cssText = 'display:flex;align-items:center;gap:0.6rem;padding-bottom:0.45rem;';
        const title = document.createElement('div');
        title.style.cssText = 'font-weight:600;font-size:0.92rem;color:' + (d.counts.fail ? 'var(--danger)' : 'var(--warning)') + ';';
        title.textContent = 'Server health: ' + issues.length + (issues.length === 1 ? ' item needs' : ' items need') + ' attention';
        const link = document.createElement('a');
        link.href = '#';
        link.style.cssText = 'margin-left:auto;font-size:0.8rem;color:var(--text-muted);';
        link.textContent = 'All checks' + (d.counts.unknown ? ' (' + d.counts.unknown + ' not known)' : '');
        link.onclick = function (e) { e.preventDefault(); showServerHealthModal(); };
        head.appendChild(title);
        head.appendChild(link);
        strip.appendChild(head);
        issues.forEach(c => strip.appendChild(healthRow(c, false)));
        strip.style.display = 'block';
    }
    function renderServerHealthModal() {
        const d = serverHealthData;
        const body = document.getElementById('serverHealthBody');
        if (!d || !body) return;
        body.innerHTML = '';
        const order = { fail: 0, warn: 1, unknown: 2, ok: 3 };
        const list = d.checks.slice().sort((a, b) => (order[a.state] ?? 9) - (order[b.state] ?? 9));
        const summary = document.createElement('div');
        summary.style.cssText = 'font-size:0.82rem;color:var(--text-muted);padding-bottom:0.5rem;';
        const parts = [];
        if (d.counts.fail) parts.push(d.counts.fail + ' problem' + (d.counts.fail === 1 ? '' : 's'));
        if (d.counts.warn) parts.push(d.counts.warn + ' warning' + (d.counts.warn === 1 ? '' : 's'));
        if (d.counts.unknown) parts.push(d.counts.unknown + ' not known');
        parts.push(d.counts.ok + ' OK');
        summary.textContent = parts.join(', ') + '. Checked ' + new Date(d.checked_at * 1000).toLocaleTimeString() + '.';
        body.appendChild(summary);
        list.forEach(c => body.appendChild(healthRow(c, true)));
    }
    async function fetchServerHealth(fromModal) {
        if (fromModal) {
            const body = document.getElementById('serverHealthBody');
            if (body) body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted)">Checking...</div>';
        }
        try {
            const res = await fetch('adminAPI.php?action=getServerHealth', { cache: 'no-store' });
            const data = await res.json();
            if (!data.success || !Array.isArray(data.checks)) return;
            serverHealthData = data;
            renderServerHealthStrip();
            if (document.getElementById('serverHealthOverlay').classList.contains('show')) renderServerHealthModal();
        } catch (e) {
            console.error('Server health:', e);
            if (fromModal) {
                const body = document.getElementById('serverHealthBody');
                if (body) body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--danger)">The health check could not be loaded.</div>';
            }
        }
    }
    // ===== Update / Delete modals (2.58) =====
    // The dashboard used to send Update to a stopped world with no word about what it did,
    // refused Update on a RUNNING world altogether (the engine has stopped, updated and
    // restarted one since 2.55 -- the row just never offered it), and put Delete behind the
    // browser's confirm(). Both commands now go through a modal that says what will happen;
    // Update then shows the engine's own event stream for the world while it works. Closing
    // the modal never stops the command: it is the engine's, not the page's, and the world's
    // Logs button shows the same stream.
    let uwTimer = null, uwState = null, dwWorld = null;

    async function fetchWorldRow(worldName) {
        try {
            const r = await fetch('adminAPI.php?action=getWorlds', { cache: 'no-store' });
            const d = await r.json();
            return ((d.success && d.worlds) || []).find(w => w.name === worldName) || null;
        } catch (e) { return null; }
    }
    function uwEsc(s) { return escapeHtmlBasic(String(s == null ? '' : s)); }

    async function showUpdateWorldModal(worldName) {
        if (uwTimer) { clearInterval(uwTimer); uwTimer = null; }
        const overlay = document.getElementById('updateWorldOverlay');
        const body = document.getElementById('uwBody');
        document.getElementById('uwTitle').textContent = 'Update ' + worldName;
        body.innerHTML = '<div style="padding:1.5rem;color:var(--text-muted);text-align:center;">Checking the world&hellip;</div>';
        overlay.classList.add('show');
        const w = await fetchWorldRow(worldName);
        if (!w) { body.innerHTML = '<div class="uw-warn">Could not read the world&rsquo;s state. Close this and try again.</div>'; return; }
        const running = w.mode === 'running';
        // A count only while running and only if the Companion has reported one (null = unknown).
        const players = running && w.player_count_at ? (parseInt(w.player_count, 10) || 0) : null;
        uwState = { world: worldName, running: running, sinceId: 0, prevOps: new Set(), done: false };
        const step = (n, title, text) => `<div class="uw-step"><div class="uw-step-n">${n}</div><div><div class="uw-step-t">${title}</div><div class="uw-step-d">${text}</div></div></div>`;
        const updateText = 'Valheim is brought to the published build and the world&rsquo;s mods to their latest versions (pinned mods are left as they are). The client package is rebuilt, so players pick up the update the next time they launch.';
        let html = '';
        if (running) {
            html += `<p class="uw-lead">PhValheim will take <b>${uwEsc(worldName)}</b> through three steps:</p>`;
            html += step(1, 'Stop the world', 'Everyone on it is disconnected and the world is saved.');
            html += step(2, 'Update it', updateText);
            html += step(3, 'Start it again', 'The world comes back on its own. Nobody has to press Start.');
            if (players === null) {
                html += '<div class="uw-note">The world has not reported a player count yet. Anyone on it is disconnected the moment you proceed.</div>';
            } else if (players > 0) {
                html += `<div class="uw-warn">&#9888; <b>${players} player${players === 1 ? ' is' : 's are'} on this world right now.</b> ${players === 1 ? 'They are' : 'They are'} disconnected without warning the moment you proceed.</div>`;
            } else {
                html += '<div class="uw-note">Nobody is on the world right now (the PhValheim Companion reports 0 players), so nobody is disconnected.</div>';
            }
        } else {
            html += `<p class="uw-lead">PhValheim will update <b>${uwEsc(worldName)}</b> in place:</p>`;
            html += step(1, 'Update it', updateText);
            html += step(2, 'Leave it stopped', 'The world is stopped now, so it stays stopped. Start it when you are ready.');
        }
        html += '<p class="uw-fine">This usually takes a few minutes; how long depends on what Steam and the mod catalogues have to send.</p>';
        html += `<div class="uw-actions"><button class="action-btn" onclick="closeUpdateWorldModal()">Cancel</button>`
              + `<button class="action-btn ${players > 0 ? 'danger' : 'primary'}" id="uwProceed" onclick="proceedUpdateWorld()">${running ? 'Stop, update and restart' : 'Update now'}</button></div>`;
        body.innerHTML = html;
    }

    async function proceedUpdateWorld() {
        const st = uwState; if (!st || st.done) return;
        const body = document.getElementById('uwBody');
        const btn = document.getElementById('uwProceed'); if (btn) btn.disabled = true;
        // Where the stream starts, and which operation is the one we are waiting on: the
        // newest event and the newest operation the world has BEFORE the command is sent.
        try {
            const r = await fetch(`adminAPI.php?action=getEvents&world=${encodeURIComponent(st.world)}&limit=1`, { cache: 'no-store' });
            const d = await r.json(); const ev = (d.success && d.events) || [];
            st.sinceId = ev.length ? ev[ev.length - 1].id : 0;
        } catch (e) { st.sinceId = 0; }
        // EVERY operation the world already has, not just the newest: the verdict below must
        // find an update operation that did not exist before the click. Comparing against the
        // newest id alone matched an OLDER, long-closed update two rows down and declared the
        // update finished on the first poll (container bucket, 2026-10-24).
        try {
            const r = await fetch(`adminAPI.php?action=getOperations&world=${encodeURIComponent(st.world)}&limit=100`, { cache: 'no-store' });
            const d = await r.json(); const ops = (d.success && d.operations) || [];
            st.prevOps = new Set(ops.map(o => o.op_id));
        } catch (e) { st.prevOps = new Set(); }
        let ok = false;
        try {
            const r = await fetch(`adminAPI.php?action=worldAction&cmd=update&world=${encodeURIComponent(st.world)}`, { cache: 'no-store' });
            const d = await r.json(); ok = !!d.success;
        } catch (e) { ok = false; }
        if (!ok) {
            body.insertAdjacentHTML('beforeend', '<div class="uw-warn">The update could not be started. Nothing was changed.</div>');
            if (btn) btn.disabled = false;
            return;
        }
        body.innerHTML = '<div class="uw-status" id="uwStatus"><span class="backup-spinner" style="width:14px;height:14px;border-width:2px;flex:none;"></span><span id="uwStatusText">Update sent &mdash; waiting for the engine to pick it up&hellip;</span></div>'
            + '<div class="uw-log" id="uwLog"></div>'
            + '<p class="uw-fine">You can close this window; the update carries on without it. The same stream is under the world&rsquo;s <b>Logs</b> button.</p>'
            + '<div class="uw-actions"><button class="action-btn" onclick="closeUpdateWorldModal()">Close</button></div>';
        fetchWorldStatus();
        pollUpdateWorld();
        uwTimer = setInterval(pollUpdateWorld, 3000);
    }

    async function pollUpdateWorld() {
        const st = uwState; if (!st || st.done) return;
        const log = document.getElementById('uwLog'); if (!log) return;
        try {
            const r = await fetch(`adminAPI.php?action=getEvents&world=${encodeURIComponent(st.world)}&since_id=${st.sinceId}&limit=200`, { cache: 'no-store' });
            const d = await r.json(); const evs = (d.success && d.events) || [];
            for (const e of evs) {
                st.sinceId = Math.max(st.sinceId, e.id);
                const line = document.createElement('div');
                line.className = 'uw-line lvl-' + e.level;
                line.innerHTML = `<span class="uw-t">${uwEsc(e.t ? new Date(e.t * 1000).toLocaleTimeString() : '')}</span>${uwEsc(e.message)}`;
                log.appendChild(line);
            }
            if (evs.length) log.scrollTop = log.scrollHeight;
        } catch (e) {}
        // Finished? The engine's operation record is the verdict, not the world's mode.
        try {
            const r = await fetch(`adminAPI.php?action=getOperations&world=${encodeURIComponent(st.world)}&limit=5`, { cache: 'no-store' });
            const d = await r.json(); const ops = (d.success && d.operations) || [];
            const op = ops.find(o => o.kind === 'update' && !st.prevOps.has(o.op_id));
            const text = document.getElementById('uwStatusText'), box = document.getElementById('uwStatus');
            if (op && !op.open) {
                st.done = true; clearInterval(uwTimer); uwTimer = null;
                const sp = box.querySelector('.backup-spinner'); if (sp) sp.remove();
                if (op.outcome === 'ok') {
                    box.classList.add('ok');
                    text.innerHTML = 'Update finished.' + (st.running ? ' The world is starting again&hellip;' : ' The world stays stopped; start it when you are ready.');
                    if (st.running) {
                        // The restart is its own operation; watch the row until it is up.
                        let n = 0;
                        const t = setInterval(async () => {
                            const w = await fetchWorldRow(st.world); n++;
                            if (w && w.mode === 'running') { clearInterval(t); text.innerHTML = 'Update finished. The world is running again.'; fetchWorldStatus(); }
                            else if (n > 60) { clearInterval(t); text.innerHTML = 'Update finished, but the world has not come back up yet &mdash; see its Logs.'; }
                        }, 3000);
                    }
                } else {
                    box.classList.add('bad');
                    text.innerHTML = 'The update did not finish cleanly (' + uwEsc(op.outcome || 'unknown') + '). The lines above and the world&rsquo;s Logs say why.';
                }
                fetchWorldStatus();
            } else if (op) {
                text.textContent = st.running ? 'Stopping, updating and restarting\u2026' : 'Updating\u2026';
            }
        } catch (e) {}
    }

    function closeUpdateWorldModal(event) {
        if (event && event.target !== document.getElementById('updateWorldOverlay')) return;
        document.getElementById('updateWorldOverlay').classList.remove('show');
        if (uwTimer) { clearInterval(uwTimer); uwTimer = null; }
        uwState = null;
    }

    function showDeleteWorldModal(worldName) {
        dwWorld = worldName;
        const body = document.getElementById('dwBody');
        document.getElementById('dwTitle').textContent = 'Delete ' + worldName;
        body.innerHTML = `<p class="uw-lead">This removes <b>${uwEsc(worldName)}</b> from this server for good:</p>`
            + '<ul class="uw-list">'
            + '<li>the world save &mdash; the map, every base and everything built on it;</li>'
            + '<li>its installed mods, mod configs and the client package players download;</li>'
            + '<li>its settings and access lists here.</li>'
            + '</ul>'
            + '<p class="uw-fine">Backups already taken (under <b>Backups</b>) are kept. Nothing else brings the world back.</p>'
            + '<label class="uw-label" for="dwConfirm">Type the world&rsquo;s name to confirm</label>'
            + `<input type="text" class="form-control form-control-sm" id="dwConfirm" autocomplete="off" spellcheck="false" placeholder="${uwEsc(worldName)}" style="font-family:var(--font-mono);">`
            + '<div class="uw-actions"><button class="action-btn" onclick="closeDeleteWorldModal()">Keep the world</button>'
            + '<button class="action-btn danger" id="dwProceed" disabled onclick="proceedDeleteWorld()">Delete world</button></div>';
        const inp = document.getElementById('dwConfirm');
        inp.addEventListener('input', () => { document.getElementById('dwProceed').disabled = inp.value.trim() !== worldName; });
        inp.addEventListener('keydown', e => { if (e.key === 'Enter' && inp.value.trim() === worldName) proceedDeleteWorld(); });
        document.getElementById('deleteWorldOverlay').classList.add('show');
        setTimeout(() => inp.focus(), 50);
    }

    function proceedDeleteWorld() {
        const w = dwWorld, inp = document.getElementById('dwConfirm');
        if (!w || !inp || inp.value.trim() !== w) return;
        document.getElementById('dwProceed').disabled = true;
        fetch(`adminAPI.php?action=worldAction&cmd=delete&world=${encodeURIComponent(w)}`)
            .then(r => r.json())
            .then(() => { closeDeleteWorldModal(); fetchWorldStatus(); })
            .catch(err => console.error('Delete failed:', err));
    }

    function closeDeleteWorldModal(event) {
        if (event && event.target !== document.getElementById('deleteWorldOverlay')) return;
        document.getElementById('deleteWorldOverlay').classList.remove('show');
        dwWorld = null;
    }

    function showServerHealthModal() {
        document.getElementById('serverHealthOverlay').classList.add('show');
        if (serverHealthData) { renderServerHealthModal(); } else { fetchServerHealth(true); }
    }
    function closeServerHealthModal(event) {
        if (!event || event.target === document.getElementById('serverHealthOverlay')) {
            document.getElementById('serverHealthOverlay').classList.remove('show');
        }
    }

    async function showServerSettingsModal() {
        if (!isServerSettingsPage) { window.location.assign('settings.php'); return; }
        // Existing callers can open settings without resetting a draft already on this page.
        if (window.serverSettingsPage) return;
        const overlay = document.getElementById('serverSettingsOverlay');
        const body = document.getElementById('serverSettingsBody');
        body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--text-muted)">Loading...</div>';
        overlay.classList.add('show');

        try {
            const res = await fetch('adminAPI.php?action=getServerSettings');
            const data = await res.json();
            if (!data.success) {
                body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--danger)">Error loading settings</div>';
                return;
            }
            const s = data.settings;

            // What Game DNS was when the modal opened, so the save can tell whether it really
            // changed. Taken from the server's value rather than the input, because the input
            // is the thing that is about to be edited.
            window._ssOriginalGameDNS = s.gameDNS || '';

            const keyField = (id, val) => `
                <div style="position:relative">
                    <input type="password" class="form-control form-control-sm" id="${id}" value="${escapeHtmlBasic(val || '')}" style="font-family:var(--font-mono);padding-right:3.5rem">
                    <button onclick="togglePasswordField('${id}')" style="position:absolute;right:0.5rem;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--text-muted);cursor:pointer;font-size:0.7rem;padding:0.15rem 0.4rem;border-radius:3px;border:1px solid var(--border-color);transition:all 0.15s;" onmouseover="this.style.borderColor='var(--accent-primary)';this.style.color='var(--accent-primary)'" onmouseout="this.style.borderColor='var(--border-color)';this.style.color='var(--text-muted)'" title="Toggle visibility">show</button>
                </div>`;
            const sectionHead = (label, color) => `
                <h6 style="color:${color};margin-bottom:1rem;font-size:0.8rem;text-transform:uppercase;letter-spacing:0.05em;display:flex;align-items:center;gap:0.5rem;">
                    <span style="display:inline-block;width:3px;height:14px;background:${color};border-radius:2px;"></span>
                    ${label}
                </h6>`;
            const tip = (text) => `data-tip="${text}"`;
            const buildTimezoneOptions = (selected) => {
                const tzList = [
                    ['Etc/UTC',              '(GMT)  UTC'],
                    ['Pacific/Kwajalein',    '(GMT -12:00) Eniwetok, Kwajalein'],
                    ['Pacific/Midway',       '(GMT -11:00) Midway Island, Samoa'],
                    ['Pacific/Honolulu',     '(GMT -10:00) Hawaii'],
                    ['Pacific/Marquesas',    '(GMT -9:30) Marquesas Islands'],
                    ['America/Anchorage',    '(GMT -9:00) Alaska'],
                    ['America/Los_Angeles',  '(GMT -8:00) Pacific Time (US & Canada)'],
                    ['America/Denver',       '(GMT -7:00) Mountain Time (US & Canada)'],
                    ['America/Chicago',      '(GMT -6:00) Central Time (US & Canada), Mexico City'],
                    ['America/New_York',     '(GMT -5:00) Eastern Time (US & Canada), Bogota, Lima'],
                    ['America/Caracas',      '(GMT -4:30) Caracas'],
                    ['America/Halifax',      '(GMT -4:00) Atlantic Time (Canada), La Paz'],
                    ['America/St_Johns',     '(GMT -3:30) Newfoundland'],
                    ['America/Sao_Paulo',    '(GMT -3:00) Brazil, Buenos Aires, Georgetown'],
                    ['Atlantic/South_Georgia','(GMT -2:00) Mid-Atlantic'],
                    ['Atlantic/Azores',      '(GMT -1:00) Azores, Cape Verde Islands'],
                    ['Europe/London',        '(GMT)  Western Europe Time, London, Lisbon, Casablanca'],
                    ['Europe/Paris',         '(GMT +1:00) Brussels, Copenhagen, Madrid, Paris'],
                    ['Europe/Kaliningrad',   '(GMT +2:00) Kaliningrad, South Africa'],
                    ['Europe/Moscow',        '(GMT +3:00) Baghdad, Riyadh, Moscow, St. Petersburg'],
                    ['Asia/Tehran',          '(GMT +3:30) Tehran'],
                    ['Asia/Dubai',           '(GMT +4:00) Abu Dhabi, Muscat, Baku, Tbilisi'],
                    ['Asia/Kabul',           '(GMT +4:30) Kabul'],
                    ['Asia/Karachi',         '(GMT +5:00) Ekaterinburg, Islamabad, Karachi, Tashkent'],
                    ['Asia/Kolkata',         '(GMT +5:30) Mumbai, Kolkata, New Delhi'],
                    ['Asia/Kathmandu',       '(GMT +5:45) Kathmandu, Pokhara'],
                    ['Asia/Dhaka',           '(GMT +6:00) Almaty, Dhaka, Colombo'],
                    ['Asia/Yangon',          '(GMT +6:30) Yangon, Mandalay'],
                    ['Asia/Bangkok',         '(GMT +7:00) Bangkok, Hanoi, Jakarta'],
                    ['Asia/Singapore',       '(GMT +8:00) Beijing, Perth, Singapore, Hong Kong'],
                    ['Australia/Eucla',      '(GMT +8:45) Eucla'],
                    ['Asia/Tokyo',           '(GMT +9:00) Tokyo, Seoul, Osaka, Sapporo, Yakutsk'],
                    ['Australia/Adelaide',   '(GMT +9:30) Adelaide, Darwin'],
                    ['Australia/Sydney',     '(GMT +10:00) Eastern Australia, Guam, Vladivostok'],
                    ['Australia/Lord_Howe',  '(GMT +10:30) Lord Howe Island'],
                    ['Pacific/Guadalcanal',  '(GMT +11:00) Magadan, Solomon Islands, New Caledonia'],
                    ['Pacific/Norfolk',      '(GMT +11:30) Norfolk Island'],
                    ['Pacific/Auckland',     '(GMT +12:00) Auckland, Wellington, Fiji, Kamchatka'],
                    ['Pacific/Chatham',      '(GMT +12:45) Chatham Islands'],
                    ['Pacific/Apia',         '(GMT +13:00) Apia, Nukualofa'],
                    ['Pacific/Kiritimati',   '(GMT +14:00) Line Islands, Tokelau'],
                ];
                // Keep valid custom IANA zones that are not in the common-zone shortlist.
                if (selected && !tzList.some(([val]) => val === selected)) tzList.unshift([selected, selected]);
                return tzList.map(([val, label]) =>
                    `<option value="${escapeHtmlBasic(val)}" ${val === selected ? 'selected' : ''}>${escapeHtmlBasic(label)}</option>`
                ).join('');
            };
            body.innerHTML = `
                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Server', 'var(--accent-primary)')}
                    <div class="mb-3">
                        <label for="ss-publicTheme">Public website theme</label>
                        <select class="form-control form-control-sm" id="ss-publicTheme">
                            ${Object.entries({classic:'Classic',reforged:'Classic Reforged',gate:'The Gate',ember:'Ember'}).map(([v,n]) => `<option value="${v}" ${(s.publicTheme || 'reforged') === v ? 'selected' : ''}>${n}</option>`).join('')}
                        </select>
                        <small style="display:block;margin-top:.35rem;color:var(--text-secondary)">Applies to the player world dashboard and its mod viewer. Default: Classic Reforged. Players see changes on their next page load.</small>
                    </div>
                    <div class="mb-3">
                        <label for="ss-loginTheme">Login screen theme</label>
                        <select class="form-control form-control-sm" id="ss-loginTheme">
                            ${Object.entries({classic:'Classic',reforged:'Classic Reforged',gate:'The Gate',ember:'Ember'}).map(([v,n]) => `<option value="${v}" ${(s.loginTheme || 'reforged') === v ? 'selected' : ''}>${n}</option>`).join('')}
                        </select>
                        <small style="display:block;margin-top:.35rem;color:var(--text-secondary)">Choose the appearance before players sign in. Independent of the public website theme. Default: Classic Reforged.</small>
                    </div>
                    <div class="row mb-2">
                        <div class="col-6">
                            <label style="font-size:0.8rem;color:orchid" ${tip('The DNS name or IP that game clients use to connect to your Valheim worlds')}>Game DNS <span style="color:var(--danger);font-size:0.7rem">(required)</span></label>
                            <input type="text" class="form-control form-control-sm" id="ss-gameDNS" value="${escapeHtmlBasic(s.gameDNS || '')}" style="font-family:var(--font-mono)" ${tip('Public hostname or IP for Valheim client connections (e.g. valheim.example.com). Changing this requires updating every world before players get the new address.')}>
                        </div>
                        <div class="col-3">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Starting UDP port for world servers. Each world uses 2 consecutive ports.')}>Base Port <span style="color:var(--danger);font-size:0.7rem">(required)</span></label>
                            <input type="number" class="form-control form-control-sm" id="ss-basePort" value="${s.basePort}" style="font-family:var(--font-mono)" ${s.gamePortRange?.enabled ? 'readonly' : ''} ${tip('First UDP port in the range (default: 25000). Ensure ports are forwarded.')}>
                            ${s.gamePortRange?.enabled ? `<small class="text-muted">${escapeHtmlBasic(s.gamePortRange.error || ('Managed by container: UDP ' + s.gamePortRange.start + '–' + s.gamePortRange.end + '. Change it in container settings.'))}</small>` : ''}
                            ${s.gamePortRange?.conflicts?.length ? `<div class="text-warning">${escapeHtmlBasic('Worlds outside this range: ' + s.gamePortRange.conflicts.map(w => w.name + ' (' + w.port + ')').join(', ') + '. Expand the container range; existing ports have not been changed.')}</div>` : ''}
                        </div>
                    </div>
                    <div class="row mb-2">
                        <div class="col-6">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Controls how long public UI login cookies stay valid before expiring (in seconds)')}>Session Timeout (s)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-sessionTimeout" value="${s.sessionTimeout}" style="font-family:var(--font-mono)" ${tip('Controls public UI cookie expiry. Default: 2592000 (30 days). After this, players must re-login via Steam.')}>
                        </div>
                        <div class="col-6">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Maximum world log file size in bytes before rotation')}>Max Log Size</label>
                            <input type="number" class="form-control form-control-sm" id="ss-maxLogSize" value="${s.maxLogSize}" style="font-family:var(--font-mono)" ${tip('Log files exceeding this size are rotated. Default: 1000000 (1 MB).')}>
                        </div>
                    </div>
                    <div class="mb-2">
                        <label style="font-size:0.8rem;color:orchid" ${tip('Server timezone for logs, backups, and world timestamps')}>Timezone</label>
                        <select class="form-control form-control-sm" id="ss-timezone" ${tip('Affects all timestamps in logs, backups, and the admin dashboard clock')}>
                            ${buildTimezoneOptions(s.timezone || 'Etc/UTC')}
                        </select>
                    </div>
                </div>

                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Steam', '#1b9fff')}
                    <div class="mb-3">
                        <label><input type="checkbox" id="ss-disableSteamOverlay" ${s.disableSteamOverlay == 1 ? 'checked' : ''}> Disable Steam overlay</label>
                        <p class="text-muted" style="font-size:.78rem;margin:.4rem 0">Optional troubleshooting for game hangs or lockups. Requires PhValheim Client 2.0.18 or newer for modded Linux launches. Windows, macOS and vanilla launches use the player's Steam settings. Worlds can override this default. Changes apply on the next client launch.</p>
                    </div>
                    <div class="mb-2">
                        <label style="font-size:0.8rem;color:orchid" ${tip('Required for Steam authentication and player identity resolution')}>Steam API Key <span style="color:var(--danger);font-size:0.7rem">(required)</span></label>
                        ${keyField('ss-steamAPIKey', s.steamAPIKey)}
                        <div style="margin-top:0.3rem;font-size:0.7rem;color:var(--text-muted)">Get a key at <a href="https://steamcommunity.com/dev/apikey" target="_blank" rel="noopener" style="color:#1b9fff;">steamcommunity.com/dev/apikey</a></div>
                    </div>
                </div>

                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Backups', 'var(--success)')}

                    ${!s.backupPathMounted ? `
                    <div style="background:rgba(var(--danger-rgb,220,53,69),0.12);border:1px solid var(--danger);border-radius:0.5rem;padding:0.75rem 1rem;margin-bottom:1rem;">
                        <div style="display:flex;align-items:center;gap:0.5rem;margin-bottom:0.35rem;">
                            <svg width="18" height="18" fill="none" stroke="var(--danger)" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>
                            <strong style="color:var(--danger);font-size:0.85rem;">No dedicated backup volume detected</strong>
                        </div>
                        <div style="font-size:0.78rem;color:var(--text-secondary);line-height:1.5;">
                            Backups are writing to the main <code>/opt/stateful</code> volume. This means backups compete with game data for disk space.
                            <strong>Mount a separate host path to <code>/opt/stateful/backups</code></strong> in your container config for safe, isolated backup storage.
                            Automatic backups are <strong style="color:var(--danger)">disabled</strong> until a dedicated backup volume is mounted.
                        </div>
                    </div>
                    ` : ''}

                    <div style="background:var(--bg-primary);border-radius:0.5rem;padding:0.75rem 1rem;margin-bottom:1rem;">
                        <div style="display:flex;justify-content:space-between;align-items:center;">
                            <div>
                                <div style="font-size:0.75rem;color:var(--text-muted);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.25rem;">Backup Storage</div>
                                <code style="font-size:0.8rem;color:var(--accent-primary);">${s.backupPath}</code>
                                <a href="https://brianmiller.github.io/phvalheim-server/host/backups/" target="_blank" rel="noopener" style="margin-left:0.35rem;color:var(--accent-primary);text-decoration:none;font-size:0.8rem;" title="This is the internal container path. Your Docker host path must be mapped to this location. Click to view backup documentation.">&#9432;</a>
                                ${s.backupPathMounted
                                    ? '<span style="margin-left:0.5rem;font-size:0.7rem;color:var(--success);">&#10003; dedicated volume</span>'
                                    : '<span style="margin-left:0.5rem;font-size:0.7rem;color:var(--warning);">&#9888; shared with /opt/stateful</span>'}
                            </div>
                            <div style="text-align:right;font-size:0.8rem;">
                                <div style="color:var(--text-primary);font-weight:600;">${s.backupCount} backup${s.backupCount !== 1 ? 's' : ''}</div>
                                <div style="color:var(--text-muted);font-size:0.75rem;">${(s.backupTotalSize / 1073741824).toFixed(1)} GB used — ${s.backupDiskFree} free of ${s.backupDiskTotal}</div>
                            </div>
                        </div>
                        <div style="margin-top:0.5rem;height:4px;background:var(--bg-secondary);border-radius:2px;overflow:hidden;">
                            <div style="height:100%;border-radius:2px;width:${s.backupDiskPerc};background:${parseInt(s.backupDiskPerc) > 85 ? 'var(--danger)' : parseInt(s.backupDiskPerc) > 70 ? 'var(--warning)' : 'var(--success)'};"></div>
                        </div>
                    </div>

                    <div id="ss-backupFields" ${!s.backupPathMounted ? 'style="opacity:0.4;pointer-events:none;"' : ''}>
                    <div class="row mb-2">
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('How often scheduled backups run (in minutes)')}>Backup Interval (min)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupIntervalMinutes" value="${s.backupIntervalMinutes}" style="font-family:var(--font-mono)" ${tip('Default: 30 minutes. Backups only occur when conditions are met.')}>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Only create backups when players have been online since the last backup')}>Require Player Activity</label>
                            <select class="form-control form-control-sm" id="ss-backupRequireActivity" ${tip('When enabled, worlds with no player activity since last backup are skipped.')}>
                                <option value="1" ${s.backupRequireActivity == 1 ? 'selected' : ''}>Yes</option>
                                <option value="0" ${s.backupRequireActivity == 0 ? 'selected' : ''}>No</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Compression algorithm for backup files')}>Compression</label>
                            <select class="form-control form-control-sm" id="ss-backupCompression" ${tip('None = uncompressed tar. Gzip/Zstd reduce size significantly.')}>
                                <option value="none" ${s.backupCompression === 'none' ? 'selected' : ''}>None</option>
                                <option value="gzip" ${s.backupCompression === 'gzip' ? 'selected' : ''}>Gzip</option>
                                <option value="zstd" ${s.backupCompression === 'zstd' ? 'selected' : ''}>Zstd</option>
                            </select>
                        </div>
                    </div>
                    <div class="row mb-2">
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Hour of day (0-23) when deferred compression runs, or -1 for immediate')}>Compression Schedule</label>
                            <select class="form-control form-control-sm" id="ss-backupCompressionHour" ${tip('Set to Immediate to compress at backup time, or pick an off-peak hour.')}>
                                <option value="-1" ${s.backupCompressionHour == -1 ? 'selected' : ''}>Immediate</option>
                                ${Array.from({length:24}, (_,i) => '<option value="' + i + '" ' + (s.backupCompressionHour == i ? 'selected' : '') + '>' + (i === 0 ? '12:00 AM' : i < 12 ? i + ':00 AM' : i === 12 ? '12:00 PM' : (i-12) + ':00 PM') + '</option>').join('')}
                            </select>
                        </div>
                    </div>
                    <div style="margin-top:0.75rem;margin-bottom:0.35rem;font-size:0.75rem;font-weight:600;color:var(--text-secondary);text-transform:uppercase;letter-spacing:0.05em;">Performance Tuning</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-bottom:0.5rem;">Control how aggressively backups use system resources. Lower priority = less impact on active players.</div>
                    <div class="row mb-2">
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('CPU scheduling priority for tar and compression. Higher nice values = lower priority.')}>CPU Priority</label>
                            <select class="form-control form-control-sm" id="ss-backupCpuPriority" ${tip('Normal (0) = full speed. Low (10) = reduced priority. Lowest (19) = minimal CPU impact.')}>
                                <option value="0" ${s.backupCpuPriority == 0 ? 'selected' : ''}>Normal (0)</option>
                                <option value="10" ${s.backupCpuPriority == 10 ? 'selected' : ''}>Low (10)</option>
                                <option value="19" ${s.backupCpuPriority == 19 ? 'selected' : ''}>Lowest (19)</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Disk I/O scheduling class. Idle = only use disk when nothing else needs it.')}>I/O Priority</label>
                            <select class="form-control form-control-sm" id="ss-backupIoPriority" ${tip('Normal = default scheduling. Low = reduced I/O priority. Idle = only runs when disk is free.')}>
                                <option value="normal" ${s.backupIoPriority === 'normal' ? 'selected' : ''}>Normal</option>
                                <option value="low" ${s.backupIoPriority === 'low' ? 'selected' : ''}>Low</option>
                                <option value="idle" ${s.backupIoPriority === 'idle' ? 'selected' : ''}>Idle</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Compression level (0=default). Gzip: 1-9, Zstd: 1-19. Higher = smaller files but more CPU.')}>Compression Level</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupCompressionLevel" value="${s.backupCompressionLevel || 0}" min="0" max="19" style="font-family:var(--font-mono)" ${tip('0 = tool default (gzip: 6, zstd: 3). Lower = faster. Higher = better ratio but slower.')}>
                        </div>
                    </div>
                    <div style="margin-top:0.75rem;margin-bottom:0.35rem;font-size:0.75rem;font-weight:600;color:var(--text-secondary);text-transform:uppercase;letter-spacing:0.05em;">Retention Policy</div>
                    <div style="font-size:0.7rem;color:var(--text-muted);margin-bottom:0.5rem;">Scheduled backups are thinned over time. Manual backups are never auto-deleted.</div>
                    <div class="row mb-2">
                        <div class="col-3">
                            <label style="font-size:0.8rem;color:orchid" ${tip('Keep every backup created within this many hours')}>Keep All (hours)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupRetainAllHours" value="${s.backupRetainAllHours}" style="font-family:var(--font-mono)" ${tip('Default: 24. All backups within this window are kept.')}>
                        </div>
                        <div class="col-3">
                            <label style="font-size:0.8rem;color:orchid" ${tip('After the keep-all window, retain one backup per day for this many days')}>1/Day (days)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupRetainDailyDays" value="${s.backupRetainDailyDays}" style="font-family:var(--font-mono)" ${tip('Default: 7. One backup per day is kept in this tier.')}>
                        </div>
                        <div class="col-3">
                            <label style="font-size:0.8rem;color:orchid" ${tip('After the daily tier, retain one backup per week for this many days')}>1/Week (days)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupRetainWeeklyDays" value="${s.backupRetainWeeklyDays}" style="font-family:var(--font-mono)" ${tip('Default: 30. One backup per week is kept in this tier.')}>
                        </div>
                        <div class="col-3">
                            <label style="font-size:0.8rem;color:orchid" ${tip('After the weekly tier, retain one backup per month for this many months')}>1/Month (months)</label>
                            <input type="number" class="form-control form-control-sm" id="ss-backupRetainMonthlyMonths" value="${s.backupRetainMonthlyMonths}" style="font-family:var(--font-mono)" ${tip('Default: 6. One backup per month is kept in this tier.')}>
                        </div>
                    </div>
                    </div><!-- /ss-backupFields -->
                </div>

                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Hugin Setup', 'var(--warning)')}
                    <div style="margin-bottom:0.75rem;font-size:0.75rem;color:var(--text-muted);line-height:1.5;">
                        Add as many providers as you like &mdash; cloud or self-hosted, several of the same kind.
                        Refresh models to ask an endpoint for its latest list. Use Limits to tune context, responses and
                        request concurrency for both Hugin and Hugin’s Vibes.
                    </div>
                    <div id="ss-aiProviderList" class="ai-prov-list"></div>
                    <button type="button" class="action-btn" style="margin-top:0.6rem;" onclick="aiWizOpen()">+ Add AI provider</button>
                </div>

                <!-- The "Advanced" section held Thunderstore Local Sync and Thunderstore
                     Chunk Size. Both described the pre-2.43 sync: chunk size set how many
                     parallel bash worker threads to fork, and local sync toggled the
                     12-hourly job. The sync is one process with nothing to tune now, and
                     enabling/disabling a catalogue lives under Mod Catalogues above.
                     Leaving a setting on screen that no longer changes anything is worse
                     than not having it. -->

                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Mod Catalogues', 'var(--accent-secondary)')}
                    <div style="margin-bottom:0.6rem;font-size:0.72rem;color:var(--text-muted);line-height:1.5;">
                        Mods are read from these catalogues. <b>Neither needs an API key</b> — both
                        are public and unauthenticated. Fill a key in only if a source starts
                        requiring one; it is then sent as a bearer token.
                    </div>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label style="font-size:0.8rem;color:var(--info)">Thunderstore</label>
                            <select class="form-control form-control-sm" id="ss-thunderstoreEnabled">
                                <option value="1" ${s.thunderstoreEnabled == 1 ? 'selected' : ''}>Enabled</option>
                                <option value="0" ${s.thunderstoreEnabled == 0 ? 'selected' : ''}>Disabled</option>
                            </select>
                            <div style="margin-top:0.3rem;">
                                ${keyField('ss-thunderstoreApiKey', s.thunderstoreApiKey)}
                            </div>
                            <div style="margin-top:0.25rem;font-size:0.68rem;color:var(--text-muted)">
                                API key — optional
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label style="font-size:0.8rem;color:var(--accent-secondary)">Hexium</label>
                            <select class="form-control form-control-sm" id="ss-hexiumEnabled">
                                <option value="1" ${s.hexiumEnabled == 1 ? 'selected' : ''}>Enabled</option>
                                <option value="0" ${s.hexiumEnabled == 0 ? 'selected' : ''}>Disabled</option>
                            </select>
                            <div style="margin-top:0.3rem;">
                                ${keyField('ss-hexiumApiKey', s.hexiumApiKey)}
                            </div>
                            <div style="margin-top:0.25rem;font-size:0.68rem;color:var(--text-muted)">
                                API key — optional
                            </div>
                        </div>
                    </div>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label style="font-size:0.8rem;color:orchid">Catalogue Sync Interval (hours)</label>
                            <input type="number" min="1" max="168" class="form-control form-control-sm" id="ss-modSyncIntervalHours" value="${s.modSyncIntervalHours}" style="font-family:var(--font-mono)" ${tip('How often the catalogues are checked for changes. A check that finds nothing changed costs about two seconds, so a short interval is cheap. Default: 6.')}>
                        </div>
                    </div>
                    <div style="font-size:0.7rem;color:var(--text-muted);line-height:1.5;">
                        Disabling a catalogue stops syncing it and hides its mods from the picker.
                        Mods already selected by a world are <b>not</b> removed.
                    </div>
                </div>

                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Automatic Updates', 'var(--text-muted)')}
                    <!-- 2.58: the idle decision rests on the PhValheim Companion's own player
                         roster (playerMonitor reads its file every two minutes), so the beta
                         warning that stood here while the count was scraped from the log is
                         gone. What remains true: a VANILLA world runs no Companion and so can
                         never be seen as quiet; it needs a schedule instead. -->
                    <div style="font-size:0.7rem;color:var(--text-muted);line-height:1.5;margin-bottom:0.6rem;">
                        Off by default. A world is updated only once the PhValheim Companion on its server
                        has reported <b>zero</b> players for the <b>Quiet For</b> period, so nobody is
                        disconnected mid-session. A <b>vanilla world</b> runs no Companion and cannot report
                        its players: it is never seen as quiet, so give it a maintenance window and set
                        &ldquo;If players never leave&rdquo; to <b>Update anyway</b> to update it on that schedule.
                    </div>
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <label style="font-size:0.8rem;color:orchid">Automatic Updates</label>
                            <select class="form-control form-control-sm" id="ss-autoUpdateMode" ${tip('BETA. Off (the default): nothing is ever updated automatically. On for all worlds: the default for every world that has not set its own override. A world is only updated once it has recently reported zero players.')}>
                                <option value="0" ${s.autoUpdateMode == 0 ? 'selected' : ''}>Off (default)</option>
                                <option value="1" ${s.autoUpdateMode == 1 ? 'selected' : ''}>On for all worlds (beta)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label style="font-size:0.8rem;color:orchid">What To Update</label>
                            <select class="form-control form-control-sm" id="ss-autoUpdateScope" ${tip('Pinned mods are never updated, whichever option is chosen.')}>
                                <option value="both" ${s.autoUpdateScope === 'both' ? 'selected' : ''}>Game and mods</option>
                                <option value="game" ${s.autoUpdateScope === 'game' ? 'selected' : ''}>Game only</option>
                                <option value="mods" ${s.autoUpdateScope === 'mods' ? 'selected' : ''}>Mods only</option>
                            </select>
                        </div>
                    </div>
                    <div class="row mb-2">
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">Check Interval (hours)</label>
                            <input type="number" min="1" max="168" class="form-control form-control-sm" id="ss-autoUpdateCheckIntervalHours" value="${s.autoUpdateCheckIntervalHours}" style="font-family:var(--font-mono)" ${tip('How often to look for a new Valheim build and newer mod versions. One check covers every world. Default: 6.')}>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">Quiet For (min)</label>
                            <input type="number" min="5" max="1440" class="form-control form-control-sm" id="ss-autoUpdateIdleMinutes" value="${s.autoUpdateIdleMinutes}" style="font-family:var(--font-mono)" ${tip('How long a world must show no players before it is updated. Default: 30.')}>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">Max Wait (hours)</label>
                            <input type="number" min="1" max="720" class="form-control form-control-sm" id="ss-autoUpdateMaxWaitHours" value="${s.autoUpdateMaxWaitHours}" style="font-family:var(--font-mono)" ${tip('How long to keep waiting for a world to go quiet. Default: 24.')}>
                        </div>
                    </div>
                    <div class="row mb-2">
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">After Max Wait</label>
                            <select class="form-control form-control-sm" id="ss-autoUpdateOnTimeout" ${tip('Keep waiting never interrupts anyone: a world that is always busy is simply never updated. Update anyway restarts it with players connected.')}>
                                <option value="wait" ${s.autoUpdateOnTimeout === 'wait' ? 'selected' : ''}>Keep waiting</option>
                                <option value="force" ${s.autoUpdateOnTimeout === 'force' ? 'selected' : ''}>Update anyway</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">Back Up First</label>
                            <select class="form-control form-control-sm" id="ss-autoUpdateBackupFirst" ${tip('Take a backup before stopping a world. If the backup fails the update is abandoned and nothing changes.')}>
                                <option value="1" ${s.autoUpdateBackupFirst == 1 ? 'selected' : ''}>Yes</option>
                                <option value="0" ${s.autoUpdateBackupFirst == 0 ? 'selected' : ''}>No</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label style="font-size:0.8rem;color:orchid">Window (start / hours)</label>
                            <div style="display:flex;gap:0.35rem;">
                                <input type="number" min="-1" max="23" class="form-control form-control-sm" id="ss-autoUpdateWindowStart" value="${s.autoUpdateWindowStart}" style="font-family:var(--font-mono)" ${tip('Server-local hour, 0-23. Leave at -1 to allow updates at any time of day.')}>
                                <input type="number" min="0" max="24" class="form-control form-control-sm" id="ss-autoUpdateWindowHours" value="${s.autoUpdateWindowHours}" style="font-family:var(--font-mono)" ${tip('How many hours the window lasts. 0 means no window.')}>
                            </div>
                        </div>
                    </div>
                    <div style="font-size:0.7rem;color:var(--text-muted);line-height:1.5;">
                        Player counts come from the PhValheim Companion on each running world and are
                        refreshed every two minutes. Set <b>Quiet For</b> to at least a few minutes so a
                        refresh always lands inside it.
                        A world with its own override under <b>Settings &rarr; Updates</b> keeps that
                        override &mdash; turning this on for all worlds does not overrule it.
                        <b>Pinned mods are never updated.</b>
                    </div>
                </div>


                <div style="margin-bottom: 1.5rem;">
                    ${sectionHead('Analytics', 'var(--text-muted)')}
                    <div class="row mb-2">
                        <div class="col-12">
                            <label style="font-size:0.8rem;color:orchid">Usage Analytics</label>
                            <select class="form-control form-control-sm" id="ss-analyticsEnabled">
                                <option value="1" ${s.analyticsEnabled == 1 ? 'selected' : ''}>Enabled</option>
                                <option value="0" ${s.analyticsEnabled == 0 ? 'selected' : ''}>Disabled</option>
                            </select>
                            <div style="margin-top:0.4rem;font-size:0.72rem;color:var(--text-muted);line-height:1.5;">
                                When enabled, this installation periodically sends anonymous usage data to the PhValheim developer — including hostname, version, kernel, CPU/memory/disk info, AI feature usage (keys present, not values), and world+mod list. No player data is collected. This helps understand how PhValheim is being used.
                            </div>
                        </div>
                    </div>
                </div>

                <div style="text-align:center;">
                    <button class="action-btn success" onclick="saveServerSettings()" id="ssSubmitBtn" style="padding:0.5rem 2rem;">Save Settings</button>
                    <div id="ssStatus" style="margin-top:0.75rem;font-size:0.85rem;"></div>
                </div>
            `;
            // The AI section is rendered from the live provider registry rather than
            // from the settings payload -- providers are rows in ai_providers now, not
            // four fixed columns in `settings`.
            window.initServerSettingsPage(s);
            aiRenderProviderList();
            // Highlight empty required fields with red border
            ['ss-gameDNS', 'ss-basePort', 'ss-steamAPIKey'].forEach(id => {
                const el = document.getElementById(id);
                if (el && !el.value.trim()) {
                    el.style.borderColor = 'var(--danger)';
                    el.style.boxShadow = '0 0 0 1px var(--danger)';
                }
            });
        } catch(e) {
            body.innerHTML = '<div style="text-align:center;padding:2rem;color:var(--danger)">Error loading settings</div>';
        }
    }

    function togglePasswordField(id) {
        const input = document.getElementById(id);
        const btn = input.parentElement.querySelector('button');
        if (input.type === 'password') {
            input.type = 'text';
            btn.textContent = 'hide';
        } else {
            input.type = 'password';
            btn.textContent = 'show';
        }
    }

    async function saveServerSettings() {
        if (window.serverSettingsPage && !window.serverSettingsPage.beforeSave()) return;
        const btn = document.getElementById('ssSubmitBtn');
        const status = document.getElementById('ssStatus');
        btn.disabled = true;
        btn.textContent = 'Saving...';
        status.textContent = '';

        const settingInt = (id, fallback) => { const n = Number(document.getElementById(id).value); return Number.isSafeInteger(n) ? n : fallback; };
        const payload = {
            gameDNS: document.getElementById('ss-gameDNS').value.trim(),
            basePort: settingInt('ss-basePort', 25000),
            sessionTimeout: settingInt('ss-sessionTimeout', 2592000),
            maxLogSize: settingInt('ss-maxLogSize', 1000000),
            timezone: document.getElementById('ss-timezone').value.trim() || 'Etc/UTC',
            steamAPIKey: document.getElementById('ss-steamAPIKey').value.trim(),
            publicTheme: document.getElementById('ss-publicTheme').value,
            loginTheme: document.getElementById('ss-loginTheme').value,
            disableSteamOverlay: document.getElementById('ss-disableSteamOverlay').checked ? 1 : 0,
            analyticsEnabled: parseInt(document.getElementById('ss-analyticsEnabled').value),
            thunderstoreApiKey: document.getElementById('ss-thunderstoreApiKey').value.trim(),
            hexiumApiKey: document.getElementById('ss-hexiumApiKey').value.trim(),
            thunderstoreEnabled: parseInt(document.getElementById('ss-thunderstoreEnabled').value),
            hexiumEnabled: parseInt(document.getElementById('ss-hexiumEnabled').value),
            modSyncIntervalHours: settingInt('ss-modSyncIntervalHours', 6),
            // Automatic updates (2.47). autoUpdateWindowStart uses ?? rather than || so an
            // explicit 0 (midnight) survives -- `|| -1` would turn a window starting at
            // midnight into "any time of day", which is not what was configured.
            autoUpdateMode: settingInt('ss-autoUpdateMode', 0),
            autoUpdateScope: document.getElementById('ss-autoUpdateScope').value,
            autoUpdateCheckIntervalHours: settingInt('ss-autoUpdateCheckIntervalHours', 6),
            autoUpdateIdleMinutes: settingInt('ss-autoUpdateIdleMinutes', 30),
            autoUpdateMaxWaitHours: settingInt('ss-autoUpdateMaxWaitHours', 24),
            autoUpdateOnTimeout: document.getElementById('ss-autoUpdateOnTimeout').value,
            autoUpdateBackupFirst: parseInt(document.getElementById('ss-autoUpdateBackupFirst').value),
            autoUpdateWindowStart: (v => Number.isNaN(v) ? -1 : v)(parseInt(document.getElementById('ss-autoUpdateWindowStart').value)),
            autoUpdateWindowHours: settingInt('ss-autoUpdateWindowHours', 0),
            backupIntervalMinutes: settingInt('ss-backupIntervalMinutes', 30),
            backupRequireActivity: parseInt(document.getElementById('ss-backupRequireActivity').value),
            backupCompression: document.getElementById('ss-backupCompression').value,
            backupCompressionHour: parseInt(document.getElementById('ss-backupCompressionHour').value),
            backupRetainAllHours: settingInt('ss-backupRetainAllHours', 24),
            backupRetainDailyDays: settingInt('ss-backupRetainDailyDays', 7),
            backupRetainWeeklyDays: settingInt('ss-backupRetainWeeklyDays', 30),
            backupRetainMonthlyMonths: settingInt('ss-backupRetainMonthlyMonths', 6),
            backupCpuPriority: parseInt(document.getElementById('ss-backupCpuPriority').value),
            backupIoPriority: document.getElementById('ss-backupIoPriority').value,
            backupCompressionLevel: settingInt('ss-backupCompressionLevel', 0),
        };

        try {
            const res = await fetch('adminAPI.php?action=saveServerSettings', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (data.success) {
                status.style.color = 'var(--success)';

                // Game DNS is the one setting that does not take effect on its own: each
                // world's quick_connect_servers.cfg is only rewritten when that world is
                // updated. Say so, and block the reload -- a status line would be wiped by
                // the reload a second later, which is how this has gone unnoticed for years.
                window.serverSettingsPage?.saved(payload);
                const newDns = payload.gameDNS;
                if (typeof window._ssOriginalGameDNS === 'string' && newDns !== window._ssOriginalGameDNS) {
                    status.textContent = 'Settings saved.';
                    window._ssOriginalGameDNS = newDns;
                    document.getElementById('gameDnsNoticeNew').textContent = newDns || '(empty)';
                    document.getElementById('gameDnsNoticeOverlay').classList.add('show');
                    return;
                }

                window._ssOriginalGameDNS = newDns;
                status.textContent = 'Settings saved.';
                return;
            } else {
                status.style.color = 'var(--danger)';
                status.textContent = data.error || 'Failed to save settings.';
            }
        } catch(e) {
            status.style.color = 'var(--danger)';
            status.textContent = 'Network error.';
        }

        window.serverSettingsPage?.saveFailed();
    }

    function closeServerSettingsModal(event) {
        if (isServerSettingsPage || !document.getElementById('serverSettingsOverlay')) return;
        if (!event || event.target === document.getElementById('serverSettingsOverlay')) {
            document.getElementById('serverSettingsOverlay').classList.remove('show');
        }
    }

    // Close server settings modal on Escape
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            closeServerSettingsModal();
            const migrationOverlay = document.getElementById('migrationNoticeOverlay');
            if (migrationOverlay) migrationOverlay.classList.remove('show');
        }
    });
    </script>

    <!-- ================================================================================
         Hugin Setup (2.45)

         The 2.44 panel had a "Context" dropdown whose whole job was choosing WHICH single
         log got pasted into the system prompt. That choice is gone: the model has tools
         and fetches what it needs, so the only context that remains is "which world am I
         asking about", which is a hint rather than a hard scope.
         ================================================================================ -->
    <div class="ai-panel" id="aiPanel">
        <div class="ai-panel-header">
            <span class="ai-panel-title">
                <!-- Hugin. Rendered server-side so he is present before any JS runs, and
                     restyled by class as the stream progresses -- the header copy is the
                     busy tell that stays visible when the transcript is scrolled away.
                     It is also the ORIGINAL that aiHuginNode() clones, so there is exactly
                     one drawing of this bird in the product. -->
                <?php echo huginSvg('idle ai-panel-hugin', 24); ?>
                Hugin <span style="opacity:.55;font-weight:400;">· Server assistant</span>
            </span>
            <button class="ai-panel-close" onclick="toggleAiPanel()" title="Close">&times;</button>
            <div class="ai-panel-selectors">
                <div class="ai-selector-group">
                    <label class="ai-selector-label">Model</label>
                    <!-- The <select> stays and remains the single source of truth: every
                         reader (aiCurrentSelection, the cookie, aiRenderModelSelect) keeps
                         working untouched. The combobox in front of it is a VIEW of its
                         options. A native select is unusable at 130 models -- OpenAI alone
                         returns that many -- because it has no way to type past the first
                         letter. -->
                    <select id="aiModelSelect" class="ai-context-select" onchange="aiOnModelChange()" style="display:none;"></select>
                    <div class="ai-modelpick" id="aiModelPick">
                        <button type="button" class="ai-modelpick-btn" id="aiModelBtn" onclick="aiModelPickToggle(event)">
                            <span id="aiModelBtnLabel">No provider configured</span>
                            <span class="ai-modelpick-caret">&#9662;</span>
                        </button>
                        <div class="ai-modelpick-pop" id="aiModelPop">
                            <input type="text" id="aiModelFilter" class="form-control form-control-sm"
                                   placeholder="Search models&hellip;" autocomplete="off"
                                   oninput="aiModelPickRender()" onkeydown="aiModelPickKey(event)">
                            <div class="ai-modelpick-list" id="aiModelList"></div>
                        </div>
                    </div>
                </div>
                <div class="ai-selector-group">
                    <label class="ai-selector-label">About</label>
                    <select id="aiWorldSelect" class="ai-context-select" onchange="aiOnWorldChange()">
                        <option value="">Whole server</option>
                    </select>
                </div>
            </div>
            <div class="ai-panel-toolbar">
                <select class="ai-context-select" id="aiChatSelect" aria-label="Chat history" title="Chat history" onchange="aiLoadHistory('chat', this.value)">
                    <option value="" disabled selected>New chat</option>
                </select>
                <button class="ai-chip-btn" id="aiOlderChats" onclick="aiLoadHistory('list')" hidden>Older chats</button>
                <button class="ai-chip-btn" id="aiNewChatBtn" onclick="aiNewChat()" title="Start a new conversation and keep saved chats">&#9998; New chat</button>
            </div>
            <div class="ai-panel-toolbar">
                <button class="ai-chip-btn" onclick="aiLoadDiagnostics(true)" title="Re-run the deterministic scan">&#8635; Rescan</button>
                <button class="ai-chip-btn" onclick="aiRefreshAllModels()" title="Re-query every provider for its current model list">&#10227; Refresh models</button>
                <button class="ai-chip-btn" onclick="aiWizOpen()" title="Add an AI provider">+ Provider</button>
            </div>
        </div>

        <div class="ai-panel-body">
            <div class="ai-diagnostics" id="aiDiagnostics"></div>
            <button class="ai-chip-btn" id="aiOlderTurns" onclick="aiLoadHistory('turns')" style="align-self:center;" hidden>Load older turns</button>
            <div class="ai-panel-messages" id="aiMessages"></div>
        </div>

        <div class="ai-panel-input">
            <div class="ai-quick-prompts" id="aiQuickPrompts"></div>
            <div class="ai-composer">
                <textarea id="aiInput" placeholder="Ask about a world, a log, mods, backups&hellip;" rows="2"></textarea>
                <button onclick="aiSend()" id="aiSendBtn" class="ai-send-btn" title="Send (Enter)">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/>
                    </svg>
                </button>
            </div>
            <div class="ai-footer" id="aiFooter"></div>
        </div>
    </div>
    <div class="ai-panel-overlay" id="aiOverlay" onclick="toggleAiPanel()"></div>

    <!-- Add-AI-provider wizard.
         z-index 1060 deliberately: this opens from the Server Settings modal, and the
         shared .mods-modal-overlay sits at the same level as that one. A stacked overlay
         left at the base z-index renders behind its own dim layer and cannot be dismissed. -->
    <div class="mods-modal-overlay" id="aiWizardOverlay" style="z-index:1060;" onclick="aiWizClose(event)">
        <div class="mods-modal" style="max-width:640px;" onclick="event.stopPropagation()">
            <div class="mods-modal-header">
                <h3 id="aiWizTitle">Add an AI provider</h3>
                <button class="mods-modal-close" onclick="aiWizClose()">&times;</button>
            </div>
            <div class="ai-wiz-steps" id="aiWizSteps"></div>
            <div class="mods-modal-body" id="aiWizBody" style="min-height:260px;"></div>
            <!-- Layout lives in .mods-modal-footer now; the inline flex here predated it and
                 set no padding, which is why Back and Next sat in the dialog corners. -->
            <div class="mods-modal-footer">
                <button class="action-btn" id="aiWizBack" onclick="aiWizGo(-1)">Back</button>
                <div id="aiWizStatus" style="flex:1;font-size:0.8rem;text-align:center;"></div>
                <button class="action-btn success" id="aiWizNext" onclick="aiWizGo(1)">Next</button>
            </div>
        </div>
    </div>

    <script>
    /* ================================================================================
     * Hugin chat client
     *
     * Endpoints:
     *   adminAPI.php?action=aiHistory        saved chats and plain turns
     *   adminAPI.php?action=getAiProviders   registry + live-discovered models
     *   adminAPI.php?action=aiDiagnostics    the deterministic scan (no model involved)
     *   aiStream.php                         SSE chat
     *
     * The model list is never hardcoded here either. If a provider stops offering a
     * model, it stops appearing - that is the entire fix for issue #83, and it only
     * holds if the client also refuses to keep its own copy.
     * ================================================================================ */

    let aiProviders   = [];     // [{id, label, kind, model, models:[...], ...}]
    let aiKinds       = {};
    let aiHistory     = [];     // Bounded provider context, independent of displayed pages.
    let aiChatId      = null;
    let aiSavedPairs  = 0;
    let aiTurnCursor  = null;
    let aiChatCursor  = null;
    let aiHistoryOpened = false;
    let aiHistoryRequest = null;
    let aiKnownWorlds = [];
    let aiBusy        = false;
    const AI_MAX_HISTORY = 500;

    /* ---- tiny Markdown renderer -------------------------------------------------
     * Deliberately small and escape-first: every model output is untrusted text, and
     * 2.44 asked the model for raw HTML and injected it. Fenced code is extracted
     * before anything else so that markup inside a code block is shown, not applied. */
    function aiEsc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    /* Markdown -> HTML for an answer bubble.
     *
     * Deliberately a small hand-rolled subset, not a library: this runs on every streaming
     * delta, so it has to be cheap, and it must never emit unescaped model output.
     *
     * Scope was set by reading what a SMALL model actually writes. Measured against
     * DeepSeek v4 Flash, the tables, rules and blockquotes below are all things it emits
     * routinely and 2.45 rendered as literal pipes and dashes -- which is most of what
     * made its answers look unformatted. Everything here is a construct that was observed,
     * not a guess at the CommonMark spec.
     */
    function aiMd(src) {
        const blocks = [];
        let s = String(src || '').replace(/\r\n/g, '\n');

        const stash = function (lang, code) {
            blocks.push('<pre><code class="lang-' + aiEsc(lang) + '">'
                      + aiEsc(code.replace(/\n$/, '')) + '</code></pre>');
            return '@@AIBLOCK' + (blocks.length - 1) + '@@';
        };
        s = s.replace(/```([a-zA-Z0-9_+-]*)\n([\s\S]*?)```/g, function (_, lang, code) {
            return stash(lang, code);
        });
        // A fence that was opened and never closed. Happens on every truncated answer and
        // whenever a small model simply forgets the closer; 2.45 rendered the whole tail as
        // prose with stray backticks in it.
        s = s.replace(/```([a-zA-Z0-9_+-]*)\n([\s\S]*)$/, function (_, lang, code) {
            return stash(lang, code);
        });

        s = aiEsc(s);
        s = s.replace(/`([^`\n]+)`/g, function (_, c) { return '<code>' + c + '</code>'; });
        s = s.replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<em>$2</em>');
        s = s.replace(/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener">$1</a>');
        // Level is kept so a ## subsection does not shout as loudly as a # title.
        s = s.replace(/^(#{1,6})\s+(.+?)\s*#*$/gm, function (_, h, t) {
            return '<strong class="ai-h ai-h' + h.length + '">' + t + '</strong>';
        });

        const lines = s.split('\n');
        const out   = [];

        // A list stack, so an indented sub-bullet nests instead of flattening into its
        // parent. Each frame is { tag, indent }.
        const stack = [];
        const closeLists = function (toIndent) {
            while (stack.length && (toIndent === null || stack[stack.length - 1].indent >= toIndent)) {
                out.push('</' + stack.pop().tag + '>');
            }
        };
        // A row is a table row only if the NEXT line is the |---|---| separator. Without
        // that check any prose containing a pipe would start a table.
        const isDivider = function (l) {
            return l !== undefined && /^\s*\|?[\s:|-]*-[\s:|-]*\|?\s*$/.test(l) && l.indexOf('|') >= 0;
        };
        const cells = function (l) {
            return l.replace(/^\s*\|/, '').replace(/\|\s*$/, '').split('|').map(function (c) { return c.trim(); });
        };

        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];

            // ---- table ----
            if (line.indexOf('|') >= 0 && isDivider(lines[i + 1])) {
                closeLists(null);
                const head  = cells(line);
                const align = cells(lines[i + 1]).map(function (c) {
                    if (/^:-+:$/.test(c)) return ' style="text-align:center"';
                    if (/^-+:$/.test(c))  return ' style="text-align:right"';
                    return '';
                });
                out.push('<table class="ai-table"><thead><tr>');
                head.forEach(function (c, n) { out.push('<th' + (align[n] || '') + '>' + c + '</th>'); });
                out.push('</tr></thead><tbody>');
                i += 2;
                for (; i < lines.length && lines[i].indexOf('|') >= 0; i++) {
                    out.push('<tr>');
                    cells(lines[i]).forEach(function (c, n) {
                        out.push('<td' + (align[n] || '') + '>' + c + '</td>');
                    });
                    out.push('</tr>');
                }
                i--;
                out.push('</tbody></table>');
                continue;
            }

            // ---- horizontal rule ----
            if (/^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
                closeLists(null);
                out.push('<hr class="ai-hr">');
                continue;
            }

            // ---- blockquote (the > is already &gt; by this point) ----
            const bq = line.match(/^\s*&gt;\s?(.*)$/);
            if (bq) {
                closeLists(null);
                const quoted = [bq[1]];
                while (i + 1 < lines.length) {
                    const nxt = lines[i + 1].match(/^\s*&gt;\s?(.*)$/);
                    if (!nxt) break;
                    quoted.push(nxt[1]);
                    i++;
                }
                out.push('<blockquote class="ai-quote">' + quoted.join('<br>') + '</blockquote>');
                continue;
            }

            // ---- list item ----
            const ul = line.match(/^(\s*)[-*+]\s+(.*)$/);
            const ol = line.match(/^(\s*)(\d+)[.)]\s+(.*)$/);
            if (ul || ol) {
                const tag    = ul ? 'ul' : 'ol';
                const indent = (ul ? ul[1] : ol[1]).replace(/\t/g, '  ').length;
                const body   = ul ? ul[2] : ol[3];

                while (stack.length && stack[stack.length - 1].indent > indent) {
                    out.push('</' + stack.pop().tag + '>');
                }
                const top = stack[stack.length - 1];
                if (!top || top.indent < indent) {
                    // start= so a list the model numbers from 3 is not silently renumbered.
                    out.push('<' + tag + (ol && ol[2] !== '1' ? ' start="' + ol[2] + '"' : '') + '>');
                    stack.push({ tag: tag, indent: indent });
                } else if (top.tag !== tag) {
                    out.push('</' + stack.pop().tag + '>');
                    out.push('<' + tag + (ol && ol[2] !== '1' ? ' start="' + ol[2] + '"' : '') + '>');
                    stack.push({ tag: tag, indent: indent });
                }
                out.push('<li>' + body + '</li>');
                continue;
            }

            closeLists(null);
            out.push(line.trim() === '' ? '' : '<div>' + line + '</div>');
        }
        closeLists(null);

        return out.join('\n').replace(/@@AIBLOCK(\d+)@@/g, function (_, i) { return blocks[+i]; });
    }

    /* ---- registry ---------------------------------------------------------------- */

    async function aiLoadProviders(refreshId, announce) {
        try {
            const url = 'adminAPI.php?action=getAiProviders' + (refreshId ? '&refresh=' + refreshId : '');
            const res = await fetch(url);
            const data = await res.json();
            if (!data.success) return;
            aiProviders = data.providers || [];
            aiKinds     = data.kinds || {};
            aiLimitSpec = data.limit_spec || {};
            aiRenderModelSelect();
            aiRenderQuickPrompts();
            if (announce) aiFoot(aiProviders.some(p=>p.models_error) ? 'Some model lists could not be refreshed. Check Hugin Setup.' : 'Model lists refreshed.');
        } catch (e) {
            console.error('AI provider load failed', e);
        }
    }

    /** Refresh every provider's catalogue, not just one. */
    async function aiRefreshAllModels() {
        aiFoot('Refreshing model lists...');
        for (const p of aiProviders) await aiLoadProviders(p.id, false);
        aiRenderProviderList();
        aiFoot(aiProviders.some(p=>p.models_error) ? 'Some providers failed to refresh. Previous lists were retained; check Hugin Setup.' : 'Model lists refreshed from every provider.');
    }

    function aiRenderModelSelect() {
        const sel = document.getElementById('aiModelSelect');
        if (!sel) return;
        const prev = sel.value || getCookie('aiModel');
        sel.innerHTML = '';

        const usable = aiProviders.filter(function (p) { return p.enabled; });
        if (!usable.length) {
            sel.innerHTML = '<option value="">No provider configured</option>';
            aiModelPickSync();
            return;
        }

        usable.forEach(function (p) {
            const g = document.createElement('optgroup');
            g.label = p.label;

            // A provider whose discovery failed still has to be usable: its pinned model
            // goes in the list on its own. Hiding it because api.openai.com had a bad
            // minute would make a transient outage look like a broken install.
            let models = (p.models || []).slice();
            const previousModel=prev && prev.startsWith(p.id+' ') ? prev.slice(String(p.id).length+1) : '';
            for (const id of [p.model,previousModel]) if (id && !models.some(m=>m.id===id)) models.push({id:id,label:id+' (not in fetched list)'});

            models.forEach(function (m) {
                const o = document.createElement('option');
                o.value = p.id + ' ' + m.id;
                o.textContent = (m.label || m.id) + (m.context ? '  · ' + Math.round(m.context / 1000) + 'k' : '');
                g.appendChild(o);
            });

            if (!models.length) {
                const o = document.createElement('option');
                o.value = p.id + ' ';
                o.textContent = p.models_error ? ('unavailable - ' + p.models_error) : 'no models';
                o.disabled = true;
                g.appendChild(o);
            }
            sel.appendChild(g);
        });

        // Restore the previous choice; otherwise the default provider's pinned model.
        if (prev && Array.prototype.some.call(sel.options, function (o) { return o.value === prev; })) {
            sel.value = prev;
        } else {
            const def = usable.find(function (p) { return p.is_default; }) || usable[0];
            const want = def.id + ' ' + (def.model || (def.models[0] || {}).id || '');
            if (Array.prototype.some.call(sel.options, function (o) { return o.value === want; })) sel.value = want;
        }
        aiModelPickSync();   // the button is the only visible part; it must follow the select
    }

    function aiCurrentSelection() {
        const v = (document.getElementById('aiModelSelect') || {}).value || '';
        const i = v.indexOf(' ');
        if (i < 0) return { providerId: 0, model: '' };
        return { providerId: parseInt(v.slice(0, i), 10) || 0, model: v.slice(i + 1) };
    }

    function aiOnModelChange() {
        setCookie('aiModel', document.getElementById('aiModelSelect').value);
        aiModelPickSync();
    }

    /* ---- searchable model picker -----------------------------------------------------
     *
     * A thin view over #aiModelSelect. It never holds state of its own: picking a row sets
     * the select's value and fires its change handler, so the cookie, aiCurrentSelection()
     * and every other reader stay authoritative and unaware this exists.
     */
    function aiModelPickSync() {
        const sel = document.getElementById('aiModelSelect');
        const lab = document.getElementById('aiModelBtnLabel');
        if (!sel || !lab) return;
        const opt = sel.options[sel.selectedIndex];
        lab.textContent = opt ? opt.textContent.trim() : 'No provider configured';
        lab.title = lab.textContent;
    }

    function aiModelPickToggle(e) {
        if (e) e.stopPropagation();
        const pop = document.getElementById('aiModelPop');
        const open = pop.classList.toggle('open');
        if (open) {
            const f = document.getElementById('aiModelFilter');
            f.value = '';
            aiModelPickRender();
            f.focus();
        }
    }

    /* Starred models.
     *
     * Kept in a cookie, like aiModel and aiWorld beside it, rather than a new settings
     * column: this is a per-operator view preference, it needs no migration, and it works
     * on an already-running install the moment the image is pulled. Losing it to a cleared
     * cookie costs one click per model to rebuild.
     *
     * Capped, because a cookie is sent on EVERY request to this origin — an unbounded
     * favourites list would quietly add weight to every page load and API call in the admin.
     */
    const AI_FAV_MAX = 24;

    function aiFavList() {
        try {
            const v = JSON.parse(getCookie('aiFavModels') || '[]');
            return Array.isArray(v) ? v : [];
        } catch (e) { return []; }
    }

    function aiFavToggle(value) {
        let f = aiFavList();
        f = f.indexOf(value) >= 0 ? f.filter(function (x) { return x !== value; })
                                  : [value].concat(f).slice(0, AI_FAV_MAX);
        setCookie('aiFavModels', JSON.stringify(f));
        aiModelPickRender();
    }

    function aiModelPickRender() {
        const sel  = document.getElementById('aiModelSelect');
        const list = document.getElementById('aiModelList');
        const q    = (document.getElementById('aiModelFilter').value || '').toLowerCase().trim();
        if (!sel || !list) return;

        const fav     = aiFavList();
        const matches = function (o) {
            return !o.disabled && (!q || (o.textContent + ' ' + o.value).toLowerCase().indexOf(q) >= 0);
        };
        const row = function (o, providerLabel) {
            const starred = fav.indexOf(o.value) >= 0;
            return '<div class="ai-modelpick-item' + (o.value === sel.value ? ' sel' : '') + '">'
                 +   '<button type="button" class="ai-modelpick-star' + (starred ? ' on' : '') + '"'
                 +     ' data-star="' + aiEsc(o.value) + '"'
                 +     ' title="' + (starred ? 'Unpin' : 'Pin to the top') + '">'
                 +     (starred ? '★' : '☆')
                 +   '</button>'
                 +   '<button type="button" class="ai-modelpick-row" data-v="' + aiEsc(o.value) + '">'
                 +     aiEsc(o.textContent.trim())
                 +     (providerLabel ? '<span class="ai-modelpick-prov">' + aiEsc(providerLabel) + '</span>' : '')
                 +   '</button>'
                 + '</div>';
        };

        let html = '';

        // Starred first, in the order they were starred. Rendered from the LIVE options, so
        // a model that has since been retired upstream simply stops appearing — the cookie
        // keeps it in case a transient discovery failure brings it back.
        const all = [...sel.querySelectorAll('option')];
        const favRows = fav
            .map(function (v) { return all.find(function (o) { return o.value === v; }); })
            .filter(function (o) { return o && matches(o); });
        if (favRows.length) {
            html += '<div class="ai-modelpick-group">★ Pinned</div>';
            favRows.forEach(function (o) {
                const grp = o.closest('optgroup');
                html += row(o, grp ? grp.label : '');
            });
        }

        // Then every provider, with its own heading. Headings survive filtering because with
        // two providers configured "gpt" and "claude" are different answers to one query.
        for (const grp of sel.querySelectorAll('optgroup')) {
            const rows = [...grp.querySelectorAll('option')].filter(matches);
            if (!rows.length) continue;
            html += '<div class="ai-modelpick-group">' + aiEsc(grp.label) + '</div>';
            rows.forEach(function (o) { html += row(o, ''); });
        }

        list.innerHTML = html || '<div class="ai-modelpick-empty">No model matches &ldquo;' + aiEsc(q) + '&rdquo;.</div>';

        list.querySelectorAll('.ai-modelpick-row').forEach(function (b) {
            b.addEventListener('click', function () {
                sel.value = b.getAttribute('data-v');
                aiOnModelChange();
                document.getElementById('aiModelPop').classList.remove('open');
            });
        });
        list.querySelectorAll('.ai-modelpick-star').forEach(function (b) {
            b.addEventListener('click', function (e) {
                // Without this the star's click bubbles to the row and selects the model,
                // closing the popup — pinning something would silently switch to it.
                e.stopPropagation();
                aiFavToggle(b.getAttribute('data-star'));
            });
        });
    }

    function aiModelPickKey(e) {
        if (e.key === 'Escape') { document.getElementById('aiModelPop').classList.remove('open'); return; }
        if (e.key !== 'Enter') return;
        // Enter takes the first match, which is the whole point of typing three letters.
        const first = document.querySelector('#aiModelList .ai-modelpick-row');
        if (first) first.click();
    }

    // Click-away. Registered once, not per-open, so repeated opening cannot stack handlers.
    document.addEventListener('click', function (e) {
        const pick = document.getElementById('aiModelPick');
        if (pick && !pick.contains(e.target)) {
            const pop = document.getElementById('aiModelPop');
            if (pop) pop.classList.remove('open');
        }
    });

    function aiOnWorldChange() {
        setCookie('aiWorld', document.getElementById('aiWorldSelect').value);
        aiLoadDiagnostics(false);
        aiRenderQuickPrompts();
    }

    function aiRenderContextOptions() {
        const sel = document.getElementById('aiWorldSelect');
        if (!sel) return;
        const prev = sel.value || getCookie('aiWorld') || '';
        sel.innerHTML = '<option value="">Whole server</option>';
        aiKnownWorlds.forEach(function (n) {
            const o = document.createElement('option');
            o.value = n; o.textContent = n;
            sel.appendChild(o);
        });
        if (prev && aiKnownWorlds.indexOf(prev) >= 0) sel.value = prev;
    }

    /* ---- diagnostics (no model involved) ------------------------------------------ */

    async function aiLoadDiagnostics(force) {
        const box = document.getElementById('aiDiagnostics');
        if (!box) return;
        const world = (document.getElementById('aiWorldSelect') || {}).value || '';
        box.innerHTML = '<div class="ai-diag-loading">Scanning logs, mods, backups and services&hellip;</div>';
        try {
            const res  = await fetch('adminAPI.php?action=aiDiagnostics&world=' + encodeURIComponent(world));
            const data = await res.json();
            aiRenderDiagnostics(data.findings || []);
        } catch (e) {
            box.innerHTML = '<div class="ai-diag-loading">Scan failed: ' + aiEsc(e.message) + '</div>';
        }
    }

    function aiRenderDiagnostics(findings) {
        const box = document.getElementById('aiDiagnostics');
        if (!box) return;
        if (!findings.length) { box.innerHTML = ''; return; }

        const icon = { critical: '✕', warning: '!', info: 'i' };
        box.innerHTML = findings.map(function (f, i) {
            const ev = (f.evidence || []).length
                ? '<pre class="ai-diag-evidence">' + aiEsc(f.evidence.slice(0, 12).join('\n')) + '</pre>'
                : '';
            return '<div class="ai-diag ai-diag-' + aiEsc(f.severity) + '">'
                 +   '<div class="ai-diag-head">'
                 +     '<span class="ai-diag-badge">' + (icon[f.severity] || '?') + '</span>'
                 +     '<span class="ai-diag-title">' + aiEsc(f.title) + '</span>'
                 +   '</div>'
                 +   '<div class="ai-diag-detail">' + aiEsc(f.detail) + '</div>'
                 +   ev
                 +   (f.ask ? '<button class="ai-diag-ask" data-i="' + i + '">Ask AI about this &rarr;</button>' : '')
                 + '</div>';
        }).join('');

        box.querySelectorAll('.ai-diag-ask').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const f = findings[parseInt(btn.getAttribute('data-i'), 10)];
                if (f && f.world) {
                    const sel = document.getElementById('aiWorldSelect');
                    if (sel && aiKnownWorlds.indexOf(f.world) >= 0) sel.value = f.world;
                }
                aiSend(f.ask);
            });
        });
    }

    async function aiRenderNoProviderNotice() {
        await aiInitialProviders;
        const box = document.getElementById('aiMessages');
        if (!box || box.querySelector('.ai-message')) return;
        if (aiProviders.filter(function (p) { return p.enabled; }).length) return;
        aiAppend('assistant',
            'No AI provider is configured yet, so I cannot answer questions.\n\n'
          + 'The health scan above still runs - it is plain pattern matching and needs no model at all.\n\n'
          + 'Add a provider with **+ Provider** above. OpenAI, Anthropic and Gemini take an API key; '
          + 'Ollama, vLLM, LM Studio and llama.cpp just need a URL.');
    }

    /* ---- quick prompts ------------------------------------------------------------ */

    function aiRenderQuickPrompts() {
        const box = document.getElementById('aiQuickPrompts');
        if (!box) return;
        const world = (document.getElementById('aiWorldSelect') || {}).value || '';

        const prompts = world ? [
            ["Why won't it start?",  "World '" + world + "' is not starting correctly. Read its log since the most recent server start and tell me the cause."],
            ['Check its mods',       "Compare the mods configured for world '" + world + "' against what BepInEx actually loaded, and list anything missing or failing."],
            ['Backups OK?',          "Is world '" + world + "' backing up on schedule? Check the backup log if it is not."],
            ['Who can join?',        "Explain exactly who can currently join world '" + world + "' and whether that matches how it is configured."]
        ] : [
            ['Full health check',    'Run a full health check of this server and tell me what needs my attention, most urgent first.'],
            ['Any world broken?',    'Check every world and tell me if any of them are failing to start or run correctly.'],
            ['Mod catalogue status', 'Is the mod catalogue syncing correctly? When did each source last update?'],
            ['Disk and memory',      'How is this host doing on disk, memory and CPU, and is anything at risk?']
        ];

        box.innerHTML =
            '<button class="ai-quick-prompt ai-quick-prompt-meta" data-local="capabilities">'
          + 'What can Hugin do for me?</button>'
          + prompts.map(function (p) {
                return '<button class="ai-quick-prompt" data-q="' + aiEsc(p[1]) + '">' + aiEsc(p[0]) + '</button>';
            }).join('');

        box.querySelectorAll('.ai-quick-prompt').forEach(function (b) {
            b.addEventListener('click', function () {
                // The capability answer is rendered server-side from the action catalogue
                // and never goes near the model. Asked of an LLM, "what can you do" is an
                // invitation to invent: it would cheerfully offer to restore a backup,
                // because that is what a server manager plausibly does. This is the one
                // answer that has to be exactly right, so it is generated from the same
                // catalogue that decides what actually runs -- and it still works when the
                // operator's model cannot call tools at all.
                if (b.getAttribute('data-local') === 'capabilities') { aiShowCapabilities(); return; }
                aiSend(b.getAttribute('data-q'));
            });
        });
    }

    /* A reply produced WITHOUT tools must say so, once per conversation.
     *
     * The endpoint refused the tools parameter, so Hugin answered from the live-state
     * summary in its prompt and general knowledge alone — it could not read a log, check a
     * world, or change anything. An answer like that is often still useful and is always
     * indistinguishable from a real investigation unless we label it. */
    let aiDegradedShown = false;
    function aiDegradedNotice(kind) {
        if (aiDegradedShown) return;
        aiDegradedShown = true;
        const box = document.getElementById('aiMessages');
        const el  = document.createElement('div');
        el.className = 'ai-degraded';
        el.innerHTML =
            '<strong>&#9888; This model can\'t use tools.</strong> '
          + 'Hugin answered from the server summary and general knowledge only — it did not '
          + 'read any log, inspect any world, or change anything, and it cannot propose '
          + 'changes. Pick a model that supports function calling for the full assistant.';
        box.appendChild(el);
        box.scrollTop = box.scrollHeight;
    }

    /* ---- confirm cards -------------------------------------------------------------
     *
     * Hugin proposes; the operator decides. The card is built from the SERVER's summary,
     * never from the model's description of what it is doing -- when those two disagree,
     * this is the moment that matters, and the operator should see the truth rather than
     * the claim.
     *
     * The browser holds nothing but an opaque token. It cannot alter what will run.
     */
    function aiRenderProposals(list) {
        if (!list || !list.length) return;
        const box = document.getElementById('aiMessages');

        list.forEach(function (p) {
            const card = document.createElement('div');
            card.className = 'ai-proposal' + (p.typed ? ' danger' : '');

            const mins = Math.max(1, Math.round((p.expires || 900) / 60));
            let html =
                '<div class="ai-proposal-head">'
              +   '<span class="ai-proposal-icon">' + (p.typed ? '&#9888;' : '&#10003;') + '</span>'
              +   '<span class="ai-proposal-title">' + (p.typed ? 'Confirm — this cannot be undone' : 'Waiting for your confirmation') + '</span>'
              + '</div>'
              + '<div class="ai-proposal-body">' + aiEsc(p.summary) + '</div>';

            if (p.typed) {
                html += '<div class="ai-proposal-typed">'
                     +    '<label>Type <strong>' + aiEsc(p.typed) + '</strong> to confirm</label>'
                     +    '<input type="text" class="form-control pv-input ai-proposal-name" '
                     +         'autocomplete="off" spellcheck="false" placeholder="' + aiEsc(p.typed) + '">'
                     +  '</div>';
            }

            html += '<div class="ai-proposal-actions">'
                 +    '<button class="ai-proposal-apply">Apply</button>'
                 +    '<button class="ai-proposal-dismiss">Dismiss</button>'
                 +    '<span class="ai-proposal-note">expires in ' + mins + ' min</span>'
                 +  '</div>';

            card.innerHTML = html;
            box.appendChild(card);

            const applyBtn = card.querySelector('.ai-proposal-apply');
            const dropBtn  = card.querySelector('.ai-proposal-dismiss');
            const nameIn   = card.querySelector('.ai-proposal-name');
            const note     = card.querySelector('.ai-proposal-note');

            function settle(cls, msg) {
                card.classList.add(cls);
                applyBtn.remove(); dropBtn.remove();
                if (nameIn) nameIn.closest('.ai-proposal-typed').remove();
                note.textContent = msg;
            }

            applyBtn.addEventListener('click', async function () {
                applyBtn.disabled = true; dropBtn.disabled = true;
                note.textContent = 'Applying…';
                try {
                    const r = await fetch('adminAPI.php?action=applyAiProposal', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ token: p.token, typed: nameIn ? nameIn.value : '' })
                    });
                    const d = await r.json();
                    if (d.success) {
                        settle('applied', d.message || 'Done.');
                        // Lifecycle actions move worlds.mode; the engine picks that up on
                        // its next two-second tick. The worlds table already self-polls,
                        // but nudge it so the result is visible now rather than up to
                        // POLL_INTERVAL later.
                        //
                        // fetchWorldStatus, NOT refreshWorlds -- the latter does not exist,
                        // and a `typeof x === 'function'` guard around a name that is never
                        // defined is silently dead code that reads as working.
                        setTimeout(fetchWorldStatus, 2500);
                    } else {
                        // NOT settled: a refusal is usually recoverable (wrong name typed,
                        // state moved on). Leave the buttons so the operator can retry.
                        applyBtn.disabled = false; dropBtn.disabled = false;
                        note.textContent = d.error || 'That could not be applied.';
                        card.classList.add('refused');
                    }
                } catch (e) {
                    applyBtn.disabled = false; dropBtn.disabled = false;
                    note.textContent = 'Could not reach the server: ' + e.message;
                }
            });

            dropBtn.addEventListener('click', async function () {
                try {
                    await fetch('adminAPI.php?action=dismissAiProposal', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ token: p.token })
                    });
                } catch (e) { /* the row expires on its own; nothing to recover */ }
                settle('dismissed', 'Dismissed.');
            });

            if (nameIn) nameIn.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); applyBtn.click(); }
            });
        });

        box.scrollTop = box.scrollHeight;
    }

    async function aiShowCapabilities() {
        if (aiBusy) return;
        if (aiHistoryRequest) await aiHistoryRequest;
        if (aiBusy) return;
        aiAppend('user', 'What can Hugin do for me?');
        const bubble = aiAppend('assistant', '_Reading my own catalogue&hellip;_');
        try {
            const r = await fetch('adminAPI.php?action=aiCapabilities');
            const d = await r.json();
            if (!d.success) throw new Error(d.error || 'Could not read the catalogue.');
            bubble.querySelector('.ai-message-content').innerHTML = aiMd(d.markdown);
        } catch (e) {
            bubble.classList.add('error');
            bubble.querySelector('.ai-message-content').textContent =
                'Could not list my capabilities: ' + e.message;
        }
        // Kept out of aiHistory on purpose: it is a UI affordance, not part of the
        // conversation, and feeding a long capability dump back as context on every
        // subsequent turn would cost tokens for no benefit.
        if (bubble.isConnected) document.getElementById('aiMessages').parentElement.scrollTop = 1e9;
    }

    /* ---- Hugin ---------------------------------------------------------------------
     *
     * Inline SVG rather than a file: the admin UI ships as PHP + CSS with no image
     * pipeline, and a <img> here would be one more 404 to get wrong on a subpath install.
     * Every state he can be in corresponds to an actual SSE event, so he is a progress
     * indicator that cannot lie about whether work is happening.
     */
    /* Clone the raven already in the panel header rather than describing him a second time.
     * The artwork is authored once, in includes/hugin.php; a JS string copy would be a
     * second drawing that silently stops matching the first the moment either is edited. */
    function aiHuginNode(state, size) {
        const src = document.querySelector('.ai-panel-hugin');
        if (!src) return null;
        const el = src.cloneNode(true);
        el.setAttribute('class', 'ai-hugin ' + (state || 'idle'));
        el.setAttribute('width',  size || 36);
        el.setAttribute('height', size || 36);
        return el;
    }

    /* What Hugin says he is doing. Keyed on the tool the model actually called, so the
     * line is never a generic "Thinking..." when the truth is available. */
    const AI_TOOL_PHRASE = {
        get_diagnostics:     'Scanning for faults',
        list_worlds:         'Taking stock of the worlds',
        get_world:           'Looking up the world settings',
        list_logs:           'Finding the right log',
        read_log:            'Reading the log',
        search_log:          'Searching the log',
        get_world_mods:      'Checking which mods should be installed',
        get_mod_sync_status: 'Checking the mod catalogues',
        get_backup_status:   'Checking the backups',
        get_system_health:   'Checking the host'
    };

    function aiToolPhrase(name, args) {
        const base = AI_TOOL_PHRASE[name] || ('Running ' + name);
        const a    = args || {};
        if (a.file)    return base + ' — ' + a.file;
        if (a.world)   return base + ' — ' + a.world;
        if (a.pattern) return base + ' for "' + a.pattern + '"';
        return base;
    }

    /* ---- chat --------------------------------------------------------------------- */

    function aiMessage(role, text) {
        const el  = document.createElement('div');
        el.className = 'ai-message ' + role;
        el.innerHTML = '<div class="ai-message-content">' + (role === 'user' ? aiEsc(text) : aiMd(text)) + '</div>';
        return el;
    }

    function aiAppend(role, text) {
        const box = document.getElementById('aiMessages');
        const el = aiMessage(role, text);
        box.appendChild(el);
        box.parentElement.scrollTop = box.parentElement.scrollHeight;
        return el;
    }

    function aiFoot(msg) {
        const f = document.getElementById('aiFooter');
        if (f) f.textContent = msg || '';
    }

    function aiChatControls() {
        const locked = aiBusy || !!aiHistoryRequest;
        for (const id of ['aiChatSelect', 'aiNewChatBtn', 'aiOlderChats', 'aiOlderTurns']) {
            document.getElementById(id).disabled = locked;
        }
        document.getElementById('aiSendBtn').disabled = aiBusy;
    }

    function aiLoadHistory(mode, id = aiChatId) {
        if (aiBusy || aiHistoryRequest) return;
        aiHistoryRequest = aiReadHistory(mode, id).finally(function () {
            aiHistoryRequest = null;
            aiChatControls();
        });
        aiChatControls();
    }

    async function aiReadHistory(mode, id) {
        const select = document.getElementById('aiChatSelect');
        const older = document.getElementById('aiOlderChats');
        // Prefer stable server cursors when available. Count only saved pairs and chats otherwise.
        const offset = mode === 'turns' ? (aiTurnCursor ?? aiSavedPairs) : 0;
        const listOffset = mode === 'list' ? (aiChatCursor ?? select.options.length - 1) : 0;
        let url = 'adminAPI.php?action=aiHistory&offset=' + offset + '&list_offset=' + listOffset;
        if (id) url += '&chat_id=' + encodeURIComponent(id);
        aiFoot('Loading chat history…');
        try {
            const res = await fetch(url, { cache: 'no-store' });
            const data = await res.json();
            if (!data.success) throw new Error(data.error || 'History unavailable');
            if (mode === 'latest' || mode === 'list') {
                const known = new Set(Array.from(select.options, o => o.value));
                for (const chat of data.chats) {
                    if (!known.has(chat.id)) select.add(new Option(chat.title, chat.id));
                }
                aiChatCursor = data.next_list_offset ?? null;
                older.hidden = !data.more_chats;
                older.textContent = 'Older chats';
            }
            if (mode !== 'list') {
                if (id && data.chat_id !== id) throw new Error('Chat unavailable');
                aiDisplayTurns(data.chat_id, data.turns, data.more, mode === 'turns');
                aiTurnCursor = data.next_offset ?? null;
            }
            aiFoot('');
            return true;
        } catch (e) {
            if (mode === 'latest') {
                older.textContent = 'Load chats';
                older.hidden = false;
            }
            aiFoot('Could not load chat history: ' + e.message);
            return false;
        } finally {
            select.value = aiChatId || '';
        }
    }

    function aiDisplayTurns(id, turns, more, prepend) {
        const box = document.getElementById('aiMessages');
        const body = box.parentElement;
        const page = document.createDocumentFragment();
        for (const turn of turns) {
            page.append(aiMessage('user', turn.user), aiMessage('assistant', turn.assistant));
        }
        const anchor = prepend && box.firstElementChild;
        const top = anchor && anchor.getBoundingClientRect().top;
        document.getElementById('aiOlderTurns').hidden = !more;
        if (prepend) {
            box.prepend(page);
            if (anchor) body.scrollTop += anchor.getBoundingClientRect().top - top;
        } else {
            aiChatId = id;
            aiSavedPairs = 0;
            aiDegradedShown = false;
            aiHistory = turns.slice(-AI_MAX_HISTORY / 2).flatMap(turn => [
                {role: 'user', content: turn.user}, {role: 'assistant', content: turn.assistant}
            ]);
            box.replaceChildren(page);
            aiRenderNoProviderNotice();
            body.scrollTop = turns.length ? body.scrollHeight : 0;
        }
        aiSavedPairs += turns.length;
    }

    function aiNewChat() {
        if (aiBusy || aiHistoryRequest) return;
        aiDisplayTurns(null, [], false, false);
        aiTurnCursor = null;
        document.getElementById('aiChatSelect').value = '';
        document.getElementById('aiInput').value = '';
        aiFoot('');
        document.getElementById('aiInput').focus();
    }

    function aiRecordReply(result, text, reply, summary) {
        if (summary) aiHistory = [{ role: 'user', content: summary }];
        aiHistory.push({ role: 'user', content: text }, { role: 'assistant', content: reply });
        aiHistory = aiHistory.slice(-AI_MAX_HISTORY);

        if (result.chat_id) {
            aiChatId = result.chat_id;
            const select = document.getElementById('aiChatSelect');
            const option = Array.from(select.options).find(o => o.value === aiChatId)
                        || new Option(text.slice(0, 80), aiChatId);
            select.insertBefore(option, select.options[1] || null);
            select.value = aiChatId;
            if (!result.history_error) aiSavedPairs++;
        }
        const box = document.getElementById('aiMessages');
        if (result.history_error) {
            const warning = document.createElement('div');
            warning.className = 'ai-degraded';
            warning.setAttribute('role', 'alert');
            warning.textContent = 'Reply complete. ' + result.history_error;
            box.appendChild(warning);
        }
        box.parentElement.scrollTop = box.parentElement.scrollHeight;
    }

    async function aiSend(preset) {
        if (aiBusy) return;
        const input = document.getElementById('aiInput');
        const text  = (preset !== undefined ? preset : input.value).trim();
        if (!text) return;

        const panel = document.getElementById('aiPanel');
        if (!panel.classList.contains('open')) toggleAiPanel();

        aiBusy = true;
        aiChatControls();
        try {
            if (aiHistoryRequest && !(await aiHistoryRequest)) {
                if (preset !== undefined && !input.value) input.value = text;
                return;
            }
            await aiInitialProviders;
            const sel = aiCurrentSelection();
            if (!sel.providerId || !sel.model) {
                aiAppend('error', 'Pick a provider and model first, or add one with **+ Provider**.');
                return;
            }
            if (preset === undefined && input.value.trim() === text) input.value = '';
            await aiSendTurn(text, sel);
        } finally {
            aiBusy = false;
            aiChatControls();
        }
    }

    async function aiSendTurn(text, sel) {
        aiAppend('user', text);

        const bubble  = aiAppend('assistant', '');
        const content = bubble.querySelector('.ai-message-content');
        const trace   = document.createElement('div');
        trace.className = 'ai-trace';
        bubble.insertBefore(trace, content);
        content.innerHTML = '<span class="ai-cursor"></span>';

        const started = Date.now();
        let acc = '';

        // ---- the working strip -------------------------------------------------------
        // Before this, a 17-second tool-calling answer showed a blinking caret and nothing
        // else. There was no way to tell thinking from hung, and no sign that the helper
        // was reading anything at all until the finished answer landed all at once.
        const work = document.createElement('div');
        work.className = 'ai-working';
        work.innerHTML = '<div class="ai-working-text"><span>Thinking</span>'
                       +   '<div class="ai-working-sub"></div></div>'
                       + '<div class="ai-working-timer">0.0s</div>';
        const cloned = aiHuginNode('thinking');
        if (cloned) work.insertBefore(cloned, work.firstChild);
        bubble.insertBefore(work, trace);

        const raven   = work.querySelector('.ai-hugin');
        const workTxt = work.querySelector('.ai-working-text');
        const workSub = work.querySelector('.ai-working-sub');
        const header  = document.querySelector('.ai-panel-hugin');
        let   toolCount = 0, lastRow = null;

        const setState = function (st) {
            raven.className = 'ai-hugin ' + st;
            if (header) header.className = 'ai-hugin ai-panel-hugin ' + st;
        };
        // Re-creating the <span> is what replays the crossfade animation.
        const say = function (msg, sub) {
            workTxt.firstChild.replaceWith(Object.assign(document.createElement('span'), { textContent: msg }));
            if (sub !== undefined) workSub.textContent = sub;
        };
        const timer = setInterval(function () {
            work.querySelector('.ai-working-timer').textContent =
                ((Date.now() - started) / 1000).toFixed(1) + 's';
        }, 100);
        // Marks the previous tool row finished: the stream tells us a tool STARTED, and the
        // next event is proof the one before it returned.
        const settleLastRow = function () {
            if (!lastRow) return;
            lastRow.classList.remove('running');
            lastRow.classList.add('done');
            lastRow.querySelector('.ai-trace-mark').textContent = '✓';
            lastRow = null;
        };
        let finished = false;
        const finish = function (st, msg) {
            if (finished) return;               // called from the done branch AND the tail
            finished = true;
            clearInterval(timer);
            settleLastRow();
            setState(st);
            if (msg) aiFoot(msg);
            // Let the cheer (or the slump) actually play before the strip goes. Removing it
            // in the same tick as setting the state means the animation is authored, applied
            // and destroyed within one frame, and nobody ever sees it.
            if (st === 'done' || st === 'error') {
                say(st === 'done' ? 'Done' : 'Gave up', '');
                setTimeout(function () { work.remove(); }, 780);
            }
            if (header) setTimeout(function () { header.className = 'ai-hugin ai-panel-hugin idle'; }, 820);
        };

        const request = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                chat_id:     aiChatId,
                message:     text,
                history:     aiHistory,
                world:       (document.getElementById('aiWorldSelect') || {}).value || '',
                provider_id: sel.providerId,
                model:       sel.model
            })
        };
        let streamStarted = false;
        let summary = null;
        try {
            const res = await fetch('aiStream.php', request);

            if (!res.ok || !res.body) throw new Error('HTTP ' + res.status);

            const reader  = res.body.getReader();
            const decoder = new TextDecoder();
            let buf = '';

            stream: for (;;) {
                const chunk = await reader.read();
                if (chunk.done) break;
                buf += decoder.decode(chunk.value, { stream: true });

                // SSE framing: events are separated by a blank line.
                let sep;
                while ((sep = buf.indexOf('\n\n')) >= 0) {
                    const block = buf.slice(0, sep);
                    buf = buf.slice(sep + 2);
                    const line = block.split('\n').find(function (l) { return l.indexOf('data:') === 0; });
                    if (!line) continue;

                    let ev;
                    try { ev = JSON.parse(line.slice(5).trim()); } catch (e) { continue; }
                    streamStarted = true;

                    if (ev.type === 'delta') {
                        if (acc === '') {
                            // First character of the answer: the investigation is over.
                            settleLastRow();
                            setState('speaking');
                            say('Writing it up', '');
                        }
                        acc += ev.text;
                        content.innerHTML = aiMd(acc) + '<span class="ai-cursor"></span>';
                        document.getElementById('aiMessages').parentElement.scrollTop = 1e9;
                    } else if (ev.type === 'memory') {
                        summary = ev.summary;
                    } else if (['compaction','queue','waiting','context'].includes(ev.type)) {
                        aiFoot(ev.type==='context' ? 'Estimated context: '+ev.tokens+' / '+ev.budget+' tokens · '+ev.reserved+' reserved for reply' : ev.text);
                    } else if (ev.type === 'tool') {
                        // TEXT BEFORE A TOOL CALL IS NOT THE ANSWER.
                        //
                        // Small models think out loud between rounds. Measured on DeepSeek
                        // v4 Flash: a health-summary answer arrived as six paragraphs of
                        // "Let me check whether... I should be careful... I now have enough
                        // to write the summary" and THEN the actual summary. Every round
                        // streams through the same bubble, so all of it piled up in one
                        // answer and the real content was below the fold.
                        //
                        // A tool call is proof the model was still investigating, so
                        // whatever it typed first was narration. The trace strip already
                        // records what it looked at, which is the part worth keeping.
                        // aiConverse returns only the FINAL round as `content`, so the
                        // authoritative answer replayed on `done` agrees with this.
                        if (acc !== '') {
                            acc = '';
                            content.innerHTML = '<span class="ai-cursor"></span>';
                        }
                        // Show what the model actually looked at. This is the difference
                        // between "trust me" and a citation the operator can check.
                        settleLastRow();
                        toolCount++;
                        setState('working');
                        say(aiToolPhrase(ev.name, ev.args),
                            toolCount + (toolCount === 1 ? ' source consulted' : ' sources consulted'));

                        const row = document.createElement('div');
                        row.className = 'ai-trace-row running';
                        const args = Object.keys(ev.args || {}).map(function (k) {
                            return k + '=' + JSON.stringify(ev.args[k]);
                        }).join(', ');
                        row.innerHTML = '<span class="ai-trace-mark">⚙</span> '
                                      + aiEsc(ev.name + '(' + args + ')');
                        trace.appendChild(row);
                        lastRow = row;
                    } else if (ev.type === 'error') {
                        finish('error');
                        bubble.className = 'ai-message error';
                        content.innerHTML = aiMd('**' + ev.error + '**');
                        acc = '';
                        // A proposal written before the turn died is still valid, and the
                        // card describes itself. Showing it beats an error plus a silent
                        // pending change the operator never saw.
                        aiRenderProposals(ev.proposals);
                        break stream;
                    } else if (ev.type === 'done') {
                        finish('done');
                        aiRenderProposals(ev.proposals);
                        if (ev.degraded) aiDegradedNotice(ev.degraded);
                        // The server's copy WINS when it has one, including when it is
                        // shorter than what streamed. It used to be taken only if longer,
                        // as a guard against a dropped delta -- but aiStripNarration()
                        // deliberately makes it shorter by removing the model thinking out
                        // loud, and the length test would have thrown that away and kept
                        // the narration the operator was not meant to see.
                        if (ev.content) acc = ev.content;
                        content.innerHTML = aiMd(acc);
                        const secs = ((Date.now() - started) / 1000).toFixed(1);
                        const u = ev.usage || {};
                        const tok = u.total_tokens || u.totalTokenCount
                                 || ((u.input_tokens || 0) + (u.output_tokens || 0)) || 0;
                        aiFoot(ev.model + ' · ' + secs + 's' + (tok ? ' · ' + tok + ' tokens' : ''));
                        aiRecordReply(ev, text, acc, summary);
                        break stream;
                    }
                }
            }

            if (acc) {
                content.innerHTML = aiMd(acc);
            } else if (bubble.className.indexOf('error') < 0) {
                // The stream opened, said `start`, and then stopped without a single delta,
                // tool or done event. Previously this left an EMPTY GREY BUBBLE and nothing
                // else -- no text, no error, no clue. It is what a server-side fatal looks
                // like from the browser (a undefined-function fatal in the prompt builder
                // produced exactly this), and an operator cannot be expected to go reading
                // php.log to discover that their question was never answered.
                bubble.className = 'ai-message error';
                content.innerHTML = aiMd(
                    '**The reply ended before it began.** The connection opened but no answer '
                  + 'followed, which usually means the request failed server-side. Check '
                  + '`/opt/stateful/logs/php.log` and `ai.log` for the reason.'
                );
            }
        } catch (e) {
            // Once the server has started work, replaying the POST could repeat an action.
            if (streamStarted) {
                aiFoot('Stream interrupted: ' + e.message);
                if (!finished) {
                    bubble.className = 'ai-message error';
                    content.textContent = acc || 'The connection was interrupted.';
                }
                return;
            }
            // A stream that never opened is usually a proxy that will not pass
            // text/event-stream. The non-streaming endpoint is the same conversation
            // without the typing effect, so fall back rather than fail.
            //
            // Hugin keeps working through it: the request is still in flight, and killing
            // the indicator here would show a frozen panel for the whole fallback call.
            setState('working');
            say('Stream refused — asking again the plain way', '');
            try {
                const res = await fetch('adminAPI.php?action=aiHelper', request);
                const d = await res.json();
                if (d.success) {
                    content.innerHTML = aiMd(d.reply);
                    aiRenderProposals(d.proposals);
                    aiFoot((d.model || '') + ' · non-streaming fallback');
                    aiRecordReply(d, text, d.reply, d.summary);
                } else {
                    bubble.className = 'ai-message error';
                    content.innerHTML = aiMd('**' + (d.error || 'Request failed') + '**');
                }
            } catch (e2) {
                bubble.className = 'ai-message error';
                content.innerHTML = aiMd('**' + e2.message + '**');
            }
        } finally {
            finish(bubble.className.indexOf('error') >= 0 ? 'error' : 'done');
        }
    }

    function toggleAiPanel() {
        const panel   = document.getElementById('aiPanel');
        const overlay = document.getElementById('aiOverlay');
        const open    = panel.classList.toggle('open');
        if (overlay) overlay.classList.toggle('open', open);
        if (open) {
            aiRenderContextOptions();
            aiRenderQuickPrompts();
            aiLoadDiagnostics(false);
            if (!aiHistoryOpened) {
                aiHistoryOpened = true;
                aiLoadHistory('latest');
            }
            aiRenderNoProviderNotice();
            document.getElementById('aiInput').focus();
        }
    }

    /* Called from log-viewer windows via window.opener, and from the ?aiWorld=/?aiAsk=
     * deep link when the opener is gone. */
    function openAiHelperWithContext(world, question) {
        const panel = document.getElementById('aiPanel');
        if (!panel.classList.contains('open')) toggleAiPanel();

        if (world) {
            const sel = document.getElementById('aiWorldSelect');
            if (sel && aiKnownWorlds.indexOf(world) < 0) {
                // The world poll may not have run yet in a freshly opened tab. Add the
                // option rather than silently dropping the context the caller asked for.
                aiKnownWorlds.push(world);
                aiRenderContextOptions();
            }
            if (sel) { sel.value = world; setCookie('aiWorld', world); }
            aiRenderQuickPrompts();
            aiLoadDiagnostics(false);
        }

        if (question) aiSend(question);
        else document.getElementById('aiInput').focus();
    }

    /* ---- the Add-provider wizard --------------------------------------------------- */

    // Model BEFORE Test, deliberately. The other order forces the round-trip step to invent
    // a model to probe with, and the only thing it can invent is "whichever the provider
    // listed first" -- which on a live Gemini account is an internal preview that refuses
    // system instructions. A good key then fails the wizard with an error about a model the
    // operator never chose. Pick first, then test what was picked.
    const AI_WIZ_STEPS = ['Type', 'Endpoint', 'Credentials', 'Model', 'Limits', 'Test'];
    const AI_WIZ_MODEL = 3, AI_WIZ_LIMITS = 4, AI_WIZ_TEST = 5;
    let aiLimitSpec = {};
    let aiWiz = null;

    function aiWizOpen(providerId) {
        const existing = providerId ? aiProviders.find(function (p) { return p.id === providerId; }) : null;
        aiWiz = {
            step: existing ? 1 : 0,
            id: existing ? existing.id : 0,
            kind: existing ? existing.kind : '',
            label: existing ? existing.label : '',
            base_url: existing ? existing.base_url : '',
            api_key: '',
            has_key: existing ? existing.has_key : false,
            model: existing ? existing.model : '',
            models: existing ? (existing.models || []) : [],
            fetched_at: existing ? existing.models_fetched_at : 0,
            models_error: existing ? existing.models_error : '',
            discovered: false, loading: false,
            runtime_limits: Object.assign({}, existing ? existing.runtime_limits : {}),
            enabled: existing ? !!existing.enabled : true,
            extra_headers: existing ? (existing.extra_headers || {}) : {}
        };
        document.getElementById('aiWizTitle').textContent = existing ? ('Edit ' + existing.label) : 'Add an AI provider';
        document.getElementById('aiWizardOverlay').classList.add('show');
        aiWizRender();
    }

    function aiWizClose(e) {
        if (e && e.target !== document.getElementById('aiWizardOverlay')) return;
        document.getElementById('aiWizardOverlay').classList.remove('show');
        aiWiz = null;
    }

    function aiWizStatus(msg, cls) {
        const el = document.getElementById('aiWizStatus');
        el.textContent = msg || '';
        el.style.color = cls === 'bad' ? 'var(--danger)' : (cls === 'good' ? 'var(--success)' : 'var(--text-muted)');
    }

    function aiWizRender() {
        const w = aiWiz;
        if (!w) return;

        document.getElementById('aiWizSteps').innerHTML = AI_WIZ_STEPS.map(function (s, i) {
            return '<span class="ai-wiz-step' + (i === w.step ? ' active' : (i < w.step ? ' done' : '')) + '">'
                 + (i + 1) + '. ' + s + '</span>';
        }).join('');

        const body = document.getElementById('aiWizBody');
        const kind = aiKinds[w.kind] || {};
        aiWizStatus('');

        if (w.step === 0) {
            body.innerHTML = '<div class="ai-wiz-kinds">' + Object.keys(aiKinds).map(function (k) {
                const d = aiKinds[k];
                return '<button class="ai-wiz-kind' + (w.kind === k ? ' sel' : '') + '" data-k="' + k + '">'
                     +   '<span class="ai-wiz-kind-name">' + aiEsc(d.label) + '</span>'
                     +   '<span class="ai-wiz-kind-blurb">' + aiEsc(d.blurb) + '</span>'
                     + '</button>';
            }).join('') + '</div>';
            body.querySelectorAll('.ai-wiz-kind').forEach(function (b) {
                b.addEventListener('click', function () {
                    const next = b.getAttribute('data-k');
                    if (next === w.kind) return;
                    const prev = aiKinds[w.kind] || {};

                    // Carry the defaults across ONLY if the operator has not edited them.
                    //
                    // The old test was `if (!w.label)` — blank-or-not. Once the first pick
                    // had filled them in they were never blank again, so going Back and
                    // choosing a different type left the PREVIOUS type's name and base URL
                    // sitting in the form, and the wizard went on to talk to the wrong
                    // endpoint entirely. Comparing against the outgoing kind's defaults
                    // distinguishes "untouched" from "deliberately typed", which is the
                    // distinction that was actually wanted.
                    if (!w.label    || w.label    === prev.label)    w.label    = aiKinds[next].label;
                    if (!w.base_url || w.base_url === prev.base_url) w.base_url = aiKinds[next].base_url;

                    w.kind   = next;
                    w.models = [];          // a different endpoint has a different catalogue
                    w.model  = '';
                    aiWizRender();
                });
            });

        } else if (w.step === 1) {
            // Presets for the catch-all kind. They are a typing aid only: everything here
            // speaks the same protocol, which is exactly why they are presets and not
            // eleven more provider types with eleven more adapters to keep working.
            const presets = (kind.presets || []).map(function (pr, i) {
                return '<button type="button" class="ai-wiz-preset" data-p="' + i + '">' + aiEsc(pr.label) + '</button>';
            }).join('');

            body.innerHTML =
                (presets
                    ? '<label class="ai-wiz-label">Start from</label>'
                      + '<div class="ai-wiz-presets">' + presets + '</div>'
                      + '<div class="ai-wiz-hint" id="aiWizPresetHint">All of these serve the same '
                      + '<code>/chat/completions</code> API — a preset only fills in the URL below.</div>'
                      + '<div style="height:1rem;"></div>'
                    : '')
              + '<label class="ai-wiz-label">Name</label>'
              + '<input class="form-control form-control-sm" id="aiWizLabel" value="' + aiEsc(w.label) + '">'
              + '<div class="ai-wiz-hint">Shown in the model picker. Give two endpoints of the same type different names.</div>'
              + '<label class="ai-wiz-label" style="margin-top:1rem;">Base URL</label>'
              + '<input class="form-control form-control-sm" id="aiWizBase" style="font-family:var(--font-mono)" value="' + aiEsc(w.base_url) + '">'
              + '<div class="ai-wiz-hint">' + aiEsc(kind.base_hint || '') + '</div>';

            body.querySelectorAll('.ai-wiz-preset').forEach(function (b) {
                b.addEventListener('click', function () {
                    const pr = kind.presets[parseInt(b.getAttribute('data-p'), 10)];
                    document.getElementById('aiWizBase').value = pr.base_url;
                    // Update the STATE too, not just the input.
                    //
                    // Setting only the DOM left w.base_url on the previous value -- after
                    // clicking vLLM the field read http://127.0.0.1:8000/v1 while the wizard
                    // still believed https://api.openai.com/v1. Anything that re-rendered
                    // this step from state (Back, or a cleared field) silently put the
                    // OpenAI URL back in front of the operator.
                    w.base_url = pr.base_url;
                    // Only rename if the name is still a default — never overwrite a name
                    // the operator chose, same rule as switching provider type.
                    const nameEl = document.getElementById('aiWizLabel');
                    const isDefault = !nameEl.value || nameEl.value === kind.label
                                   || (kind.presets || []).some(function (x) { return x.label === nameEl.value; });
                    if (isDefault) nameEl.value = pr.label;
                    w.models = [];
                    body.querySelectorAll('.ai-wiz-preset').forEach(function (o) { o.classList.remove('sel'); });
                    b.classList.add('sel');
                    const hint = document.getElementById('aiWizPresetHint');
                    if (hint && pr.hint) hint.textContent = pr.hint;
                });
            });

        } else if (w.step === 2) {
            body.innerHTML =
                '<label class="ai-wiz-label">' + aiEsc(kind.key_label || 'API key') + '</label>'
              + '<input class="form-control form-control-sm" type="password" id="aiWizKey" autocomplete="new-password"'
              +   ' placeholder="' + (w.has_key ? 'stored - leave blank to keep it' : '') + '" value="">'
              + '<div class="ai-wiz-hint">' + aiEsc(kind.key_hint || '') + '</div>'
              + '<label class="ai-wiz-label" style="margin-top:1rem;">Extra headers <span style="font-weight:normal;color:var(--text-muted)">(optional JSON)</span></label>'
              + '<input class="form-control form-control-sm" id="aiWizHeaders" style="font-family:var(--font-mono)"'
              +   ' value="' + aiEsc(Object.keys(w.extra_headers).length ? JSON.stringify(w.extra_headers) : '') + '"'
              +   ' placeholder="{&quot;HTTP-Referer&quot;: &quot;https://example.org&quot;}">'
              + '<div class="ai-wiz-hint">Only needed by gateways that require them, such as OpenRouter attribution headers.</div>';

        } else if (w.step === AI_WIZ_TEST) {
            body.innerHTML = '<div id="aiWizTestOut" class="ai-wiz-test">Testing&hellip;</div>';
            aiWizRunTest();

        } else if (w.step === AI_WIZ_LIMITS) {
            const fields = keys => '<div class="hugin-limits">'+keys.map(key=>{
                const spec=aiLimitSpec[key];
                return '<label class="ai-wiz-label">'+aiEsc(spec[0])+'<input class="form-control" type="number" step="1" required data-ai-limit="'+key+'" min="'+spec[2]+'" max="'+spec[3]+'" value="'+(w.runtime_limits[key] ?? spec[1])+'"></label>';
            }).join('')+'</div>';
            body.innerHTML = '<p class="ai-wiz-hint">Shared by Hugin chat and Hugin’s Vibes. Vibes project limits can be lower. Context is a local budget; it cannot increase the gateway’s capacity. Response tokens can include model reasoning.</p>'
                + fields(['context_tokens','response_tokens','compact_percent','request_timeout_s','concurrency'])
                + '<details style="margin-top:1rem"><summary>Advanced execution limits</summary><div style="margin-top:.8rem">'
                + fields(['connect_timeout_s','discovery_timeout_s','queue_timeout_s','chat_rounds','chat_turn_s'])
                + '</div></details><p class="ai-wiz-hint">Compaction summarizes older context while reserving room for tools and the reply. Concurrency limits requests from this PhValheim server, not other gateway clients. External proxies may enforce shorter timeouts.</p>';
        } else {
            body.innerHTML = '<div style="display:flex;justify-content:space-between;align-items:center"><label class="ai-wiz-label">Model</label>'
                + '<button type="button" class="ai-chip-btn" id="aiWizRefresh"' + (w.loading ? ' disabled' : '') + '>' + (w.loading ? 'Refreshing…' : 'Refresh models') + '</button></div>'
                + '<input class="form-control form-control-sm" id="aiWizFilter" placeholder="Filter models…" style="margin-bottom:.5rem">'
                + '<div class="ai-wiz-models" id="aiWizModels"></div>'
                + '<label class="ai-wiz-label" style="margin-top:.75rem">Selected model / manual model ID<input class="form-control" id="aiWizManual" value="' + aiEsc(w.model) + '"></label>'
                + '<div class="ai-wiz-hint" id="aiWizModelInfo"></div>'
                + '<div class="ai-wiz-hint" style="margin-top:.5rem">' + w.models.length + ' models · ' + (w.fetched_at ? 'Last successful fetch: ' + aiEsc(new Date(w.fetched_at*1000).toLocaleString()) : 'No successful fetch in this session.') + '</div>'
                + (w.models_error ? '<div role="alert" class="ai-wiz-hint" style="color:var(--warning)">Refresh failed: ' + aiEsc(w.models_error) + '. Previous list and selection retained.</div>' : '');
            const render = function() {
                const q=document.getElementById('aiWizFilter').value.toLowerCase();
                document.getElementById('aiWizModels').innerHTML = w.models.filter(m => (m.id+' '+(m.label||'')).toLowerCase().includes(q)).map(m =>
                    '<button type="button" class="ai-wiz-model' + (w.model===m.id ? ' sel' : '') + '" data-m="'+aiEsc(m.id)+'"><span>'+aiEsc(m.label||m.id)+'</span></button>'
                ).join('') || '<div class="ai-wiz-hint">No models match. You can enter a model ID manually.</div>';
                document.querySelectorAll('#aiWizModels [data-m]').forEach(b=>b.onclick=()=>{ w.model=b.dataset.m;document.getElementById('aiWizManual').value=w.model;render(); });
                const m=w.models.find(m=>m.id===w.model);
                document.getElementById('aiWizModelInfo').textContent = (m ? (m.context ? 'Gateway-reported context: '+m.context.toLocaleString()+' tokens.' : 'Gateway context limit: unknown.') : 'Selected model is not in the fetched list. It will not be replaced automatically.') + ' Configured budget: '+(w.runtime_limits.context_tokens || 60000).toLocaleString()+' tokens (limited by reported capacity when known).';
            };
            render();
            document.getElementById('aiWizManual').oninput=e=>{w.model=e.target.value.trim();render();};
            document.getElementById('aiWizFilter').oninput=render;
            document.getElementById('aiWizRefresh').onclick=()=>aiWizDiscover();
            if (!w.discovered && !w.loading) aiWizDiscover();
        }

        document.getElementById('aiWizBack').style.visibility = w.step === 0 ? 'hidden' : 'visible';
        document.getElementById('aiWizNext').textContent = w.step === AI_WIZ_STEPS.length - 1 ? 'Save' : 'Next';
    }

    function aiWizCollect() {
        const w = aiWiz;
        if (w.step === AI_WIZ_LIMITS) {
            for (const el of document.querySelectorAll('[data-ai-limit]')) {
                if (!el.checkValidity()) {const details=el.closest('details');if(details) details.open=true;el.reportValidity();return 'Correct the limit above.';}
                w.runtime_limits[el.dataset.aiLimit]=Number(el.value);
            }
            if (w.runtime_limits.response_tokens>w.runtime_limits.context_tokens/2) return 'Maximum response must be at most half the context budget.';
        }
        if (w.step === 1) {
            w.label = (document.getElementById('aiWizLabel') || {}).value || w.label;
            // `?? w.base_url`, NOT `|| w.base_url`.
            //
            // With `||`, clearing the field to retype it read as "no value" and fell back to
            // whatever the state held — so an empty box silently kept the old URL, and the
            // "A base URL is required" check below could never fire. An empty string is a
            // deliberate act by the operator; only a MISSING element should fall back.
            const el   = document.getElementById('aiWizBase');
            const base = el ? el.value : w.base_url;
            // A different endpoint has a different catalogue. Dropping the cached list forces
            // rediscovery instead of offering models the new URL may not serve.
            if (base !== w.base_url) {w.models = [];w.discovered=false;w.fetched_at=0;}
            w.base_url = base;
        } else if (w.step === 2) {
            const k = (document.getElementById('aiWizKey') || {}).value || '';
            if (k && k !== w.api_key) { w.api_key = k; w.models = [];w.discovered=false;w.fetched_at=0; }
            const previousHeaders=JSON.stringify(w.extra_headers);
            const h = ((document.getElementById('aiWizHeaders') || {}).value || '').trim();
            if (h) {
                try { w.extra_headers = JSON.parse(h); }
                catch (e) { return 'Extra headers must be valid JSON.'; }
            } else {
                w.extra_headers = {};
            }
            if (previousHeaders!==JSON.stringify(w.extra_headers)) {w.models=[];w.discovered=false;w.fetched_at=0;}
        }
        return null;
    }

    async function aiWizDiscover() {
        const w=aiWiz;
        if (!w || w.loading) return;
        w.loading=true;w.discovered=true;aiWizRender();
        try {
            const res=await fetch('adminAPI.php?action=discoverAiModels', {
                method:'POST',headers:{'Content-Type':'application/json'},
                body:JSON.stringify({id:w.id,kind:w.kind,base_url:w.base_url,api_key:w.api_key,extra_headers:w.extra_headers,runtime_limits:w.runtime_limits})
            });
            const d=await res.json();
            if (d.success) {w.models=d.models||[];w.fetched_at=d.fetched_at;w.models_error='';}
            else w.models_error=d.error||'No models reported';
        } catch(e) {w.models_error=e.message;}
        finally {w.loading=false;if(aiWiz===w && w.step===AI_WIZ_MODEL) aiWizRender();}
    }

    async function aiWizRunTest() {
        const w   = aiWiz;
        const out = document.getElementById('aiWizTestOut');
        try {
            const res = await fetch('adminAPI.php?action=testAiProvider', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    id: w.id, kind: w.kind, label: w.label, base_url: w.base_url,
                    api_key: w.api_key, model: w.model, extra_headers: w.extra_headers, runtime_limits: w.runtime_limits
                })
            });
            const d = await res.json();
            if (d.models && d.models.length) w.models = d.models;

            out.innerHTML = (d.steps || [{ name: 'Test', ok: false, detail: d.error || 'failed' }]).map(function (s) {
                const cls = s.ok ? (s.warn ? 'warn' : 'ok') : 'bad';
                const gly = s.ok ? (s.warn ? '!' : '✓') : '✕';
                return '<div class="ai-wiz-test-row ' + cls + '"><span>' + gly + '</span>'
                     + '<b>' + aiEsc(s.name) + '</b><span>' + aiEsc(s.detail) + '</span></div>';
            }).join('');

            aiWizStatus(d.success ? 'Connection verified.' : 'Fix the failures above, or go Back and correct the settings.',
                        d.success ? 'good' : 'bad');
        } catch (e) {
            out.innerHTML = '<div class="ai-wiz-test-row bad"><span>✕</span><b>Test</b><span>' + aiEsc(e.message) + '</span></div>';
            aiWizStatus('Test failed.', 'bad');
        }
    }

    async function aiWizGo(dir) {
        const w = aiWiz;
        if (!w || w.loading) return;

        if (dir > 0) {
            const err = aiWizCollect();
            if (err) { aiWizStatus(err, 'bad'); return; }
            if (w.step === 0 && !w.kind)     { aiWizStatus('Pick a provider type.', 'bad'); return; }
            if (w.step === 1 && !w.base_url) { aiWizStatus('A base URL is required.', 'bad'); return; }
            // Enforced on the way OUT of the model step, so the test that follows always has
            // a real, operator-chosen model to exercise.
            if (w.step === AI_WIZ_MODEL && !w.model) { aiWizStatus('Choose a model.', 'bad'); return; }

            if (w.step === AI_WIZ_STEPS.length - 1) {
                if (!w.model) { aiWizStatus('Choose a model.', 'bad'); return; }
                aiWizStatus('Saving...');
                const res = await fetch('adminAPI.php?action=saveAiProvider', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        id: w.id, kind: w.kind, label: w.label, base_url: w.base_url,
                        api_key: w.api_key, model: w.model, enabled: w.enabled ? 1 : 0,
                        extra_headers: w.extra_headers, runtime_limits: w.runtime_limits
                    })
                });
                const d = await res.json();
                if (!d.success) { aiWizStatus(d.error || 'Save failed', 'bad'); return; }
                aiWizClose();
                await aiLoadProviders(0, false);
                aiRenderProviderList();
                aiFoot('Provider saved.');
                return;
            }
            w.step++;
        } else {
            aiWizCollect();
            w.step = Math.max(0, w.step - 1);
        }
        aiWizRender();
    }

    /* ---- provider list inside Server Settings --------------------------------------- */

    function aiRenderProviderList() {
        const box = document.getElementById('ss-aiProviderList');
        if (!box) return;
        if (!aiProviders.length) {
            box.innerHTML = '<div class="ai-wiz-hint">No providers yet.</div>';
            return;
        }
        box.innerHTML = aiProviders.map(function (p) {
            const models = (p.models || []).length;
            const state  = p.models_error
                ? '<span style="color:var(--danger)">' + aiEsc(p.models_error) + '</span>'
                : models + ' models available' + (p.models_fetched_at ? ' · Fetched '+aiEsc(new Date(p.models_fetched_at*1000).toLocaleString()) : '');
            return '<div class="ai-prov">'
                 +   '<div class="ai-prov-main">'
                 +     '<b>' + aiEsc(p.label) + '</b>'
                 +     (p.is_default ? '<span class="ai-prov-tag">default</span>' : '')
                 +     (p.enabled ? '' : '<span class="ai-prov-tag off">disabled</span>')
                 +     '<div class="ai-prov-sub">' + aiEsc(p.base_url) + '</div>'
                 +     '<div class="ai-prov-sub">' + aiEsc(p.model || 'no model pinned') + ' · ' + state + '</div>'
                 +   '</div>'
                 +   '<div class="ai-prov-actions">'
                 // Which provider is the default was settable only by re-running the whole
                 // Add-provider wizard over an existing row. A disabled provider is skipped
                 // by aiDefaultProvider() in favour of the first enabled one, so offering
                 // the button there would set a flag with no effect.
                 +     (p.is_default
                          ? '<button class="ai-chip-btn" disabled title="This is the default">&#9733; default</button>'
                          : (p.enabled
                               ? '<button class="ai-chip-btn" data-default="' + p.id + '" '
                                 + 'title="Use this provider unless one is picked in the panel">Make default</button>'
                               : '<button class="ai-chip-btn" disabled title="Enable it first — a disabled provider cannot be the default">Make default</button>'))
                 +     '<button class="ai-chip-btn" data-refresh="' + p.id + '">Refresh models</button>'
                 +     '<button class="ai-chip-btn" data-limits="' + p.id + '">Limits</button>'
                 +     '<button class="ai-chip-btn" data-edit="' + p.id + '">Edit</button>'
                 +     '<button class="ai-chip-btn" data-del="' + p.id + '">Delete</button>'
                 +   '</div>'
                 + '</div>';
        }).join('');

        box.querySelectorAll('[data-limits]').forEach(b=>b.onclick=()=>{aiWizOpen(Number(b.dataset.limits));aiWiz.step=AI_WIZ_LIMITS;aiWizRender();});
        box.querySelectorAll('[data-refresh]').forEach(b=>b.onclick=async()=>{b.disabled=true;b.textContent='Refreshing…';await aiLoadProviders(Number(b.dataset.refresh),false);aiRenderProviderList();});
        box.querySelectorAll('[data-default]').forEach(function (b) {
            b.addEventListener('click', async function () {
                b.disabled = true;
                const res = await fetch('adminAPI.php?action=setDefaultAiProvider', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(b.getAttribute('data-default'), 10) })
                });
                const d = await res.json().catch(function () { return { success: false }; });
                if (!d.success) { b.disabled = false; alert(d.error || 'Could not set the default.'); return; }
                // Reload rather than patch the local copy: the promotion cleared the flag on
                // whichever row held it, and the header dropdown picks its selection from
                // the same list.
                await aiLoadProviders(0, false);
                aiRenderProviderList();
            });
        });

        box.querySelectorAll('[data-edit]').forEach(function (b) {
            b.addEventListener('click', function () { aiWizOpen(parseInt(b.getAttribute('data-edit'), 10)); });
        });
        box.querySelectorAll('[data-del]').forEach(function (b) {
            b.addEventListener('click', async function () {
                if (!confirm('Delete this AI provider?')) return;
                await fetch('adminAPI.php?action=deleteAiProvider', {
                    method: 'POST', headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ id: parseInt(b.getAttribute('data-del'), 10) })
                });
                await aiLoadProviders(0, false);
                aiRenderProviderList();
            });
        });
    }

    /* ---- wiring -------------------------------------------------------------------- */

    document.getElementById('aiInput').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); aiSend(); }
    });

    document.addEventListener('click', function (e) {
        const row = e.target.closest('tr[data-world]');
        if (row) window.lastSelectedWorld = row.getAttribute('data-world');
    });

    const aiInitialProviders = aiLoadProviders(0, false);

    // Deep link from a log-viewer window that lost its opener.
    (function () {
        const params = new URLSearchParams(window.location.search);
        const w = params.get('aiWorld');
        const q = params.get('aiAsk');
        if (w !== null || q) {
            setTimeout(function () { openAiHelperWithContext(w || '', q || ''); }, 1200);
            window.history.replaceState({}, '', window.location.pathname);
        }
    })();
    </script>

<span id="piEgg" style="position:fixed;bottom:4px;right:6px;font-size:9px;color:rgba(255,255,255,0.08);cursor:default;z-index:9999;user-select:none;line-height:1;">&pi;</span>
<div id="piModal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.7);z-index:10000;justify-content:center;align-items:center;cursor:pointer;" onclick="this.style.display='none';">
    <img src="/images/lordnikon.png" style="max-width:90%;max-height:90%;border-radius:6px;box-shadow:0 0 30px rgba(0,0,0,0.8);">
</div>
<script>document.getElementById('piEgg').addEventListener('click',function(){document.getElementById('piModal').style.display='flex';});</script>
<link rel="stylesheet" href="/css/remoteAccess.css?v=<?= filemtime(__DIR__ . '/../css/remoteAccess.css') ?>">
<script src="/js/remoteAccess.js?v=<?= filemtime(__DIR__ . '/../js/remoteAccess.js') ?>"></script>
</body>
</html>
