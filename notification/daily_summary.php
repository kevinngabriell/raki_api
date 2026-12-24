<?php

require_once(__DIR__ . '/../connection/db.php');
require_once(__DIR__ . '/../vendor/autoload.php');
require_once(__DIR__ . '/../general.php');
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/../log.php');
require_once(__DIR__ . '/notification.php');
require_once __DIR__ . '/../core/Cron.php';

$mode = cronRunMode(__FILE__);
if ($mode === null) {
    return;
}

date_default_timezone_set('Asia/Jakarta');
$now     = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$isDebug = cronDebugRequested();

cronHttpGuard();
if ($mode === 'http' && !$isDebug && (int)$now->format('G') !== 23) {
    jsonResponse(403, 'Daily summary can only be sent at 23:00 WIB.');
}

cronLog($now, 'Daily summary cron started');
$conn    = DB::conn();
$schema  = DB_SCHEMA;
$today   = $now->format('Y-m-d');
$targets = cronCompanyTargets($conn, $now);

$results    = [];
$anySuccess = false;

foreach ($targets as $target) {
    $companyId   = $target['company_id'];
    $companyName = $target['company_name'];
    $picContact  = $target['pic_contact'];

    cronLog($now, "Processing company: {$companyName} ({$companyId})");

    // Daily summary: per-driver stats for today
    $sqlDaily = "
        SELECT
            t.created_by,
            SUM(t.total_amount)      AS total_amount
        FROM {$schema}.transaction t
        WHERE t.company_id = ?
          AND t.status = 'completed'
          AND t.transaction_date = ?
          AND EXISTS (
              SELECT 1 FROM {$schema}.transaction_detail td
              WHERE td.transaction_id = t.transaction_id
                AND " . businessNonCupSql("td.menu_id") . "
          )
        GROUP BY t.created_by
        ORDER BY t.created_by
    ";

    $stmtDaily = $conn->prepare($sqlDaily);

    $stmtDaily->bind_param('ss', $companyId, $today);
    $stmtDaily->execute();
    $resultDaily = $stmtDaily->get_result();

    $rows           = [];
    $totalAmountAll = 0;

    while ($row = $resultDaily->fetch_assoc()) {
        $rows[]          = $row;
        $totalAmountAll += (int) $row['total_amount'];
    }
    $stmtDaily->close();

    // Refunds made today reduce what the seller of that sale sold (A2-029).
    $stmtRf = $conn->prepare("SELECT t.created_by, SUM(r.amount) AS amt FROM {$schema}.transaction_refund r JOIN {$schema}.transaction t ON t.transaction_id = r.transaction_id
        WHERE r.company_id = ? AND r.refund_date = ? GROUP BY t.created_by");
    $stmtRf->bind_param('ss', $companyId, $today);
    $stmtRf->execute();
    foreach ($stmtRf->get_result() as $rf) {
        foreach ($rows as &$dr) {
            if ($dr['created_by'] === $rf['created_by']) { $dr['total_amount'] = (int)$dr['total_amount'] - (int)$rf['amt']; $totalAmountAll -= (int)$rf['amt']; break; }
        }
        unset($dr);
    }
    $stmtRf->close();

    // Skip sending if no transactions today
    if (empty($rows)) {
        cronLog($now, "SKIP [{$companyId}]: No transactions today");
        $results[] = ['company_id' => $companyId, 'skipped' => true, 'reason' => 'No transactions today'];
        continue;
    }

    $driverCount = count($rows);
    $avgAmount   = $driverCount > 0 ? (int) round($totalAmountAll / $driverCount) : 0;

    $lines   = [];
    $lines[] = "Halo, tim *Raki* 👋";
    $lines[] = "";

    if (!empty($companyName)) {
        $lines[] = "Berikut rekap transaksi harian untuk outlet *" . waText($companyName) . "*.";
        $lines[] = "";
    }

    $lines[] = "Tanggal: *" . $now->format('d M Y') . "*";
    $lines[] = "";
    $lines[] = "Driver aktif hari ini: *{$driverCount} driver*";
    $lines[] = "Rata-rata per driver: *" . formatRupiah($avgAmount) . "*";
    $lines[] = "";
    $lines[] = "Silakan dicek melalui *Dashboard Raki* pada menu *Transaksi*.";
    $lines[] = "";
    $lines[] = "Terima kasih dan semangat selalu! ☕😊";

    $text     = implode("\n", $lines);

    // Once per outlet per day: a retry, an overlapping run or a second call in the 23:00 hour does not message the PIC again (A3-025).
    // ?debug=1 outside production skips the claim so the message can be tested.
    $claimed = $isDebug || cronClaim($conn, $schema, 'daily_summary', (string)$companyId, $today);
    if (!$claimed) {
        cronLog($now, "SKIP [{$companyId}]: already sent today");
        $results[] = ['company_id' => $companyId, 'skipped' => true, 'reason' => 'Already sent today'];
        continue;
    }

    $waResult = sendWhatsAppText(waChatId($picContact), $text);
    $success  = $waResult['success'] ?? false;

    if ($success) {
        $anySuccess = true;
    } elseif (!$isDebug) {
        cronRelease($conn, $schema, 'daily_summary', (string)$companyId, $today);
    }

    cronLog($now, "WA send [{$companyId}]: " . ($success ? 'OK' : 'FAILED'));
    if (!$success) {
        // Keep the reason (WAHA status, curl error, timeout) in the log: without it a failed night cannot be diagnosed.
        $reason = json_encode(array_intersect_key($waResult, array_flip(['error', 'message', 'status', 'http_code', 'curl_error', 'response'])), JSON_UNESCAPED_UNICODE);
        cronLog($now, "WA send [{$companyId}] reason: " . substr((string)$reason, 0, 500));
    }

    $results[] = [
        'company_id'   => $companyId,
        'company_name' => $companyName,
        'pic_contact'  => $picContact,
        'drivers'      => $driverCount,
        'avg_amount'   => $avgAmount,
        'success'      => $success,
        'whatsapp'     => $waResult,
    ];
}

cronFinish($now, $anySuccess, 'Daily summary processed. Check per-company results.', 'Failed to send daily summary for all companies.', ['date' => $today, 'results' => $results]);
