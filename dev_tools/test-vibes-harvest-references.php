<?php
# Regression for #161: exercise the shipped vibesHarvest with synthetic reference bytes.
# Usage: php dev_tools/test-vibes-harvest-references.php
# Negative control: VIBES_HARVEST_SOURCE=/path/to/original/libs.php php dev_tools/test-vibes-harvest-references.php
# The shared loader cannot relocate libs.php's unconditional VIBES_WORLDS_DIR constant.
# Load its real dependencies normally, then rewrite only the two include paths and that
# world-root literal. No harvest, filesystem, hash, manifest or indexing function is mocked.
# An empty private Build Pak prevents the real indexer from finding any executable;
# publicizing/decompiling are explicitly disabled, so these bytes need not be game DLLs.

define('VIBES_ROOT', sys_get_temp_dir() . '/vibes-harvest-' . bin2hex(random_bytes(8)));
require __DIR__ . '/vibes-test-lib.php';
vibesTestLoad('env');

function harvestRemove($path) {
	if (strpos($path, VIBES_ROOT . '/') !== 0 && $path !== VIBES_ROOT) throw new RuntimeException('Cleanup outside fixture root');
	if (is_link($path) || is_file($path)) {
		if (!unlink($path)) throw new RuntimeException("Cannot unlink fixture $path");
	} elseif (is_dir($path)) {
		foreach (scandir($path) as $entry) if ($entry !== '.' && $entry !== '..') harvestRemove("$path/$entry");
		if (!rmdir($path)) throw new RuntimeException("Cannot remove fixture $path");
	}
}
register_shutdown_function(function () { harvestRemove(VIBES_ROOT); });

$source = getenv('VIBES_HARVEST_SOURCE') ?: dirname(__DIR__) . '/container/engine/tools/vibes/lib/libs.php';
$src = file_get_contents($source);
if ($src === false) throw new RuntimeException('Cannot read harvest source');
$rewrites = [
	"require_once '/opt/stateless/nginx/www/includes/vibes.php';" => 'require_once ' . var_export(dirname(__DIR__) . '/container/nginx/www/includes/vibes.php', true) . ';',
	"require_once __DIR__ . '/env.php';" => "vibesTestLoad('env');",
	"const VIBES_WORLDS_DIR = '/opt/stateful/games/valheim/worlds';" => 'const VIBES_WORLDS_DIR = ' . var_export(VIBES_ROOT . '/worlds', true) . ';',
];
foreach ($rewrites as $from => $to) {
	if (substr_count($src, $from) !== 1) throw new RuntimeException('Production loader path changed: ' . $from);
	$src = str_replace($from, $to, $src);
}
if (substr($src, 0, 5) !== '<?php') throw new RuntimeException('Harvest source is not PHP');
eval(substr($src, 5));

$required = [
	'netstandard.dll', 'Splatform.dll',
	'UnityEngine.AnimationModule.dll', 'UnityEngine.CoreModule.dll', 'UnityEngine.dll', 'UnityEngine.IMGUIModule.dll',
	'UnityEngine.InputLegacyModule.dll', 'UnityEngine.PhysicsModule.dll', 'UnityEngine.TextRenderingModule.dll',
	'UnityEngine.UI.dll', 'UnityEngine.UIModule.dll', 'Unity.TextMeshPro.dll',
	'assembly_guiutils.dll', 'assembly_utils.dll', 'assembly_valheim.dll',
];
$optional = ['System.Memory.dll', 'System.Runtime.CompilerServices.Unsafe.dll'];
$extra = ['UnityEngine.AudioModule.dll', 'Unity.Collections.dll', 'assembly_extra.dll'];
$fixtures = [];
$doc = ['libs' => ['publicize' => false, 'decompile' => false]];
$libs = vibesLibsDir();
$manifestFile = "$libs/manifest.json";

function harvestPut($path, $bytes) {
	if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true)) throw new RuntimeException('Cannot create fixture directory');
	if (file_put_contents($path, $bytes) !== strlen($bytes)) throw new RuntimeException("Cannot write fixture $path");
}

function harvestWorld($world, array $optionals, $build, $mtime) {
	global $required, $extra, $fixtures;
	$files = [];
	foreach (array_merge($required, $extra, $optionals) as $file) {
		$files[$file] = "synthetic\0$world\0$file\0$build\n";
		harvestPut(vibesWorldManagedDir($world) . "/$file", $files[$file]);
	}
	harvestPut(vibesWorldManagedDir($world) . '/ignored.txt', 'not an assembly');
	harvestPut(vibesWorldManagedDir($world) . '/System.Unrelated.dll', 'not a requested reference');
	harvestPut(VIBES_WORLDS_DIR . "/$world/game/steamapps/appmanifest_896660.acf", '"buildid" "' . $build . '"');
	if (!touch(vibesWorldManagedDir($world) . '/assembly_valheim.dll', $mtime)) throw new RuntimeException('Cannot set fixture mtime');
	$fixtures[$world] = ['files' => $files, 'build' => (string)$build];
}

