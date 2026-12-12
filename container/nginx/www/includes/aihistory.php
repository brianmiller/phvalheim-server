<?php
/** Ask Hugin history. Call aiHistoryInit() before sending any SSE frames. */
const AI_HISTORY_COOKIE = 'phv_hugin_history';
const AI_HISTORY_BYTES = 10 * 1024 * 1024;

/**
 * The index is the commit point. Its first half is in last-append order, its
 * second sorted by chat ID for bounded lookups. Each fixed-width row contains
 * ID, update time in microseconds, file origin, first and end byte offsets, JSON bytes.
 * Offsets are logical, so older-page cursors survive log compaction.
 */
final class AiHistory {
    private const ROW = 56;
    private const PAGE_BYTES = 262144;
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private $index;
    private int $count;

    private function __construct(private string $dir) {}

    public static function init(): self {
        $root = defined('AI_HISTORY_ROOT') ? AI_HISTORY_ROOT : '/opt/stateful/ai/history';
        self::privateDirectory($root);
        $cookie = $_COOKIE[AI_HISTORY_COOKIE] ?? null;
        if (is_string($cookie) && preg_match('/^[a-f0-9]{64}$/D', $cookie)) {
            $dir = $root . '/' . hash('sha256', $cookie);
            if (is_dir($dir)) {
                self::privateDirectory($dir);
                return new self($dir);
            }
        }
        if (headers_sent()) throw new RuntimeException('Cannot set Hugin history cookie after output.');
        $cookie = bin2hex(random_bytes(32));
        $dir = $root . '/' . hash('sha256', $cookie);
        self::privateDirectory($dir);
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
               || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        if (!setcookie(AI_HISTORY_COOKIE, $cookie, [
            'expires' => time() + 365 * 86400, 'path' => '/', 'secure' => $secure,
            'httponly' => true, 'samesite' => 'Strict',
        ])) throw new RuntimeException('Cannot set Hugin history cookie.');
        $_COOKIE[AI_HISTORY_COOKIE] = $cookie;
        return new self($dir);
    }

