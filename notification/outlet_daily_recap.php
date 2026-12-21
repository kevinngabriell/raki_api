<?php

require_once(__DIR__ . '/../connection/db.php');
require_once __DIR__ . '/../transaction/lib.php';
require_once(__DIR__ . '/../vendor/autoload.php');
require_once(__DIR__ . '/../general.php');
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/../log.php');
require_once(__DIR__ . '/notification.php');
require_once(__DIR__ . '/email.php');
require_once __DIR__ . '/../core/Cron.php';

// Recaps sales created by users with the "Outlet" role, once a day at 18:00 WIB.
// Outlet-created transactions no longer trigger a notification per-transaction
// (see transaction/index.php) — this cron sends the daily total instead.

$mode = cronRunMode(__FILE__);
if ($mode === null) {
    return;
}

date_default_timezone_set('Asia/Jakarta');
$now     = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$isDebug = cronDebugRequested();

cronHttpGuard();
if ($mode === 'http' && !$isDebug && (int)$now->format('G') !== 18) {
    jsonResponse(403, 'Outlet daily recap can only be sent at 18:00 WIB.');
}

cronLog($now, 'Outlet daily recap cron started');
$conn    = DB::conn();
$schema  = DB_SCHEMA;
$today   = $now->format('Y-m-d');
// Same non-cup menu IDs excluded from cup counts as transaction/index.php.
$excludedMenuIds = BUSINESS_NON_CUP_MENU_IDS;
$targets = cronCompanyTargets($conn, $now);

$results    = [];
$anySuccess = false;

