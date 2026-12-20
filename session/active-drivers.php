<?php

require_once '../connection/db.php';
require_once __DIR__ . '/../transaction/lib.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function checkActiveDriverSpesific($conn, $schema, $company_id, $username, bool $isManager = false) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    if (!$company_id) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 422,
            'endpoint'      => '/session/active-drivers.php',
            'method'        => '',
            'error_message' => 'company_id not found in token',
            'user_identifier' => $username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(422, 'company_id not found in token');
    }

    // Payment totals per session
    $stmtPay = $conn->prepare("SELECT t.session_id, tp.payment_method, SUM(tp.amount) AS total_amount FROM {$schema}.`transaction` t JOIN {$schema}.transaction_payment tp ON tp.transaction_id = t.transaction_id WHERE t.status = 'completed' AND t.session_id IN (SELECT session_id FROM {$schema}.work_session WHERE company_id = ? AND status = 'active') GROUP BY t.session_id, tp.payment_method");
    if (!$stmtPay) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/session/active-drivers.php',
            'method'        => '',
            'error_message' => 'Database query error',
            'user_identifier' => $username ?? null,
            'company_id'      => $company_id,
        ]);
        jsonResponse(500, 'Database query error');
    }
    $stmtPay->bind_param('s', $company_id);
    $stmtPay->execute();
    $rPay = $stmtPay->get_result();
    $stmtPay->close();

    $paymentsBySession = [];
    while ($row = $rPay->fetch_assoc()) {
        $sid = $row['session_id'];
        if (!isset($paymentsBySession[$sid])) {
            $paymentsBySession[$sid] = [];
        }
        $paymentsBySession[$sid][] = [
            'payment_method' => $row['payment_method'],
            'total_amount'   => (int)$row['total_amount'],
        ];
    }

    // Active sessions with stock details
    $stmt = $conn->prepare("SELECT ws.session_id, MAX(ws.company_id) AS company_id, MAX(ws.user_id) AS user_id, MAX(ws.started_at) AS started_at, MAX(ws.ended_at) AS ended_at, MAX(ws.cash_start) AS cash_start, MAX(ws.cash_end) AS cash_end, MAX(ws.status) AS status, COALESCE(MAX(au1.username), MAX(au2.username), MAX(ws.user_id)) AS username, COALESCE(MAX(au1.phone_number), MAX(au2.phone_number)) AS phone_number, m.menu_id, MAX(m.menu_name) AS menu_name, MAX(cm.category_name) AS category_name, MAX(m.image_url) AS image_url, MAX(wss.qty_start) AS qty_start, COALESCE(SUM(" . trxNetQty('td') . "), 0) AS qty_sold, m.price FROM {$schema}.work_session ws LEFT JOIN {$coreSchema}.app_user au1 ON au1.username = ws.user_id AND au1.app_id = '" . ACCOUNT_RAKI_APP_ID . "' LEFT JOIN {$coreSchema}.app_user au2 ON au2.user_id = ws.user_id JOIN {$schema}.work_session_stock wss ON wss.session_id = ws.session_id JOIN {$schema}.menu m ON m.menu_id = wss.menu_id LEFT JOIN {$schema}.category_menu cm ON cm.category_id = m.category_id LEFT JOIN {$schema}.`transaction` t ON t.session_id = ws.session_id AND t.status = 'completed' LEFT JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id AND td.menu_id = m.menu_id WHERE ws.company_id = ? AND ws.status = 'active' GROUP BY ws.session_id, m.menu_id ORDER BY started_at ASC, menu_name ASC");
    if (!$stmt) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/session/active-drivers.php',
            'method'        => '',
            'error_message' => 'Database query error',
            'user_identifier' => $username ?? null,
            'company_id'      => $company_id,
        ]);
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $company_id);
    $stmt->execute();
    $r = $stmt->get_result();
    $stmt->close();

    $sessions = [];
    while ($row = $r->fetch_assoc()) {
        $sid = $row['session_id'];

        if (!isset($sessions[$sid])) {
            $sessions[$sid] = [
                'session_id' => $sid,
                'company_id' => $row['company_id'],
                'user_id' => $row['user_id'],
                'username' => $row['username'],
                // Phone number and cash figures are for the people who run the outlet; a till (Outlet/Abang login) only needs the stock (A2-025).
                'phone_number' => $isManager ? ($row['phone_number'] ?? null) : null,
                'started_at' => $row['started_at'],
                'ended_at' => $row['ended_at'],
                'cash_start' => $isManager ? (int)($row['cash_start'] ?? 0) : null,
                'cash_end' => ($isManager && $row['cash_end'] !== null) ? (int)$row['cash_end'] : null,
                'status' => $row['status'],
                'menus' => [],
                'payments' => $isManager ? ($paymentsBySession[$sid] ?? []) : [],
            ];
        }

        $qtyStart = (int)($row['qty_start'] ?? 0);
        $qtySold  = (int)($row['qty_sold'] ?? 0);
        $qtyLeft  = $qtyStart - $qtySold;
        if ($qtyLeft < 0) $qtyLeft = 0;

        $sessions[$sid]['menus'][] = [
            'menu_id' => $row['menu_id'],
            'menu_name' => $row['menu_name'],
            'category_name' => $row['category_name'],
            'image_url' => $row['image_url'],
            'qty_start' => $qtyStart,
            'qty_sold' => $qtySold,
            'qty_left' => $qtyLeft,
            'price' => (int)($row['price'] ?? 0),
        ];
    }

    jsonResponse(200, 'Active drivers found', array_values($sessions));
}

$decoded = requireAuth();

$conn = DB::conn();
$schema = DB_SCHEMA;
$token_username = $decoded->username;
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        // An Owner may look at any of their outlets; everyone else gets the company in the token.
        $company_id = $_GET['company_id'] ?? ($decoded->company_id ?? null);
        if ($company_id !== ($decoded->company_id ?? null)) {
            requireCompanyAccess($conn, $decoded, $company_id);
        }
        checkActiveDriverSpesific($conn, $schema, $company_id, $token_username, accessIsManager($decoded));
        break;
    default:
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 405,
            'endpoint'      => '/session/active-drivers.php',
            'method'        => $method,
            'error_message' => 'Method Not Allowed',
            'user_identifier' => $decoded->username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(405, 'Method Not Allowed');
        break;
}
