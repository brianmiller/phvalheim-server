<?php
# Regression for #169: Force Update must replace even a healthy Build Pak of the same version.
# Set PHV_FORCE_BASE to a second checkout to run this oracle against its installer.

define('VIBES_ROOT', sys_get_temp_dir() . '/vibes-force-' . bin2hex(random_bytes(12)));
if (!mkdir(VIBES_ROOT, 0700)) exit(1);
$base = realpath(getenv('PHV_FORCE_BASE') ?: dirname(__DIR__));
if ($base === false) throw new RuntimeException('Invalid PHV_FORCE_BASE');
require $base . '/dev_tools/vibes-test-lib.php';
vibesTestLoad('pak');

$version = '1.0.0';
$current = vibesPakCurrent();
$installed = vibesPath("buildpak/$version");
$source = vibesPath('release');
$tar = vibesPath('release.tar.gz');
$project = vibesProjectDir('unrelated') . '/Mod.cs';
mkdir(dirname($project), 0700, true);
file_put_contents($project, "class Mod {}\n");

function makePak($dir, $version, $bytes) {
	mkdir("$dir/dotnet", 0700, true);
	mkdir("$dir/git/usr/bin", 0700, true);
	file_put_contents("$dir/manifest.json", json_encode([
		'version' => $version, 'pakFormat' => VIBES_PAK_FORMATS[0], 'base' => VIBES_PAK_BASE,
	]));
	file_put_contents("$dir/dotnet/dotnet", $bytes);
	file_put_contents("$dir/git/usr/bin/git", "#!/bin/sh\necho git\n");
	chmod("$dir/dotnet/dotnet", 0755);
	chmod("$dir/git/usr/bin/git", 0755);
	file_put_contents("$dir/selftest.sh", "test -x dotnet/dotnet && test -x git/usr/bin/git\n");
}

function archivePak($version, $tar) {
	$r = vibesRun(['/usr/bin/tar', '-czf', $tar, 'release'], VIBES_ROOT, null, 10);
	if (!$r['ok']) throw new RuntimeException($r['err']);
	clearstatcache();
	file_put_contents("$tar.sha256", hash_file('sha256', $tar));
	return ['version' => $version, 'url' => "file://$tar", 'sizeBytes' => filesize($tar),
	        'sha256Url' => "file://$tar.sha256"];
}

function checkActive($case, $bytes) {
	global $current, $version, $project;
	clearstatcache(true);
	check("$case keeps current pointing at $version", is_link($current) && readlink($current) === $version);
	check("$case has the expected toolchain bytes", file_get_contents("$current/dotnet/dotnet") === $bytes);
	check("$case leaves the active pak healthy", vibesPakReady() && vibesPakSelftest($current, $version)[0]);
	check("$case preserves the unrelated project", file_get_contents($project) === "class Mod {}\n");
}

$old = "#!/bin/sh\necho original\n";
$new = "#!/bin/sh\necho replacement\n";
makePak($installed, $version, $old);
symlink($version, $current);
makePak($source, $version, $new);
$info = archivePak($version, $tar);
check('existing toolchain is healthy', vibesPakReady() && vibesPakSelftest($installed, $version)[0]);

$steps = [];
$step = function ($label, $pct, $detail) use (&$steps) {
	$steps[] = [$label, $pct, $detail];
};
$cancelled = fn() => false;
$r = vibesPakInstall($info, $step, $cancelled, false);
check('normal install reuses a healthy pak without downloading', $r['success'] &&
	!preg_grep('/^Downloading/', array_column($steps, 0)), json_encode($r));
checkActive('Normal install', $old);

$seen = [];
$reject = function ($ver) use (&$seen, $current) {
	$seen[] = [$ver, file_get_contents("$current/dotnet/dotnet")];
	return ['success' => false, 'error' => 'synthetic smoke build failed'];
};
$r = vibesPakInstall($info, $step, $cancelled, true, $reject);
check('accept callback sees the replacement through current', $seen === [[$version, $new]]);
check('installer reports rejection', !$r['success'] && $r['error'] === 'synthetic smoke build failed', json_encode($r));
checkActive('Rollback after rejection', $old);

$seen = [];
file_put_contents("$tar.sha256", str_repeat('0', 64));
$r = vibesPakInstall($info, $step, $cancelled, true, $reject);
check('force rejects a bad checksum', !$r['success'] && str_contains($r['error'], 'checksum mismatch'), json_encode($r));
checkActive('Checksum failure', $old);

$manifest = file_get_contents("$source/manifest.json");
file_put_contents("$source/manifest.json", json_encode(['version' => '1.0.1'] + json_decode($manifest, true)));
$r = vibesPakInstall(archivePak($version, $tar), $step, $cancelled, true, $reject);
check('force rejects a mismatched manifest version', !$r['success'] && str_contains($r['error'], 'manifest.json version'), json_encode($r));
checkActive('Manifest failure', $old);

file_put_contents("$source/manifest.json", $manifest);
$selftest = file_get_contents("$source/selftest.sh");
file_put_contents("$source/selftest.sh", "echo broken-fixture >&2\nexit 1\n");
$r = vibesPakInstall(archivePak($version, $tar), $step, $cancelled, true, $reject);
check('force reports the failing self-test', !$r['success'] && str_contains($r['error'], 'broken-fixture'), json_encode($r));
checkActive('Self-test failure', $old);
check('invalid downloads never reach the accept callback', $seen === []);

file_put_contents("$source/selftest.sh", $selftest);
$info = archivePak($version, $tar);
$steps = [];
$r = vibesPakInstall($info, $step, $cancelled, true);
check('forced install succeeds', $r['success'], json_encode($r));
$size = vibesHumanBytes($info['sizeBytes']);
check('force reports the actual download from start to completion',
	$steps[0] === ["Downloading Build Pak ($size)", 0, ''] &&
	$steps[1] === ["Downloading Build Pak ($size)", 100, "$size of $size"], json_encode($steps));
check('force verifies, unpacks, checks and activates the pak in order',
	array_slice(array_column($steps, 0), 2) === ['Verifying the download', 'Unpacking', 'Checking the toolchain', 'Activating the Build Pak'],
	json_encode($steps));
checkActive('Forced install', $new);

vibesTestDone();
