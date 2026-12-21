<?php

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../log.php';
require_once __DIR__ . '/email.php';
require_once __DIR__ . '/../core/Cron.php';
require_once __DIR__ . '/../dashboard/weekly_report_data.php';
require_once __DIR__ . '/weekly_report_email.php';

if (cronRunMode(__FILE__) === null) {
    return;
}
cronHttpGuard();

// ── Setup ─────────────────────────────────────────────────────────────────────

date_default_timezone_set('Asia/Jakarta');

$now    = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$conn   = DB::conn();
$schema = DB_SCHEMA;
$appId  = ACCOUNT_RAKI_APP_ID;

cronLog($now, 'Weekly report cron started');

// ── Resolve date range: previous Mon–Sun ──────────────────────────────────────

$dayOfWeek  = (int)$now->format('N');
$lastSunday = clone $now;
$lastSunday->modify("-{$dayOfWeek} days");
$lastMonday = clone $lastSunday;
$lastMonday->modify('-6 days');

$startDate = $lastMonday->format('Y-m-d');
$endDate   = $lastSunday->format('Y-m-d');

cronLog($now, 'Period: ' . $startDate . ' → ' . $endDate);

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
$stmt->bind_param('s', $appId);
$stmt->execute();
$result  = $stmt->get_result();
$targets = [];

while ($row = $result->fetch_assoc()) {
    $targets[] = $row;
}
$stmt->close();

if (empty($targets)) {
    cronNothingToDo($now, 'No verified business owner users with email found.');
}
cronLog($now, 'Found ' . count($targets) . ' recipient(s)');

// ── Send report to each owner ─────────────────────────────────────────────────

$results    = [];
$anySuccess = false;

foreach ($targets as $user) {
    $recipientName = !empty($user['first_name']) ? $user['first_name'] : $user['username'];
    $email         = $user['email'];
    $companyId     = $user['company_id'];

    cronLog($now, 'Sending to ' . $email . ' (company: ' . $companyId . ')');

    // B19 / A3-027: an Owner of the Pusat (head office) company gets the summary of every outlet in one email (an empty company
    // id means "all outlets except the test company", see buildWeeklyReportData). Any other Owner gets only their own company.
    $reportCompany = (string)$companyId === accessPusatCompanyId() ? null : $companyId;
    if ($reportCompany === null) {
        cronLog($now, $email . ' is Pusat: report covers all outlets');
    }

    // Once per owner per reported week (A3-025): this script has no day or hour guard, so a repeated call must not email again.
    if (!cronClaim($conn, $schema, 'weekly_report_email', (string)$user['user_id'], $startDate)) {
        cronLog($now, '' . $email . ': already sent for ' . $startDate);
        $results[] = ['email' => $email, 'company_id' => $companyId, 'success' => true, 'skipped' => 'already_sent', 'error' => null];
        continue;
    }

    $result = sendWeeklyReportEmail($conn, $schema, $email, $recipientName, $reportCompany, $startDate, $endDate);

    if ($result['success']) {
        $anySuccess = true;
    } else {
        cronRelease($conn, $schema, 'weekly_report_email', (string)$user['user_id'], $startDate);
    }

    cronLog($now, $email . ': ' . ($result['success'] ? 'OK' : 'FAILED — ' . ($result['error'] ?? 'unknown')));

    $results[] = [
        'email'      => $email,
        'company_id' => $companyId,
        'success'    => $result['success'],
        'error'      => $result['error'] ?? null,
    ];
}

cronFinish($now, $anySuccess, 'Weekly reports sent.', 'All sends failed.', [
    'period'  => ['start' => $startDate, 'end' => $endDate],
    'results' => $results,
]);