    private static function privateDirectory(string $dir): void {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))
            || ((@fileperms($dir) & 0777) !== 0700 && !@chmod($dir, 0700))) {
            throw new RuntimeException('Cannot secure Hugin history directory.');
        }
    }

    private function open(string $name, string $mode) {
        $path = $this->dir . '/' . $name;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Invalid Hugin history file.');
        }
        $mask = umask(0077);
        try {
            $file = @fopen($path, $mode);
        } finally {
            umask($mask);
        }
        if (!$file || ((fstat($file)['mode'] & 0777) !== 0600 && !@chmod($path, 0600))) {
            throw new RuntimeException('Cannot open Hugin history file.');
        }
        return $file;
    }

    private function locked(int $mode, callable $fn) {
        $lock = $this->open('lock', 'c+b');
        try {
            if (!flock($lock, $mode)) throw new RuntimeException('Cannot lock Hugin history.');
            $this->index = $this->open('index', 'c+b');
            $size = fstat($this->index)['size'] ?? -1;
            if ($size % (2 * self::ROW)) throw new RuntimeException('Invalid Hugin history index.');
            $this->count = intdiv($size, 2 * self::ROW);
            return $fn();
        } finally {
            if (is_resource($this->index)) fclose($this->index);
            fclose($lock);
        }
    }

    private static function read($file, int $offset, int $length): string {
        if ($offset < 0 || $length < 1 || fseek($file, $offset) !== 0
            || strlen($data = fread($file, $length)) !== $length) {
            throw new RuntimeException('Cannot read Hugin history.');
        }
        return $data;
    }

    private function row(int $i): array {
        return self::unpackRow(self::read($this->index, $i * self::ROW, self::ROW));
    }

    private static function packRow(array $r): string {
        return pack('H32J5', $r['id'], $r['updated'], $r['base'], $r['first'], $r['end'], $r['bytes']);
    }

    private static function unpackRow(string $data): array {
        $r = unpack('H32id/Jupdated/Jbase/Jfirst/Jend/Jbytes', $data);
        if ($r['base'] < 0 || $r['base'] > $r['first'] || $r['first'] >= $r['end'] || $r['updated'] <= 0
            || $r['bytes'] <= 0 || $r['bytes'] > AI_HISTORY_BYTES) {
            throw new RuntimeException('Invalid Hugin history entry.');
        }
        return $r;
    }

    private function lowerBound(string $key, string|int $value): int {
        $lo = $key === 'id' ? $this->count : 0;
        $hi = $lo + $this->count;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            $field = $this->row($mid)[$key];
            if ($key === 'id' ? strcmp($field, $value) < 0 : $field < $value) $lo = $mid + 1;
            else $hi = $mid;
        }
        return $lo;
    }

    private function find(string $id): array {
        if (preg_match('/^[a-f0-9]{32}$/D', $id)) {
            $i = $this->lowerBound('id', $id);
            if ($i < 2 * $this->count && ($r = $this->row($i))['id'] === $id) return $r;
        }
        throw new InvalidArgumentException('Unknown Hugin chat.');
    }

    private static function name(array $r): string {
        return $r['id'] . '-' . $r['base'] . '.log';
    }

    private static function header($file, int $offset): array {
        $head = unpack('Nlength/ntitle', self::read($file, $offset, 6));
        $head['bytes'] = $head['length'] - 10 - $head['title'];
        if ($head['title'] < 1 || $head['title'] > 320 || $head['bytes'] < 1 || $head['bytes'] > AI_HISTORY_BYTES) {
            throw new RuntimeException('Invalid Hugin history record.');
        }
        return $head;
    }

    public static function chats(?int $before = null, int $limit = 25): array {
        return self::init()->listChats($before, $limit);
    }

    private function listChats(?int $before, int $limit): array {
        return $this->locked(LOCK_SH, function () use ($before, $limit) {
            $latest = $this->count ? $this->row($this->count - 1)['id'] : null;
            $i = $before === null ? $this->count : $this->lowerBound('updated', $before);
            $chats = [];
            while ($i > 0 && count($chats) < max(1, min(50, $limit))) {
                $r = $this->row(--$i);
                $file = $this->open(self::name($r), 'rb');
                $offset = $r['first'] - $r['base'];
                $head = self::header($file, $offset);
                $title = self::read($file, $offset + 6, $head['title']);
                fclose($file);
                $chats[] = ['id' => $r['id'], 'title' => $title, 'updated' => intdiv($r['updated'], 1000000)];
            }
            return ['active' => $latest, 'chats' => $chats, 'next' => $i ? $r['updated'] : null];
        });
    }

    public static function page(?string $id = null, ?int $before = null, int $limit = 20): array {
        return self::init()->readPage($id, $before, $limit);
    }

    private function readPage(?string $id, ?int $before, int $limit): array {
        return $this->locked(LOCK_SH, function () use ($id, $before, $limit) {
            if ($id === null && !$this->count) return ['id' => null, 'messages' => [], 'next' => null];
            $r = $id === null ? $this->row($this->count - 1) : $this->find($id);
            $file = $this->open(self::name($r), 'rb');
            $pos = $before ?? $r['end'];
            if ($pos < 0 || $pos > $r['end']) throw new InvalidArgumentException('Invalid history cursor.');
            $pairs = [];
            $bytes = 0;
            while ($pos > $r['first'] && count($pairs) < max(1, min(50, $limit))) {
                if ($pos - $r['first'] < 4) throw new InvalidArgumentException('Invalid history cursor.');
                $length = unpack('N', self::read($file, $pos - $r['base'] - 4, 4))[1];
                if ($length < 11 || $length > $pos - $r['first']) {
                    throw new InvalidArgumentException('Invalid history cursor.');
                }
                if ($bytes && $bytes + $length > self::PAGE_BYTES) break;
                $pos -= $length;
                $offset = $pos - $r['base'];
                $head = self::header($file, $offset);
                if ($head['length'] !== $length) throw new InvalidArgumentException('Invalid history cursor.');
                $json = self::read($file, $offset + 6 + $head['title'], $head['bytes']);
                $pair = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
                if (!is_string($pair['user'] ?? null) || !is_string($pair['assistant'] ?? null)) {
                    throw new RuntimeException('Invalid Hugin history pair.');
                }
                $pairs[] = $pair;
                $bytes += $length;
            }
            $messages = [];
            foreach (array_reverse($pairs) as $pair) {
                foreach (['user', 'assistant'] as $role) $messages[] = ['role' => $role, 'content' => $pair[$role]];
            }
            return ['id' => $r['id'], 'messages' => $messages, 'next' => $pos > $r['first'] ? $pos : null];
        });
    }

    private static function write($file, string $data, bool $sync = true): void {
        if (@fwrite($file, $data) !== strlen($data) || ($sync && !@fsync($file))) {
            throw new RuntimeException('Cannot write Hugin history.');
        }
    }

    private function commit(array $rows): void {
        $file = $this->open('index.tmp', 'wb');
        try {
            self::write($file, implode('', $rows), false);
            sort($rows, SORT_STRING);
            self::write($file, implode('', $rows));
            if (!fclose($file) || !@rename($this->dir . '/index.tmp', $this->dir . '/index')) {
                throw new RuntimeException('Cannot commit Hugin history.');
            }
        } catch (Throwable $e) {
            if (is_resource($file)) fclose($file);
            @unlink($this->dir . '/index.tmp');
            throw $e;
        }
    }

    /** Supply only the final two plain texts. A null ID starts a new chat on success. */
    public static function append(?string $id, string $user, string $assistant): string {
        return self::init()->appendTurn($id, $user, $assistant);
    }

    private function appendTurn(?string $id, string $user, string $assistant): string {
        if (trim($user) === '' || trim($assistant) === '') throw new InvalidArgumentException('Incomplete Hugin turn.');
        if (strlen($user) + strlen($assistant) > AI_HISTORY_BYTES) throw new LengthException('Hugin turn exceeds history capacity.');
        $json = json_encode(['user' => $user, 'assistant' => $assistant], self::JSON);
        $bytes = strlen($json);
        if ($bytes > AI_HISTORY_BYTES) throw new LengthException('Hugin turn exceeds history capacity.');
        preg_match('/^.{1,80}/us', trim($user), $match);
        $title = $match[0];

        // Framing permits forward eviction, backward paging and short title reads.
        // Only the UTF-8 JSON payload counts against the retention budget.
        $length = 10 + strlen($title) + $bytes;
        $record = pack('Nn', $length, strlen($title)) . $title . $json . pack('N', $length);
        unset($json);
        return $this->locked(LOCK_EX, function () use ($id, $record, $bytes) {
            $r = $id === null
                ? ['id' => bin2hex(random_bytes(16)), 'base' => 0, 'first' => 0, 'end' => 0, 'bytes' => 0]
                : $this->find($id);
            $rows = $this->count ? str_split(self::read($this->index, 0, $this->count * self::ROW), self::ROW) : [];
            $total = $bytes;
            $last = 0;
            foreach ($rows as $i => $row) {
                $old = self::unpackRow($row);
                $last = $old['updated'];
                $total += $old['bytes'];
                if ($old['id'] === $r['id']) unset($rows[$i]);
            }
            $remove = [];
            foreach ($rows as $i => $row) {
                if ($total <= AI_HISTORY_BYTES) break;
                $old = self::unpackRow($row);
                $total -= $old['bytes'];
                $remove[] = self::name($old);
                unset($rows[$i]);
            }

            $name = self::name($r);
            $file = $this->open($name, $id === null ? 'x+b' : 'r+b');
            $end = $r['end'] - $r['base'];
            $staged = $id === null ? $name : null;
            try {
                // Ignore and replace any uncommitted tail left by a killed worker.
                $size = fstat($file)['size'] ?? -1;
                if ($size < $end || ($size > $end && !@ftruncate($file, $end)) || fseek($file, $end) !== 0) {
                    throw new RuntimeException('Invalid Hugin history length.');
                }
                self::write($file, $record);
                $r['end'] += strlen($record);
                $r['bytes'] += $bytes;
                $r['updated'] = max($last + 1, (int)(microtime(true) * 1000000));

                while ($r['bytes'] > AI_HISTORY_BYTES) {
                    $offset = $r['first'] - $r['base'];
                    $head = self::header($file, $offset);
                    if ($offset + $head['length'] > $end) {
                        throw new RuntimeException('Invalid Hugin history record.');
                    }
                    $r['first'] += $head['length'];
                    $r['bytes'] -= $head['bytes'];
                }
                // Reclaim discarded prefixes in batches instead of copying 10 MiB per turn.
                if ($r['first'] - $r['base'] >= 1024 * 1024) {
                    $offset = $r['first'] - $r['base'];
                    $r['base'] = $r['first'];
                    $staged = self::name($r);
                    $compact = $this->open($staged, 'wb');
                    $length = $r['end'] - $r['first'];
                    if (@stream_copy_to_stream($file, $compact, $length, $offset) !== $length
                        || !@fsync($compact) || !fclose($compact)) {
                        throw new RuntimeException('Cannot compact Hugin history.');
                    }
                    $remove[] = $name;
                }
                $rows[] = self::packRow($r);
                $this->commit($rows);
            } catch (Throwable $e) {
                if ($staged !== null) @unlink($this->dir . '/' . $staged);
                if ($id !== null && $size >= $end) @ftruncate($file, $end);
                throw $e;
            } finally {
                fclose($file);
            }
            foreach ($remove as $obsolete) @unlink($this->dir . '/' . $obsolete);
            return $r['id'];
        });
    }
}

function aiHistoryInit(): void {
    AiHistory::init();
}
