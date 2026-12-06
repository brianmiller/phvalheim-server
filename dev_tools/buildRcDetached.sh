#!/bin/bash
#   setsid nohup dev_tools/buildRcDetached.sh > /dev/null 2>&1 &
#   tail -f /tmp/phvalheim-rc-build.log
#
# TAG defaults to dev. Use TAG=rc only when that channel is authorized.
# Stable requires PHV_RELEASE_ISSUE. Use TAG=latest EXTRA_TAGS="X.YZ" for stable only,
# or TAG=rc EXTRA_TAGS="X.YZ latest" (optionally append dev) to publish rc as well.

set -euo pipefail
TMPDIR=$(realpath -- "${TMPDIR:-/tmp}")
LOG="$TMPDIR/phvalheim-rc-build.log"
REPO="${PHV_BUILD_REPO:-/mnt/wopr/development/brian/phvalheim-server}"
IMAGE_REPO=theoriginalbrian/phvalheim-server
TAG="${TAG-dev}"
EXTRA_TAGS="${EXTRA_TAGS:-}"

die() { echo "$*" >&2; exit 1; }

# Protect the shared log and Scout reports until the final log entry.
exec 9>>"$TMPDIR/phvalheim-rc-build.lock"
flock -n 9 || die "Another PhValheim image build holds the release lock."
exec > "$LOG" 2>&1
echo "=== started $(date -u) ==="
work=$(mktemp -d "$TMPDIR/phvalheim-build.XXXXXXXXXX")
cleanup() {
    local status=$?
    rm -rf -- "$work"
    if [[ $status != 0 ]]; then echo "=== done FAILED ==="; fi
    flock -u 9
    exit "$status"
}
trap cleanup EXIT

script=$(realpath -- "${BASH_SOURCE[0]}")
cd -- "$REPO"
REPO=$PWD
case "$TAG" in
    dev|rc) live_tags=("$TAG") ;;
    latest)
        [[ -n $EXTRA_TAGS ]] || die "TAG=latest requires the numeric version in EXTRA_TAGS."
        live_tags=()
        ;;
    *) die "TAG must be dev, rc or latest (got '$TAG')." ;;
esac

if [[ -n $EXTRA_TAGS ]]; then
    [[ $TAG != dev ]] || die "Stable EXTRA_TAGS require TAG=rc or TAG=latest."
    [[ ${PHV_RELEASE_ISSUE:-} =~ ^[1-9][0-9]*$ ]] || die "Stable publication requires a numeric PHV_RELEASE_ISSUE."
    dirty=$(git status --porcelain=v1 --untracked-files=all --ignore-submodules=none)
    [[ -z $dirty ]] || die "Stable publication requires a clean source tree, including untracked files."
    # Git status omits ignored files. Reject them in the Dockerfile's COPY sources too.
    untracked=$(git ls-files --others -- container Dockerfile .dockerignore LICENSE)
    [[ -z $untracked ]] || die "Stable publication has untracked Docker build inputs."

    # Build and check the freshly fetched commit in a private checkout. Local
    # remotes, concurrent worktree edits and ignored files cannot supply layers.
    head=$(git rev-parse --verify HEAD)
    git clone --quiet --depth 1 --single-branch --branch master --no-tags \
        https://github.com/brianmiller/phvalheim-server.git "$work/source"
    cd "$work/source"
    REPO=$PWD
    upstream=$(git rev-parse --verify refs/remotes/origin/master^{commit})
    [[ $head == "$upstream" ]] || die "Stable source $head differs from canonical master $upstream."
    cmp -s -- "$script" dev_tools/buildRcDetached.sh || die "The running builder differs from canonical master."
    echo "=== stable source SHA: $upstream ==="
fi

EXPECT_VER=$(sed -n 's/^ENV phvalheimVersion=//p' Dockerfile)
[[ -n $EXPECT_VER ]] || die "Missing Dockerfile phvalheimVersion."
if [[ -n $EXTRA_TAGS ]]; then
    [[ $EXPECT_VER =~ ^[0-9]+(\.[0-9]+)+$ ]] || die "Stable publication requires a numeric Dockerfile version."
    read -r -a extras <<< "${EXTRA_TAGS//$'\n'/ }"
    declare -A requested=(["$TAG"]=1)
    for tag in "${extras[@]}"; do
        case "$tag" in
            "$EXPECT_VER") ;;
            latest|dev) [[ $TAG == rc ]] || die "TAG=latest only accepts $EXPECT_VER in EXTRA_TAGS." ;;
            *) die "Unauthorized extra tag '$tag'." ;;
        esac
        [[ ! ${requested[$tag]+present} ]] || die "Duplicate extra tag '$tag'."
        requested[$tag]=1
    done
    [[ ${requested[$EXPECT_VER]:-} && ${requested[latest]:-} ]] || die "Stable EXTRA_TAGS must include $EXPECT_VER and latest."
    live_tags+=("$EXPECT_VER" latest)
    if [[ ${requested[dev]:-} ]]; then live_tags+=(dev); fi
    bash dev_tools/check-whatsnew.sh --stable
    bash dev_tools/check-release-refs.sh
    python3 dev_tools/check-release-catalog.py "$EXPECT_VER" "$PHV_RELEASE_ISSUE"
fi

# Self-check before anything expensive.
#
# This used to count APOSTROPHES. The verify was one giant `sh -c \'...\'` argument, and a
# single apostrophe anywhere inside it -- including in a comment -- closed the string early,
# so the rest of the verify silently never ran. This script reported a clean build while
# skipping its last four checks exactly that way.
#
# That hazard is gone as of 2026-10-01: the payload is written to a file with a QUOTED
# heredoc and mounted into the container, so its contents are taken literally and an
# apostrophe is just a character. What replaced the hazard is this one:
#
#   a payload line that is EXACTLY the heredoc delimiter ends the heredoc early, and
#   everything after it becomes shell in THIS script instead of verify payload.
#
# Same shape of failure -- a silently truncated verify that still exits 0 -- so it gets the
# same treatment: count it, and refuse to build rather than discover it afterwards.
#
# The old apostrophe check was left in place for one build after the restructure and it
# FIRED, on a payload with no apostrophes in it: its awk anchored on the docker-run line,
# which the restructure moved to the bottom, so it counted the wrong region. A guard that
# outlives the thing it guards does not fail safe, it fails confusing.
badDelim=$(awk 'f && /^PHVVERIFYEOF$/{c++} /^cat > "\$VERIFY_SH" <<.PHVVERIFYEOF.$/{f=1} END{print c+0}' "$script")
if [ "${badDelim:-0}" -ne 1 ]; then
	echo "REFUSING TO BUILD: found $badDelim lines matching the heredoc delimiter, expected exactly 1."
	echo "A payload line equal to PHVVERIFYEOF truncates the verify silently."
	exit 1
fi
echo "=== verify payload delimiter check: clean ==="

candidate="$IMAGE_REPO:candidate-$(cat /proc/sys/kernel/random/uuid)"
echo "=== building $candidate for ${live_tags[*]} ==="
# SECURITY_REFRESH re-runs the Dockerfile's late apt upgrade once per UTC day (see the
# Dockerfile); the build itself fails on a php8.1-fpm older than the PHP2Shell fix.
# --pull (2.58): without it a cached build keeps whatever ubuntu:jammy it pulled months ago;
# the base image alone carried 13 findings that the current jammy tag had already dropped.
docker buildx build --load --provenance=false --pull --network=host \
    --build-arg SECURITY_REFRESH="$(date -u +%F)" -t "$candidate" .
IMAGE_ID=$(docker image inspect --format '{{.Id}}' "$candidate")
[[ $IMAGE_ID =~ ^sha256:[0-9a-f]{64}$ ]] || die "Invalid local image ID: $IMAGE_ID"
echo "=== verifying $IMAGE_ID (Dockerfile version $EXPECT_VER) ==="

# The APT VEX assessment is valid only with the shipped retry mitigation.
# Check the actual image before publishing or applying the assessment.
apt_retry_setting=$(docker run --rm --entrypoint apt-config "$IMAGE_ID" shell retries Acquire::Retries)
if [ "$apt_retry_setting" != "retries='0'" ]; then
    echo "APT retry mitigation missing; refusing to publish or apply its VEX assessment."
    exit 1
fi
echo "=== APT retry mitigation verified in image ==="

# The verify payload is written to a FILE and mounted, not passed as an argv string.
#
# It used to be one `sh -c '...'` argument. On 2026-10-01 it crossed 128 KiB -- the Linux
# cap on a SINGLE argv entry, which is separate from and much lower than the total ARG_MAX --
# and docker died with "Argument list too long". The build still pushed :rc, printed a
# digest and exited 0: the verify simply never ran, and every marker in this file gated
# nothing. That is the same silent-pass failure the markers exist to prevent, arriving by a
# different door.
#
# A mounted file has no size limit worth worrying about. The heredoc is QUOTED, so nothing
# is expanded while writing it -- $EXPECT_VER and every $(...) are expanded by the sh inside
# the container, exactly as they were when this was an argv string.
#
# Apostrophes are now safe in the payload. The old rule existed only because of the single
# quoting; it is kept in the marker comments anyway, because reverting this would silently
# reinstate the hazard.
VERIFY_SH="$work/phvalheim-rc-verify.sh"
cat > "$VERIFY_SH" <<'PHVVERIFYEOF'
  # 2.63 issue #161: execute the shipped reference policy, without touching world data.
  v63harvestReferences=0
  if php <<'PHV263PHP'
<?php
require '/opt/stateless/engine/tools/vibes/lib/libs.php';
$required = vibesLibsReferenceSet();
$optional = vibesLibsOptionalReferenceSet();
$expectedOptional = ['System.Memory.dll', 'System.Runtime.CompilerServices.Unsafe.dll'];
if (!is_array($required) || !is_array($optional)) {
    file_put_contents('php://stderr', "2.63 #161: reference policies must return arrays\n");
    exit(1);
}
foreach ($expectedOptional as $dll) {
    if (in_array($dll, $required, true)) {
        file_put_contents('php://stderr', "2.63 #161: obsolete mandatory reference: $dll\n");
        exit(1);
    }
}
sort($optional, SORT_STRING);
sort($expectedOptional, SORT_STRING);
if ($optional !== $expectedOptional) {
    file_put_contents('php://stderr', "2.63 #161: optional references must be exactly Memory and Unsafe\n");
    exit(1);
}
foreach (['assembly_valheim.dll', 'UnityEngine.CoreModule.dll', 'netstandard.dll', 'Splatform.dll'] as $dll) {
    if (!in_array($dll, $required, true)) {
        file_put_contents('php://stderr', "2.63 #161: essential reference is no longer mandatory: $dll\n");
        exit(1);
    }
}
PHV263PHP
  then v63harvestReferences=1; fi
  echo "2.63 #161 harvest reference policy: runtime=$v63harvestReferences (want 1)"

  v62companionClick=$(sha256sum /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | cut -d " " -f1)
  echo "2.62 click-only Companion: SHA256=$v62companionClick (want 8705a9b960a48956e1756e116c8feccb4c8891dce92a71bcc42e54332e6dfa54)"
  v62syncRecovery=$(grep -c 'def reap_interrupted_runs()' /opt/stateless/engine/tools/modSync.py)
  v62syncPidGuard=$(grep -c 'os.kill(p, 0)' /opt/stateless/engine/tools/modSync.py)
  echo "2.62 catalogue recovery: recovery=$v62syncRecovery PID guard=$v62syncPidGuard (want 1/0)"
  v62classicLogin=$(grep -c "require __DIR__ . '/../includes/classicLogin.php'" /opt/stateless/nginx/www/public/index.php)
  v62classicSteam=$(grep -c 'type="image" name="submit"' /opt/stateless/nginx/www/includes/classicLogin.php)
  echo "2.62 original Classic login: template=$v62classicLogin Steam image=$v62classicSteam (want 1/1)"
  v62settingsRoute=$(grep -c "define('PHV_SETTINGS_PAGE', true)" /opt/stateless/nginx/www/admin/settings.php)
  v62settingsModal=$(grep -c 'class="mods-modal-overlay" id="serverSettingsOverlay"' /opt/stateless/nginx/www/admin/index.php)
  v62settingsDraft=$(grep -c "window.addEventListener('beforeunload'" /opt/stateless/nginx/www/js/server-settings.js)
  v62settingsMobile=$(grep -c 'settings-mobile,.settings-mobile-label { display:block; }' /opt/stateless/nginx/www/css/server-settings.css)
  echo "2.62 settings page: route=$v62settingsRoute obsolete modal=$v62settingsModal draft guard=$v62settingsDraft mobile=$v62settingsMobile (want 1/0/1/1)"
  v62offlineGrey=$(grep -cF '.catbox.card_dimmed { filter:grayscale(1)!important;' /opt/stateless/nginx/www/css/public-themes.css)
  v62flatpakLatest=$(grep -cF 'href="https://github.com/brianmiller/phvalheim-client/releases/latest"' /opt/stateless/nginx/www/public/authenticated.php)
  v62flatpakAdvanced=$(grep -cF '<details class="flatpak-troubleshooting">' /opt/stateless/nginx/www/public/authenticated.php)
  v62reforgedMagenta=$(grep -cF 'body.entry-login[data-public-theme="reforged"] .entry-punctuation { color:#ff36cf; }' /opt/stateless/nginx/www/css/public-entry.css)
  echo "2.62 Classic polish: offline=$v62offlineGrey latest=$v62flatpakLatest advanced=$v62flatpakAdvanced magenta=$v62reforgedMagenta (want 1/1/1/1)"
  v62worldOrder=$(grep -cF 'wrapper.after(reforgedNav);' /opt/stateless/nginx/www/js/public-themes.js)
  v62magentaButton=$(grep -cF 'body.entry-login[data-public-theme="reforged"] .entry-steam' /opt/stateless/nginx/www/css/public-entry.css)
  echo "2.62 world order: below=$v62worldOrder magenta button=$v62magentaButton (want 1/0)"
  v62entryAssets=0
  if [ -s /opt/stateless/nginx/www/css/public-entry.css ] && [ -s /opt/stateless/nginx/www/js/public-entry.js ]; then v62entryAssets=1; fi
  v62entryCard=$(grep -c 'class="entry-card"' /opt/stateless/nginx/www/public/index.php)
  v62entryLegacy=$(grep -c '/js/login.js' /opt/stateless/nginx/www/public/index.php)
  v62entryPages=$(grep -l 'public-entry.css?v=5' /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | wc -l)
  echo "2.62 login/downloads: assets=$v62entryAssets card=$v62entryCard Classic script=$v62entryLegacy pages=$v62entryPages (want 1/1/1/2)"
  v62emptyGuard=$(grep -c 'selected mods but NO plugins' /opt/stateless/engine/includes/0-functions.sh)
  v62emptyPlan=$(grep -c 'refusing to build an incomplete plan' /opt/stateless/engine/tools/worldMods.py)
  v62failedOperations=$(grep -cE 'phvOpEnd failed "(game port assignment|Valheim installation|mod installation) failed' /opt/stateless/engine/phvalheim)
  echo "2.62 empty mod selection: obsolete guard=$v62emptyGuard invalid plan=$v62emptyPlan failed operations=$v62failedOperations (want 0/1/3)"
  v62flatpakRecommended=$(grep -c '<small>Recommended</small>' /opt/stateless/nginx/www/includes/clientDownloadButton.php)
  v62flatpakPanel=$(grep -c 'Recommended · Installation steps included' /opt/stateless/nginx/www/js/public-entry.js)
  echo "2.62 Linux recommendation: source=$v62flatpakRecommended panel=$v62flatpakPanel (want 1/1)"
  v62loginSetting=$(grep -c "'loginTheme' => phvPublicTheme" /opt/stateless/nginx/www/admin/adminAPI.php)
  v62loginSelector=$(grep -c 'id="ss-loginTheme"' /opt/stateless/nginx/www/admin/index.php)
  v62loginDefault=$(grep -c "addColumn settings loginTheme.*reforged" /opt/stateless/engine/dbUpdates/dbUpdate_2.62.sh)
  v62playersOverview=$(grep -cF "row.querySelector('.world-players')" /opt/stateless/nginx/www/js/public-themes.js)
  echo "2.62 visible player count: overview=$v62playersOverview (want 1)"
  v62joinOverview=$(grep -cF "row.querySelector('.world-joincode')" /opt/stateless/nginx/www/js/public-themes.js)
  echo "2.62 login choice: setting=$v62loginSetting selector=$v62loginSelector default=$v62loginDefault join overview=$v62joinOverview (want 1/1/1/1)"
  # 2.62 operator presentation: verify the actual assets and policy paths shipped.
  v62themes=$(grep -c "^function phvPublicThemes" /opt/stateless/nginx/www/includes/presentation.php)
  v62themePages=$(grep -l "public-themes.css" /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | wc -l)
  v62overlayWriters=$(grep -h -c 'phvWorldOverlay.*disabled.*);' /opt/stateless/nginx/www/includes/db_gets.php /opt/stateless/nginx/www/admin/adminAPI.php /opt/stateless/nginx/www/admin/index.php | awk '{s+=$1} END {print s}')
  v62huginLimits=$(grep -cE '^function ai(ValidateLimits|AcquireSlot|FitContext)' /opt/stateless/nginx/www/includes/ailimits.php)
  v62huginMigration=$(grep -cF 'addColumn ai_providers runtime_limits' /opt/stateless/engine/dbUpdates/dbUpdate_2.62.sh)
  echo "2.62 Hugin Setup: limits=$v62huginLimits migration=$v62huginMigration (want 3/1)"
  # Vibes turn limits: 300 by default, a 10,000 ceiling the runner honours too, and old stock
  # values carried forward. The composer locks from the project's fresh answer only -- the stale
  # line must be GONE, not merely joined by the new one.
  v62turnDefault=$(grep -cF "define('VIBES_ROUNDS_DEFAULT', 300)" /opt/stateless/nginx/www/includes/vibes.php)
  v62turnCeiling=$(grep -cF 'min(VIBES_ROUNDS_MAX,' /opt/stateless/engine/tools/vibes/lib/agent.php)
  v62turnUpgrade=$(grep -c '^function vibesSettingsUpgrade' /opt/stateless/nginx/www/includes/vibes.php)
  v62turnForm=$(grep -cF 'max="<?= VIBES_ROUNDS_MAX ?>"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v62turnUnlock=$(grep -cF 'showJob(S.project.openJob || null)' /opt/stateless/nginx/www/js/vibes.js)
  v62turnStale=$(grep -cF 'showJob(S.project.openJob || Vibes.jobs.openFor' /opt/stateless/nginx/www/js/vibes.js)
  v62turnWatchdog=$(grep -cF 'Vibes.vibeTab.reconcile(S.state)' /opt/stateless/nginx/www/js/vibes.js)
  # Vibes long conversations: history is replayed without a layout per event (the old measuring
  # line must be gone), the pane is swapped by its latest caller only, and a finished turn or
  # job keeps the conversation on screen.
  v62replayLive=$(grep -cF 'if (live) { scrollEnd(); forgeScroll(); }' /opt/stateless/nginx/www/js/vibes.js)
  v62replayMeasure=$(grep -cF 'if (f.scrollHeight - f.scrollTop - f.clientHeight < 180) f.scrollTop = f.scrollHeight' /opt/stateless/nginx/www/js/vibes.js)
  v62replayOwner=$(grep -cF 'if (gen !== openGen) return;' /opt/stateless/nginx/www/js/vibes.js)
  v62replayKeep=$(grep -cF 'opts.keepSession && keep && Vibes.vibeTab.isAttached(keep.id)' /opt/stateless/nginx/www/js/vibes.js)
  v62cardProject=$(grep -cF 'Vibes.library.setJob(S.project.id, S.project.openJob || null)' /opt/stateless/nginx/www/js/vibes.js)
  v62cardPoll=$(grep -cF 'Vibes.library.syncJobs(S.state.jobs)' /opt/stateless/nginx/www/js/vibes.js)
  echo "2.62 Vibes library card follows open jobs: from the project answer=$v62cardProject from every state poll=$v62cardPoll (want 1/1)"
  echo "2.62 Vibes long conversations: live-only scroll=$v62replayLive per-event measure=$v62replayMeasure single owner=$v62replayOwner keep session=$v62replayKeep (want 1/0/1/1)"
  echo "2.62 Vibes turn limits: default=$v62turnDefault ceiling=$v62turnCeiling upgrade=$v62turnUpgrade form=$v62turnForm (want 1/1/1/1); composer unlock=$v62turnUnlock stale lock=$v62turnStale watchdog=$v62turnWatchdog (want 1/0/1)"
  v62presentationMigration=$(grep -c '^addColumn ' /opt/stateless/engine/dbUpdates/dbUpdate_2.62.sh)
  v62presentationAssets=0
  if [ -x /opt/stateless/engine/dbUpdates/dbUpdate_2.62.sh ] && [ -s /opt/stateless/nginx/www/images/themes/bosses.png ] && [ -s /opt/stateless/nginx/www/images/themes/gate.png ] && [ -s /opt/stateless/nginx/www/images/themes/ember.png ] && [ -s /opt/stateless/nginx/www/images/themes/hugin.svg ] && [ -s /opt/stateless/nginx/www/js/public-themes.js ]; then v62presentationAssets=1; fi
  echo "2.62 presentation: themes=$v62themes pages=$v62themePages policy writers=$v62overlayWriters migration=$v62presentationMigration assets=$v62presentationAssets (want 1/2/3/5/1)"
  v62portalLayout=$(grep -c 'portal.id = .publicPortal.;' /opt/stateless/nginx/www/js/public-themes.js)
  v62portalLegacy=$(grep -c 'const accountBody ='  /opt/stateless/nginx/www/js/public-themes.js)
  v62portalCache=$(grep -l 'public-themes.js?v=8' /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | wc -l)
  echo "2.62 corrected portal: layout=$v62portalLayout old header=$v62portalLegacy cache=$v62portalCache (want 1/0/2)"
  v62bossGrey=$(grep -cF 'filter:grayscale(1) brightness(.65);' /opt/stateless/nginx/www/css/public-themes.css)
  v62gateGrid=$(grep -cF 'body[data-public-theme="gate"] #publicPortal .theme-world-nav { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr)); }' /opt/stateless/nginx/www/css/public-themes.css)
  v62gateMobile=$(grep -cF 'body[data-public-theme="gate"] #publicPortal .theme-world-nav { grid-template-columns:repeat(auto-fit,minmax(min(100%,160px),1fr)); }' /opt/stateless/nginx/www/css/public-themes.css)
  v62gateOldCache=$(grep -lF 'public-themes.css?v=7' /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | wc -l)
  echo "2.62 Gate world count: desktop=$v62gateGrid mobile=$v62gateMobile obsolete cache=$v62gateOldCache (want 1/1/0)"
  v62bossGreyCache=$(grep -l 'public-themes.css?v=8' /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | wc -l)
  echo "2.62 undefeated bosses: grey=$v62bossGrey cache=$v62bossGreyCache (want 1/2)"
  v62playerViewer=$(grep -cF 'dialog.showModal()' /opt/stateless/nginx/www/js/player-mods.js)
  v62playerScope=$(grep -cF 'playerConfigTokenPlayer($world' /opt/stateless/nginx/www/public/api.php)
  v62playerPrivate=$(grep -c 'server_only.*continue' /opt/stateless/nginx/www/includes/player_mods.php)
  echo "2.62 player mod viewer: modal=$v62playerViewer scoped reads=$v62playerScope private exclusion=$v62playerPrivate (want 1/1/1)"
  # 2.62 enrollment integration: verify the packaged sender and absence of the old transport.
  v62periodic=$(grep -c "self.schedule_check()" /opt/stateless/remote-access/service.py)
  v62header=$(grep -c 'id="remoteConnectionPills"' /opt/stateless/nginx/www/admin/index.php)
  v62library=$(grep -c '^function phvVibesLibrarySummary' /opt/stateless/nginx/www/includes/vibes_summary.php)
  echo "2.62 live status: periodic=$v62periodic header=$v62header local library=$v62library (want 1/1/1)"
  v62healthRemote=$(grep -c "^function phvHealthRuleRemoteAccess" /opt/stateless/nginx/www/includes/health.php)
  v62healthAnalytics=$(grep -c "phvHealthRuleAnalytics" /opt/stateless/nginx/www/includes/health.php)
  v62quietAnalytics=$(grep -c "phvlog WARN" /opt/stateless/engine/tools/pushAnalytics.sh)
  v62healthAction=$(grep -c "b.textContent = .*Open Remote Access" /opt/stateless/nginx/www/admin/index.php)
  echo "2.62 health: remote=$v62healthRemote analytics=$v62healthAnalytics analytics warnings=$v62quietAnalytics remote action=$v62healthAction (want 1/0/0/1)"
  v62analyticsCall=$(grep -cF 'http_code=$(python3 /opt/stateless/engine/tools/analyticsTransport.py "$payload_file")' /opt/stateless/engine/tools/pushAnalytics.sh)
  v62analyticsLegacy=$(grep -cE '^primary_url=|^fallback_url=|^http_code=.*curl' /opt/stateless/engine/tools/pushAnalytics.sh)
  v62analyticsIdentity=$(grep -cF "secrets.token_urlsafe(32)" /opt/stateless/engine/tools/analyticsTransport.py)
  v62analyticsRedirect=$(grep -cF 'urllib.request.build_opener(NoRedirect).open' /opt/stateless/engine/tools/analyticsTransport.py)
  v62analyticsProtocol=$(grep -cF "request('/api/enroll'" /opt/stateless/engine/tools/analyticsTransport.py)
  echo "2.62 analytics: helper call=$v62analyticsCall legacy transport=$v62analyticsLegacy private identity=$v62analyticsIdentity redirect refusal=$v62analyticsRedirect enrollment=$v62analyticsProtocol (want 1/0/1/1/1)"
  v62remote=0
  if [ -x /opt/stateless/remote-access/start.sh ] && [ -r /opt/stateless/remote-access/child.py ] && grep -Fq "[program:remote-access]" /opt/stateless/supervisor.d/phvalheim.conf && [ -f /opt/stateless/nginx/www/admin/remoteAccessAPI.php ] && [ -f /opt/stateless/nginx/www/public/remote-test.php ] && /usr/local/bin/cloudflared --version | grep -q 2026.10.7 && /usr/local/bin/tailscale version | head -1 | grep -qx 1.104.5 && grep -q public.sock /etc/nginx/sites-available/phvalheim.conf; then v62remote=1; fi
  echo "Built-in Remote Access supervision, binaries, API, challenge and socket=$v62remote (want 1)"
  a=$(grep -c "modSelectionCard" /opt/stateless/nginx/www/admin/new_world.php)
  b=$(grep -c "Clearing world md5sum" /opt/stateless/engine/includes/0-functions.sh)
  c=$(grep -c "No client payload found for modded world" /opt/stateless/engine/phvalheim)
  # 2.61: public-UI hardening (docs/RELEASE-NOTES-2.61.md). NEGATIVES first -- each hole is
  # asserted GONE, anchored on the exact spelling of the code that was wrong, because "the new
  # function exists" passes on an image that still carries the old path beside it.
  v61a=$(grep -c "explode('/', \$_GET\['openid_claimed_id'\])" /opt/stateless/nginx/www/public/authenticated.php)
  v61b=$(grep -c 'phvSteamOpenIdVerify(\$openid, \$returnTo)' /opt/stateless/nginx/www/public/authenticated.php)
  v61c=$(grep -rlF "= 'check_authentication'" /opt/stateless/nginx/www | wc -l)
  v61d=$(grep -c "\$_GET\['steamID'\]" /opt/stateless/nginx/www/public/api.php)
  v61e=$(grep -c "name='\$world'" /opt/stateless/nginx/www/includes/db_gets.php)
  v61f=$(grep -c "LIKE '%\$citizen%'" /opt/stateless/nginx/www/includes/db_gets.php)
  # The public (8080) server block only: the admin block keeps its alias, so a whole-file
  # count would read 1 on a correct image and 2 on a broken one, and nobody would notice.
  v61g=$(awk '/listen 8080;/{p=1} /listen 8081;/{p=0} p' /etc/nginx/sites-available/phvalheim.conf | grep -c 'alias /opt/stateful/games/;')
  v61h=$(awk '/listen 8080;/{p=1} /listen 8081;/{p=0} p' /etc/nginx/sites-available/phvalheim.conf | grep -cF 'location ~ ^/stateful/valheim/worlds/([A-Za-z0-9_-]+)/\1(-config)?\.zip$ {')
  v61i=$(grep -c 'X-Content-Type-Options nosniff always' /etc/nginx/sites-available/phvalheim.conf)
  v61j=$(grep -cE 'data-world=\\"\$myWorldHtml\\"|colspan=2>\$myWorldHtml</th>' /opt/stateless/nginx/www/public/authenticated.php)
  v61k=$(grep -c "preg_match('/^\[0-9\]{17}\$/', \$steamID)" /opt/stateless/nginx/www/includes/session_auth.php)
  v61l=$(grep -c "cdnjs.cloudflare.com/ajax/libs/jquery" /opt/stateless/nginx/www/public/index.php)
  echo "2.61 Steam login: old URL-trust path=$v61a (want 0) verifier call=$v61b (want 1) check_authentication files=$v61c (want 1) session id guard=$v61k (want 1)"
  echo "2.61 api/SQL: steamID GET fallback=$v61d (want 0) interpolated world=$v61e (want 0) interpolated citizen=$v61f (want 0)"
  echo "2.61 nginx: whole-tree alias on 8080=$v61g (want 0) payload-only location=$v61h (want 1) nosniff=$v61i (want 1)"
  echo "2.61 page: escaped card names=$v61j (want 4) CDN jquery=$v61l (want 0)"
  # 2.60: verify the complete delivery path, not just the UI label.
  v60a=$(grep -c "^def package_policy" /opt/stateless/engine/tools/clientConfigPolicy.py)
  v60b=$(grep -c "^addColumn mod_config_overrides overridable" /opt/stateless/engine/dbUpdates/dbUpdate_2.60.sh)
  v60c=$(grep -c "class PhvConfigDelivery" /opt/stateless/nginx/www/js/config-delivery.js)
  v60d=$(grep -c "http_response_code(426)" /opt/stateless/nginx/www/public/api.php)
  v60e=$(grep -c 'clientMinVersion="2.0.17"' /opt/stateless/engine/includes/phvalheim-static.conf)
  v60f=$(cat /opt/stateless/nginx/www/admin/edit_world.php /opt/stateless/nginx/www/admin/new_world.php | grep -c "new PhvConfigDelivery")
  v60g=$(grep -c 'class="cfg-overridable"' /opt/stateless/nginx/www/admin/world_configs.php)
  v60h=$(grep -c "markCardEdited(" /opt/stateless/nginx/www/admin/world_configs.php)
  v60p=$(grep -cF 'CURLE_OPERATION_TIMEDOUT ? .01 : 0' /opt/stateless/nginx/www/includes/aiproviders.php)
  v60ports=$(grep -c 'function phvNextManagedGamePort' /opt/stateless/nginx/www/includes/gameports.php)
  v60portengine=$(grep -c 'gamePorts.php assign' /opt/stateless/engine/phvalheim)
  v60portui=$(grep -c 's.gamePortRange?.enabled' /opt/stateless/nginx/www/admin/index.php)
  echo "2.60 managed UDP range: bounded allocator=$v60ports (want 1) engine guard=$v60portengine (want 1) managed settings UI=$v60portui (want 2)"
  echo "2.60 cURL timeout precision: classified boundary=$v60p (want 1)"
  v60m=$(grep -c "'max_rounds' => VIBES_ROUNDS_DEFAULT" /opt/stateless/nginx/www/includes/vibes.php)
  v60n=$(grep -c 'data-stab="limits"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v60o=$(grep -c 'data-type="minutes"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  echo "2.60 limits defaults/UI: named round default=$v60m (want 1) dedicated panel=$v60n (want 2) minute fields=$v60o (want 2)"
  v60i=$(grep -c "function aiChatHttp" /opt/stateless/nginx/www/includes/aiproviders.php)
  v60j=$(grep -c "agent.model_timeout_s" /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v60k=$(grep -c "define.*AI_HTTP_TIMEOUT" /opt/stateless/engine/tools/vibes/vibes.php || true)
  v60l=$(grep -c "function forgeStopMessage" /opt/stateless/engine/tools/vibes/lib/agent.php)
  echo "2.60 Vibes limits: bounded transport=$v60i (want 1) response setting=$v60j (want 1) old fixed transport timeout=$v60k (want 0) recovery messages=$v60l (want 1)"
  echo "2.60 dirty-card paths=$v60h (want 3)"
  echo "2.60 policy=$v60a (want 1) migration=$v60b (want 1) picker=$v60c (want 1) old-client gate=$v60d (want 1) minimum=$v60e (want 1) both pickers=$v60f (want 2) overridable=$v60g (want 1)"
  # The wrapper div itself, anchored. This used to be a bare count of "modSelectionArea"
  # with a printed (want 2) that deliberately included the comment explaining why the toggle
  # moved off it -- a number that any future comment edit would have broken, and which was
  # never in the gate at all, so it asserted nothing either way.
  d=$(grep -c "<div id=\"modSelectionArea\">" /opt/stateless/nginx/www/admin/new_world.php)
  # NEGATIVE, which is the thing actually worth asserting: no live toggle came back onto it.
  d2=$(grep -cE "[(]..modSelectionArea..[)][.]toggle[(]" /opt/stateless/nginx/www/admin/new_world.php)
  # The Access-tab rename. Check the NEW names are in and the OLD ones are gone --
  # counting only the new id would pass on an image that still carried both.
  e=$(grep -c "settingsAccessListToggle" /opt/stateless/nginx/www/admin/index.php)
  f=$(grep -c "settingsPublicToggle" /opt/stateless/nginx/www/admin/index.php)
  # Match the switch ROW LABEL, not the bare strings. The upgrade notice quotes the old
  # name on purpose ("Public World is now Use Access List"), so a bare count of either
  # string says nothing about what the switch is actually labelled.
  g=$(grep -c "pv-row-label\">Use Access List" /opt/stateless/nginx/www/admin/index.php)
  h=$(grep -c "pv-row-label\">Public World" /opt/stateless/nginx/www/admin/index.php)
  echo "modSelectionCard=$a (want 2)"
  echo "Clearing world md5sum=$b (want 1)"
  echo "modded-payload WARNING=$c (want 1)"
  echo "modSelectionArea div=$d (want 1)  NEGATIVE live toggle back=$d2 (want 0)"
  # The Access-tab refactor: ONE shared ID-help disclosure instead of three copies
  # of the banner, and per-list lookup buttons. The css must ship too -- the markup
  # alone renders an unstyled <details>, which looks like nothing was done.
  i=$(grep -c "idHelpDisclosure" /opt/stateless/nginx/www/admin/index.php)
  j=$(grep -c "Easiest way to get" /opt/stateless/nginx/www/admin/index.php)
  k=$(grep -c "pv-list-lookup" /opt/stateless/nginx/www/admin/index.php)
  l=$(grep -c "\.pv-disclosure" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "settingsAccessListToggle=$e (want 3)  settingsPublicToggle=$f (want 0)"
  echo "switch labelled Use Access List=$g (want 1)  still labelled Public World=$h (want 0)"
  # The switch-inversion upgrade notice, and the engine no longer dying on one bad world.
  # The engine check is a NEGATIVE: `exit 1` must be GONE from the whole file. Checking only
  # that the new message is present would pass on an image that had both.
  m=$(grep -c "accessSwitchNoticeShown" /opt/stateless/nginx/www/admin/index.php)
  n=$(grep -c "accessSwitchNoticeShown" /opt/stateless/engine/dbUpdates/dbUpdate_2.40.sh)
  # THREE sites as of 2.47: a world that will not start, one that does not come up in time,
  # and one that will not STOP for an update. Was 2 until the update branch gained its own.
  o=$(grep -c "Marking it broken" /opt/stateless/engine/phvalheim)
  p=$(grep -c "exit 1" /opt/stateless/engine/phvalheim)
  echo "idHelpDisclosure=$i (want 2)  old banner=$j (want 0)"
  echo "pv-list-lookup=$k (want 3)  .pv-disclosure css rules=$l (want >0)"
  echo "accessSwitchNoticeShown ui=$m (want 2) migration=$n (want 4)"
  # HISTORICAL: this used to be one sh -c QUOTED argument, where a single apostrophe -- even
  # inside a comment -- closed the quote early and silently skipped every later check. That is
  # exactly how this script once reported a clean build while skipping its last four checks.
  # Since 2026-10-01 the body is written to $VERIFY_SH through a QUOTED heredoc
  # (<<'PHVVERIFYEOF') and run as a file, so apostrophes are safe and several appear below.
  # The surviving rule is the one the badDelim guard at the top enforces: no payload line may
  # be exactly PHVVERIFYEOF.
  # Crossplay join code, and the offline-world stats sweep.
  # Count the DEFINITION, not every mention: getVanillaJoinInfo() now calls this too, so a bare
  # string count went to 2 and failed the verify on an image that was perfectly correct.
  q=$(grep -c "function getWorldJoinCode" /opt/stateless/nginx/www/includes/db_gets.php)
  # 2.53 moved both of these UP by one, and the numbers are NOT relaxed to >= for it: crossplay
  # became available on modded worlds, so the public card grew a second join-code cell (with its
  # own copy link) and api.php grew a second connection block carrying a joinCode. The vanilla
  # occurrence each of these was written for is still in there; it is now one of two. The 2.53
  # block pins the modded half separately (yy, yac), so if either total drifts again it is a
  # real change and not this one.
  r=$(grep -c "copyVanillaJoinCode" /opt/stateless/nginx/www/public/authenticated.php)
  s=$(grep -c "joinCode" /opt/stateless/nginx/www/public/api.php)
  t=$(grep -c "clearUnreportedWorlds" /opt/stateless/nginx/www/admin/index.php)
  echo "engine marks-broken=$o (want 3)  engine exit-1 count=$p (want 0)"
  # A crossplay world launches with -joincode. Match the URL itself, not the bare word --
  # the comments explaining all this mention "-joincode" nine times.
  u=$(grep -cF "steam://run/892970//-joincode" /opt/stateless/nginx/www/public/authenticated.php)
  v=$(grep -cF "steam://run/892970//-joincode" /opt/stateless/nginx/www/public/api.php)
  echo "getWorldJoinCode=$q (want 1)  copyVanillaJoinCode=$r (want 4, was 3 before 2.53)  api joinCode=$s (want 2, was 1 before 2.53)"
  echo "clearUnreportedWorlds=$t (want 2)"
  # The join path must follow the RUNNING backend, not the crossplay column.
  w=$(grep -c "function getWorldNetBackend" /opt/stateless/nginx/www/includes/db_gets.php)
  x=$(grep -c "connection.playfab" /opt/stateless/nginx/www/public/authenticated.php)
  # DELIBERATELY 0 since the crossplay-join-modal change. -joincode joins Valheim with no
  # character selected, so the client falls back to its Odev (Developer) profile, and the card
  # now opens a how-to-join modal instead. If either goes back to 1 the dead launch URL has
  # returned. Do NOT re-baseline them to whatever the image contains.
  # NOTE: the apostrophe ban that used to apply here is OBSOLETE -- the body is a quoted
  # heredoc written to a file since 2026-10-01, not an sh -c argument. Kept as a pointer
  # because the old warning is repeated in several places and all of them meant this.
  cl=$(grep -c "showCrossplayJoin" /opt/stateless/nginx/www/public/authenticated.php)
  cm=$(grep -c "crossplayJoinModal" /opt/stateless/nginx/www/public/authenticated.php)
  cn=$(grep -c "crossplay-join-dialog" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # TWO href NULLs are correct: the offline-world early return and the crossplay return.
  # If the crossplay launch URL is ever restored this drops to 1, so the count still catches it.
  co=$(grep -cE "href.+=> NULL," /opt/stateless/nginx/www/includes/db_gets.php)
  cq=$(grep -cF "steam://run/892970//-joincode" /opt/stateless/nginx/www/includes/db_gets.php)
  echo "joincode launch url GONE: card=$u (want 0)  api=$v (want 0)  db_gets=$cq (want 0)"
  # The modal MUST outrank the backdrop. The page carries a pre-bootstrap .modal rule at
  # z-index 1050 that makes .modal itself the dim layer; with the backdrop also at 1050 the
  # backdrop painted over the dialog, so it looked dimmed and Close could not be clicked.
  cr=$(grep -c "crossplayJoinModal.modal" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "crossplay modal: opener=$cl (want 3)  markup=$cm (want 4)  css=$cn (want 1)  null href=$co (want 2)"
  echo "crossplay modal stacking override=$cr (want 1)"
  # OPEN is a pill like every other one now. The muted STYLE is what made it look different, so
  # check the css, not the php -- the php still mentions the old class name in a comment.
  cs=$(grep -c "vanilla-badge-muted" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  ct=$(grep -c "accent-primary" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "pill styling: muted rule gone=$cs (want 0)  accent still used=$ct (want >0)"
  # Analytics payload must never be handed to jq on the command line: Linux caps one argv entry
  # at 128 KiB, so a server with enough worlds x mods got "Argument list too long" and every
  # push failed. Large JSON goes through files now.
  cu=$(grep -c "slurpfile worlds" /opt/stateless/engine/tools/pushAnalytics.sh)
  cv=$(grep -c "slurpfile mods" /opt/stateless/engine/tools/pushAnalytics.sh)
  cw=$(grep -v "^#" /opt/stateless/engine/tools/pushAnalytics.sh | grep -c "argjson worlds")
  echo "analytics payload by file: worlds=$cu (want 1)  mods=$cv (want 1)  stale argjson=$cw (want 0)"
  echo "getWorldNetBackend=$w (want 1)  poll keys off connection.playfab=$x (want 1)"
  # The empty-access-list work: the save-time refusal, and the start-time warning for worlds
  # that predate it. Match the WARNING text, not the word "empty" -- this file discusses empty
  # lists in several comments and a bare word count would pass on an image with none of this.
  # Both strings flipped TWICE: reworded when a fail-closed placeholder made "lets everyone in"
  # false, then back when the placeholder was dropped. They are matched on the CONSEQUENCE
  # clause deliberately -- that is the part that has to stay true, and $ae below asserts the
  # other wording is gone, so an image carrying both cannot pass.
  y=$(grep -c "it would let everyone in rather than nobody" /opt/stateless/nginx/www/admin/adminAPI.php)
  z=$(grep -cF "ANYONE CAN JOIN" /opt/stateless/games/valheim/scripts/syncAccessLists.sh)
  echo "empty-list save refusal=$y (want 1)  start-time warning=$z (want 1)"
  # The fail-closed placeholder was TRIED and DROPPED. Assert it is gone from both writers:
  # it is exactly the kind of thing that gets reintroduced by someone reading the old commit.
  aa=$(grep -cF "76561197960265728" /opt/stateless/games/valheim/scripts/syncAccessLists.sh)
  ab=$(grep -cF "76561197960265728" /opt/stateless/nginx/www/includes/accesslists.php)
  ac=$(grep -c "setPublic(\$pdo, \$world, \$accessOpen ? 1 : 0)" /opt/stateless/nginx/www/admin/adminAPI.php)
  ad=$(grep -c "accessModel" /opt/stateless/nginx/www/admin/new_world.php)
  ae=$(grep -c "nobody at all would be able to join" /opt/stateless/nginx/www/admin/adminAPI.php)
  echo "placeholder GONE: shell=$aa (want 0)  php=$ab (want 0)"
  echo "create sets access model=$ac (want 1)  who-can-join radios=$ad (want 2)  stale wording=$ae (want 0)"
  # A restricted world must demand a first player id, the player page must show the player
  # their own id, and Settings must warn on an enforced-but-empty list. The id validation is
  # checked SERVER side -- the form check alone would leave the endpoint open.
  af=$(grep -c "A restricted world needs at least one player ID" /opt/stateless/nginx/www/admin/adminAPI.php)
  ag=$(grep -c "accessFirstId" /opt/stateless/nginx/www/admin/new_world.php)
  ah=$(grep -c "steamid-self" /opt/stateless/nginx/www/public/authenticated.php)
  ai=$(grep -c "\.steamid-self" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  aj=$(grep -c "function writeToClipboard" /opt/stateless/nginx/www/public/authenticated.php)
  ak=$(grep -c "emptyAccessListOverlay" /opt/stateless/nginx/www/admin/index.php)
  al=$(grep -c "maybeWarnEmptyAccessList" /opt/stateless/nginx/www/admin/index.php)
  echo "create demands id: server=$af (want 1)  form=$ag (want 10)"
  echo "self steamid: markup=$ah (want 5)  css=$ai (want 4)  shared clipboard=$aj (want 1)"
  echo "empty-list modal: overlay=$ak (want 3)  predicate=$al (want 2)"
  # Access IDs are stored and shown in the V_ form. The NEGATIVE is the important one: the old
  # digits-only regex must be GONE from both the create endpoint and the create form, or the
  # V_ value the form now tells you to paste is rejected by the thing validating it.
  au=$(grep -cF "valid[] = \$canonical" /opt/stateless/nginx/www/includes/accesslists.php)
  av=$(grep -c "steamAccessID" /opt/stateless/nginx/www/public/authenticated.php)
  aw=$(grep -A14 "^\.steamid-self {" /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -c "white-space: nowrap")
  ax=$(grep -c "placeholder=\"V_76561197960287930\"" /opt/stateless/nginx/www/admin/new_world.php)
  ay=$(grep -hc "\^\[0-9\]{17}\$" /opt/stateless/nginx/www/admin/adminAPI.php /opt/stateless/nginx/www/admin/new_world.php | paste -sd+ | bc)
  az=$(grep -c "canonicalFirstId" /opt/stateless/nginx/www/admin/adminAPI.php)
  echo "canonical stored=$au (want 1)  player-page V_ id=$av (want 3)  id does not wrap=$aw (want 1)"
  echo "create example is V_=$ax (want 1)  stale digits-only regex=$ay (want 0)  create canonicalises=$az (want 3)"
  # Crossplay was vanilla-only here. 2.53 REVERSED that, so ba and bd have flipped from
  # want-1 to want-0: they now assert the two gates are GONE rather than present. Kept in place
  # rather than deleted, because a marker that changes direction is the clearest record there
  # is that the behaviour changed deliberately -- and the 2.53 block asserts the same two
  # things from the other side (ya, yh), so neither gate can come back unnoticed.
  #
  # bb and bc were 2 each, and that WAS luck, as the comment here used to half-admit. bb's
  # second hit was a mention of #crossplayRow inside a comment in toggleVanillaFields(), and
  # the access-control work rewrote that comment -- so a count of raw occurrences dropped to 1
  # and failed the build over prose. bb now counts the id ATTRIBUTE, which is the thing that
  # has to exist. What the ids are USED for is pinned by the 2.53 UI negatives (yp, yq, yr).
  #
  # The old NO APOSTROPHES rule for this section no longer applies: the verify body is a
  # quoted heredoc run from a file, not an sh -c argument. See the note at the top.
  ba=$(grep -c "crossplay set but is MODDED" /opt/stateless/games/valheim/scripts/startWorld.sh)
  bb=$(grep -c 'id="crossplayRow"' /opt/stateless/nginx/www/admin/index.php)
  bc=$(grep -c "crossplayOption" /opt/stateless/nginx/www/admin/new_world.php)
  bd=$(grep -c "isVanilla && !empty(.vanillaOptions..crossplay..)" /opt/stateless/nginx/www/admin/adminAPI.php)
  echo "crossplay NOW ANY WORLD: launch gate gone=$ba (want 0, was 1 before 2.53)  settings row=$bb (want 1, now the id attribute only)  create option=$bc (want 2)  createWorld gate gone=$bd (want 0, was 1 before 2.53)"
  # World cards online-first, and the player id on its own line. The stale ORDER BY is a
  # NEGATIVE: the PHP sort would mask its return, so nothing would visibly break.
  be=$(grep -c "function sortWorldsOnlineFirst" /opt/stateless/nginx/www/includes/db_gets.php)
  bf=$(grep -c "sortWorldsOnlineFirst(.getMyWorlds, .worldIsOnline)" /opt/stateless/nginx/www/public/authenticated.php)
  bg=$(grep -c "ORDER BY currentMemory" /opt/stateless/nginx/www/includes/db_gets.php)
  bh=$(grep -A6 "^\.steamid-self {" /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -c "display: block")
  echo "card order: sorter=$be (want 1)  caller=$bf (want 1)  stale ORDER BY=$bg (want 0)  id on own line=$bh (want 1)"
  # Card tables MUST stay height=100% -- that is what makes the cards roomy. Removing it
  # collapsed every card to its content and the UI came out squashed. The name/Launch/hint rows
  # are pinned in CSS instead, so they stop claiming a share of the slack. 3 = header + 2 cards.
  bi=$(grep -c "table width=100% height=100%" /opt/stateless/nginx/www/public/authenticated.php)
  bj=$(grep -c "catbox th.card_worldLaunch" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # bk and bl went UP by one earlier in 2.53 when the modded card gained a hint row, and are
  # now back DOWN to their original values because that row was removed again -- it repeated
  # what the CROSSPLAY pill and the join code beside it already said, and it rendered unstyled
  # because .vanilla-hint sizing is scoped `.catbox-vanilla .vanilla-hint` and a modded card is
  # a plain .catbox.
  #
  # So: exactly ONE hint row (the vanilla card keeps its own) and TWO slack spacers. Restored
  # to the pre-2.53 numbers rather than left at the inflated ones, because a marker that still
  # expects a row the product no longer has is a marker that fails on correct code.
  bk=$(grep -c "vanilla-hint. colspan=2" /opt/stateless/nginx/www/public/authenticated.php)
  echo "card layout: full-height tables=$bi (want 3)  header rows pinned=$bj (want 1)  hint in table=$bk (want 1)"
  # Row spacing, session-scoped backend detection, and the dropped Server row.
  bl=$(grep -c "card-slack" /opt/stateless/nginx/www/public/authenticated.php)
  bm=$(grep -c "function phvCurrentSessionTail" /opt/stateless/nginx/www/includes/db_gets.php)
  bn=$(grep -c "function worldIsPlayFab" /opt/stateless/nginx/www/includes/db_gets.php)
  bo=$(grep -c "serverRow" /opt/stateless/nginx/www/public/authenticated.php)
  echo "row slack rows=$bl (want 2)  session tail=$bm (want 1)  worldIsPlayFab=$bn (want 1)  serverRow=$bo (want 2)"
  # The plugin parents must be created BEFORE the unzip that needs them, and exit 11 must stay
  # tolerated -- treating it as failure would mark every modded world broken.
  # 2.53 moved these from a hardcoded game/BepInEx path to $treeRoot, because the install
  # loop now runs once per destination tree. Re-anchored on the new form rather than dropped:
  # unzip -d still creates only the LAST path component, so a missing parent still means
  # EVERY plugin unzip fails silently into a world that boots with no mods.
  am=$(grep -c "mkdir -p \$treeRoot/BepInEx/plugins" /opt/stateless/engine/includes/0-functions.sh)
  an=$(grep -c "unzipResult -ne 11" /opt/stateless/engine/includes/0-functions.sh)
  mkline=$(grep -n "mkdir -p \$treeRoot/BepInEx/plugins" /opt/stateless/engine/includes/0-functions.sh | head -1 | cut -d: -f1)
  uzline=$(grep -n "BepInEx/plugins/\$modName/" /opt/stateless/engine/includes/0-functions.sh | head -1 | cut -d: -f1)
  ao=0; [ -n "$mkline" ] && [ -n "$uzline" ] && [ "$mkline" -lt "$uzline" ] && ao=1
  echo "plugins mkdir=$am (want 1)  tolerates exit 11=$an (want 1)  mkdir before unzip=$ao (want 1)"
  # Both admin launch paths must go through the shared helper, and the unconditional +connect
  # must be GONE from both -- checking only that the helper is called would pass on an image
  # where one path still built its own href.
  ap=$(grep -c "function getVanillaJoinInfo" /opt/stateless/nginx/www/includes/db_gets.php)
  # RE-ANCHORED in 2.53, and the old form was a false pass rather than a false fail. A bare
  # "getVanillaJoinInfo(" count over index.php was 3: one real call and TWO comment mentions.
  # It was therefore mostly measuring its own prose -- rewording a comment in 2.53 dropped it
  # to 2 and failed the verify on an image whose call site was untouched and correct. Anchored
  # on the leading ternary now, which only the real call has. 1 before 2.53 and 1 after, so the
  # re-anchoring is not hiding a change.
  aq=$(grep -cE "^[[:space:]]*\? getVanillaJoinInfo\(" /opt/stateless/nginx/www/admin/index.php)
  ar=$(grep -c "getVanillaJoinInfo(" /opt/stateless/nginx/www/admin/adminAPI.php)
  as=$(grep -c "function launchButtonHtml" /opt/stateless/nginx/www/admin/index.php)
  at=$(grep -hcE "^[[:space:]]*\? .steam://run/892970//\+connect ." /opt/stateless/nginx/www/admin/index.php /opt/stateless/nginx/www/admin/adminAPI.php | paste -sd+ | bc)
  echo "shared join helper=$ap (want 1)  admin render=$aq (want 1, re-anchored in 2.53)  admin poll=$ar (want 2)"
  echo "js null-href guard=$as (want 1)  stale unconditional +connect=$at (want 0)"

  # ---- 2.41 ----------------------------------------------------------------------------
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  # The Dockerfile is not copied into the image, so read the ENV it set. This is the value
  # dbUpdater and the admin UI actually see.
  # Compared against EXPECT_VER passed in from the Dockerfile, NOT a literal. This was
  # pinned to 2.43 and duly failed the 2.44 build on an image that was correct -- a marker
  # that has to be hand-edited every release is a marker that cries wolf every release.
  ver=0; [ "${phvalheimVersion:-}" = "${EXPECT_VER:-}" ] && ver=1
  # A live world is described by what it was STARTED with, not by the saved columns. The
  # snapshot writer and all four readers have to ship together -- the readers alone would fall
  # back to the database for every world and the bug would look fixed while being present.
  bp=$(grep -c "running-options" /opt/stateless/games/valheim/scripts/startWorld.sh)
  bq=$(grep -c "function runningWorldOptions" /opt/stateless/nginx/www/includes/db_gets.php)
  br=$(grep -c "function savedWorldOptions" /opt/stateless/nginx/www/includes/db_gets.php)
  bs=$(grep -c "function effectiveWorldOptions" /opt/stateless/nginx/www/includes/db_gets.php)
  bt=$(grep -c "function worldRestartPending" /opt/stateless/nginx/www/includes/db_gets.php)
  bu=$(grep -c "restartPending" /opt/stateless/nginx/www/admin/index.php)
  bv=$(grep -c "restartPending" /opt/stateless/nginx/www/admin/adminAPI.php)
  bw=$(grep -c "restart-pending-badge" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "version=$phvalheimVersion matches Dockerfile=$EXPECT_VER -> $ver (want 1)"
  echo "runtime snapshot: writer=$bp (want 1)  readers=$bq/$br/$bs/$bt (want 1 each)"
  echo "restart pending: ui=$bu (want 7)  poll=$bv (want 1)  css=$bw (want 1)"
  # A world may run with no password; what it cannot do is run LISTED without one. Both
  # surfaces gate the listing control.
  #
  # Comment lines are stripped before counting, because several of these counts have moved for
  # comment edits rather than behaviour.
  #
  # Back to THREE: the definition, the password field's oninput, and the modal-open call. A
  # pre-release of 2.53 briefly had a fourth, from syncCrossplayWarning(), when crossplay was
  # wrongly made a blocker on listing. That call went when the gate did -- the password is the
  # only input that changes this row, so nothing else needs to re-evaluate it.
  bx=$(grep -v '^[[:space:]]*//' /opt/stateless/nginx/www/admin/index.php | grep -c "syncListedAvailability")
  by=$(grep -c "syncListedAvailability" /opt/stateless/nginx/www/admin/new_world.php)
  echo "listing gated: settings=$bx (want 3; the 2.53 pre-release crossplay re-check made it 4)  create=$by (want 2)"
  # Access pills. The removed one is a NEGATIVE: counting only the new pills would pass on an
  # image that still carried the old IN SERVER BROWSER pill alongside them.
  bz=$(grep -c "function accessBadges" /opt/stateless/nginx/www/public/authenticated.php)
  ca=$(grep -c "accessBadge(.published." /opt/stateless/nginx/www/public/authenticated.php)
  cb=$(grep -c "accessBadge(.password." /opt/stateless/nginx/www/public/authenticated.php)
  cc=$(grep -c ">in server browser<" /opt/stateless/nginx/www/public/authenticated.php)
  echo "access pills: helper=$bz (want 1)  published=$ca (want 1)  password=$cb (want 1)  stale listed pill=$cc (want 0)"
  # One switch size everywhere. The override being GONE is the check that matters -- the base
  # rule shrinking while a 44x24 override survived is exactly the bug being fixed.
  cd=$(grep -c "pv-panel .switch" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  ce=$(grep -A5 "^\.switch {" /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -c "width: 32px")
  cf=$(grep -c "slider::after" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "switches: stale override=$cd (want 0)  base 32px=$ce (want 1)  hit-area pseudo=$cf (want 2)"
  # The self-hosted font. OFL.txt is a LICENCE CONDITION, not tidiness -- it must ship with
  # the files. The malformed spacer td that never closed its tag is a negative.
  cg=$(ls /opt/stateless/nginx/www/css/fonts/*.woff2 2>/dev/null | wc -l)
  ch=$(ls /opt/stateless/nginx/www/css/fonts/OFL.txt 2>/dev/null | wc -l)
  ci=$(grep -c "JetBrainsMono-" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  cj=$(grep -c "td style=.height: 12px;." /opt/stateless/nginx/www/public/authenticated.php)
  ck=$(grep -c "card-gap" /opt/stateless/nginx/www/public/authenticated.php)
  echo "font: woff2=$cg (want 3)  OFL=$ch (want 1)  face rules=$ci (want 3)"
  echo "spacer: malformed td=$cj (want 0)  card-gap cell=$ck (want 2)"

  # ---- 2.43: the multi-source mod catalogue ---------------------------------------------
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  #
  # python3 is FIRST because everything else here depends on it. The mod catalogue sync and a
  # world mod resolution are both Python, and before 2.43 python3 was in the image only as a
  # transitive dependency of software-properties-common. If this is 0 the whole mod system is
  # gone and no other check would say so.
  da=0; command -v python3 >/dev/null 2>&1 && da=1
  db=0; [ -x /opt/stateless/engine/tools/modSync.py ] && db=1
  dc=0; [ -x /opt/stateless/engine/tools/worldMods.py ] && dc=1
  dd=0; [ -x /opt/stateless/engine/dbUpdates/dbUpdate_2.43.sh ] && dd=1
  # Both scripts must actually COMPILE in the image. A syntax error would otherwise only
  # surface at the first cron tick, hours after the build reported success.
  de=0; python3 -m py_compile /opt/stateless/engine/tools/modSync.py 2>/dev/null && de=1
  df=0; python3 -m py_compile /opt/stateless/engine/tools/worldMods.py 2>/dev/null && df=1
  echo "2.43 python: interpreter=$da (want 1)  modSync=$db worldMods=$dc migration=$dd (want 1 each)"
  echo "2.43 python compiles: modSync=$de worldMods=$df (want 1 each)"

  # The new cron must be in, and BOTH old Thunderstore crons out. Checking only that modSync
  # is present would pass on an image still running the 12-hourly bash re-parse alongside it.
  dg=$(ls /etc/cron.d/modSync 2>/dev/null | wc -l)
  dh=$(ls /etc/cron.d/tsSyncLocalParse /etc/cron.d/tsSyncRemoteParse 2>/dev/null | wc -l)
  echo "2.43 cron: modSync=$dg (want 1)  stale ts crons=$dh (want 0)"

  # Case-SENSITIVE identity columns. Without as_cs the unique key treats Iron_ModPack and
  # Iron_Modpack as one row and they overwrite each other on every sync -- 22 such pairs exist
  # on Thunderstore. 6 = owner/name on mods, version on mod_versions, and the migration joins.
  di=$(grep -c "utf8mb4_0900_as_cs" /opt/stateless/engine/dbUpdates/dbUpdate_2.43.sh)
  dj=$(grep -c "content_hash" /opt/stateless/engine/dbUpdates/dbUpdate_2.43.sh)
  echo "2.43 collation: as_cs mentions=$di (want >0)  content_hash=$dj (want >0)"

  # The install path must use the STORED download_url. The old template only ever worked for
  # Thunderstore -- Hexium serves from cdn.hexium.gg behind an opaque numeric path -- so the
  # stale template being GONE is the check that matters.
  #
  # Counted BY MODE, not as a bare count of the tool name. 2.43 cares that these three
  # specific invocations exist; a bare count also moves whenever a later release adds a call
  # site, which is what happened in 2.47 (--record-installed) -- and the wrong fix is to
  # relax this number to absorb it, because then the 2.43 line no longer asserts anything
  # about 2.43. The total call-site count lives in the 2.47 block instead.
  dk=$(grep -cE "worldMods.py --world .+(--resolve|--plan|--viewer-json)" /opt/stateless/engine/includes/0-functions.sh)
  dl=$(grep -c "tsModDownloadUrl/\$modAuthor" /opt/stateless/engine/includes/0-functions.sh)
  dm=$(grep -c "requiredMods=" /opt/stateless/engine/includes/phvalheim-static.conf)
  dn=$(grep -c "requiredTsMods=" /opt/stateless/engine/includes/phvalheim-static.conf)
  echo "2.43 install path: resolve/plan/viewer calls=$dk (want 3)  stale url template=$dl (want 0)"
  echo "2.43 required mods by owner/name=$dm (want 1)  stale uuid list=$dn (want 0)"

  # The picker and the panel. Pills for BOTH sources must be styled or the source marker is
  # invisible, and modcatalog.php is what every endpoint now reads through.
  do_=$(ls /opt/stateless/nginx/www/includes/modcatalog.php 2>/dev/null | wc -l)
  dp=$(grep -c "src-pill.src-ts" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  dq=$(grep -c "src-pill.src-hex" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  dr=$(grep -c "modSourceFilter" /opt/stateless/nginx/www/admin/new_world.php)
  ds=$(grep -c "modSourceFilter" /opt/stateless/nginx/www/admin/edit_world.php)
  dt=$(grep -c "modSyncPanel" /opt/stateless/nginx/www/admin/index.php)
  # The picker must key on mods.id, not the source uuid: 600 package uuids exist in BOTH
  # catalogues, so a uuid key renders one checkbox for two different mods.
  du=$(grep -hc "mod.moduuid" /opt/stateless/nginx/www/admin/new_world.php /opt/stateless/nginx/www/admin/edit_world.php | paste -sd+ | bc)
  echo "2.43 catalogue lib=$do_ (want 1)  pill css ts=$dp hex=$dq (want >0 each)"
  echo "2.43 source filter: new=$dr edit=$ds (want >0 each)  sync panel=$dt (want >0)"
  echo "2.43 stale moduuid keying=$du (want 0)"

  # The version selector and the pin column, on both forms.
  dv=$(grep -hc "mod-version" /opt/stateless/nginx/www/admin/new_world.php /opt/stateless/nginx/www/admin/edit_world.php | paste -sd+ | bc)
  dw=$(grep -c "getModVersions" /opt/stateless/nginx/www/admin/adminAPI.php)
  dx=$(grep -c "pin_version_id" /opt/stateless/nginx/www/includes/modcatalog.php)
  echo "2.43 version selector refs=$dv (want >0)  versions endpoint=$dw (want >0)  pin column=$dx (want >0)"

  # Release notes for THIS version, or the upgrade modal shows nothing.
  dy=$(grep -c "2.43. => \[" /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.43 whatsnew entry=$dy (want 1)"

  # world_mods is keyed on worlds.id, so a delete that leaves its rows behind is not just
  # untidy: InnoDB recomputes AUTO_INCREMENT as MAX(id)+1 on restart, so the next world
  # created can be handed a recycled id and inherit the deleted world mod selection.
  # EVERY path that deletes a world must clear it first. That was 2 paths through 2.49
  # (normal delete AND failed deployment); 2.50 removed the failed-deployment one, which
  # deleted a world because a chown returned non-zero, so there is now exactly 1.
  #
  # This is a real count change, not a relaxed number: the assertion is still "every
  # delete path clears world_mods", and the REASON it is 1 is pinned separately by the
  # 2.50 negative marker vb (create branch deletes row=0). If a second delete path ever
  # comes back, this goes to 2 and vb goes to 1, and both have to be explained.
  dz=$(grep -c "deleteWorldModRows" /opt/stateless/engine/phvalheim)
  ea=$(grep -c "function deleteWorldModRows" /opt/stateless/engine/includes/0-functions.sh)
  eb=$(grep -c "function pruneOrphanedWorldMods" /opt/stateless/engine/includes/0-functions.sh)
  ec=$(grep -c "^pruneOrphanedWorldMods" /opt/stateless/engine/phvalheim)
  # The vanilla switch purge has to reach world_mods too, or it reports success and then
  # builds the world with its full mod list anyway.
  ed=$(grep -c "DELETE wm FROM world_mods" /opt/stateless/nginx/www/includes/db_sets.php)
  echo "2.43 orphan guard: delete calls=$dz (want 1, was 2 before 2.50)  fn=$ea sweep fn=$eb boot sweep=$ec (want 1 each)"
  echo "2.43 vanilla purge clears world_mods=$ed (want 1)"

  # ---- the tsSync removal: NEGATIVES ----------------------------------------------------
  # All of these are "must be zero". A positive check that the new sync exists would pass
  # perfectly well on an image still carrying the old one alongside it, which is the state
  # that actually causes trouble -- two syncs writing the same tables.
  ee=$(ls /opt/stateless/engine/tools/tsSyncLocalParse.sh \
          /opt/stateless/engine/tools/tsSyncLocalParseMultithreaded.sh \
          /opt/stateless/engine/tools/tsSyncRemoteParse.sh \
          /opt/stateless/engine/tools/tsPrune.sh \
          /opt/stateless/engine/tools/tsModDepGetter.sh \
          /opt/stateless/engine/tools/modLookup.sh \
          /opt/stateless/engine/tools/exportTsModsSeed.sh 2>/dev/null | wc -l)
  ef=$(ls -d /opt/stateless/engine/tools/ts_wip /opt/stateless/nginx/www/todelete 2>/dev/null | wc -l)
  # tsSeeder fetched a 14MB dump from GitHub straight into mysql with no integrity check.
  eg=$(grep -c "tsSeeder" /opt/stateless/engine/tools/newdbMySQL.sh)
  eh=$(grep -c "create table tsmods" /opt/stateless/engine/tools/newdbMySQL.sh)
  echo "2.43 old sync scripts gone=$ee (want 0)  scratch/graveyard dirs gone=$ef (want 0)"
  echo "2.43 tsSeeder call gone=$eg (want 1: the comment only)  fresh-install tsmods gone=$eh (want 0)"

  # The sidebar nav item and the three helpers it drove. Checked in the SOURCE here; the
  # browser oracle (dev_tools/test-modsync-panel.js) checks the rendered page.
  ei=$(grep -c "tsSyncTool\|tsSyncStop\|tsSyncIcon" /opt/stateless/nginx/www/admin/index.php)
  ej=$(grep -c "function confirmThunderstoreSync\|function stopThunderstoreSync\|function updateTsSyncStatus" /opt/stateless/nginx/www/admin/index.php)
  ek=$(grep -c "manual_ts_sync_start" /opt/stateless/nginx/www/admin/index.php)
  el=$(grep -c "function stopTsSyncJson\|case .stopTsSync." /opt/stateless/nginx/www/admin/adminAPI.php)
  em=$(grep -c "ss-thunderstore_chunk_size\|ss-thunderstore_local_sync" /opt/stateless/nginx/www/admin/index.php)
  echo "2.43 sidebar sync gone: ids=$ei helpers=$ej handler=$ek api=$el settings=$em (want 0 each)"

  # Mod counts must come from world_mods. Reading the legacy columns reported 0 for every
  # world -- a wrong number that looks exactly like a correct one.
  # en is 1, not 0: one comment in db_gets.php names the legacy column to explain why the
  # counts no longer read it. The assertion that matters is ep -- no live tsmods query.
  en=$(grep -c "thunderstore_mods" /opt/stateless/nginx/www/includes/db_gets.php)
  eo=$(grep -c "FROM world_mods" /opt/stateless/nginx/www/includes/db_gets.php)
  ep=$(grep -c "FROM tsmods" /opt/stateless/nginx/www/includes/db_gets.php)
  er=$(grep -c "FROM tsmods" /opt/stateless/engine/tools/worldBackup)
  echo "2.43 counts from world_mods: legacy col refs=$en (want 1: a comment) joins=$eo (want 3) tsmods=$ep (want 0)"
  echo "2.43 backup manifest tsmods read gone=$er (want 0)"

  # ---- per-catalogue live sync log -------------------------------------------------------
  es=$(grep -c "CREATE TABLE mod_sync_log" /opt/stateless/engine/dbUpdates/dbUpdate_2.43.sh)
  et=$(grep -c "phase_timings" /opt/stateless/engine/dbUpdates/dbUpdate_2.43.sh)
  # The engine must RECORD lines, not just print them, or the pane has nothing to show.
  eu=$(grep -c "def record" /opt/stateless/engine/tools/modSync.py)
  ev=$(grep -c "INSERT INTO mod_sync_log" /opt/stateless/engine/tools/modSync.py)
  # _CURRENT_RUN must be cleared in a finally, or one catalogue log absorbs the next.
  ew=$(grep -c "_CURRENT_RUN = None" /opt/stateless/engine/tools/modSync.py)
  ex=$(grep -c "def prune_logs" /opt/stateless/engine/tools/modSync.py)
  echo "2.43 log table=$es timings col=$et (want >0)  record fn=$eu insert=$ev reset=$ew prune=$ex"

  # The API and the pane.
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  # this file, and it caught this line on its first run -- reporting a perfectly good image
  # as broken.
  ey=$(grep -c getModSyncLog /opt/stateless/nginx/www/admin/adminAPI.php)
  ez=$(grep -c "function modSyncLog" /opt/stateless/nginx/www/includes/modcatalog.php)
  fa=$(grep -c "logPaneHtml\|pollModSyncLog" /opt/stateless/nginx/www/admin/index.php)
  fb=$(grep -c "pre.ms-log" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # The poll must NOT pin itself to a known run id -- that latches the pane onto the first
  # run it sees and it then silently describes the wrong sync forever.
  fc=$(grep -c "Deliberately WITHOUT runId" /opt/stateless/nginx/www/admin/index.php)

  # duplicate-plugin collapse (one BepInEx for a world spanning both catalogues)
  fd=$(grep -c "def by_plugin" /opt/stateless/engine/tools/worldMods.py)
  fe=$(grep -c "def install_rows" /opt/stateless/engine/tools/worldMods.py)
  ff=$(grep -c "def version_key" /opt/stateless/engine/tools/worldMods.py)
  # viewer_json must go through install_rows, not world_mods directly -- reading the table
  # is what listed the plugin twice.
  fg=$(grep -c "install_rows(wid)" /opt/stateless/engine/tools/worldMods.py)
  # NEGATIVE: the pre-prune counts line must no longer claim a removal
  fh=$(grep -c "mods +{len(new_m)} ~{len(chg_m)} -{len(gone_m)}" /opt/stateless/engine/tools/modSync.py)
  fi_=$(grep -c "delisted by the source" /opt/stateless/engine/tools/modSync.py)
  fj=$(grep -c "removed {len(gone_m)} mod(s)" /opt/stateless/engine/tools/modSync.py)

  # boot sync: both catalogues on every start, no longer empty-catalogue-only
  fk=$(grep -c "^function syncModCatalogue()" /opt/stateless/engine/includes/0-functions.sh)
  fl=$(grep -c "^syncModCatalogue" /opt/stateless/engine/phvalheim)
  # NEGATIVE: the empty-only seeder name must be gone from BOTH the function and the caller,
  # or the engine calls a name that no longer exists and the catalogue never syncs at boot.
  # grep -o + wc, NOT awk: a single-quoted awk program inside this sh -c block closes the
  # outer quote, so $2 reaches the OUTER bash and dies on set -u. Same trap as the rest of
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  fm=$(grep -o seedModCatalogue /opt/stateless/engine/includes/0-functions.sh \
       /opt/stateless/engine/phvalheim 2>/dev/null | wc -l)
  # The sync must NOT be forced (a full refetch on every container restart) and must use
  # trigger=boot (trigger=cron obeys modSyncIntervalHours and would silently skip).
  # Anchor on the INVOCATION, not the bare string. This was `grep -c "trigger boot"`, which
  # also matched the comment above the call site that 2.47 added to explain the flag -- so it
  # read 2 against a printed (want 1) while its own gate was the looser `-gt 0`, and the log
  # showed a mismatch on an image that was perfectly correct. Marker rot, not a regression.
  fn=$(grep -cE "modSync.py .*--trigger boot" /opt/stateless/engine/includes/0-functions.sh)
  # fo anchored on the literal string "setsid /opt/stateless/engine/tools/modSync.py" until
  # 2.52 put an su between the two halves. The grep then matched nothing, the pipe counted
  # nothing, and fo read 0 -- its own want value -- so it went on passing while asserting
  # NOTHING about --force. Re-anchored on the line that actually launches the sync, which is
  # what it always meant. Keep this counting the LAUNCH, not any fixed prefix of it.
  fo=$(grep -A1 -E "modSync.py --source all --trigger boot" \
       /opt/stateless/engine/includes/0-functions.sh | grep -c -- "--force")
  echo "2.43 boot sync fn=$fk caller=$fl (want 1/1)  old seeder refs=$fm (want 0)"
  echo "2.43 boot sync trigger=$fn (want 1)  forced=$fo (want 0)"

  # mod picker: a toggle must not send the operator back to the top of the list
  fp=$(grep -c "function redrawInPlace" /opt/stateless/nginx/www/admin/new_world.php)
  fq=$(grep -c "function redrawInPlace" /opt/stateless/nginx/www/admin/edit_world.php)
  # NEGATIVE: a bare draw() is draw(true) and resets paging -- it must be gone from BOTH.
  fr=$(grep -o "rows.add(activeRows).draw();" /opt/stateless/nginx/www/admin/new_world.php \
       /opt/stateless/nginx/www/admin/edit_world.php 2>/dev/null | wc -l)
  fs=$(grep -o "rows.add(allRows).draw();" /opt/stateless/nginx/www/admin/new_world.php \
       /opt/stateless/nginx/www/admin/edit_world.php 2>/dev/null | wc -l)
  ft=$(grep -c "mod-checkbox\[type=.checkbox.\]" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "2.43 picker redrawInPlace new=$fp edit=$fq (want 1/1)  bare draw() left=$fr/$fs (want 0/0)"
  echo "2.43 picker checkbox css rules=$ft (want >0)"

  # duplicate-plugin save guard: one selection row per (owner, name)
  fu=$(grep -c "One selection per PLUGIN" /opt/stateless/nginx/www/includes/modcatalog.php)
  fv=$(grep -c "was not added" /opt/stateless/nginx/www/includes/modcatalog.php)
  # Ranking must match install_rows(), so the warning names the copy that actually installs.
  fw=$(grep -c "version_compare" /opt/stateless/nginx/www/includes/modcatalog.php)
  # NEGATIVE: a case-insensitive key would merge the 22 real owner/name pairs that differ
  # only in capitalisation, silently dropping a mod the operator legitimately chose.
  fx=$(grep -c "strtolower" /opt/stateless/nginx/www/includes/modcatalog.php)
  echo "2.43 dup-plugin save guard=$fu msg=$fv rank=$fw (want >0)  strtolower=$fx (want 0)"

  # ---- 2.44 ----
  # unzip exit 1 is a SUCCESS code. NEGATIVE markers: the old fatal tests must be gone, or a
  # backslash-packed mod still freezes the world.
  ga=$(grep -c "unzipResult -gt 1" /opt/stateless/engine/includes/0-functions.sh)
  gb=$(grep -c "unzipResult -ne 0" /opt/stateless/engine/includes/0-functions.sh)
  gc=$(grep -c "RESULT -le 1" /opt/stateless/engine/includes/0-functions.sh)
  # Anchored to "if", and the dollar is a wildcard dot: a bare RESULT = 0 also matches the
  # SteamCMD retry loop (while [ $RESULT = 0 ]) at the top of this file, which is unrelated
  # and correct -- that made this marker fail on a perfectly good image. A literal dollar
  # would also be expanded by the inner sh, which has no RESULT set.
  gd=$(grep -cE "if \[ .RESULT = 0 \]" /opt/stateless/engine/includes/0-functions.sh)
  # the loader is not a mod
  ge=$(grep -c "function loaderExclusionSql" /opt/stateless/nginx/www/includes/modcatalog.php)
  gf=$(grep -c "def is_loader" /opt/stateless/engine/tools/worldMods.py)
  gg=$(ls /opt/stateless/engine/dbUpdates/dbUpdate_2.44.sh 2>/dev/null | wc -l)
  # generateModViewerJson must take its world as an argument, not a leaked global
  gh=$(grep -c "refusing to guess" /opt/stateless/engine/includes/0-functions.sh)
  # printenv filtered to valid shell identifiers
  gi=$(grep -c "A-Za-z_" /opt/stateless/engine/phvalheim)
  echo "2.44 unzip guard fixed=$ga (want 1)  old fatal test gone=$gb (want 0)"
  echo "2.44 bepinex guard fixed=$gc (want 1)  old test gone=$gd (want 0)"
  echo "2.44 loader excl php=$ge py=$gf migration=$gg (want 1/1/1)"
  echo "2.44 viewer arg guard=$gh (want 1)  printenv filter=$gi (want >0)"
  echo "2.43 log api=$ey lib=$ez pane=$fa css=$fb follows-new-run=$fc (want >0 each)"

  # ---- 2.45: the provider-agnostic AI Helper (issue #83) -------------------------
  #
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  #
  # The headline markers are NEGATIVE. 2.44 held three hardcoded model tables and a
  # validator that silently rewrote an unrecognised model; an image that still carried
  # them would pass any count of the new files alone.
  ha=$(ls /opt/stateless/nginx/www/includes/aiproviders.php /opt/stateless/nginx/www/includes/aicontext.php /opt/stateless/nginx/www/includes/aidiagnose.php /opt/stateless/nginx/www/admin/aiStream.php 2>/dev/null | wc -l)
  # Existence is NOT enough. The first 2.45 RC shipped this file mode 660; dbUpdater.sh
  # ran it as a bare path, got exit 126, logged nothing because it matches neither of its
  # two branches, and the tables were silently never created. Test that it is EXECUTABLE.
  hb=$(test -x /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh && echo 1 || echo 0)
  # And that dbUpdater can no longer swallow a non-0/1 exit code from any migration.
  hv=$(grep -c "could not be run" /opt/stateless/engine/tools/dbUpdater.sh)
  hw=$(grep -c "bash \"\$dbUpdateScript\"" /opt/stateless/engine/tools/dbUpdater.sh)
  # The 2.44 dispatcher and its model tables must be GONE from adminAPI.php.
  # Match the DEFINITION. The 2.45 header comment in adminAPI.php names both of these dead
  # functions deliberately, so a bare string count says they are still there when they are not.
  hc=$(grep -c "function aiHelperDispatch" /opt/stateless/nginx/www/admin/adminAPI.php)
  hd=$(grep -c "allowedModels" /opt/stateless/nginx/www/admin/adminAPI.php)
  he=$(grep -c "function getOllamaModels" /opt/stateless/nginx/www/admin/adminAPI.php)
  # No model identifier may appear ANYWHERE in the AI sources, comments included. The
  # shipped image has no PHP tokenizer handy, so this is the blunt version of the guard
  # in dev_tools/test-ai-helper.sh -- which is why the comments in those files are
  # written to discuss the bug without ever naming a model.
  hf=$(cat /opt/stateless/nginx/www/includes/aiproviders.php /opt/stateless/nginx/www/includes/aicontext.php /opt/stateless/nginx/www/includes/aidiagnose.php /opt/stateless/nginx/www/admin/aiStream.php | grep -vE "^[[:space:]]*(\*|//|#)" | grep -cEi "gpt-[0-9o]|claude-(opus|sonnet|haiku)|gemini-[0-9]|llama-?[0-9]")
  # Live discovery per kind: the four endpoints must all be reachable in the code.
  # /api/tags is the NATIVE Ollama discovery endpoint. The dedicated kind is gone, so this
  # must now be ABSENT -- a leftover would mean the native adapter came back.
  hg=$(grep -c "api/tags" /opt/stateless/nginx/www/includes/aiproviders.php)
  hh=$(grep -c "v1beta/models" /opt/stateless/nginx/www/includes/aiproviders.php)
  hi=$(grep -c "generateContent" /opt/stateless/nginx/www/includes/aiproviders.php)
  # adminAPI must actually pull the new libraries in, or every AI action fatals.
  # Anchor on require_once: the header comment cites both paths in prose as well.
  hj=$(grep -c "require_once .*includes/aiproviders.php" /opt/stateless/nginx/www/admin/adminAPI.php)
  hk=$(grep -c "require_once .*includes/aicontext.php" /opt/stateless/nginx/www/admin/adminAPI.php)
  # The legacy settings columns must have no live readers left. A migration that changes
  # no read sites is how the 2.43 world-card mod counts broke: the columns still hold
  # plausible values, so a leftover reader returns a believable wrong answer.
  hl=$(grep -c "openaiApiKey" /opt/stateless/engine/tools/pushAnalytics.sh)
  hm=$(grep -c "ai_providers" /opt/stateless/engine/tools/pushAnalytics.sh)
  hn=$(grep -c "setup-openaiApiKey" /opt/stateless/nginx/www/admin/setup.php)
  # config_env_puller must no longer BUILD the aiKeys array. Counting the string alone
  # would pass on the comment that explains why it is gone, so match the assignment.
  ho=$(grep -c "aiKeys = \[" /opt/stateless/nginx/www/includes/config_env_puller.php)
  # The UI half: panel, wizard and diagnostics styling all have to ship together. The
  # markup alone renders an unstyled panel, which reads as nothing having been done.
  hp=$(grep -c "aiStream.php" /opt/stateless/nginx/www/admin/index.php)
  hq=$(grep -c "aiWizardOverlay" /opt/stateless/nginx/www/admin/index.php)
  hr=$(grep -c "ai-diag-evidence" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  hs=$(grep -c "ai-wiz-step" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # The wizard opens from Server Settings, so it must stack above it. At the base
  # z-index it renders behind its own dim layer and cannot be dismissed.
  ht=$(grep -c "aiWizardOverlay\" style=\"z-index:1060" /opt/stateless/nginx/www/admin/index.php)
  hu=$(grep -c "2.45" /opt/stateless/nginx/www/includes/whatsnew.php)
  # The wizard must ask for a model BEFORE it tests one, and nothing may select a model
  # out of the discovered list. Test-before-Model forces the round trip to invent a probe
  # target, and the only thing it can invent is models[0] -- which on a live Gemini account
  # is a preview tier that refuses systemInstruction, failing a good key over a model the
  # operator never chose. Both halves ship or neither does.
  #
  # NOTE: every quote below is written as a dot. This whole verify payload is carried
  # The old NO APOSTROPHES rule no longer applies here -- quoted heredoc, run from a file.
  # (The dots standing in for quotes below are left as they were: `.` matches the quote fine,
  # and rewriting working patterns buys nothing.)
  hx=$(grep -c "Credentials., .Model., .Limits., .Test." /opt/stateless/nginx/www/admin/index.php)
  hy=$(grep -vE "^[[:space:]]*(\*|//|#)" /opt/stateless/nginx/www/includes/aiproviders.php | grep -cE "models.{0,3}\[0\]")
  hz=$(grep -c "case .discoverAiModels." /opt/stateless/nginx/www/admin/adminAPI.php)
  # And the helper must leave a trace on disk when it fails. Anchor on the definition.
  ia=$(grep -c "function aiLog" /opt/stateless/nginx/www/includes/aiproviders.php)
  # A stopped world is not a broken one: the scan must consult world status, and the
  # persona must say so. Without both, eleven deliberately-stopped test worlds read as an
  # outage. Quotes as dots -- see the note above.
  # 2.46 re-anchored this. It read "running = aiTruthy", which pinned the marker to the
  # BUG -- aiTruthy on the status column, which is Down even for a running world. The
  # intent was always "the scan consults whether the world is running", so it now anchors
  # on the predicate that actually answers that.
  ib=$(grep -c "running = aiWorldIsRunning" /opt/stateless/nginx/www/includes/aidiagnose.php)
  ic=$(grep -c "running && count(.starts)" /opt/stateless/nginx/www/includes/aidiagnose.php)
  id=$(grep -c "A STOPPED WORLD IS NOT A BROKEN WORLD" /opt/stateless/nginx/www/includes/aicontext.php)
  ie=$(grep -c "LIVE STATE" /opt/stateless/nginx/www/includes/aicontext.php)
  # And the tool trace must stack, not collapse into a one-character ribbon.
  # Scoped to the .ai-trace-row rule ONLY. Counting break-all across the whole stylesheet
  # caught six unrelated rules and failed a clean build -- the marker was wrong, not the code.
  if_=$(grep -c "flex-direction: column" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # Match the DECLARATION, not the word. The rule carries a comment explaining why break-all
  # was wrong, and a bare "break-all" search counted that comment -- prose failing a clean
  # build for the second time today.
  ig=$(awk "/^\.ai-trace-row/,/^}/" /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -c "word-break: break-all")
  # Hugin. The mascot is the progress indicator, so the SVG, the states and the working
  # strip all have to ship together -- any one missing leaves a blinking caret and a
  # 17-second silence, which is the thing being fixed.
  # Newer OpenAI models reject max_tokens; the adapter must be able to ask the other way.
  is=$(grep -c "max_completion_tokens" /opt/stateless/nginx/www/includes/aiproviders.php)
  # A no-argument tool call must replay as {} -- json_encode of an empty PHP array is "[]",
  # a JSON list, and a strict gateway rejects it. All three adapters need the object cast.
  jp=$(grep -c "json_encode((object).c..arguments..)" /opt/stateless/nginx/www/includes/aiproviders.php)
  jq=$(grep -cE "input. => .object..c..arguments" /opt/stateless/nginx/www/includes/aiproviders.php)
  jr=$(grep -cE "args. => .object..c..arguments" /opt/stateless/nginx/www/includes/aiproviders.php)
  # Capability negotiation: the loop plus both known quirks must ship together.
  # jb was assigned here and then never printed and never gated -- a probe that ran on every
  # build and could not fail. Its siblings ja and jc were both in the chain, so it was simply
  # dropped from it. Wired up below at its real value.
  ja=$(grep -c "reasoning_effort" /opt/stateless/nginx/www/includes/aiproviders.php)
  jb=$(grep -c "function (\$res) {" /opt/stateless/nginx/www/includes/aiproviders.php)
  jc=$(grep -c "try <= count(\$quirks)" /opt/stateless/nginx/www/includes/aiproviders.php)
  # A streamed error body must be captured, or every streaming failure is a bare status code
  # and neither adapter retry can ever fire. Anchor on the buffer, not the prose.
  it=$(grep -c "errBody .= .chunk" /opt/stateless/nginx/www/includes/aiproviders.php)
  iu=$(grep -c "onChunk ? .errBody" /opt/stateless/nginx/www/includes/aiproviders.php)
  # Searchable model picker: 130 models do not fit a native select.
  iv=$(grep -c "aiModelPickRender" /opt/stateless/nginx/www/admin/index.php)
  # Switching provider type must re-apply the new type defaults, not keep the first pick.
  jd=$(grep -c "next === w.kind" /opt/stateless/nginx/www/admin/index.php)
  je=$(grep -c "w.label    === prev.label" /opt/stateless/nginx/www/admin/index.php)
  # Presets for the openai_compatible catch-all (vLLM, LM Studio, Ollama /v1 ...).
  jf=$(grep -c "ai-wiz-preset" /opt/stateless/nginx/www/admin/index.php)
  jg=$(grep -c "presets" /opt/stateless/nginx/www/includes/aiproviders.php)
  # The dedicated ollama kind must be GONE (it is a preset now), the native adapter with
  # it, and dbUpdate_2.45.sh must carry the one-shot conversion for rows that already
  # exist. All three ship together or an upgraded install keeps a provider nothing can
  # dispatch -- the 2.43 world-card regression in a new costume.
  jh=$(grep -c "ollama. => \[" /opt/stateless/nginx/www/includes/aiproviders.php)
  ji=$(grep -c "function aiChatOllama" /opt/stateless/nginx/www/includes/aiproviders.php)
  jj=$(grep -c "kind = .ollama." /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  jk=$(grep -c "addProvider openai_compatible .Ollama." /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  # A silent rewrite of a URL the operator typed is how "why is this pointing there" starts
  # weeks later, so the conversion raises a one-shot notice. Flag, reader, modal and the
  # dismiss endpoint all ship together or the dialog is unclosable / never appears.
  jl=$(grep -c "aiOllamaNotice" /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  jm=$(grep -c "aiOllamaNotice" /opt/stateless/nginx/www/includes/config_env_puller.php)
  jn=$(grep -c "aiOllamaNoticeOverlay" /opt/stateless/nginx/www/admin/index.php)
  jo=$(grep -c "function dismissAiOllamaNoticeJson" /opt/stateless/nginx/www/admin/adminAPI.php)
  # Starred models pin to the top. The star must also stop its click bubbling to the row,
  # or pinning a model silently selects it and closes the popup.
  ix=$(grep -c "function aiFavToggle" /opt/stateless/nginx/www/admin/index.php)
  iy=$(grep -c "ai-modelpick-star" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  iz=$(grep -c "e.stopPropagation" /opt/stateless/nginx/www/admin/index.php)
  iw=$(grep -c "ai-modelpick-row" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  ih=$(grep -c "function aiHuginNode" /opt/stateless/nginx/www/admin/index.php)
  # One drawing only: the helper that renders it, and no JS re-description of the paths.
  ip=$(grep -c "function huginSvg" /opt/stateless/nginx/www/includes/hugin.php)
  iq=$(grep -c "Ask Hugin" /opt/stateless/nginx/www/admin/index.php)
  ir=$(grep -c "hg-glint" /opt/stateless/nginx/www/admin/index.php)
  ii=$(grep -c "ai-working" /opt/stateless/nginx/www/admin/index.php)
  ij=$(grep -c "AI_TOOL_PHRASE" /opt/stateless/nginx/www/admin/index.php)
  ik=$(grep -c "ai-panel-hugin" /opt/stateless/nginx/www/admin/index.php)
  il=$(grep -cE "^\.ai-hugin" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  im=$(grep -c "hgFlap" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # Reduced motion must be honoured, and the timer must be cleared on every exit path.
  in_=$(grep -c "prefers-reduced-motion" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  io=$(grep -c "clearInterval(timer)" /opt/stateless/nginx/www/admin/index.php)
  echo "2.45 tool args as objects: openai=$jp anthropic=$jq gemini=$jr (want 1 each)"

  # Hugin acts. The action layer, its schema, the confirm card and the telemetry all have to
  # be present TOGETHER -- any one of them missing produces a half-working assistant that
  # still looks fine until an operator tries to change something.
  ka=$(grep -c "..tier.. *=>" /opt/stateless/nginx/www/includes/aiactions.php)
  kb=$(grep -c "ai_proposals" /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  kc=$(grep -c "ai_usage" /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  kd=$(grep -c "tool_capability" /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  # The card, its styling, and the endpoint that applies it.
  ke=$(grep -c "aiRenderProposals" /opt/stateless/nginx/www/admin/index.php)
  kf=$(grep -c "ai-proposal-apply" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  kg=$(grep -c "applyAiProposal" /opt/stateless/nginx/www/admin/adminAPI.php)
  # A NEGATIVE: the token must never be handed to the model. If this is not zero, a
  # confirmation token can end up quoted into the chat transcript.
  kh=$(grep -c "token. => .token" /opt/stateless/nginx/www/includes/aiactions.php)
  # Degradation, playbooks, and the UTF-8 carry that stops streamed text vanishing.
  ki=$(grep -c "no_tools" /opt/stateless/nginx/www/includes/aiproviders.php)
  kj=$(grep -c "aiDegradedNotice" /opt/stateless/nginx/www/admin/index.php)
  kk=$(grep -c "OPERATING PROCEDURES" /opt/stateless/nginx/www/includes/aicontext.php)
  kl=$(grep -c "aiUtf8Carry" /opt/stateless/nginx/www/admin/aiStream.php)
  # Telemetry, and the capability card that is generated rather than written down.
  km=$(grep -c "ai_tools_used" /opt/stateless/engine/tools/pushAnalytics.sh)
  kn=$(grep -c "ai_capability" /opt/stateless/engine/tools/pushAnalytics.sh)
  ko=$(grep -c "aiCapabilityCard" /opt/stateless/nginx/www/includes/aiactions.php)
  kp=$(grep -c "aiShowCapabilities" /opt/stateless/nginx/www/admin/index.php)
  echo "actions=$ka (want 12)  schema: proposals=$kb usage=$kc capability=$kd"
  echo "card: render=$ke css=$kf endpoint=$kg  token-leaked-to-model=$kh (want 0)"
  echo "degrade: no_tools=$ki notice=$kj playbooks=$kk utf8carry=$kl"
  echo "telemetry: tools_used=$km capability=$kn  capcard: php=$ko js=$kp"

  # The meet-Hugin one-shot. All four pieces or none: the column, the variable that reads
  # it, the markup, and the endpoint that clears it. A missing config_env_puller line leaves
  # the variable UNDEFINED, and PHP compares null == 0 as true -- so the dialog would greet
  # the operator on every single page load forever.
  kq=$(grep -c "huginNoticeShown" /opt/stateless/engine/dbUpdates/dbUpdate_2.45.sh)
  kr=$(grep -c "huginNoticeShown" /opt/stateless/nginx/www/includes/config_env_puller.php)
  ks=$(grep -c "huginNoticeOverlay" /opt/stateless/nginx/www/admin/index.php)
  kt=$(grep -c "dismissHuginNotice" /opt/stateless/nginx/www/admin/adminAPI.php)
  # The null-safe read, and the raven sized for the dialog rather than the 34px default.
  ku=$(grep -c "huginNoticeShown ?? 1" /opt/stateless/nginx/www/admin/index.php)
  kv=$(grep -c "ai-hugin.hugin-hello" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "meet-hugin: column=$kq var=$kr markup=$ks endpoint=$kt nullsafe=$ku css=$kv"

  # The crossplay log line must LEAD with the outcome. It previously opened "has crossplay
  # set but is MODDED", which is what a reader scanning a modded world log took away --
  # reported as "the world log says crossplay is enabled".
  #
  # RE-POINTED in 2.53. This counted "crossplay is OFF", the modded branch that said the flag
  # had been refused -- and 2.53 deletes that branch, because a modded world now gets
  # -crossplay. The PRINCIPLE is what this marker is for, and it survives: both remaining
  # messages still lead with the effective setting rather than the stored one. So count those
  # instead, 2 of them, one per branch. Re-pointing rather than deleting, because the reported
  # bug this came from was about wording and the wording is still a thing that can regress.
  # ky below is untouched and still reads 1: whatsnew entries are historical and 2.46 keeps its.
  kw=$(grep -c "crossplay is ON" /opt/stateless/games/valheim/scripts/startWorld.sh)
  # ...and the operator has to be TOLD, or the fix is invisible to the person who reported it.
  ky=$(grep -c "crossplay is OFF" /opt/stateless/nginx/www/includes/whatsnew.php)
  # Anchored on echo, NOT the bare phrase: the comment above the fix QUOTES the old wording
  # to explain why it changed, so a bare count is 1 on correct source. This script has been
  # tripped by markers counting their own prose before.
  kx=$(grep -c "echo.*has crossplay set" /opt/stateless/games/valheim/scripts/startWorld.sh)
  echo "crossplay line: leads-with-outcome=$kw (want 2, re-pointed in 2.53)  old-misleading-wording=$kx (want 0)  whatsnew=$ky (want 1)"

  # ---- 2.45: what Hugin is told about passwords ----------------------------------
  # STILL no apostrophes below, comments included -- one ends the sh -c block early and
  # every check after it is silently skipped.
  #
  # The NEGATIVE is the one that matters. password_public is a TINYINT display flag, and
  # redacting it as a credential reported set--redacted for BOTH 0 and 1: the boolean was
  # destroyed and a second password invented, which a model then described to an operator
  # as a password for the public view. No such password exists. Counting only the new keys
  # would pass on an image that still carried the old redaction loop alongside them.
  # The dots in the pattern match the quotes -- a literal one would close this block.
  la=$(grep -cE "foreach \(\[.password., .password_public.\] as" /opt/stateless/nginx/www/includes/aicontext.php)
  lb=$(grep -c "function aiWorldHasPassword" /opt/stateless/nginx/www/includes/aicontext.php)
  lc=$(grep -c "has_password" /opt/stateless/nginx/www/includes/aicontext.php)
  # A password is applied to VANILLA worlds only, so has_password alone still misleads.
  ld=$(grep -c "password_in_effect" /opt/stateless/nginx/www/includes/aicontext.php)
  le=$(grep -c "show_password_on_public_card" /opt/stateless/nginx/www/includes/aicontext.php)
  # The vanilla/modded password rule lived ONLY in OPERATING PROCEDURES, which is omitted
  # for a model that cannot act -- so a read-only Hugin was never told it. It is a fact
  # about this server, so it has to sit in DOMAIN FACTS where every Hugin sees it.
  lf=$(grep -c "A PASSWORD ONLY APPLIES TO A VANILLA WORLD" /opt/stateless/nginx/www/includes/aicontext.php)
  echo "2.45 hugin passwords: stale redaction loop=$la (want 0)  helper=$lb (want 1)"
  echo "2.45 hugin passwords: has_password=$lc (want 3)  in_effect=$ld (want 3)  display flag=$le (want 2)  domain fact=$lf (want 1)"

  # ---- 2.46: the Hugin panel against a small model --------------------------------
  # STILL no apostrophes below, comments included -- one closes the sh -c block early and
  # every later check is silently skipped.
  #
  # The working strip is pinned with position:sticky. Anchored on the comment that explains
  # WHY rather than on "position: sticky", which appears elsewhere in this stylesheet.
  ma=$(grep -c "PINNED TO THE BOTTOM" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # The footer had no rule at all, which is the whole bug. Paired with a NEGATIVE: the
  # inline flex that used to stand in for it must be gone, or it wins on specificity.
  mb=$(grep -c "^\.mods-modal-footer" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  mc=$(grep -c "mods-modal-footer. style=" /opt/stateless/nginx/www/admin/index.php)
  # Table rendering needs BOTH the parser and the styles. The markup alone renders an
  # unstyled borderless table, which reads barely better than the literal pipes it replaced.
  md=$(grep -c "ai-table" /opt/stateless/nginx/www/admin/index.php)
  me=$(grep -c "ai-table" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  mf=$(grep -c "ai-hr\|ai-quote" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  mg=$(grep -c "ai-h1\|ai-h2" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # Narration: the client drops prose that preceded a tool call, the prompt asks for none,
  # and the server strips what is left. The NEGATIVE is the one that matters -- the old
  # take-it-only-if-longer guard would discard the strip and keep the narration.
  mh=$(grep -c "TEXT BEFORE A TOOL CALL IS NOT THE ANSWER" /opt/stateless/nginx/www/admin/index.php)
  mi=$(grep -c "ev.content.length . acc.length" /opt/stateless/nginx/www/admin/index.php)
  mj=$(grep -c "function aiStripNarration" /opt/stateless/nginx/www/includes/aicontext.php)
  mk=$(grep -c "aiStripNarration(" /opt/stateless/nginx/www/includes/aicontext.php)
  ml=$(grep -c "DO NOT NARRATE YOUR OWN PROCESS" /opt/stateless/nginx/www/includes/aicontext.php)
  # Default provider: its own one-field endpoint, reachable from the settings list.
  mm=$(grep -c "function aiProviderSetDefault" /opt/stateless/nginx/www/includes/aiproviders.php)
  mn=$(grep -c "setDefaultAiProvider" /opt/stateless/nginx/www/admin/adminAPI.php)
  mo=$(grep -c "data-default" /opt/stateless/nginx/www/admin/index.php)
  mp=$(grep -c "2.46. => \[" /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.46 strip pinned=$ma (want 1)  footer rule=$mb (want 1)  stale inline footer=$mc (want 0)"
  echo "2.46 tables: parser=$md (want 1)  css=$me (want 5)  hr/quote css=$mf (want 2)  heading levels=$mg (want 2)"
  echo "2.46 narration: client drop=$mh (want 1)  stale length guard=$mi (want 0)  fn=$mj (want 1)  calls=$mk (want 2)  prompt rule=$ml (want 1)"
  echo "2.46 default provider: fn=$mm (want 1)  endpoint=$mn (want 1)  button=$mo (want 3)  whatsnew=$mp (want 1)"

  # Running-ness comes from `mode`, never `status`. On the real box `status` is the string
  # Down for EVERY world, running ones included, so the old check was permanently false:
  # Hugin was told 0 running, stop_world refused everything as already stopped, and
  # diagnostics treated a live world log as history.
  #
  # The NEGATIVES are the ones that matter. Counting the new helper would pass on a file
  # that still had the status reads alongside it. The dots stand in for the quotes -- a
  # literal one would close this sh -c block. The prose in the aicontext header says
  # aiTruthy($row, ...) deliberately, so it does not match these $w/$r/$p forms.
  na=$(grep -c "function aiWorldIsRunning" /opt/stateless/nginx/www/includes/aicontext.php)
  nb=$(grep -c "function aiWorldStateText" /opt/stateless/nginx/www/includes/aicontext.php)
  nc=$(grep -c "aiWorldIsRunning(" /opt/stateless/nginx/www/includes/aicontext.php)
  nd=$(grep -c "aiWorldIsRunning(" /opt/stateless/nginx/www/includes/aiactions.php)
  ne=$(grep -c "aiWorldIsRunning(" /opt/stateless/nginx/www/includes/aidiagnose.php)
  nf=$(grep -hc "aiTruthy(.w, .status.)" /opt/stateless/nginx/www/includes/aicontext.php /opt/stateless/nginx/www/includes/aiactions.php /opt/stateless/nginx/www/includes/aidiagnose.php | paste -sd+ | bc)
  ng=$(grep -hc "aiTruthy(.r, .status.)" /opt/stateless/nginx/www/includes/aicontext.php /opt/stateless/nginx/www/includes/aiactions.php /opt/stateless/nginx/www/includes/aidiagnose.php | paste -sd+ | bc)
  nh=$(grep -hc "aiTruthy(.p\[.row.\]" /opt/stateless/nginx/www/includes/aicontext.php /opt/stateless/nginx/www/includes/aiactions.php /opt/stateless/nginx/www/includes/aidiagnose.php | paste -sd+ | bc)
  ni=$(grep -c "aiWorldStateText(" /opt/stateless/nginx/www/includes/aicontext.php)
  # 2.47 -- player counts, automatic updates, and installed-version tracking. This block was
  # missing entirely until now: the first 2.47 release candidates verified only against 2.40
  # to 2.46 markers, so nothing in the whole feature was ever checked inside the image.
  #
  # The three engine tools have to BE there and be executable. A missing cron tool is silent:
  # the columns simply never move and every world reads waiting for data forever.
  oa=$(ls /opt/stateless/engine/tools/playerMonitor /opt/stateless/engine/tools/updateChecker.py /opt/stateless/engine/tools/updateApplier 2>/dev/null | grep -c .)
  ob=$(find /opt/stateless/engine/tools -name "playerMonitor" -perm -u+x | grep -c .)
  oc=$(find /opt/stateless/engine/tools -name "updateApplier" -perm -u+x | grep -c .)
  # /etc/cron.d, NOT /opt/stateless/cron.d -- the Dockerfile COPYs container/cron.d/* to
  # /etc/cron.d/ and there is no cron.d under /opt/stateless at all. The first version of this
  # check looked in the stateless tree, found nothing, and reported the three cron entries
  # missing from an image that had all three.
  od=$(ls /etc/cron.d/ 2>/dev/null | grep -c "playerMonitor\|updateChecker\|updateApplier")
  # steamcmd needs an explicit HOME. It runs as the phvalheim user, whose inherited home is
  # not writable, and without this it dies before printing anything -- which rendered as a
  # green up to date over a world thousands of builds behind.
  oe=$(grep -c "STEAM_HOME" /opt/stateless/engine/tools/updateChecker.py)
  # Player detection splits by crossplay. The non-crossplay heartbeat reads 0 while someone is
  # connected to a crossplay world, so using it everywhere reports every crossplay world empty.
  # 2.58: the log parser these two guarded is GONE -- the Companion reports the count -- so they
  # now assert its absence: no PlayFab-line grep, no socket squeeze. Anchored on code, not on
  # the header comment that still describes what used to be here.
  of=$(grep -cF 'grep -ha "now [0-9]' /opt/stateless/engine/tools/playerMonitor)
  # Closing socket is logged TWICE per departure, the copies differing only in the run of
  # spaces after the timestamp. Squeezing before the dedupe is the whole fix.
  og=$(grep -c "tr -s" /opt/stateless/engine/tools/playerMonitor)
  echo "2.47 tools: present=$oa (want 3)  exec pm=$ob applier=$oc (want 1/1)  cron=$od (want 3)"
  echo "2.47 checker steam home=$oe (want >0)  log-parser crossplay split=$of (want 0, retired 2.58)  socket squeeze=$og (want 0, retired 2.58)"
  # Installed-version tracking. The NEGATIVE is the important one: updateChecker must not read
  # worlds.modsViewer at all. That column is a display cache whose versions come from the live
  # catalogue, so comparing it against the catalogue compares a number with itself and can only
  # ever answer up to date. An image with both the new query and the old read would pass a
  # positive-only check.
  #
  # Count a READ, not a mention: the docstring names modsViewer twice explaining why it is
  # not read, and a bare word count would fail on the correct image. A SELECT is the thing
  # that would actually reintroduce the bug.
  oh=$(grep -c "installed_version_id" /opt/stateless/engine/tools/updateChecker.py)
  oi=$(grep -c "SELECT.*modsViewer" /opt/stateless/engine/tools/updateChecker.py)
  oj=$(grep -c "def record_installed" /opt/stateless/engine/tools/worldMods.py)
  # Anchored on the trailing-comma strip, which only the real invocation has -- the word
  # record-installed also appears in the comment four lines above it.
  ok=$(grep -c "modsInstalledIds%," /opt/stateless/engine/includes/0-functions.sh)
  # 2.47 ADDED a fourth worldMods call site, so 2.47 is where the total is asserted. The 2.43
  # block counts its own three by mode and is deliberately blind to this one. Splitting them
  # means a dropped --record-installed fails HERE, naming the release that owns it, instead of
  # showing up as a 2.43 line that is off by one for no stated reason.
  ow=$(grep -c "worldMods.py --world" /opt/stateless/engine/includes/0-functions.sh)
  ox=$(grep -cE "worldMods.py --world .+\\\\$" /opt/stateless/engine/includes/0-functions.sh)
  ol=$(grep -c "installed_version_id" /opt/stateless/engine/dbUpdates/dbUpdate_2.47.sh)
  om=$(grep -c "installed_at" /opt/stateless/engine/dbUpdates/dbUpdate_2.47.sh)
  # The plan TSV must carry mod_id, or the installer has nothing to report back with.
  on_=$(grep -c "str(r\[.mod_id.\])" /opt/stateless/engine/tools/worldMods.py)
  oo=$(grep -c "modId" /opt/stateless/engine/includes/0-functions.sh)
  echo "2.47 installed versions: checker reads=$oh (want >0)  checker reads modsViewer=$oi (want 0)"
  echo "2.47 recorder: fn=$oj (want 1)  installer calls=$ok (want 1)  migration cols=$ol/$om (want >0 each)"
  echo "2.47 worldMods call sites: total=$ow (want 4)  the new line-continued one=$ox (want 1)"
  echo "2.47 plan carries mod_id: tsv=$on_ (want 1)  bash reads it=$oo (want >0)"
  # The Updates tab. ONE Mods row, not two -- a leftover unconditional block drew a second one
  # in red could-not-check styling, and on a never-checked world a green up to date sat one
  # line under the muted waiting for data. Two contradictory answers to the same question.
  op=$(grep -c "rows.push(\[.Mods." /opt/stateless/nginx/www/admin/index.php)
  oq=$(grep -c "neverChecked" /opt/stateless/nginx/www/admin/index.php)
  # Rebuild Mods is bound in JS, NOT interpolated into an onclick. escapeHtmlBasic turns an
  # apostrophe into an entity, the parser turns it back before JS sees it, and a world named
  # with one would render a button that throws. So: the data attribute must be there and
  # rebuildWorldMods must never appear inside an onclick. 2 = the markup and the querySelector
  # that binds to it; either one missing is a button that does nothing.
  or_=$(grep -c "data-rebuild-mods" /opt/stateless/nginx/www/admin/index.php)
  os=$(grep -c "function rebuildWorldMods" /opt/stateless/nginx/www/admin/index.php)
  ot=$(grep -c "onclick=.rebuildWorldMods" /opt/stateless/nginx/www/admin/index.php)
  # Progress phases and the Active Worlds pill.
  ou=$(grep -c "UPDATE_PHASES" /opt/stateless/nginx/www/admin/index.php)
  ov=$(grep -c "update_phase" /opt/stateless/engine/tools/updateApplier)
  echo "2.47 updates tab: Mods rows=$op (want 1)  never-checked gate=$oq (want >0)"
  echo "2.47 rebuild btn: attr=$or_ (want 2)  handler=$os (want 1)  inline onclick=$ot (want 0)"
  echo "2.47 phases: ui=$ou (want >0)  applier writes=$ov (want >0)"
  # The always-available release-notes button. The NEGATIVE is the one that matters: the modal
  # must be gated on whatsNew (there are notes) and NOT on whatsNewAuto (there are UNSEEN
  # notes). Gating on the latter is the bug -- the dialog was only built when something was
  # unseen, so after clicking Got it there was no way to re-read the running version notes,
  # and a header button would have opened nothing.
  oy=$(grep -c "whatsNew = !empty(.whatsNewAuto)" /opt/stateless/nginx/www/admin/index.php)
  oz=$(grep -c "whatsNewSince(.., .phvalheimVersion)" /opt/stateless/nginx/www/admin/index.php)
  pa=$(grep -c "id=.whatsNewBtn." /opt/stateless/nginx/www/admin/index.php)
  pb=$(grep -c "function openWhatsNew" /opt/stateless/nginx/www/admin/index.php)
  pc=$(grep -c "window.whatsNewPending" /opt/stateless/nginx/www/admin/index.php)
  pd=$(grep -c "whatsnew-btn" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # The old single-purpose dismiss handler is gone; closeWhatsNew replaced it.
  pe=$(grep -c "onclick=.dismissWhatsNew()." /opt/stateless/nginx/www/admin/index.php)
  echo "2.47 whatsnew btn: fallback=$oy/$oz (want 1/1)  button=$pa (want 1)  opener=$pb (want 1)"
  echo "2.47 whatsnew btn: pending flag=$pc (want >0)  css=$pd (want >0)  stale dismiss onclick=$pe (want 0)"
  # The transitional status pills. 2.47 dropped @keyframes auProgress into the MIDDLE of
  # their selector list, which makes the parser discard the whole rule -- Updating, Starting,
  # Stopping, Creating and Deleting all went flat grey, silently, and only .backup survived
  # because it was the last selector and so became its own valid rule.
  #
  # pf asserts the list still runs straight into .backup with no at-rule between. pg asserts
  # auProgress is defined somewhere. Both are needed: moving the keyframes out without
  # rejoining the list would leave the pills grey and still pass pg.
  # Asserts .backup is still INSIDE the transitional rule block, rather than that it is the
  # line immediately after .deleting,. The original pinned that adjacency, so 2.55 adding
  # .repackage/.repackaging to the same group -- which is exactly what a new busy mode is
  # supposed to do -- turned `.status-badge.backup {` into `.status-badge.backup,` and failed a
  # correct change. What this marker is for is "a busy mode still gets the pulse rule", and the
  # range match says that directly. Verified to discriminate: blanking the .backup selector
  # takes it to 0.
  pf=$(awk '/^\.status-badge\.start,/,/animation: status-pulse/' /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -c "status-badge.backup")
  # The DEFINITION, with its brace -- the comment warning about this bug names auProgress too,
  # so a bare word count is 2 on the correct file.
  pg=$(grep -c "@keyframes auProgress {" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "2.47 status pills: transitional list intact=$pf (want 1)  auProgress defined=$pg (want 1)"
  # The auto-update stop path. updateApplier runs from cron as the phvalheim user, which
  # cannot reach supervisor at all -- its config is 0660 root:root and its socket 0700
  # root:root. The old bare supervisorctl call discarded that error, so the world was never
  # stopped and steamcmd rewrote the game tree under a live server. The NEGATIVE is the load
  # bearing check: matched on the invocation path, since the comments explaining the fix name
  # supervisorctl several times.
  ph=$(grep -c "/usr/bin/supervisorctl" /opt/stateless/engine/tools/updateApplier)
  pi_=$(grep -c "UPDATE worlds SET mode=.stop. WHERE" /opt/stateless/engine/tools/updateApplier)
  pj=$(grep -c "pgrep -f" /opt/stateless/engine/tools/updateApplier)
  pk=$(grep -c "if ! stopWorldAndWait" /opt/stateless/engine/tools/updateApplier)
  # A skipped backup must not read as a taken one.
  pl=$(grep -c "exit 75" /opt/stateless/engine/tools/worldBackup)
  pm=$(grep -c "backupStatus. -eq 75" /opt/stateless/engine/tools/updateApplier)
  # InstallAndUpdateValheim must not end on a chown, whose status became its return value.
  pn=$(grep -c "if ! chown -R phvalheim:" /opt/stateless/engine/includes/0-functions.sh)
  echo "2.47 autoupdate stop: supervisorctl calls=$ph (want 0)  via mode=$pi_ (want 1)  pgrep=$pj (want 1)  guarded=$pk (want 1)"
  echo "2.47 autoupdate safety: backup skip=$pl/$pm (want 1/1)  chown not the return value=$pn (want 1)"
  # The world has to come back up. The engine update path ends with mode=stopped on purpose,
  # so the applier must start it for EVERY scope -- it used to sit in an else against the
  # mods branch, which meant the default scope stopped a world and never restarted it.
  po=$(grep -c "Start the world again, for EVERY scope" /opt/stateless/engine/tools/updateApplier)
  pp=$(grep -c "if ! waitForEngineUpdate" /opt/stateless/engine/tools/updateApplier)
  echo "2.47 autoupdate restart: start for every scope=$po (want 1)  waits for rebuild=$pp (want 1)"
  # The orphan reaper must not SIGKILL a process supervisor owns. The world program is
  # autorestart=true, so an unexpected SIGKILL is respawned and the next 2s tick kills the new
  # pid -- a loop with no exit, reported from a real server. Ask supervisor first, and only
  # reap when something is actually alive.
  pq=$(grep -c "Stopping it through supervisor" /opt/stateless/engine/phvalheim)
  # THREE sites: the reaper, and the update branch twice (is it running, and did it stop).
  # This said 1 and failed a build on correct code after the update branch grew two more.
  # FOUR as of 2.55: the delete branch, the update branch's pre-flight guard, its post-stop
  # confirmation, and the repackage branch's "what mode do I put this world back into".
  pr=$(grep -c "if worldProcessRunning" /opt/stateless/engine/phvalheim)
  pw=$(grep -c "RUNNING|STARTING|BACKOFF" /opt/stateless/engine/phvalheim)
  # NEGATIVES. Nothing writes worlds.pid, so both guards that read it always answered
  # not-running: one let steamcmd rewrite a live world, the other declared a still-running
  # world stopped. Neither may come back.
  ps_=$(grep -c "ps -p .worldPID" /opt/stateless/engine/phvalheim)
  pt=$(grep -c "SELECT pid FROM worlds" /opt/stateless/engine/phvalheim)
  pu=$(grep -c "^function worldProcessRunning" /opt/stateless/engine/includes/0-functions.sh)
  pv=$(grep -c "worldProcessRunning ..worldName." /opt/stateless/engine/phvalheim)
  # A world converted to vanilla keeps its world_mods rows while the vanilla path skips the
  # whole mod install, so without these every row stays installed_at NULL and the Updates
  # tab waits for data forever -- Rebuild Mods takes the same skip. Reproduced live.
  qc=$(grep -c "IFNULL(vanilla,0) FROM worlds WHERE id=" /opt/stateless/engine/tools/updateChecker.py)
  qd=$(grep -c "IFNULL(vanilla,0) FROM worlds WHERE id=" /opt/stateless/engine/tools/worldMods.py)
  # Counted, not anchored: the call ends in a line continuation, so a $-anchored pattern
  # matched nothing and reported a missing fix that was present.
  qe=$(grep -c -- "--record-installed" /opt/stateless/engine/phvalheim)
  qf=$(grep -c "isVanilla else install_rows" /opt/stateless/engine/tools/worldMods.py)
  # The "Update started..." banner had no path that ever took it down: reported from a real
  # server with the job finished and the banner still up. Setters stamp, the refresh retires
  # a stamped banner once the world is idle, and every error path unstamps so its message
  # survives. The age gate is what keeps it from racing the engine 2s tick.
  qg=$(grep -c "dataset.transientAt = String" /opt/stateless/nginx/www/admin/index.php)
  qh=$(grep -c "delete status.dataset.transientAt" /opt/stateless/nginx/www/admin/index.php)
  qi=$(grep -c "delete actionStatus.dataset.transientAt" /opt/stateless/nginx/www/admin/index.php)
  qj=$(grep -c "transientAt, 10)) > 10000" /opt/stateless/nginx/www/admin/index.php)
  # Two forced syncs of DIFFERENT sources deadlocked on the one global mod_deps table and
  # cost a production server 668 versions of dependency edges. One lock for the whole run,
  # and zero-edge versions rejoin the retry set so a lost rebuild heals itself.
  qk=$(grep -c "def take_global_lock" /opt/stateless/engine/tools/modSync.py)
  ql=$(grep -c "lock = take_global_lock" /opt/stateless/engine/tools/modSync.py)
  qm=$(grep -c "already queued behind it" /opt/stateless/engine/tools/modSync.py)
  qn=$(grep -c "NOT EXISTS (SELECT 1 FROM mod_deps d" /opt/stateless/engine/tools/modSync.py)
  echo "2.47 sync lock: fn=$qk (want 1)  used in main=$ql (want 1)  queue depth 1=$qm (want 1)  orphan retry=$qn (want 1)"
  echo "2.47 update banner: setters stamp=$qg (want 2)  errors unstamp=$qh (want 4)  rule=$qi (want 1)  age gate=$qj (want 1)"
  echo "2.47 vanilla mods: checker guard=$qc (want 1)  recorder guard=$qd (want 1)  empty plan=$qf (want 1)  engine calls it=$qe (want 1)"
  echo "2.47 reaper: asks supervisor=$pq (want 1)  guarded=$pr (want 4)  states=$pw (want 1)"
  # Nothing that sets mode=update stops the world first, so the engine must do it. Refusing
  # instead left mode=update set and the 2s loop reprinted the refusal forever.
  px=$(grep -c "Stopping it for the update" /opt/stateless/engine/phvalheim)
  py=$(grep -c "wasRunning=1" /opt/stateless/engine/phvalheim)
  pz=$(grep -c "wasRunning. = " /opt/stateless/engine/phvalheim)
  qa=$(grep -c "Stop the world before updating" /opt/stateless/engine/phvalheim)
  qb=$(grep -c "would not stop within 180s" /opt/stateless/engine/phvalheim)
  echo "2.47 update stop: stops it=$px (want 1)  remembers=$py (want 1)  restarts=$pz (want 1)  unstoppable=$qb (want 1)"
  echo "2.47 update NEGATIVE: spin-forever refusal=$qa (want 0)"
  echo "2.47 reaper NEGATIVES: dead pid guard=$ps_ (want 0)  reads worlds.pid=$pt (want 0)  helper=$pu (want 1)  call sites=$pv (want 6)"

  # ---- 2.48: restore put the world back where the server reads it (issue #89) ------
  # worldRestore had NO markers at all before this release, so none of this was verified
  # in the image. The headline marker is a NEGATIVE: the old probe was
  #   grep -q "worlds_local/"
  # which matches BOTH archive layouts, so every 2.38+ backup was misread as pre-2.38 and
  # unpacked one world tree too deep, leaving the -savedir empty and Valheim generating a
  # fresh world. Asserting the new anchored probe exists is not enough -- it passes just as
  # well on an image that still has the unanchored one somewhere beside it.
  #
  # No apostrophes and no "$" in these patterns. The whole verify payload is one
  # single-quoted sh -c argument, so a lone apostrophe -- even in a comment like this one --
  # truncates the verify silently; the guard at the top of this script refuses the build for
  # it. And a "$" in a double-quoted grep argument would expand here instead of matching.
  # "." stands in for both.
  ra=$(grep -c "archiveListingIsLegacy" /opt/stateless/engine/tools/worldRestore)
  rb=$(grep -c "grep -q .worlds_local/." /opt/stateless/engine/tools/worldRestore)
  rc_=$(grep -c "worlds_local/|^worlds_local/" /opt/stateless/engine/tools/worldRestore)
  # ra counts the definition plus BOTH call sites -- the plain-tar branch and the zstd
  # eval branch. A fix applied to only one of them still restores .tar.zst backups wrong.
  echo "2.48 restore probe: fn+both call sites=$ra (want 3)  anchored regex=$rc_ (want 1)"
  echo "2.48 restore probe NEGATIVE: unanchored grep gone=$rb (want 0)"

  # step 5b, the recovery path for worlds the old bug already buried. Keyed on the Unity
  # save path appearing TWICE in a row, which a real world directory can never contain.
  # rf is a NEGATIVE against the narrower condition this was first written with
  # (...$unityRel/$unityRel/worlds_local): it only matched ONE level of nesting, so a world
  # wrecked by two successive bad restores was silently left broken.
  rd=$(grep -c "unityRel/.unityRel" /opt/stateless/engine/tools/worldRestore)
  re=$(grep -c "liftTmp" /opt/stateless/engine/tools/worldRestore)
  rf=$(grep -c "unityRel/.unityRel/worlds_local" /opt/stateless/engine/tools/worldRestore)
  ri=$(grep -c "liftCount. -lt 5" /opt/stateless/engine/tools/worldRestore)
  rj=$(grep -c "mv -t ..worldDir" /opt/stateless/engine/tools/worldRestore)
  rg=$(grep -c "2.48. => ." /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.48 nesting repair: doubled-path condition=$rd (want 1)  bounded=$ri (want 1)  swap=$re (want 6)/$rj (want 1)"
  echo "2.48 nesting repair NEGATIVE: single-level-only condition=$rf (want 0)"
  echo "2.48 whatsnew entry=$rg (want 1)"

  # ---- 2.49: the loader config the mod-config purge was deleting -------------------
  # BepInEx/config/BepInEx.cfg is the LOADER.s config, not a mod config. The purge that
  # clears mod configs on every world rebuild swept it too, and nothing put it back, so
  # the world booted on BepInEx stock defaults where [Logging.Console] is false. That one
  # setting feeds BOTH symptoms: the plugin lines the world log gets from BepInEx stdout,
  # and the console window on the client -- packageClient zips ./BepInEx whole, so a
  # server with no cfg ships a client with no cfg.
  #
  # The headline marker is the NEGATIVE. Asserting the new scoped find exists proves
  # nothing on its own: the old unconditional rm -rf could still be sitting beside it,
  # and it ran first.
  #
  # Same quoting rule as the 2.48 block above -- no apostrophes, no "." that is really a
  # dollar sign. "." stands in for a literal quote.
  sa=$(grep -c "ensureBepInExLoaderConfig" /opt/stateless/engine/includes/0-functions.sh)
  sb=$(grep -c "ensureBepInExLoaderConfig" /opt/stateless/engine/phvalheim)
  sc=$(grep -c "rm -rf .*BepInEx/config" /opt/stateless/engine/includes/0-functions.sh)
  sd=$(grep -c "mindepth 1" /opt/stateless/engine/includes/0-functions.sh)
  se=$(grep -c "bepinex_default.cfg" /opt/stateless/engine/includes/0-functions.sh)
  sf=$(grep -c "2.49. => ." /opt/stateless/nginx/www/includes/whatsnew.php)
  # sb counts the call sites in the engine loop. It was "want 1" until 2.55's repackage branch
  # added a SECOND, correct one -- repackage must also write the loader cfg before it packages.
  #
  # sg asserts the ORDER: the loader cfg must be written AFTER installCustomModsConfigsPatchers
  # and BEFORE packageClient. A call in the wrong place verifies as present and still ships a
  # client payload with no cfg in it, which is the 2.49 bug itself.
  #
  # This used to be `grep -A8` from the install call. That fixed window was already known to be
  # fragile -- the old comment here recorded it producing a false 0 on a correct image -- and
  # 2.55 broke it for real: materialiseModConfigs and its comment block landed between the two,
  # pushing the call to +21 and making the marker print 0 against correct code. A window that
  # has to be widened every time a line is inserted is not an invariant.
  #
  # Compare LINE NUMBERS instead, which is what "ordered" actually means. Anchored with
  # ^[[:space:]]* so a comment mentioning packageClient cannot match -- the "." here is a
  # regex any-char standing in for a quote, so an unanchored "packageClient ." matches the
  # word inside a comment too, and the first such comment sits ~170 lines ABOVE the real call.
  sgI=$(grep -nE "^[[:space:]]*installCustomModsConfigsPatchers ." /opt/stateless/engine/phvalheim | head -1 | cut -d: -f1)
  sgE=$(grep -nE "^[[:space:]]*ensureBepInExLoaderConfig ." /opt/stateless/engine/phvalheim | head -1 | cut -d: -f1)
  sgP=$(grep -nE "^[[:space:]]*packageClient ." /opt/stateless/engine/phvalheim | head -1 | cut -d: -f1)
  sg=0
  if [ -n "$sgI" ] && [ -n "$sgE" ] && [ -n "$sgP" ]; then
    if [ "$sgI" -lt "$sgE" ] && [ "$sgE" -lt "$sgP" ]; then sg=1; fi
  fi
  echo "2.49 loader cfg: helper+refs=$sa (want 3)  call sites=$sb (want 2)  ordered before packaging=$sg (want 1)"
  echo "2.49 loader cfg: purge keeps it=$sd (want 1)  pack stash=$se (want 2)"
  echo "2.49 loader cfg NEGATIVE: unconditional rm -rf of BepInEx/config gone=$sc (want 0)"
  echo "2.49 whatsnew entry=$sf (want 1)"

  # ---- 2.49: Game DNS never reached quick_connect_servers.cfg ----------------------
  # worlds.external_endpoint was stamped at CREATION and never updated -- two INSERTs and
  # zero UPDATEs in the whole tree -- while the Steam launch string reads gameDNS live.
  # So the two join paths disagreed the moment an operator edited Game DNS.
  #
  # The headline marker is the NEGATIVE, sh below: the frozen read must survive at exactly
  # ONE site, the empty-gameDNS fallback. Two means the primary read came back and the
  # positives above would still pass.
  sh_=$(grep -c "SELECT external_endpoint FROM worlds" /opt/stateless/engine/phvalheim)
  si=$(grep -c "worldHost=..gameDNS" /opt/stateless/engine/phvalheim)
  sj=$(grep -c "UPDATE worlds SET external_endpoint=" /opt/stateless/engine/phvalheim)
  sk=$(grep -c "worldHost=..gameDNS" /opt/stateless/games/valheim/scripts/importWorld.sh)
  # The notice itself: overlay, the element the new hostname is written into, the dismiss
  # handler, and the guard that only fires it when the value actually CHANGED. Without that
  # last one it would nag on every unrelated settings save.
  sl=$(grep -c "gameDnsNoticeOverlay" /opt/stateless/nginx/www/admin/index.php)
  sm=$(grep -c "_ssOriginalGameDNS" /opt/stateless/nginx/www/admin/index.php)
  echo "2.49 gameDNS: live read=$si (want 1)  refresh=$sj (want 1)  import fixed=$sk (want 1)"
  echo "2.49 gameDNS notice: overlay refs=$sl (want 3)  change guard=$sm (want 2)"
  echo "2.49 gameDNS NEGATIVE: frozen read is fallback only=$sh_ (want 1)"
  # The engine runs for weeks, so the startup `export gameDNS=...` is NOT a live value, and
  # the loop-top `source /etc/environment` re-imposes the boot-time copy every pass. The
  # first 2.49 RC had every marker above passing and still wrote the OLD hostname into a
  # freshly updated world: it read the startup variable. Two read sites = startup + loop.
  sn=$(grep -c "SELECT gameDNS FROM settings" /opt/stateless/engine/phvalheim)
  echo "2.49 gameDNS live refresh: read sites=$sn (want 2)"

  # ---- 2.50: a failed steamcmd update was reported as a success ---------------------
  # InstallAndUpdateValheim judged a steamcmd run by [ -f valheim_server.x86_64 ] alone.
  # steamcmd reports a partial update as state 0x6, which is FullyInstalled|UpdateRequired --
  # the binary is on disk either way, so that test answered the same whether the update had
  # worked or not. It also set steamcmdSuccess=true, which exited the retry loop on attempt
  # 1, so the five retries never ran for the one fault they were written for.
  #
  # The HEADLINE marker is the NEGATIVE, tc: no bare binary-existence test may set the
  # success flag again. The positives below all pass on an image that also still has the
  # old path sitting beside the new one.
  tc=$(grep -A1 "valheim_server.x86_64.*]; then" /opt/stateless/engine/includes/0-functions.sh | grep -c "steamcmdSuccess=true")
  # Anchored on the assignment, NOT the bare word: the comment explaining the fix names
  # steamcmdSuccess=true while explaining the bug, and a marker that counts its own prose
  # is a marker that breaks on the next comment edit. Exactly 2 = verified, and unverifiable.
  ta=$(grep -cE "^(function valheimInstallVerdict|[[:space:]]+valheimInstallVerdict )" /opt/stateless/engine/includes/0-functions.sh)
  tb=$(grep -cE "^(function valheimAppStateFlags|[[:space:]]+(flags|stateFlags)=.\(valheimAppStateFlags)" /opt/stateless/engine/includes/0-functions.sh)
  tg=$(grep -cE "^[[:space:]]+steamcmdSuccess=true" /opt/stateless/engine/includes/0-functions.sh)
  # StateFlags is a bitmask, so the fix cannot be "is it 6". 4011 is every bit meaning
  # not-done; without it, state 12 (update queued) and 36 (files missing) verify as clean.
  # This number IS the fix -- a build with the function present but this mask missing is
  # the half-fix that the first cut of the patch actually was.
  td=$(grep -c "10#.flags & 4011" /opt/stateless/engine/includes/0-functions.sh)
  th=$(grep -c "could NOT be verified" /opt/stateless/engine/includes/0-functions.sh)
  te=$(grep -c "disk: .dfLine" /opt/stateless/engine/includes/0-functions.sh)
  tf=$(grep -c "2.50. => ." /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.50 install verdict NEGATIVE: bare binary-existence success gone=$tc (want 0)"
  echo "2.50 install verdict: fn def+call=$ta (want 2)  stateflags def+reads=$tb (want 3)"
  echo "2.50 install verdict: success sites=$tg (want 2)  unverifiable third state=$th (want 1)"
  echo "2.50 install verdict: bad-bit mask 4011=$td (want 1)  disk diagnostic=$te (want 1)"
  echo "2.50 whatsnew entry=$tf (want 1)"

  # ---- 2.50: escalating self-repair between steamcmd attempts ----------------------
  # The world SAVE lives INSIDE the game dir (-savedir is game/.config/unity3d/...), and
  # the mod loader is game/BepInEx. The obvious shape for self-healing -- wipe the game
  # dir and reinstall -- would delete every world save on the server.
  #
  # The HEADLINE marker is uc, and it is a NEGATIVE: the repair function must not so much
  # as NAME player data. ub pins the number of rm statements inside it, so a sixth one
  # cannot be added without this gate going red and someone re-reading the path list.
  uc=$(awk "/^function healSteamcmdState/,/^}/" /opt/stateless/engine/includes/0-functions.sh | grep -cE "unity3d|BepInEx|savedir")
  ub=$(awk "/^function healSteamcmdState/,/^}/" /opt/stateless/engine/includes/0-functions.sh | grep -cE "^ +rm -[rf]")
  ue=$(awk "/^function healSteamcmdState/,/^}/" /opt/stateless/engine/includes/0-functions.sh | grep -c "refusing")
  ua=$(grep -cE "^(function healSteamcmdState|[[:space:]]+healSteamcmdState )" /opt/stateless/engine/includes/0-functions.sh)
  ud=$(grep -c "healLevel -gt 4" /opt/stateless/engine/includes/0-functions.sh)
  # NEGATIVE: the old fixed cleanup must be gone, or the loop repeats one repair 5 times.
  uf=$(grep -c "Clean up Steam directory before retry" /opt/stateless/engine/includes/0-functions.sh)
  echo "2.50 self-heal NEGATIVE: repair never names player data=$uc (want 0)"
  echo "2.50 self-heal NEGATIVE: old fixed cleanup gone=$uf (want 0)"
  echo "2.50 self-heal: fn def+call=$ua (want 2)  rm statements=$ub (want 5)"
  echo "2.50 self-heal: escalation cap=$ud (want 1)  empty-world guard=$ue (want 1)"

  # ---- 2.50: world deployment was gated on a chown exit status --------------------
  # The create branch ran `chown -R; RESULT=$?` and, when that was non-zero, deleted the
  # worlds row and rm -rf-ed the directory. chown reports whether it could change every
  # file it walked, which is a different question from whether the world deployed -- one
  # unchownable file destroyed a good deployment, and the branch also handles CLONES,
  # whose directory arrives already holding a copied save.
  #
  # Every marker here reads the engine with COMMENTS STRIPPED. The fix carries comments
  # that quote the removed code verbatim, so a grep over raw source matches the prose
  # explaining the bug and then reports the bug as still present. That is exactly what
  # happened when this test was first written -- three false failures in one run.
  vcode=$(grep -vE "^[[:space:]]*#" /opt/stateless/engine/phvalheim)
  vspan=$(echo "$vcode" | awk "/Deploying new world/,/Delete command received/")
  va=$(grep -cE "^(function worldDirIsPrepared|[[:space:]]+deployMissing=.\(worldDirIsPrepared)" /opt/stateless/engine/includes/0-functions.sh /opt/stateless/engine/phvalheim | awk -F: "{s+=\$2} END{print s}")
  vb=$(echo "$vspan" | grep -c "DELETE FROM worlds")
  vc=$(echo "$vspan" | grep -c "rm -rf")
  vd=$(echo "$vspan" | grep -c "mode=.broken.")
  ve=$(echo "$vspan" | grep -c "RESULT=")
  echo "2.50 deploy verdict NEGATIVE: create branch deletes row=$vb rm -rf=$vc (want 0/0)"
  echo "2.50 deploy verdict NEGATIVE: chown exit status gates deploy=$ve (want 0)"
  echo "2.50 deploy verdict: fn def+call=$va (want 2)  marks broken=$vd (want 1)"

  # ---- 2.51: Flatpak in the client download popover --------------------------------
  # Two markers together are the oracle, and neither works alone: wb proves exactly one
  # flatpak link exists in the whole file, wa proves the one that exists is inside a
  # Linux branch. Drop either and a link pasted into the Windows branch passes.
  #
  # The awk span matches BOTH Linux branches in the file (the header title and the link
  # block) because awk restarts a range pattern. That is harmless: the header block holds
  # no hrefs, so the count is unchanged, and pinning the span to one of them would break
  # the next time the file is reordered.
  wcode=$(grep -vE "^[[:space:]]*(//|#)" /opt/stateless/nginx/www/includes/clientDownloadButton.php)
  wlin=$(echo "$wcode" | awk "/if\(.operatingSystem == .Linux.\)/,/^[[:space:]]*}[[:space:]]*$/")
  wa=$(echo "$wlin" | grep -c "x86_64.flatpak")
  wb=$(echo "$wcode" | grep -c "x86_64.flatpak")
  # The version gate. A dead link for every pre-2.0.13 client tag is what this stops, and
  # it is invisible until someone raises clientVersionsToRender. wd counts the guard, the
  # define and the use: three references, no more and no less.
  # Match the Flatpak gate, not the separate release-asset gate added in 5c42cc39.
  wc=$(echo "$wcode" | grep "version_compare" | grep -c "PHVALHEIM_CLIENT_FIRST_FLATPAK")
  wd=$(echo "$wcode" | grep -c "PHVALHEIM_CLIENT_FIRST_FLATPAK")
  # The icon has to be IN the image, not just in the repo. images/ rides in on the same
  # COPY as the php, so a missing file here means the asset was never committed.
  we=$(ls /opt/stateless/nginx/www/images/flatpak.svg 2>/dev/null | wc -l)
  # we above only proves the file is THERE. The first 2.51 release candidate shipped a
  # flatpak.svg that was present, the right size, owned correctly and completely undrawable:
  # the header comment ended with a doubled hyphen, which XML forbids inside a comment, so
  # every browser refused it and the popover showed a blank gap. Existence was a non-oracle.
  # ws parses the file the way a browser would. wt/wu sweep every svg in the image and derive
  # their own expected value, so the pair cannot rot as artwork is added or removed.
  ws=$(python3 -c "import xml.dom.minidom,sys; xml.dom.minidom.parse(sys.argv[1]); print(1)" /opt/stateless/nginx/www/images/flatpak.svg 2>/dev/null)
  wt=$(for f in /opt/stateless/nginx/www/images/*.svg; do python3 -c "import xml.dom.minidom,sys; xml.dom.minidom.parse(sys.argv[1])" "$f" 2>/dev/null && echo x; done | wc -l)
  wu=$(ls /opt/stateless/nginx/www/images/*.svg | wc -l)
  wf=$(grep -c "2.51. => ." /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.51 flatpak link: in Linux branch=$wa (want 1)  in whole file=$wb (want 1)"
  echo "2.51 flatpak gate: version_compare=$wc (want 1)  floor const refs=$wd (want 3)"
  echo "2.51 flatpak icon in image=$we (want 1)  whatsnew entry=$wf (want 1)"
  echo "2.51 flatpak icon PARSES=$ws (want 1)  all svgs well-formed=$wt of $wu"

  # ---- 2.51: named labels, icon spacing, and the Flatpak instructions modal --------
  # wg is the NEGATIVE and the real one: every icon said Download, so a label that failed
  # to change leaves the word behind. wh alone would pass with four of the five renamed.
  # Note the dot in versionLabel.> -- that character is a single quote in the source, and a
  # single quote anywhere in this payload truncates the whole verify.
  wg=$(echo "$wcode" | grep -c "versionLabel.>Download")
  wh=$(echo "$wcode" | grep -cE "versionLabel.>(Windows|Universal|Ubuntu|Fedora|Flatpak)<")
  wi=$(echo "$wcode" | grep -c "client_download_cell")
  wj=$(echo "$wcode" | grep -c "return openFlatpakInstall(this)")
  wacode=$(grep -vE "^[[:space:]]*(//|#)" /opt/stateless/nginx/www/public/authenticated.php)
  # Keep the original modal wiring count separate from the 2.62 disclosure reset.
  wk=$(echo "$wacode" | grep -v 'flatpak-troubleshooting' | grep -c "flatpakInstallModal")
  wl=$(echo "$wacode" | grep -c "var FLATPAK_CMDS")
  # wm is the single-source guard. The command blocks must be EMPTY in the markup and filled
  # from FLATPAK_CMDS when the modal opens, so the text on screen and the text on the
  # clipboard cannot differ. Type a command into the markup and this drops below 4.
  wm=$(echo "$wacode" | grep -oE "id=.fpCmd[A-Za-z]*.></code>" | wc -l)
  wn=$(echo "$wacode" | grep -c "copyFlatpakCmd(this,")
  wo=$(echo "$wacode" | grep -c "flatpakDownloadBtn")
  # The feature dies SILENTLY without this. Bootstrap sanitizes popover html by default and
  # its allowList drops event handlers, so the onclick would be stripped and the Flatpak icon
  # would quietly go back to being a plain download with no instructions anywhere.
  wp=$(echo "$wacode" | grep -c "sanitize: false")
  wq=$(grep -c "flatpakInstallModal.modal" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  wr=$(grep -c "td.client_download_cell" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "2.51 labels NEGATIVE: icons still saying Download=$wg (want 0)"
  echo "2.51 labels: named=$wh (want 5)  spaced cells=$wi (want 5)  css cell rule=$wr (want 1)"
  echo "2.51 modal: refs=$wk (want 4)  cmd table=$wl (want 1)  copy btns=$wn (want 4)  dl btn=$wo (want 2)"
  echo "2.51 modal single-source: empty cmd blocks=$wm (want 4)"
  echo "2.51 modal wiring: icon onclick=$wj (want 1)  download popover sanitize off=$wp (want 1)  css=$wq (want 1)"

  # ---- 2.52: cross-user /tmp state -------------------------------------------------
  # STILL no apostrophes below, comments included. The whole body is inside sh -c and one
  # closes it early, silently skipping every check after it.
  #
  # xa/xb are the release. They ARE the 2.47-2.51 bug: open(LOCK, w) needs write permission
  # to truncate, so whichever uid ran first owned the file in sticky /tmp and locked the
  # other out for good. Negatives, because a correct open_lock() sitting beside a leftover
  # open(...,w) call site is still broken and every positive marker would pass.
  xsrc=/opt/stateless/engine/tools/modSync.py
  xa=$(grep -c "open(RUN_LOCK, .w.)" $xsrc)
  xb=$(grep -c "open(WAIT_LOCK, .w.)" $xsrc)
  xc=$(grep -c "def open_lock" $xsrc)
  xd=$(grep -c "open_lock(RUN_LOCK)" $xsrc)
  xe=$(grep -c "open_lock(WAIT_LOCK)" $xsrc)
  # O_CREAT must appear EXACTLY once and O_RDONLY-alone twice: the plain open is tried
  # first and retried after a create. Passing O_CREAT on the normal path reintroduces the
  # half of this bug that only shows up in the reverse uid direction -- Linux sticky-dir
  # hardening (fs.protected_regular) refuses O_CREAT on an existing file in /tmp owned by
  # someone who is neither the caller nor the directory owner, and CAP_DAC_OVERRIDE does
  # NOT bypass it, so even root is refused. xg going to 1 is that regression.
  xf=$(grep -c "os.O_RDONLY | os.O_CREAT" $xsrc)
  xg=$(grep -c "os.open(path, os.O_RDONLY)" $xsrc)
  # One user for all three triggers. xi is the negative: the un-su-ed launch must be GONE,
  # not merely joined by a new one. Note 2.43 marker fo was re-anchored in the same pass --
  # it had been keyed to the exact string xi now wants zero of, so it would have kept
  # passing while checking nothing.
  xfn=/opt/stateless/engine/includes/0-functions.sh
  xh=$(grep -cE "setsid su phvalheim -s /bin/sh -c ./opt/stateless/engine/tools/modSync.py --source all --trigger boot." $xfn)
  xi=$(grep -c "setsid /opt/stateless/engine/tools/modSync.py" $xfn)
  # The sweep. Every fixed-path /tmp file written by a tool that can run as either uid.
  xj=$(grep -c "phvalheim_analytics_payload.json" /opt/stateless/engine/tools/pushAnalytics.sh)
  xk=$(grep -c "phvalheim_analytics.tmp" /opt/stateless/engine/tools/pushAnalytics.sh)
  xl=$(grep -c "mktemp /tmp/phvalheim_analytics_payload" /opt/stateless/engine/tools/pushAnalytics.sh)
  # The three lock files: read-only flock, never a write-open or a pidfile. xm/xn/xo are
  # the negatives that matter; the old forms are what wedge.
  #
  # COMMENTS ARE STRIPPED FIRST, and that is not cosmetic. Each of these three files now
  # carries a comment explaining which old form it replaced, quoting that form verbatim --
  # so the bare greps read 1 against a want of 0 on a tree that was perfectly correct.
  # Caught in the repo dry-run. The probe was wrong, not the code.
  xua=$(grep -vE "^[[:space:]]*#" /opt/stateless/engine/tools/updateApplier)
  xba=$(grep -vE "^[[:space:]]*#" /opt/stateless/engine/tools/worldBackup)
  xra=$(grep -vE "^[[:space:]]*#" /opt/stateless/engine/tools/worldRestore)
  xm=$(echo "$xua" | grep -c "exec 9>")
  xn=$(echo "$xba" | grep -c "echo \$\$ >")
  xo=$(echo "$xra" | grep -c "echo \$\$ >")
  xp=0
  echo "$xua" | grep -q "exec 9<" && xp=$((xp + 1))
  echo "$xba" | grep -q "exec 9<" && xp=$((xp + 1))
  echo "$xra" | grep -q "exec 9<" && xp=$((xp + 1))
  # worldBackup must NOT rm its lock on exit any more: unlinking a file another run is
  # about to open gives two holders on two inodes, which is not a lock at all.
  xq=$(echo "$xba" | grep -c "trap .rm -f \$LOCK_FILE. EXIT")
  # The cross-user oracle has to be IN the repo image-side check as a file that exists and
  # parses; a suite nobody can run is not a guard.
  xr=0; bash -n /opt/stateless/engine/tools/modSync.py 2>/dev/null; python3 -m py_compile $xsrc 2>/dev/null && xr=1
  xs=$(grep -c "2.52. => ." /opt/stateless/nginx/www/includes/whatsnew.php)
  echo "2.52 NEGATIVES lock write-open: RUN=$xa WAIT=$xb (want 0/0)  un-su-ed boot launch=$xi (want 0)"
  echo "2.52 open_lock: def=$xc RUN=$xd WAIT=$xe (want 1/1/1)  O_CREAT=$xf (want 1)  plain O_RDONLY=$xg (want 2)"
  echo "2.52 boot sync as phvalheim=$xh (want 1)"
  echo "2.52 analytics NEGATIVES: fixed payload path=$xj fixed resp path=$xk (want 0/0)  mktemp=$xl (want 1)"
  echo "2.52 lock sweep NEGATIVES: updateApplier exec 9>=$xm backup pidfile=$xn restore pidfile=$xo (want 0/0/0)"
  echo "2.52 lock sweep: tools on read-only flock=$xp (want 3)  backup rm-on-exit=$xq (want 0)"
  echo "2.52 modSync compiles=$xr (want 1)  whatsnew entry=$xs (want 1)"

  # ---- 2.53: crossplay on modded worlds --------------------------------------------
  # STILL no apostrophes below, comments included -- the whole body is inside sh -c and one
  # closes it early, silently skipping every check after it. Note that the FILES grepped are
  # full of apostrophes (PHP string literals); that is fine, only this script cannot have them.
  # Hence the dot-for-quote patterns throughout, same as the 2.52 block above.
  #
  # The release removes a gate that existed in FIVE places, so the headline markers are all
  # NEGATIVES: four of the five can be removed while the fifth still forces crossplay off, and
  # every positive marker passes in that state. ya is the one that decides the feature.
  ysw=/opt/stateless/games/valheim/scripts/startWorld.sh
  yfn=/opt/stateless/nginx/www/admin/adminAPI.php
  yix=/opt/stateless/nginx/www/admin/index.php
  ynw=/opt/stateless/nginx/www/admin/new_world.php
  ydb=/opt/stateless/nginx/www/includes/db_gets.php
  yau=/opt/stateless/nginx/www/public/authenticated.php
  yap=/opt/stateless/nginx/www/public/api.php

  # The argv gate. ya: the compound isCrossplay-AND-isVanilla condition must be GONE.
  # .+ around each variable, not a single dot: the shell test reads [ "$isCrossplay" -- a
  # quote AND a dollar sit before the name, so a single dot matches neither. The first cut of
  # this marker read 0 against the OLD tree as well as the new one, i.e. it could not fail and
  # was verifying nothing. Checked in both directions before being trusted.
  ya=$(grep -cE "^if \[ .+isCrossplay.+&& \[ .+isVanilla" $ysw)
  # yb: and so must the refusal notice. A build that passes -crossplay while still logging
  # that it refused to is half-applied, and the log is what an operator reads.
  yb=$(grep -c "crossplay is OFF" $ysw)
  yc=$(grep -c "CANNOT run mods" $ysw)
  # The .running-options half, which was the easy half to miss. effectiveCrossplay=1 used to
  # sit INSIDE the if-isVanilla block; a modded world would then be handed -crossplay and
  # record crossplay=0, and every UI reads that file for a LIVE world. Anchored on INDENTATION:
  # yd wants the assignment at column 0 (outside the block), ye wants zero indented copies.
  # Counting the string alone cannot tell the two positions apart, and the position IS the fix.
  # .+ rather than . between the words: the shell test reads [ "$isCrossplay" = "1" ], so there
  # are TWO characters before the variable name, a quote and a dollar. A single dot matched
  # neither position and reported 0 against a tree that was correct -- caught in the repo dry
  # run, where the probe was wrong and the code was not.
  yd=$(grep -cE "^\[ .+isCrossplay.+effectiveCrossplay=1" $ysw)
  ye=$(grep -cE "^[[:space:]]+\[ .+isCrossplay.+effectiveCrossplay=1" $ysw)
  # yf has REVERSED, the same way ba and bd did earlier in this release.
  #
  # It used to assert that listing and password STAYED vanilla-only, by pinning
  # effectiveListed= as INDENTED (inside the isVanilla branch). Access control is now decoupled
  # from world type, so that line is unindented and yf asserts the old gate is GONE. Kept
  # pointing at the indented form rather than deleted: a marker that changes direction is the
  # clearest record that the behaviour changed on purpose, and cou/cov below pin the new
  # position from the other side, so neither the gate nor the line can move back unnoticed.
  yf=$(grep -cE "^[[:space:]]+effectiveListed=.isListed" $ysw)

  # The two API write paths. Both negatives: the forced-off assignment and the gated call.
  yg=$(grep -cE "^[[:space:]]+.crossplay = 0;" $yfn)
  yh=$(grep -c "setCrossplay(.pdo, .world, (.isVanilla && !empty" $yfn)
  yi=$(grep -c "setCrossplay(.pdo, .world, !empty" $yfn)

  # The launch decision. getModdedJoinInfo is the new shared function: 1 definition plus the
  # two admin call sites that used to hold an inline literal. yk is the negative -- that
  # literal, which ignored crossplay entirely and was correct only while crossplay could not
  # be set on a modded world.
  yj=$(grep -c "getModdedJoinInfo" $ydb)
  yk=$(grep -c "getModdedJoinInfo(.pdo, .row\[.name.\], .launchString, .isRunning)" $yix)
  yl=$(grep -c "getModdedJoinInfo(.pdo, .row\[.name.\], .launchString, .isRunning)" $yfn)
  # .+ for the same reason as ya: in the PHP source the URL is a quoted literal concatenated
  # onto the variable, so the gap between them is a quote, a dot and two spaces. Spelling that
  # out one character at a time gave a marker that matched neither tree. The literal is NOT
  # quoted here on purpose -- it carries two apostrophes, and this block is inside sh -c.
  ym=$(grep -cE ".href. => .phvalheim://.+launchString, .playfab. => false" $yix)
  yn=$(grep -cE ".href. => .phvalheim://.+launchString, .playfab. => false" $yfn)
  # A modded crossplay world MUST keep a launchable href -- the client still installs the mods.
  # yo pins the guard that makes href unconditional there; if this ever becomes an isOnline
  # gate copied from the vanilla function, every modded world silently loses its link.
  yo=$(grep -c "if (!.isOnline || !worldIsPlayFab(.pdo, .world, .isOnline))" $ydb)

  # The UI gates, all negatives. Each of these three would silently override the operator.
  yp=$(grep -c "crossplay.style.display = checked" $yix)
  yq=$(grep -c "#worldCrossplay.).prop(.checked., false)" $ynw)
  yr=$(grep -c "crossplay: (isVanilla && " $ynw)

  # The disclaimers. The caveat IS the feature here as much as the flag is: a modded crossplay
  # world admits console players who cannot load mods at all. 2 each = the element plus the
  # code that shows or hides it.
  ys2=$(grep -c "crossplayModdedWarning" $yix)
  yt=$(grep -c "crossplayModdedWarning" $ynw)
  # Comments stripped before counting. This is the THIRD marker in this release to break on
  # prose rather than behaviour (see bb and bx): the access-control work added a comment in
  # syncModdedPasswordNote() that names syncCrossplayWarning(), pushing a raw count to 5. A
  # count of a function name is a count of mentions unless you say otherwise.
  yu=$(grep -v '^[[:space:]]*//' $yix | grep -c "syncCrossplayWarning")
  yv=$(grep -c "syncCrossplayWarning" $ynw)
  # The styles the warning and the code chip depend on. 2.51 shipped an icon that existed and
  # could not be drawn, so presence of the markup is not presence of the feature.
  ycss=/opt/stateless/nginx/www/css/phvalheimStyles.css
  yw=$(grep -c "^\.join-code-chip {" $ycss)
  yx=$(grep -c "^\.pv-callout {" $ycss)

  # The public card and its 5s poll. The poll is what clobbered a correct server-rendered card
  # before: isPlayFab had to stop being gated on world.vanilla, or the join code on a modded
  # world would be right on load and frozen forever after.
  yy=$(grep -c "moddedJoinCodeRow" $yau)
  yz=$(grep -c "const isPlayFab = " $yau)
  yaa=$(grep -c "joinCodeEl && isPlayFab" $yau)
  # NEGATIVE: the old vanilla-gated derivation must be gone.
  yab=$(grep -c "isCrossplay = !!(world.vanilla && world.connection" $yau)
  # api.php has to emit a connection block for a MODDED world now, or the poll has no code to
  # refresh from. Anchored on the steamUrl NULL line that only the modded branch carries.
  yac=$(grep -cE "^[[:space:]]+.steamUrl.[[:space:]]+=> NULL," $yap)
  yad=$(grep -c "2.53. => ." /opt/stateless/nginx/www/includes/whatsnew.php)

  # ---- 2.53: QuickConnect retirement and the join-path notice -----------------------
  #
  # STILL NO APOSTROPHES, comments included. Note especially that there is no awk below:
  # a single-quoted awk program inside this sh -c block closes it early, which is the trap
  # documented further up this file. grep with a bounded -A window instead.
  #
  # The retirement is DERIVED from the catalogue, never assumed. If any of these read the
  # wrong way, the failure mode is a modded world that starts normally and cannot be
  # joined -- with a [WARN] in the log as the only evidence. Both directions are pinned,
  # because a marker set that only checks that QuickConnect is gone passes on exactly the
  # unconditional removal this whole mechanism exists to prevent.
  zconf=/opt/stateless/engine/includes/phvalheim-static.conf
  zfun=/opt/stateless/engine/includes/0-functions.sh
  zeng=/opt/stateless/engine/phvalheim
  zimp=/opt/stateless/games/valheim/scripts/importWorld.sh
  zidx=/opt/stateless/nginx/www/admin/index.php
  zmig=/opt/stateless/engine/dbUpdates/dbUpdate_2.53.sh

  # NEGATIVE: QuickConnect must no longer be in requiredMods...
  za=$(grep -c "^requiredMods=.*QuickConnect" $zconf)
  # ...but must still exist as the fallback, or the not-yet-capable path installs nothing.
  zb=$(grep -c "^legacyConnectMods=.*QuickConnect" $zconf)
  # NEGATIVE: the Companion is BUNDLED from 2.53, so it must not also be catalogue-resolved.
  # Both at once puts two DLLs with the same BepInEx GUID in plugins/ and one fails to load.
  zc=$(grep -c "^requiredMods=.*PhValheimCompanion" $zconf)
  # The flag that replaced the whole catalogue probe.
  zd=$(grep -c "^companionProvidesConnect=" $zconf)
  # The DLL is actually IN THE IMAGE. The Dockerfile COPY can be right while the file is
  # absent from the build context, and installSystemPlugins exits 1 on every world if so.
  ze=0; [ -s /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll ] && ze=1

  # NEGATIVE: versionAtLeast and the catalogue probe are gone with the bundling. Left as a
  # marker rather than deleted so a revert that quietly restores them is visible here.
  zf=$(grep -c "^function versionAtLeast()" $zfun)
  zg=$(grep -c "^function companionSupportsConnect()" $zfun)
  # installSystemPlugins installs it, and fails HARD when the image does not carry it.
  zh=$(grep -c "systemPluginsSourceDir/PhValheimCompanion" $zfun)
  zi=$(grep -A30 "# Install the PhValheim Companion" $zfun | grep -c "exit 1")
  # NEGATIVE: no Newtonsoft alongside the Companion. Bundled, a second copy of that assembly
  # in plugins/ beside another mod own copy is a load-order lottery that fails at runtime.
  zj=$(ls /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/ 2>/dev/null | grep -ci newtonsoft)

  # Both writers of quick_connect_servers.cfg must consult the same verdict.
  zk=$(grep -c "companionSupportsConnect" $zeng)
  zl=$(grep -c "companionSupportsConnect" $zimp)
  # ...and the writer itself must stay unconditional: test-gamedns-quickconnect.sh lifts
  # it and calls it directly, so a self-gate would neuter that test rather than fail it.
  zm=$(grep -A4 "^function createQuickConnectConfig()" $zfun | grep -c "companionSupportsConnect")

  # The one-shot notice, all four sites.
  zn=$(grep -c "connectNoticeShown" $zmig)
  zo=$(grep -cE "connectNoticeShown.\] \?\? 1" /opt/stateless/nginx/www/includes/config_env_puller.php)
  # ?? 1 in the MARKUP too. null == 0 is true in PHP, so without it a server that has not
  # run the migration gets this dialog on every page load forever.
  zp=$(grep -c "connectNoticeShown ?? 1" $zidx)
  zq=$(grep -cE "case .dismissConnectNotice.:" /opt/stateless/nginx/www/admin/adminAPI.php)
  zr=$(grep -c "action=dismissConnectNotice" $zidx)
  # Seeded once, INDENTED inside the column-missing branch. A hoisted copy lands at less
  # nesting and fails here.
  zs=$(grep -cE "^[[:space:]][[:space:]]+sql .UPDATE settings SET connectNoticeShown = 1" $zmig)
  # The operator MUST be told that updating a world stops it.
  zt=$(grep -c "Updating a world stops it" $zidx)

  # ---- 2.53 UI repairs (found in testing on 37648-phvalheim1) ------------------------
  zauth=/opt/stateless/nginx/www/public/authenticated.php

  # The dashboard poll must delete the previous join-code chip before re-rendering the
  # launch button. launchButtonHtml() returns the anchor AND the chip as one string, but
  # the poll finds only the anchor, so without this the row gained another copy of the
  # join code every 5 seconds. Declaration plus the guarded remove.
  zu=$(grep -c "staleChip" $zidx)

  # Exactly TWO card-slack rows in the public page, one per card type. The crossplay
  # modded hint row briefly carried its own, on top of the one the card body already
  # emits, which made a crossplay card a whole blank row taller than every other card.
  #
  # Anchored on the MARKUP, not on the bare string: a plain count reads 3 because the
  # comment explaining this names card-slack too, so it would have been measuring its own
  # prose -- the same mistake aq made earlier in this release.
  zv=$(grep -cE "colspan=2 class=.card-slack.></td>" $zauth)

  echo "2.53 UI repairs: poll chip removal=$zu (want 2)  card-slack rows=$zv (want 2)"

  # ---- 2.53 per-mod install destinations (design doc section 8) ----------------------
  #
  # NO APOSTROPHES anywhere in this block. The whole verify payload runs inside sh -c with a
  # single-quoted body, so one apostrophe truncates every check after it -- silently, while
  # still printing IMAGE VERIFY OK. Patterns use . rather than $ or quotes for the same
  # reason: an unescaped $ would be expanded by the outer shell before grep ever sees it.
  zwm=/opt/stateless/engine/tools/worldMods.py
  zbk=/opt/stateless/engine/tools/worldBackup

  # Schema. DEFAULT 1 on both is what makes an existing world install byte-identically.
  cza=$(grep -c "for destCol in deploy_server deploy_client" $zmig)
  czb=$(grep -c "TINYINT NOT NULL DEFAULT 1" $zmig)

  # The union propagation, and the single derivation both --resolve and --plan share.
  czc=$(grep -c "^def walk_closure" $zwm)
  czd=$(grep -c "^def fold_by_plugin" $zwm)
  cze=$(grep -c "^def closure" $zwm)
  # The re-queue that carries a widening further down the subtree. Without it a dep reached
  # from both sides widens but its OWN dependencies do not, and a plugin goes missing from a
  # payload with nothing anywhere saying why.
  czf=$(grep -c "elif widened:" $zwm)
  # The plan emits both flags as its last two columns...
  czg=$(grep -cE "r..deploy_client.. else" $zwm)
  # ...and the install loop has a variable for each. read assigns its LAST variable every
  # remaining field, so a column without a variable gets GLUED onto mod_id.
  czh=$(grep -c "modDeployServer modDeployClient" $zfun)

  # The client staging tree.
  czi=$(grep -c "^function clientStagingRoot()" $zfun)
  czj=$(grep -c "^function prepareClientStaging()" $zfun)
  czk=$(grep -c "^function modTargetTrees()" $zfun)
  czl=$(grep -cE "prepareClientStaging .+worldName" $zfun)
  # The purge must sweep BOTH trees or a deselected client-only mod ships forever.
  czm=$(grep -A30 "^function purgeWorldModsConfigsPatchers()" $zfun | grep -c "for treeRoot in")
  # NEGATIVE: packageClient must no longer cd into the servers live game directory.
  czn=$(grep -cE "cd /opt/stateful/games/valheim/worlds/.+/game" $zfun)
  # The derived staging tree stays out of backups; it is rebuilt on every world update.
  czo=$(grep -cE "exclude=.+client" $zbk)

  echo "2.53 per-mod schema: deploy cols=$cza (want 1)  default 1=$czb (want 1)"
  echo "2.53 per-mod union: walk_closure=$czc (want 1)  fold_by_plugin=$czd (want 1)  closure=$cze (want 1)  widen re-queue=$czf (want 1)"
  echo "2.53 per-mod plan: flags emitted=$czg (want 1)  read loop vars=$czh (want 1)"
  echo "2.53 staging tree: root=$czi (want 1)  prepare=$czj (want 1)  targets=$czk (want 1)  prepare called=$czl (want 1)  purge both=$czm (want 1)"
  echo "2.53 STAGING NEGATIVE: packageClient still cds into game=$czn (want 0)"
  echo "2.53 staging: backup excludes it=$czo (want 1)"

  # ---- 2.53 mod picker switches (design doc section 8.2) -----------------------------
  zpnew=/opt/stateless/nginx/www/admin/new_world.php
  zped=/opt/stateless/nginx/www/admin/edit_world.php
  zpmc=/opt/stateless/nginx/www/includes/modcatalog.php

  # Both picker pages carry their own copy of this JS. A change applied to one and not the
  # other is invisible until an operator uses the other page, so every count here is 2.
  czp=$(grep -c "var destSet = {};" $zpnew $zped | grep -c ":1")
  czq=$(grep -c "title: .Installs on." $zpnew $zped | grep -c ":1")
  czr=$(grep -c "on(.change., ..dest-toggle" $zpnew $zped | grep -c ":1")
  # The column holds controls, so it must not be sortable.
  czs=$(grep -c "orderable: false, targets: .0, 5." $zpnew $zped | grep -c ":1")
  # getSelectedMods must SEND the flags, or the switches are decoration.
  czt=$(grep -c "server: ..d.0., client: ..d.1." $zpnew $zped | grep -c ":1")

  # The PHP round trip.
  czu=$(grep -c "IFNULL(wm.deploy_server,1) AS deploy_server" $zpmc)
  czv=$(grep -c "deploy_server, deploy_client)" $zpmc)
  # NEGATIVE-ish: an absent flag must default to TRUE. aiactions.php posts bare mod ids
  # through this same function, so a falsy default would install those mods nowhere.
  czw=$(grep -c "array_key_exists(.server., .m) ? (bool).m..server.. : true" $zpmc)

  # ---------------------------------------------------------------------------
  # 2.53 Companion connect support, checked in the SHIPPED DLL.
  #
  # These read the binary that is actually in the image, not the source tree that built it.
  # That distinction is the whole reason the block exists: the Companion's shipping artifact is
  # a committed binary, the project builds Debug by default, and the file it ships lives under
  # bin/Release -- so it is entirely possible to write the connect code, build it, see "Build
  # succeeded", and copy nothing. That very mistake was made while writing this release: the
  # Debug output went to bin/Debug/net472 while the bundled copy stayed at the previous
  # Release build.
  #
  # grep -a rather than strings(1), because binutils is not installed in the image and a
  # marker that silently cannot run is worse than no marker.
  #
  # The NUL strip is not cosmetic. .NET keeps TYPE and MEMBER names as UTF-8 but string
  # LITERALS as UTF-16, so a plain ASCII grep finds LaunchPayload and silently fails to find
  # "--phvalheim-launch" or "ProceedJoinRequest" -- which are the literals that matter most,
  # because they are the transport name and the reflected method. The first draft of this
  # block wanted 1 and got 0 for all three, and a dry run against the real DLL is what caught
  # it. Dropping NUL bytes turns UTF-16 ASCII back into plain text and reads both heaps.
  zdll=/opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll
  zdlltxt=/tmp/phv-companion-strings.txt
  tr -d '\000' < $zdll > $zdlltxt 2>/dev/null

  # Normalised to 0/1 with -q, not counted with -c. grep -c counts matching LINES, and in a
  # binary the "lines" are wherever a 0x0a happens to fall -- ConnectFlow came back 2 purely
  # because its two mentions straddled one. A presence check must answer presence.
  cna=0; grep -aq "LaunchPayload" $zdlltxt && cna=1
  cnb=0; grep -aq "ConnectFlow" $zdlltxt && cnb=1
  cnc=0; grep -aq "ConnectDialog" $zdlltxt && cnc=1
  # The transport name, which must match phvalheim-client's CompanionArgName exactly. A
  # mismatch shows no dialog and logs nothing -- the Companion simply concludes it was not
  # launched by PhValheim.
  cnd=0; grep -aq -- "--phvalheim-launch" $zdlltxt && cnd=1
  # ProceedJoinRequest is reached by REFLECTION, so its name survives only as a string literal
  # in the DLL. If this is 0 the connect path was rewritten to call something directly, which
  # is the publicizer trap waiting to happen.
  cne=0; grep -aq "ProceedJoinRequest" $zdlltxt && cne=1
  # Likewise the private UnifiedPopup label field.
  cnf=0; grep -aq "yesText" $zdlltxt && cnf=1

  # The justification fix. The dialog body arrives JUSTIFIED, which is what made a bulleted
  # mod list look wrong, and the fix reflects UnifiedPopup.bodyText to set TopLeft alignment.
  # The alignment VALUE cannot be checked here -- TextAlignmentOptions is an enum and compiles
  # to an integer, leaving no string behind -- but the reflected field name does survive, so
  # this catches the fix being dropped from the shipped DLL.
  cnk=0; grep -aq "bodyText" $zdlltxt && cnk=1

  # The join code reader must match ANY join-code mention and take the last, not just the
  # registration line.
  #
  # Valheim re-reports a sticky code from the PlayFab lobby entity when it registers, then
  # mints a replacement a second later. Reading only "registered with join code" handed
  # players 537586 for test123 while the game itself was using 284283 -- wrong in the public
  # UI, the admin dashboard AND the Launch link, because all seven call sites come through
  # getWorldJoinCode(). The NEGATIVE is the one that matters: the narrow pattern must be gone,
  # not merely joined by a broader one, or whichever matches first wins again.
  # QuickConnect retirement, in the migration.
  #
  # The NEGATIVE is the one that matters and it is not obvious: there are FOUR different
  # QuickConnect packages in the live catalogue, from four different owners (bdew,
  # HouseAtreides, ValheimEnjoyers, GillianAprils). PhValheim only ever installed bdew's, per
  # legacyConnectMods. A DELETE matching on name alone would strip three unrelated operators'
  # deliberate picks, which is exactly why identity in this project is (source, owner, name)
  # and never the name on its own. qcb fails if the owner guard is ever dropped.
  qca=$(grep -c "quickConnectRetired" $zmig)
  qcb=$(grep -c "m.owner = 'bdew' AND m.name = 'QuickConnect'" $zmig)
  # One-shot, not a policy. Without the flag being SET the delete would run on every boot and
  # silently re-strip a QuickConnect the operator had deliberately added back.
  qcc=$(grep -c "UPDATE settings SET quickConnectRetired = 1" $zmig)

  zgets=/opt/stateless/nginx/www/includes/db_gets.php
  cnl=$(grep -c "preg_match_all('/join code (.d{4,10})/'" $zgets)
  cnm=$(grep -c "registered with join code (.d{4,10})" $zgets)

  # Size floor. The last pre-connect Companion was 10,752 bytes; the build with the DNS fix is
  # 32,256. The shipping artifact is a committed binary and the project builds Debug by default
  # while shipping from bin/Release, so "built it, copied nothing" is a real and easy mistake --
  # it was made twice while writing this release.
  #
  # Raised from 20000 to 30000 deliberately. The second time, the stale bundled copy was the
  # 29,184-byte build from one commit earlier: it cleared a 20 KB floor, carried every string
  # literal every other marker greps for, and was the SAME SIZE as the new build to the byte in
  # an `ls`. Only the hashes differed. A floor between the two builds is the cheapest thing
  # that can see that, which is why this number is specific and not round.
  cng=0; [ "$(wc -c < $zdll 2>/dev/null || echo 0)" -gt 30000 ] && cng=1

  # The IP:PORT (non-crossplay) join fix.
  #
  # FejdStartup.JoinServer()'s dedicated branch calls GetServerIPAsync and then transitions to
  # the main scene WITHOUT waiting for the callback, so ZNet.SetServerHost has not run yet. It
  # only works when the resolve answers synchronously, which happens on a warm DNS cache -- and
  # arriving from our dialog instead of the server list, the cache is cold. The player was
  # bounced back to the main menu with no error. The fix pre-resolves gameDNS through Valheim's
  # own resolver before handing the join over.
  #
  # cnn is the resolve call itself; a direct call leaves the member name in metadata.
  cnn=0; grep -aq "GetServerIPAsync" $zdlltxt && cnn=1
  # cno is the coroutine. This one matters more than it looks: the fix is ONLY a fix because it
  # can wait, and waiting needs the coroutine form. Collapse it back to a plain method and every
  # other marker here still passes while the join is broken again exactly as before. The
  # compiler emits the state machine as <JoinByAddressRoutine>d__n, so the name survives.
  cno=0; grep -aq "JoinByAddressRoutine" $zdlltxt && cno=1
  # cnp is the watchdog that clears ConnectFlow.Connecting when Valheim drops the player back on
  # the main menu. Without it a failed join hides the dialog AND the reopen button permanently --
  # which is the half of Brian's report that is independent of the join itself.
  cnp=0; grep -aq "NoticeMainMenu" $zdlltxt && cnp=1

  # The dialog layout.
  #
  # The YesNoPopup panel is a fixed size and its body does NOT clip, so a body a few lines too
  # tall draws the world name over the "PhValheim" header and hides the closing sentence behind
  # the buttons. That shipped once. Two things keep it fixed and both have to be in the DLL:
  #
  # cnq -- the <align=left> tag. Horizontal alignment is carried IN THE TEXT rather than only on
  # the TMP component, because the component-level set demonstrably did not take and the result
  # was a centred, ragged table. A tag cannot be lost to a reflection failure.
  #
  # All four use grep -F. These patterns contain <, =, % and / and are matched literally; a
  # regex read of "<pos=26%>" is not what anyone writing this line intends.
  cnq=0; grep -aqF -- "<align=left>" $zdlltxt && cnq=1
  # cnr -- the <pos=> column stop that makes it a table rather than a paragraph. Padding with
  # spaces cannot do this: the body font is proportional, so padded labels drift per row.
  cnr=0; grep -aqF -- "<pos=26%>" $zdlltxt && cnr=1
  # cns -- BuildBodyText, which is the seam dev_tools/test-dialog-layout.sh renders through. If
  # it is renamed or inlined the layout silently becomes untestable again, which is how the
  # overflowing version got out in the first place.
  cns=0; grep -aqF -- "BuildBodyText" $zdlltxt && cns=1

  # The scrolling mod list and the failure notice.
  #
  # cnu -- ModListView, the scrolling list. It builds its OWN object tree under the popup
  # rather than re-parenting Valheim's bodyText, because the popup is a shared singleton and a
  # missed teardown would leave every later confirm dialog in the session broken.
  cnu=0; grep -aqF -- "PhValheimModList" $zdlltxt && cnu=1
  # cnv -- the failure notice. Every failure path used to end at the BepInEx log and nowhere
  # else, so a failed join just made the dialog silently reappear. ConnectFlow.LastFailure is
  # what the player now reads.
  cnv=0; grep -aqF -- "LastFailure" $zdlltxt && cnv=1
  # cnw -- the panel scale reaches popupUIParent, which is PRIVATE in the real assembly and so
  # survives only as a reflected string literal. If this is 0 the dialog is back to its old
  # size with no other symptom.
  cnw=0; grep -aqF -- "popupUIParent" $zdlltxt && cnw=1

  # cnx -- the tighter budget that applies while the scrolling list is up. The list owns the
  # bottom of the body rect, so the summary rows only have the top; checking those layouts
  # against the full-panel budget passed a body that then rendered straight THROUGH the list,
  # which is what the second screenshot showed. Its absence means the two cases have been
  # conflated again.
  cnx=0; grep -aqF -- "BodyLineBudgetWithList" $zdlltxt && cnx=1
  # cny -- the anchored layout. The list is placed with normalized anchors on the parent rect,
  # NOT by measuring the body text: that measurement ran before the popup was laid out, came
  # back short, and put the list on top of the closing sentence and past the bottom of the
  # panel. StretchBottom is the anchored form.
  cny=0; grep -aqF -- "StretchBottom" $zdlltxt && cny=1

  # The admin Launch button for a vanilla crossplay world, and the join-code modal it opens.
  # BOTH render paths must have it -- the server renders the row and the 5s poll replaces it,
  # so a button in only one appears and then vanishes.
  zjd=$(grep -c "showJoinCodeModal(this)" /opt/stateless/nginx/www/admin/index.php)
  zje=$(grep -c "id=.joinCodeModalOverlay." /opt/stateless/nginx/www/admin/index.php)

  echo "2.53 admin vanilla launch: modal openers=$zjd (want 2)  modal present=$zje (want 1)"

  # cnz -- the body style is applied AFTER UnifiedPopup.Push. Styling the popup while its
  # GameObject is still inactive is why the body stayed vertically centred for two rounds of
  # testing: the alignment write did not survive the object being enabled, the text hung down
  # into the mod list's strip, and the list looked misplaced when it was the text that was.
  # ApplyBodyStyle is the post-push method.
  cnz=0; grep -aqF -- "ApplyBodyStyle" $zdlltxt && cnz=1
  # cob -- the explicit vertical axis plus the reserved bottom margin. Vertical alignment is
  # the axis that actually went wrong and no rich-text tag can reach it; the margin is the
  # geometric backstop so the text cannot occupy the list's strip even if alignment is ignored.
  cob=0; grep -aqF -- "set_verticalAlignment" $zdlltxt && cob=1
  coc=0; grep -aqF -- "set_margin" $zdlltxt && coc=1

  echo "2.53 dialog vertical fix: styled after push=$cnz (want 1)  vAlign=$cob (want 1)  reserved margin=$coc (want 1)"

  # cod/coe/cof -- the content-size decoupling. PanelScale is a localScale on the popup root, so
  # it multiplies the panel art, the header, the body, the list AND both buttons together.
  # Raising it twice (1.28 -> 1.75) grew everything in step and bought zero extra content room,
  # which is why the dialog read as cramped at every size. Content sizes are now screen-space
  # constants divided by PanelScale.
  #
  # The constants themselves are compile-time folded and leave NO symbol in the DLL, so there is
  # nothing to grep for them -- these markers pin the METHOD and the two reflected members that
  # only this work introduced. ApplyChromeStyle is the post-push header/button styler;
  # headerText and buttonRightText are reached by reflection from nowhere else in the mod.
  coe=0; grep -aqF -- "ApplyChromeStyle" $zdlltxt && coe=1
  cof=0; grep -aqF -- "buttonRightText" $zdlltxt && cof=1
  cog=0; grep -aqF -- "headerText" $zdlltxt && cog=1

  # cod -- the admin row's wrap rule. The join-code chip is a LABEL, not an .action-btn, so
  # reflowActionGroups() never counts its width; it came straight out of the button row's budget
  # and pushed Start, Stop and Logs behind the "..." menu on every crossplay world at every
  # width measured. Matched on the full selector, not the bare class: `.join-code-chip` alone
  # already appears several times in this stylesheet and would pass with the fix removed.
  cod=$(grep -c "action-group:has(.join-code-chip)" /opt/stateless/nginx/www/css/phvalheimStyles.css)

  echo "2.53 dialog content size: chrome styler=$coe (want 1)  button text reflected=$cof (want 1)  header reflected=$cog (want 1)"
  echo "2.53 admin row overflow: chip wrap rule=$cod (want 1)"

  # coh -- the mod list's measured-geometry log line. Every size in ModListView is a const and
  # is folded away at compile time, so there is no symbol for the list height, the overshoot or
  # the scrollbar mode to grep for. This log string is emitted by the rebuilt Build() and by
  # nothing else, so it stands in for the whole of that rework -- and it is the line that
  # answers, from a world's log, whether the list was actually taller than its viewport.
  coh=0; grep -aqF -- "scrollable=" $zdlltxt && coh=1

  # The dashboard column rebalance. Configure held 40% (default) and 41% (the 1024-1366
  # breakpoint) while showing two links, and both the World and Actions columns wrapped.
  # TWO markers because there are TWO rule sets: fixing only the default one leaves every
  # window between 1024 and 1366 still wrapping, and a single marker would have passed anyway.
  # That is the same mistake as editing one of four render sites.
  # 2.56 re-measured the whole budget, so these two no longer name live values: Actions went
  # 29% -> 24% (default) and 34% -> 23% (this breakpoint). What they were REALLY asserting is
  # the thing above -- that both rule sets were touched, not just the default one -- so they
  # now count the five-column budget in each, which is the invariant rather than one number
  # that moves every time the table is measured again.
  # 5 widths in the default rule, 5 in the 1024-1366 breakpoint, and nothing else in this
  # stylesheet sets a .worlds-table column width.
  coi=$(grep -c "^\.worlds-table td:nth-child([0-9]) { width: " /opt/stateless/nginx/www/css/phvalheimStyles.css)
  coj=$(grep -c "^	\.worlds-table td:nth-child([0-9]) { width: " /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # NEGATIVES: the two old Configure widths. These are the shape of the bug, and they are the
  # only two occurrences of either literal in the stylesheet -- verified before they were used.
  cok=$(grep -c "width: 40%" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  com=$(grep -c "width: 41%" /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # The world name must not break mid-word. Matched on the scoped selector, not on `nowrap`,
  # which appears all over this stylesheet and would pass with the rule deleted.
  con=$(grep -c "nth-child(2) .world-name" /opt/stateless/nginx/www/css/phvalheimStyles.css)

  echo "2.53 ADMIN COLUMN NEGATIVES: old Configure 40%=$cok (want 0)  old Configure 41%=$com (want 0)"
  # The wants here said "1" long after the 2.56 re-budget made both of these FIVE (one width
  # rule per column) and the && chain was updated to match. The gate was right and the printout
  # was lying, which reads in the log exactly like a failing marker that somehow passed.
  # 2.56 merged Actions and Configure into one cell, so the budget is FOUR rules per set.
  echo "2.53 admin columns: actions default=$coi (want 4)  actions narrow=$coj (want 4)  name nowrap=$con (want 1)"
  echo "2.53 mod list geometry: measured log=$coh (want 1)"

  # cop/coq -- the scroll fix and the panel geometry nudges.
  #
  # cop: the mod list's content height is now COMPUTED from the known line count instead of read
  # from TMP_Text.preferredHeight at build time. The old read ran before layout had given the
  # rect a width, came back about one viewport tall, and ScrollRect clamps travel to
  # (content - viewport) -- so the bar appeared, its handle filled the track, and 34 mods would
  # not scroll. "lineH=" is emitted only by the computed path; "tmpPreferred=" logs what the old
  # reading would have said, side by side, so the next report can tell the two apart.
  cop=0; grep -aqF -- "lineH=" $zdlltxt && cop=1
  # coq: the header lift, body-rect lift and button pull all log through this one line.
  coq=0; grep -aqF -- "body rect " $zdlltxt && coq=1

  echo "2.53 dialog scroll + spacing: computed content height=$cop (want 1)  rect geometry log=$coq (want 1)"

  # cor -- a deliberate disconnect must not be reported as a failed connection. Nothing cleared
  # Connecting on success, so it stayed true for the whole session and the menu-return watchdog
  # fired on the player's own logout. The constants are folded away, so this pins the log line
  # the success branch emits -- which exists only on that branch.
  cor=0; grep -aqF -- "treating it as a disconnect" $zdlltxt && cor=1

  # cos -- the OBSERVER, which is the half that was missing. The first fix put the "did we get
  # in?" check in ConnectDialog.Update, which lives on FejdStartup's GameObject and is destroyed
  # on the way into a world -- so it could not run during the only window that mattered, and the
  # bug shipped unchanged with a passing test. JoinSentry is a DontDestroyOnLoad object that
  # survives the scene load; this pins its GameObject name, which exists only if it was built.
  cos=0; grep -aqF -- "PhValheimJoinSentry" $zdlltxt && cos=1

  echo "2.53 disconnect vs failure: success branch=$cor (want 1)  join observer=$cos (want 1)"

  # --- 2.53 access control decoupled from world type ---------------------------------
  #
  # Every marker here is anchored on CODE, not on the comments that explain it. The first
  # drafts of cot and coz matched prose -- "-public 0" and "hammertime" both still appear in
  # this release, in the comments saying why they are gone -- so they would have passed on a
  # file where the behaviour had been reverted and only the explanation survived.

  # cot -- NEGATIVE: the hardcoded `-public 0` for modded worlds must be GONE from the argv
  # build. Anchored on `set --` so the explanatory comments that still say "-public 0" cannot
  # satisfy it.
  cot=$(grep -cE '^[[:space:]]*set -- "\$@" -public 0' /opt/stateless/games/valheim/scripts/startWorld.sh)

  # cpa -- and -public is still passed EXPLICITLY, for every world. This is the dangerous half:
  # FejdStartup.ParseServerArguments initialises its public flag to TRUE and only overwrites it
  # when the argument carries a value, so losing this line would list every world AND switch on
  # Valheim's password validation for all of them. A deletion here is silent at build time.
  cpa=$(grep -c '^set -- "\$@" -public "\$isListed"$' /opt/stateless/games/valheim/scripts/startWorld.sh)

  # cou -- listing and the password hash are recorded for ANY world, which is expressed by the
  # INDENTATION: unindented means outside the isVanilla branch they used to live in. Recorded
  # empty for a modded world, the restart-pending check compares a real password against "" and
  # answers "nothing changed" forever.
  cou=$(grep -c '^effectiveListed=\$isListed$' /opt/stateless/games/valheim/scripts/startWorld.sh)
  cov=$(grep -c '^if \[ -n "\$worldPasswordDb" \]; then$' /opt/stateless/games/valheim/scripts/startWorld.sh)

  # cow -- NEGATIVE: serverblankpassword is out of the requiredMods ASSIGNMENT. Matching the
  # bare word would hit the comment above it explaining the removal.
  cow=$(grep -c '^requiredMods=.*serverblankpassword' $zconf)
  cox=$(grep -c '^requiredMods=""$' $zconf)

  # coy -- the two password rules Valheim enforces that this project did not. Both are live
  # bugs before 2.53: a password inside the SEED makes a listed world Application.Quit() into a
  # supervisor restart loop, and a '?' shifts every later field of the positional launch payload.
  coy=$(grep -cF 'Password cannot be part of the world seed' /opt/stateless/nginx/www/admin/adminAPI.php)
  coz=$(grep -cF 'Password cannot contain a question mark' /opt/stateless/nginx/www/admin/adminAPI.php)

  # cpb -- the one-time retirement, both halves: the flag that makes it one-time, and the
  # generated password. Without the second, a modded world can never be listed.
  cpb=$(grep -cF 'UPDATE settings SET blankPasswordRetired = 1' $zmig)
  # cpc has MOVED FILE, which is the record that the generation moved with it. It asserted the
  # migration writes a password -- correct until that turned out to lock players out of worlds
  # still on QuickConnect, and now the thing cpm forbids. It now asserts the generation exists
  # in its new home, so the pair cannot both be satisfied by deleting the feature: cpm says it
  # is not in the migration, cpc says it IS in the update path.
  cpc=$(grep -cF 'UPDATE worlds SET password' $zfun)

  # cpd/cpe -- NEGATIVE: the `$vanilla ? ... : "hammertime"` ternary is gone from the two
  # launch string builders this marker was written for.
  #
  # READ THIS BEFORE TRUSTING THE PAIR. It said "gone from BOTH launch string builders" and
  # grepped exactly two named files -- and that is how 2.53 shipped broken. There are THREE
  # callers of phvBuildLaunchString(); the third, getWorldsJson() in adminAPI.php, still sent
  # "hammertime" and no marker looked at it. Both of these read 0 on the broken build. The
  # tree-wide replacement is v54a in the 2.54 section below; these two stay only as the
  # named-site record of where it has actually been wrong.
  cpd=$(grep -cE '\$password *= *\$vanilla *\?' /opt/stateless/nginx/www/includes/db_gets.php)
  cpe=$(grep -cE '\$password *= *\$vanilla *\?' $zidx)

  # cpf/cpfb -- NEGATIVE. listed+crossplay must NOT be refused anywhere. A pre-release of 2.53
  # blocked the combination on both write paths and in the form, reasoned from "-public lists
  # on the Steam browser and a PlayFab world has no address" -- never measured, and wrong:
  # Brian had crossplay worlds listed and working before 2.53. The gate removed a live feature.
  #
  # Pinned out of existence in BOTH layers, because they failed independently: the PHP refusal
  # returned an error, and the JS `blocked = noPassword || isCrossplay` greyed the switch. Only
  # a password gates listing, and that gate has its own markers (cov).
  cpf=$(grep -cF 'A crossplay world cannot be listed in the server browser' /opt/stateless/nginx/www/admin/adminAPI.php)
  cpfb=$(grep -cE 'blocked *=.*isCrossplay' $zidx)

  echo "2.53 access decoupled: -public 0 gone=$cot (want 0)  explicit -public=$cpa (want 1)  listed recorded=$cou (want 1)  pw hash blocks=$cov (want 2)"
  echo "2.53 access decoupled: blankpw in requiredMods=$cow (want 0)  requiredMods empty=$cox (want 1)  seed rule=$coy (want 1)  qmark rule=$coz (want 1)"
  # cpg -- NEGATIVE, and this is the one that actually shipped broken. savedWorldOptions() is a
  # MIRROR of startWorld.sh's gating, used by the restart-pending badge. startWorld.sh lost its
  # vanilla gates on listed/password; the mirror kept them, so every modded world with a
  # password reported "password" pending on every poll and NO restart could clear it --
  # restarting only re-confirms the running side. Three of four live worlds on :rc.
  #
  # It is the SECOND time this file lagged startWorld.sh in 2.53 (crossplay was the first), so
  # the gate is pinned out of existence rather than pinned to a value. test-restart-pending-
  # mirror.sh is the end-to-end half: it runs the real startWorld.sh and the real comparison.
  cpg=$(grep -c '\$vanilla === 1' /opt/stateless/nginx/www/includes/db_gets.php)

  echo "2.53 access decoupled: retire flag=$cpb (want 1)  pw generation exists in 0-functions=$cpc (want 1; 2.55 moved its CALL to create -- see v55dv/v55dw)  hammertime gets=$cpd (want 0)  hammertime idx=$cpe (want 0, and SEE v54a -- this pair read 0 on the build that shipped the bug)  listed+crossplay refused in php=$cpf (want 0, was a 2.53 pre-release regression)  blocked-by-crossplay in js=$cpfb (want 0)"
  echo "2.53 access decoupled: restart-pending mirror vanilla gates=$cpg (want 0, was 2 and shipped broken)"

  # cph/cpi/cpj -- the password reveal row must be styled on a MODDED card too.
  #
  # The modded card reuses the vanilla card's classes, but five of the six rules were scoped
  # `.catbox-vanilla .vanilla-password-*` and a modded card is a plain `.catbox`. The row
  # inherited nothing: 14px lowercase "showcopy" with no spacing, against the vanilla card's
  # 11.52px uppercase "SHOW COPY". Shipped in :rc and spotted by Brian on sight -- no marker or
  # test could see it, because the markup was identical and correct and only the CSS selector
  # was wrong. test-password-row-styling.js measures computed style on the real rendered page.
  zcss=/opt/stateless/nginx/www/css/phvalheimStyles.css
  cph=$(grep -c 'catbox-vanilla .vanilla-password' $zcss)
  cpi=$(grep -c '^\.vanilla-password-action {$' $zcss)
  cpj=$(grep -c '^\.card_dimmed \.vanilla-password-action {$' $zcss)

  echo "2.53 password row styling: still vanilla-scoped=$cph (want 0, was 5)  unscoped action rule=$cpi (want 1)  unscoped dimmed rule=$cpj (want 1)"

  # cpk/cpl -- the one-shot connect notice must not describe a CATALOGUE lookup.
  #
  # It told operators QuickConnect "will no longer be installed once a Companion that can do the
  # job is available in your mod catalogue" -- true of the design, false of what shipped, since
  # the Companion is inside this image. It asked them to wait for something already done.
  #
  # Both greps strip HTML comments and collapse whitespace, and both are necessary:
  #   - the comment added next to the fix repeats the wrong phrases verbatim, so an unstripped
  #     grep reports the broken text present on a FIXED file (the third time prose beat a
  #     marker in this release -- see bb, bx, yu above);
  #   - the original wraps "your mod / catalogue" across a line, so an uncollapsed grep finds
  #     nothing and reports a BROKEN file clean. Each failure hides the opposite answer.
  cpk=$(awk '/<!--/{c=1} !c{print} /-->/{c=0}' $zidx | tr '\n' ' ' | tr -s ' ' | grep -c 'ships inside PhValheim')
  cpl=$(awk '/<!--/{c=1} !c{print} /-->/{c=0}' $zidx | tr '\n' ' ' | tr -s ' ' | grep -c 'available in your mod catalogue')

  echo "2.53 connect notice wording: ships-inside stated=$cpk (want 1)  old catalogue claim=$cpl (want 0, was 1)"

  # cpm/cpn/cpo -- WHEN a modded world gets its generated password. This shipped wrong.
  #
  # Generated in the migration, i.e. at UPGRADE, it password protected every modded world at its
  # next RESTART -- while the world was still running QuickConnect and its players were still on
  # a client that cannot forward a password. Everyone was locked out of a world the operator had
  # not touched, and it broke the promise the rest of 2.53 makes: nothing changes until you
  # update a world. It belongs in the UPDATE path, with the other things that update changes.
  #
  # cpm is the negative and is anchored on the `sql "UPDATE ...` CALL, not the bare phrase: the
  # migration still explains in a comment why it does not do this.
  # 2.55 renamed the function to ensureNewWorldPassword and moved the call from the UPDATE block
  # to the CREATE block -- see the 2.55 PASSWORD IS NEW-WORLD-ONLY markers below, which are what
  # actually pin the placement. These two keep checking the function and the call still EXIST,
  # under the current name; left at the old name they would have read 0 and failed the build.
  cpm=$(grep -cE '^[[:space:]]*sql "UPDATE worlds SET password' $zmig)
  cpn=$(grep -c '^function ensureNewWorldPassword()' $zfun)
  cpo=$(grep -c 'ensureNewWorldPassword "\$worldName"' $zeng)

  echo "2.53 password timing: migration writes one=$cpm (want 0, was 1 and shipped)  generator fn=$cpn (want 1)  engine calls it=$cpo (want 1)"

  # cpp..cpt -- "your players must update the client", raised by the FIRST world update.
  #
  # A TRI-state, because "not triggered" and "dismissed" are different answers and a boolean
  # holds one of them. cpq and cpt are the two halves that keep it honest:
  #   cpq -- the promotion is scoped `WHERE state = 0`, so a DISMISSED notice cannot be revived
  #          by the next world update. Unscoped, the operator meets the dialog once per world.
  #   cpt -- dismiss must not write 0. Zero means "not triggered", so dismissing that way re-arms
  #          it. Both failures look like a correct boolean until a second world is updated.
  cpp=$(grep -c 'ADD COLUMN clientUpdateNoticeState TINYINT NOT NULL DEFAULT 0' $zmig)
  cpq=$(grep -c 'SET clientUpdateNoticeState = 1 WHERE clientUpdateNoticeState = 0' $zfun)
  cpr=$(grep -c 'noticeClientUpdateRequired "\$worldName"' $zeng)
  cps=$(grep -c 'UPDATE settings SET clientUpdateNoticeState = 2' /opt/stateless/nginx/www/admin/adminAPI.php)
  cpt=$(grep -c 'UPDATE settings SET clientUpdateNoticeState = 0' /opt/stateless/nginx/www/admin/adminAPI.php)

  echo "2.53 client-update notice: column=$cpp (want 1)  promote scoped to 0=$cpq (want 1)  engine fires it=$cpr (want 1)  dismiss writes 2=$cps (want 1)  dismiss writes 0=$cpt (want 0)"

  # cpu..cpy -- the client manifest, and the Companion notice that reads it.
  #
  # The server half writes a manifest into the payload so the Companion can name the world
  # when no --phvalheim-launch argument arrived. The client half is in a dll, so these check
  # the dll's own string table rather than source that may not have been rebuilt -- the
  # bundled dll going stale is the realistic failure, not the bash going missing.
  #
  # cpw is the ORDER check, and it is the one with teeth. Written after the zip, the manifest
  # ships in the NEXT payload and describes the world as it was one update ago -- a bug that
  # looks exactly like a server that forgot to update.
  #
  # cpy is a NEGATIVE on the dll: the notice must never claim the player's app is out of
  # date. That state has two causes -- an old app, or a Steam launch of an install PhValheim
  # set up -- and nothing in the game process can tell them apart.
  cpu=$(grep -c '^clientMinVersion="' $zconf)
  cpv=$(grep -c '^function writeClientManifest()' $zfun)

  mancall=$(awk -v s="$(grep -n '^function packageClient()' $zfun | head -1 | cut -d: -f1)" \
                'NR>s && /writeClientManifest "\$worldName"/{print NR; exit}' $zfun)
  # Match the full archive's temporary output: it is renamed only after zip succeeds.
  # The manifest must precede that zip, including when zip runs inside a subshell.
  manzip=$(awk -v s="$(grep -n '^function packageClient()' $zfun | head -1 | cut -d: -f1)" \
               'NR>s && /zip "\$fullTmp" -r/{print NR; exit}' $zfun)
  cpw=0; [ -n "$mancall" ] && [ -n "$manzip" ] && [ "$mancall" -lt "$manzip" ] && cpw=1

  # NEGATIVE: no password may be written into the manifest. argv carries the password for the
  # life of one process; this file lives on every player's disk until the install is replaced.
  cpx=$(awk '/^function writeClientManifest\(\)/,/^}/' $zfun | grep -ciE 'echo "password=|SELECT password')

  cpy=0; grep -aq "is out of date" $zdlltxt && cpy=1
  cpz=0; grep -aqF -- "phvalheim-world.cfg" $zdlltxt && cpz=1
  cqa=0; grep -aqF -- "Nothing handed Valheim a world to join." $zdlltxt && cqa=1
  cqb=0; grep -aqF -- "ShowLaunchHelp" $zdlltxt && cqb=1

  # NEGATIVE: no client-download button. settings.phvalheimClientURL is ONE url and its
  # default has been a Windows .exe since dbUpdate_2.31, so on Linux or macOS that button
  # handed the player the wrong installer. Dropped on Brian's call; this stops it coming back
  # by accident. Checks the dll's string table, so it fails whether the button is restored in
  # the Companion or the url is put back into the manifest.
  cqc=0; grep -aqF -- "Get the app" $zdlltxt && cqc=1
  cqd=$(awk '/^function writeClientManifest\(\)/,/^}/' $zfun | grep -c 'clientUrl=')

  echo "2.53 client manifest: minVersion const=$cpu (want 1)  writer=$cpv (want 1)  written before zip=$cpw (want 1)  password in manifest=$cpx (want 0)  dll reads it=$cpz (want 1)  dll has the notice=$cqa (want 1)  dll has the off switch=$cqb (want 1)  dll says 'out of date'=$cpy (want 0)  download button=$cqc (want 0)  clientUrl in manifest=$cqd (want 0)"

  # cqe..cqh -- the dialog's chrome, and the reopen button that reaches it.
  #
  # All four read the DLL IN THE IMAGE, which is the only copy that matters: the Companion is
  # built in a separate repo and COPIED into container/games/valheim/custom_plugins, so a
  # rebuilt dll that was never copied across leaves the server image shipping the old one. That
  # is not hypothetical -- test-client-manifest.sh failed on exactly that this release.
  #
  # cqe is a NEGATIVE now, and it is the most important marker in this block.
  #
  # PhValheimPanelBackdrop was PanelSkin's inserted background quad. PanelSkin found the panel's
  # art by taking the largest Image under the popup, which is a FULL-SCREEN overlay -- so it
  # shipped a full-screen box with a cyan border and no text, and Brian's verdict was "much
  # worse". It is reverted. This marker fails the build if it comes back, because the next
  # attempt must target the panel's background by NAME against the tree PanelTree now logs,
  # not by guessing at sizes again.
  cqe=0; grep -aqF -- "PhValheimPanelBackdrop" $zdlltxt && cqe=1

  # cqf is the one with teeth. The reopen button drew and never received a click for four
  # rounds, and then the native replacement silently failed to be created at all because its
  # one route to a template was a single reflected field read. This is the fallback route's own
  # message, so it can only be present if FindTemplate is still in the dll.
  cqf=0; grep -aqF -- "no usable template anywhere" $zdlltxt && cqf=1

  # cqg: the palette is PhValheim's. Anchored on --text-primary, the body prose colour, which
  # is what survived the reskin revert -- the panel's own --bg-primary is deliberately gone
  # (see cqe). Theme.cs is the only place a hex lives, so this fails if that file is bypassed.
  cqg=0; grep -aqF -- "#f1f5f9" $zdlltxt && cqg=1

  # cqh is a NEGATIVE, and it is the retired-colour control that already caught two sites this
  # release. #E8D9A0 was the Valheim-parchment cream the dialog used before the theming pass;
  # present again means something reintroduced a second palette, and the one that renders is
  # whichever the code happens to read.
  cqh=0; grep -aqF -- "#E8D9A0" $zdlltxt && cqh=1

  # cqi: the panel tree must be REPORTED. The reskin is reverted, so the only thing standing
  # between the next attempt and another full-screen box is knowing the real Image tree.
  cqi=0; grep -aqF -- "PhValheim panel tree:" $zdlltxt && cqi=1

  # cqj: the reopen button's predicate must be the PURE, TESTABLE one.
  #
  # The button failed on a real client four times. The cause was one term in an inline
  # expression -- `&& !_shown` -- which was always false after a close, so MenuButton.Ensure was
  # never called once. The IL reachability test could not see it: the call was there, the branch
  # was not. WantsReopenButton exists so a truth table can drive the decision directly, and its
  # presence in the image is what guarantees the decision is still testable.
  cqj=0; grep -aqF -- "WantsReopenButton" $zdlltxt && cqj=1

  # cqk: the cloned menu button must DISABLE THE HANDLER IT INHERITED.
  #
  # The clone is a copy of a live Valheim menu button, and Brian reported that clicking it took
  # him to character selection -- it was running Valheim's handler as well as ours. The old code
  # called onClick.RemoveAllListeners(), and an IL check asserting that call PASSED the whole
  # time: RemoveAllListeners clears only RUNTIME listeners, while Valheim's are PERSISTENT ones
  # serialized in the prefab. Present was not effective.
  #
  # SetPersistentListenerState is the only runtime way to switch those off, so its presence in
  # the image is the thing worth gating on.
  cqk=0; grep -aqF -- "SetPersistentListenerState" $zdlltxt && cqk=1

  # cql: the menu entry's two-colour label. Magenta is Brian's explicit choice and is NOT in the
  # stylesheet, so the palette drift check cannot cover it -- this is what does.
  cql=0; grep -aqF -- "#ff00ff" $zdlltxt && cql=1

  # cqm: the per-frame guards must be PREDICATES, not inline expressions.
  #
  # MenuButton.Ensure runs on every Update. The build before this one logged on every failure
  # exit, which is ~60 LogWarning calls a second for as long as the main menu is open -- a
  # diagnostic that became an unbounded allocation, in the build Brian saw his client run out
  # of memory on. ShouldGiveUp and LabelNeedsApplying exist so a truth table can drive those
  # two decisions; the IL checks written against the inline versions were NON-ORACLES that
  # passed with the bug reinstated.
  cqm=0; grep -aqF -- "ShouldGiveUp" $zdlltxt && grep -aqF -- "LabelNeedsApplying" $zdlltxt && cqm=1

  # cqn: the main-menu entry reads "Connect: <world>", Brian's wording, in BOTH modes.
  #
  # Needs its own marker because the label test lives in renderDialog, which runs against the
  # companion repo's build output -- not against the dll this image ships. The two are a COPY
  # apart, and that seam has already bitten once this release.
  #
  # The negative half matters as much: "PhValheim: " was the old prefix and "Connect to " the
  # old payload-mode variant, and a half-applied rename would leave the two routes to the same
  # button calling it different things.
  cqn=0; grep -aqF -- "Connect:" $zdlltxt && ! grep -aqF -- "PhValheim: " $zdlltxt && ! grep -aqF -- "Connect to " $zdlltxt && cqn=1

  echo "2.53 dialog chrome: inserted backdrop=$cqe (want 0)  button fallback route=$cqf (want 1)  text-primary=$cqg (want 1)  retired cream=$cqh (want 0)  panel tree logged=$cqi (want 1)  testable button predicate=$cqj (want 1)  inherited handler off=$cqk (want 1)  magenta label=$cql (want 1)  per-frame guards=$cqm (want 1)  Connect: label=$cqn (want 1)"

  # cqo-cqs -- the download menu offers PUBLISHED releases only.
  #
  # getGitReleases() read git TAGS, and a GitHub pre-release creates a tag, so
  # the 2.0.14 pre-release was offered to every player on a live server while
  # 2.0.13 was still the published release. "Is it published?" was asked nowhere.
  #
  # cqo/cqp are NEGATIVES on the old mechanism. Checking only that the API is
  # called would pass on a file that still had the tag reader sitting in it, one
  # edit from coming back.
  zgit=/opt/stateless/nginx/www/includes/git.php
  zdlbtn=/opt/stateless/nginx/www/includes/clientDownloadButton.php
  # Comment lines are stripped first. git.php documents the old command verbatim
  # so the next reader knows what was wrong with it, and a raw count therefore
  # reads 1 and fails the build on its own explanation. Predicted locally before
  # building, which is the only reason this was caught.
  zgitcode=$(grep -v '^[[:space:]]*\(//\|/\*\|\*\)' $zgit)
  cqo=$(printf '%s\n' "$zgitcode" | grep -c 'ls-remote')
  cqp=$(printf '%s\n' "$zgitcode" | grep -c 'shell_exec')
  cqq=$(grep -c 'api\.github\.com/repos/' $zgit)
  # BOTH flags, and anchored on the subscript so a comment naming them is not
  # enough: prose about prerelease filtering kept this green once already in the
  # test file, and the same trap applies here.
  cqr=0; grep -qE "\\\$r\['draft'\]" $zgit && grep -qE "\\\$r\['prerelease'\]" $zgit && cqr=1
  # The empty-state row. Returning no versions is correct when nothing is
  # published or the lookup failed; rendering a blank popover reads as a broken
  # page, and that is indistinguishable from a crash to a player.
  cqs=$(grep -c 'No published release is available right now' $zdlbtn)

  echo "2.53 download source: ls-remote gone=$cqo (want 0)  shell_exec gone=$cqp (want 0)  releases API called=$cqq (want 1)  draft+prerelease filtered=$cqr (want 1)  empty state explained=$cqs (want 1)"

  # ---- 2.54 -------------------------------------------------------------------------------
  #
  # v54a -- NEGATIVE, tree-wide: NO launch string anywhere may carry the "hammertime" literal.
  #
  # This is the whole of 2.54. 2.53 decoupled access control from world type and gave every
  # modded world a real password, and it fixed the launch-string password in two of the THREE
  # callers of phvBuildLaunchString(). The one it missed -- getWorldsJson() in adminAPI.php --
  # is the admin dashboard's 5-second poll, which redraws the world table and rewrites every
  # launchHref. So the Launch button was correct when the page loaded and wrong from the first
  # refresh onwards: the Companion pre-filled "hammertime", Valheim rejected the handshake with
  # NO prompt shown (the Companion had already answered it), and the operator saw "wrong
  # password" on a world they were a citizen of. Reported by an operator on 2.53's release day.
  #
  # Why this marker is shaped differently from cpd/cpe. Those name two files, and a
  # count-the-known-sites check cannot see a site nobody counted -- both of them read 0 on the
  # build that shipped the bug, and so did the repo's CLAUDE.md, which enumerated the same two.
  # This one greps the whole SERVED tree, so a fourth caller cannot be added without tripping
  # it. Vendor is excluded: third-party code never builds a launch string.
  #
  # Both spellings are matched, because the fix has two ways to regress: the ternary coming
  # back, and the literal being passed straight into the builder by a new caller.
  #
  # PROVEN AS AN ORACLE BEFORE SHIPPING, which is the only reason it is trusted: run against
  # `git show HEAD~:container/nginx/www/admin/adminAPI.php` it reads 1, and against the fix it
  # reads 0. A negative marker that was never shown to fire is indistinguishable from one that
  # cannot.
  v54a=$(grep -rE --include=*.php '\$password *= *\$vanilla *\?|phvBuildLaunchString\([^)]*hammertime' \
           /opt/stateless/nginx/www 2>/dev/null | grep -vc '/vendor/')

  # v54b -- POSITIVE: the fixed caller actually sends the real password. The negative above
  # only proves the literal is gone; deleting the line entirely would also satisfy it, and
  # that would send an EMPTY password -- the same wrong-password failure with a different
  # cause. Anchored inside getWorldsJson() by requiring all three callers to read the column.
  # -F, not -E: the line is full of regex metacharacters ($ [ ] ? ") and every one of them
  # would need escaping twice over -- once for the heredoc-written payload and once for grep.
  # A fixed string cannot be got wrong, and this marker has nothing to match loosely.
  v54b=$(grep -cF "\$password = \$row['password'] ?: \"\";" /opt/stateless/nginx/www/admin/adminAPI.php)
  v54c=$(grep -cF "\$password = \$row['password'] ?: \"\";" $zidx)

  echo "2.54 hammertime: ANY caller tree-wide=$v54a (want 0, read 1 in adminAPI.php on 2.53)  adminAPI real password=$v54b (want 1)  index real password=$v54c (want 1)"

  # NEGATIVE: MaxModsListed must be GONE. It was a cap on the NUMBER of mods listed, and a
  # count cap cannot hold a height budget -- twelve short names and twelve long ones are the
  # same count and a very different number of rendered lines. That is precisely how the body
  # overflowed. The replacement caps by character width instead (ModLineBudgetChars).
  #
  # Chosen because it is unmatchable by anything legitimate: no other identifier contains it,
  # unlike a bullet or a stray "   . " pattern, which would match half the assembly and make
  # the marker fire on a correct build.
  cnt=0; grep -aqF -- "MaxModsListed" $zdlltxt && cnt=1

  # NEGATIVE: SetServerToJoin must NOT appear. It is the wrong door -- it writes m_joinServer,
  # which OnCharacterStart then overwrites from m_queuedJoinServer, so the player would pick a
  # character and land in the world list with no error. Reading the IL is what found that;
  # this marker is what stops it being "fixed" back. Checked against the NUL-stripped text so
  # it is a real negative and not a grep that could never have matched anyway.
  cnh=0; grep -aq "SetServerToJoin" $zdlltxt && cnh=1

  # The flag, re-anchored after the real-client smoke test passed on 2026-10-01.
  #
  # These two markers previously wanted the OPPOSITE: marker present (1) and the flag at 0.
  # That was correct while the connect path was written but unproven. Flipping the flag without
  # moving them would have failed the build -- which is the point of them -- so they are
  # updated to the new reality rather than deleted. The pending marker must now be GONE and the
  # flag must be 1; either one drifting back means QuickConnect is being installed again, or
  # the declaration and the flag have fallen out of step.
  cni=$(grep -c "COMPANION CONNECT PENDING SMOKE TEST" $zconf)
  cnj=$(grep -c '^companionProvidesConnect="1"' $zconf)

  # The mod picker blocker. `var neededDeps = {}` is declared inside rebuildTables(), and
  # destinationCell() is a SIBLING function, not a nested one -- so reading it there threw
  # ReferenceError. Only the UNCHECKED branch reads it, and a catalogue of thousands of mods is
  # almost entirely unchecked, so the first row threw, the exception escaped the AJAX success
  # handler, and the picker's spinner span forever. World creation and editing were both dead.
  #
  # Nothing cheap could see it: php -l is clean because it is a runtime error, node --check is
  # clean on the source AND the served page, and the admin API answered valid JSON in 500 ms.
  # So it gets pinned here. The NEGATIVE is the one that matters -- the two-argument definition
  # must be GONE, not merely accompanied by a three-argument one, since a stray leftover copy
  # would shadow or replace the fixed one depending on source order.
  zpa=$(grep -c "function destinationCell(uuid, isChecked, neededDeps)" /opt/stateless/nginx/www/admin/new_world.php /opt/stateless/nginx/www/admin/edit_world.php | awk -F: '{s+=$2} END{print s}')
  zpb=$(grep -c "function destinationCell(uuid, isChecked)" /opt/stateless/nginx/www/admin/new_world.php /opt/stateless/nginx/www/admin/edit_world.php | awk -F: '{s+=$2} END{print s}')
  # And the guarded read inside it. Passing the argument but dereferencing it unguarded would
  # throw TypeError on any caller that omitted it -- a different exception in the same place,
  # with the same spinner.
  zpc=$(grep -c "if (neededDeps && neededDeps\[uuid\])" /opt/stateless/nginx/www/admin/new_world.php /opt/stateless/nginx/www/admin/edit_world.php | awk -F: '{s+=$2} END{print s}')

  # The admin UI showed no join code for a VANILLA crossplay world.
  #
  # getVanillaJoinInfo() returns href = NULL for one permanently and by design -- there is no
  # address and no Companion (design doc section 13). The launch cell branched on href first and
  # rendered "starting..." for the NULL case, so the code never appeared, while the modded world
  # in the row above showed its code fine. The code is the ONLY way into a vanilla crossplay
  # world, so this was the one thing that branch must not hide.
  #
  # BOTH files, because the server renders the row once and the 5s poll REPLACES it: a branch
  # present in only one of them is a chip that appears and then vanishes seconds later.
  # The WAITING state keeps the Launch affordance in place, disabled, rather than swapping in a
  # differently-worded control. A vanilla crossplay world that briefly had no Launch button at
  # all is what Brian reported twice; a label that changes out from under the operator reads as
  # the button having disappeared. Both render paths say "Launch" in every running case now, so
  # the marker counts the PENDING CHIP instead -- 3: two PHP waiting branches (vanilla and
  # modded) plus the single shared JS chip builder, which is why it is 3 and not 4. The old "join by code" label is gone, which zjf asserts.
  zja=$(grep -c "code waiting" /opt/stateless/nginx/www/admin/index.php)
  # NEGATIVE: the old label must not come back. It is the shape of the bug, not a style choice.
  zjf=$(grep -c "join by code" /opt/stateless/nginx/www/admin/index.php)
  # The shared JS chip builder. Three call sites now go through it so they cannot disagree about
  # what a present vs absent code looks like.
  zjb=$(grep -c "function joinCodeChipHtml" /opt/stateless/nginx/www/admin/index.php)
  # NEGATIVE: the no-href branch must no longer be an unconditional "starting...". If this is 0
  # the branch has been collapsed back and vanilla crossplay worlds are hiding their code again.
  # The array subscript sits between the key and the operator, so the literal is
  # launchJoinCode'] !== NULL -- a dot stands in for the quote because a bare apostrophe here
  # is still legal but needlessly hard to read. Two occurrences: the no-href branch this fix
  # added, and the pre-existing modded-crossplay branch.
  zjc=$(grep -c "launchJoinCode.. !== NULL" /opt/stateless/nginx/www/admin/index.php)

  echo "2.53 ADMIN JOIN CODE NEGATIVE: old join-by-code label=$zjf (want 0)"
  echo "2.53 admin join code (vanilla crossplay): pending chips=$zja (want 3)  shared chip fn=$zjb (want 1)  guarded branch=$zjc (want 2)"

  echo "2.53 PICKER BLOCKER NEGATIVES: two-arg destinationCell still present=$zpb (want 0)"
  echo "2.53 picker blocker: neededDeps passed in=$zpa (want 2)  guarded read=$zpc (want 2)"

  echo "2.53 COMPANION CONNECT NEGATIVES: SetServerToJoin in dll=$cnh (want 0)"
  echo "2.53 companion connect dll: payload=$cna (want 1)  flow=$cnb (want 1)  dialog=$cnc (want 1)  argname=$cnd (want 1)"
  echo "2.53 companion connect reflection: ProceedJoinRequest=$cne (want 1)  yesText=$cnf (want 1)  bodyText=$cnk (want 1)  dll over 30k=$cng (want 1)"
  echo "2.53 companion ip:port join: pre-resolve=$cnn (want 1)  coroutine=$cno (want 1)  menu-return watchdog=$cnp (want 1)"
  echo "2.53 DIALOG LAYOUT NEGATIVES: MaxModsListed count-cap still present=$cnt (want 0)"
  echo "2.53 dialog layout: align tag=$cnq (want 1)  column stop=$cnr (want 1)  testable seam=$cns (want 1)"
  echo "2.53 dialog UX: scrolling mod list=$cnu (want 1)  failure notice=$cnv (want 1)  bigger panel=$cnw (want 1)"
  echo "2.53 dialog UX: list-mode budget=$cnx (want 1)  anchored list layout=$cny (want 1)"
  echo "2.53 COMPANION CONNECT NEGATIVES: pending marker still present=$cni (want 0)"
  echo "2.53 companion connect gating: flag flipped to 1=$cnj (want 1)"
  echo "2.53 JOIN CODE NEGATIVES: narrow registered-only regex still present=$cnm (want 0)"
  echo "2.53 join code reader: any-mention regex=$cnl (want 1)"
  echo "2.53 quickconnect retirement: flag col=$qca (want >0)  owner-scoped delete=$qcb (want 2)  one-shot set=$qcc (want 1)"

  echo "2.53 picker (both pages): destSet=$czp (want 2)  column=$czq (want 2)  handler=$czr (want 2)  unsortable=$czs (want 2)  flags sent=$czt (want 2)"
  echo "2.53 picker PHP: selection reads cols=$czu (want 1)  save writes cols=$czv (want 1)  absent means both=$czw (want 1)"

  echo "2.53 QC RETIREMENT NEGATIVES: in requiredMods=$za (want 0)  gated on server version=$zj (want 0)  self-gating writer=$zm (want 0)"
  echo "2.53 QC retirement: legacy fallback=$zb (want 1)  connect flag=$zd (want 1)  companion dll in image=$ze (want 1)"
  echo "2.53 BUNDLING NEGATIVES: companion in requiredMods=$zc (want 0)  versionAtLeast alive=$zf (want 0)  newtonsoft shipped=$zj (want 0)"
  echo "2.53 bundling: companionSupportsConnect=$zg (want 1)  installSystemPlugins installs it=$zh (want 1)  hard exit if missing=$zi (want 1)"
  echo "2.53 call sites gated: engine=$zk (want 1)  importWorld=$zl (want 1)"
  echo "2.53 notice sites: migration=$zn (want 4)  puller ?? 1=$zo (want 1)  markup ?? 1=$zp (want 1)  dismiss case=$zq (want 1)  dismiss call=$zr (want 1)"
  echo "2.53 notice: seeding nested=$zs (want 1)  stop warning=$zt (want 1)"

  echo "2.53 HEADLINE NEGATIVES: argv gate gone=$ya (want 0)  refusal notice gone=$yb (want 0)"
  echo "2.53 HEADLINE NEGATIVES: api force-off gone=$yg (want 0)  gated setCrossplay gone=$yh (want 0)"
  echo "2.53 startWorld: console caveat=$yc (want 1)  running-options unindented=$yd (want 1) indented=$ye (want 0)"
  echo "2.53 startWorld blast radius: old vanilla-only listing gate gone=$yf (want 0, was 1 before access control was decoupled)"
  echo "2.53 api: ungated setCrossplay=$yi (want 1)"
  echo "2.53 launch: getModdedJoinInfo def=$yj (want 1)  admin call sites=$yk/$yl (want 1/1)"
  echo "2.53 launch NEGATIVES: inline modded literal gone=$ym/$yn (want 0/0)"
  echo "2.53 launch: modded href unconditional guard=$yo (want 1)"
  echo "2.53 UI NEGATIVES: row display-gate=$yp untick=$yq payload isVanilla-AND=$yr (want 0/0/0)"
  echo "2.53 disclaimers: warning el index/new=$ys2/$yt (want 2/2)  sync fn=$yu/$yv (want 4/3)"
  echo "2.53 styles: join-code-chip=$yw (want 1)  pv-callout=$yx (want 1)"
  echo "2.53 public card: joincode row=$yy (want 3)  isPlayFab=$yz (want 1)  poll uses it=$yaa (want 1)"
  echo "2.53 public NEGATIVE: vanilla-gated isCrossplay gone=$yab (want 0)  api modded block=$yac (want 1)"
  echo "2.53 whatsnew entry=$yad (want 1)"

  echo "2.46 world state: helper=$na/$nb (want 1/1)  calls ctx=$nc actions=$nd diag=$ne (want 5/3/2)  stateText=$ni (want 3)"
  echo "2.46 world state NEGATIVES: stale status reads w=$nf r=$ng row=$nh (want 0/0/0)"
  echo "2.45 openai negotiation: completion_tokens=$is reasoning=$ja loops=$jc (want >0)  stream err body=$it/$iu (want 1/1)"
  echo "2.45 openai negotiation: retry closures=$jb (want 2)"
  echo "2.45 wizard: kind-change=$jd/$je presets=$jf/$jg (want >0 each)"
  echo "2.45 ollama removal: kind=$jh adapter=$ji (want 0/0)  migration: convert=$jj legacy=$jk (want >0/1)"
  echo "2.45 ollama notice: migration=$jl reader=$jm modal=$jn dismiss=$jo (want >0 each)"
  echo "2.45 model picker: js=$iv css=$iw  stars: toggle=$ix css=$iy stopProp=$iz (want >0 each)"
  echo "2.45 hugin: node=$ih partial=$ip ask-btn=$iq no-js-artwork=$ir strip=$ii phrases=$ij header=$ik css rules=$il flap=$im reduced-motion=$in_ timer-clear=$io"
  echo "2.45 stopped-world: scan status=$ib restart scoped=$ic persona=$id live state=$ie (want 1 each)"
  echo "2.45 trace layout: column rules=$if_ (want >0)  break-all left=$ig (want 0)"
  echo "2.45 wizard model-before-test=$hx (want 1)  auto-picks=$hy (want 0)  discovery endpoint=$hz (want 1)  aiLog=$ia (want 1)"
  echo "2.45 new files=$ha (want 4)  migration executable=$hb (want 1)"
  echo "2.45 dbUpdater reports unrunnable=$hv (want 1)  invokes via bash=$hw (want 1)"
  echo "2.45 old dispatcher gone=$hc (want 0)  model tables gone=$hd (want 0)  ollama fn gone=$he (want 0)"
  echo "2.45 model ids in AI sources=$hf (want 0)"
  echo "2.45 discovery: native ollama=$hg (want 0)  gemini=$hh generateContent filter=$hi (want >0)"
  echo "2.45 adminAPI includes: providers=$hj context=$hk (want 1 each)"
  echo "2.45 legacy readers: analytics old=$hl (want 0) new=$hm (want >0)  setup fields gone=$hn (want 0)  aiKeys array gone=$ho (want 0)"
  echo "2.45 ui: stream=$hp wizard=$hq diag css=$hr wiz css=$hs zindex=$ht (want >0 each)"
  echo "2.45 whatsnew entry=$hu (want >0)"

  # On failure, NAME the marker. The gate below is one ~190-line && chain, so a bare
  # "IMAGE VERIFY FAILED" says only that one of ~400 conditions is off, and finding which one
  # meant hand-diffing every "(want N)" in the log against its value -- which I have now done
  # twice. This re-reads the gate out of this very script ($0, the mounted payload) and
  # re-evaluates each condition on its own, so the failure reports itself.
  #
  # It is a DIAGNOSTIC, not the gate: it never decides the exit status, and if its parsing
  # misses a form the chain still fails correctly. Handles the two shapes in use, [ "$x" = "y" ]
  # and [ "$x" -gt y ], including a right-hand side that is itself a variable.
  #
  # ---- 2.55: the mod config editor -------------------------------------------------
  #
  # Apostrophes are safe here (quoted heredoc written to a file since 2026-10-01), and several
  # appear below. What is still NOT safe is a bare "$" inside a double-quoted grep pattern --
  # sh expands it before grep sees it -- so engine call sites are matched by name only and the
  # dot-for-quote style is kept where a pattern needs a literal quote.
  #
  # The release is mostly ADDITIVE, so most of these are positives. The three that actually
  # decide the feature are v55g, v55i and v55n, and all three are shaped to fail:
  #
  #   v55g  ORDERING, which no presence check can see. materialiseModConfigs must sit BETWEEN
  #         installCustomModsConfigsPatchers and packageClient in the update branch. Before the
  #         copy, custom_configs/ would overwrite the operator's overrides; after packageClient,
  #         a client-destined value ships one update late. The marker walks the file and reports
  #         whether it saw the call before reaching packageClient, so a correctly-present call
  #         in the WRONG place still fails.
  #   v55i  the legacy import must skip a value equal to its documented default. Without that
  #         branch an imported world -- importWorld.sh copies its whole config tree into
  #         custom_configs/ -- is frozen at its import-time defaults permanently. Anchored on
  #         the comparison itself, not on a comment about it.
  #   v55n  NEGATIVE, and deliberately asymmetric: new_world.php must NOT gain the Config
  #         column. A world that does not exist yet has no config files and no world_mods rows
  #         to attribute them to. This pins the asymmetry so a later "the two pages should
  #         match" tidy-up is caught here rather than shipping a button that opens nothing.
  v55a=$(grep -c "CREATE TABLE mod_config_overrides" /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)
  # All THREE identity columns case-sensitive, counted as 3 rather than ">0": under the default
  # ai_ci collation the unique key collapses Enabled and enabled into one row, so an operator
  # sets one setting and watches a different one change. Same hazard as 2.43's mods.owner/name.
  # DISTINCT column names, not a line count. This counted lines until mod_config_shapes added
  # a second `cfg_file ... as_cs` declaration and it read 4 against a want of 3 -- while the
  # thing it checks was still perfectly true. Worse, a bare count of 4 would then be satisfied
  # by one of the three LOSING its collation and the new table declaring two, which is the
  # mixed-collation join error this marker exists to prevent. Deduplicating by name makes the
  # answer "all three override key columns are case-sensitive", whatever else declares them.
  v55b=$(grep -oE "(cfg_file|section|ckey) +VARCHAR\([0-9]+\) COLLATE utf8mb4_0900_as_cs" /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh | awk '{print $1}' | sort -u | wc -l)
  # The +x trap: dbUpdate_2.45.sh shipped non-executable and its tables were never created.
  v55c=$(test -x /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh && echo 1 || echo 0)
  v55d=$(test -x /opt/stateless/engine/tools/modConfigs.py && echo 1 || echo 0)
  # The rewriter must capture the whitespace on BOTH sides of the = . Without presep it
  # reformatted every overridden line (Weird   =    7 became Weird=    99) -- harmless to
  # BepInEx, invisible to any functional test, and it made the file stop matching the mod's own
  # output on exactly the lines the operator touched.
  v55e=$(grep -c "P<presep>" /opt/stateless/engine/tools/modConfigs.py)
  v55f=$(grep -c "group(.presep.)" /opt/stateless/engine/tools/modConfigs.py)
  # Anchored on CALL LINES -- leading whitespace, the name, then a space and a quote -- not on
  # any occurrence of the names. The first cut matched bare names and read 0 against a tree
  # that was correct, because the comment block above the materialise call mentions
  # packageClient() by name and awk reached that comment first. RELEASING.md says to check the
  # probe before believing the image is broken; this is that case, and counting a word that
  # also appears in a nearby comment is the exact failure it warns about.
  v55g=$(awk '/^[ \t]*installCustomModsConfigsPatchers "/{f=1} f && /^[ \t]*materialiseModConfigs "/{m=1} f && /^[ \t]*packageClient "/{print (m?1:0); exit}' /opt/stateless/engine/phvalheim)
  # THREE call sites now: the start branch, the update branch, and 2.55's repackage branch.
  # Any one missing is a real half-shipped state -- update-only means a saved setting does
  # nothing until a full rebuild, start-only means it never reaches the client payload, and
  # without the repackage call Apply to players ships the previous generation's config.
  #
  # Anchored on the CALL, not the bare name. As a bare name this counted 4 against a want of 2
  # the moment the repackage branch added one call and one comment that mentions the function
  # -- the same way v55g's own comment warns that matching a name a comment also contains is
  # exactly the failure it exists to prevent. v55ak asserts the identical count, deliberately:
  # if one of the two is ever loosened the other still holds the line.
  v55h=$(grep -cE '^[[:space:]]*materialiseModConfigs "' /opt/stateless/engine/phvalheim)
  v55i=$(grep -c 'e\["value"\] == e\["default"\]' /opt/stateless/engine/tools/modConfigs.py)
  # The loader config and the engine's seed file, excluded by name. 2.49 swept BepInEx.cfg and
  # silenced the world log and the client console together; the seed decides the world's MAP.
  v55j=$(grep -c 'EXCLUDED_FILES = {"BepInEx.cfg", "ZeroBandwidth.CustomSeed.cfg", "quick_connect_servers.cfg"}' /opt/stateless/engine/tools/modConfigs.py)
  # A key that is not already in the file must still be REPORTED, not silently swallowed.
  #
  # RE-ANCHORED by the 2.55 fix. This read "orphans.append" and asserted the opposite thing --
  # that such a key was refused rather than written -- which was the bug. The concept is now
  # "missing" (collected, then injected), and the assertion that survives is that the list is
  # still built at all: a version that quietly dropped unmatched keys would report success
  # while applying nothing, which is exactly the failure mode that shipped.
  v55k=$(grep -c "missing.append(ov)" /opt/stateless/engine/tools/modConfigs.py)
  v55l=$(grep -cE "case .(getModConfigs|getModConfigSummary|saveModConfigs|resetModConfigFile|diffPastedModConfig).:" /opt/stateless/nginx/www/admin/adminAPI.php)
  v55m=$(grep -c "includes/modconfigs.php" /opt/stateless/nginx/www/admin/adminAPI.php)
  v55n=$(grep -c "configCell" /opt/stateless/nginx/www/admin/new_world.php)
  v55o=$(grep -c "configCell" /opt/stateless/nginx/www/admin/edit_world.php)
  # The DataTables column count. The row builder now pushes 7 cells, so a columns array left at
  # 6 throws on draw and the whole mod picker renders empty -- which looks like the catalogue
  # failed to load, not like a column was forgotten.
  v55p=$(grep -c "orderable: false, targets: \[0, 5, 6\]" /opt/stateless/nginx/www/admin/edit_world.php)
  v55q=$(grep -c "title: .Config." /opt/stateless/nginx/www/admin/edit_world.php)
  # The third state. An empty entry list must not render as "all defaults".
  v55r=$(grep -c "No mod configs have been generated yet" /opt/stateless/nginx/www/admin/world_configs.php)
  # The file browser guard: definition AND call, so a defined-but-never-called guard fails.
  v55s=$(grep -c "fm_phv_config_owned_path" /opt/stateless/nginx/www/admin/fileBrowser.php)
  v55t=$(grep -c "'2.55' =>" /opt/stateless/nginx/www/includes/whatsnew.php)
  # The UI must call only the no-database parse modes. php-fpm runs as phvalheim and reaches
  # the DB as phvalheim_user, while the root-only modes speak to mysql as -uroot. NEGATIVE, and
  # scanned over the WHOLE served tree rather than per-file, so a new page cannot reintroduce
  # one unnoticed.
  #
  # Anchored on the INVOCATION form -- the tool constant concatenated with a quoted argument
  # string -- and not on the flag names alone. The first cut read 1 against a correct tree
  # because modconfigs.php's own header comment names those three modes while explaining why it
  # does not call them. A marker that fires on the documentation of a rule instead of on a
  # breach of it is worse than no marker: it trains you to relax the number.
  v55u=$(grep -rcE "MODCONFIG_TOOL *\. *.[^\"']*--(materialise|import-legacy|discover)" /opt/stateless/nginx/www/ 2>/dev/null | grep -vc ":0\$")
  echo "2.55 migration: table=$v55a (want 1)  as_cs columns=$v55b (want 3)  migration +x=$v55c (want 1)  tool +x=$v55d (want 1)"
  echo "2.55 rewriter: presep captured=$v55e (want 1)  presep used=$v55f (want 1)  orphan reported=$v55k (want 1)"
  echo "2.55 ORDERING materialise between install and packageClient=$v55g (want 1)  engine call sites=$v55h (want 3)"
  echo "2.55 import diffs against documented default=$v55i (want 1)  loader+seed excluded=$v55j (want 1)"
  echo "2.55 api cases=$v55l (want 5)  include=$v55m (want 1)  whatsnew=$v55t (want 1)"
  echo "2.55 picker: configCell in edit_world=$v55o (want 2)  columnDefs 0,5,6=$v55p (want 1)  Config header=$v55q (want 1)"
  echo "2.55 NEGATIVES: configCell in new_world=$v55n (want 0)  root-only tool modes in served PHP=$v55u (want 0)"
  echo "2.55 not-generated state=$v55r (want 1)  fileBrowser guard def+call=$v55s (want 2)"

  # ---- 2.55 FIX: the materialiser must CREATE and INJECT ----------------------------
  #
  # These belong to 2.55 and sit in its block, but they are listed apart because they assert
  # the fix for a bug the first 2.55 image shipped with: materialise only rewrote files that
  # already existed. On a world UPDATE the purge has just emptied BepInEx/config and almost no
  # mod ships a config/ in its zip, so there was nothing to rewrite and every override was
  # inert -- the live log read "0 applied, 78 not applicable".
  #
  # v55w is the one that matters most. The bug was caused by a CLAIM written into a comment
  # ("an injected key is ignored on load and deleted on the next write") which is false --
  # BepInEx adopts a stored value when the plugin binds the key, which is exactly how the
  # pre-2.55 custom_configs/ copy worked. Asserting the sentence is GONE stops the rule being
  # reasoned back into existence from its own justification.
  v55v=$(grep -c "def render_new_cfg" /opt/stateless/engine/tools/modConfigs.py)
  v55w=$(grep -c "ignored on load and deleted on the next write" /opt/stateless/engine/tools/modConfigs.py)
  # The symptom string itself. While this log line exists, the refusal path still exists.
  v55x=$(grep -c "not applied" /opt/stateless/engine/tools/modConfigs.py)
  v55y=$(grep -c "the mod had not written it yet" /opt/stateless/engine/tools/modConfigs.py)
  # The apply-point wording. "Restart the world to apply" alone is wrong for a client-side mod:
  # its config rides in the payload zip, which only packageClient() rebuilds, on UPDATE only.
  # Anchored on the MARKUP, not the bare sentence. The plain phrase "rebuilds the client
  # payload" also appears in this page's own JS comment explaining applyToPlayers(), so the
  # marker counted 2 and the gate wanting 1 failed a correct tree. A pattern carrying <b> tags
  # cannot be satisfied by a code comment.
  # 2.56 renamed the button to "Save & apply to players" because it now saves first, so this
  # sentence was reworded with it. Still anchored on the MARKUP for the reason above.
  v55z=$(grep -c "<b>Save &amp; apply to players</b> to send enabled client settings" /opt/stateless/nginx/www/admin/world_configs.php)
  v55aa=$(grep -c "apply to players for client changes" /opt/stateless/nginx/www/includes/modconfigs.php)
  # The overflow fix: a grid item defaults to min-width:auto and refuses to shrink below its
  # content, so one long documented default pushed the row outside the card.
  v55ab=$(grep -c "cfg-entry > div { min-width: 0; }" /opt/stateless/nginx/www/admin/world_configs.php)
  echo "2.55 FIX create path=$v55v (want 1)  create log=$v55y (want 1)"
  echo "2.55 FIX NEGATIVES: wrong-claim comment gone=$v55w (want 0)  refusal log gone=$v55x (want 0)"
  echo "2.55 FIX wording: page caveat=$v55z (want 1)  save note=$v55aa (want 1)  overflow css=$v55ab (want 1)"

  # ---- 2.55: the config-only payload and the repackage mode -----------------------------
  #
  # Why this block exists at all: a config change used to need a full world UPDATE -- stop,
  # steamcmd validate, purge both BepInEx trees, re-download every mod -- to move ~80 KB of
  # config, and every player then re-downloaded the whole 573 MB payload. These markers pin the
  # two halves of the fix: a second small archive beside the big one, and a mode that rebuilds
  # the payload without stopping the world.

  # The schema. Guarded by addColumn's own DESCRIBE check, so it is safe on a server that
  # already ran an earlier revision of this migration.
  v55ac=$(grep -c "addColumn worlds config_md5" /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)

  # The archive builder and its checksum setter, matched on the DEFINITION -- never the bare
  # name, which comments also contain. That is how v55h came to count 4 against a want of 2.
  v55ad=$(grep -c "^function packageClientConfig()" /opt/stateless/engine/includes/0-functions.sh)
  v55ae=$(grep -c "^function setConfigMD5 ()" /opt/stateless/engine/includes/0-functions.sh)

  # Scoped to BepInEx/config. A glob that matched ./BepInEx instead would still produce a
  # working archive -- just one as big as the payload, which defeats the entire release.
  v55af=$(grep -c 'zip -q -r "$tmpZip" ./BepInEx/config' /opt/stateless/engine/includes/0-functions.sh)

  # Temp-then-move. `rm -f` followed by `zip` destroys the last good archive the moment zip
  # fails, and the stored checksum then names a file that is not there, so every client asks
  # for a 404 instead of falling back to the full payload.
  v55ag=$(grep -c 'mv -f "$tmpZip" "$zipPath"' /opt/stateless/engine/includes/0-functions.sh)

  # Built inside packageClient, from the same staging tree in the same pass -- both checksums
  # must describe ONE generation of the tree.
  v55ah=$(grep -cE '^[[:space:]]*packageClientConfig "\$worldName"' /opt/stateless/engine/includes/0-functions.sh)

  # NULL, not ''. NULL means "no config archive to compare against" and a client must fall back
  # to the full payload; '' would read as a legitimate answer the first time anything compared
  # it with ==, which is the "Unknown is not up to date" bug three times over.
  v55ai=$(grep -c "config_md5=NULL" /opt/stateless/engine/includes/0-functions.sh)

  # The engine branch, and the two terminal modes it must always land on. 'repackaging' is not
  # a command, so a branch that could leave it set would have the main loop revisit that world
  # every 2 seconds forever.
  v55aj=$(grep -c '"$worldMode" = "repackage"' /opt/stateless/engine/phvalheim)
  v55ak=$(grep -cE '^[[:space:]]*materialiseModConfigs "\$worldName"' /opt/stateless/engine/phvalheim)

  # The trigger path. The whitelist is the load-bearing half: worlds.mode is a single column
  # and the loop reads it once per world per pass, so writing 'repackage' over 'updating'
  # replaces the command the engine is acting on rather than queueing behind it.
  v55al=$(grep -c "function repackageWorld" /opt/stateless/nginx/www/includes/db_sets.php)
  v55am=$(grep -c "mode IN ('running','stopped')" /opt/stateless/nginx/www/includes/db_sets.php)
  v55an=$(grep -c "case 'repackageWorldNow'" /opt/stateless/nginx/www/admin/adminAPI.php)
  v55ao=$(grep -c "id=\"btn-apply-players\"" /opt/stateless/nginx/www/admin/world_configs.php)

  # The sync contract. getSyncState returns both checksums in ONE response: fetched separately,
  # a repackage between the two calls hands the client a full-payload checksum from one
  # generation and a config checksum from the next, undetectably.
  v55ap=$(grep -c 'mode == "getSyncState"' /opt/stateless/nginx/www/public/api.php)
  v55aq=$(grep -c "function getConfigMD5" /opt/stateless/nginx/www/includes/db_gets.php)

  # THE OLD-CLIENT CONTRACT, and the most important marker in this block. Every existing client
  # speaks mode=getMD5 and compares what it returns against the md5 of the payload file on its
  # own disk. Remove or rename it and every installed client breaks; make world_md5 a composite
  # of both archives and every old client re-downloads 573 MB on every launch forever.
  v55ar=$(grep -c 'mode == "getMD5"' /opt/stateless/nginx/www/public/api.php)

  # Both mode-label maps AND the status-badge rule. A mode with a label but no CSS rule in the
  # transitional group renders with the bare .status-badge style -- no colour, no pulse -- so a
  # world that is genuinely busy looks idle. 2.53 shipped a bug that was exactly a third caller
  # nobody updated.
  v55as=$(grep -c "'repackaging' => 'Repackaging'" /opt/stateless/nginx/www/admin/index.php)
  v55at=$(grep -c "'repackaging': 'Repackaging'" /opt/stateless/nginx/www/admin/index.php)
  v55au=$(grep -c "status-badge.repackaging" /opt/stateless/nginx/www/css/phvalheimStyles.css)

  echo "2.55 CONFIG PAYLOAD: schema=$v55ac (want 1)  builder=$v55ad (want 1)  setter=$v55ae (want 1)"
  echo "2.55 CONFIG PAYLOAD: config-scoped zip=$v55af (want 1)  tmp+move=$v55ag (want 1)  called by packageClient=$v55ah (want 1)  NULL clear=$v55ai (want 1)"
  echo "2.55 REPACKAGE: branch=$v55aj (want 1)  materialise call sites=$v55ak (want 3)"
  echo "2.55 REPACKAGE: db_sets=$v55al (want 1)  whitelist=$v55am (want 1)  api=$v55an (want 1)  button=$v55ao (want 1)"
  echo "2.55 SYNC CONTRACT: getSyncState=$v55ap (want 1)  getConfigMD5=$v55aq (want 1)  getMD5 STILL THERE=$v55ar (want 1)"
  echo "2.55 REPACKAGE UI: php map=$v55as (want 1)  js map=$v55at (want 1)  css badge=$v55au (want 1)"

  # ---- 2.55: the save summary ------------------------------------------------------------
  #
  # Saving used to print one line and reload the page after 700ms, so an operator was never
  # told that a stored value reaches nobody until something pushes it. These pin the parts that
  # make the summary able to say anything true.

  # The previous value, read BEFORE the write. Without this the summary can only report the new
  # value twice, and a from/to table showing the same value in both columns looks plausible.
  v55av=$(grep -c "SELECT cvalue, server_only, overridable, mod_id FROM mod_config_overrides" /opt/stateless/nginx/www/includes/modconfigs.php)

  # The three-way reach classifier and the push decision. needsPush is computed server-side on
  # purpose, so the button and the prose cannot disagree about whether a push is needed.
  v55aw=$(grep -c '\$reachOf = function' /opt/stateless/nginx/www/includes/modconfigs.php)
  v55ax=$(grep -c "'needsPush' =>" /opt/stateless/nginx/www/includes/modconfigs.php)

  # 'unknown' must remain a real answer. On a live world 15 of 40 override rows have no mod_id,
  # so collapsing unknown into either of the other two would mislabel most of them.
  v55ay=$(grep -c "return 'unknown';" /opt/stateless/nginx/www/includes/modconfigs.php)

  # The modal, its two handlers, and an escaper for values that come from mod authors.
  v55az=$(grep -c 'id="saveSummaryModal"' /opt/stateless/nginx/www/admin/world_configs.php)
  v55ba=$(grep -c "function renderSaveSummary" /opt/stateless/nginx/www/admin/world_configs.php)
  v55bb=$(grep -c "function applyFromSummary" /opt/stateless/nginx/www/admin/world_configs.php)
  v55bc=$(grep -c "hidden.bs.modal" /opt/stateless/nginx/www/admin/world_configs.php)

  # NEGATIVE, and the most useful one here: the old 700ms auto-reload must stay gone. Put it
  # back and the page tears the modal down while the operator is still reading it -- which
  # looks like the modal "not working" rather than like a reload.
  v55bd=$(grep -c "location.reload(); }, 700)" /opt/stateless/nginx/www/admin/world_configs.php)

  echo "2.55 SAVE SUMMARY: prev-value read=$v55av (want 1)  reach classifier=$v55aw (want 1)  needsPush=$v55ax (want 1)  unknown kept=$v55ay (want 1)"
  echo "2.55 SAVE SUMMARY: modal=$v55az (want 1)  render=$v55ba (want 1)  apply=$v55bb (want 1)  reload-on-close=$v55bc (want 1)"
  echo "2.55 SAVE SUMMARY NEGATIVE: 700ms auto-reload gone=$v55bd (want 0)"

  # The config editor must be REACHABLE from a running world. 2.55 shipped it linked only from
  # edit_world.php, which the dashboard gates behind Edit Mods -- disabled whenever the world is
  # online -- so the one state the editor's own Apply button promises ("The world keeps running")
  # was the one state you could not open it from. Counts predicted against the tree before these
  # were written; a bare name grep would have counted the helper's own definition too.
  # Was 3 while every card linked straight to the editor. The Configs button now opens a MOD
  # PICKER instead, so the only world_configs.php references left in index.php are the two
  # inside the modal: the per-mod link and the "show all settings" escape hatch.
  # Comment lines stripped FIRST. This counted 6 the moment the back-button work added comments
  # that mention world_configs.php by name -- a marker that counts prose fails whenever someone
  # explains the code, and passes when the link is deleted. Only the two real references count:
  # the per-mod link and the "show all settings" escape hatch.
  v55be=$(grep -v "^[[:space:]]*//" /opt/stateless/nginx/www/admin/index.php | grep -c "world_configs.php")
  v55bj=$(grep -c "showConfigsModal" /opt/stateless/nginx/www/admin/index.php)
  v55bk=$(grep -c "getWorldConfigMods" /opt/stateless/nginx/www/admin/adminAPI.php)
  v55bl=$(grep -c "function modConfigModSummary" /opt/stateless/nginx/www/includes/modconfigs.php)
  # RETIRED in 2.56. modConfigsButtonHtml() no longer exists: the Configs button became one of
  # two cards inside the Mods hub, so the per-branch gating these two counted now lives in
  # v56b (button present in all 7 render branches) and v56d/v56e (the two card gates). They
  # are kept as zero-checks rather than deleted, because a reintroduced copy of the old helper
  # would mean someone had re-split the hub back into row buttons without updating the rest.
  v55bf=$(grep -c "modConfigsButtonHtml" /opt/stateless/nginx/www/admin/index.php)
  v55bg=$(grep -c "data-action=\"edit-mods\"" /opt/stateless/nginx/www/admin/index.php)
  v55bh=$(grep -c "world.mode === 'running' || world.mode === 'stopped'" /opt/stateless/nginx/www/admin/index.php)

  # CONTROL, and the one that matters most: Edit Mods must STILL be disabled for a non-stopped
  # world. Changing the mod list rebuilds the modpack. Without this marker, "make the config page
  # reachable" could be satisfied by simply enabling Edit Mods while a world is up, which would be
  # a far worse bug than the one being fixed. Matched with . for the backtick -- quoting a
  # backtick through this sh payload is not worth the risk of a marker that silently reads 0.
  # RETIRED in 2.56 with the Edit Mods row button. The rule it protected -- the mod LIST may
  # only be changed on a stopped world -- did NOT go away, it moved into the hub's Mod Catalog
  # card, and v56d is now the marker that holds it. Checked as a zero so a resurrected poll
  # line cannot quietly reintroduce a second, weaker copy of the gate.
  v55bi=$(grep -c "editModsBtn" /opt/stateless/nginx/www/admin/index.php)

  # The picker shipped calling escapeHtml(), which this file does not define -- the first mod
  # row threw ReferenceError and the modal's own catch told the operator "Error loading mod
  # configs" while the endpoint answered 200 with correct JSON. Only escapeAttr,
  # escapeHtmlBasic and escapeHtmlMs exist, so a bare `escapeHtml(` is ALWAYS a bug here.
  # -o counts occurrences, not lines, and the two call sites were on separate lines anyway.
  # The negative lookahead is grep -P: match escapeHtml( but not escapeHtmlBasic/Ms.
  v55bm=$(grep -coP 'escapeHtml(?!Basic|Ms)\(' /opt/stateless/nginx/www/admin/index.php)

  # ---- the Mods hub: three row buttons became one ----
  # Edit Mods / Configs / View N were three doors to one subject with three availability rules.
  # These count the OLD actions across the whole served admin tree rather than naming the five
  # render sites, for the same reason the cpe2 marker does: 2.53 shipped with a third caller
  # nobody had updated, and an enumeration cannot catch the one you forgot to enumerate.
  v56a=$(grep -rcE 'data-action="(edit-mods|mod-configs|view-mods)"' /opt/stateless/nginx/www/ 2>/dev/null | awk -F: '{s+=$2} END {print s+0}')
  # The GATE's selector also contains data-action="mods", which pushed this from 7 to 8 --
  # my own change breaking my own marker, the same way the new comments broke v55be. Count
  # only the RENDER sites: the gate line is identified by e.target.closest, which no rendered
  # button has.
  v56b=$(grep -v "e.target.closest" /opt/stateless/nginx/www/admin/index.php | grep -c 'data-action="mods"')
  v56c=$(grep -c 'function modsButtonHtml\|function showModsHub\|function renderModsHubCards\|function loadModsHubInstalled\|function closeModsHub' /opt/stateless/nginx/www/admin/index.php)
  # The gate the consolidation absorbed, and the one it must NOT absorb. Mod Catalog stays
  # stopped-only (saving a mod list calls updateWorld(), which always ends stopped and would
  # drop every connected player); Mod Configs stays live on a running world, which is the
  # entire reason 2.55 added the repackage path.
  v56d=$(grep -c "card(stopped," /opt/stateless/nginx/www/admin/index.php)
  v56e=$(grep -c "card(live," /opt/stateless/nginx/www/admin/index.php)
  # The old View modal is gone; its endpoint is NOT orphaned -- the hub's installed list is
  # the one caller left.
  v56f=$(grep -c "action=getWorldMods&" /opt/stateless/nginx/www/admin/index.php)

  # ---- the status pill can no longer paint over the world name ----
  # .worlds-table is table-layout:fixed, so a pill wider than its column's share does not
  # widen the column -- it overlaps the next one. Measured at a 1557px window: "Repackaging"
  # wanted 118px in an 89px cell. Both halves of the fix are checked: the column's new share,
  # and the pill's own inability to exceed it whatever a future label says.
  v56g=$(grep -c 'td:nth-child(1) { width: 10%; }' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v56h=$(awk '/^\.status-badge \{/,/^\}/' /opt/stateless/nginx/www/css/phvalheimStyles.css | grep -cE 'max-width: 100%|text-overflow: ellipsis')
  # The 1024-1366px breakpoint carries its OWN copy of the column widths and was left on the
  # old 7% when the default rule was re-budgeted -- the exact trap its own comment warns
  # about. Both copies must be off 7%, or the fix works at one window size.
  v56i=$(grep -c 'td:nth-child(1) { width: 7%; }' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  # Apply to players now SAVES first. It used to repackage from whatever was already stored
  # and warn, via confirm(), that the edits on screen would not reach anyone.
  #
  # Both of these were predicted locally before being written here, and both were wrong on the
  # first attempt -- which is the whole reason for predicting:
  #   - a bare label grep read 2, because the page's own explanatory prose names the button.
  #     Matched on the BUTTON DEFINITION instead. A marker that counts prose is a marker that
  #     breaks when someone rewords a sentence, and passes when the button is deleted.
  #   - a bare count of saveModConfigs posts read 4, not 2: saveAll(), applyToPlayers(),
  #     dropStale() and the paste-import path all post it. A total is the wrong shape of
  #     question. What matters is that applyToPlayers' OWN BODY saves, so the awk range below
  #     scopes the count to that function.
  # ---- the picker states its own COVERAGE ----
  # It showed 6 rows for a world with 29 installed mods and nothing marked it as a partial
  # view, so a correct list read as a broken feature. Four parts, each its own marker because
  # three of the four are silent when absent:
  #   v56m -- the summary reports installed/configured/waiting, not just the matched list
  #   v56n -- it reads worlds.mode through $pdo, NOT getWorldMode() from db_gets.php. That
  #           first version was a fatal everywhere except adminAPI.php, which happens to
  #           include both files. Checked as a ZERO so it cannot come back.
  #   v56o -- the browser renders it, and both the banner and the named waiting list exist
  #   v56p -- the unmatched bucket is counted separately, or the banner says "5 of 29" over a
  #           list of 6 rows and invites a hunt for the difference
  # 'installed' is deliberately NOT in this pattern: an unrelated tally elsewhere in the file
  # uses the same key, so including it read 4 against a want of 3 -- caught by predicting
  # locally. These two keys are unique to the coverage block.
  v56m=$(grep -cE "'(configured|waiting)' *=>" /opt/stateless/nginx/www/includes/modconfigs.php)
  # ZERO, and it covers the comments too: the only mentions of getWorldMode left in this file
  # must be the ones explaining why it is not called. Predicting this locally is what found the
  # PRE-EXISTING call in modConfigSave() -- the same hazard, live since 2.55.
  v56n=$(grep -c "getWorldMode(\$pdo" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56o=$(grep -c "function renderConfigCoverage" /opt/stateless/nginx/www/admin/index.php)
  v56p=$(grep -c "unmatched_files" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56q=$(grep -c "unmatched_files" /opt/stateless/nginx/www/admin/index.php)
  # The single mode reader both call sites now share.
  v56r=$(grep -c "function modConfigWorldMode" /opt/stateless/nginx/www/includes/modconfigs.php)

  # ---- the config editor is an ACCORDION when it shows more than one mod ----
  # "Show all settings" is 23 cards and 2,700+ rows on a real modpack. Collapsible is decided
  # in PHP from count($files) so the class and the number of cards cannot disagree; a single
  # card is never collapsible, because the ?mod= view is one card and a click to reveal the
  # only thing you asked for is a step for nothing.
  # Guarded live by dev_tools/test-config-accordion.js (14 assertions, both the multi-card and
  # the single-card page).
  v56ag=$(grep -c 'count($files) > 1' /opt/stateless/nginx/www/admin/world_configs.php)
  v56ah=$(grep -c "function toggleCfgCard" /opt/stateless/nginx/www/admin/world_configs.php)
  # The body is ONE element so collapsing is one display:none, and the inputs stay in the DOM
  # while collapsed -- removing them would silently drop an edit made before collapsing.
  v56ai=$(grep -c "cfg-file-body" /opt/stateless/nginx/www/admin/world_configs.php)
  # A header button must not toggle the card: Reset all to defaults is destructive, and the
  # card folding up mid-confirm is how that gets mis-clicked.
  v56aj=$(grep -cF "event.target.closest('button, a, input, select, textarea')" /opt/stateless/nginx/www/admin/world_configs.php)
  # Unsaved edits are carried to the HEADER, which is the only marker a collapsed card shows.
  v56ak=$(grep -c "function markCardEdited" /opt/stateless/nginx/www/admin/world_configs.php)
  # 2.60 retired the separate flag handler; it must not return alongside the unified path.
  v56al=$(grep -c "markCardEdited(input)" /opt/stateless/nginx/www/admin/world_configs.php)

  # ---- the review GATES Mods / Start / Settings ----
  # ONE delegated capture-phase listener, not an onclick per control: those three are rendered
  # in five places (two PHP cards, three JS branches) and a sixth would be the poll updater --
  # the same enumeration that shipped 2.53's hammertime bug. Capture phase is load-bearing:
  # the controls carry inline onclick attributes, which fire at the target during bubbling, so
  # a bubble-phase listener would open the modal AFTER the thing it is meant to precede.
  # Guarded live by dev_tools/test-config-migration-gate.js (20 assertions, including that
  # Start does not navigate and that the gate survives a poll rebuilding the row).
  v56ac=$(grep -cF 'data-action="start"], [data-action="mods"], [data-action="settings"]' /opt/stateless/nginx/www/admin/index.php)
  v56ad=$(grep -c "}, true);" /opt/stateless/nginx/www/admin/index.php)
  # Per-world counts, or the gate fires for a world with nothing parked.
  v56ae=$(grep -c "const cfgMigByWorld = " /opt/stateless/nginx/www/admin/index.php)
  # Continue must exist and must re-click the SAME element -- reimplementing the three actions
  # would be a second copy of three behaviours, and the copy is what goes stale.
  v56af=$(grep -c "el.click();" /opt/stateless/nginx/www/admin/index.php)

  # ---- the two decisions sit side by side in the footer ----
  # Delete moved out of the scrolling body and up next to Continue, destructive one on the LEFT,
  # and Continue says which decision it is ("without deleting") -- next to a delete button a bare
  # "Continue" is the one wording that makes the SAFE choice read as the vague one.
  # v56am -- the footer button exists  v56an -- matched on the BUTTON TEXT, not the intro prose
  #          that also names it (counting prose is how v56j broke)
  # v56ao -- NEGATIVE: the old in-body button is gone, so there is only one delete control
  # v56ap -- three cfgMigContinueWrap sites: the markup slot, the render, and the CLEAR. The
  #          clear is load-bearing -- Continue used to live inside cfgMigMsg, so wiping that
  #          text also wiped the button; with its own slot a gated visit would otherwise leave
  #          a Continue behind for a later sidebar visit to show with nothing to continue to.
  # v56aq -- two display writes: hidden while the report loads, revealed only by the render that
  #          knows there is something to delete.
  # Geometry (Delete really painted left of Continue, same row) is a browser fact a grep cannot
  # reach -- dev_tools/test-config-migration-gate.js measures it from getBoundingClientRect.
  v56am=$(grep -c 'id="cfgMigDeleteBtn"' /opt/stateless/nginx/www/admin/index.php)
  # The label is CONDITIONAL now: "Continue without deleting" only while a delete is still on
  # offer, plain "Continue" once nothing is left to delete. This used to anchor on the bare
  # literal and went to zero the moment it became a ternary -- the fifth time this session my
  # own change broke my own marker. Anchored on the ternary, which carries both labels.
  v56an=$(grep -cF "(cfgMigHasFiles ? 'Continue without deleting' : 'Continue')" /opt/stateless/nginx/www/admin/index.php)
  v56ao=$(grep -cF 'btn-danger" onclick="deleteConfigMigrationBackups()"' /opt/stateless/nginx/www/admin/index.php)
  v56ap=$(grep -c 'cfgMigContinueWrap' /opt/stateless/nginx/www/admin/index.php)
  v56aq=$(grep -cF "getElementById('cfgMigDeleteBtn').style.display" /opt/stateless/nginx/www/admin/index.php)

  # ---- a leftover whose mod the world no longer has is SAFE, and says so ----
  # VikingOutlaws listed three parked files as "cannot be accounted for, deleting them would
  # lose those settings", all unticked. Two of those mods are not in that world, so nothing on
  # that server can read those files ever again -- the modal said the opposite of the truth.
  # 'orphaned' is now its own state: ticked, its own banner, and a reason in words.
  #
  # v56ar -- the classifier itself: no owner => orphaned, an owner => still at_risk
  # v56as -- attribution runs in the TOOL, via a new --parse-dir --dir pointed at the parked
  #          directory. A PHP copy of _norm()/attribute() would drift, and a drift here calls a
  #          file safe because the copy failed to recognise the mod that owns it.
  # v56at/au -- the --dir argument exists on both sides of that call
  # v56av -- FAIL-CLOSED: an unreadable tool answer must not read as "nobody owns anything",
  #          which would tick every leftover on the server. It downgrades to at_risk instead.
  # v56aw -- the JS treats orphaned as safe (so it is pre-ticked)
  # v56ax/ba -- the separate banner and the per-file reason, matched on the emitted strings
  # Whether the rows really render ticked/unticked is a browser fact:
  # dev_tools/test-config-migration-orphan.js (12 assertions, both classes side by side).
  v56ar=$(grep -cF "\$state = \$owner === null ? 'orphaned' : 'at_risk';" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56as=$(grep -c "function modConfigParkedOwners" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56at=$(grep -cF "args.dir" /opt/stateless/engine/tools/modConfigs.py)
  # Anchored on $parkedDir, which is unique to the migration review's call. A bare count of
  # " --parse-dir --dir " read 2 the moment the remembered-shape fallback became a second
  # legitimate caller of the same mode -- and bumping the want to 2 would just move the
  # collision to whenever a third arrives, while no longer asserting that THIS call survives.
  # Quote-free fragment on purpose: the full call line contains a single quote, and smuggling
  # one through this script's own `sh -c` layer is how a marker ends up red forever while
  # proving nothing. escapeshellarg($parkedDir) appears nowhere else.
  v56au=$(grep -cF 'escapeshellarg($parkedDir)' /opt/stateless/nginx/www/includes/modconfigs.php)
  v56av=$(grep -cF '!is_array($owners)' /opt/stateless/nginx/www/includes/modconfigs.php)
  # This was anchored on "|| f.state === 'orphaned';" and went from 1 to 2 the moment the
  # Import button added a second line ending that way. Anchored on the `safe` assignment now.
  v56aw=$(grep -cF "const safe = f.state === 'accounted'" /opt/stateless/nginx/www/admin/index.php)
  # The orphan banner and row must BOTH name the missing database rows, not only the reassuring
  # half. Saying just "nothing can read it, safe to delete" made the banner's own advice -- a
  # re-added mod starts from its defaults -- unanswerable: if everything was migrated, why would
  # anything need re-entering? And v56bc is the negative that keeps the intro from claiming
  # "every setting" was migrated, which is the sentence the list underneath contradicts.
  v56ax=$(grep -cF "database does not have.</b> Press <b>Import</b>" /opt/stateless/nginx/www/admin/index.php)
  v56ba=$(grep -cF "'&mdash; no mod here reads this file'" /opt/stateless/nginx/www/admin/index.php)

  # ---- Import: the repair the review used to withhold ----
  # "N settings not in the database" is a fixable state, not a verdict: the files parse, carry
  # their own documented defaults, and the upgrade already imported them once by that rule.
  # Reporting the gap with only delete-or-keep on offer is what made the operator ask why the
  # settings "can't" be migrated.
  # v56bd/be/bf -- the PHP repair, its endpoint, and the endpoint's required args
  # v56bg/bh -- the per-row button and its handler
  # v56bi -- INSERT IGNORE, not REPLACE: a row the operator has since set by hand outranks the
  #          file, which also makes pressing Import twice a no-op rather than a revert
  # v56bj -- ONE banner for the whole missing-settings case, not one paragraph per state
  # Driven live by dev_tools/test-config-migration-orphan.js (17 assertions), which presses
  # Import and checks the row moves to "in the database" and becomes ticked.
  v56bd=$(grep -c "function modConfigImportParkedFile" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56be=$(grep -c "case 'importConfigMigrationFile'" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56bf=$(grep -cF "World and file required" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56bg=$(grep -cF "cfg-mig-import" /opt/stateless/nginx/www/admin/index.php)
  v56bh=$(grep -c "async function importConfigMigrationFile" /opt/stateless/nginx/www/admin/index.php)
  v56bi=$(grep -cF "INSERT IGNORE INTO mod_config_overrides" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56bj=$(grep -cF "const missing = risk + orphan;" /opt/stateless/nginx/www/admin/index.php)

  # ---- the review knows when it is FINISHED ----
  # After the last original is deleted the modal still said "Continue without deleting" over an
  # empty list, and the intro still described files kept aside that no longer existed.
  # v56bl/bn -- the flag and the single place that sets it from the report (before the Continue
  #             renderer reads it; set it after and the label is one render stale)
  # v56bo/bp -- the finished state says so, and drops the now-false intro
  v56bl=$(grep -cF "let cfgMigHasFiles = true;" /opt/stateless/nginx/www/admin/index.php)
  v56bn=$(grep -cF "cfgMigHasFiles = worlds.length > 0;" /opt/stateless/nginx/www/admin/index.php)
  v56bo=$(grep -cF "<b>Migration complete.</b>" /opt/stateless/nginx/www/admin/index.php)
  v56bp=$(grep -cF "intro.innerHTML = '';" /opt/stateless/nginx/www/admin/index.php)

  # ---- the Unmatched row narrows, and Back to Mods goes BACK ----
  # The picker built its href as "&mod=<id>" and the unmatched bucket's mod_id is NULL, so it
  # appended nothing and that row opened every config in the world -- the opposite of its label.
  # Unmatched cannot be expressed as ?mod=, so it gets its own parameter.
  # v56bq/br/bs -- the page reads ?unmatched=, filters on a NULL mod_id, and the picker sends it
  # v56by -- the filtered page NAMES the filter; a silent filter reads as the whole world
  # v56bw -- Back to Mods is a PLAIN LINK to the picker hash, so it opens Mods > Mod Configs
  #          from every route in.
  # v56bt/bu/bv -- NEGATIVE: no history.back() shim, no onclick, no referrer guard. Back was
  #          whatever the previous entry happened to be, and arriving from the migration review
  #          modal or from "show all configs" on this same page made that a dashboard with no
  #          picker hash -- so the button landed on a bare dashboard.
  # v56bx -- NEGATIVE: it no longer diverts to edit_world.php, which is the mod PICKER page
  # Whether the link really reopens the Mod Configs list is a browser fact, including from a
  # route whose previous entry has no hash:
  # dev_tools/test-configs-unmatched-back.js (9 assertions, with an unfiltered control).
  # 2.55 MODS KEY -- the payload identity the config-only sync was missing.
  #
  # The client's first question is "do I need the 573 MB", and 2.55 asked it of world_md5 --
  # the md5 of the zip. A repackage rebuilds the zip (it must: a NEW player downloads the full
  # payload and has to find the current settings inside it), so that value moves on every
  # config edit and the 80 KB branch was unreachable by any route. Measured live on
  # VikingOutlaws: three repackages, three different world_md5, three full downloads.
  #
  # v55ca/cb -- the tool, anchored on its exclusion prefix and its sort. Sorting is what makes
  #             the key independent of the order zip walked the tree; without it the key moves
  #             on a re-zip and nothing is fixed. `ls` is not a check -- see the 2.51 icon.
  # v55cc/cd -- the stamp, and the fact packageClient calls it in the same pass as the zip
  # v55ce -- the column exists (revising 2.55's own migration is correct: dbUpdater has no
  #          version gate, so an installed 2.55 re-runs it)
  # v55cf/cg -- the server publishes it, through a getter that maps NULL to ''
  # v55ch -- NEGATIVE, tree-wide: NOTHING may write mods_md5=NULL. Unknown costs every client
  #          a full download, so a transient failure to read one zip must leave the old key.
  # Whether the key actually survives a repackage is behaviour, not text:
  # dev_tools/test-payload-key.sh (11 assertions) and T7b in test-client-payload-sync.sh,
  # both carrying a control that world_md5 really did move.
  # 2.55 GUID ATTRIBUTION -- which package owns a config file, exactly rather than by name.
  #
  # A config file is named after the plugin's BepInEx GUID, a string the mod AUTHOR chose, and
  # the catalogue knows the PACKAGE name. attribute() could only compare the two: package
  # SkillInjector declares GUID com.pipakin.SkillInjectorMod, so its config showed as
  # "could not match to an installed mod". 7 of 58 files on a real world, 4 from this cause.
  #
  # v55ci/cj/ck/cl -- the reader. It parses the BepInPlugin ATTRIBUTE BLOB (prolog, three
  #           SerStrings, no named arguments) rather than grepping for text, and the two
  #           guards are the whole difference: without the version check and the trailing
  #           00 00, any three-string attribute reads as a plugin declaration, and a plain
  #           text search also matches a SOFT DEPENDENCY on another mod's GUID -- which would
  #           file that mod's config under whichever package merely mentioned it. cl keeps a
  #           bundled BepInEx pack from claiming the loader's GUIDs.
  # v55cm -- the table
  # v55cn/co -- the lookup, and that it is tried BEFORE the name guessing
  # v55cp -- the admin UI ships the GUIDs with the catalogue, so the editor and the migration
  #          review attribute through the same function instead of a second PHP copy
  # v55cq/cr -- learned after an install (where the zips are) AND on a repackage, so an
  #          existing world gets it from "Apply to players" without a full rebuild
  # The blob parsing is behaviour, and the near-misses are the point:
  # dev_tools/test-plugin-guids.sh (10 assertions, 5 of them NEGATIVE, plus a control that
  # the pre-fix name match still returns None for the same fixture).
  # 2.55 NO MANUFACTURED CONFIGS -- materialise() must not invent a config for a mod that is
  # not installed.
  #
  # Its create-a-missing-file branch is needed (the update purge empties the directory, so a
  # mod gets its saved settings before its first run) but could not tell "has not run yet"
  # from "is not installed". A pre-2.55 custom_configs/ leftover imported into ownerless rows
  # was therefore re-invented on EVERY update, deleted by the purge, written back again --
  # a permanent config for a mod that does not exist, listed in the editor as live and shipped
  # to every player. Measured on a real world: 40 such creations in one log, including
  # zolantris.ValheimRAFT.cfg on a world whose only *ValheimRAFT* file IS that config.
  #
  # v55cs/ct -- the decision, and that the create branch actually calls it
  # v55cu -- it FAILS OPEN on no evidence. Withholding a file silently drops a setting the
  #          operator saved; creating one they can delete is the cheaper way to be wrong.
  # v55cv -- the disk scan, which is what covers the ENGINE-INSTALLED plugins: the Companion
  #          and anything from custom_plugins/ have no world_mods row at all, so a
  #          catalogue-only test would stop writing their configs
  # v55cw -- the skip is logged with the row count, because a silent withhold is the one
  #          outcome an operator cannot otherwise see
  # The decision table, including the control that a claimed-but-not-yet-run mod STILL gets
  # its file: dev_tools/test-plugin-guids.sh (13 assertions).
  v55cs=$(grep -c 'def cfg_is_claimed' /opt/stateless/engine/tools/modConfigs.py)
  v55ct=$(grep -cF 'if not cfg_is_claimed(cfg_file, catalogue, guids, disk_guids):' /opt/stateless/engine/tools/modConfigs.py)
  v55cu=$(grep -cF 'if not disk_guids and not guids and not catalogue:' /opt/stateless/engine/tools/modConfigs.py)
  v55cv=$(grep -c 'def guids_on_disk' /opt/stateless/engine/tools/pluginGuids.py)
  v55cw=$(grep -cF 'NOT created -- no mod ' /opt/stateless/engine/tools/modConfigs.py)

  # ---- 2.55: the editor survives a world update (mod_config_shapes) --------------------
  # The purge empties BepInEx/config and the editor renders from disk, so after an update a
  # world dropped from 26 mods with configs to 8 and stayed there until it was started. Each
  # config file's TEXT is now remembered before the purge takes it.
  #
  # v55cx -- the snapshot mode exists at all
  # v55cy -- and the engine runs it. Checked separately from v55cz because a mode nothing
  #          calls is the "shipped without a door" failure: every unit test passes and the
  #          operator still sees 8 of 29.
  # v55cz -- ORDERING, and the only marker here that catches a SILENT failure: run the
  #          snapshot after the purge and it succeeds having remembered nothing. Anchored on
  #          the two call lines' numbers via awk, not on their order in the file text.
  # v55da -- only a DOCUMENTED file is remembered. This is the load-bearing one: on the
  #          second update of a world nobody started in between, the only files on disk are
  #          the thin ones materialise() wrote, and remembering those replaces a rich
  #          remembered shape with a bare key list -- losing the exact surface this keeps.
  # v55db -- an UPSERT. A plain INSERT would fail on uk_world_cfg from the second update on,
  #          leaving the editor holding a shape two versions out of date.
  # v55dc -- the prune, so a REMOVED mod stops being offered forever (the display-side twin
  #          of the manufactured-config bug above)
  # v55dd -- the editor merges the remembered shapes
  # v55de -- a file on disk beats its remembered copy
  # v55df -- the table, with the uniqueness constraint the upsert needs
  # Round-trip, controls and the ordering check: dev_tools/test-config-shape-memory.sh (15).
  v55cx=$(grep -c 'def remember_shapes' /opt/stateless/engine/tools/modConfigs.py)
  v55cy=$(grep -cF -- '--world "$worldName" --snapshot' /opt/stateless/engine/includes/0-functions.sh)
  v55cz=$(awk '/snapshotModConfigs "\$worldName"/{s=NR} /purgeWorldModsConfigsPatchers "\$worldName"/{if(s&&NR>s){print "1";exit}}' /opt/stateless/engine/phvalheim)
  v55da=$(grep -cF 'if not cfg_is_documented(parse_cfg(text)):' /opt/stateless/engine/tools/modConfigs.py)
  v55db=$(grep -cF 'ON DUPLICATE KEY UPDATE cfg_text=VALUES(cfg_text)' /opt/stateless/engine/tools/modConfigs.py)
  v55dc=$(grep -cF 'def forget_unreadable_shapes' /opt/stateless/engine/tools/modConfigs.py)
  # Anchored on `foreach (` -- the bare call expression also matches the function's own
  # DEFINITION, so a marker without it reads 1 for a function nothing ever calls.
  v55dd=$(grep -cF 'foreach (modConfigRememberedTree($pdo, $world, $worldId, $onDisk) as $f)' /opt/stateless/nginx/www/includes/modconfigs.php)
  v55de=$(grep -cF 'if (isset($onDisk[$r[' /opt/stateless/nginx/www/includes/modconfigs.php)
  v55df=$(grep -cF 'UNIQUE KEY uk_world_cfg (world_id, cfg_file)' /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)

  # ---- 2.55: name the dropped DLL behind an "Unattributed" config ----------------------
  # A config is named for its plugin GUID, and a DLL in custom_plugins/ has no catalogue entry,
  # so attribution could never match it and the badge said "Unattributed" permanently. That
  # cannot distinguish the operator's own working plugin from a removed mod's leftover, and the
  # two want opposite actions: on a real world ValheimFoodConfig.cfg sat under a heading
  # inviting deletion while all 11 of its settings were applying.
  #
  # v55dg -- the --local mode
  # v55dh -- and the payload calls it. Separate marker: a mode nothing calls marks nothing.
  # v55di -- scoped to files no catalogue mod owns
  # v55dj -- STALE ROWS carry it too. That is the list with a delete button on every row, so
  #          it is the one place the wrong label actually costs something.
  # v55dk -- the badge is rendered
  # v55dl -- NEGATIVE: the stale heading no longer asserts "no longer exist / not being
  #          applied" over every row, when half of them are settings that ARE applied and
  #          whose mod has simply not rewritten its config since the last update.
  # Decision table + the control that a catalogue package's own DLL is NOT called local:
  # dev_tools/test-plugin-guids.sh (22 assertions).
  v55dg=$(grep -c 'def local_guids' /opt/stateless/engine/tools/pluginGuids.py)
  v55dh=$(grep -cF '$localGuids = modConfigLocalPluginGuids($world);' /opt/stateless/nginx/www/includes/modconfigs.php)
  v55di=$(grep -cF 'if ($modId === null) {' /opt/stateless/nginx/www/includes/modconfigs.php)
  # RE-ANCHORED (2.55 bulk forget). This used to be one grep for the exact phrase
  #     'local_dll' => $localFor($ov['cfg_file'])
  # wanting 2. The bulk-forget change introduced an intermediate `$dll` in the second branch,
  # because safe_to_forget has to read the same value -- so the second site became
  # `'local_dll' => $dll` and the marker dropped to 1 and FAILED the build. Nothing had
  # regressed: both branches still attach local_dll and both still get it from $localFor.
  # The marker was pinned to a SPELLING, not to the property, which is the same way my own
  # edits have collided with my own markers before.
  #
  # Split in two so neither half can rot silently:
  #   v55dj  -- both stale branches ATTACH local_dll   (the claim v55dj always made)
  #   v55djb -- both get it from $localFor rather than inventing a value
  # Either alone would pass on a plausible wrong refactor: attaching a hardcoded null would
  # satisfy the first, and calling $localFor without attaching it would satisfy the second.
  v55dj=$(grep -c "'local_dll' =>" /opt/stateless/nginx/www/includes/modconfigs.php)
  v55djb=$(grep -cF "\$localFor(\$ov['cfg_file'])" /opt/stateless/nginx/www/includes/modconfigs.php)
  v55dk=$(grep -cF 'Local plugin' /opt/stateless/nginx/www/admin/world_configs.php)
  v55dl=$(grep -cF 'no longer exist in the installed version of their mod' /opt/stateless/nginx/www/admin/world_configs.php)

  # ---- 2.55: the Companion DLL that ships in the image --------------------------------
  # The Companion is engine-installed from custom_plugins/, so a fix to it only reaches a
  # player through a server image. The DLL is a build artifact -- nothing else in this verify
  # can tell a rebuilt one from the version before it, and a stale copy here means the fix is
  # committed, released, and not in anyone's game.
  #
  # Strings live in the assembly's string heap as UTF-16, hence tr -d '\000'.
  #
  # v55dm -- the cancel notice is IN the shipped DLL
  # v55dn -- the observer's field is too, so the branch can actually fire
  # v55do -- NEGATIVE: the old wording must not be the ONLY connect message left. The real
  #          failure string stays (a cancel is not the only way back), so this counts the
  #          cancel path's presence rather than the failure's absence -- an absence test here
  #          would pass just as happily on a DLL with no connect flow at all.
  v55dm=$(tr -d '\000' < /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | grep -c 'Cancelled. Click Connect')
  v55dn=$(tr -d '\000' < /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | grep -c '_reachedCharacterSelect')
  v55do=$(tr -d '\000' < /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | grep -c 'Could not connect. The world may still be starting')
  # --- 2.55 re-attribution: a row whose owner became knowable later -------------------
  #
  # mod_id is written once, by attribute(), when a row is saved; mod_plugin_guids is learned at
  # INSTALL time. Rows written before their world's GUIDs were known stored NULL and nothing
  # revisited them, so they filed under "Unattributed" and were missing from the mod's badge.
  #
  # Semantics -- the ambiguity and legitimate-NULL controls, and the three doors:
  # dev_tools/test-config-reattribution.sh (8; all 8 fail on the pre-fix tree).
  #
  # v55dp -- the pass itself
  # v55dq -- materialise() calls it. Anchored on the indented CALL, not the shared name: the
  #          definition line contains the same argument list, so a bare name count would read
  #          1 for a function nothing ever runs.
  # v55dr -- it is reachable from the CLI, which is what the migration invokes
  # v55ds -- and the migration invokes it
  # v55dt -- the UPDATE's own NULL guard. The SELECT already filters, so this is belt AND
  #          braces on purpose: without it the statement could move a row that already has an
  #          owner, silently re-filing settings the operator has seen. Ends in a semicolon,
  #          which the SELECT's clause does not, so this counts the UPDATE alone.
  v55dp=$(grep -c 'def reattribute_unowned' /opt/stateless/engine/tools/modConfigs.py)
  v55dq=$(grep -c '^    reattribute_unowned(' /opt/stateless/engine/tools/modConfigs.py)
  v55dr=$(grep -cF '"--reattribute"' /opt/stateless/engine/tools/modConfigs.py)
  v55ds=$(grep -cF -- '--reattribute --all' /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)
  v55dt=$(grep -cF 'AND mod_id IS NULL;' /opt/stateless/engine/tools/modConfigs.py)

  # --- 2.55: a password is generated for a NEW world ONLY (v55du..v55dx) --------------------
  #
  # 2.53 moved generation out of the migration and into the UPDATE path, for the right reason
  # and to a place that is only NARROWER: the create block ends with `mode='update'`, so that
  # one call site served new worlds AND every rebuild of an existing one -- a mod-list save, the
  # Rebuild Mods button, Hugin. An operator deliberately running without a password got one the
  # first time they touched a world's mods, and learned about it from their players.
  #
  # A plain "does the call exist" count (cpo above) reads 1 either way, so the markers that
  # matter here are POSITIONAL and one of them is a ZERO. Semantics, with the two controls that
  # fail on the old behaviour: dev_tools/test-blankpassword-retirement.sh.
  #
  # v55du -- the generator refuses a world that has already been PUBLISHED. The guard lives in
  #          the function, not only at the call site, because the 2.53 bug WAS a correct
  #          function at the wrong call site and nothing in it could tell.
  # v55dv -- the call is inside the create block: strictly between the two mode tests. Computed
  #          from line numbers rather than grepped, because "in the file" is what was already
  #          true when this was broken.
  # v55dw -- THE REGRESSION MARKER, and it wants 0: no generating call at or below the update
  #          block. This is the one that goes red if the call ever drifts back.
  # v55dx -- the generated value is re-read next to the call, or the supervisor config is written
  #          with the empty password the world had a moment earlier.
  v55du=$(grep -cF "IFNULL(world_md5,'') FROM worlds WHERE name='\$worldName'" $zfun)
  zpwCreate=$(grep -n 'if \[ "\$worldMode" = "create" \]' $zeng | head -1 | cut -d: -f1)
  zpwUpdate=$(grep -n 'if \[ "\$worldMode" = "update" \]' $zeng | head -1 | cut -d: -f1)
  zpwCall=$(grep -n 'ensureNewWorldPassword "\$worldName"' $zeng | head -1 | cut -d: -f1)
  v55dv=0
  if [ -n "$zpwCreate" ] && [ -n "$zpwUpdate" ] && [ -n "$zpwCall" ]; then
    [ "$zpwCall" -gt "$zpwCreate" ] && [ "$zpwCall" -lt "$zpwUpdate" ] && v55dv=1
  fi
  v55dw=$(tail -n +"${zpwUpdate:-1}" $zeng | grep -c 'ensureNewWorldPassword\|ensureModdedWorldPassword')
  v55dx=$(awk -v c="${zpwCall:-0}" 'c>0 && NR>c && NR<=c+3 && /worldPassword=\$\(SQL "SELECT IFNULL\(password/{n++} END{print n+0}' $zeng)
  # --- 2.55: a running world says when its mod settings are not the ones it loaded ----------
  #
  # BepInEx hands a plugin its config at load, so a setting saved while the world is up is not
  # in effect -- and the only thing that said so was the save modal, gone the moment it closed.
  # The dashboard's own "restart pending" badge compared four launch options and was blind to
  # every mod setting.
  #
  # Semantics, incl. why date_set cannot serve as the oracle and the reach control:
  # dev_tools/test-config-restart-pending.sh (18; four mutations each caught by one assertion).
  #
  # v55dy -- the snapshot writer. .applied-configs is what the comparison is AGAINST; without
  #          it modConfigPending() can only ever answer 'unknown'.
  # v55dz -- recorded ABOVE materialise()'s no-overrides return. Positional, because a world
  #          whose overrides were all reset would otherwise keep the previous run's snapshot
  #          and report settings pending forever, with no action that clears it.
  # v55ea -- the reader, and the state that makes it honest: a missing snapshot is 'unknown',
  #          never 'clean'.
  # v55eb -- BOTH payload sites merge the labels (want 2). The dashboard renders this badge
  #          server-side on load and from the 5s poll after; one site without the merge is a
  #          badge that appears on load and vanishes on the first poll.
  # v55ec -- index.php requires modconfigs.php. It calls modConfigPendingLabels() in its worlds
  #          loop, so without this the admin front page is a fatal, not a missing badge.
  # v55ed -- the repackage hand-off: one definition, two call sites (want 3). Both apply paths
  #          are the same button to the operator and must end on the dashboard.
  v55dy=$(grep -c '^def record_applied' /opt/stateless/engine/tools/modConfigs.py)
  zrecLine=$(grep -n '^    record_applied(world, overrides, server_enabled)' /opt/stateless/engine/tools/modConfigs.py | head -1 | cut -d: -f1)
  zretLine=$(awk '/^    if not overrides:/{print NR; exit}' /opt/stateless/engine/tools/modConfigs.py)
  v55dz=0
  if [ -n "$zrecLine" ] && [ -n "$zretLine" ]; then
    [ "$zrecLine" -lt "$zretLine" ] && v55dz=1
  fi
  v55ea=$(grep -c "^function modConfigPending(" /opt/stateless/nginx/www/includes/modconfigs.php)
  # -F, not a regex. The call site contains '$pdo', and a '$' mid-pattern is literal in BRE but
  # an end-of-line anchor under -P -- so the same marker read 1 under dash and 0 under a bash
  # whose grep defaults to PCRE, on an unchanged file. A fixed string cannot have that argument.
  v55eb=$(grep -cF 'modConfigPendingLabels($pdo, $row[' \
            /opt/stateless/nginx/www/admin/index.php /opt/stateless/nginx/www/admin/adminAPI.php \
            | awk -F: '{n+=$2} END{print n+0}')
  v55ec=$(grep -cF "require_once '/opt/stateless/nginx/www/includes/modconfigs.php'" /opt/stateless/nginx/www/admin/index.php)
  v55ed=$(grep -c 'handOffToDashboard' /opt/stateless/nginx/www/admin/world_configs.php)
  # The dead end this replaced: a modal that told the operator where to look instead of taking
  # them there. Wants 0 -- if it comes back, one of the two apply paths has been reverted.
  v55ee=$(grep -cF 'dashboard</a> shows when it finishes' /opt/stateless/nginx/www/admin/world_configs.php)

  v55ci=$(grep -cF 'data.find(b"\x01\x00", i)' /opt/stateless/engine/tools/pluginGuids.py)
  v55cj=$(grep -cF 'RE_VERSION = re.compile' /opt/stateless/engine/tools/pluginGuids.py)
  v55ck=$(grep -cF 'data[j3:j3 + 2] ==' /opt/stateless/engine/tools/pluginGuids.py)
  v55cl=$(grep -cF '"bepinexpack" in n.lower()' /opt/stateless/engine/tools/pluginGuids.py)
  v55cm=$(grep -cF 'tableExists mod_plugin_guids' /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)
  v55cn=$(grep -c 'def guid_owners' /opt/stateless/engine/tools/modConfigs.py)
  v55co=$(grep -cF 'if g and g in guids:' /opt/stateless/engine/tools/modConfigs.py)
  v55cp=$(grep -cF "\$m['guids'] = \$byMod" /opt/stateless/nginx/www/includes/modconfigs.php)
  v55cq=$(grep -cF 'pluginGuids.py --world "$worldName" --learn' /opt/stateless/engine/includes/0-functions.sh)
  v55cr=$(grep -cF 'pluginGuids.py --world "$worldName" --learn' /opt/stateless/engine/phvalheim)
  v55ca=$(grep -cF 'CONFIG_PREFIX = "BepInEx/config/"' /opt/stateless/engine/tools/payloadKey.py)
  v55cb=$(grep -cF 'for row in sorted(rows):' /opt/stateless/engine/tools/payloadKey.py)
  v55cc=$(grep -c 'function setModsMD5' /opt/stateless/engine/includes/0-functions.sh)
  v55cd=$(grep -cF 'setModsMD5 "$worldName" "$zipPath"' /opt/stateless/engine/includes/0-functions.sh)
  v55ce=$(grep -cF 'addColumn worlds mods_md5' /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)
  v55cf=$(grep -cF 'print "mods=" . getModsMD5' /opt/stateless/nginx/www/public/api.php)
  v55cg=$(grep -c 'function getModsMD5' /opt/stateless/nginx/www/includes/db_gets.php)
  v55ch=$(grep -rlF 'mods_md5=NULL' /opt/stateless 2>/dev/null | wc -l | tr -d ' ')

  # --- 2.55: a restart no longer strands a world mid-update (v55ef..v55ek) ------------------
  #
  # Reported from Discord: an operator restarted the container during a world update and the
  # world was stuck "updating" for good. worlds.mode carries COMMANDS (which the main loop has
  # a branch for, so they survive a restart) and IN-FLIGHT states (which nothing in the loop
  # matches, deliberately, so only the code that set them clears them). Kill that code and the
  # world is unreachable: the loop skips it every 2 seconds forever.
  #
  # Semantics and the mutation proofs: dev_tools/test-stranded-world-recovery.sh (42).
  #
  # v55ef -- the reconciler exists.
  # v55eg -- and the engine actually calls it. "In the file" is not the claim.
  # v55eh -- POSITIONAL, and the one with teeth: it must run BEFORE autoStart. The flag it sets
  #          is what stops autoStart publishing a world whose mods were purged but not
  #          reinstalled; run the other way round the refusal arrives too late to matter.
  # v55ei -- THE REGRESSION MARKER, wants 0: no command mode may appear in the stranded list.
  #          'update' in there would silently rebuild every pending world on every boot.
  # v55ej -- autoStart consults the flag.
  # v55ek -- the column exists and defaults to 0. DEFAULT 1 would refuse to autostart every
  #          existing world on the first boot after the upgrade.
  v55ef=$(grep -cE '^function reconcileStrandedWorlds *\(\)' $zfun)
  v55eg=$(grep -c '^reconcileStrandedWorlds' $zeng)
  zRec=$(grep -n '^reconcileStrandedWorlds' $zeng | head -1 | cut -d: -f1)
  zAut=$(grep -n '^autoStart' $zeng | head -1 | cut -d: -f1)
  v55eh=0
  if [ -n "$zRec" ] && [ -n "$zAut" ]; then
    [ "$zRec" -lt "$zAut" ] && v55eh=1
  fi
  v55ei=$(grep -o "strandedModes=.*" $zfun | grep -cE "'(update|start|stop|create|delete|repackage|broken)'")
  v55ej=$(grep -cF 'IFNULL(update_interrupted,0)' $zfun)
  v55ek=$(grep -cF 'addColumn worlds update_interrupted "TINYINT DEFAULT 0"' /opt/stateless/engine/dbUpdates/dbUpdate_2.55.sh)

  # --- 2.55: an auto-update never restarts a world with players on it (v55el..v55eq) --------
  #
  # Reported from Discord: "players got kicked because phvalheim shutdown the world for an
  # update". 2.47's isIdle() treated a NONZERO player count as idle once the observation aged
  # past autoupdate_idle_minutes. On a crossplay world the count comes from PlayFab's
  # "... now N player(s)", emitted on join and on leave and at no other time -- so a player who
  # joins and keeps playing leaves one line behind, and 30 minutes later their world is
  # declared quiet and stopped underneath them.
  #
  # Semantics and the 2.47 re-introduction proof: dev_tools/test-autoupdate-idle-gate.sh (19).
  #
  # v55el -- THE REGRESSION MARKER, wants 0: no 'return 0' within three lines of a
  #          'player_count_at <' comparison. That pairing IS the staleness arm.
  # v55em -- a deferred world records a readable reason. TWO of them, and the count is the
  #          point: "N players are on it" and "this world has not reported a count at all" are
  #          different situations with different remedies, and collapsing them to one message
  #          would tell an operator with a broken playerMonitor that their world is busy.
  #          Predicted locally before building; the first draft of this marker wanted 1.
  # v55en -- POSITIONAL: the force-on-timeout escape hatch is checked before the idle gate.
  #          isIdle now always refuses a busy world, so max-wait+force is the operator's only
  #          way to update one -- and it is unreachable if the gate runs first.
  # v55eo -- both auto-update surfaces carry the BETA badge, on the heading's own line.
  #          NOT a count of "BETA" in the file: the per-world beta pill already put 8 in there.
  # v55ep -- the selects name Off as the default.
  # v55eq -- wants 0: nothing in the tree turns auto-update on by itself.
  v55el=$(awk '/player_count_at </{f=NR} f&&NR>f&&NR<=f+3&&/return 0/{n++} END{print n+0}' /opt/stateless/engine/tools/updateApplier)
  v55em=$(grep -cF "update_last_result='Waiting:" /opt/stateless/engine/tools/updateApplier)
  zFrc=$(grep -n 'onTimeout" = "force"' /opt/stateless/engine/tools/updateApplier | head -1 | cut -d: -f1)
  zIdl=$(grep -n 'if ! isIdle' /opt/stateless/engine/tools/updateApplier | head -1 | cut -d: -f1)
  v55en=0
  if [ -n "$zFrc" ] && [ -n "$zIdl" ]; then
    [ "$zFrc" -lt "$zIdl" ] && v55en=1
  fi
  v55eo=$(( $(grep -c 'Per-World Update Settings.*BETA' /opt/stateless/nginx/www/admin/index.php) \
          + $(grep -c "sectionHead('Automatic Updates.*BETA" /opt/stateless/nginx/www/admin/index.php) ))
  v55ep=$(grep -c 'Off (default)' /opt/stateless/nginx/www/admin/index.php)
  v55eq=$(grep -rlE "autoUpdateMode[ ]*=[ ]*1|autoupdate_mode[ ]*=[ ]*1" /opt/stateless/engine /opt/stateless/nginx/www/admin 2>/dev/null | grep -v vendor | grep -v gridphp | wc -l | tr -d ' ')

  # --- 2.55: the in-flight pills have labels (v55er..v55es) ---------------------------------
  #
  # 'creating', 'updating' and 'broken' were in NEITHER label map, and the fallback is the raw
  # column value -- so the stuck world above showed a pulsing lowercase "updating" with no
  # capital letter. Two maps, because the JS copy is what the 5-second poll uses: a mode in
  # only the PHP map renders correctly on load and reverts on the first refresh.
  #
  # v55er -- 6 = three modes x two maps.
  # v55es -- 'broken' has a CSS rule. A label with no rule renders as a bare grey pill, so a
  #          world needing attention looks merely stopped.
  v55er=$(grep -cE "'(creating|updating|broken)' *(=>|:) *'" /opt/stateless/nginx/www/admin/index.php)
  v55es=$(grep -c '^\.status-badge\.broken' $zcss)

  # --- 2.55: bulk "forget" never selects a setting still in force (v55et..v55fa) -----------
  #
  # The unmatched panel lists two kinds of row that read almost identically and have opposite
  # consequences -- "the mod dropped this setting" (dead) and "the mod has not written its
  # config yet" (STILL APPLIED, matches again on the mod's next load). Every row has a delete
  # button, `reset: true` removes the only copy, and a dozen overrides are already suspected
  # lost to the unconfirmed single-row version. A bulk control on that panel is one click that
  # can destroy an arbitrary number of live settings, so selection keys on a FLAG computed
  # where the difference is known -- never on the English reason sentence.
  #
  # Semantics and six mutation proofs: dev_tools/test-stale-bulk-forget.php (23).
  #
  # v55et -- the flag is set at BOTH classification sites.
  # v55eu -- POLARITY: the still-applied branch is explicitly false. A marker that only found
  #          the key present would pass with it flipped to true, which is the data-loss bug.
  # v55ev -- a self-installed plugin reading the file downgrades safe back to not-safe, so
  #          "select the safe ones" cannot tick a row whose own text says "Do not forget it".
  # v55ew -- the selector keys on data-safe.
  # v55ex -- THE REGRESSION MARKER, wants 0: no "select all" path, and no selector that
  #          matches the reason prose.
  # v55ey -- 2 = both delete paths (single row and bulk) call confirm().
  # v55ez -- the checkbox is pre-ticked only when the row is safe.
  # v55fa -- still-applied rows are visibly badged, not merely left unticked. ONE site: the
  #          badge. The confirm dialog says "STILL BEING APPLIED", a deliberately different
  #          string, so this does not accidentally count the dialog and still read 1 if the
  #          badge were deleted. Predicted locally; the first draft wanted 2.
  zmc=/opt/stateless/nginx/www/includes/modconfigs.php
  zwc=/opt/stateless/nginx/www/admin/world_configs.php
  v55et=$(grep -c "'safe_to_forget'" $zmc)
  v55eu=$(grep -cF "'safe_to_forget' => false]" $zmc)
  v55ev=$(grep -cF "'safe_to_forget' => empty(\$dll)" $zmc)
  v55ew=$(grep -cF "dataset.safe === '1'" $zwc)
  v55ex=$(awk "/function selectStale\(/{f=1} f{print} f&&/^\t\t\}/{exit}" $zwc | grep -cE "which === 'all'|has not written|does not use this setting")
  v55ey=$(awk "/function dropStale(Selected)?\(/{f=1} f&&/confirm\(/{n++} END{print n+0}" $zwc)
  v55ez=$(grep -cF "\$sSafe ? 'checked' : ''" $zwc)
  v55fa=$(grep -c 'STILL APPLIED' $zwc)

  # --- 2.55: packaging never moves the ENGINE's cwd (v55fb..v55fd) --------------------------
  #
  # packageClient() and packageClientConfig() each did a bare `cd "$stage"` with nothing to put
  # it back -- two cd sites in the whole engine, zero ways back. packageClient() runs from the
  # MAIN LOOP, a bash process that lives for weeks, so after the first package the engine's cwd
  # sat inside whichever world it packaged last. Delete or re-create that world and the cwd is
  # a dead inode, after which every child process bash spawns prints
  #     shell-init: error retrieving current directory: getcwd: ...
  # at startup, forever, until the engine restarts. Reported by an operator who could not place
  # it; measured live as /proc/<engine>/cwd -> .../worlds/Midgard/client. Non-fatal, which is
  # why it survived this long.
  #
  # Behavioural proof (runs the real function and compares $PWD across the call, which no grep
  # can do): dev_tools/test-engine-cwd-stays-put.sh (10).
  #
  # v55fb -- THE REGRESSION MARKER, wants 0: no statement-level `cd "` anywhere in the engine.
  #          Scoping is the fix, so the thing to forbid is a cd that is not inside `( `.
  # v55fc -- both zips run inside a subshell.
  # v55fd -- both sites still PROBE cd-ability first, so an un-enterable staging tree stays
  #          fatal and named instead of degrading into a zip exit status.
  v55fb=$(grep -hE '^[[:space:]]+cd "' $zfun $zeng 2>/dev/null | grep -vE '\(\s*cd ' | grep -vc '^\s*#')
  v55fc=$(grep -cE '^\s+\( cd "\$stage" && zip' $zfun)
  v55fd=$(grep -cE 'if ! \( cd "\$stage" \)' $zfun)
  # 2.55 RESTORE STOPS THE WORLD -- the defect that silently overwrote a restored world.
  #
  # worldRestore asked `supervisorctl status` to decide whether to stop the world. It runs as
  # the `phvalheim` user (adminAPI.php launches it) and supervisord.conf is 0660 root:root, so
  # that call exits NON-ZERO on a permission error -- which `[ $? -eq 0 ]` read as "not
  # running". The stop was skipped, the backup went in under a live Valheim, and the closing
  # `mode='update'` made the ENGINE (root) stop it cleanly -- so Valheim saved its in-memory
  # world over the files just restored. Every step reported success.
  #
  # Markers are measured against the COMMENT-STRIPPED file ($zrst). The first cut of the test
  # counted the comments I wrote about the bug and read 3 supervisorctl calls on the FIXED
  # file: a marker that matches the prose explaining a fix fails hardest when the fix is right.
  #
  # Behavioural proof (a real decoy process the real pgrep matches, which no grep can do):
  # dev_tools/test-restore-stops-the-world.sh (11), with --control against HEAD~ where the
  # two data-loss assertions must FAIL.
  #
  # v55fe -- THE REGRESSION MARKER, wants 0: not one supervisorctl call left in worldRestore.
  #          Every one of them was a no-op under the uid that actually runs this script.
  # v55ff -- the stop is asked for through worlds.mode, which the engine performs as root.
  # v55fg -- the confirmation reads the PROCESS TABLE, anchored [v]alheim_server so the pgrep
  #          cannot match its own invocation.
  # v55fh -- an un-stoppable world is FATAL. A restore that refuses is recoverable; one that
  #          half-works is not.
  # v55fi -- wants 0: step 8 no longer claims the world "started successfully" or was
  #          "queued". Neither was ever true, and the engine's update branch ends on
  #          mode='stopped' by design, so nothing could have started it.
  # 2.55 UPDATE HANDOFF -- the "mod rebuild failed" five seconds in, on a rebuild that never ran.
  #
  # Brian's Settings -> Updates run on 'Midgard'. Two defects compounded:
  #
  #  * stopWorldAndWait returned as soon as the PROCESS died. The engine's stop branch loops
  #    `sleep 10; worldProcessRunning` and writes mode='stopped' only after a sleep in which
  #    the process was already gone -- so it ran ~10s past the kill and its LAST act was a
  #    mode write, landing on top of the applier's mode='update'. Both writes in the same
  #    second of the real log. The rebuild was never requested.
  #  * waitForEngineUpdate broke on the first non-update mode, so a mode that was ALREADY
  #    terminal ended the wait instantly -- "finished" and "never started" were one
  #    observation -- and then judged the run by worlds.status, which NOTHING ever clears.
  #    Midgard carried status='failed' from hours earlier; I read it from the database eight
  #    minutes before the update that then "failed".
  #
  # Behavioural proof (a real two-writer race against a stub engine, with a naive-shape
  # control that must lose the write): dev_tools/test-update-handoff-race.sh (9).
  #
  # Measured against the COMMENT-STRIPPED file: the comments above this fix quote the old
  # behaviour, and a marker that matches the prose explaining a fix fails when the fix is right.
  #
  # v55fj -- the stop requires BOTH the engine's mode write AND the process gone.
  # v55fk -- wants 0: no unguarded "break on any other mode" left in a mode wait.
  # v55fl -- the wait records whether the rebuild was ever seen running.
  # v55fm -- clearPriorVerdict exists and is called (definition + call = 2).
  # v55fn -- it clears worlds.status, which is the field the rebuild is judged on.
  # v55fo -- the clear runs BEFORE the first phase. Positional: after, it would wipe the
  #          verdict this run just earned instead of the stale one it inherited.
  # 2.55 STRANDED UPDATE STATE -- reported live on the :rc by a Discord operator.
  #
  # He restarted the container during a world update. The world then said "Updating" forever
  # AND its Start button worked. Both at once is the tell: they are read from DIFFERENT
  # columns. reconcileStrandedWorlds only ever knew about worlds.mode; the pill comes from
  # worlds.update_state via `update_state === 'updating' && update_phase` in admin/index.php.
  #
  # During the longest phase of an update the two legitimately disagree -- updateApplier sets
  # update_state='updating' up front, then stops the world properly, so while steamcmd runs
  # for minutes mode is 'stopped' and update_state is 'updating'. Kill the container there and
  # the mode sweep skips the world CORRECTLY ('stopped' is the truth), while nothing anywhere
  # clears update_state: every path that does lives inside the applier that died.
  #
  # Behavioural proof, with the discriminating fixture mode='stopped' + update_state='updating'
  # (stranding the mode too would be fixed by the old sweep and prove nothing):
  # dev_tools/test-stranded-world-recovery.sh part 8 (50 total).
  #
  # v55fp -- the sweep exists.
  # v55fq -- it is CALLED. Positional: it must run before the mode sweep's early return, since
  #          the reported case has no stranded mode at all and the function would return first.
  # v55fr -- an interrupted update is reported as interrupted.
  # v55fs -- wants 0: it never lands on 'idle'. That word means "checked, nothing to do", a
  #          verdict an interrupted update never reached -- the same lie as "Unknown is not
  #          up to date".
  # v55ft -- a stranded update-check spinner is cleared too (same shape, different owner).
  zsus=$(sed -n '/^function reconcileStrandedUpdateState/,/^}$/p' /opt/stateless/engine/includes/0-functions.sh)
  zswb=$(sed -n '/^function reconcileStrandedWorlds/,/strandedModes=/p' /opt/stateless/engine/includes/0-functions.sh)
  v55fp=$(echo "$zsus" | grep -c '^function reconcileStrandedUpdateState')
  v55fq=$(echo "$zswb" | grep -c 'reconcileStrandedUpdateState')
  v55fr=$(echo "$zsus" | grep -c "update_state='failed'")
  v55fs=$(echo "$zsus" | grep -c "update_state='idle'")
  v55ft=$(echo "$zsus" | grep -c 'update_check_state=NULL')
  zupd=$(grep -vE '^[[:space:]]*#' /opt/stateless/engine/tools/updateApplier)
  zuClr=$(echo "$zupd" | grep -n 'clearPriorVerdict "$worldName"' | head -1 | cut -d: -f1)
  zuBak=$(echo "$zupd" | grep -n 'setPhase "$worldName" "backup"' | head -1 | cut -d: -f1)
  v55fj=$(echo "$zupd" | grep -c 'mode" = "stopped" \] && ! worldProcessRunning')
  v55fk=$(echo "$zupd" | grep -cE '^\s+\*\)\s+break\s*;;')
  v55fl=$(echo "$zupd" | grep -c 'sawRebuild')
  v55fm=$(echo "$zupd" | grep -c 'clearPriorVerdict')
  v55fn=$(echo "$zupd" | grep -c "status=''")
  v55fo=$([ -n "$zuClr" ] && [ -n "$zuBak" ] && [ "$zuClr" -lt "$zuBak" ] && echo 1 || echo 0)
  zrst=$(grep -vE '^[[:space:]]*#' /opt/stateless/engine/tools/worldRestore)
  v55fe=$(echo "$zrst" | grep -c 'supervisorctl')
  v55ff=$(echo "$zrst" | grep -cF "SQL \"UPDATE worlds SET mode='stop' WHERE name='\$worldName';\"")
  v55fg=$(echo "$zrst" | grep -c 'pgrep -f "worlds/\$1/game/\[v\]alheim_server')
  v55fh=$(echo "$zrst" | grep -c 'did not stop after \${stopWaited}s, so nothing has been restored')
  v55fi=$(echo "$zrst" | grep -ci 'started successfully\|engine will start when ready')
  v56bq=$(grep -cF '$unmatchedOnly = isset($_GET[' /opt/stateless/nginx/www/admin/world_configs.php)
  v56br=$(grep -cF "return \$f['mod_id'] === null;" /opt/stateless/nginx/www/admin/world_configs.php)
  v56bs=$(grep -cF "m.mod_id === null ? '&unmatched=1'" /opt/stateless/nginx/www/admin/index.php)
  v56bt=$(grep -c "function cfgGoBack" /opt/stateless/nginx/www/admin/world_configs.php)
  v56bu=$(grep -cF 'onclick="return cfgGoBack();"' /opt/stateless/nginx/www/admin/world_configs.php)
  v56bv=$(grep -cF "new URL(document.referrer).origin === location.origin" /opt/stateless/nginx/www/admin/world_configs.php)
  v56bw=$(grep -cF 'href="index.php#mods-configs=' /opt/stateless/nginx/www/admin/world_configs.php)
  v56bx=$(grep -cF 'edit_world.php?world=<?php echo urlencode($world); ?>">Back to Mods' /opt/stateless/nginx/www/admin/world_configs.php)
  v56by=$(grep -cF "Showing unmatched files only" /opt/stateless/nginx/www/admin/world_configs.php)
  # 2.56 -- the join code survives log rotation, and is never served past its session.
  #
  # A modded crossplay world passes settings.maxLogSize during startup; logRotater.sh (cp +
  # truncate, one generation) moved its only join-code mentions out of the live log, and with
  # nobody joining to re-print it the dashboard said "waiting for its join code" for 35 hours
  # on a world that was up the whole time. Fixed in two halves that implement ONE rule:
  # playerMonitor (writer) remembers the code in worlds.join_code from `.log.1` + live;
  # getWorldJoinCode() (reader) reads the same history and falls back to the remembered code.
  #
  # SAFETY markers -- the fix must never serve a previous session's code, which fails silently:
  #   v56cd  reader: a visible session start with no code after it is NULL, never the
  #          remembered code. 0 here with v56ch=1 means the DB fallback ships without its gate.
  #   v56cl  writer: a new session FORGETS the remembered code.
  #   v56cb  reader: `.log.1` is only joined on when it adjoins the live tail -- without it a
  #          live log past the 4 MB cap serves the old session's code (proven by mutation).
  v56ca=$(grep -c "function phvWorldLogPath" /opt/stateless/nginx/www/includes/db_gets.php)
  v56cb=$(grep -cF '(@filesize(phvWorldLogPath($world)) <= $cap) ?' /opt/stateless/nginx/www/includes/db_gets.php)
  v56cc=$(grep -c "function phvSessionStartPos" /opt/stateless/nginx/www/includes/db_gets.php)
  v56cd=$(grep -cF 'if (phvSessionStartPos($hist) !== false) { return NULL; }' /opt/stateless/nginx/www/includes/db_gets.php)
  v56ce=$(grep -c "function phvLastJoinCode" /opt/stateless/nginx/www/includes/db_gets.php)
  # Live path, history path and (2.57) the engine-mark path all go through the same scope +
  # match pair. 3, and only 3.
  v56cf=$(grep -cF 'phvLastJoinCode(phvSessionScope(' /opt/stateless/nginx/www/includes/db_gets.php)
  v56cg=$(grep -cF '$gen > 0 ? $log . "." . $gen : $log' /opt/stateless/nginx/www/includes/db_gets.php)
  v56ch=$(grep -cF 'return phvRememberedJoinCode($pdo, $world);' /opt/stateless/nginx/www/includes/db_gets.php)
  # Every caller passes $pdo. A leftover one-argument call is a fatal ArgumentCountError on
  # that page -- the public card, the api poll or the admin dashboard -- so count both ways
  # across the WHOLE served tree rather than enumerating the callers. v56cj is 8: the seven
  # calls (3 in db_gets.php, 2 api.php, 2 authenticated.php) PLUS the definition's own line,
  # which matches the same text -- predicted 7 and measured 8 before this was written down.
  v56ci=$(grep -rhoE 'getWorldJoinCode\(\$(world|myWorld)\)' /opt/stateless/nginx/www | grep -c .)
  v56cj=$(grep -rhoE 'getWorldJoinCode\(\$pdo, \$(world|myWorld)\)' /opt/stateless/nginx/www | grep -c .)
  v56ck=$(grep -c 'addColumn worlds join_code "VARCHAR(16) NULL"' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  # Writer: reads the history, forgets on a new session, and every count grep reads the
  # history too -- a live-only grep left behind is the rotation hole reopening.
  v56cm=$(grep -cF '[ -f "$logFile.1" ] && cat "$logFile.1"; cat "$logFile"; } > "$histFile"' /opt/stateless/engine/tools/playerMonitor)
  v56cl=$(grep -cF 'SET join_code=NULL WHERE' /opt/stateless/engine/tools/playerMonitor)
  v56cn=$(grep -cE 'grep -ha.*"\$logFile"' /opt/stateless/engine/tools/playerMonitor)
  # 2.58: want 0, was 3. The three history greps were the COUNT readers; the count comes from the
  # Companion's file now and reads no log at all. The join code still reads the history (v56cm).
  v56co=$(grep -cE 'grep -ha.*"\$histFile"' /opt/stateless/engine/tools/playerMonitor)
  # The unknown count is unknown: player_count_at goes NULL with it, so updateApplier's
  # isIdle() can never read a rotated-away count as a fresh zero and restart an occupied world.
  # Want 4 since 2.58: the "unknown" shape (count 0, time NULL) is written by the opt-out gate,
  # by a missing roster file, by a stale/unparseable one, and for every non-running world --
  # four sites, one meaning, the one this marker exists to protect (never a confident zero).
  v56cp=$(grep -cF "player_count=0, player_count_at=NULL, player_count_source='none'" /opt/stateless/engine/tools/playerMonitor)
  # 2.56 -- plugin GUIDs are learned for EVERY world at boot, not only after a rebuild.
  #
  # Discord, 2026-10-19: a ValheimPlus fork's 471-setting config sat under "Unmatched config
  # files". Its DLL declares exactly the config's name as its GUID; the GUID had simply never
  # been learned, because learning ran only after a full install or an "Apply to players". The
  # boot backfill learns, then re-attributes -- in that order, or the re-attribute has nothing
  # new to use. v56cw is the order; a backfill that re-attributes first ships looking complete.
  v56cq=$(grep -c '^def guids_installed' /opt/stateless/engine/tools/pluginGuids.py)
  v56cr=$(grep -cF 'declared = guids_in_zip(path) if path else guids_installed(world, pkg_name)' /opt/stateless/engine/tools/pluginGuids.py)
  v56cs=$(grep -cF 'out.append((int(mod_id), path if os.path.isfile(path) else None, name))' /opt/stateless/engine/tools/pluginGuids.py)
  v56ct=$(grep -c '^def world_zips' /opt/stateless/engine/tools/pluginGuids.py)
  v56cu=$(grep -cE '^if ! /opt/stateless/engine/tools/pluginGuids.py --all --learn; then' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  v56cv=$(grep -cE '^if ! /opt/stateless/engine/tools/modConfigs.py --reattribute --all; then' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  _l=$(grep -nE '^if ! /opt/stateless/engine/tools/pluginGuids.py --all --learn; then' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh | head -1 | cut -d: -f1)
  _r=$(grep -nE '^if ! /opt/stateless/engine/tools/modConfigs.py --reattribute --all; then' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh | tail -1 | cut -d: -f1)
  v56cw=0; [ -n "$_l" ] && [ -n "$_r" ] && [ "$_l" -lt "$_r" ] && v56cw=1
  # 2.56 -- an operator can match an unmatched config file to a mod by hand ("we detected an
  # orphaned config file, does it match one of your mods?", Discord 2026-10-19).
  #
  # Stored as a MANUAL row in mod_plugin_guids and resolved by ONE function, reached from both
  # the DB path (boot re-attribution) and the JSON path (live editor): v56cy is 2, and only 2,
  # because a third caller with its own rule is how the editor and the stored rows would come
  # to disagree. v56dk: the columns must exist BEFORE the boot learn step writes `learned`.
  # v56di: the file-name guard -- its first cut rejected any name containing the digit 0.
  v56cx=$(grep -c '^def resolve_guid_owners' /opt/stateless/engine/tools/modConfigs.py)
  v56cy=$(grep -cE '^[[:space:]]+return (out, )?resolve_guid_owners\(claims\)$' /opt/stateless/engine/tools/modConfigs.py)
  v56cz=$(grep -c '^function modConfigMatchFile' /opt/stateless/nginx/www/includes/modconfigs.php)
  v56da=$(grep -c '^function modConfigUnmatchFile' /opt/stateless/nginx/www/includes/modconfigs.php)
  v56db=$(grep -cE "case '(un)?matchModConfigFile':" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56dc=$(grep -cF 'class="form-select form-select-sm cfg-match-select"' /opt/stateless/nginx/www/admin/world_configs.php)
  v56dd=$(grep -cF 'onclick="return cfgUnmatch(this);"' /opt/stateless/nginx/www/admin/world_configs.php)
  v56de=$(grep -cF 'class="alert alert-info cfg-match-prompt"' /opt/stateless/nginx/www/admin/world_configs.php)
  v56df=$(grep -cF 'ON DUPLICATE KEY UPDATE learned = 1' /opt/stateless/engine/tools/pluginGuids.py)
  v56dg=$(grep -c 'INSERT IGNORE INTO mod_plugin_guids' /opt/stateless/engine/tools/pluginGuids.py)
  # Anchored on text with NO `$` in it. The first cut was "$m['manual_guids'] = " in double
  # quotes: the verify shell expanded $m -- an older marker's variable -- and the pattern read 0
  # in the real build while passing in a standalone check where $m happened to be unset.
  v56dh=$(grep -cF "['manual_guids'] = " /opt/stateless/nginx/www/includes/modconfigs.php)
  v56di=$(grep -cF '#^[^/\\\\\x00]+\.cfg$#' /opt/stateless/nginx/www/includes/modconfigs.php)
  v56dj=$(grep -cE '^addColumn mod_plugin_guids (learned|manual) ' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  _c=$(grep -nE '^addColumn mod_plugin_guids manual ' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh | head -1 | cut -d: -f1)
  v56dk=0; [ -n "$_c" ] && [ -n "$_l" ] && [ "$_c" -lt "$_l" ] && v56dk=1
  # 2.56 -- settings.phvalheimClientURL is retired. Nothing had read it since 2.53 removed the
  # manifest's "Get the app" button, yet it was a REQUIRED field, and leaving it blank put a
  # false red warning on every player's page. The download menu builds per-platform links from
  # GitHub releases. The column stays as a record; nothing served may read it again.
  v56dl=$(grep -rhoF '$phvalheimClientURL' /opt/stateless/nginx/www --include=*.php | grep -c .)
  v56dm=$(grep -c 'id="ss-phvalheimClientURL"' /opt/stateless/nginx/www/admin/index.php)
  v56dn=$(grep -c 'setup-phvalheimClientURL' /opt/stateless/nginx/www/admin/setup.php)
  v56do=$(grep -c 'Client Download URL is missing' /opt/stateless/nginx/www/public/authenticated.php)
  # 2.56 -- the download menu survives the GitHub releases API being unavailable (Discord report:
  # "No published release is available right now" with 2.0.15 published). releases/latest is
  # the un-metered fallback, a /tmp cache covers an unwritable volume, and a failure backs off.
  v56dp=$(grep -c '^function phvFetchLatestPublishedRelease' /opt/stateless/nginx/www/includes/git.php)
  v56dq=$(grep -cF '$latest = $fetchLatest($slug);' /opt/stateless/nginx/www/includes/git.php)
  v56dr=$(grep -cF "define('PHV_RELEASE_CACHE_FALLBACK'" /opt/stateless/nginx/www/includes/git.php)
  v56ds=$(grep -c '^	clearstatcache();' /opt/stateless/nginx/www/includes/git.php)
  v56dt=$(grep -cF '< PHV_RELEASE_FAIL_BACKOFF' /opt/stateless/nginx/www/includes/git.php)
  # 2.56 server health: one list of checks on the dashboard (includes/health.php). The old
  # critical-config banner and the players'-page retention warning are gone (both want 0).
  v56du=$(grep -c '^function phvServerHealth' /opt/stateless/nginx/www/includes/health.php)
  v56dv=$(grep -c '^function phvHealthRule' /opt/stateless/nginx/www/includes/health.php)
  v56dw=$(grep -cF "case 'getServerHealth':" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56dx=$(grep -cF 'id="serverHealthStrip"' /opt/stateless/nginx/www/admin/index.php)
  v56dy=$(grep -cF 'showServerHealthModal(); return false;' /opt/stateless/nginx/www/admin/index.php)
  v56dz=$(grep -cF 'id="criticalConfigBanner"' /opt/stateless/nginx/www/admin/index.php)
  v56ea=$(grep -cF 'Backup retention is not configured' /opt/stateless/nginx/www/public/authenticated.php)
  v56eb=$(grep -cF 'record_file="/opt/stateful/cache/analyticsPush.json"' /opt/stateless/engine/tools/pushAnalytics.sh)
  # 2.56 event log: phvlog + operations in the engine conf; no raw echo-with-date lines left;
  # the main loop opens/closes operations; PHP writer/readers; the Logs pages; the viewer
  # allowlist; Hugin's tools; retention in the rotater. Never a $ inside double quotes here.
  v56ec=$(grep -c '^function phvlog' /opt/stateless/engine/includes/phvalheim-static.conf)
  v56ed=$(grep -c '^function phvOpBegin' /opt/stateless/engine/includes/phvalheim-static.conf)
  v56ee=$(grep -cF 'echo "`date` [NOTICE : phvalheim]' /opt/stateless/engine/phvalheim)
  v56ef=$(grep -cF 'echo "`date` [NOTICE : phvalheim]' /opt/stateless/engine/includes/0-functions.sh)
  v56eg=$(grep -cF 'phvOpBegin "$worldMode"' /opt/stateless/engine/phvalheim)
  v56eh=$(grep -cF 'phvWorldSessionMark "$worldName"' /opt/stateless/engine/phvalheim)
  v56ei=$(grep -c '^function phvEvent(' /opt/stateless/nginx/www/includes/events.php)
  v56ej=$(grep -cF "case 'getWorldTimeline':" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56ek=$(grep -c 'phvLogFileAllowed(' /opt/stateless/nginx/www/admin/readLog.php)
  v56el=$(grep -cF 'id="logsNavItem"' /opt/stateless/nginx/www/admin/index.php)
  v56em=$(grep -cF 'readLog.php?logfile=valheimworld_' /opt/stateless/nginx/www/admin/index.php)
  v56en=$(grep -cF 'readLog.php?logfile=php.log' /opt/stateless/nginx/www/admin/index.php)
  v56eo=$(grep -c '^function aiToolLastOperation' /opt/stateless/nginx/www/includes/aicontext.php)
  v56ep=$(grep -cF 'CREATE TABLE phv_events' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  v56eq=$(grep -cF 'CREATE TABLE phv_operations' /opt/stateless/engine/dbUpdates/dbUpdate_2.56.sh)
  v56er=$(grep -cF 'DELETE FROM phv_events' /opt/stateless/engine/tools/logRotater.sh)
  v56es=$(grep -cF 'getWorldTimeline' /opt/stateless/nginx/www/admin/world_logs.php)
  v56et=$(grep -cF 'getLogFiles' /opt/stateless/nginx/www/admin/logs.php)
  v56eu=$(grep -cF "phvEventSource('hugin')" /opt/stateless/nginx/www/includes/aiactions.php)
  v56ev=$(grep -c 'phvEvent(' /opt/stateless/nginx/www/includes/db_sets.php)
  v56ew=$(grep -c '^PHV_LOG_SOURCE=' /opt/stateless/engine/tools/updateApplier)
  # 2.56 log viewer + dashboard follow-ups. ex/ey: an operation closes with a worded summary
  # (phvOpSummary), not the world's bare final mode. ez/fa: the world timeline returns the
  # operations on EVERY tab (negative: the old 'valheim' ? [] branch; positive: the call).
  # fb: begin/end markers in the stream. fc/fd: the Configure column is gone from both world
  # tables (positive pair: their two Resources headers; a third table also says Actions). fe/ff: the catalogue card is no longer in a two-col grid, and its
  # maintenance list carries the side-by-side class. fg-fi: the full-width panel CSS and the
  # one-line storage rows. fj/fk: the JS row renders ONE action group (and no configHtml).
  v56ex=$(grep -c '^function phvOpSummary' /opt/stateless/engine/includes/phvalheim-static.conf)
  v56ey=$(grep -cF 'phvOpEnd ok "$(phvOpSummary' /opt/stateless/engine/phvalheim)
  v56ez=$(grep -cF "mode === 'valheim' ? [] : phvOperations" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56fa=$(grep -cF 'phvOperations($pdo, $world, 10)' /opt/stateless/nginx/www/admin/adminAPI.php)
  v56fb=$(grep -cF 'function withOpMarkers' /opt/stateless/nginx/www/admin/world_logs.php)
  v56fc=$(grep -c '<th>Configure</th>' /opt/stateless/nginx/www/admin/index.php)
  v56fd=$(grep -c '<th>Resources</th>' /opt/stateless/nginx/www/admin/index.php)
  v56fe=$(grep -cF 'dashboard-grid two-col' /opt/stateless/nginx/www/admin/index.php)
  v56ff=$(grep -c 'id="syncStatusList"' /opt/stateless/nginx/www/admin/index.php)
  v56fl=$(grep -cF 'class="ms-links"' /opt/stateless/nginx/www/admin/index.php)
  v56fm=$(grep -c '<div class="nav-section-title">Server</div>' /opt/stateless/nginx/www/admin/index.php)
  v56fn=$(grep -c '<div class="nav-section-title">Logs</div>' /opt/stateless/nginx/www/admin/index.php)
  v56fo=$(grep -c 'manual_mod_sync' /opt/stateless/nginx/www/admin/index.php)
  v56fp=$(grep -cF "case 'startModSync':" /opt/stateless/nginx/www/admin/adminAPI.php)
  v56fq=$(grep -cF 'async function startModSync' /opt/stateless/nginx/www/admin/index.php)
  # fr-ft: the sync log is opened by phvalheim (redirect inside the su), chowned at boot, and
  # the API launcher falls back to /dev/null on a root-owned file instead of silently not running.
  v56fr=$(grep -cF -- "--trigger boot >> /opt/stateful/logs/modSync.log 2>&1'" /opt/stateless/engine/includes/0-functions.sh)
  v56fs=$(grep -cF 'chown phvalheim:phvalheim /opt/stateful/logs/modSync.log' /opt/stateless/engine/includes/0-functions.sh)
  v56ft=$(grep -cF 'is_writable($syncLog)' /opt/stateless/nginx/www/admin/adminAPI.php)
  # fu: the world log's operations live in a right-hand column (the same shape as logs.php),
  # not a sideways-scrolling strip across the top.
  v56fu=$(grep -c '<aside id="opsPane">' /opt/stateless/nginx/www/admin/world_logs.php)
  # fv: both viewers load the admin stylesheet (theme variables + scrollbars) -- they carried
  # their own palette and default light scrollbars until 2.56.
  v56fv=$(grep -l 'href="/css/phvalheimStyles.css' /opt/stateless/nginx/www/admin/logs.php /opt/stateless/nginx/www/admin/world_logs.php /opt/stateless/nginx/www/admin/readLog.php | wc -l)
  # 2.57 / v57aa: the interpreter itself. PHP2Shell (CVE-2026-109618, CVE-2026-109619) is a
  # pre-auth RCE in PHP's multipart parser, fixed in jammy's php8.1 8.1.2-1ubuntu2.28; 2.56
  # shipped .26 because the cached build never re-ran apt upgrade. A version COMPARISON, not a
  # grep for one string: a later security update must still pass.
  v57aa=0; dpkg --compare-versions "$(dpkg-query -W -f='${Version}' php8.1-fpm)" ge 8.1.2-1ubuntu2.28 && v57aa=1
  # v57ab: the public server block (8080, internet-facing) refuses multipart/form-data at nginx,
  # before PHP parses the body; counted inside the 8080 block only, so the rule landing in the
  # admin block by mistake (which would break its uploads) reads 0 here.
  v57ab=$(awk '/listen 8080;/{p=1} /listen 8081;/{p=0} p' /etc/nginx/sites-available/phvalheim.conf | grep -c 'if (.http_content_type ~\* "multipart/form-data")')
  v57ac=$(awk '/listen 8081;/{p=1} p' /etc/nginx/sites-available/phvalheim.conf | grep -c 'multipart/form-data')
  echo "php8.1-fpm >= 8.1.2-1ubuntu2.28 (PHP2Shell fix)=$v57aa (want 1)  public block refuses multipart=$v57ab (want 1)  admin block mentions multipart=$v57ac (want 0)"
  # v57ad/ae: the join-code reader consults the engine's session mark (phv_events log_offset)
  # before the log, so a relaunched crossplay world reads "waiting" instead of the previous
  # session's dead code. The definition and its one call in getWorldJoinCode.
  v57ad=$(grep -cF 'function phvEngineSessionMark($pdo, $world)' /opt/stateless/nginx/www/includes/db_gets.php)
  v57ae=$(grep -cF 'if (phvSessionMarkUsable($world, $mark)) {' /opt/stateless/nginx/www/includes/db_gets.php)
  echo "join-code reader: engine mark defined=$v57ad (want 1)  consulted in getWorldJoinCode=$v57ae (want 1)"
  # 2.58 / v58aa-v58al: the Docker Hub vulnerability list. 2.57 showed 2,408 findings (17
  # critical, 491 high). 2,290 were linux-libc-dev, pulled in by libpulse-dev; most of the rest
  # were software-properties-common's python stack (for an add-apt-repository that was a no-op),
  # gh (never run) and a composer vendor tree nothing referenced. Negatives first: the packages
  # that CARRIED the findings must be gone -- "libpulse0 is installed" would pass on an image
  # that still had libpulse-dev beside it.
  # Read dpkg's own record rather than dpkg-query: the predictor (predict-verify.sh) skips a
  # marker that names an image-only path like /var/lib/dpkg/status, and these can only be
  # answered inside the image. A dpkg-query form had no path and was predicted as 7 failures.
  v58aa=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="linux-libc-dev"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ab=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="software-properties-common"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ac=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="gh"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ad=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="git"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ae=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p~/^(libpulse-dev|libglib2.0-dev|libc6-dev)$/&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58af=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="inetutils-ping"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ag=$(ls -d /opt/stateless/nginx/www/vendor 2>/dev/null | wc -l)
  v58ah=$(grep -rl 'vendor/autoload' /opt/stateless/nginx/www --include='*.php' | wc -l)
  # Positives: what the removals must NOT have taken with them. libparty.so (crossplay) links
  # exactly these four sonames; steamcmd proves multiverse still resolves without
  # add-apt-repository; python3 is the mod system (it used to arrive only as a transitive dep).
  v58ai=0; for so in libpulse.so.0 libpulse-simple.so.0 libpulse-mainloop-glib.so.0 libatomic.so.1; do ldconfig -C /etc/ld.so.cache -p | grep -qE "^[[:space:]]*$so \(libc6,x86-64\)" && v58ai=$((v58ai+1)); done
  v58aj=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&p=="steamcmd"&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v58ak=$(ls /usr/bin/python3 2>/dev/null | wc -l)
  # v58al: the scanner's own verdict. The host runs docker scout on the pushed image before this
  # payload and passes the critical+high count in as SCOUT_CH; a NEW carrier (a future -dev
  # package, a vendored library) shows up here as a number instead of as a surprise on the Hub
  # page. No scout on the builder reads "unavailable" and fails on purpose: install it.
  v58al="${SCOUT_CH:-unavailable}"
  # v58am/an: the mod-sync log pane is re-rendered from state before it is polled, and the old
  # fire-and-forget poll (the blank-pane-per-refresh bug) is gone. Both, because the new line
  # beside the old one would still blink.
  v58am=$(grep -cF 'renderModSyncLogLines(def.key);' /opt/stateless/nginx/www/admin/index.php)
  v58an=$(grep -cF 'if (st && st.open) pollModSyncLog(def.key);' /opt/stateless/nginx/www/admin/index.php)
  # v58ao/ap: polls are serialised per source (a second caller waits on the one in flight) and
  # the reset-then-refetch shape that emptied the pane mid-switch is gone.
  v58ao=$(grep -cF 'if (modSyncLogInflight[src]) return modSyncLogInflight[src];' /opt/stateless/nginx/www/admin/index.php)
  v58ap=$(grep -cF 'st.lines = [];' /opt/stateless/nginx/www/admin/index.php)
  # v58aq: the pane markup is emitted by BOTH per-source renders (live and idle); the live
  # block had none, which is why the pane vanished for the duration of every sync.
  v58aq=$(grep -cF '${logPaneHtml(src)}' /opt/stateless/nginx/www/admin/index.php)
  echo "2.58 sync-log pane: rerender-before-poll=$v58am (want 1)  fire-and-forget poll=$v58an (want 0)  poll serialised=$v58ao (want 1)  reset-then-refetch=$v58ap (want 0)  pane in both renders=$v58aq (want 2)"
  # v58ar/as: a forced sync reports progress THROUGH the dependency-graph write. The run's
  # phase_pct rides in the same mysql invocation as each INSERT batch (80..98; finish() owns
  # 100) and a log line lands every few seconds. Before: one waypoint at 80, then forty
  # seconds of nothing. Guarded live by dev_tools/test-modsync-progress.sh.
  v58ar=$(grep -cF 'UPDATE mod_sync_runs SET phase_pct={min(pct, 98)} WHERE id={run.id};' /opt/stateless/engine/tools/modSync.py)
  v58as=$(grep -cF 'of {total:,} edge(s) written' /opt/stateless/engine/tools/modSync.py)
  # v58at..v58ba: a running world's row is no taller than a stopped one. PLAYERS rides in the
  # Status pill and an available update is a badge on the Settings button; the Resources cell
  # holds MEM and HEALTH only. Three render sites (PHP online row, JS template, updateWorldRow
  # on every poll) must all agree -- the 5s poll replaces the pill and the button, so a site
  # that forgets the count or the badge wipes it five seconds after the page loads.
  v58at=$(grep -cF '<span class="resource-label">PLAYERS</span>' /opt/stateless/nginx/www/admin/index.php)
  v58au=$(grep -cF '<span class="resource-label">UPDATE</span>' /opt/stateless/nginx/www/admin/index.php)
  v58av=$(grep -cF '<?php echo playersPillHtml($world); ?>' /opt/stateless/nginx/www/admin/index.php)
  v58aw=$(grep -cF 'Settings<?php echo updateBadgeHtml($world); ?></a>' /opt/stateless/nginx/www/admin/index.php)
  v58ax=$(grep -cF "\${isOnline ? playersPillHtml(world) : ''}" /opt/stateless/nginx/www/admin/index.php)
  v58ay=$(grep -cF 'Settings${updateBadgeHtml(world)}</a>' /opt/stateless/nginx/www/admin/index.php)
  v58az=$(grep -cF "insertAdjacentHTML('beforeend', updateBadgeHtml(world));" /opt/stateless/nginx/www/admin/index.php)
  v58ba=$(grep -cE '^\.(status-players|update-badge) \{' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "2.58 sync progress: pct per batch=$v58ar (want 1)  progress line=$v58as (want 1)"
  # v58bb..v58bk: the update badge is recomputed the moment an update ends and names the mods;
  # player counts are opt-in. The flags are written ONLY by updateChecker.py (cron, 6-hourly,
  # running worlds), so a hand-updated stopped world kept a stale badge: the engine's update
  # block now runs the checker for that world. The server-rendered row literal in
  # getWorldsData() never carried the player/update fields (every release to 2.58), so the PHP
  # render was empty until the first poll -- v58bj is that literal. Live: test-update-badge-
  # after-update.sh, test-player-counts-setting.sh, test-admin-row-consolidation.js.
  v58bb=$(grep -cF 'update_mods_list={q(chr(10).join(stale))}' /opt/stateless/engine/tools/updateChecker.py)
  v58bc=$(grep -cF "updateChecker.py --world '\$worldName'" /opt/stateless/engine/phvalheim)
  v58bd=$(grep -cF 'countsEnabled=$(SQL "SELECT IFNULL(playerCountsEnabled,0) FROM settings LIMIT 1;")' /opt/stateless/engine/tools/playerMonitor)
  v58be=$(grep -cF 'id="ss-playerCountsEnabled"' /opt/stateless/nginx/www/admin/index.php)
  v58bf=$(grep -cF "'playerCountsEnabled' => 'int'," /opt/stateless/nginx/www/admin/adminAPI.php)
  v58bg=$(grep -c '^addColumn settings playerCountsEnabled ' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58bh=$(grep -c '^addColumn worlds update_mods_list ' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58bi=$(grep -cF "IFNULL(update_mods_list,'') AS update_mods_list FROM worlds ORDER BY name" /opt/stateless/nginx/www/admin/index.php /opt/stateless/nginx/www/admin/adminAPI.php | awk -F: '{s+=$2} END {print s+0}')
  v58bj=$(grep -cF "'update_mods_list' => (string)(\$row['update_mods_list'] ?? '')," /opt/stateless/nginx/www/admin/index.php)
  v58bk=$(grep -cF "AS player_counts_enabled FROM worlds WHERE name" /opt/stateless/nginx/www/includes/db_gets.php)
  # 2.58 sixth round: the Player Counts switch is RETIRED (counts are real), so v58bd/be/bf/bg/bk
  # now want 0 and v58cl wants the dropColumn line. The ALTER COLUMN line is gone too (v58bt -> 0).
  echo "2.58 update badge + player counts: checker names mods=$v58bb (want 1)  engine re-check=$v58bc (want 1)  monitor gate=$v58bd (want 0, retired)  settings switch=$v58be (want 0, retired)  api field=$v58bf (want 0, retired)  migration setting=$v58bg (want 0, retired)  migration column=$v58bh (want 1)  selects carry list=$v58bi (want 2)  php row literal=$v58bj (want 1)  updates tab flag=$v58bk (want 0, retired)"
  # v58bl..v58bw: the player count is REAL (the Companion on the dedicated server writes its
  # roster; playerMonitor reads the file, never the log), the count shows only while running,
  # version strings are normalised so "3.5.8" can never flag an update of 3.5.8 -> "3.5.8", and
  # a world's supervisor program is NAME PORT quoted (an empty password used to swallow the
  # port) and is regenerated on start when missing. Live: test-world-player-telemetry.sh,
  # test-playerMonitor.sh, test-startworld-args.sh, test-player-counts-setting.sh.
  v58bl=$(tr -d '\000' < /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | grep -aq 'player_stats.json' && echo 1 || echo 0)
  v58bm=$(tr -d '\000' < /opt/stateless/games/valheim/custom_plugins/PhValheimCompanion/PhValheimCompanion.dll | grep -aq 'PlayerTelemetry' && echo 1 || echo 0)
  v58bn=$(grep -cF 'data/PhValheim.Companion/player_stats.json"' /opt/stateless/engine/tools/playerMonitor)
  v58bo=$(grep -c 'now \[0-9\]' /opt/stateless/engine/tools/playerMonitor)
  v58bp=$(grep -cF 'readCompanionCount "$worldName"' /opt/stateless/engine/tools/playerMonitor)
  v58bq=$(grep -cF 'clean_version(' /opt/stateless/engine/tools/modSync.py)
  v58br=$(grep -cF 'have, want = norm(have), norm(want)' /opt/stateless/engine/tools/updateChecker.py)
  v58bs=$(grep -cF 'UPDATE mods SET latest_version=TRIM' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58bt=$(grep -cF 'ALTER COLUMN playerCountsEnabled SET DEFAULT 1' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58bu=$(grep -cF "if ((\$world['mode'] ?? '') !== 'running') return '';" /opt/stateless/nginx/www/admin/index.php)
  v58bv=$(grep -cF "if (world.mode !== 'running') return '';" /opt/stateless/nginx/www/admin/index.php)
  v58bw=$(grep -cF 'startWorld.sh \"$worldName\" \"$worldPort\"' /opt/stateless/engine/includes/0-functions.sh)
  v58bx=$(grep -cF 'elif [ -n "$2" ]; then' /opt/stateless/games/valheim/scripts/startWorld.sh)
  v58by=$(grep -cF 'createSupervisorWorldConfig "$worldName" "$healPassword" "$healPort"' /opt/stateless/engine/phvalheim)
  echo "2.58 real player count: companion writes file=$v58bl (want 1)  telemetry class=$v58bm (want 1)  monitor reads file=$v58bn (want 1)  log inference=$v58bo (want 0)  count before log part=$v58bp (want 1)"
  # v58bz/v58ca: no copy of the admin or public UI may still say the count is read from the
  # world log / best-effort / approximate (the Companion reports it); both pill titles credit it.
  v58bz=$(grep -ci 'read from the world log\|read from the server log\|read from the world&rsquo;s log\|read from each world&rsquo;s server log\|Player counts are best-effort\|&middot; approximate' /opt/stateless/nginx/www/admin/index.php /opt/stateless/nginx/www/public/authenticated.php | awk -F: '{s+=$2} END{print s+0}')
  v58ca=$(grep -cF 'Reported by the PhValheim Companion running on this world' /opt/stateless/nginx/www/admin/index.php /opt/stateless/nginx/www/public/authenticated.php | awk -F: '{s+=$2} END{print s+0}')
  echo "2.58 count wording: log/approximate claims left=$v58bz (want 0)  Companion credited=$v58ca (want 3)"
  # v58cb..v58cm: Brian's seven items of 2026-10-24. Hugin tool results normalised to text at
  # the one seam (#93); the Logs badge is per-event and the world log view acks its world;
  # the Update and Delete modals exist and the old confirm() is gone; a running world's Update
  # is a door; the auto-update BETA badge is gone; the pill title says "N players online"; the
  # Updates tab knows a vanilla world; the switch column is dropped and playerMonitor never
  # consults one. Live: test-hugin-tool-results.sh, test-events-ack.sh, test-update-modal.js,
  # test-delete-modal.js, test-updates-tab-vanilla.js, test-admin-row-consolidation.js.
  v58cb=$(grep -cF 'function aiRunToolRaw(' /opt/stateless/nginx/www/includes/aicontext.php)
  v58cc=$(grep -cF 'UPDATE phv_events SET acked=1 WHERE acked=0 AND id <= ? AND world = ?' /opt/stateless/nginx/www/includes/events.php)
  v58cd=$(grep -c '^addColumn phv_events acked ' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58ce=$(grep -cF 'body: JSON.stringify({ id: id, world: WORLD })' /opt/stateless/nginx/www/admin/world_logs.php)
  v58cf=$(grep -cF 'id="updateWorldOverlay"' /opt/stateless/nginx/www/admin/index.php)
  v58cg=$(grep -cF 'id="deleteWorldOverlay"' /opt/stateless/nginx/www/admin/index.php)
  v58ch=$(grep -cF "confirm('Are you sure you want to delete this world?')" /opt/stateless/nginx/www/admin/index.php)
  v58ci=$(grep -cF "sectionHead('Automatic Updates &nbsp;<span" /opt/stateless/nginx/www/admin/index.php)
  v58cj=$(grep -cF 'online. Reported by the PhValheim Companion running on this world' /opt/stateless/nginx/www/admin/index.php)
  v58ck=$(grep -cF 'date_updated, mode, IFNULL(vanilla,0) AS vanilla FROM worlds WHERE name = ?' /opt/stateless/nginx/www/includes/db_gets.php)
  v58cl=$(grep -c '^dropColumn settings playerCountsEnabled' /opt/stateless/engine/dbUpdates/dbUpdate_2.58.sh)
  v58cm=$(grep -c 'countsEnabled' /opt/stateless/engine/tools/playerMonitor)
  v58cn=$(grep -cF 'GREATEST(logsSeenEventId, CAST(? AS UNSIGNED))' /opt/stateless/nginx/www/includes/events.php)
  v58co=$(grep -c 'Per-World Update Settings.*BETA' /opt/stateless/nginx/www/admin/index.php)

  # ---- 2.59 Hugin's Vibes (docs/HUGINS-VIBES-DESIGN.md section 11) ----
  # The sidebar door is FIRST under Tools; the catalogue source is gated on vibesInstalled and
  # its gate column is READ (the first build of the round reported it ON while uninstalled);
  # the migration carries its exec bit (2.45 shipped one without and created nothing); the
  # runner's only model transport is aiChat(); the page never assigns innerHTML; the image
  # still has no git/dotnet/node -- the Build Pak carries them.
  v59aa=$(grep -c 'data-nav="hugins-vibes"' /opt/stateless/nginx/www/admin/index.php)
  v59ab=$(awk '/nav-section-title">Tools/{f=1} f&&/href=/{print; exit}' /opt/stateless/nginx/www/admin/index.php | grep -c 'hugins_vibes.php')
  v59ac=$(grep -c "Hugin's Vibes\", 'colour' => 'vibes'" /opt/stateless/nginx/www/includes/modcatalog.php)
  v59ad=$(grep -c "'thunderstoreEnabled', 'hexiumEnabled', 'vibesInstalled'" /opt/stateless/nginx/www/includes/modcatalog.php)
  v59ae=$(grep -c '^\.src-pill\.src-vibes' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v59af=$(grep -c '^\.vibes-nav-dot' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v59ag=$(grep -c 'CREATE TABLE hv_' /opt/stateless/engine/dbUpdates/dbUpdate_2.59.sh)
  v59ah=$(grep -c '^addColumn settings vibes' /opt/stateless/engine/dbUpdates/dbUpdate_2.59.sh)
  v59ai=$(test -x /opt/stateless/engine/dbUpdates/dbUpdate_2.59.sh && echo 1 || echo 0)
  v59aj=$(grep -o "case '[a-z-]*'" /opt/stateless/engine/tools/vibes/vibes.php | sort -u | wc -l)
  v59ak=$(ls /opt/stateless/engine/tools/vibes/lib/*.php | wc -l)
  v59al=$(ls /opt/stateless/engine/tools/vibes/knowledge/*.md | wc -l)
  v59am=$(ls /opt/stateless/engine/tools/vibes/templates/basic-plugin | wc -l)
  v59an=$(grep -cF 'cp -f "${modDownloadUrl#file://}"' /opt/stateless/engine/includes/0-functions.sh)
  v59ao=$(grep -c 'js/vibes.js' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v59ap=$(grep -c 'id="vbInitial"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v59aq=$(grep -c 'function_exists' /opt/stateless/nginx/www/admin/vibesAPI.php)
  v59ar=$(grep -c 'X-Accel-Buffering: no' /opt/stateless/nginx/www/admin/vibesStream.php)
  v59as=$(grep -c '\.innerHTML *=' /opt/stateless/nginx/www/js/vibes.js)
  v59at=$(grep -c 'curl_init\|aiHttp(' /opt/stateless/engine/tools/vibes/lib/agent.php)
  v59au=$(grep -c 'res = aiChat(' /opt/stateless/engine/tools/vibes/lib/agent.php)
  v59av=$(grep -c '^function vibes' /opt/stateless/nginx/www/includes/vibes.php)
  v59aw=$(grep -c 'mkdir -p /opt/stateful/vibes/' /opt/stateless/engine/phvalheim)
  v59ax=$(grep -c "'2.59' => \[" /opt/stateless/nginx/www/includes/whatsnew.php)
  v59ay=$(grep -c '^   client_max_body_size 64m;' /etc/nginx/sites-available/phvalheim.conf)
  v59az=$(grep -c '^upload_max_filesize = 64M' /etc/php/8.1/fpm/php.ini)
  v59ba=$(awk '$1=="Package:"{p=$2} $1=="Status:"&&(p=="git"||p=="nodejs"||p=="dotnet-host"||p=="dotnet-sdk-8.0")&&/install ok installed/{n++} END{print n+0}' /var/lib/dpkg/status)
  v59bb=$(grep -c 'vibesSafeProjectPath' /opt/stateless/engine/tools/vibes/lib/tools.php)
  # issue #94: a streamed delta that is exactly "0" was dropped by !empty() (PHP: empty("0") is true)
  v59bc=$(grep -c "if (isset(.delta\['content'\]) && .delta\['content'\] !== '')" /opt/stateless/nginx/www/includes/aiproviders.php)
  v59bd=$(grep -c "!empty(.delta\['content'\])" /opt/stateless/nginx/www/includes/aiproviders.php)
  # Hugin's backup tool reads the backups TABLE (the directory it globbed never existed); the prompt names the database as the record
  v59be=$(grep -c 'getWorldBackups(.pdo, .w\[.name.\])' /opt/stateless/nginx/www/includes/aicontext.php)
  v59bf=$(grep -c 'THE DATABASE IS THE SYSTEM OF RECORD' /opt/stateless/nginx/www/includes/aicontext.php)
  v59bg=$(grep -c 'glob(".dir/\*")' /opt/stateless/nginx/www/includes/aicontext.php)
  # the Build Pak lookup falls back to a pre-release when no stable exists; pakInfo never answers a fake 502
  v59bh=$(grep -c '^function vibesPakPickRelease' /opt/stateless/engine/tools/vibes/lib/pak.php)
  v59bi=$(grep -c "'httpStatus' => 502" /opt/stateless/nginx/www/admin/vibesAPI.php)
  v59bj=$(grep -c 'id="vbCheckLast"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v59bk=$(grep -c 'function phvCompanionTokenValid' /opt/stateless/nginx/www/includes/companion.php)
  v59bl=$(grep -c 'HTTP_AUTHORIZATION' /opt/stateless/nginx/www/public/companion.php)
  v59bm=$(grep -c 'function forgeFitRound' /opt/stateless/engine/tools/vibes/lib/agent.php)
  v59bn=$(grep -c 'function vibesHostedUpload' /opt/stateless/engine/tools/vibes/lib/hosted.php)
  v59bo=$(grep -c 'function vibesScmImport' /opt/stateless/engine/tools/vibes/lib/scm.php)
  v59bp=$(grep -c 'function vibesScmSync' /opt/stateless/engine/tools/vibes/lib/scm.php)
  v59bq=$(grep -c 'Unpublish from Catalogue' /opt/stateless/nginx/www/js/vibes.js)
  v59br=$(grep -c 'vbJumpLatest' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v59bs=$(grep -c 'data-stab="publishing"' /opt/stateless/nginx/www/admin/hugins_vibes.php)
  v59bt=$(grep -c 'function vibesAct_downloadPackage' /opt/stateless/nginx/www/admin/vibesAPI.php)
  v59bu=$(cat /opt/stateless/nginx/www/admin/edit_world.php /opt/stateless/nginx/www/admin/new_world.php | grep -cF 'row.phvSource = mod.source;')
  v59bv=$(cat /opt/stateless/nginx/www/admin/edit_world.php /opt/stateless/nginx/www/admin/new_world.php | grep -cF 'if (!activeSources[mod.source] && !checkedSet[uuid]) return;')
  v59bw=$(cat /opt/stateless/nginx/www/admin/edit_world.php /opt/stateless/nginx/www/admin/new_world.php | grep -cF 'aria-pressed=')
  v59bz=$(for page in admin/index.php admin/hugins_vibes.php public/index.php public/authenticated.php; do grep -qE 'href="https://(brianmiller.github.io/phvalheim-server/|phvalheim.com)"' /opt/stateless/nginx/www/$page && echo yes; done | wc -l)
  v59ca=$(grep -cF "https://github.com/brianmiller/phvalheim-server#backups" /opt/stateless/nginx/www/admin/index.php)
  v59cb=$(cat /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | grep -cF "huginSvg('idle field-guide-hugin', 34)")
  v59cc=$(cat /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | grep field-guide-link | grep -cF 'href="https://phvalheim.com"')
  v59cd=$(cat /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | grep -cF 'href="https://brianmiller.github.io/phvalheim-server/"')
  v59ce=$(cat /opt/stateless/nginx/www/public/index.php /opt/stateless/nginx/www/public/authenticated.php | grep -cF 'class="social-link field-guide-link"')
  v59cf=$(grep -cF '.public-footer .social-link { width:44px; height:44px; flex:0 0 44px; box-sizing:border-box; padding:0; }' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v59cg=$(grep -cE '^\.field-guide-link[ :{]' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  echo "2.59 footer alignment: shared buttons=$v59ce (want 2)  equal squares=$v59cf (want 1)  old separate styles=$v59cg (want 0)"
  v59ch=$(grep -cF '["isnull"] = isset(' /opt/stateless/nginx/www/admin/gridphp/index.php)
  v59ci=$(grep -cF 'Execute("SHOW COLUMNS FROM' /opt/stateless/nginx/www/admin/gridphp/index.php)
  echo "2.59 Database Browser: nullable column option=$v59ch (want 1)  schema-derived typed fields=$v59ci (want 1)"
  echo "2.59 public guide: Hugin icons=$v59cb (want 2)  homepage links=$v59cc (want 2)  old direct links=$v59cd (want 0)"
  echo "2.59 Field Guide: linked pages=$v59bz (want 4)  obsolete backup anchor=$v59ca (want 0)"
  v59bx=$(grep -cF "'HEAD:refs/heads/'" /opt/stateless/engine/tools/vibes/lib/git.php)
  v59by=$(grep -cF "'main', '--tags'" /opt/stateless/engine/tools/vibes/lib/git.php)
  echo "2.59 SCM first push: current branch=$v59bx (want 1)  hardcoded main=$v59by (want 0)"
  echo "2.59 catalogue toggles: cached source rows=$v59bu (want 2)  rebuild-time filter=$v59bv (want 0)  saved button state=$v59bw (want 2)"
  echo "2.59 workbench recovery: refresh token=$v59bk (want 1)  endpoint auth=$v59bl (want 1)  round compaction=$v59bm (want 1)  hosted upload=$v59bn (want 1)  SCM import=$v59bo (want 1)  SCM sync=$v59bp (want 1)  unpublish toggle=$v59bq (want 1)  scroll-back=$v59br (want 1)  publishing settings=$v59bs (want 2)  ZIP endpoint=$v59bt (want 1)"
  echo "2.59 Hugin's Vibes: sidebar link=$v59aa (want 1)  first under Tools=$v59ab (want 1)  catalogue source=$v59ac (want 1)  gate column read=$v59ad (want 1)  pill css=$v59ae (want 1)  nav dot css=$v59af (want 1)  hv tables=$v59ag (want 3)  settings cols=$v59ah (want 4)  migration +x=$v59ai (want 1)  runner subcommands=$v59aj (want 16)  libs=$v59ak (want 13)  knowledge=$v59al (want 11)  template files=$v59am (want 8)  file:// seam=$v59an (want 1)  page->js=$v59ao (want 3)  initial state=$v59ap (want 1)  api guards=$v59aq (want 13)  sse no-buffer=$v59ar (want 2)  innerHTML assigns=$v59as (want 0)  agent own http=$v59at (want 0)  agent aiChat=$v59au (want 1)  core functions=$v59av (want 47)  boot mkdir=$v59aw (want 1)  whatsnew=$v59ax (want 1)  nginx body size=$v59ay (want 1)  php upload=$v59az (want 1)  git/dotnet/node in image=$v59ba (want 0)  tool path safety=$v59bb (want 3)  #94 strict delta guard=$v59bc (want 1)  #94 empty() guard=$v59bd (want 0)  backups from table=$v59be (want 1)  db-is-record rule=$v59bf (want 1)  backup dir glob=$v59bg (want 0)  pak pick fn=$v59bh (want 1)  pakInfo 502=$v59bi (want 0)  last-attempt line=$v59bj (want 1)"
  echo "2.58 seven items: hugin seam=$v58cb (want 1)  per-event ack=$v58cc (want 1)  acked column=$v58cd (want 1)  world-log ack=$v58ce (want 1)  update modal=$v58cf (want 1)  delete modal=$v58cg (want 1)  old confirm=$v58ch (want 0)  autoupdate BETA=$v58ci (want 0)  pill says players=$v58cj (want 2)  updates tab vanilla=$v58ck (want 1)  switch dropped=$v58cl (want 1)  monitor switch=$v58cm (want 0)  watermark cast=$v58cn (want 1)  per-world BETA=$v58co (want 0)"
  echo "2.58 versions + pill + supervisor: clean_version=$v58bq (want 3)  checker norm=$v58br (want 1)  migration repair=$v58bs (want 1)  default on=$v58bt (want 0, switch retired)  php pill running-only=$v58bu (want 1)  js pill running-only=$v58bv (want 1)  program name+port=$v58bw (want 1)  startWorld 2-arg=$v58bx (want 1)  start self-heal=$v58by (want 1)"
  echo "2.58 row consolidation: PLAYERS item=$v58at (want 0)  UPDATE item=$v58au (want 0)  PHP pill count=$v58av (want 1)  PHP settings badge=$v58aw (want 2)  JS pill count=$v58ax (want 1)  JS settings badge=$v58ay (want 1)  poll keeps badge=$v58az (want 1)  css rules=$v58ba (want 2)"
  echo "2.58 CVE DIET: linux-libc-dev=$v58aa (want 0)  software-properties-common=$v58ab (want 0)  gh=$v58ac (want 0)  git=$v58ad (want 0)  -dev pkgs=$v58ae (want 0)  inetutils-ping=$v58af (want 0)  vendor dir=$v58ag (want 0)  autoload requires=$v58ah (want 0)  crossplay sonames=$v58ai (want 4)  steamcmd=$v58aj (want 1)  python3=$v58ak (want 1)  scout critical+high=$v58al (want 0)"
  v56fg=$(grep -c '^\.ms-links { margin-left: auto' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v56fh=$(grep -cF 'class="vol-row"' /opt/stateless/nginx/www/admin/index.php)
  v56fi=$(grep -c '^\.vol-bar ' /opt/stateless/nginx/www/css/phvalheimStyles.css)
  v56fj=$(grep -cF '<td><div class="action-group">${actionsHtml}</div></td>' /opt/stateless/nginx/www/admin/index.php)
  v56fk=$(grep -cF '${configHtml}' /opt/stateless/nginx/www/admin/index.php)
  v56bb=$(grep -cF "as it stands now</b>" /opt/stateless/nginx/www/admin/index.php)
  v56bc=$(grep -cF "every setting you had changed" /opt/stateless/nginx/www/admin/index.php)

  # ---- the 2.55 migration review: the OPERATOR decides about the originals ----
  # The import parked each consumed file. Deleting those is irreversible, and on a real server
  # three parked files held 12 settings the database had since lost -- so nothing deletes on
  # its own. Six parts, and the dangerous one is the endpoint:
  #   v56w -- the report + the per-file delete both exist
  #   v56x -- the delete endpoint is POST-gated
  #   v56y -- containment: the resolved path must sit inside the parked dir. basename() alone
  #           is not enough and an absolute path must not escape either. Guarded by
  #           dev_tools/test-config-migration-delete.php (8 assertions, traversal + absolute).
  #   v56z -- a parse failure counts as -1, never 0: zero means "safe to delete", so an
  #           unreadable file answering zero would mark itself disposable.
  #   v56aa -- the modal has a PERMANENT door in the sidebar, not just a one-shot notice
  #   v56ab -- at-risk files are not pre-ticked (the checked attribute is conditional)
  v56w=$(grep -c "function modConfigMigrationReport\|function modConfigDeleteMigrationBackups" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56x=$(grep -c "deleteConfigMigrationBackups" /opt/stateless/nginx/www/admin/adminAPI.php)
  # TWO containment checks as of the Import button: the delete path and the import path both
  # resolve the file and require it under the parked directory. This wanted 1 and the second
  # check failed the build -- the fourth time this session that my own code collided with my
  # own marker. v56bk measured the same string and is retired; one name per measurement.
  v56y=$(grep -cF "strpos(\$real, \$base . '/') !== 0" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56z=$(grep -c "return -1;" /opt/stateless/nginx/www/includes/modconfigs.php)
  v56aa=$(grep -c 'data-nav="cfg-migration"' /opt/stateless/nginx/www/admin/index.php)
  v56ab=$(grep -c "safe ? . checked. : ..}" /opt/stateless/nginx/www/admin/index.php)

  # ---- the picker is a HISTORY ENTRY ----
  # Back from world_configs.php used to land on a bare dashboard, so editing a 29-mod world
  # cost a fresh Mods -> Mod Configs -> find-your-place per mod. The state lives in the URL
  # HASH, not only history.state, because Back from another page is a fresh page LOAD -- so
  # the hash constant, the restore-on-load hook and the popstate handler are all load-bearing
  # and each is silent when missing.
  v56s=$(grep -c "const CFG_HASH = '#mods-configs='" /opt/stateless/nginx/www/admin/index.php)
  v56t=$(grep -c "DOMContentLoaded', restoreConfigsFromHash" /opt/stateless/nginx/www/admin/index.php)
  v56u=$(grep -c "addEventListener('popstate'" /opt/stateless/nginx/www/admin/index.php)
  # pushState must happen in showConfigsModal and NOT in openConfigsModal -- the restore path
  # calls the latter, and pushing there would need two Backs to leave the picker.
  v56v=$(grep -c "history.pushState({ phvConfigs" /opt/stateless/nginx/www/admin/index.php)

  v56j=$(grep -c 'onclick="applyToPlayers()">Save &amp; apply to players' /opt/stateless/nginx/www/admin/world_configs.php)
  v56k=$(awk '/function applyToPlayers\(\)/,/^\t\t\}$/' /opt/stateless/nginx/www/admin/world_configs.php | grep -c "post('saveModConfigs'")
  # CONTROL: the confirm() that used to stand in for saving must be gone. While it was there,
  # the honest reading of the button was "apply something other than what you are looking at".
  v56l=$(awk '/function applyToPlayers\(\)/,/^\t\t\}$/' /opt/stateless/nginx/www/admin/world_configs.php | grep -c 'confirm(')

  echo "2.55 CONFIG ENTRY: world_configs hrefs=$v55be (want 2)  old helper gone=$v55bf (want 0)  old edit-mods action gone=$v55bg (want 0)  poll gate=$v55bh (want 1)"
  echo "2.55 CONFIG PICKER: showConfigsModal=$v55bj (want 2)  api endpoint=$v55bk (want 1)  summary fn=$v55bl (want 1)  undefined escapeHtml=$v55bm (want 0)"
  echo "2.55 CONFIG ENTRY CONTROL: old editModsBtn poll line gone=$v55bi (want 0) -- superseded by v56d"
  echo "2.56 MODS HUB: old actions tree-wide=$v56a (want 0)  mods buttons=$v56b (want 7)  hub fns=$v56c (want 5)  getWorldMods caller=$v56f (want 1)"
  echo "2.56 MODS HUB GATES: catalogue stopped-only=$v56d (want 1)  configs live=$v56e (want 1)"
  echo "2.56 ROW LAYOUT: status 10%=$v56g (want 1)  pill clamped=$v56h (want 2)  stale 7% copies=$v56i (want 0)"
  echo "2.56 CONFIG COVERAGE: summary keys=$v56m (want 2)  getWorldMode calls=$v56n (want 0)  mode reader=$v56r (want 1)  renderer=$v56o (want 1)  unmatched php=$v56p (want 1) js=$v56q (want 3)"
  echo "2.56 CFG ACCORDION: php gate=$v56ag (want 1)  toggle fn=$v56ah (want 1)  body wrapper=$v56ai (want 3)  buttons exempt=$v56aj (want 1)  edited fn=$v56ak (want 1)  retired flag handler=$v56al (want 0)"
  echo "2.56 MIGRATION GATE: delegated listener=$v56ac (want 1)  capture phase=$v56ad (want 1)  per-world map=$v56ae (want 1)  re-click=$v56af (want 1)"
  echo "2.56 MIGRATION FOOTER: delete btn=$v56am (want 1)  continue label=$v56an (want 1)  in-body btn gone=$v56ao (want 0)  continue slot=$v56ap (want 3)  reveal writes=$v56aq (want 2)"
  echo "2.56 MIGRATION ORPHANS: classifier=$v56ar (want 1)  owners fn=$v56as (want 1)  --dir py=$v56at (want 1) php=$v56au (want 1)  fail-closed=$v56av (want 1)  js safe=$v56aw (want 1)  banner=$v56ax (want 1)  reason=$v56ba (want 1)  intro scoped=$v56bb (want 1)  'every setting' claim gone=$v56bc (want 0)"
  echo "2.56 MIGRATION IMPORT: php fn=$v56bd (want 1)  api=$v56be (want 1)  args required=$v56bf (want 1)  button=$v56bg (want 1)  handler=$v56bh (want 1)  INSERT IGNORE=$v56bi (want 1)  one banner=$v56bj (want 1)"
  echo "2.56 MIGRATION DONE: flag=$v56bl (want 1)  set from report=$v56bn (want 1)  complete msg=$v56bo (want 1)  intro cleared=$v56bp (want 1)"
  echo "2.55 NO FAKE CFGS: decision=$v55cs (want 1)  gated=$v55ct (want 1)  fails open=$v55cu (want 1)  disk scan=$v55cv (want 1)  skip logged=$v55cw (want 1)"
  echo "2.55 CFG MEMORY: mode=$v55cx (want 1)  engine calls=$v55cy (want 1)  before purge=$v55cz (want 1)  documented only=$v55da (want 1)  upsert=$v55db (want 1)  prune=$v55dc (want 1)  editor reads=$v55dd (want 1)  disk wins=$v55de (want 1)  table=$v55df (want 1)"
  echo "2.55 LOCAL PLUGIN: mode=$v55dg (want 1)  payload calls=$v55dh (want 1)  unattributed only=$v55di (want 1)  stale rows=$v55dj (want 2)  badge=$v55dk (want 1)  local_dll from localFor=$v55djb (want 2)"
  echo "2.55 LOCAL PLUGIN NEGATIVE: one-reason stale heading gone=$v55dl (want 0)"
  echo "2.55 COMPANION DLL: cancel notice=$v55dm (want 1)  observer field=$v55dn (want 1)  real failure kept=$v55do (want 1)"
  echo "2.55 REATTRIBUTION: pass=$v55dp (want 1)  materialise calls=$v55dq (want 1)  cli=$v55dr (want 1)  migration calls=$v55ds (want 1)  update guard=$v55dt (want 1)"
  echo "2.55 PASSWORD NEW-WORLD ONLY: published guard=$v55du (want 1)  call in create block=$v55dv (want 1)  re-read=$v55dx (want 1)   [create=$zpwCreate call=$zpwCall update=$zpwUpdate]"
  echo "2.55 PASSWORD NEGATIVE: generating calls at/below the update block=$v55dw (want 0, was 1 and shipped in 2.53)"
  echo "2.55 CONFIG RESTART PENDING: writer=$v55dy (want 1)  above the early return=$v55dz (want 1)  reader=$v55ea (want 1)  payload sites=$v55eb (want 2)  index require=$v55ec (want 1)  hand-off=$v55ed (want 3)"
  echo "2.55 CONFIG RESTART NEGATIVE: old look-there-yourself wording=$v55ee (want 0)"
  echo "2.55 GUID ATTRIB: blob scan=$v55ci (want 1)  version check=$v55cj (want 1)  named-arg guard=$v55ck (want 1)  pack skipped=$v55cl (want 1)  table=$v55cm (want 1)  guid_owners=$v55cn (want 1)  guid first=$v55co (want 1)  php sends guids=$v55cp (want 1)  learn on install=$v55cq (want 1)  learn on repackage=$v55cr (want 1)"
  echo "2.55 MODS KEY: tool prefix=$v55ca (want 1)  sorted=$v55cb (want 1)  setModsMD5=$v55cc (want 1)  called in packageClient=$v55cd (want 1)  column=$v55ce (want 1)  api mods=$v55cf (want 1)  getter=$v55cg (want 1)  never NULLed=$v55ch (want 0)"
  echo "2.55 STRANDED RECOVERY: reconciler=$v55ef (want 1)  called=$v55eg (want 1)  before autoStart=$v55eh (want 1)  autoStart reads flag=$v55ej (want 1)  column DEFAULT 0=$v55ek (want 1)   [rec=$zRec auto=$zAut]"
  echo "2.55 STRANDED NEGATIVE: command modes in the stranded list=$v55ei (want 0 -- 'update' there rebuilds every world on every boot)"
  echo "2.55 AUTOUPDATE IDLE: waiting reasons=$v55em (want 2)  force before gate=$v55en (want 1)  BETA badges=$v55eo (want 0, retired: 2.58 took both BETA badges off -- the count is the Companion\'s)  Off-is-default=$v55ep (want 2)   [force=$zFrc gate=$zIdl]"
  echo "2.55 AUTOUPDATE NEGATIVE: staleness arm (return 0 after a player_count_at< test)=$v55el (want 0 -- this is what kicked a real operator's players)  self-enablers=$v55eq (want 0)"
  echo "2.55 MODE PILLS: creating/updating/broken labelled in both maps=$v55er (want 6)  broken css rule=$v55es (want 1)"
  echo "2.55 ENGINE CWD: subshell-scoped zips=$v55fc (want 2)  cd-ability probes=$v55fd (want 2)"
  echo "2.55 ENGINE CWD NEGATIVE: one-way cd sites in the engine=$v55fb (want 0 -- a one-way cd parks the engine in a world dir and spams getcwd forever)"
  echo "2.55 RESTORE STOPS THE WORLD: mode='stop' issued=$v55ff (want 1)  process-table confirm=$v55fg (want 1)  un-stoppable is fatal=$v55fh (want 1)"
  echo "2.55 STRANDED UPDATE STATE: sweep=$v55fp (want 1)  called before the mode select=$v55fq (want 1)  interrupted reported=$v55fr (want 1)  check spinner cleared=$v55ft (want 1)"
  echo "2.55 STRANDED UPDATE NEGATIVE: lands on 'idle'=$v55fs (want 0 -- that claims a verdict an interrupted update never reached)"
  echo "2.55 UPDATE HANDOFF: stop waits on mode+process=$v55fj (want 1)  sawRebuild guard=$v55fl (want 4)  clearPriorVerdict=$v55fm (want 2)  clears status=$v55fn (want 1)  clear before phases=$v55fo (want 1)   [clear=$zuClr backup=$zuBak]"
  echo "2.55 UPDATE HANDOFF NEGATIVE: unguarded break-on-any-mode=$v55fk (want 0 -- that read 'never started' as 'finished' and failed a rebuild that never ran)"
  echo "2.55 RESTORE NEGATIVE: supervisorctl calls=$v55fe (want 0 -- they no-op as the phvalheim user, which is how a restored world got overwritten)  false start claims=$v55fi (want 0)"
  echo "2.55 BULK FORGET: flag set=$v55et (want 2)  local_dll downgrade=$v55ev (want 1)  selector keys on flag=$v55ew (want 1)  confirms=$v55ey (want 2)  safe-only pre-tick=$v55ez (want 1)  badge=$v55fa (want 1)"
  echo "2.55 BULK FORGET POLARITY: still-applied branch explicitly false=$v55eu (want 1)"
  echo "2.55 BULK FORGET NEGATIVE: select-all or prose-matching selector=$v55ex (want 0 -- that would forget settings still in force)"
  echo "2.56 JOINCODE READER: path helper=$v56ca (want 1)  contiguity guard=$v56cb (want 1)  session pos fn=$v56cc (want 1)  START-WITHOUT-CODE IS NULL=$v56cd (want 1)  match fn=$v56ce (want 1)  shared readers=$v56cf (want 3)  path builder=$v56cg (want 1)  db fallback=$v56ch (want 1)  1-arg callers=$v56ci (want 0)  pdo callers=$v56cj (want 8 = 7 calls + definition)"
  echo "2.56 GUID BACKFILL: installed-copy fn=$v56cq (want 1)  fallback used=$v56cr (want 1)  zipless pkgs kept=$v56cs (want 1)  old world_zips=$v56ct (want 0)  boot learn=$v56cu (want 1)  boot reattribute=$v56cv (want 1)  LEARN BEFORE REATTRIBUTE=$v56cw (want 1)"
  echo "2.56 MANUAL MATCH: resolver=$v56cx (want 1)  RESOLVER CALLERS=$v56cy (want 2)  match fn=$v56cz (want 1)  undo fn=$v56da (want 1)  api cases=$v56db (want 2)  select=$v56dc (want 1)  undo link=$v56dd (want 1)  prompt=$v56de (want 1)  learn upsert=$v56df (want 1)  old insert-ignore=$v56dg (want 0)  manual guids passed=$v56dh (want 1)  NAME GUARD=$v56di (want 2)  columns=$v56dj (want 2)  COLUMNS BEFORE LEARN=$v56dk (want 1)"
  echo "2.56 CLIENT URL RETIRED: readers=$v56dl (want 0)  settings field=$v56dm (want 0)  wizard field=$v56dn (want 0)  public warning=$v56do (want 0)"
  echo "2.56 DOWNLOAD FALLBACK: latest fn=$v56dp (want 1)  wired=$v56dq (want 1)  tmp cache=$v56dr (want 1)  statcache cleared=$v56ds (want 1)  backoff=$v56dt (want 1)"
  echo "2.56 SERVER HEALTH: collector=$v56du (want 1)  rules=$v56dv (want 9)  api=$v56dw (want 1)  strip=$v56dx (want 1)  sidebar=$v56dy (want 1)  old banner=$v56dz (want 0)  player warning=$v56ea (want 0)  analytics record=$v56eb (want 1)"
  echo "2.56 EVENT LOG: phvlog=$v56ec (want 1)  opBegin=$v56ed (want 1)  raw echo engine=$v56ee (want 0)  raw echo functions=$v56ef (want 0)  loop opens op=$v56eg (want 1)  session mark=$v56eh (want 1)  phvEvent=$v56ei (want 1)  timeline api=$v56ej (want 1)  viewer allowlist=$v56ek (want 1)  logs nav=$v56el (want 1)  old world links=$v56em (want 0)  old panel links=$v56en (want 0)  hugin tool=$v56eo (want 1)  events table=$v56ep (want 1)  ops table=$v56eq (want 1)  retention=$v56er (want 2)  world page=$v56es (want 1)  logs page=$v56et (want 1)  hugin source=$v56eu (want 1)  command events=$v56ev (want 5)  tool named=$v56ew (want 1)"
  echo "2.56 LOG VIEWER + DASHBOARD: opSummary fn=$v56ex (want 1)  used=$v56ey (want 1)  old valheim branch=$v56ez (want 0)  ops always=$v56fa (want 1)  markers=$v56fb (want 1)  Configure th=$v56fc (want 0)  Resources th=$v56fd (want 2)  two-col=$v56fe (want 0)  maint list=$v56ff (want 0)  panel css=$v56fg (want 1)  links=$v56fl (want 1)  Server nav=$v56fm (want 1)  Logs nav section=$v56fn (want 0)  reload sync=$v56fo (want 0)  sync api=$v56fp (want 1)  sync js=$v56fq (want 1)  log in su=$v56fr (want 1)  log chown=$v56fs (want 1)  api fallback=$v56ft (want 1)  world ops column=$v56fu (want 1)  viewers themed=$v56fv (want 3)  vol row=$v56fh (want 1)  vol css=$v56fi (want 1)  one group=$v56fj (want 1)  configHtml=$v56fk (want 0)"
  echo "2.56 JOINCODE WRITER: migration=$v56ck (want 1)  reads history=$v56cm (want 1)  FORGETS ON NEW SESSION=$v56cl (want 1)  live-only greps=$v56cn (want 0)  history greps=$v56co (want 0, retired 2.58)  unknown count has no time=$v56cp (want 3; 2.58 uses Companion telemetry)"
  echo "2.56 UNMATCHED+BACK: php reads=$v56bq (want 1)  null filter=$v56br (want 1)  picker href=$v56bs (want 1)  banner=$v56by (want 1)  back link=$v56bw (want 1)  goBack fn gone=$v56bt (want 0)  onclick gone=$v56bu (want 0)  referrer guard gone=$v56bv (want 0)  edit_world link gone=$v56bx (want 0)"
  echo "2.56 MIGRATION REVIEW: fns=$v56w (want 2)  endpoint=$v56x (want 1)  containment=$v56y (want 2)  parse-fail=-1 $v56z (want 3)  sidebar door=$v56aa (want 1)  risk unticked=$v56ab (want 1)"
  echo "2.56 CONFIG BACK: hash const=$v56s (want 1)  restore on load=$v56t (want 1)  popstate=$v56u (want 1)  pushState=$v56v (want 1)"
  echo "2.56 SAVE+APPLY: button=$v56j (want 1)  saves first=$v56k (want 1)  confirm() gone=$v56l (want 0)"

  # STRICTLY POSIX -- this payload runs under `sh` (dash), not bash. No ${!indirect}, no
  # process substitution, no `local`. Indirection is `eval`, and the loop is fed by a pipe,
  # so the match counter has to live in a file rather than a variable: the pipe body is a
  # subshell and any variable it sets is gone by the time the function returns.
  nameTheFailures() {
      echo "--- failing markers ---"
      _hits=/tmp/phv-verify-hits
      : > "$_hits"
      # Anchor on the chain's own line shape -- a line that begins with `[ "$x"` or `&& [ "$x"`.
      # Without the anchor this function finds its OWN comparison, `[ "$got" = "$wantVal" ]`,
      # and reports a phantom failure of a variable named `got`. Caught by running it under
      # dash against a fixture with one known-bad marker and three good ones as the control.
      grep -E '^[[:space:]]*(&&[[:space:]]*)?\[ "\$[A-Za-z_]' "$0" \
        | grep -oE '\[ "\$[A-Za-z_][A-Za-z0-9_]*" (=|-gt) "?\$?[A-Za-z0-9_]+"? *\]' \
        | sed -E 's/\[ "\$([A-Za-z0-9_]+)" (=|-gt) "?(\$?[A-Za-z0-9_]+)"? *\]/\1 \2 \3/' \
        | while read -r _v _o _w; do
              # Every local here is _ prefixed. Marker names are short and lowercase -- `op`,
              # `bx`, `a` -- and the first version of this loop read into `var op want`, whose
              # `op` SHADOWED the real `op` marker and reported it as failing with the value
              # '='. A diagnostic that invents failures is worse than none, since the next
              # person chases a marker that was always fine.
              eval "_got=\${$_v-}"
              _wv=$_w
              case "$_w" in '$'*) eval "_wv=\${${_w#\$}-}" ;; esac
              case "$_o" in
                  '=')   [ "$_got" = "$_wv" ] && continue ;;
                  '-gt') [ "${_got:-0}" -gt "$_wv" ] 2>/dev/null && continue ;;
                  *)     continue ;;
              esac
              echo x >> "$_hits"
              echo "  FAILED  \$$_v = '$_got'  (gate wants $_o $_w)"
              grep -n "[ 	]$_v=" "$0" | head -2 | sed 's/^/          set at /'
          done
      [ -s "$_hits" ] || echo "  (none -- the gate failed on a condition this parser cannot read)"
      rm -f "$_hits"
  }

  [ "$a" = "2" ] && [ "$b" = "1" ] && [ "$c" = "1" ] \
    && [ "$e" = "3" ] && [ "$f" = "0" ] && [ "$g" = "1" ] && [ "$h" = "0" ] \
    && [ "$i" = "2" ] && [ "$j" = "0" ] && [ "$k" = "3" ] && [ "$l" -gt 0 ] \
    && [ "$m" = "2" ] && [ "$n" = "4" ] && [ "$o" = "3" ] && [ "$p" = "0" ] \
    && [ "$q" = "1" ] && [ "$r" = "4" ] && [ "$s" = "2" ] && [ "$t" = "2" ] \
    && [ "$u" = "0" ] && [ "$v" = "0" ] && [ "$w" = "1" ] && [ "$x" = "1" ] \
    && [ "$y" = "1" ] && [ "$z" = "1" ] \
    && [ "$aa" = "0" ] && [ "$ab" = "0" ] && [ "$ac" = "1" ] && [ "$ad" = "2" ] && [ "$ae" = "0" ] \
    && [ "$af" = "1" ] && [ "$ag" = "10" ] && [ "$ah" = "5" ] && [ "$ai" = "4" ] \
    && [ "$aj" = "1" ] && [ "$ak" = "3" ] && [ "$al" = "2" ] \
    && [ "$am" = "1" ] && [ "$an" = "1" ] && [ "$ao" = "1" ] \
    && [ "$ap" = "1" ] && [ "$aq" = "1" ] && [ "$ar" = "2" ] && [ "$as" = "1" ] && [ "$at" = "0" ] \
    && [ "$au" = "1" ] && [ "$av" = "3" ] && [ "$aw" = "1" ] && [ "$ax" = "1" ] && [ "$ay" = "0" ] && [ "$az" = "3" ] \
    && [ "$ba" = "0" ] && [ "$bb" = "1" ] && [ "$bc" = "2" ] && [ "$bd" = "0" ] \
    && [ "$be" = "1" ] && [ "$bf" = "1" ] && [ "$bg" = "0" ] && [ "$bh" = "1" ] && [ "$bi" = "3" ] && [ "$bj" = "1" ] && [ "$bk" = "1" ] \
    && [ "$bl" = "2" ] && [ "$bm" = "1" ] && [ "$bn" = "1" ] && [ "$bo" = "2" ] \
    && [ "$ver" = "1" ] \
    && [ "$bp" = "1" ] && [ "$bq" = "1" ] && [ "$br" = "1" ] && [ "$bs" = "1" ] && [ "$bt" = "1" ] \
    && [ "$bu" = "7" ] && [ "$bv" = "1" ] && [ "$bw" = "1" ] \
    && [ "$bx" = "3" ] && [ "$by" = "2" ] \
    && [ "$bz" = "1" ] && [ "$ca" = "1" ] && [ "$cb" = "1" ] && [ "$cc" = "0" ] \
    && [ "$cd" = "0" ] && [ "$ce" = "1" ] && [ "$cf" = "2" ] \
    && [ "$cg" = "3" ] && [ "$ch" = "1" ] && [ "$ci" = "3" ] && [ "$cj" = "0" ] && [ "$ck" = "2" ] \
    && [ "$cl" = "3" ] && [ "$cm" = "4" ] && [ "$cn" = "1" ] && [ "$co" = "2" ] && [ "$cq" = "0" ] \
    && [ "$cr" = "1" ] && [ "$cs" = "0" ] && [ "$ct" -gt 0 ] \
    && [ "$cu" = "1" ] && [ "$cv" = "1" ] && [ "$cw" = "0" ] \
    && [ "$da" = "1" ] && [ "$db" = "1" ] && [ "$dc" = "1" ] && [ "$dd" = "1" ] \
    && [ "$de" = "1" ] && [ "$df" = "1" ] \
    && [ "$dg" = "1" ] && [ "$dh" = "0" ] \
    && [ "$di" -gt 0 ] && [ "$dj" -gt 0 ] \
    && [ "$dk" = "3" ] && [ "$dl" = "0" ] && [ "$dm" = "1" ] && [ "$dn" = "0" ] \
    && [ "$do_" = "1" ] && [ "$dp" -gt 0 ] && [ "$dq" -gt 0 ] \
    && [ "$dr" -gt 0 ] && [ "$ds" -gt 0 ] && [ "$dt" -gt 0 ] && [ "$du" = "0" ] \
    && [ "$dv" -gt 0 ] && [ "$dw" -gt 0 ] && [ "$dx" -gt 0 ] && [ "$dy" = "1" ] \
    && [ "$dz" = "1" ] && [ "$ea" = "1" ] && [ "$eb" = "1" ] && [ "$ec" = "1" ] && [ "$ed" = "1" ] \
    && [ "$ee" = "0" ] && [ "$ef" = "0" ] && [ "$eg" = "1" ] && [ "$eh" = "0" ] \
    && [ "$ei" = "0" ] && [ "$ej" = "0" ] && [ "$ek" = "0" ] && [ "$el" = "0" ] && [ "$em" = "0" ] \
    && [ "$en" = "1" ] && [ "$eo" = "3" ] && [ "$ep" = "0" ] && [ "$er" = "0" ] \
    && [ "$es" -gt 0 ] && [ "$et" -gt 0 ] && [ "$eu" -gt 0 ] && [ "$ev" -gt 0 ] \
    && [ "$ew" -gt 0 ] && [ "$ex" -gt 0 ] \
    && [ "$ey" -gt 0 ] && [ "$ez" -gt 0 ] && [ "$fa" -gt 0 ] && [ "$fb" -gt 0 ] && [ "$fc" -gt 0 ] \
    && [ "$fd" -gt 0 ] && [ "$fe" -gt 0 ] && [ "$ff" -gt 0 ] && [ "$fg" -gt 0 ] \
    && [ "$fh" = "0" ] && [ "$fi_" -gt 0 ] && [ "$fj" -gt 0 ] \
    && [ "$fk" = "1" ] && [ "$fl" = "1" ] && [ "$fm" = "0" ] \
    && [ "$fn" = "1" ] && [ "$fo" = "0" ] \
    && [ "$fp" = "1" ] && [ "$fq" = "1" ] && [ "$fr" = "0" ] && [ "$fs" = "0" ] \
    && [ "$ft" -gt 0 ] \
    && [ "$fu" -gt 0 ] && [ "$fv" -gt 0 ] && [ "$fw" -gt 0 ] && [ "$fx" = "0" ] \
    && [ "$ga" = "1" ] && [ "$gb" = "0" ] && [ "$gc" = "1" ] && [ "$gd" = "0" ] \
    && [ "$ge" = "1" ] && [ "$gf" = "1" ] && [ "$gg" = "1" ] \
    && [ "$gh" = "1" ] && [ "$gi" -gt 0 ] \
    && [ "$ha" = "4" ] && [ "$hb" = "1" ] && [ "$hv" = "1" ] && [ "$hw" = "1" ] \
    && [ "$hc" = "0" ] && [ "$hd" = "0" ] && [ "$he" = "0" ] && [ "$hf" = "0" ] \
    && [ "$hg" = "0" ] && [ "$hh" -gt 0 ] && [ "$hi" -gt 0 ] \
    && [ "$hj" = "1" ] && [ "$hk" = "1" ] \
    && [ "$hl" = "0" ] && [ "$hm" -gt 0 ] && [ "$hn" = "0" ] && [ "$ho" = "0" ] \
    && [ "$hp" -gt 0 ] && [ "$hq" -gt 0 ] && [ "$hr" -gt 0 ] && [ "$hs" -gt 0 ] && [ "$ht" -gt 0 ] \
    && [ "$hu" -gt 0 ] \
    && [ "$xa" = "0" ] && [ "$xb" = "0" ] && [ "$xi" = "0" ] \
    && [ "$xc" = "1" ] && [ "$xd" = "1" ] && [ "$xe" = "1" ] \
    && [ "$xf" = "1" ] && [ "$xg" = "2" ] && [ "$xh" = "1" ] \
    && [ "$xj" = "0" ] && [ "$xk" = "0" ] && [ "$xl" = "1" ] \
    && [ "$xm" = "0" ] && [ "$xn" = "0" ] && [ "$xo" = "0" ] \
    && [ "$xp" = "3" ] && [ "$xq" = "0" ] \
    && [ "$xr" = "1" ] && [ "$xs" = "1" ] \
    && [ "$hx" = "1" ] && [ "$hy" = "0" ] && [ "$hz" = "1" ] && [ "$ia" = "1" ] \
    && [ "$is" -gt 0 ] && [ "$jp" = "1" ] && [ "$jq" = "1" ] && [ "$jr" = "1" ] && [ "$ja" -gt 0 ] && [ "$jc" = "2" ] && [ "$it" = "1" ] && [ "$iu" = "1" ] && [ "$iv" -gt 0 ] && [ "$iw" -gt 0 ] \
    && [ "$jd" = "1" ] && [ "$je" = "1" ] && [ "$jf" -gt 0 ] && [ "$jg" -gt 0 ] && [ "$jh" = "0" ] && [ "$ji" = "0" ] && [ "$jj" -gt 0 ] && [ "$jk" = "1" ] \
    && [ "$jl" -gt 0 ] && [ "$jm" -gt 0 ] && [ "$jn" -gt 0 ] && [ "$jo" = "1" ] && [ "$ix" = "1" ] && [ "$iy" -gt 0 ] && [ "$iz" -gt 0 ] && [ "$ih" = "1" ] && [ "$ip" = "1" ] && [ "$iq" -gt 0 ] && [ "$ir" = "0" ] && [ "$ii" -gt 0 ] && [ "$ij" -gt 0 ] && [ "$ik" -gt 0 ] && [ "$il" -gt 0 ] && [ "$im" -gt 0 ] && [ "$in_" -gt 0 ] && [ "$io" -gt 0 ] \
    && [ "$ib" = "1" ] && [ "$ic" = "1" ] && [ "$id" = "1" ] && [ "$ie" = "1" ] && [ "$if_" -gt 0 ] && [ "$ig" = "0" ] \
    && [ "$ka" = "12" ] && [ "$kb" -gt 0 ] && [ "$kc" -gt 0 ] && [ "$kd" -gt 0 ] \
    && [ "$ke" -gt 0 ] && [ "$kf" -gt 0 ] && [ "$kg" -gt 0 ] && [ "$kh" = "0" ] \
    && [ "$ki" -gt 0 ] && [ "$kj" -gt 0 ] && [ "$kk" -gt 0 ] && [ "$kl" -gt 0 ] \
    && [ "$km" -gt 0 ] && [ "$kn" -gt 0 ] && [ "$ko" -gt 0 ] && [ "$kp" -gt 0 ] \
    && [ "$kq" -gt 0 ] && [ "$kr" -gt 0 ] && [ "$ks" -gt 0 ] && [ "$kt" -gt 0 ] \
    && [ "$ku" -gt 0 ] && [ "$kv" -gt 0 ] \
    && [ "$kw" = "2" ] && [ "$kx" = "0" ] && [ "$ky" = "1" ] \
    && [ "$la" = "0" ] && [ "$lb" = "1" ] && [ "$lc" = "3" ] \
    && [ "$ld" = "3" ] && [ "$le" = "2" ] && [ "$lf" = "1" ] \
    && [ "$ma" = "1" ] && [ "$mb" = "1" ] && [ "$mc" = "0" ] \
    && [ "$md" = "1" ] && [ "$me" = "5" ] && [ "$mf" = "2" ] && [ "$mg" = "2" ] \
    && [ "$mh" = "1" ] && [ "$mi" = "0" ] && [ "$mj" = "1" ] && [ "$mk" = "2" ] && [ "$ml" = "1" ] \
    && [ "$mm" = "1" ] && [ "$mn" = "1" ] && [ "$mo" = "3" ] && [ "$mp" = "1" ] \
    && [ "$na" = "1" ] && [ "$nb" = "1" ] && [ "$nc" = "5" ] && [ "$nd" = "3" ] && [ "$ne" = "2" ] \
    && [ "$nf" = "0" ] && [ "$ng" = "0" ] && [ "$nh" = "0" ] && [ "$ni" = "3" ] \
    && [ "$oa" = "3" ] && [ "$ob" = "1" ] && [ "$oc" = "1" ] && [ "$od" = "3" ] \
    && [ "$oe" -gt 0 ] && [ "$of" = "0" ] && [ "$og" = "0" ] \
    && [ "$oh" -gt 0 ] && [ "$oi" = "0" ] && [ "$oj" = "1" ] && [ "$ok" = "1" ] \
    && [ "$ol" -gt 0 ] && [ "$om" -gt 0 ] && [ "$on_" = "1" ] && [ "$oo" -gt 0 ] \
    && [ "$ow" = "4" ] && [ "$ox" = "1" ] \
    && [ "$op" = "1" ] && [ "$oq" -gt 0 ] \
    && [ "$or_" = "2" ] && [ "$os" = "1" ] && [ "$ot" = "0" ] \
    && [ "$ou" -gt 0 ] && [ "$ov" -gt 0 ] \
    && [ "$oy" = "1" ] && [ "$oz" = "1" ] && [ "$pa" = "1" ] && [ "$pb" = "1" ] \
    && [ "$pc" -gt 0 ] && [ "$pd" -gt 0 ] && [ "$pe" = "0" ] \
    && [ "$pf" = "1" ] && [ "$pg" = "1" ] \
    && [ "$ph" = "0" ] && [ "$pi_" = "1" ] && [ "$pj" = "1" ] && [ "$pk" = "1" ] \
    && [ "$pl" = "1" ] && [ "$pm" = "1" ] && [ "$pn" = "1" ] \
    && [ "$po" = "1" ] && [ "$pp" = "1" ] \
    && [ "$pq" = "1" ] && [ "$pr" = "4" ] && [ "$pw" = "1" ] \
    && [ "$ps_" = "0" ] && [ "$pt" = "0" ] && [ "$pu" = "1" ] && [ "$pv" = "6" ] \
    && [ "$qc" = "1" ] && [ "$qd" = "1" ] && [ "$qe" = "1" ] && [ "$qf" = "1" ] \
    && [ "$qg" = "2" ] && [ "$qh" = "4" ] && [ "$qi" = "1" ] && [ "$qj" = "1" ] \
    && [ "$qk" = "1" ] && [ "$ql" = "1" ] && [ "$qm" = "1" ] && [ "$qn" = "1" ] \
    && [ "$px" = "1" ] && [ "$py" = "1" ] && [ "$pz" = "1" ] && [ "$qa" = "0" ] && [ "$qb" = "1" ] \
    && [ "$ra" = "3" ] && [ "$rb" = "0" ] && [ "$rc_" = "1" ] \
    && [ "$rd" = "1" ] && [ "$re" = "6" ] && [ "$rf" = "0" ] && [ "$ri" = "1" ] && [ "$rj" = "1" ] \
    && [ "$rg" = "1" ] \
    && [ "$d" = "1" ] && [ "$d2" = "0" ] && [ "$jb" = "2" ] \
    && [ "$tc" = "0" ] && [ "$ta" = "2" ] && [ "$tb" = "3" ] \
    && [ "$tg" = "2" ] && [ "$th" = "1" ] && [ "$td" = "1" ] \
    && [ "$te" = "1" ] && [ "$tf" = "1" ] \
    && [ "$uc" = "0" ] && [ "$uf" = "0" ] && [ "$ua" = "2" ] \
    && [ "$ub" = "5" ] && [ "$ud" = "1" ] && [ "$ue" = "1" ] \
    && [ "$vb" = "0" ] && [ "$vc" = "0" ] && [ "$ve" = "0" ] \
    && [ "$va" = "2" ] && [ "$vd" = "1" ] \
    && [ "$wa" = "1" ] && [ "$wb" = "1" ] && [ "$wc" = "1" ] && [ "$wd" = "3" ] \
    && [ "$we" = "1" ] && [ "$wf" = "1" ] && [ "$ws" = "1" ] && [ "$wt" = "$wu" ] \
    && [ "$wg" = "0" ] && [ "$wh" = "5" ] && [ "$wi" = "5" ] && [ "$wj" = "1" ] \
    && [ "$wk" = "4" ] && [ "$wl" = "1" ] && [ "$wm" = "4" ] && [ "$wn" = "4" ] \
    && [ "$wo" = "2" ] && [ "$wp" = "1" ] && [ "$wq" = "1" ] && [ "$wr" = "1" ] \
    && [ "$xa" = "0" ] && [ "$xb" = "0" ] && [ "$xi" = "0" ] \
    && [ "$xc" = "1" ] && [ "$xd" = "1" ] && [ "$xe" = "1" ] && [ "$xf" = "1" ] && [ "$xg" = "2" ] \
    && [ "$xh" = "1" ] && [ "$xj" = "0" ] && [ "$xk" = "0" ] && [ "$xl" = "1" ] \
    && [ "$xm" = "0" ] && [ "$xn" = "0" ] && [ "$xo" = "0" ] && [ "$xp" = "3" ] && [ "$xq" = "0" ] \
    && [ "$xr" = "1" ] && [ "$xs" = "1" ] \
    && [ "$ya" = "0" ] && [ "$yb" = "0" ] && [ "$yg" = "0" ] && [ "$yh" = "0" ] \
    && [ "$yc" = "1" ] && [ "$yd" = "1" ] && [ "$ye" = "0" ] && [ "$yf" = "0" ] \
    && [ "$yi" = "1" ] && [ "$yj" = "1" ] && [ "$yk" = "1" ] && [ "$yl" = "1" ] \
    && [ "$ym" = "0" ] && [ "$yn" = "0" ] && [ "$yo" = "1" ] \
    && [ "$yp" = "0" ] && [ "$yq" = "0" ] && [ "$yr" = "0" ] \
    && [ "$ys2" = "2" ] && [ "$yt" = "2" ] && [ "$yu" = "4" ] && [ "$yv" = "3" ] \
    && [ "$yw" = "1" ] && [ "$yx" = "1" ] \
    && [ "$yy" = "3" ] && [ "$yz" = "1" ] && [ "$yaa" = "1" ] && [ "$yab" = "0" ] \
    && [ "$yac" = "1" ] && [ "$yad" = "1" ] \
    && [ "$za" = "0" ] && [ "$zm" = "0" ] \
    && [ "$zc" = "0" ] && [ "$zf" = "0" ] && [ "$zj" = "0" ] \
    && [ "$zb" = "1" ] && [ "$zd" = "1" ] && [ "$ze" = "1" ] \
    && [ "$zg" = "1" ] && [ "$zh" = "1" ] && [ "$zi" = "1" ] \
    && [ "$zk" = "1" ] && [ "$zl" = "1" ] \
    && [ "$zn" = "4" ] && [ "$zo" = "1" ] && [ "$zp" = "1" ] && [ "$zq" = "1" ] && [ "$zr" = "1" ] \
    && [ "$zs" = "1" ] && [ "$zt" = "1" ] \
    && [ "$zu" = "2" ] && [ "$zv" = "2" ] \
    && [ "$czn" = "0" ] \
    && [ "$cza" = "1" ] && [ "$czb" = "1" ] \
    && [ "$czc" = "1" ] && [ "$czd" = "1" ] && [ "$cze" = "1" ] && [ "$czf" = "1" ] \
    && [ "$czg" = "1" ] && [ "$czh" = "1" ] \
    && [ "$czi" = "1" ] && [ "$czj" = "1" ] && [ "$czk" = "1" ] && [ "$czl" = "1" ] && [ "$czm" = "1" ] \
    && [ "$czo" = "1" ] \
    && [ "$czp" = "2" ] && [ "$czq" = "2" ] && [ "$czr" = "2" ] && [ "$czs" = "2" ] && [ "$czt" = "2" ] \
    && [ "$czu" = "1" ] && [ "$czv" = "1" ] && [ "$czw" = "1" ] \
    && [ "$zpb" = "0" ] \
    && [ "$zpa" = "2" ] && [ "$zpc" = "2" ] \
    && [ "$cnh" = "0" ] \
    && [ "$cna" = "1" ] && [ "$cnb" = "1" ] && [ "$cnc" = "1" ] && [ "$cnd" = "1" ] \
    && [ "$cne" = "1" ] && [ "$cnf" = "1" ] && [ "$cng" = "1" ] && [ "$cnk" = "1" ] \
    && [ "$cnn" = "1" ] && [ "$cno" = "1" ] && [ "$cnp" = "1" ] \
    && [ "$cnt" = "0" ] \
    && [ "$cnq" = "1" ] && [ "$cnr" = "1" ] && [ "$cns" = "1" ] \
    && [ "$cnu" = "1" ] && [ "$cnv" = "1" ] && [ "$cnw" = "1" ] \
    && [ "$cnx" = "1" ] && [ "$cny" = "1" ] \
    && [ "$cnz" = "1" ] && [ "$cob" = "1" ] && [ "$coc" = "1" ] \
    && [ "$coe" = "1" ] && [ "$cof" = "1" ] && [ "$cog" = "1" ] && [ "$cod" = "1" ] \
    && [ "$coh" = "1" ] && [ "$coi" = "4" ] && [ "$coj" = "4" ] && [ "$con" = "1" ] \
    && [ "$cok" = "0" ] && [ "$com" = "0" ] \
    && [ "$cop" = "1" ] && [ "$coq" = "1" ] && [ "$cor" = "1" ] && [ "$cos" = "1" ] \
    && [ "$cot" = "0" ] && [ "$cpa" = "1" ] && [ "$cou" = "1" ] && [ "$cov" = "2" ] \
    && [ "$cow" = "0" ] && [ "$cox" = "1" ] && [ "$coy" = "1" ] && [ "$coz" = "1" ] \
    && [ "$cpb" = "1" ] && [ "$cpc" = "1" ] && [ "$cpd" = "0" ] && [ "$cpe" = "0" ] \
    && [ "$v54a" = "0" ] && [ "$v54b" = "1" ] && [ "$v54c" = "1" ] \
    && [ "$cpf" = "0" ] && [ "$cpfb" = "0" ] && [ "$cpg" = "0" ] \
    && [ "$cph" = "0" ] && [ "$cpi" = "1" ] && [ "$cpj" = "1" ] \
    && [ "$cpk" = "1" ] && [ "$cpl" = "0" ] \
    && [ "$cpm" = "0" ] && [ "$cpn" = "1" ] && [ "$cpo" = "1" ] \
    && [ "$cpp" = "1" ] && [ "$cpq" = "1" ] && [ "$cpr" = "1" ] && [ "$cps" = "1" ] && [ "$cpt" = "0" ] \
    && [ "$cpu" = "1" ] && [ "$cpv" = "1" ] && [ "$cpw" = "1" ] && [ "$cpx" = "0" ] \
    && [ "$cpy" = "0" ] && [ "$cpz" = "1" ] && [ "$cqa" = "1" ] && [ "$cqb" = "1" ] \
    && [ "$cqc" = "0" ] && [ "$cqd" = "0" ] \
    && [ "$cqe" = "0" ] && [ "$cqf" = "1" ] && [ "$cqg" = "1" ] && [ "$cqh" = "0" ] \
    && [ "$cqi" = "1" ] && [ "$cqj" = "1" ] && [ "$cqk" = "1" ] && [ "$cql" = "1" ] \
    && [ "$cqm" = "1" ] && [ "$cqn" = "1" ] \
    && [ "$cqo" = "0" ] && [ "$cqp" = "0" ] && [ "$cqq" = "1" ] \
    && [ "$cqr" = "1" ] && [ "$cqs" = "1" ] \
    && [ "$zjd" = "2" ] && [ "$zje" = "1" ] \
    && [ "$zja" = "3" ] && [ "$zjf" = "0" ] && [ "$zjb" = "1" ] && [ "$zjc" = "2" ] \
    && [ "$cni" = "0" ] && [ "$cnj" = "1" ] \
    && [ "$cnm" = "0" ] \
    && [ "$cnl" = "1" ] \
    && [ "$qca" -gt 0 ] && [ "$qcb" = "2" ] && [ "$qcc" = "1" ] \
    && [ "$v55n" = "0" ] && [ "$v55u" = "0" ] \
    && [ "$v55a" = "1" ] && [ "$v55b" = "3" ] && [ "$v55c" = "1" ] && [ "$v55d" = "1" ] \
    && [ "$v55e" = "1" ] && [ "$v55f" = "1" ] && [ "$v55g" = "1" ] && [ "$v55h" = "3" ] \
    && [ "$v55i" = "1" ] && [ "$v55j" = "1" ] && [ "$v55k" = "1" ] \
    && [ "$v55l" = "5" ] && [ "$v55m" = "1" ] && [ "$v55o" = "2" ] \
    && [ "$v55p" = "1" ] && [ "$v55q" = "1" ] && [ "$v55r" = "1" ] && [ "$v55s" = "2" ] \
    && [ "$v55t" = "1" ] \
    && [ "$v55w" = "0" ] && [ "$v55x" = "0" ] \
    && [ "$v55v" = "1" ] && [ "$v55y" = "1" ] && [ "$v55z" = "1" ] \
    && [ "$v55aa" = "1" ] && [ "$v55ab" = "1" ] \
    && [ "$v55ac" = "1" ] && [ "$v55ad" = "1" ] && [ "$v55ae" = "1" ] \
    && [ "$v55af" = "1" ] && [ "$v55ag" = "1" ] && [ "$v55ah" = "1" ] && [ "$v55ai" = "1" ] \
    && [ "$v55aj" = "1" ] && [ "$v55ak" = "3" ] \
    && [ "$v55al" = "1" ] && [ "$v55am" = "1" ] && [ "$v55an" = "1" ] && [ "$v55ao" = "1" ] \
    && [ "$v55ap" = "1" ] && [ "$v55aq" = "1" ] && [ "$v55ar" = "1" ] \
    && [ "$v55as" = "1" ] && [ "$v55at" = "1" ] && [ "$v55au" = "1" ] \
    && [ "$v55av" = "1" ] && [ "$v55aw" = "1" ] && [ "$v55ax" = "1" ] && [ "$v55ay" = "1" ] \
    && [ "$v55az" = "1" ] && [ "$v55ba" = "1" ] && [ "$v55bb" = "1" ] && [ "$v55bc" = "1" ] \
    && [ "$v55bd" = "0" ] \
    && [ "$v55be" = "2" ] && [ "$v55bf" = "0" ] && [ "$v55bg" = "0" ] && [ "$v55bh" = "1" ] \
    && [ "$v55bj" = "2" ] && [ "$v55bk" = "1" ] && [ "$v55bl" = "1" ] && [ "$v55bm" = "0" ] \
    && [ "$v56a" = "0" ] && [ "$v56b" = "7" ] && [ "$v56c" = "5" ] && [ "$v56f" = "1" ] \
    && [ "$v56d" = "1" ] && [ "$v56e" = "1" ] \
    && [ "$v56g" = "1" ] && [ "$v56h" = "2" ] && [ "$v56i" = "0" ] \
    && [ "$v56j" = "1" ] && [ "$v56k" = "1" ] && [ "$v56l" = "0" ] \
    && [ "$v56m" = "2" ] && [ "$v56n" = "0" ] && [ "$v56r" = "1" ] && [ "$v56o" = "1" ] \
    && [ "$v56p" = "1" ] && [ "$v56q" = "3" ] \
    && [ "$v56s" = "1" ] && [ "$v56t" = "1" ] && [ "$v56u" = "1" ] && [ "$v56v" = "1" ] \
    && [ "$v56w" = "2" ] && [ "$v56x" = "1" ] && [ "$v56y" = "2" ] && [ "$v56z" = "3" ] \
    && [ "$v56aa" = "1" ] && [ "$v56ab" = "1" ] \
    && [ "$v56ac" = "1" ] && [ "$v56ad" = "1" ] && [ "$v56ae" = "1" ] && [ "$v56af" = "1" ] \
    && [ "$v56ag" = "1" ] && [ "$v56ah" = "1" ] && [ "$v56ai" = "3" ] \
    && [ "$v56aj" = "1" ] && [ "$v56ak" = "1" ] && [ "$v56al" = "0" ] \
    && [ "$v56am" = "1" ] && [ "$v56an" = "1" ] && [ "$v56ao" = "0" ] \
    && [ "$v56ap" = "3" ] && [ "$v56aq" = "2" ] \
    && [ "$v56ar" = "1" ] && [ "$v56as" = "1" ] && [ "$v56at" = "1" ] && [ "$v56au" = "1" ] \
    && [ "$v56av" = "1" ] && [ "$v56aw" = "1" ] && [ "$v56ax" = "1" ] && [ "$v56ba" = "1" ] \
    && [ "$v56bb" = "1" ] && [ "$v56bc" = "0" ] \
    && [ "$v56bd" = "1" ] && [ "$v56be" = "1" ] && [ "$v56bf" = "1" ] && [ "$v56bg" = "1" ] \
    && [ "$v56bh" = "1" ] && [ "$v56bi" = "1" ] && [ "$v56bj" = "1" ] \
    && [ "$v56bl" = "1" ] && [ "$v56bn" = "1" ] && [ "$v56bo" = "1" ] && [ "$v56bp" = "1" ] \
    && [ "$v55cs" = "1" ] && [ "$v55ct" = "1" ] && [ "$v55cu" = "1" ] \
    && [ "$v55cv" = "1" ] && [ "$v55cw" = "1" ] \
    && [ "$v55cx" = "1" ] && [ "$v55cy" = "1" ] && [ "$v55cz" = "1" ] \
    && [ "$v55da" = "1" ] && [ "$v55db" = "1" ] && [ "$v55dc" = "1" ] \
    && [ "$v55dd" = "1" ] && [ "$v55de" = "1" ] && [ "$v55df" = "1" ] \
    && [ "$v55dg" = "1" ] && [ "$v55dh" = "1" ] && [ "$v55di" = "1" ] \
    && [ "$v55dj" = "2" ] && [ "$v55djb" = "2" ] && [ "$v55dk" = "1" ] && [ "$v55dl" = "0" ] \
    && [ "$v55dm" = "1" ] && [ "$v55dn" = "1" ] && [ "$v55do" = "1" ] \
    && [ "$v55dp" = "1" ] && [ "$v55dq" = "1" ] && [ "$v55dr" = "1" ] \
    && [ "$v55ds" = "1" ] && [ "$v55dt" = "1" ] \
    && [ "$v55du" = "1" ] && [ "$v55dv" = "1" ] && [ "$v55dw" = "0" ] && [ "$v55dx" = "1" ] \
    && [ "$v55dy" = "1" ] && [ "$v55dz" = "1" ] && [ "$v55ea" = "1" ] && [ "$v55eb" = "2" ] \
    && [ "$v55ec" = "1" ] && [ "$v55ed" = "3" ] && [ "$v55ee" = "0" ] \
    && [ "$v55ci" = "1" ] && [ "$v55cj" = "1" ] && [ "$v55ck" = "1" ] && [ "$v55cl" = "1" ] \
    && [ "$v55cm" = "1" ] && [ "$v55cn" = "1" ] && [ "$v55co" = "1" ] && [ "$v55cp" = "1" ] \
    && [ "$v55cq" = "1" ] && [ "$v55cr" = "1" ] \
    && [ "$v55ca" = "1" ] && [ "$v55cb" = "1" ] && [ "$v55cc" = "1" ] && [ "$v55cd" = "1" ] \
    && [ "$v55ce" = "1" ] && [ "$v55cf" = "1" ] && [ "$v55cg" = "1" ] && [ "$v55ch" = "0" ] \
    && [ "$v56bq" = "1" ] && [ "$v56br" = "1" ] && [ "$v56bs" = "1" ] && [ "$v56bt" = "0" ] \
    && [ "$v56bu" = "0" ] && [ "$v56bv" = "0" ] && [ "$v56bw" = "1" ] && [ "$v56bx" = "0" ] \
    && [ "$v56by" = "1" ] \
    && [ "$v56ca" = "1" ] && [ "$v56cb" = "1" ] && [ "$v56cc" = "1" ] && [ "$v56cd" = "1" ] \
    && [ "$v56ce" = "1" ] && [ "$v56cf" = "3" ] && [ "$v56cg" = "1" ] && [ "$v56ch" = "1" ] \
    && [ "$v56ci" = "0" ] && [ "$v56cj" = "8" ] && [ "$v56ck" = "1" ] && [ "$v56cl" = "1" ] \
    && [ "$v56cm" = "1" ] && [ "$v56cn" = "0" ] && [ "$v56co" = "0" ] && [ "$v56cp" = "3" ] \
    && [ "$v56cq" = "1" ] && [ "$v56cr" = "1" ] && [ "$v56cs" = "1" ] && [ "$v56ct" = "0" ] \
    && [ "$v56cu" = "1" ] && [ "$v56cv" = "1" ] && [ "$v56cw" = "1" ] \
    && [ "$v56cx" = "1" ] && [ "$v56cy" = "2" ] && [ "$v56cz" = "1" ] && [ "$v56da" = "1" ] \
    && [ "$v56db" = "2" ] && [ "$v56dc" = "1" ] && [ "$v56dd" = "1" ] && [ "$v56de" = "1" ] \
    && [ "$v56df" = "1" ] && [ "$v56dg" = "0" ] && [ "$v56dh" = "1" ] && [ "$v56di" = "2" ] \
    && [ "$v56dj" = "2" ] && [ "$v56dk" = "1" ] \
    && [ "$v56dl" = "0" ] && [ "$v56dm" = "0" ] && [ "$v56dn" = "0" ] && [ "$v56do" = "0" ] \
    && [ "$v56dp" = "1" ] && [ "$v56dq" = "1" ] && [ "$v56dr" = "1" ] && [ "$v56ds" = "1" ] \
    && [ "$v56dt" = "1" ] \
    && [ "$v56du" = "1" ] && [ "$v56dv" = "9" ] && [ "$v56dw" = "1" ] && [ "$v56dx" = "1" ] \
    && [ "$v56dy" = "1" ] && [ "$v56dz" = "0" ] && [ "$v56ea" = "0" ] && [ "$v56eb" = "1" ] \
    && [ "$v56ec" = "1" ] && [ "$v56ed" = "1" ] && [ "$v56ee" = "0" ] && [ "$v56ef" = "0" ] \
    && [ "$v56eg" = "1" ] && [ "$v56eh" = "1" ] && [ "$v56ei" = "1" ] && [ "$v56ej" = "1" ] \
    && [ "$v56ek" = "1" ] && [ "$v56el" = "1" ] && [ "$v56em" = "0" ] && [ "$v56en" = "0" ] \
    && [ "$v56eo" = "1" ] && [ "$v56ep" = "1" ] && [ "$v56eq" = "1" ] && [ "$v56er" = "2" ] \
    && [ "$v56es" = "1" ] && [ "$v56et" = "1" ] && [ "$v56eu" = "1" ] && [ "$v56ev" = "5" ] \
    && [ "$v56ew" = "1" ] \
    && [ "$v56ex" = "1" ] && [ "$v56ey" = "1" ] && [ "$v56ez" = "0" ] && [ "$v56fa" = "1" ] \
    && [ "$v56fb" = "1" ] && [ "$v56fc" = "0" ] && [ "$v56fd" = "2" ] && [ "$v56fe" = "0" ] \
    && [ "$v56ff" = "0" ] && [ "$v56fg" = "1" ] && [ "$v56fl" = "1" ] && [ "$v56fm" = "1" ] && [ "$v56fn" = "0" ] && [ "$v56fo" = "0" ] && [ "$v56fp" = "1" ] && [ "$v56fq" = "1" ] \
    && [ "$v56fr" = "1" ] && [ "$v56fs" = "1" ] && [ "$v56ft" = "1" ] && [ "$v56fu" = "1" ] && [ "$v56fv" = "3" ] && [ "$v56fh" = "1" ] && [ "$v56fi" = "1" ] \
    && [ "$v56fj" = "1" ] && [ "$v56fk" = "0" ] \
    && [ "$v55bi" = "0" ] \
    && [ "$v55ef" = "1" ] && [ "$v55eg" = "1" ] && [ "$v55eh" = "1" ] && [ "$v55ei" = "0" ] \
    && [ "$v55ej" = "1" ] && [ "$v55ek" = "1" ] \
    && [ "$v55el" = "0" ] && [ "$v55em" = "2" ] && [ "$v55en" = "1" ] \
    && [ "$v55eo" = "0" ] && [ "$v55ep" = "2" ] && [ "$v55eq" = "0" ] \
    && [ "$v55er" = "6" ] && [ "$v55es" = "1" ] \
    && [ "$v55et" = "2" ] && [ "$v55eu" = "1" ] && [ "$v55ev" = "1" ] \
    && [ "$v55ew" = "1" ] && [ "$v55ex" = "0" ] && [ "$v55ey" = "2" ] \
    && [ "$v55ez" = "1" ] && [ "$v55fa" = "1" ] \
    && [ "$v55fb" = "0" ] && [ "$v55fc" = "2" ] && [ "$v55fd" = "2" ] \
    && [ "$v55fe" = "0" ] && [ "$v55ff" = "1" ] && [ "$v55fg" = "1" ] \
    && [ "$v55fh" = "1" ] && [ "$v55fi" = "0" ] \
    && [ "$v55fj" = "1" ] && [ "$v55fk" = "0" ] && [ "$v55fl" = "4" ] \
    && [ "$v55fm" = "2" ] && [ "$v55fn" = "1" ] && [ "$v55fo" = "1" ] \
    && [ "$v55fp" = "1" ] && [ "$v55fq" = "1" ] && [ "$v55fr" = "1" ] \
    && [ "$v55fs" = "0" ] && [ "$v55ft" = "1" ] \
    && [ "$v57aa" = "1" ] && [ "$v57ab" = "1" ] && [ "$v57ac" = "0" ] && [ "$v57ad" = "1" ] && [ "$v57ae" = "1" ] \
    && [ "$v58aa" = "0" ] && [ "$v58ab" = "0" ] && [ "$v58ac" = "0" ] && [ "$v58ad" = "0" ] && [ "$v58ae" = "0" ] && [ "$v58af" = "0" ] \
    && [ "$v58ag" = "0" ] && [ "$v58ah" = "0" ] && [ "$v58ai" = "4" ] && [ "$v58aj" = "1" ] && [ "$v58ak" = "1" ] && [ "$v58al" = "0" ] \
    && [ "$v58am" = "1" ] && [ "$v58an" = "0" ] && [ "$v58ao" = "1" ] && [ "$v58ap" = "0" ] && [ "$v58aq" = "2" ] \
    && [ "$v58ar" = "1" ] && [ "$v58as" = "1" ] \
    && [ "$v58bb" = "1" ] && [ "$v58bc" = "1" ] && [ "$v58bd" = "0" ] && [ "$v58be" = "0" ] && [ "$v58bf" = "0" ] \
    && [ "$v58bg" = "0" ] && [ "$v58bh" = "1" ] && [ "$v58bi" = "2" ] && [ "$v58bj" = "1" ] && [ "$v58bk" = "0" ] \
    && [ "$v58bl" = "1" ] && [ "$v58bm" = "1" ] && [ "$v58bn" = "1" ] && [ "$v58bo" = "0" ] && [ "$v58bp" = "1" ] \
    && [ "$v58bq" = "3" ] && [ "$v58br" = "1" ] && [ "$v58bs" = "1" ] && [ "$v58bt" = "0" ] && [ "$v58bu" = "1" ] && [ "$v58bv" = "1" ] \
    && [ "$v58bw" = "1" ] && [ "$v58bx" = "1" ] && [ "$v58by" = "1" ] \
    && [ "$v58bz" = "0" ] && [ "$v58ca" = "3" ] \
    && [ "$v58cb" = "1" ] && [ "$v58cc" = "1" ] && [ "$v58cd" = "1" ] && [ "$v58ce" = "1" ] && [ "$v58cf" = "1" ] && [ "$v58cg" = "1" ] \
    && [ "$v58ch" = "0" ] && [ "$v58ci" = "0" ] && [ "$v58cj" = "2" ] && [ "$v58ck" = "1" ] && [ "$v58cl" = "1" ] && [ "$v58cm" = "0" ] && [ "$v58cn" = "1" ] && [ "$v58co" = "0" ] \
    && [ "$v58at" = "0" ] && [ "$v58au" = "0" ] && [ "$v58av" = "1" ] && [ "$v58aw" = "2" ] && [ "$v58ax" = "1" ] && [ "$v58ay" = "1" ] && [ "$v58az" = "1" ] && [ "$v58ba" = "2" ] \
    && [ "$v59aa" = "1" ] && [ "$v59ab" = "1" ] && [ "$v59ac" = "1" ] && [ "$v59ad" = "1" ] && [ "$v59ae" = "1" ] && [ "$v59af" = "1" ] && [ "$v59ag" = "3" ] && [ "$v59ah" = "4" ] && [ "$v59ai" = "1" ] \
    && [ "$v59aj" = "16" ] && [ "$v59ak" = "13" ] && [ "$v59al" = "11" ] && [ "$v59am" = "8" ] && [ "$v59an" = "1" ] && [ "$v59ao" = "3" ] && [ "$v59ap" = "1" ] && [ "$v59aq" = "13" ] && [ "$v59ar" = "2" ] \
    && [ "$v59as" = "0" ] && [ "$v59at" = "0" ] && [ "$v59au" = "1" ] && [ "$v59av" = "47" ] && [ "$v59aw" = "1" ] && [ "$v59ax" = "1" ] && [ "$v59ay" = "1" ] && [ "$v59az" = "1" ] && [ "$v59ba" = "0" ] && [ "$v59bb" = "3" ] && [ "$v59bc" = "1" ] && [ "$v59bd" = "0" ] && [ "$v59be" = "1" ] && [ "$v59bf" = "1" ] && [ "$v59bg" = "0" ] && [ "$v59bh" = "1" ] && [ "$v59bi" = "0" ] && [ "$v59bj" = "1" ] \
    && [ "$sb" = "2" ] && [ "$sg" = "1" ] \
    && [ "$v59bk" = "1" ] && [ "$v59bl" = "1" ] && [ "$v59bm" = "1" ] && [ "$v59bn" = "1" ] && [ "$v59bo" = "1" ] && [ "$v59bp" = "1" ] && [ "$v59bq" = "1" ] && [ "$v59br" = "1" ] && [ "$v59bs" = "2" ] && [ "$v59bt" = "1" ] \
    && [ "$v59bu" = "2" ] && [ "$v59bv" = "0" ] && [ "$v59bw" = "2" ] \
    && [ "$v59bz" = "4" ] && [ "$v59ca" = "0" ] \
    && [ "$v60p" = "1" ] && [ "$v60ports" = "1" ] && [ "$v60portengine" = "1" ] && [ "$v60portui" = "2" ] \
    && [ "$v60m" = "1" ] && [ "$v60n" = "2" ] && [ "$v60o" = "2" ] \
    && [ "$v60i" = "1" ] && [ "$v60j" = "1" ] && [ "$v60k" = "0" ] && [ "$v60l" = "1" ] \
    && [ "$v60a" = "1" ] && [ "$v60b" = "1" ] && [ "$v60c" = "1" ] && [ "$v60d" = "1" ] && [ "$v60e" = "1" ] && [ "$v60f" = "2" ] && [ "$v60g" = "1" ] && [ "$v60h" = "3" ] \
    && [ "$v59ch" = "1" ] && [ "$v59ci" = "1" ] \
    && [ "$v59ce" = "2" ] && [ "$v59cf" = "1" ] && [ "$v59cg" = "0" ] && [ "$v59cb" = "2" ] && [ "$v59cc" = "2" ] && [ "$v59cd" = "0" ] \
    && [ "$v59bx" = "1" ] && [ "$v59by" = "0" ] \
    && [ "$v61a" = "0" ] && [ "$v61b" = "1" ] && [ "$v61c" = "1" ] && [ "$v61d" = "0" ] && [ "$v61e" = "0" ] && [ "$v61f" = "0" ] \
    && [ "$v61g" = "0" ] && [ "$v61h" = "1" ] && [ "$v61i" = "1" ] && [ "$v61j" = "4" ] && [ "$v61k" = "1" ] && [ "$v61l" = "0" ] \
    && [ "$v62periodic" = "1" ] && [ "$v62header" = "1" ] && [ "$v62library" = "1" ] \
    && [ "$v62healthRemote" = "1" ] && [ "$v62healthAnalytics" = "0" ] && [ "$v62quietAnalytics" = "0" ] && [ "$v62healthAction" = "1" ] \
    && [ "$v62analyticsCall" = "1" ] && [ "$v62analyticsLegacy" = "0" ] && [ "$v62analyticsIdentity" = "1" ] && [ "$v62analyticsRedirect" = "1" ] && [ "$v62analyticsProtocol" = "1" ] \
    && [ "$v62playerViewer" = "1" ] && [ "$v62playerScope" = "1" ] && [ "$v62playerPrivate" = "1" ] \
    && [ "$v62companionClick" = "8705a9b960a48956e1756e116c8feccb4c8891dce92a71bcc42e54332e6dfa54" ] \
    && [ "$v62syncRecovery" = "1" ] && [ "$v62syncPidGuard" = "0" ] \
    && [ "$v62classicLogin" = "1" ] && [ "$v62classicSteam" = "1" ] \
    && [ "$v62settingsRoute" = "1" ] && [ "$v62settingsModal" = "0" ] && [ "$v62settingsDraft" = "1" ] && [ "$v62settingsMobile" = "1" ] \
    && [ "$v62worldOrder" = "1" ] && [ "$v62magentaButton" = "0" ] \
    && [ "$v62offlineGrey" = "1" ] && [ "$v62flatpakLatest" = "1" ] && [ "$v62flatpakAdvanced" = "1" ] && [ "$v62reforgedMagenta" = "1" ] \
    && [ "$v62bossGrey" = "1" ] && [ "$v62gateGrid" = "1" ] && [ "$v62gateMobile" = "1" ] && [ "$v62gateOldCache" = "0" ] && [ "$v62bossGreyCache" = "2" ] \
    && [ "$v62portalLayout" = "1" ] && [ "$v62portalLegacy" = "0" ] && [ "$v62portalCache" = "2" ] \
    && [ "$v62themes" = "1" ] && [ "$v62themePages" = "2" ] && [ "$v62overlayWriters" = "3" ] && [ "$v62presentationMigration" = "5" ] && [ "$v62huginLimits" = "3" ] && [ "$v62huginMigration" = "1" ] && [ "$v62presentationAssets" = "1" ] \
    && [ "$v62turnDefault" = "1" ] && [ "$v62turnCeiling" = "1" ] && [ "$v62turnUpgrade" = "1" ] && [ "$v62turnForm" = "1" ] && [ "$v62turnUnlock" = "1" ] && [ "$v62turnStale" = "0" ] && [ "$v62turnWatchdog" = "1" ] \
    && [ "$v62replayLive" = "1" ] && [ "$v62replayMeasure" = "0" ] && [ "$v62replayOwner" = "1" ] && [ "$v62replayKeep" = "1" ] && [ "$v62cardProject" = "1" ] && [ "$v62cardPoll" = "1" ] \
    && [ "$v62remote" = "1" ] \
    && [ "$v62emptyGuard" = "0" ] && [ "$v62emptyPlan" = "1" ] && [ "$v62failedOperations" = "3" ] \
    && [ "$v62flatpakRecommended" = "1" ] && [ "$v62flatpakPanel" = "1" ] && [ "$v62entryAssets" = "1" ] && [ "$v62entryCard" = "1" ] && [ "$v62entryLegacy" = "1" ] && [ "$v62entryPages" = "2" ] \
    && [ "$v62loginSetting" = "1" ] && [ "$v62loginSelector" = "1" ] && [ "$v62loginDefault" = "1" ] && [ "$v62joinOverview" = "1" ] && [ "$v62playersOverview" = "1" ] \
    && [ "$v63harvestReferences" = "1" ] \
    && echo "IMAGE VERIFY OK" || { echo "IMAGE VERIFY FAILED"; nameTheFailures; exit 1; }
PHVVERIFYEOF

# Refuse to proceed on a truncated payload rather than verify a fraction of it and pass.
verifyBytes=$(wc -c < "$VERIFY_SH")
echo "=== verify payload is $verifyBytes bytes (mounted, not argv) ==="
if [ "$verifyBytes" -lt 10000 ]; then
  echo "IMAGE VERIFY FAILED -- the verify payload is only $verifyBytes bytes; it did not assemble"
  exit 1
fi

# 2.58: ask the scanner Docker Hub runs. The in-image markers assert the packages that carried
# the 2.57 findings are gone; this asks docker scout itself, so a NEW carrier shows up as a
# number here rather than on the Hub page after the push. Critical+high only: jammy's
# unfixable medium/low findings in base packages (pcre2, gnutls, dash, tar...) would otherwise
# fail every build. Distinct (advisory, package) pairs, the same way Scout's own total counts.
# Not installed on this host reads "unavailable" and fails v58al on purpose -- install it
# (github.com/docker/scout-cli release tarball, binary into ~/.docker/cli-plugins/docker-scout)
# rather than skip it. SCOUT_MAX_CH=<n> raises the bar for a knowingly accepted finding; the
# log records the number either way.
SCOUT_CH=unavailable
SCOUT_SARIF="$TMPDIR/phvalheim-scout-$TAG.sarif.json"
if docker scout version >/dev/null 2>&1; then
	echo "=== docker scout cves on $IMAGE_ID (critical+high) ==="
	rm -f "$SCOUT_SARIF"
	# Preserve the raw report. Only exact package/CVE pairs with upstream evidence
	# in the reviewed VEX document are excluded; new findings still fail the gate.
	docker scout cves "local://$IMAGE_ID" --format sarif --output "$TMPDIR/phvalheim-scout-$TAG-raw.sarif.json" >/dev/null 2>&1
	# Applicability is tied to these exact binaries, not just shared Go module versions.
	if ! docker run --rm -i --entrypoint sha256sum "$IMAGE_ID" -c - < "$REPO/docs/security/remote-access-binaries.sha256"; then
		echo "Provider binaries changed; reassess the VEX before publishing."
		exit 1
	fi
	SCOUT_VEX=(--vex-location "$REPO/docs/security/remote-access.vex.json" --vex-author 'PhValheim development assessment' --only-vex-affected)
	echo "=== Applying documented exact-version VEX assessments: docs/security/remote-access.vex.json ==="
	if docker scout cves "local://$IMAGE_ID" "${SCOUT_VEX[@]}" --format sarif --output "$SCOUT_SARIF" >/dev/null 2>&1 && [ -s "$SCOUT_SARIF" ]; then
		SCOUT_CH=$(python3 - "$SCOUT_SARIF" <<'PHVSCOUTEOF'
import json, sys
s = json.load(open(sys.argv[1])); run = s['runs'][0]
rules = {r['id']: r for r in run['tool']['driver'].get('rules', [])}
seen = set()
for r in run.get('results', []):
    p = rules.get(r['ruleId'], {}).get('properties', {})
    if p.get('cvssV3_severity') in ('CRITICAL', 'HIGH'):
        seen.add((r['ruleId'], tuple(p.get('purls', []))))
print(len(seen))
PHVSCOUTEOF
)
		docker scout cves "local://$IMAGE_ID" "${SCOUT_VEX[@]}" --only-severity critical,high --format packages 2>/dev/null | awk 'NF && ++lines <= 40'
	else
		SCOUT_CH=scanfailed
	fi
fi
SCOUT_MAX_CH="${SCOUT_MAX_CH:-0}"
if [ "$SCOUT_MAX_CH" != "0" ] && [ "$SCOUT_CH" -le "$SCOUT_MAX_CH" ] 2>/dev/null; then
	echo "=== scout critical+high=$SCOUT_CH accepted under SCOUT_MAX_CH=$SCOUT_MAX_CH ==="
	SCOUT_CH=0
fi
echo "=== scout critical+high=$SCOUT_CH (want 0) ==="
verify_status=0
docker run --rm -e EXPECT_VER="$EXPECT_VER" -e SCOUT_CH="$SCOUT_CH" \
  -v "$VERIFY_SH":/phvalheim-verify.sh:ro \
  --entrypoint sh "$IMAGE_ID" /phvalheim-verify.sh > "$work/verify.log" || verify_status=$?
cat "$work/verify.log"
if (( verify_status != 0 )); then exit "$verify_status"; fi
sed -n '$p' "$work/verify.log" | cmp -s - <(printf 'IMAGE VERIFY OK\n') || die "Missing final IMAGE VERIFY OK line."

# Only this nonlive tag is pushed from the daemon. Pin the exact remote
# manifest bytes, then verify that the immutable reference resolves to the
# config ID that ran the checks. An image index has no config and fails closed.
docker tag "$IMAGE_ID" "$candidate"
docker push "$candidate"
remote_digest() {
    docker buildx imagetools inspect --raw "$1" | sha256sum | awk '{print "sha256:" $1}'
}
digest=$(remote_digest "$candidate")
verified="$IMAGE_REPO@$digest"
docker buildx imagetools inspect --raw "$verified" > "$work/manifest.json"
manifest_hash=$(sha256sum < "$work/manifest.json")
[[ sha256:${manifest_hash%% *} == "$digest" ]] || die "Registry returned different manifest bytes for $verified."
config=$(jq -er '
    select(.schemaVersion == 2 and (has("manifests") | not) and (.layers | type == "array"))
    | .config.digest
' "$work/manifest.json") || die "Expected a single image manifest at $verified."
[[ $config == "$IMAGE_ID" ]] || die "Registry config $config differs from tested image $IMAGE_ID."

echo "=== digest ==="
echo "$verified"
if [[ -n $EXTRA_TAGS ]]; then
    python3 dev_tools/check-release-catalog.py "$EXPECT_VER" "$PHV_RELEASE_ISSUE" --digest "$digest"
fi
for tag in "${live_tags[@]}"; do
    dest="$IMAGE_REPO:$tag"
    echo "=== publishing $dest from $verified ==="
    docker buildx imagetools create --prefer-index=false --tag "$dest" "$verified"
    actual=$(remote_digest "$dest")
    [[ $actual == "$digest" ]] || die "$dest resolved to $actual, expected $digest."
    echo "=== confirmed $dest @ $actual ==="
done
echo "=== done $(date -u) ==="