foreach ($targets as $target) {
    $companyId   = $target['company_id'];
    $companyName = $target['company_name'];
    $picContact  = $target['pic_contact'];

    cronLog($now, "Processing company: {$companyName} ({$companyId})");

    // Totals for today, restricted to transactions created by Outlet-role users.
    $sqlTotals = "
        SELECT COUNT(*) AS trx_count, SUM(t.total_amount) AS total_amount
        FROM {$schema}.transaction t
        JOIN {$coreSchema}.app_user u ON u.username = t.created_by
        JOIN {$coreSchema}.app_role r ON r.app_role_id = u.app_role_id
        WHERE t.company_id = ?
          AND t.status = 'completed'
          AND r.role_name = 'Outlet'
          AND t.transaction_date = ?
    ";

    $stmtTotals = $conn->prepare($sqlTotals);

    $stmtTotals->bind_param('ss', $companyId, $today);
    $stmtTotals->execute();
    $totalsRow  = $stmtTotals->get_result()->fetch_assoc();
    $stmtTotals->close();

    $trxCount    = (int) ($totalsRow['trx_count'] ?? 0);
    $totalAmount = (int) ($totalsRow['total_amount'] ?? 0);

    // Refunds made today on sales of Outlet users reduce the total (A2-029).
    $stmtRf = $conn->prepare("SELECT COALESCE(SUM(r.amount), 0) FROM {$schema}.transaction_refund r JOIN {$schema}.transaction t ON t.transaction_id = r.transaction_id
        JOIN {$coreSchema}.app_user u ON u.username = t.created_by JOIN {$coreSchema}.app_role ro ON ro.app_role_id = u.app_role_id
        WHERE r.company_id = ? AND r.refund_date = ? AND ro.role_name = 'Outlet'");
    $stmtRf->bind_param('ss', $companyId, $today);
    $stmtRf->execute();
    $totalAmount -= (int)$stmtRf->get_result()->fetch_row()[0];
    $stmtRf->close();

    // Skip sending if Outlet had no transactions today
    if ($trxCount === 0) {
        cronLog($now, "SKIP [{$companyId}]: No Outlet transactions today");
        $results[] = ['company_id' => $companyId, 'skipped' => true, 'reason' => 'No Outlet transactions today'];
        continue;
    }

    // Cup count, excluding non-cup menu items.
    $excludedPlaceholders = implode(',', array_fill(0, count($excludedMenuIds), '?'));
    $sqlCups = "
        SELECT SUM(" . trxNetQty('td') . ") AS total_cups
        FROM {$schema}.transaction_detail td
        JOIN {$schema}.transaction t ON t.transaction_id = td.transaction_id
        JOIN {$coreSchema}.app_user u ON u.username = t.created_by
        JOIN {$coreSchema}.app_role r ON r.app_role_id = u.app_role_id
        WHERE t.company_id = ?
          AND t.status = 'completed'
          AND r.role_name = 'Outlet'
          AND t.transaction_date = ?
          AND td.menu_id NOT IN ({$excludedPlaceholders})
    ";

    $stmtCups = $conn->prepare($sqlCups);
    $totalCups = 0;
    if ($stmtCups) {
        $cupTypes = 'ss' . str_repeat('s', count($excludedMenuIds));
        $cupParams = array_merge([$companyId, $today], $excludedMenuIds);
        $stmtCups->bind_param($cupTypes, ...$cupParams);
        $stmtCups->execute();
        $cupsRow = $stmtCups->get_result()->fetch_assoc();
        $stmtCups->close();
        $totalCups = (int) ($cupsRow['total_cups'] ?? 0);
    }

    $lines   = [];
    $lines[] = "Halo! 👋";
    $lines[] = "";
    $lines[] = "Berikut adalah rekap penjualan *Raki Coffee* hari ini oleh *Outlet*"
        . (!empty($companyName) ? " *" . waText($companyName) . "*" : "") . ":";
    $lines[] = "";
    $lines[] = "*Total Transaksi:* {$trxCount} transaksi";
    $lines[] = "*Total Penjualan:* " . formatRupiah($totalAmount);
    $lines[] = "*Jumlah Cup:* {$totalCups} cup";
    $lines[] = "";
    $lines[] = "Detail lengkap dapat dilihat melalui *Dashboard Raki*.";
    $lines[] = "Terima kasih dan semangat selalu! ☕😊";

    $text     = implode("\n", $lines);

    // Once per outlet per day (A3-025); ?debug=1 outside production skips the claim.
    $claimed = $isDebug || cronClaim($conn, $schema, 'outlet_daily_recap', (string)$companyId, $today);
    if (!$claimed) {
        cronLog($now, "SKIP [{$companyId}]: already sent today");
        $results[] = ['company_id' => $companyId, 'skipped' => true, 'reason' => 'Already sent today'];
        continue;
    }

    $waResult = sendWhatsAppText(waChatId($picContact), $text);
    $success  = $waResult['success'] ?? false;

    if (!$success) {
        error_log('Gagal kirim WhatsApp rekap outlet: ' . ($waResult['raw'] ?? ''));

        // Fallback: send email to business owner
        $sqlOwnerEmail = "SELECT u.email FROM {$coreSchema}.app_user u JOIN {$coreSchema}.app_role r ON r.app_role_id = u.app_role_id WHERE u.company_id = ? AND r.role_name = 'Owner' AND u.email IS NOT NULL AND u.email != '' LIMIT 1";
        $stmtOwnerEmail = $conn->prepare($sqlOwnerEmail);
        if ($stmtOwnerEmail) {
            $stmtOwnerEmail->bind_param('s', $companyId);
            if ($stmtOwnerEmail->execute()) {
                $ownerEmailRow = $stmtOwnerEmail->get_result()->fetch_assoc();
                if ($ownerEmailRow) {
                    $emailSubject = 'Rekap Penjualan Outlet Raki Coffee - ' . $now->format('d M Y');
                    $emailBody    = "<p>Halo!</p>"
                        . "<p>Berikut adalah rekap penjualan <strong>Raki Coffee</strong> hari ini oleh <strong>Outlet</strong>"
                        . (!empty($companyName) ? " <strong>" . htmlText($companyName) . "</strong>" : "") . ":</p>"
                        . "<p><strong>Total Transaksi:</strong> {$trxCount} transaksi</p>"
                        . "<p><strong>Total Penjualan:</strong> " . formatRupiah($totalAmount) . "</p>"
                        . "<p><strong>Jumlah Cup:</strong> {$totalCups} cup</p>"
                        . "<p>Detail lengkap dapat dilihat melalui <strong>Dashboard Raki</strong>.</p>"
                        . "<p>Terima kasih dan semangat selalu!</p>";
                    $emailFallback = sendEmail($ownerEmailRow['email'], $emailSubject, $emailBody);
                    if ($emailFallback['success']) {
                        $success = true;
                    } else {
                        error_log('Gagal kirim email fallback rekap outlet: ' . ($emailFallback['error'] ?? ''));
                    }
                }
            }
            $stmtOwnerEmail->close();
        }
    }

    if ($success) {
        $anySuccess = true;
    } elseif (!$isDebug) {
        cronRelease($conn, $schema, 'outlet_daily_recap', (string)$companyId, $today);
    }

    cronLog($now, "Recap send [{$companyId}]: " . ($success ? 'OK' : 'FAILED'));

    $results[] = [
        'company_id'   => $companyId,
        'company_name' => $companyName,
        'pic_contact'  => $picContact,
        'trx_count'    => $trxCount,
        'total_amount' => $totalAmount,
        'total_cups'   => $totalCups,
        'success'      => $success,
        'whatsapp'     => $waResult,
    ];
}

cronFinish($now, $anySuccess, 'Outlet daily recap processed. Check per-company results.', 'Failed to send outlet daily recap for all companies.', ['date' => $today, 'results' => $results]);