function harvestRun($world = 'older', $hook = null, $settings = null) {
	global $doc;
	clearstatcache();
	$steps = [];
	$result = vibesHarvest($settings ?? $doc, function ($label, $progress, $detail) use (&$steps, $hook) {
		$steps[] = $progress;
		if ($hook) $hook($progress);
	}, $world);
	clearstatcache();
	return [$result, $steps];
}

function harvestSuccess($label, $world, $explicit = false, $settings = null) {
	global $fixtures, $optional, $libs;
	[$r, $steps] = harvestRun($explicit === false ? $world : $explicit, null, $settings);
	check("$label: succeeds", ($r['success'] ?? null) === true && ($r['error'] ?? null) === null && in_array(100, $steps, true), $r['error'] ?? '');
	if (($r['success'] ?? false) !== true) return;
	$m = vibesLibsManifest();
	$expected = [];
	foreach ($fixtures[$world]['files'] as $file => $bytes) $expected[$file] = hash('sha256', $bytes);
	$actual = $m['files'] ?? [];
	ksort($expected); ksort($actual);
	check("$label: exact manifest entries and hashes", $actual === $expected && $m === $r['manifest']);
	$bytesMatch = true;
	foreach ($fixtures[$world]['files'] as $file => $bytes) $bytesMatch = $bytesMatch && is_file("$libs/$file") && file_get_contents("$libs/$file") === $bytes;
	check("$label: every copied file has source bytes", $bytesMatch);
	foreach ($optional as $file) {
		$present = isset($expected[$file]);
		check("$label: $file disk/manifest agree", array_key_exists($file, $actual) === $present && ($present ? is_file("$libs/$file") : !file_exists("$libs/$file") && !is_link("$libs/$file")));
	}
	check("$label: source identity and copy-only metadata", ($m['sourceWorld'] ?? null) === $world
		&& ($m['gameBuild'] ?? null) === $fixtures[$world]['build']
		&& ($m['assemblySha256'] ?? null) === $expected['assembly_valheim.dll']
		&& ($m['publicized'] ?? null) === false && ($m['decompiled'] ?? null) === false
		&& ($m['typesIndexed'] ?? null) === 0 && is_file("$libs/types.txt") && file_get_contents("$libs/types.txt") === ''
		&& !file_exists("$libs/assembly_valheim_publicized.dll") && !file_exists("$libs/decompiled")
		&& !file_exists("$libs/ignored.txt") && !file_exists("$libs/System.Unrelated.dll"));
}

function harvestSeed() {
	global $libs, $manifestFile;
	harvestRemove($libs);
	[$r] = harvestRun('older');
	if (($r['success'] ?? false) !== true || !is_file($manifestFile) || vibesLibsManifest() !== $r['manifest']) {
		throw new RuntimeException('Both-optional-present positive control failed: ' . ($r['error'] ?? 'manifest missing'));
	}
}

function harvestFailure($label, array $run, $diagnostic = '', $manifestBlocked = false) {
	global $manifestFile;
	[$r, $steps] = $run;
	check("$label: fails without completion", ($r['success'] ?? null) === false && array_key_exists('manifest', $r) && $r['manifest'] === null && !in_array(100, $steps, true));
	check("$label: useful diagnostic", is_string($r['error'] ?? null) && $r['error'] !== '' && ($diagnostic === '' || stripos($r['error'], $diagnostic) !== false), $r['error'] ?? '');
	check("$label: no stale success manifest", vibesLibsManifest() === null && ($manifestBlocked ? is_dir($manifestFile) : !file_exists($manifestFile) && !is_link($manifestFile)));
}

harvestWorld('older', $optional, 100, 1000000000);
harvestWorld('newer', [], 200, 1000000200);
harvestWorld('memory_only', [$optional[0]], 150, 1000000100);
harvestWorld('unsafe_only', [$optional[1]], 151, 1000000101);
check('isolated worlds and empty Build Pak', VIBES_WORLDS_DIR === VIBES_ROOT . '/worlds' && !file_exists(vibesPakCurrent()) && vibesPakBin('ilspycmd') === null && vibesPakPublicizer() === null);

harvestSuccess('both optional present', 'older');
harvestSuccess('older to newer removes both optional references', 'newer');
harvestSuccess('newer to older restores both optional references', 'older');
harvestSuccess('Unsafe absent independently', 'memory_only');
harvestSuccess('Memory absent independently', 'unsafe_only');
harvestSuccess('neither optional present', 'newer');
harvestSuccess('automatic newest source', 'newer', null);
$selectedDoc = $doc;
$selectedDoc['libs']['source_world'] = 'older';
harvestSuccess('configured source overrides newest', 'older', null, $selectedDoc);

foreach (['assembly_valheim.dll', 'assembly_utils.dll', 'UnityEngine.CoreModule.dll'] as $missing) {
	harvestSeed();
	$path = vibesWorldManagedDir('older') . "/$missing";
	$bytes = file_get_contents($path);
	if (!unlink($path)) throw new RuntimeException('Cannot remove required fixture');
	check("missing $missing: valid other source remains", is_file(vibesWorldManagedDir('newer') . '/assembly_valheim.dll'));
	harvestFailure("missing required $missing", harvestRun('older'), $missing === 'assembly_valheim.dll' ? 'older' : $missing);
	harvestPut($path, $bytes);
	touch(vibesWorldManagedDir('older') . '/assembly_valheim.dll', 1000000000);
}

