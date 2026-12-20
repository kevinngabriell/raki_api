<?php

require_once(__DIR__ . '/../connection/db.php');
require_once __DIR__ . '/../transaction/lib.php';
require_once(__DIR__ . '/../vendor/autoload.php');
require_once(__DIR__ . '/../general.php');
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/../log.php');
require_once(__DIR__ . '/notification.php');
require_once(__DIR__ . '/email.php');
require_once(__DIR__ . '/cron_lib.php');

// Recaps sales created by users with the "Outlet" role, once a day at 18:00 WIB.
// Outlet-created transactions no longer trigger a notification per-transaction
// (see transaction/index.php) — this cron sends the daily total instead.

// --- Determine execution context ---
$isCli  = php_sapi_name() === 'cli';
$isHttp = !$isCli
    && isset($_SERVER['SCRIPT_FILENAME'])
    && basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__);

if (!$isCli && !$isHttp) {
    return;
}

date_default_timezone_set('Asia/Jakarta');
$now  = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$hour = (int) $now->format('G'); // 0-23

// --- HTTP-only guards ---
if ($isHttp) {
    header('Content-Type: application/json');

    requireCronSecret(); // CLI by default; HTTP only with CRON_HTTP_ENABLED=1 and the X-Cron-Secret header (A1-033)

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        jsonResponse(405, 'Method not allowed. Use GET.');
    }

    $isDebug = APP_ENV !== 'production' && isset($_GET['debug']) && $_GET['debug'] == '1';

    if (!$isDebug && $hour !== 18) {
        jsonResponse(403, 'Outlet daily recap can only be sent at 18:00 WIB.');
    }
}

// --- CLI: log start ---
if ($isCli) {
    echo "[" . $now->format('Y-m-d H:i:s') . "] Outlet daily recap cron started\n";
}

// --- Main logic ---
$conn   = DB::conn();
$appId  = ACCOUNT_RAKI_APP_ID;
$schema = DB_SCHEMA;
$today  = $now->format('Y-m-d');
// Same non-cup menu IDs excluded from cup counts as transaction/index.php.
$excludedMenuIds = BUSINESS_NON_CUP_MENU_IDS;

$targets = [];

if ($isHttp && isset($_GET['company_id']) && trim($_GET['company_id']) !== '') {
    $companyId = trim($_GET['company_id']);

    $stmt = $conn->prepare("SELECT company_id, company_name, pic_contact FROM {$coreSchema}.app_company WHERE company_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database error: unable to prepare company query.');
    }
    $stmt->bind_param('s', $companyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || empty($row['pic_contact'])) {
        jsonResponse(404, 'PIC WhatsApp number not found for this company_id.');
    }

    $targets[] = [
        'company_id'   => $row['company_id'],
        'company_name' => $row['company_name'] ?? '',
        'pic_contact'  => $row['pic_contact'],
    ];

} else {
    $stmt = $conn->prepare("SELECT company_id, company_name, pic_contact FROM {$coreSchema}.app_company WHERE app_id = ?");
    if (!$stmt) {
        $msg = 'Database error: unable to prepare company list query.';
        if ($isCli) {
            echo "[" . $now->format('Y-m-d H:i:s') . "] ERROR: {$msg}\n";
        } else {
            jsonResponse(500, $msg);
        }
        exit;
    }
    $stmt->bind_param('s', $appId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        if (!empty($row['pic_contact'])) {
            $targets[] = [
                'company_id'   => $row['company_id'],
                'company_name' => $row['company_name'] ?? '',
                'pic_contact'  => $row['pic_contact'],
            ];
        }
    }
    $stmt->close();

    if (empty($targets)) {
        $msg = 'No companies with PIC contact found for this app_id.';
        if ($isCli) {
            echo "[" . $now->format('Y-m-d H:i:s') . "] WARNING: {$msg}\n";
        } else {
            jsonResponse(404, $msg);
        }
        exit;
    }
}

if ($isCli) {
    echo "[" . $now->format('Y-m-d H:i:s') . "] Found " . count($targets) . " target(s)\n";
}

$results    = [];
$anySuccess = false;

foreach ($targets as $target) {
    $companyId   = $target['company_id'];
    $companyName = $target['company_name'];
    $picContact  = $target['pic_contact'];

    if ($isCli) {
        echo "[" . $now->format('Y-m-d H:i:s') . "] Processing company: {$companyName} ({$companyId})\n";
    }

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
    if (!$stmtTotals) {
        $errMsg = 'Database error: unable to prepare outlet totals query.';
        if ($isCli) {
            echo "[" . $now->format('Y-m-d H:i:s') . "] ERROR [{$companyId}]: {$errMsg}\n";
        }
        logApiError($conn, [
            'error_level'     => 'error',
            'http_status'     => 500,
            'endpoint'        => '/notification/outlet_daily_recap.php',
            'method'          => '',
            'error_message'   => $errMsg,
            'user_identifier' => null,
            'company_id'      => $companyId,
        ]);
        $results[] = ['company_id' => $companyId, 'success' => false, 'error' => $errMsg];
        continue;
    }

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
        if ($isCli) {
            echo "[" . $now->format('Y-m-d H:i:s') . "] SKIP [{$companyId}]: No Outlet transactions today\n";
        }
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
    $claimed = ($isDebug ?? false) || cronClaim($conn, $schema, 'outlet_daily_recap', (string)$companyId, $today);
    if (!$claimed) {
        if ($isCli) {
            echo "[" . $now->format('Y-m-d H:i:s') . "] SKIP [{$companyId}]: already sent today\n";
        }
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
    } elseif (!($isDebug ?? false)) {
        cronRelease($conn, $schema, 'outlet_daily_recap', (string)$companyId, $today);
    }

    if ($isCli) {
        $statusLabel = $success ? 'OK' : 'FAILED';
        echo "[" . $now->format('Y-m-d H:i:s') . "] Recap send [{$companyId}]: {$statusLabel}\n";
    }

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

// --- Final output ---
if ($isCli) {
    echo "[" . $now->format('Y-m-d H:i:s') . "] Done. Overall success: " . ($anySuccess ? 'YES' : 'NO') . "\n";
} else {
    $statusCode    = $anySuccess ? 200 : 500;
    $statusMessage = $anySuccess
        ? 'Outlet daily recap processed. Check per-company results.'
        : 'Failed to send outlet daily recap for all companies.';

    jsonResponse($statusCode, $statusMessage, ['date' => $today, 'results' => $results]);
}

exit;
