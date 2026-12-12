<?php
// #168. PHV_HISTORY_ROOT selects the source checkout only, never the history data.
$source = (getenv('PHV_HISTORY_ROOT') ?: dirname(__DIR__)) . '/container/nginx/www/includes/aihistory.php';
if (!is_file($source)) {
    fwrite(STDERR, "Missing Hugin history implementation: $source\n");
    exit(1);
}
define('AI_HISTORY_ROOT', sys_get_temp_dir() . '/phv-hugin-history-' . bin2hex(random_bytes(12)));
require $source;

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function rejected(callable $operation, string $message): void {
    try {
        $operation();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException($message);
}

function pairBytes(string $user, string $assistant): int {
    return strlen(json_encode(compact('user', 'assistant'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}

function sizedPair(string $question, int $bytes): array {
    $padding = $bytes - pairBytes($question, '');
    $answer = str_repeat('ø', intdiv($padding, 2)) . str_repeat('!', $padding % 2);
    check(pairBytes($question, $answer) === $bytes, 'Wrong fixture size');
    return [$question, $answer];
}

function messages(array ...$pairs): array {
    $messages = [];
    foreach ($pairs as [$question, $answer]) {
        $messages[] = ['role' => 'user', 'content' => $question];
        $messages[] = ['role' => 'assistant', 'content' => $answer];
    }
    return $messages;
}

function reopen(string $source, string $cookie): array {
    $code = <<<'PHP'
        define('AI_HISTORY_ROOT', $argv[1]);
        require $argv[2];
        $_COOKIE[AI_HISTORY_COOKIE] = $argv[3];
        echo json_encode(AiHistory::page(), JSON_THROW_ON_ERROR);
        PHP;
    $process = proc_open([PHP_BINARY, '-r', $code, AI_HISTORY_ROOT, $source, $cookie], [1 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Cannot start fresh PHP process');
    $page = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0, 'Reopening history failed');
    return json_decode($page, true, 8, JSON_THROW_ON_ERROR);
}

if (!mkdir(AI_HISTORY_ROOT, 0700)) throw new RuntimeException('Cannot create temporary history directory.');
try {
    $_COOKIE = [];
    check(AiHistory::page() === ['id' => null, 'messages' => [], 'next' => null], 'First visit must be empty');
    $browserA = $_COOKIE[AI_HISTORY_COOKIE];
    $first = ['Where is Hugin?', 'Valheim'];
    $second = ['Next?', "Go /north\nthen \"east\"."];
    $third = ['And then?', 'Ålesund 🐦'];
    $old = ['Other chat', 'Other reply'];
    $active = AiHistory::append(null, ...$first);
    $oldest = AiHistory::append(null, ...$old);
    AiHistory::append($oldest, ...$second);
    check(AiHistory::append($active, ...$second) === $active, 'Append must keep the chat ID');
    AiHistory::append($active, ...$third);

    $latest = AiHistory::chats(null, 1);
    check($latest['active'] === $active && array_column($latest['chats'], 'id') === [$active]
        && is_int($latest['next']), 'Appending to an earlier chat must move it to the top');
    $older = AiHistory::chats($latest['next'], 1);
    check(array_column($older['chats'], 'id') === [$oldest] && $older['next'] === null
        && $older['active'] === $active, 'Older chat cursor skipped or repeated a chat');

    $page = AiHistory::page(null, null, 2);
    check($page['id'] === $active && $page['messages'] === messages($second, $third)
        && is_int($page['next']), 'Latest two pairs must be in chronological order');
    $earlier = AiHistory::page($active, $page['next'], 2);
    check($earlier['messages'] === messages($first) && $earlier['next'] === null, 'Older page must end at first pair');
    check(reopen($source, $browserA) === ['id' => $active, 'messages' => messages($first, $second, $third), 'next' => null],
        'Fresh PHP process must recover the latest chat from disk');

    foreach (['../invalid', str_repeat('0', 32)] as $id) {
        rejected(fn() => AiHistory::page($id), 'Read accepted malformed or unknown chat');
        rejected(fn() => AiHistory::append($id, ...$first), 'Append accepted malformed or unknown chat');
    }
    foreach ([-1, PHP_INT_MAX, $page['next'] - 1] as $cursor) {
        rejected(fn() => AiHistory::page($active, $cursor), 'Read accepted invalid cursor');
    }

    $_COOKIE = [AI_HISTORY_COOKIE => 'malformed'];
    check(AiHistory::chats()['chats'] === [], 'Second browser inherited chats');
    $browserB = $_COOKIE[AI_HISTORY_COOKIE];
    check($browserB !== $browserA && preg_match('/^[a-f0-9]{64}$/D', $browserB), 'Malformed cookie was not replaced');
    rejected(fn() => AiHistory::page($active), 'Second browser read first browser chat');
    rejected(fn() => AiHistory::append($active, ...$old), 'Second browser wrote first browser chat');

    // One byte over 10 MiB must drop just the first pair, even across log compaction.
    $mib = 1024 * 1024;
    $one = sizedPair('One', $mib);
    $single = AiHistory::append(null, ...$one);
    $two = sizedPair('Two', 3 * $mib);
    $three = sizedPair('Three', 3 * $mib);
    $four = sizedPair('Four', 3 * $mib + 1);
    AiHistory::append($single, ...$two);
    AiHistory::append($single, ...$three);
    $cursor = AiHistory::page($single, null, 1)['next'];
    check(is_int($cursor), 'Missing older page before rollover');
    $start = AiHistory::page($single, $cursor, 1)['next'];
    check(is_int($start) && AiHistory::page($single, $start)['messages'] === messages($one),
        'First pair missing before rollover');
    AiHistory::append($single, ...$four);
    $page = AiHistory::page($single, null, 1);
    check($page['messages'] === messages($four) && is_int($page['next']), 'Latest pair lost during rollover');
    $page = AiHistory::page($single, $page['next'], 1);
    check($page['messages'] === messages($three) && $page['next'] === $cursor, 'Rollover broke paging');
    $page = AiHistory::page($single, $cursor, 1);
    check($page['messages'] === messages($two) && $page['next'] === null, 'One-byte overflow must evict exactly one pair');
    unset($one, $two, $three, $four, $page);

    // Charge only serialized UTF-8 pairs, including JSON escaping, across all chats.
    $_COOKIE[AI_HISTORY_COOKIE] = $browserA;
    rejected(fn() => AiHistory::page($single), 'First browser read second browser chat');
    $used = pairBytes(...$first) + 2 * pairBytes(...$second) + pairBytes(...$third) + pairBytes(...$old);
    $bulk = sizedPair('Fill to exactly 10 MiB', 10 * $mib - $used);
    $newest = AiHistory::append(null, ...$bulk);
    check(array_column(AiHistory::chats()['chats'], 'id') === [$newest, $active, $oldest], 'Early eviction at 10 MiB');
    check(AiHistory::page($oldest)['messages'] === messages($old, $second), 'Oldest chat trimmed at capacity');
    check(AiHistory::page()['messages'] === messages($bulk), 'Large UTF-8 pair did not round trip');
    AiHistory::append($newest, ...$first);
    check(array_column(AiHistory::chats()['chats'], 'id') === [$newest, $active], 'Must evict only least recently updated chat');
    rejected(fn() => AiHistory::page($oldest), 'Evicted chat still readable');
    check(AiHistory::page($active)['messages'] === messages($first, $second, $third), 'Eviction damaged another chat');
    $last = AiHistory::page(null, null, 1);
    check($last['messages'] === messages($first) && is_int($last['next'])
        && AiHistory::page($newest, $last['next'])['messages'] === messages($bulk), 'Eviction trimmed the latest chat');
    $_COOKIE[AI_HISTORY_COOKIE] = $browserB;
    check(AiHistory::chats()['active'] === $single, 'First browser eviction affected second browser');

    $files = new RecursiveDirectoryIterator(AI_HISTORY_ROOT, FilesystemIterator::SKIP_DOTS);
    $count = 0;
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::SELF_FIRST) as $file) {
        foreach ([$browserA, $browserB] as $cookie) {
            check(!str_contains($file->getFilename(), $cookie), 'Raw browser cookie in history path');
        }
        if ($file->isFile()) $count++;
    }
    check($count > 0, 'No files in the temporary history root');
} finally {
    $files = new RecursiveDirectoryIterator(AI_HISTORY_ROOT, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir(AI_HISTORY_ROOT);
}
echo "Hugin history checks passed\n";