foreach (['../older', 'missing_world'] as $world) {
	foreach ([true, false] as $explicit) {
		harvestSeed();
		$settings = $doc;
		$settings['libs']['source_world'] = $world;
		harvestFailure(($explicit ? 'explicit' : 'configured') . " invalid source $world", harvestRun($explicit ? $world : null, null, $settings), $world);
	}
}

harvestSeed();
if (!rename(VIBES_WORLDS_DIR, VIBES_ROOT . '/worlds-hidden')) throw new RuntimeException('Cannot hide fixture worlds');
harvestFailure('no source worlds', harvestRun(null));
if (!rename(VIBES_ROOT . '/worlds-hidden', VIBES_WORLDS_DIR)) throw new RuntimeException('Cannot restore fixture worlds');

harvestSeed();
harvestRemove("$libs/{$optional[1]}");
if (!symlink(VIBES_ROOT . '/nonexistent-target', "$libs/{$optional[1]}")) throw new RuntimeException('Cannot create dangling fixture link');
check('cleanup control: stale file and dangling symlink exist', is_file("$libs/{$optional[0]}") && is_link("$libs/{$optional[1]}") && !file_exists("$libs/{$optional[1]}"));
harvestSuccess('stale file and dangling optional link removed', 'newer');

foreach (['assembly_utils.dll', $optional[0], 'UnityEngine.AudioModule.dll'] as $file) {
	harvestSeed();
	harvestRemove("$libs/$file");
	harvestPut("$libs/$file/collision", 'keep');
	harvestFailure("copy destination collision $file", harvestRun('older'), $file);
	check("$file: collision content preserved", file_get_contents("$libs/$file/collision") === 'keep');
}

foreach ($optional as $file) {
	harvestSeed();
	harvestRemove("$libs/$file");
	harvestPut("$libs/$file/collision", 'keep');
	harvestFailure("optional cleanup collision $file", harvestRun('newer'), $file);
	check("$file: failed cleanup preserves collision", file_get_contents("$libs/$file/collision") === 'keep');
}

foreach ($optional as $file) {
	harvestSeed();
	$path = vibesWorldManagedDir('older') . "/$file";
	$bytes = file_get_contents($path);
	harvestRemove($path);
	if (!symlink(VIBES_ROOT . '/missing-optional', $path)) throw new RuntimeException('Cannot create invalid source link');
	harvestFailure("present but dangling optional source $file", harvestRun('older'), $file);
	harvestRemove($path);
	harvestPut($path, $bytes);
}

harvestSeed();
harvestRemove($manifestFile);
if (!symlink(VIBES_ROOT . '/missing-manifest', $manifestFile)) throw new RuntimeException('Cannot create dangling manifest');
harvestSuccess('dangling manifest is invalidated', 'older');
check('successful manifest replaced dangling link', is_file($manifestFile) && !is_link($manifestFile));

harvestSeed();
harvestRemove($manifestFile);
harvestPut("$manifestFile/collision", 'keep');
$before = file_get_contents("$libs/assembly_valheim.dll");
$run = harvestRun('newer');
harvestFailure('manifest invalidation collision', $run, 'manifest', true);
check('invalidation failure does not start or modify references', $run[1] === [] && file_get_contents("$libs/assembly_valheim.dll") === $before && file_get_contents("$manifestFile/collision") === 'keep');

harvestSeed();
$tempManifest = $manifestFile . '.tmp.' . getmypid();
harvestPut("$tempManifest/collision", 'keep');
harvestPut("$libs/assembly_valheim.dll", 'stale destination');
harvestFailure('manifest temporary write collision', harvestRun('older'), 'manifest');
check('write failure occurred after valid copies', file_get_contents("$libs/assembly_valheim.dll") === $fixtures['older']['files']['assembly_valheim.dll'] && file_get_contents("$tempManifest/collision") === 'keep');

harvestSeed();
$blocked = false;
harvestPut("$libs/assembly_valheim.dll", 'stale destination');
$run = harvestRun('older', function ($progress) use (&$blocked, $manifestFile) {
	// A real rename collision introduced after invalidation, through the public progress callback.
	if ($progress === 90) {
		harvestRemove($manifestFile);
		harvestPut("$manifestFile/collision", 'keep');
		$blocked = true;
	}
});
harvestFailure('manifest final rename collision', $run, 'manifest', true);
check('rename failure reached write with valid source copies', $blocked && is_file($manifestFile . '.tmp.' . getmypid()) && file_get_contents("$libs/assembly_valheim.dll") === $fixtures['older']['files']['assembly_valheim.dll']);

check('no Build Pak tools were introduced or used', !file_exists(vibesPakCurrent()) && vibesPakBin('ilspycmd') === null && vibesPakPublicizer() === null);
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
