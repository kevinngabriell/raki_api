<?php
// Tests for router.php (A1-001). No network: the router is included once per case with a faked REQUEST_URI.
//   php core/tests/router_test.php
// CLI only.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$failures = 0;
$checks = 0;

function routerCase(string $uri): string {
    $_SERVER['REQUEST_URI'] = $uri;
    ob_start();
    $result = include __DIR__ . '/../../router.php';
    ob_end_clean();
    return $result === false ? 'serve' : 'deny';
}

function check(string $name, string $actual, string $expected): void {
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected: $expected\n  actual:   $actual\n";
    }
}

// Endpoints are served (query strings are ignored).
foreach (['/account/login.php', '/account/login.php?x=1', '//account/login.php', '/media.php?key=raki/a.webp', '/transaction/index.php'] as $uri) {
    check("serve $uri", routerCase($uri), 'serve');
}

// The bypass the review found: a leading "//" must not escape the checks.
foreach (['/.env', '//.env', '///.env', '/%2eenv', '//%2e%65nv', '/.git/config', '//.github/workflows/deploy-api.yml'] as $uri) {
    check("deny $uri", routerCase($uri), 'deny');
}

// Internal folders and library files, even though they are .php.
foreach ([
    '/core/Auth.php', '//core/Auth.php', '/connection/db.php', '/general.php', '//general.php', '/config.php', '/log.php', '/router.php',
    '/vendor/autoload.php', '//vendor/autoload.php', '/migrations/x.php', '//migrations/x.php', '/scripts/x.php',
    '/pos/tests/foo.php', '/account/tests/x.php', '//core/tests/router_test.php', '/deploy/x.php',
] as $uri) {
    check("deny $uri", routerCase($uri), 'deny');
}

// Non-PHP files, listings, traversal, encoded slashes, missing files.
foreach ([
    '/', '/README.md', '/docs/API_DOCUMENTATION.md', '//docs/a.txt', '//storage/logs/php-errors.log', '/composer.json', '/composer.lock',
    '/account/../.env', '/account/login.php/../../.env', '/account/..%2f..%2f.env', '/account/login.php%00.txt', '/account\\login.php',
    '/account/', '/nonexistent.php', '/account/login.php/extra',
] as $uri) {
    check("deny $uri", routerCase($uri), 'deny');
}

echo $failures === 0 ? "OK ($checks checks)\n" : "$failures of $checks FAILED\n";
exit($failures === 0 ? 0 : 1);
