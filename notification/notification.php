<?php

require_once(__DIR__ . '/../connection/db.php');
require_once __DIR__ . '/../transaction/lib.php';
require_once(__DIR__ . '/../vendor/autoload.php');
require_once(__DIR__ . '/../general.php');
require_once(__DIR__ . '/../config.php');
require_once(__DIR__ . '/../log.php');
require_once __DIR__ . '/../core/Cron.php';

/**
 * User-supplied text (outlet, menu, driver names, order notes) made safe to put in a WhatsApp message: control characters go and
 * the formatting characters * _ ~ ` are replaced by look-alikes, so a name cannot bold or strike through the rest of the message (A3-046).
 */
/** "62812…" / "0812…" / "+62 812…" -> "62812…", or null when it isn't a plausible number. */
function waDigits($raw): ?string {
    $d = preg_replace('/\D/', '', (string)$raw);
    if ($d === '') return null;
    if (str_starts_with($d, '0')) $d = '62' . substr($d, 1);
    return preg_match('/^62\d{8,13}$/', $d) ? $d : null;
}

/**
 * The WAHA chatId for a stored contact ("0812…", "+62 812…", "62812…"): digits plus @c.us, the same shape on every path (A3-047).
 * A contact that is not a plausible number (a group id, say) is passed through unchanged rather than dropped.
 */
function waChatId($raw): string {
    $digits = waDigits($raw);
    return $digits !== null ? $digits . '@c.us' : trim((string)$raw);
}

function waText($value): string {
    $s = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', (string)$value) ?? '';
    return strtr($s, ['*' => '∗', '_' => '＿', '~' => '∼', '`' => 'ˋ']);
}

