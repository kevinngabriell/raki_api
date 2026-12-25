<?php
// A2-031 / B8: POS lookup of a member by username or phone, returning the stamp balance shown at the till.
// GET /member/stamps.php?q=<username|nomor HP>&company_id=<company>
// Response: { member_user_id, display_name, username, stamps, stamp_target }. 404 when the member is not in that outlet.

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/../core/Access.php';
require_once __DIR__ . '/../core/Stamp.php';
require_once __DIR__ . '/../account/account_rules.php';

const STAMP_TARGET = 10;

// Returns the digits-only phone variants to match against app_user.phone_number / phone_e164 (0812… and 62812…).
function stampPhoneVariants(string $q): array {
    $digits = preg_replace('/\D+/', '', $q);
    if ($digits === '') return [];
    $variants = [$digits];
    if (strpos($digits, '0') === 0) $variants[] = '62' . substr($digits, 1);
    if (strpos($digits, '62') === 0) $variants[] = '0' . substr($digits, 2);
    return array_values(array_unique($variants));
}

function getStampMember($conn, $decoded, array $params): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $schema     = DB_SCHEMA;
    $company_id = trim((string)($params['company_id'] ?? ''));
    $q          = trim((string)($params['q'] ?? ''));
    if ($company_id === '' || $q === '') {
        jsonResponse(422, 'q and company_id are required');
    }

    // Same rule as pos/history.php: managers need access to the outlet; staff only their own company.
    if (accessIsManager($decoded)) {
        requireCompanyAccess($conn, $decoded, $company_id);
    } elseif ($company_id !== (string)($decoded->company_id ?? '')) {
        jsonResponse(403, 'Tidak bisa mengakses member perusahaan lain.');
    }

    $raki_app_id = ACCOUNT_RAKI_APP_ID;
    $phones = stampPhoneVariants($q);
    $p1 = $phones[0] ?? '';
    $p2 = $phones[1] ?? $p1;
    $stmt = $conn->prepare("SELECT user_id, username, first_name
         FROM {$coreSchema}.app_user
         WHERE app_id = ? AND company_id = ?
           AND (username = ? OR phone_number IN (?, ?) OR phone_e164 IN (?, ?))
         LIMIT 1");
    $stmt->bind_param('sssssss', $raki_app_id, $company_id, $q, $p1, $p2, $p1, $p2);
    $stmt->execute();
    $member = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$member) {
        jsonResponse(404, 'Member tidak ditemukan di outlet ini');
    }

    $memberId = (string)$member['user_id'];
    $stmt = $conn->prepare("SELECT COALESCE(SUM(points), 0) AS balance
         FROM {$schema}.member_point_ledger WHERE user_id = ? AND company_id = ?");
    $stmt->bind_param('ss', $memberId, $company_id);
    $stmt->execute();
    $balance = (int)$stmt->get_result()->fetch_assoc()['balance'];
    $stmt->close();

    jsonResponse(200, 'Member stamps', [
        'member_user_id' => $memberId,
        'display_name'   => (string)($member['first_name'] ?? ''),
        'username'       => (string)$member['username'],
        'stamps'         => $balance,
        'stamp_target'   => STAMP_TARGET,
    ]);
}

try {
    $decoded = requireAuth();

    $conn   = DB::conn();
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            getStampMember($conn, $decoded, $_GET);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}

?>
