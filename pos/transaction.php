<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../notification/notification.php';
require_once '../log.php';

function createPOSTransacton($conn, $schema, $input, $username, $decoded){
    // company_id from token
    $company_id = $decoded->company_id ?? null;
    if (!$company_id) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'company_id not found in token',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'company_id not found in token');
    }

    // Basic validation
    if (!$input || !isset($input['items']) || !is_array($input['items']) || count($input['items']) === 0) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'Invalid payload. Require non-empty items array.',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'Invalid payload. Require non-empty items array.');
    }

    $items = $input['items'];
    $payments = $input['payments'] ?? null;

    $latitude  = $input['latitude']  ?? null;
    $longitude = $input['longitude'] ?? null;

    if ($latitude !== null && !is_numeric($latitude)) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'Invalid latitude',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'Invalid latitude');
    }
    if ($longitude !== null && !is_numeric($longitude)) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'Invalid longitude',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'Invalid longitude');
    }

    if (!$payments || !is_array($payments) || count($payments) === 0) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'Invalid payload. Require payments array with at least one item.',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'Invalid payload. Require payments array with at least one item.');
    }

    // 1) Find active session
    $qSess = "SELECT session_id, started_at, cash_start FROM {$schema}.work_session WHERE company_id=? AND user_id=? AND status='active' ORDER BY started_at DESC LIMIT 1";
    $stmtSess = $conn->prepare($qSess);
    if (!$stmtSess) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'Prepare session query failed: ' . $conn->error,
            'user_identifier' => $decoded->username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(500, 'Database error');
    }
    $stmtSess->bind_param('ss', $company_id, $username);
    $stmtSess->execute();
    $rSess = $stmtSess->get_result();

    if (mysqli_num_rows($rSess) !== 1) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => 'No active session. Please start session first.',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, 'No active session. Please start session first.');
    }

    $session = mysqli_fetch_assoc($rSess);
    $session_id = $session['session_id'];

    // 2) Prepare items & compute totals
    $total_amount = 0;
    $total_items = 0;
    $prepared_items = [];

    // A2-003: the price is the menu's price on the server. The device price only has to match it.
    $stmtPrice = $conn->prepare("SELECT price FROM {$schema}.menu WHERE menu_id = ? AND is_active = 1 AND is_archived = 0 LIMIT 1");

    foreach ($items as $idx => $it) {
        if (!isset($it['menu_id']) || !isset($it['quantity']) || !isset($it['unit_price'])) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Invalid item at index $idx. Require menu_id, quantity, unit_price.",
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, "Invalid item at index $idx. Require menu_id, quantity, unit_price.");
        }
        $menu_id = (string)$it['menu_id'];
        $quantity = (int)$it['quantity'];
        $unit_price = (int)$it['unit_price'];

        if ($menu_id === '' || $quantity <= 0 || $unit_price < 0) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Invalid item values at index $idx.",
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, "Invalid item values at index $idx.");
        }

        $stmtPrice->bind_param('s', $menu_id);
        $stmtPrice->execute();
        $priceRow = $stmtPrice->get_result()->fetch_assoc();
        if (!$priceRow) {
            jsonResponse(400, "Menu tidak aktif atau tidak ditemukan: $menu_id");
        }
        if ((int)round((float)$priceRow['price']) !== $unit_price) {
            jsonResponse(409, 'Harga berubah. Muat ulang menu lalu coba lagi.', [
                'reason'       => 'price_changed',
                'menu_id'      => $menu_id,
                'server_price' => (int)round((float)$priceRow['price']),
                'client_price' => $unit_price,
            ]);
        }

        $subtotal = $quantity * $unit_price;
        $total_amount += $subtotal;
        $total_items += $quantity;

        $prepared_items[] = [
            'menu_id' => $menu_id,
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'subtotal' => $subtotal,
        ];
    }

    $stmtPrice->close();

    // 3) Prepare payments & validate sum
    $allowed_methods = ['cash', 'qris'];
    $prepared_payments = [];
    $total_paid = 0;

    foreach ($payments as $idx => $p) {
        if (!isset($p['payment_method']) || !isset($p['amount'])) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Invalid payment at index $idx. Require payment_method and amount.",
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, "Invalid payment at index $idx. Require payment_method and amount.");
        }
        $method = (string)$p['payment_method'];
        $amount = (int)$p['amount'];

        if (!in_array($method, $allowed_methods, true)) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Invalid payment_method at index $idx.",
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, "Invalid payment_method at index $idx.");
        }
        if ($amount <= 0) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Invalid payment amount at index $idx.",
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, "Invalid payment amount at index $idx.");
        }

        $total_paid += $amount;
        $prepared_payments[] = ['payment_method' => $method, 'amount' => $amount];
    }

    if ($total_paid !== (int)$total_amount) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => "Total payment (cash + qris) must equal total_amount. total_paid=$total_paid, total_amount=$total_amount",
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(400, "Total payment (cash + qris) must equal total_amount. total_paid=$total_paid, total_amount=$total_amount");
    }

    // The stock check and the insert run in ONE transaction that holds the session row: two sales of the same shift queue up here, so
    // the last cup cannot be sold twice (A2-020). An early reject below leaves the transaction open only until the request ends, which rolls it back.
    $conn->begin_transaction();
    $stmtLock = $conn->prepare("SELECT session_id FROM {$schema}.work_session WHERE session_id = ? AND status = 'active' FOR UPDATE");
    $stmtLock->bind_param('s', $session_id);
    $stmtLock->execute();
    $locked = $stmtLock->get_result()->fetch_assoc();
    $stmtLock->close();
    if (!$locked) {
        $conn->rollback();
        jsonResponse(400, 'No active session found');
    }

    foreach ($prepared_items as $pi) {
        $menu_id = $pi['menu_id'];
        $qtyReq  = (int)$pi['quantity'];

        $qLeft = "SELECT MAX(wss.qty_start) AS qty_start, COALESCE(SUM(td.quantity), 0) AS qty_sold FROM {$schema}.work_session_stock wss LEFT JOIN {$schema}.`transaction` t ON t.session_id = wss.session_id LEFT JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id AND td.menu_id = wss.menu_id WHERE wss.session_id = ? AND wss.menu_id = ? GROUP BY wss.session_id, wss.menu_id LIMIT 1";
        $stmtLeft = $conn->prepare($qLeft);
        if (!$stmtLeft) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => 'Prepare stock query failed: ' . $conn->error,
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(500, 'Database error');
        }
        $stmtLeft->bind_param('ss', $session_id, $menu_id);
        $stmtLeft->execute();
        $rLeft = $stmtLeft->get_result();

        if (mysqli_num_rows($rLeft) !== 1) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Menu not found in session stock",
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, 'Menu not found in session stock', [
                'menu_id' => $pi['menu_id']
            ]);
        }

        $rowLeft = mysqli_fetch_assoc($rLeft);
        $qtyStart = (int)($rowLeft['qty_start'] ?? 0);
        $qtySold  = (int)($rowLeft['qty_sold'] ?? 0);
        $qtyLeft  = $qtyStart - $qtySold;
        if ($qtyLeft < 0) $qtyLeft = 0;

        if ($qtyReq > $qtyLeft) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 400,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => "Insufficient stock for this session",
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(400, 'Insufficient stock for this session', [
                'menu_id' => $pi['menu_id'],
                'qty_left' => $qtyLeft,
                'qty_requested' => $qtyReq
            ]);
        }
    }

    // 5) Insert transaction (header/detail/payment) in the same DB transaction

    try {
        $transaction_id = 'trx' . bin2hex(random_bytes(8));
        $transaction_date = date('Y-m-d H:i:s');

        $sqlHeader = "INSERT INTO {$schema}.transaction (transaction_id, session_id, company_id, transaction_date, total_amount, latitude, longitude, created_at, created_by, updated_at, updated_by, total_item) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW(), ?, ?)";

        $stmtHeader = $conn->prepare($sqlHeader);
        if (!$stmtHeader) {
            throw new Exception('Prepare header failed: ' . $conn->error);
        }

        $stmtHeader->bind_param(
            'ssssiddssi',
            $transaction_id,
            $session_id,
            $company_id,
            $transaction_date,
            $total_amount,   // i
            $latitude,       // d
            $longitude,      // d
            $username,
            $username,
            $total_items     // i
        );

        if (!$stmtHeader->execute()) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => 'Execute header failed: ' . $stmtHeader->error,
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);

            throw new Exception('Execute header failed: ' . $stmtHeader->error);
        }

        // Insert details
        $sqlDetail = "INSERT INTO {$schema}.transaction_detail (detail_id, transaction_id, menu_id, quantity, subtotal, created_at) VALUES (?, ?, ?, ?, ?, NOW())";

        $stmtDetail = $conn->prepare($sqlDetail);
        if (!$stmtDetail) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => 'Prepare detail failed: ' . $conn->error,
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);

            throw new Exception('Prepare detail failed: ' . $conn->error);
        }

        $response_items = [];
        foreach ($prepared_items as $pi) {
            $detail_id = 'trd' . bin2hex(random_bytes(8));
            $menu_id = $pi['menu_id'];
            $qty = (int)$pi['quantity'];
            $subtotal = (int)$pi['subtotal'];

            $stmtDetail->bind_param('sssii', $detail_id, $transaction_id, $menu_id, $qty, $subtotal);
            if (!$stmtDetail->execute()) {
                logApiError($conn, [
                    'error_level'   => 'error',
                    'http_status'   => 500,
                    'endpoint'      => '/pos/transaction.php',
                    'method'        => 'POST',
                    'error_message' => 'Execute detail failed: ' . $stmtDetail->error,
                    'user_identifier' => $decoded->username ?? null,
                    'company_id'      => $decoded->company_id ?? null,
                ]);

                throw new Exception('Execute detail failed: ' . $stmtDetail->error);
            }

            $response_items[] = [
                'detail_id' => $detail_id,
                'menu_id' => $menu_id,
                'quantity' => $qty,
                'unit_price' => (int)$pi['unit_price'],
                'subtotal' => $subtotal,
            ];
        }

        // Insert payments
        $sqlPayment = "INSERT INTO {$schema}.transaction_payment (payment_id, transaction_id, payment_method, amount, company_id, created_at) VALUES (?, ?, ?, ?, ?, NOW())";

        $stmtPayment = $conn->prepare($sqlPayment);
        if (!$stmtPayment) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => 'Prepare payment failed: ' . $conn->error,
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            throw new Exception('Prepare payment failed: ' . $conn->error);
        }

        foreach ($prepared_payments as $pay) {
            $payment_id = 'pay' . bin2hex(random_bytes(8));
            $method = $pay['payment_method'];
            $amount = (int)$pay['amount'];

            $stmtPayment->bind_param('sssii', $payment_id, $transaction_id, $method, $amount, $company_id);
            if (!$stmtPayment->execute()) {
                logApiError($conn, [
                    'error_level'   => 'error',
                    'http_status'   => 500,
                    'endpoint'      => '/pos/transaction.php',
                    'method'        => 'POST',
                    'error_message' => 'Execute payment failed: ' . $stmtPayment->error,
                    'user_identifier' => $decoded->username ?? null,
                    'company_id'      => $decoded->company_id ?? null,
                ]);
                throw new Exception('Execute payment failed: ' . $stmtPayment->error);
            }
        }

        $conn->commit();

        jsonResponse(201, 'POS transaction created', [
            'transaction_id' => $transaction_id,
            'session_id' => $session_id,
            'company_id' => $company_id,
            'transaction_date' => $transaction_date,
            'total_amount' => (int)$total_amount,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'total_item' => (int)$total_items,
            'items' => $response_items,
            'payments' => $prepared_payments,
        ]);

    } catch (Throwable $e) {
        $conn->rollback();
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/pos/transaction.php',
            'method'        => 'POST',
            'error_message' => $e->getMessage(),
            'exception'     => $e,
            'user_identifier' => $decoded->username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);

        jsonResponse(500, 'Failed to create POS transaction');
    }
}

$decoded = requireAuth();

try {
    $conn = DB::conn();
    $schema = DB_SCHEMA;

    $token_username = $decoded->username;
    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                jsonResponse(400, 'Invalid JSON body');
            }
            createPOSTransacton($conn, $schema, $input, $token_username, $decoded);
            break;
        default:
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 405,
                'endpoint'      => '/pos/transaction.php',
                'method'        => 'POST',
                'error_message' => 'Method Not Allowed',
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(405, 'Method Not Allowed');
    }

} catch (Throwable $e){
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? null, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/pos/transaction.php',
        'method'        => 'POST',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => $decoded->username ?? null,
        'company_id'      => $decoded->company_id ?? null,
    ]);

    jsonResponse(500, 'Internal Server Error');
}