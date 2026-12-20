<?php
// A3-018: cache for the heavy read-only reports (dashboard/statistic.php, finance/report.php).
//
// Why it is safe to cache:
//  - the key holds who asks (username, role, company) and every query parameter, so one user never gets another's figures;
//  - it is only used after the endpoint's own permission checks;
//  - every successful write request (POST/PUT/PATCH/DELETE) anywhere in the API bumps a global epoch that is part of the key, so a sale, a void,
//    an expense or a payout shows up in the next read. The TTL only covers writes the API does not see (cron, SQL by hand).
// Only 200 answers are stored. Files live in storage/cache (or the system temp dir when that is not writable). RESPONSE_CACHE=0 turns it off.

const RESPONSE_CACHE_TTL_TODAY = 60;   // a range that includes today (or later)
const RESPONSE_CACHE_TTL_PAST = 900;   // a range that ended before today

final class ResponseCache
{
    private static ?string $dir = null;
    private static ?array $pending = null; // [file, ttl] of the request being computed
    private static bool $allowCli = false;  // tests only: scripts and cron never use the cache

    public static function enabled(): bool
    {
        $v = $_ENV['RESPONSE_CACHE'] ?? getenv('RESPONSE_CACHE'); // "0" is a real value here, so no `?:`
        return $v === false || $v === null || (string)$v !== '0';
    }

    /** Seconds a report for $endDate (Y-m-d) may be reused: short while today's figures still move, longer for a finished range. */
    public static function ttlForRange(string $endDate, ?string $today = null): int
    {
        $today ??= substr(getCurrentDateTimeJakarta(), 0, 10);
        return $endDate < $today ? RESPONSE_CACHE_TTL_PAST : RESPONSE_CACHE_TTL_TODAY;
    }

    /**
     * Call after authentication and permission checks. On a hit the cached answer is sent and the script ends. On a miss the next
     * successful jsonResponse(200, ...) of this request is stored. $actor is the decoded token.
     */
    public static function begin(string $name, $actor, int $ttl, ?array $query = null): void
    {
        self::$pending = null;
        // No identity, no cache: a key without a user would be shared by everyone.
        if (!is_object($actor) || (string)($actor->username ?? '') === '') {
            return;
        }
        if (!self::enabled() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' && !self::$allowCli || (PHP_SAPI === 'cli' && !self::$allowCli) || $ttl <= 0) {
            return;
        }
        $dir = self::dir();
        if ($dir === null) {
            return;
        }
        $query ??= $_GET;
        ksort($query);
        $key = sha1(implode('|', [
            self::epoch(), $name,
            (string)($actor->username ?? ''), (string)($actor->role ?? ''), (string)($actor->company_id ?? ''),
            http_build_query($query),
        ]));
        $file = $dir . '/' . $key . '.json';

        if (is_file($file) && filemtime($file) >= time() - $ttl) {
            $cached = json_decode((string)@file_get_contents($file), true);
            if (is_array($cached) && array_key_exists('data', $cached)) {
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    header('X-Cache: HIT');
                }
                jsonResponse(200, (string)($cached['message'] ?? ''), $cached['data']);
            }
        }
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('X-Cache: MISS');
        }
        self::$pending = [$file, $ttl];
    }

    /** Called by jsonResponse() for every success answer; stores it only when begin() left a miss pending. */
    public static function store(int $code, $message, $data): void
    {
        if (self::$pending === null || $code !== 200) {
            return;
        }
        [$file] = self::$pending;
        self::$pending = null;
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode(['message' => (string)$message, 'data' => $data]), LOCK_EX) !== false) {
            @rename($tmp, $file); // atomic: a reader never sees half a file
        } else {
            @unlink($tmp);
        }
        if (random_int(1, 50) === 1) {
            self::sweep();
        }
    }

    /** Called once per request at shutdown with the final status: a successful write invalidates every cached report. */
    public static function noteRequest(string $method, int $httpCode): void
    {
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && $httpCode >= 200 && $httpCode < 300) {
            self::bump();
        }
    }

    public static function bump(): void
    {
        $dir = self::dir();
        if ($dir === null) {
            return;
        }
        $tmp = $dir . '/epoch.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, sprintf('%.6f-%s', microtime(true), bin2hex(random_bytes(4)))) !== false) {
            @rename($tmp, $dir . '/epoch');
        }
    }

    private static function epoch(): string
    {
        $dir = self::dir();
        $v = $dir !== null ? @file_get_contents($dir . '/epoch') : false;
        if ($v === false || $v === '') {
            self::bump();
            $v = $dir !== null ? (string)@file_get_contents($dir . '/epoch') : '0';
        }
        return $v;
    }

    /** Deletes files older than the longest TTL plus a margin. */
    public static function sweep(): void
    {
        $dir = self::dir();
        if ($dir === null) {
            return;
        }
        $limit = time() - 2 * RESPONSE_CACHE_TTL_PAST;
        foreach (glob($dir . '/*.{json,tmp}', GLOB_BRACE) ?: [] as $f) {
            if (@filemtime($f) < $limit) {
                @unlink($f);
            }
        }
    }

    public static function dir(): ?string
    {
        if (self::$dir !== null) {
            return self::$dir ?: null;
        }
        foreach ([dirname(__DIR__) . '/storage/cache', sys_get_temp_dir() . '/raki-cache'] as $candidate) {
            if (is_dir($candidate) || @mkdir($candidate, 0775, true)) {
                if (is_writable($candidate)) {
                    return self::$dir = $candidate;
                }
            }
        }
        self::$dir = '';
        return null;
    }

    /** For tests: use another directory and forget any pending miss. */
    public static function useDir(string $dir): void
    {
        @mkdir($dir, 0775, true);
        self::$dir = $dir;
        self::$pending = null;
        self::$allowCli = true;
    }
}
