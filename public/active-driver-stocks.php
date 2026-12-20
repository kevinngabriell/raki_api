<?php

require_once '../connection/db.php';
require_once __DIR__ . '/../transaction/lib.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

// Public (no login): what the abang on the road still have. It is read by a page anybody can open, so it gives out the least it can:
// a first name only (no phone digits), an opaque id instead of the session id, and a 15-second cache so a crowd of visitors does not
// run the heavy query once each (A3-009).
const PUBLIC_STOCK_CACHE_SECONDS = 15;

function checkActiveDriverStocks($conn, $schema, $company_id){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $company_id = ($company_id !== null && $company_id !== '' && is_string($company_id)) ? $company_id : null;

    $cacheDir = dirname(__DIR__) . '/storage/cache';
    $cacheFile = $cacheDir . '/active-driver-stocks-' . sha1((string)$company_id) . '.json';
    if (is_file($cacheFile) && time() - filemtime($cacheFile) < PUBLIC_STOCK_CACHE_SECONDS) {
        $cached = json_decode((string)file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            jsonResponse(200, 'Active drivers + stock found', $cached);
        }
    }

    $sql = "SELECT ws.session_id, ws.user_id, ws.started_at, m.menu_id, m.menu_name, cm.category_name, m.thumb_url, wss.qty_start,
                   (SELECT COALESCE(SUM(" . trxNetQty('td') . "), 0) FROM {$schema}.`transaction` t JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id
                     WHERE t.session_id = ws.session_id AND t.status = 'completed' AND td.menu_id = m.menu_id) AS qty_sold
            FROM {$schema}.work_session ws
            JOIN {$schema}.work_session_stock wss ON wss.session_id = ws.session_id
            JOIN {$schema}.menu m ON m.menu_id = wss.menu_id
            LEFT JOIN {$schema}.category_menu cm ON cm.category_id = m.category_id
            WHERE ws.status = 'active'" . ($company_id !== null ? ' AND ws.company_id = ?' : '') . "
            ORDER BY ws.started_at ASC, ws.session_id, m.menu_name ASC";
    $stmt = $conn->prepare($sql);
    if ($company_id !== null) {
        $stmt->bind_param('s', $company_id);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // First names, resolved once for all the sessions (work_session.user_id holds the username, older rows may hold the user id).
    $names = [];
    $ids = array_values(array_unique(array_column($rows, 'user_id')));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("SELECT username, user_id, first_name FROM {$coreSchema}.app_user WHERE app_id = ? AND (username IN ($in) OR user_id IN ($in))");
        $params = array_merge([ACCOUNT_RAKI_APP_ID], $ids, $ids);
        $stmt->bind_param(str_repeat('s', count($params)), ...$params);
        $stmt->execute();
        foreach ($stmt->get_result() as $u) {
            $first = trim(explode(' ', trim((string)$u['first_name']))[0] ?? '');
            $names[$u['username']] = $names[$u['user_id']] = $first;
        }
        $stmt->close();
    }

    $sessions = [];
    foreach ($rows as $row) {
        $sid = $row['session_id'];
        if (!isset($sessions[$sid])) {
            $first = $names[$row['user_id']] ?? '';
            $sessions[$sid] = [
                // Opaque: enough to tell two sessions apart, useless for anything else.
                'session_id' => substr(hash('sha256', $sid), 0, 12),
                'started_at' => $row['started_at'],
                'driver_display' => 'Abang' . ($first !== '' && !preg_match('/\d{5,}/', $first) ? ' ' . $first : ''),
                'menus' => [],
            ];
        }
        $qtyLeft = max(0, (int)$row['qty_start'] - (int)$row['qty_sold']);
        $sessions[$sid]['menus'][] = [
            'menu_id' => $row['menu_id'],
            'menu_name' => $row['menu_name'],
            'category_name' => $row['category_name'],
            'thumb_url' => $row['thumb_url'],
            'qty_left' => $qtyLeft,
        ];
    }
    $out = array_values($sessions);

    if (is_dir($cacheDir) || @mkdir($cacheDir, 0775, true)) {
        @file_put_contents($cacheFile, json_encode($out), LOCK_EX);
    }
    jsonResponse(200, 'Active drivers + stock found', $out);
}

try {
    $conn = DB::conn();
    $schema = DB_SCHEMA;
    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'GET':
            // No login, so a limit per IP (the cache above already absorbs most of the load).
            RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('public_stock_ip', getUserIP()), 120, 60));
            $company_id = $_GET['company_id'] ?? null;
            checkActiveDriverStocks($conn, $schema, $company_id);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
    }

} catch (Throwable $e){
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? null, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/public/active-driver-stocks.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
    ]);
    jsonResponse(500, 'Internal Server Error');
}

?>