<?php
// GET /discount/usage.php?kind=voucher|promo&id
// -> { per_day: [{ date, count }], per_outlet: [{ company_name, count }], per_channel: { outlet, abang },
//      recent: [{ username, outlet_name, transaction_date, code, total_amount, discount_amount }] }
// The channel is the role of the cashier who made the sale (Abang => abang, anyone else => outlet).

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    jsonResponse(405, 'Method Not Allowed');
}

$decoded = requireAuth();
$conn = DB::conn();

try {
    requireManager($decoded);
    $schema = DB_SCHEMA;
    $core = MOVIRA_CORE_SCHEMA;
    $kind = $_GET['kind'] ?? '';
    $id = trim((string)($_GET['id'] ?? ''));
    if (!in_array($kind, ['voucher', 'promo'], true) || $id === '') {
        jsonResponse(422, 'kind (voucher|promo) and id are required');
    }

    $companies = accessCompanyIds($conn, $decoded) ?: ['-'];
    [$in, $types] = accessInList($companies);
    $table = $kind === 'voucher' ? 'voucher' : 'promo';
    $stmt = $conn->prepare("SELECT 1 FROM {$schema}.$table WHERE {$kind}_id = ? AND company_id IN ($in)");
    $params = array_merge([$id], $companies);
    $stmt->bind_param('s' . $types, ...$params);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_row()) {
        jsonResponse(404, ucfirst($kind) . ' not found');
    }
    $stmt->close();

    // Counting is done by the database (GROUP BY), and only the 20 latest uses are fetched as rows: a popular voucher has tens of
    // thousands of uses, which used to be loaded into PHP on every call (A2-035).
    if ($kind === 'voucher') {
        $from = "{$schema}.voucher_usage u JOIN {$schema}.transaction t ON t.transaction_id = u.transaction_id AND t.status = 'completed'";
        $dayExpr = 'DATE(u.used_at)'; $atExpr = 'u.used_at'; $codeExpr = 'u.code'; $discExpr = 'u.discount_amount'; $idCol = 'u.voucher_id';
    } else {
        $from = "{$schema}.transaction_promo u JOIN {$schema}.transaction t ON t.transaction_id = u.transaction_id AND t.status = 'completed'";
        $dayExpr = 't.transaction_date'; $atExpr = 'u.created_at'; $codeExpr = 'NULL'; $discExpr = 'u.discount_amount'; $idCol = 'u.promo_id';
    }
    $fetch = function (string $sql) use ($conn, $id): array {
        $st = $conn->prepare($sql);
        $st->bind_param('s', $id);
        $st->execute();
        $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        $st->close();
        return $rows;
    };

    $perDay = $fetch("SELECT $dayExpr AS d, COUNT(*) AS c FROM $from WHERE $idCol = ? GROUP BY d ORDER BY d");
    $perOutlet = $fetch("SELECT COALESCE(c.company_name, t.company_id) AS n, COUNT(*) AS c FROM $from LEFT JOIN {$core}.app_company c ON c.company_id = t.company_id WHERE $idCol = ? GROUP BY n ORDER BY c DESC");
    $abangRole = ACCESS_ROLE_ABANG;
    $chan = $fetch("SELECT (au.user_id IS NOT NULL) AS is_abang, COUNT(*) AS c FROM $from LEFT JOIN {$core}.app_user au ON au.username = t.created_by AND au.app_role_id = '$abangRole' AND au.app_id = '" . ACCOUNT_RAKI_APP_ID . "' WHERE $idCol = ? GROUP BY is_abang");
    $perChannel = ['outlet' => 0, 'abang' => 0];
    foreach ($chan as $r) {
        $perChannel[(int)$r['is_abang'] ? 'abang' : 'outlet'] += (int)$r['c'];
    }
    $recent = array_map(fn($u) => [
        'username' => $u['username'], 'outlet_name' => $u['outlet_name'], 'transaction_date' => $u['transaction_date'], 'code' => $u['code'],
        'total_amount' => (int)$u['total_amount'], 'discount_amount' => (int)$u['discount_amount'],
    ], $fetch("SELECT t.created_by AS username, COALESCE(c.company_name, t.company_id) AS outlet_name, t.transaction_date, $codeExpr AS code, t.total_amount, $discExpr AS discount_amount
        FROM $from LEFT JOIN {$core}.app_company c ON c.company_id = t.company_id WHERE $idCol = ? ORDER BY $atExpr DESC LIMIT 20"));

    jsonResponse(200, 'Usage fetched', [
        'per_day' => array_map(fn($r) => ['date' => $r['d'], 'count' => (int)$r['c']], $perDay),
        'per_outlet' => array_map(fn($r) => ['company_name' => $r['n'], 'count' => (int)$r['c']], $perOutlet),
        'per_channel' => $perChannel,
        'recent' => $recent,
    ]);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/discount/usage.php', 'method' => 'GET',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