/** User-supplied text made safe for an HTML email body (A3-046). */
function htmlText($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * True when someone in $companyId whose phone number is the PIC number has switched general_notif off (B20).
 * Fails open (sends) on any lookup problem, so a missing table can never silence a recap by accident.
 */
function notificationOptedOut(mysqli $conn, string $coreSchema, string $schema, string $companyId, string $picContact): bool {
    $pic = waDigits($picContact);
    if ($pic === null) {
        return false;
    }
    try {
        $stmt = $conn->prepare("SELECT u.phone_number
                                FROM {$coreSchema}.app_user u
                                JOIN {$schema}.user_notification_settings s ON s.username = u.username
                                WHERE u.company_id = ? AND s.general_notif = 0");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $companyId);
        $stmt->execute();
        $res = $stmt->get_result();
        $stmt->close();
        while ($res && ($row = $res->fetch_assoc())) {
            if (waDigits($row['phone_number'] ?? '') === $pic) {
                return true;
            }
        }
    } catch (Throwable $e) {
        error_log('notificationOptedOut: ' . $e->getMessage());
    }
    return false;
}

function sendWhatsAppText($chatId, $text, $session = WAHA_SESSION) {
    $conn = DB::conn();

    if (!function_exists('curl_init')) {
        return [
            'error'   => true,
            'message' => 'curl_init MISSING',
            'php'     => PHP_VERSION,
            'sapi'    => php_sapi_name(),
        ];
    }

    $url = rtrim(WAHA_BASE_URL, '/') . '/api/sendText';

    $payload = [
        'chatId'  => $chatId,
        'text'    => $text,
        'session' => $session,
    ];

    $ch = curl_init($url);

    $headers = ['Content-Type: application/json'];

    if (!empty(WAHA_API_KEY)) {
        $headers[] = 'X-Api-Key: ' . WAHA_API_KEY;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_CONNECTTIMEOUT => 3, // a WhatsApp gateway that is down must not hold a request for the whole timeout (A3-019)
        CURLOPT_TIMEOUT        => 6,
    ]);

    $responseBody = curl_exec($ch);
    $errno        = curl_errno($ch);
    $error        = curl_error($ch);
    $httpCode     = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($errno) {
        error_log('WAHA CURL error: ' . $error);
        logApiError($conn, [
            'error_level'     => 'error',
            'http_status'     => 500,
            'endpoint'        => '/notification/notification.php',
            'method'          => '',
            'error_message'   => $error,
            'user_identifier' => null,
            'company_id'      => null,
        ]);
        return [
            'success'  => false,
            'httpCode' => $httpCode,
            'error'    => $error,
            'raw'      => $responseBody,
        ];
    }

    $json = json_decode($responseBody, true);

    return [
        'success'  => $httpCode >= 200 && $httpCode < 300,
        'httpCode' => $httpCode,
        'data'     => $json,
        'raw'      => $responseBody,
    ];
}

function formatRupiah($angka) {
    return 'Rp ' . number_format((int)$angka, 0, ',', '.');
}

// --- Weekly recap cron -----------------------------------------------------------------------------
// Only when this file itself is run: the files that include() it for sendWhatsAppText() must not trigger the recap.
$mode = cronRunMode(__FILE__);
if ($mode === null) {
    return;
}

date_default_timezone_set('Asia/Jakarta');
$now     = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$isDebug = cronDebugRequested(); // ?debug=1 skips the Saturday-21:00 window; only outside production (A3-001)

cronHttpGuard(); // A3-001: this endpoint used to be open to the internet
if ($mode === 'http' && !$isDebug && !((int)$now->format('N') === 6 && (int)$now->format('G') === 21)) {
    jsonResponse(403, 'WhatsApp recap can only be sent on Saturday at 21:00 WIB.');
}

cronLog($now, 'Cron started');
$conn    = DB::conn();
$targets = cronCompanyTargets($conn, $now);

$results    = [];
$anySuccess = false;
$schema     = DB_SCHEMA;

foreach ($targets as $target) {
    $companyId   = $target['company_id'];
    $companyName = $target['company_name'];
    $picContact  = $target['pic_contact'];

    // B20 / A3-038: honour the user's own switch. The recap goes to the company's PIC number; when a user of this company with that
    // number has turned general_notif off (notification/settings.php), the recap is not sent. No settings row = on (the default).
    if (notificationOptedOut($conn, $coreSchema, $schema, (string)$companyId, (string)$picContact)) {
        cronLog($now, "Skipped {$companyName} ({$companyId}): PIC turned notifications off");
        $results[] = ['company_id' => $companyId, 'success' => true, 'skipped' => 'opted_out'];
        continue;
    }

    cronLog($now, "Processing company: {$companyName} ({$companyId})");

    $sqlRecap = "
        SELECT
            x.created_by,
            SUM(x.cups)         AS total_cup,
            SUM(x.total_amount) AS total_amount
        FROM (
            SELECT
                t.transaction_id,
                t.created_by,
                t.total_amount,
                SUM(" . trxNetQty('td') . ") AS cups
            FROM {$schema}.transaction t
            JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id
            WHERE t.company_id = ?
              AND t.status = 'completed'
              AND " . businessNonCupSql("td.menu_id") . "
              AND t.transaction_date >= DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY) AND t.transaction_date < DATE_ADD(DATE_SUB(CURDATE(), INTERVAL WEEKDAY(CURDATE()) DAY), INTERVAL 7 DAY)
            GROUP BY t.transaction_id, t.created_by, t.total_amount
        ) x
        GROUP BY x.created_by
        ORDER BY x.created_by
    ";

    $stmtRecap = $conn->prepare($sqlRecap);

    $stmtRecap->bind_param('s', $companyId);
    $stmtRecap->execute();
    $resultRecap = $stmtRecap->get_result();

    $rows           = [];
    $totalCupAll    = 0;
    $totalAmountAll = 0;

    while ($row = $resultRecap->fetch_assoc()) {
        $rows[]          = $row;
        $totalCupAll    += (int) $row['total_cup'];
        $totalAmountAll += (int) $row['total_amount'];
    }
    $stmtRecap->close();

    if (empty($rows)) {
        $text  = "Halo, tim *Raki* 👋\n\n";
        if (!empty($companyName)) {
            $text .= "Berikut rekap transaksi mingguan untuk outlet *" . waText($companyName) . "*.\n\n";
        }
        $text .= "Periode minggu ini: *" . $now->format('d M Y') . "*\n\n";
        $text .= "Belum ada transaksi yang tercatat minggu ini.\n\n";
        $text .= "Silakan dipantau kembali melalui *Dashboard Raki* ya.\n\n";
        $text .= "Terima kasih dan semangat selalu! ☕😊";
    } else {
        $textLines   = [];
        $textLines[] = "Halo, tim *Raki* 👋";
        $textLines[] = "";

        if (!empty($companyName)) {
            $textLines[] = "Berikut rekap transaksi mingguan untuk outlet *" . waText($companyName) . "*.";
            $textLines[] = "";
        }

        $textLines[] = "Periode minggu ini: *" . $now->format('d M Y') . "*";
        $textLines[] = "";

        foreach ($rows as $r) {
            $driver      = $r['created_by'] ?: '-';
            $cups        = (int) $r['total_cup'];
            $amount      = formatRupiah((int) $r['total_amount']);
            $textLines[] = "*" . waText($driver) . "* — {$cups} cup (Total: {$amount})";
        }

        $textLines[] = "";
        $textLines[] = "*TOTAL:* {$totalCupAll} cup — " . formatRupiah($totalAmountAll);
        $textLines[] = "";
        $textLines[] = "Silakan dicek melalui *Dashboard Raki* pada menu *Transaksi*.";
        $textLines[] = "";
        $textLines[] = "Terima kasih dan semangat selalu! ☕😊";

        $text = implode("\n", $textLines);
    }

    // Once per outlet per week (A3-025); ?debug=1 outside production skips the claim.
    $weekKey = $now->format('o-\\WW');
    $claimed = $isDebug || cronClaim($conn, $schema, 'weekly_wa_recap', (string)$companyId, $weekKey);
    if (!$claimed) {
        cronLog($now, "SKIP [{$companyId}]: already sent this week");
        $results[] = ['company_id' => $companyId, 'success' => true, 'skipped' => 'already_sent'];
        continue;
    }

    $waResult = sendWhatsAppText(waChatId($picContact), $text);
    $success  = $waResult['success'] ?? false;

    if ($success) {
        $anySuccess = true;
    } elseif (!$isDebug) {
        cronRelease($conn, $schema, 'weekly_wa_recap', (string)$companyId, $weekKey);
    }

    cronLog($now, "WA send [{$companyId}]: " . ($success ? 'OK' : 'FAILED'));

    // Never echo the PIC number or the raw gateway answer back to the caller (A3-001).
    $results[] = [
        'company_id'   => $companyId,
        'company_name' => $companyName,
        'success'      => (bool)$success,
    ];
}

cronFinish($now, $anySuccess, 'WhatsApp recap processed. Check per-company results.', 'Failed to send WhatsApp recap for all companies.', ['results' => $results]);
