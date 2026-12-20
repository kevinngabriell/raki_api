<?php

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../log.php';
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/cron_lib.php';
require_once __DIR__ . '/../dashboard/weekly_report_data.php';
require_once __DIR__ . '/weekly_report_email.php';

// ── Context detection ─────────────────────────────────────────────────────────

$isCli  = php_sapi_name() === 'cli';
$isHttp = !$isCli
    && isset($_SERVER['SCRIPT_FILENAME'])
    && basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__);

if (!$isCli && !$isHttp) {
    return;
}

// ── HTTP guard: require cron secret to avoid public access ────────────────────

if ($isHttp) {
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        jsonResponse(405, 'Method not allowed.');
    }

    requireCronSecret(); // CLI by default; HTTP only with CRON_HTTP_ENABLED=1 and the X-Cron-Secret header (A1-033)
}

// ── Setup ─────────────────────────────────────────────────────────────────────

date_default_timezone_set('Asia/Jakarta');

$now    = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$conn   = DB::conn();
$schema = DB_SCHEMA;
$appId  = ACCOUNT_RAKI_APP_ID;

if ($isCli) {
    echo '[' . $now->format('Y-m-d H:i:s') . '] Weekly report cron started' . PHP_EOL;
}

// ── Resolve date range: previous Mon–Sun ──────────────────────────────────────

$dayOfWeek  = (int)$now->format('N');
$lastSunday = clone $now;
$lastSunday->modify("-{$dayOfWeek} days");
$lastMonday = clone $lastSunday;
$lastMonday->modify('-6 days');

$startDate = $lastMonday->format('Y-m-d');
$endDate   = $lastSunday->format('Y-m-d');

if ($isCli) {
    echo '[' . $now->format('Y-m-d H:i:s') . '] Period: ' . $startDate . ' → ' . $endDate . PHP_EOL;
}

// ── Fetch business owner users with email ─────────────────────────────────────

$sql = "SELECT
            au.user_id,
            au.username,
            au.first_name,
            au.email,
            au.company_id
        FROM {$coreSchema}.app_user au
        WHERE au.app_id          = ?
          AND au.company_id      IS NOT NULL
          AND au.email           IS NOT NULL
          AND au.email           != ''
          AND au.app_role_id     = '" . ACCESS_ROLE_OWNER . "'
        ORDER BY au.company_id";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    $msg = 'Failed to prepare owner query.';
    logApiError($conn, [
        'error_level'     => 'error',
        'http_status'     => 500,
        'endpoint'        => '/notification/weekly_report_cron.php',
        'method'          => '',
        'error_message'   => 'Failed to prepare owner query',
        'user_identifier' => null,
        'company_id'      => null,
    ]);
    if ($isCli) {
        echo '[' . $now->format('Y-m-d H:i:s') . '] ERROR: ' . $msg . PHP_EOL;
    } else {
        jsonResponse(500, $msg);
    }
    exit;
}

$stmt->bind_param('s', $appId);
$stmt->execute();
$result  = $stmt->get_result();
$targets = [];

while ($row = $result->fetch_assoc()) {
    $targets[] = $row;
}
$stmt->close();

if (empty($targets)) {
    $msg = 'No verified business owner users with email found.';
    if ($isCli) {
        echo '[' . $now->format('Y-m-d H:i:s') . '] WARNING: ' . $msg . PHP_EOL;
    } else {
        jsonResponse(404, $msg);
    }
    exit;
}

if ($isCli) {
    echo '[' . $now->format('Y-m-d H:i:s') . '] Found ' . count($targets) . ' recipient(s)' . PHP_EOL;
}

// ── Send report to each owner ─────────────────────────────────────────────────

$results    = [];
$anySuccess = false;

foreach ($targets as $user) {
    $recipientName = !empty($user['first_name']) ? $user['first_name'] : $user['username'];
    $email         = $user['email'];
    $companyId     = $user['company_id'];

    if ($isCli) {
        echo '[' . $now->format('Y-m-d H:i:s') . '] Sending to ' . $email . ' (company: ' . $companyId . ')' . PHP_EOL;
    }

    // B19 / A3-027: an Owner of the Pusat (head office) company gets the summary of every outlet in one email (an empty company
    // id means "all outlets except the test company", see buildWeeklyReportData). Any other Owner gets only their own company.
    $reportCompany = (string)$companyId === accessPusatCompanyId() ? null : $companyId;
    if ($isCli && $reportCompany === null) {
        echo '[' . $now->format('Y-m-d H:i:s') . '] ' . $email . ' is Pusat: report covers all outlets' . PHP_EOL;
    }

    // Once per owner per reported week (A3-025): this script has no day or hour guard, so a repeated call must not email again.
    if (!cronClaim($conn, $schema, 'weekly_report_email', (string)$user['user_id'], $startDate)) {
        if ($isCli) {
            echo '[' . $now->format('Y-m-d H:i:s') . '] ' . $email . ': already sent for ' . $startDate . PHP_EOL;
        }
        $results[] = ['email' => $email, 'company_id' => $companyId, 'success' => true, 'skipped' => 'already_sent', 'error' => null];
        continue;
    }

    $result = sendWeeklyReportEmail($conn, $schema, $email, $recipientName, $reportCompany, $startDate, $endDate);

    if ($result['success']) {
        $anySuccess = true;
    } else {
        cronRelease($conn, $schema, 'weekly_report_email', (string)$user['user_id'], $startDate);
    }

    if ($isCli) {
        $label = $result['success'] ? 'OK' : 'FAILED — ' . ($result['error'] ?? 'unknown');
        echo '[' . $now->format('Y-m-d H:i:s') . '] ' . $email . ': ' . $label . PHP_EOL;
    }

    $results[] = [
        'email'      => $email,
        'company_id' => $companyId,
        'success'    => $result['success'],
        'error'      => $result['error'] ?? null,
    ];
}

// ── Output ────────────────────────────────────────────────────────────────────

if ($isCli) {
    echo '[' . $now->format('Y-m-d H:i:s') . '] Done. Overall success: ' . ($anySuccess ? 'YES' : 'NO') . PHP_EOL;
} else {
    $statusCode = $anySuccess ? 200 : 500;
    jsonResponse($statusCode, $anySuccess ? 'Weekly reports sent.' : 'All sends failed.', [
        'period'  => ['start' => $startDate, 'end' => $endDate],
        'results' => $results,
    ]);
}

exit;
?>
