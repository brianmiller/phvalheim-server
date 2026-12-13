<?php
# Issue #176: php dev_tools/test-vibes-ide.php
# Load the API in library mode without the container bootstrap, database or runner.
define('VIBES_API_LIBRARY', true);
$api = file_get_contents(__DIR__ . '/../container/nginx/www/admin/vibesAPI.php');
$api = substr($api, strpos($api, 'class VibesHttpError'));
$api = preg_replace('/^function (vibesProjectRaw|vibesRunnerLoad)\b/m', 'function unused_$1', $api);
eval($api);

function check($name, $ok) {
	if (!$ok) throw new RuntimeException("FAIL: $name");
	echo "  PASS  $name\n";
}

function expectError($name, $status, $action) {
	try {
		$action();
	} catch (VibesHttpError $e) {
		if ($e->status !== $status) throw new RuntimeException("FAIL: $name expected $status, got $e->status", 0, $e);
		echo "  PASS  $name rejected ($status)\n";
		return;
	}
	throw new RuntimeException("FAIL: $name was accepted");
}

function vibesProjectRaw($pdo, $id) {
	return ['id' => $id, 'slug' => 'fixture'];
}
function vibesJobOpen($pdo, $id) { return null; }
function vibesRunnerLoad() {}
function vibesUtf8Ok($s) { return preg_match('//u', $s) === 1; }
function vibesSafeProjectPath($slug, $rel) {
	global $path;
	return $slug === 'fixture' && $rel === 'sample.txt' ? $path : null;
}
function vibesGitCommit($slug, $message) {
	global $commits, $path;
	$commits[] = file_get_contents($path);
	return [true, 'abc1234'];
}

function vibesStrlen($s) { return iconv_strlen($s, 'UTF-8'); }
function vibesSettingsGet($pdo) { return []; }
function vibesSetting($doc, $path, $default) { return $default; }

const VIBES_MODEL_S_DEFAULT = 900;
const VIBES_TURN_S_DEFAULT = 3600;
const AI_HTTP_TIMEOUT = 120;
require __DIR__ . '/../container/nginx/www/includes/ailimits.php';

function forgeProvider($pdo, $project) {
	return [['model' => 'fixture', 'runtime_limits' => ['response_tokens' => 512]], null];
}
function aiChat($provider, $messages, $system, $tools = [], $onDelta = null, $maxTokens = 4096) {
	global $calls, $reply;
	$calls[] = compact('provider', 'messages', 'system', 'tools', 'maxTokens');
	return $reply;
}

$fixture = tmpfile();
$path = stream_get_meta_data($fixture)['uri'];
$commits = [];
$in = ['id' => 1, 'path' => 'sample.txt'];
$empty = vibesAct_file(null, $in);
check('empty file has a usable revision', $empty['content'] === '' && $empty['revision'] === hash('sha256', ''));
$disk = "disk-only-before\ndisk-only-after\n";
$saved = vibesAct_saveFile(null, $in + ['revision' => $empty['revision'], 'content' => $disk]);
$opened = vibesAct_file(null, $in);
check('save returns the revision of the bytes on disk', $opened['content'] === $disk &&
	$saved['revision'] === hash('sha256', $disk) && $opened['revision'] === $saved['revision']);
check('explicit save commits once', $commits === [$disk] && $saved['commit']['ok']);

# Backdate the fixture so even rewriting identical bytes is observable.
$stamp = time() - 60;
touch($path, $stamp);
foreach (['stale save' => $empty['revision'], 'empty revision' => '', 'null revision' => null] as $case => $revision) {
	expectError($case, 409, fn() => vibesAct_saveFile(null, $in + ['revision' => $revision, 'content' => 'stale']));
	clearstatcache(true, $path);
	check("$case preserves bytes, mtime and commits", file_get_contents($path) === $disk &&
		filemtime($path) === $stamp && $commits === [$disk]);
}
expectError('oversize save', 413, fn() => vibesAct_saveFile(null,
	$in + ['revision' => $opened['revision'], 'content' => str_repeat('x', 2 * 1024 * 1024 + 1)]));
$cleared = vibesAct_saveFile(null, $in + ['revision' => $opened['revision'], 'content' => '']);
check('saving empty content truncates the file and commits it', file_get_contents($path) === '' &&
	$cleared['revision'] === $empty['revision'] && $commits === [$disk, '']);

check('IDE assistance requires POST', (vibesActions()['ideAssist'] ?? null) === 'POST');
file_put_contents($path, $disk);
touch($path, $stamp);
$assist = $in + ['source' => "  unsaved selection\n", 'startLine' => 17,
                 'instruction' => 'Clarify this line', 'diagnostics' => 'Unknown word'];
