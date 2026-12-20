<?php
// Retention for movira_core.log_request (A1-021). CLI only. Deletes rows older than N days in small batches so the table is never locked
// for long. Schedule daily, e.g.:  30 3 * * * /usr/bin/php8.3 /home/ubuntu/apps/raki_api/scripts/prune_log_request.php 60
//   php scripts/prune_log_request.php [days=60] [batch=5000]
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';

$days  = max(7, (int)($argv[1] ?? 60));
$batch = max(100, min(20000, (int)($argv[2] ?? 5000)));
$conn  = DB::conn();
$core  = MOVIRA_CORE_SCHEMA;
$total = 0;
do {
    $stmt = $conn->prepare("DELETE FROM {$core}.log_request WHERE `timestamp` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT ?");
    $stmt->bind_param('ii', $days, $batch);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    $total += $n;
    if ($n === $batch) { usleep(200000); }
} while ($n === $batch);
echo date('c') . " log_request: deleted $total rows older than $days days\n";
