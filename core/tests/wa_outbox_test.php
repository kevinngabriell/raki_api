<?php
// Tests core/WaOutbox.php against the DEV database. Run: php core/tests/wa_outbox_test.php
// Uses a TEMPORARY wa_outbox table built from migrations/023_wa_outbox.sql, visible only to this connection: nothing is created or kept in the
// database, and no WhatsApp message is sent (a fake sender is passed in).
chdir(__DIR__ . '/../..');
foreach (['DB_SCHEMA' => 'raki_dev', 'MOVIRA_CORE_SCHEMA' => 'movira_core_dev', 'APP_ENV' => 'development', 'WAHA_BASE_URL' => ''] as $k => $v) {
    putenv("$k=$v"); $_ENV[$k] = $v; $_SERVER[$k] = $v;
}
require_once 'connection/db.php';
require_once 'vendor/autoload.php';
require_once 'general.php';
require_once 'config.php';
require_once 'core/WaOutbox.php';
if (DB_SCHEMA !== 'raki_dev') { fwrite(STDERR, "REFUSED: not raki_dev\n"); exit(2); }

set_exception_handler(function (Throwable $e) { fwrite(STDERR, 'ERROR: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n"); exit(1); });
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = DB::conn();
$schema = DB_SCHEMA;
$ddl = file_get_contents('migrations/023_wa_outbox.sql');
$ddl = preg_replace('/^--.*$/m', '', $ddl);
$ddl = str_replace('CREATE TABLE IF NOT EXISTS `wa_outbox`', 'CREATE TEMPORARY TABLE `' . $schema . '`.`wa_outbox`', $ddl);
$conn->query($ddl);

$fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok ? '' : "  $x") . "\n"; if (!$ok) $fail++; }
function row(int $id): array { global $conn, $schema; return $conn->query("SELECT * FROM {$schema}.wa_outbox WHERE outbox_id = $id")->fetch_assoc(); }
function lastId(): int { global $conn, $schema; return (int)$conn->query("SELECT MAX(outbox_id) m FROM {$schema}.wa_outbox")->fetch_assoc()['m']; }
$sent = [];
$ok = function ($chat, $text) use (&$sent) { $sent[] = [$chat, $text]; return ['success' => true]; };
$bad = fn($chat, $text) => ['success' => false, 'error' => 'WAHA down'];

check('enqueue returns true', waOutboxEnqueue($conn, $schema, '628111@c.us', 'halo', 'test', 'co1', 'k1'));
check('same dedupe key is not queued twice (still true)', waOutboxEnqueue($conn, $schema, '628111@c.us', 'halo lagi', 'test', 'co1', 'k1')
    && (int)$conn->query("SELECT COUNT(*) n FROM {$schema}.wa_outbox")->fetch_assoc()['n'] === 1);
check('enqueue without the table returns false (caller sends the old way)', waOutboxEnqueue($conn, 'raki_dev_no_such_schema', 'x', 'y', 'test') === false);

$id1 = lastId();
$r = waOutboxDrain($conn, $schema, 20, $ok);
check('drain sends it', $r === ['sent' => 1, 'retry' => 0, 'failed' => 0] && $sent === [['628111@c.us', 'halo']], json_encode($r));
check('row is sent with a time and one attempt', row($id1)['status'] === 'sent' && row($id1)['sent_at'] !== null && (int)row($id1)['attempts'] === 1);
check('a sent row is not sent again', waOutboxDrain($conn, $schema, 20, $ok) === ['sent' => 0, 'retry' => 0, 'failed' => 0] && count($sent) === 1);

waOutboxEnqueue($conn, $schema, '628222@c.us', 'gagal dulu', 'test');
$id2 = lastId();
$r = waOutboxDrain($conn, $schema, 20, $bad);
$row = row($id2);
check('a failed send is retried later', $r['retry'] === 1 && $row['status'] === 'pending' && (int)$row['attempts'] === 1 && $row['last_error'] === 'WAHA down'
    && strtotime($row['next_attempt_at']) > time() + 30, json_encode($row));
check('not retried before its time', waOutboxDrain($conn, $schema, 20, $ok) === ['sent' => 0, 'retry' => 0, 'failed' => 0]);
$conn->query("UPDATE {$schema}.wa_outbox SET next_attempt_at = NOW() - INTERVAL 1 MINUTE WHERE outbox_id = $id2");
$r = waOutboxDrain($conn, $schema, 20, $ok);
check('sent on the retry', $r['sent'] === 1 && row($id2)['status'] === 'sent' && (int)row($id2)['attempts'] === 2);

waOutboxEnqueue($conn, $schema, '628333@c.us', 'selalu gagal', 'test');
$id3 = lastId();
for ($i = 1; $i <= WA_OUTBOX_MAX_ATTEMPTS; $i++) {
    $conn->query("UPDATE {$schema}.wa_outbox SET next_attempt_at = NOW() - INTERVAL 1 MINUTE WHERE outbox_id = $id3 AND status = 'pending'");
    $r = waOutboxDrain($conn, $schema, 20, $bad);
}
check('gives up after ' . WA_OUTBOX_MAX_ATTEMPTS . ' attempts', $r['failed'] === 1 && row($id3)['status'] === 'failed' && (int)row($id3)['attempts'] === WA_OUTBOX_MAX_ATTEMPTS);

waOutboxEnqueue($conn, $schema, '628444@c.us', 'sender melempar', 'test');
$id4 = lastId();
$r = waOutboxDrain($conn, $schema, 20, function () { throw new RuntimeException('boom'); });
check('a sender that throws is a retry, not a crash', $r['retry'] === 1 && row($id4)['last_error'] === 'boom');

waOutboxEnqueue($conn, $schema, '628555@c.us', 'macet', 'test');
$id5 = lastId();
$conn->query("UPDATE {$schema}.wa_outbox SET status = 'sending', locked_at = NOW() - INTERVAL 30 MINUTE WHERE outbox_id = $id5");
$r = waOutboxDrain($conn, $schema, 20, $ok);
check('a row stuck in sending (crashed worker) is recovered and sent', $r['sent'] === 1 && row($id5)['status'] === 'sent');
$conn->query("UPDATE {$schema}.wa_outbox SET status = 'sending', locked_at = NOW() WHERE outbox_id = $id4");
check('a row another worker is sending right now is left alone', waOutboxDrain($conn, $schema, 20, $ok)['sent'] === 0);

$conn->query("UPDATE {$schema}.wa_outbox SET created_at = NOW() - INTERVAL 40 DAY WHERE outbox_id IN ($id1, $id2)");
$conn->query("UPDATE {$schema}.wa_outbox SET created_at = NOW() - INTERVAL 40 DAY WHERE outbox_id = $id3");
check('purge removes old sent rows, keeps recent failed ones', waOutboxPurge($conn, $schema) === 2 && row($id3)['status'] === 'failed');

echo $fail ? "\nFAILED: $fail check(s)\n" : "\nALL OK\n";
exit($fail ? 1 : 0);