$calls = [];
$complete = ['success' => true, 'content' => "  revised line\r\n", 'tool_calls' => []];
foreach (['explain', 'edit', 'fix', 'refactor'] as $mode) {
	$reply = $complete;
	if ($mode === 'explain') $reply['content'] = 'This line is indented.';
	if ($mode === 'fix') $reply['content'] = "```text\n" . $complete['content'] . "\n```";
	$before = count($calls);
	$result = vibesAct_ideAssist(null, ['mode' => $mode] + $assist);
	$key = $mode === 'explain' ? 'text' : 'replacement';
	$expected = $mode === 'explain' ? $reply['content'] : $complete['content'];
	check("$mode returns only $key with whitespace intact", $result === [$key => $expected]);
	check("$mode makes one tool-free request", count($calls) === $before + 1 && $calls[$before]['tools'] === []);
	$request = $calls[$before];
	check("$mode uses the provider response limit", $request['maxTokens'] === 512);
	$messages = $request['messages'];
	$context = json_decode($messages[0]['content'], true, 512, JSON_THROW_ON_ERROR);
	check("$mode sends the selected buffer and diagnostic context", count($messages) === 1 &&
		$messages[0]['role'] === 'user' && $context['source'] === $assist['source'] &&
		$context['startLine'] === $assist['startLine'] && $context['path'] === $in['path'] &&
		$context['language'] === $opened['lang'] &&
		$context['instruction'] === $assist['instruction'] && $context['diagnostics'] === $assist['diagnostics'] &&
		!str_contains(json_encode($request, JSON_THROW_ON_ERROR), 'disk-only'));
	check("$mode leaves disk and Git untouched", file_get_contents($path) === $disk && $commits === [$disk, '']);
}

$edit = ['mode' => 'edit'] + $assist;
foreach ([
	'provider failure' => ['success' => false],
	'empty reply' => ['content' => ''],
	'blank reply' => ['content' => " \t\n"],
	'tool call alongside text' => ['tool_calls' => [['id' => '1', 'name' => 'fixture', 'arguments' => []]]],
	'binary reply' => ['content' => "x\0y"],
	'truncation flag' => ['truncated' => true],
	'incomplete finish reason' => ['finish_reason' => 'length'],
	'incomplete stop reason' => ['stop_reason' => 'max_tokens'],
	'exhausted response budget' => ['usage' => ['completion_tokens' => 512]],
	'exhausted output budget' => ['usage' => ['output_tokens' => 512]],
	'exhausted candidate budget' => ['usage' => ['candidatesTokenCount' => 512]],
	'open fence' => ['content' => "```text\npartial"],
	'empty fence' => ['content' => "```\n \n```"],
] as $name => $change) {
	$reply = $change + $complete;
	$before = count($calls);
	expectError($name, 502, fn() => vibesAct_ideAssist(null, $edit));
	check("$name stops after one request", count($calls) === $before + 1 && $calls[$before]['tools'] === []);
}
clearstatcache(true, $path);
check('assistance preserves bytes, mtime and commits', file_get_contents($path) === $disk &&
	filemtime($path) === $stamp && $commits === [$disk, '']);

$reply = $complete;
$before = count($calls);
foreach ([
	['unknown mode', 'mode', 'run', 400],
	['oversize selection', 'source', str_repeat('é', 16384) . 'x', 413],
	['oversize diagnostics', 'diagnostics', str_repeat('x', 4001), 413],
	['oversize instruction', 'instruction', str_repeat('x', 2001), 400],
	['invalid start line', 'startLine', 0, 400],
	['binary selection', 'source', "a\0b", 400],
] as [$name, $field, $value, $status]) {
	expectError($name, $status, fn() => vibesAct_ideAssist(null, [$field => $value] + $edit));
}
check('invalid inputs never reach the provider or write', count($calls) === $before && file_get_contents($path) === $disk);

$binary = "a\0b";
file_put_contents($path, $binary);
$file = vibesAct_file(null, $in);
check('binary file hides content', $file['binary'] && $file['content'] === null);
expectError('binary file', 400, fn() => vibesAct_ideAssist(null, $edit));
check('binary file unchanged', file_get_contents($path) === $binary);

$preview = str_repeat('x', 512 * 1024);
$large = $preview . 'tail';
file_put_contents($path, $large);
$file = vibesAct_file(null, $in);
check('truncated preview carries the full file revision', $file['truncated'] && $file['content'] === $preview &&
	$file['revision'] === hash('sha256', $large));
expectError('truncated file', 413, fn() => vibesAct_ideAssist(null, $edit));
check('ineligible files never reach the provider or change disk or Git', count($calls) === $before &&
	file_get_contents($path) === $large && $commits === [$disk, '']);

$changed = $preview . 'TAIL';
file_put_contents($path, $changed);
expectError('same-size change beyond preview', 409, fn() => vibesAct_saveFile(null,
	$in + ['revision' => $file['revision'], 'content' => 'stale']));
check('conflict preserves unseen changes', file_get_contents($path) === $changed && $commits === [$disk, '']);
