<?php
// Sends the queued WhatsApp messages (core/WaOutbox.php) and retries the ones that failed. CLI only, safe to overlap.
//   php scripts/wa_outbox.php               send what is due (about 50 s of work at most, then exit)
//   php scripts/wa_outbox.php --purge       also delete sent rows older than 30 days and failed ones older than 90
// Crontab, every minute:
//   * * * * * /usr/bin/flock -n $HOME/raki-wa-outbox.lock /usr/bin/php8.3 <APP_DIR>/scripts/wa_outbox.php >> $HOME/logs/raki-wa-outbox.log 2>&1
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../log.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../core/WaOutbox.php';

$conn = DB::conn();
$deadline = time() + 50;
$total = ['sent' => 0, 'retry' => 0, 'failed' => 0];
do {
    $r = waOutboxDrain($conn, DB_SCHEMA, 20);
    foreach ($r as $k => $v) {
        $total[$k] += $v;
    }
} while (array_sum($r) > 0 && time() < $deadline);

$purged = in_array('--purge', $argv, true) ? waOutboxPurge($conn, DB_SCHEMA) : 0;
echo date('c') . " wa_outbox sent={$total['sent']} retry={$total['retry']} failed={$total['failed']} purged={$purged}\n";
