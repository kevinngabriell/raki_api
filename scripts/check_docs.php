<?php
// php scripts/check_docs.php [--strict]
// Lists the endpoint scripts (*.php outside the internal folders) that docs/API_DOCUMENTATION.md never mentions (A3-040).
// Informational by default (exit 0); with --strict it exits 1 when something is undocumented, so CI can enforce it once the backlog is cleared.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
$docs = (string)file_get_contents($root . '/docs/API_DOCUMENTATION.md');
$skip = '#^(core|connection|scripts|deploy|vendor|migrations|docs|storage|maintenance|\.github)/|/tests?/|^(config|general|log|router)\.php$|account_rules\.php$#';

$missing = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = ltrim(str_replace($root, '', $f->getPathname()), '/');
    if (!str_ends_with($rel, '.php') || preg_match($skip, $rel) || !str_contains($rel, '/')) {
        continue;
    }
    // Library files next to the endpoints (lib.php, engine.php, ...) are not endpoints: they have no request handling.
    $src = (string)file_get_contents($f->getPathname());
    if (!str_contains($src, 'requireAuth(') && !str_contains($src, 'REQUEST_METHOD')) {
        continue;
    }
    if (!str_contains($docs, $rel)) {
        $missing[] = $rel;
    }
}
sort($missing);
echo count($missing) . " endpoint file(s) not mentioned in docs/API_DOCUMENTATION.md\n";
foreach ($missing as $m) {
    echo "  - $m\n";
}
exit(in_array('--strict', $argv, true) && $missing ? 1 : 0);
