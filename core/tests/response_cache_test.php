<?php
// Tests core/ResponseCache.php and requireDateRange(). No database. Run: php core/tests/response_cache_test.php
// Each "request" runs in a child process (jsonResponse() ends the script), sharing one temp cache dir and one counter file.
chdir(__DIR__ . '/../..');

if (($argv[1] ?? '') === 'worker') {
    // worker: php response_cache_test.php worker <dir> <mode> <user> <query-json> [<end_date>]
    foreach (['DB_USER' => 'x', 'JWT_SECRET' => str_repeat('a', 40), 'OTP_PEPPER' => 'x', 'MOVIRA_CORE_SCHEMA' => 'movira_core_dev', 'DB_SCHEMA' => 'raki_dev'] as $k => $v) {
        putenv("$k=$v"); $_ENV[$k] = $v;
    }
    define('RAKI_SKIP_ENV_VALIDATION', true);
    require_once 'vendor/autoload.php';
    require_once 'general.php';
    [, , $dir, $mode, $user, $query] = $argv;
    $_SERVER['REQUEST_METHOD'] = $mode === 'post' ? 'POST' : 'GET';
    $_GET = json_decode($query, true) ?: [];
    ResponseCache::useDir($dir);
    if ($mode === 'range') {
        [$s, $e] = requireDateRange($_GET['s'], $_GET['e']);
        jsonResponse(200, 'range ok', ['s' => $s, 'e' => $e]);
    }
    $actor = $user === 'none' ? null : (object)['username' => $user, 'role' => 'Owner', 'company_id' => 'c1'];
    ResponseCache::begin('t', $actor, (int)($argv[6] ?? 60));
    $counter = $dir . '/counter';
    $n = (int)@file_get_contents($counter) + 1;
    file_put_contents($counter, (string)$n);
    if ($mode === 'bad') {
        jsonResponse(422, 'nope');
    }
    jsonResponse(200, 'computed', ['n' => $n]);
}

require_once 'core/ResponseCache.php';
if (!function_exists('getCurrentDateTimeJakarta')) { function getCurrentDateTimeJakarta() { return date('Y-m-d H:i:s'); } } // the real one is in general.php (workers load it); the parent needs no config
$fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok ? '' : "  $x") . "\n"; if (!$ok) $fail++; }
$dir = sys_get_temp_dir() . '/raki-cache-test-' . bin2hex(random_bytes(4));
mkdir($dir);
function req(string $mode, string $user = 'ana', array $q = ['company_id' => 'c1'], int $ttl = 60, array $env = []): array {
    global $dir;
    $cmd = 'env ' . implode(' ', array_map(fn($k, $v) => "$k=" . escapeshellarg($v), array_keys($env), $env)) . ' php ' . escapeshellarg(__FILE__)
        . ' worker ' . escapeshellarg($dir) . ' ' . $mode . ' ' . escapeshellarg($user) . ' ' . escapeshellarg(json_encode($q)) . ' ' . $ttl . ' 2>&1';
    $out = (string)shell_exec($cmd);
    $j = json_decode($out, true);
    return is_array($j) ? $j : ['raw' => $out];
}
$n = fn(array $r) => $r['data']['n'] ?? null;

$a = req('get');
check('first request is computed', $n($a) === 1, json_encode($a));
check('same user and query is served from cache (not recomputed)', $n(req('get')) === 1);
check('another user gets its own answer', $n(req('get', 'budi')) === 2);
check('another query gets its own answer', $n(req('get', 'ana', ['company_id' => 'c2'])) === 3);
check('query order does not matter', $n(req('get', 'ana', ['b' => '1', 'a' => '2'])) === 4 && $n(req('get', 'ana', ['a' => '2', 'b' => '1'])) === 4);

check('no identity: never cached', $n(req('get', 'none')) === 5 && $n(req('get', 'none')) === 6);
check('RESPONSE_CACHE=0: never cached', $n(req('get', 'ana', ['x' => '1'], 60, ['RESPONSE_CACHE' => '0'])) === 7 && $n(req('get', 'ana', ['x' => '1'], 60, ['RESPONSE_CACHE' => '0'])) === 8);
check('an error answer is not stored', ($b = req('bad', 'ana', ['e' => '1'])) && ($b['error']['http_status'] ?? 0) === 422 && $n(req('get', 'ana', ['e' => '1'])) === 10, json_encode($b));
check('a TTL of 0 is never cached', $n(req('get', 'ana', ['t' => '1'], 0)) === 11 && $n(req('get', 'ana', ['t' => '1'], 0)) === 12);

// A successful write anywhere drops every cached report; a failed write or a read does not.
$before = $n(req('get'));
ResponseCache::useDir($dir);
ResponseCache::noteRequest('GET', 200);
ResponseCache::noteRequest('POST', 422);
ResponseCache::noteRequest('POST', 500);
check('reads and failed writes keep the cache', $n(req('get')) === $before);
ResponseCache::noteRequest('POST', 201);
$after = $n(req('get'));
check('a successful POST invalidates it', $after !== null && $after > $before, "before=$before after=$after");
check('...and the new answer is cached again', $n(req('get')) === $after);
ResponseCache::noteRequest('DELETE', 200);
check('DELETE invalidates too', $n(req('get')) > $after);

// Expiry: an old file is not served.
$cur = $n(req('get'));
foreach (glob($dir . '/*.json') as $f) { touch($f, time() - 3600); }
check('an expired entry is recomputed', $n(req('get')) > $cur);

check('ttl: finished range is long, range with today is short',
    ResponseCache::ttlForRange('2026-01-01', '2026-12-20') === RESPONSE_CACHE_TTL_PAST
    && ResponseCache::ttlForRange('2026-12-20', '2026-12-20') === RESPONSE_CACHE_TTL_TODAY
    && ResponseCache::ttlForRange('2027-01-05', '2026-12-20') === RESPONSE_CACHE_TTL_TODAY);

// requireDateRange: at most 365 days between start and end.
$range = fn($s, $e) => req('range', 'ana', ['s' => $s, 'e' => $e]);
check('range of 365 days is accepted', ($range('2026-01-01', '2027-01-01')['data']['e'] ?? '') === '2027-01-01');
check('range of 366 days is refused (422)', ($range('2026-01-01', '2027-01-02')['error']['http_status'] ?? 0) === 422);
check('a bad date is refused', ($range('2026-13-01', '2026-12-01')['error']['http_status'] ?? 0) === 422);
check('end before start is refused', ($range('2026-12-02', '2026-12-01')['error']['http_status'] ?? 0) === 422);

array_map('unlink', glob($dir . '/*'));
@rmdir($dir);
echo $fail ? "\nFAILED: $fail check(s)\n" : "\nALL OK\n";
exit($fail ? 1 : 0);
