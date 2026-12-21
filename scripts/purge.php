<?php
// Pembersihan jejak audit dan log Raki sesuai masa simpan 90 hari (menggantikan prune_log_request.php). Hanya CLI, aman diulang.
//   php scripts/purge.php               hapus
//   php scripts/purge.php --dry-run     hanya hitung
//   php scripts/purge.php --days=60     masa simpan (bawaan 90, minimal 7)
// Crontab harian:  15 3 * * * /usr/bin/flock -n $HOME/raki-purge.lock /usr/bin/php8.3 <APP_DIR>/scripts/purge.php >> $HOME/logs/raki-purge.log 2>&1
//
// Yang dibersihkan (semua dibatasi ke app_id Raki, karena tabel di movira_core dipakai bersama app Movira lain):
//  1. movira_core.app_audit_log  (jejak audit, migrasi 020)
//  2. movira_core.log_request    (log request teknis)
//  3. raki.audit_log             (jejak audit lama, migrasi 016; dilewati kalau tabelnya sudah di-DROP)
//  4. raki.session_revoked       (sesi yang sudah logout, migrasi 027; selalu disimpan 31 hari, lebih lama dari umur sesi)
// TIDAK disentuh: transaction_audit (snapshot transaksi yang dihapus/diubah = pembukuan), pos_sync_rejected, dan data usaha.
// Baris log_request tanpa app_id (request tanpa login, mis. login gagal) tidak bisa dipastikan milik Raki dan dibiarkan.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../account/account_rules.php';
require_once __DIR__ . '/retention.php';

$dryRun = false;
$days = RETENTION_LOG_DAYS;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
    } elseif (str_starts_with($arg, '--days=')) {
        $parsed = retentionParseDays(substr($arg, 7));
        if ($parsed === null) {
            fwrite(STDERR, "--days harus bilangan bulat minimal " . RETENTION_MIN_DAYS . "\n");
            exit(2);
        }
        $days = $parsed;
    } else {
        fwrite(STDERR, "Pakai: php scripts/purge.php [--dry-run] [--days=N]\n");
        exit(2);
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = DB::conn();
$cutoff = retentionCutoff(new DateTimeImmutable('now'), $days);
$appId = ACCOUNT_RAKI_APP_ID;
$core = MOVIRA_CORE_SCHEMA;
$raki = DB_SCHEMA;

/** Hapus bertahap (5000 baris per putaran) supaya tabel besar tidak terkunci lama. Dry run hanya menghitung. */
function purgeRows(mysqli $conn, string $label, string $from, string $where, array $params, string $types, bool $dryRun): int {
    if ($dryRun) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM $from WHERE $where");
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $n = (int)$stmt->get_result()->fetch_row()[0];
        $stmt->close();
        echo date('c') . " [dry-run] $label: $n baris akan dihapus\n";
        return $n;
    }
    $total = 0;
    $stmt = $conn->prepare("DELETE FROM $from WHERE $where LIMIT 5000");
    $stmt->bind_param($types, ...$params);
    do {
        $stmt->execute();
        $total += $stmt->affected_rows;
        if ($stmt->affected_rows === 5000) {
            usleep(200000);
        }
    } while ($stmt->affected_rows === 5000);
    $stmt->close();
    echo date('c') . " $label: $total baris dihapus\n";
    return $total;
}

$targets = [
    ["app_audit_log lebih tua dari $cutoff", "{$core}.app_audit_log", 'app_id = ? AND created_at < ?'],
    ["log_request lebih tua dari $cutoff", "{$core}.log_request", 'app_id = ? AND `timestamp` < ?'],
    ["raki.audit_log (lama) lebih tua dari $cutoff", "{$raki}.audit_log", "? <> '' AND created_at < ?"],
];

// Not tied to --days: a row must outlive the session it blocks (30 days, AUTH_SESSION_MAX_AGE).
$sessionCutoff = retentionCutoff(new DateTimeImmutable('now'), 31);

$failed = false;
foreach ($targets as [$label, $table, $where]) {
    try {
        purgeRows($conn, $label, $table, $where, [$appId, $cutoff], 'ss', $dryRun);
    } catch (Throwable $e) {
        // A missing legacy/new table must not stop the other targets; any other error makes the run exit non-zero.
        $missing = $e instanceof mysqli_sql_exception && (int)$e->getCode() === 1146;
        fwrite(STDERR, date('c') . " $label: " . ($missing ? 'tabel tidak ada, dilewati' : 'gagal: ' . $e->getMessage()) . "\n");
        $failed = $failed || !$missing;
    }
}
try {
    purgeRows($conn, "session_revoked lebih tua dari $sessionCutoff", "{$raki}.session_revoked", 'revoked_at < ?', [$sessionCutoff], 's', $dryRun);
} catch (Throwable $e) {
    $missing = $e instanceof mysqli_sql_exception && (int)$e->getCode() === 1146;
    fwrite(STDERR, date('c') . ' session_revoked: ' . ($missing ? 'tabel tidak ada, dilewati' : 'gagal: ' . $e->getMessage()) . "\n");
    $failed = $failed || !$missing;
}
exit($failed ? 1 : 0);
