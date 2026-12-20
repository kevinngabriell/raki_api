<?php
// Runs ONE migration file with the app's own DB credentials (.env), so no password has to be typed or sourced by hand. CLI only.
//   php scripts/migrate.php <raki|core> migrations/014_auth_throttle.sql [--dry-run]
// "raki" = DB_SCHEMA, "core" = MOVIRA_CORE_SCHEMA (see the table in migrations/README.md for which file goes where).
// Statements run in order and stop at the first error. DDL is not transactional in MySQL, so a failed file may be half applied:
// every migration here is written to be re-runnable (IF NOT EXISTS) or additive, check the file header before re-running.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';

$target = $argv[1] ?? '';
$file   = $argv[2] ?? '';
$dry    = in_array('--dry-run', $argv, true);
$schema = ['raki' => DB_SCHEMA, 'core' => MOVIRA_CORE_SCHEMA][$target] ?? null;
if ($schema === null || $file === '' || !is_file($file)) {
    fwrite(STDERR, "usage: php scripts/migrate.php <raki|core> <file.sql> [--dry-run]\n");
    exit(2);
}

$sql = (string)file_get_contents($file);
if ($dry) {
    echo "[dry-run] would run " . basename($file) . " on schema $schema (" . strlen($sql) . " bytes)\n";
    exit(0);
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = DB::conn();
$conn->select_db($schema);
$conn->multi_query($sql);
do {
    if ($res = $conn->store_result()) { $res->free(); }
} while ($conn->more_results() && $conn->next_result());
echo date('c') . ' applied ' . basename($file) . " on $schema\n";
