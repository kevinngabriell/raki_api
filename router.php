<?php
// Router for `php -S` (the dev/prod deploy runs the built-in server with -t at the repo root, which
// would otherwise serve non-PHP files as-is).
//
// Allowlist, not blocklist (A1-001): only existing endpoint scripts (*.php) outside the internal folders are served.
// The path is normalised the same way `php -S` normalises it before looking up the file ("//.env" -> "/.env"),
// so a leading "//" can no longer slip past the checks. parse_url() is NOT used on purpose: it reads "//.env" as a host.

if (!function_exists('routerDeny')) {
    function routerDeny(): bool {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Not found';
        return true;
    }
}

$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
$qPos = strpos($uri, '?');
$raw  = $qPos === false ? $uri : substr($uri, 0, $qPos);
$path = rawurldecode($raw);

if (str_contains($path, "\0") || str_contains($path, '\\')) {
    return routerDeny();
}

$path = '/' . ltrim((string)preg_replace('#/+#', '/', $path), '/');   // //.env -> /.env

// No traversal and no dot-segments at all (dotfiles, ".git", ".env", "..").
foreach (explode('/', $path) as $segment) {
    if ($segment !== '' && $segment[0] === '.') {
        return routerDeny();
    }
}

// Only PHP endpoint scripts. Everything else (md, sql, json, log, lock, yml, sh, images ...) is refused.
if (!preg_match('#^/[A-Za-z0-9_\-/]+\.php$#', $path)) {
    return routerDeny();
}

// Internal code and data folders: never reachable over HTTP, even though they contain .php files.
$internalDir = '#^/(core|connection|scripts|deploy|vendor|migrations|docs|storage|maintenance)(/|$)#';
$testsDir    = '#(^|/)tests?(/|$)#';
$internalTop = '#^/(config|general|log|router)\.php$#';
if (preg_match($internalDir, $path) || preg_match($testsDir, $path) || preg_match($internalTop, $path)) {
    return routerDeny();
}

if (!is_file(__DIR__ . $path)) {
    return routerDeny();
}

return false; // let the built-in server run the endpoint as usual
