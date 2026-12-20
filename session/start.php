<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function startSession($conn, $schema, $input, $token_username, $decoded) {
    if (!is_array($input)) {
        jsonResponse(422, 'Invalid JSON body');
    }
    // The shift is opened for the caller's own outlet. A different company_id is only accepted for someone who manages that outlet
    // (Owner, or the Mitra it belongs to): a till must not be able to open a shift in another outlet's name (A2-021).
    $company_id = $decoded->company_id ?? null;
    if (isset($input['company_id']) && $input['company_id'] !== $company_id) {
        if (!is_string($input['company_id'])) {
            jsonResponse(422, 'company_id must be a string');
        }
        requireCompanyAccess($conn, $decoded, $input['company_id']);
        $company_id = $input['company_id'];
    }
    $cash_start = $input['cash_start'] ?? null;
    $stock      = $input['stock'] ?? null;

    if (!$company_id) {
        jsonResponse(422, 'company_id is required');
    }
    if ($cash_start === null || $cash_start === '') {
        jsonResponse(422, 'cash_start is required');
    }
    if (!is_array($stock) || count($stock) === 0 || count($stock) > 500) {
        jsonResponse(422, 'stock is required (array, 1-500 items)');
    }

    // cash_start: a whole, non-negative amount of rupiah.
    if (!is_int($cash_start) && !(is_string($cash_start) && preg_match('/^\d{1,12}$/', $cash_start))) {
        jsonResponse(422, 'cash_start must be a whole number of rupiah, 0 or more');
    }
    $cash_start_int = (int)$cash_start;
    if ($cash_start_int < 0 || $cash_start_int > 1000000000) {
        jsonResponse(422, 'cash_start must be a whole number of rupiah, 0 or more');
    }

    // Stock lines: known, active menu, qty 0..99999, each menu once (a repeated menu doubled its rows and so its "sold" count).
    $lines = [];
    foreach ($stock as $i => $it) {
        if (!is_array($it) || !isset($it['menu_id']) || !is_string($it['menu_id']) || $it['menu_id'] === '') {
            jsonResponse(422, "stock[$i].menu_id is required");
        }
        $q = $it['qty_start'] ?? null;
        if (!is_int($q) && !(is_string($q) && preg_match('/^\d{1,6}$/', $q))) {
            jsonResponse(422, "stock[$i].qty_start must be a whole number, 0 or more");
        }
        $q = (int)$q;
        if ($q < 0 || $q > 99999) {
            jsonResponse(422, "stock[$i].qty_start must be a whole number, 0 or more");
        }
        if (isset($lines[$it['menu_id']])) {
            jsonResponse(422, "stock[$i].menu_id is listed twice");
        }
        $lines[$it['menu_id']] = $q;
    }
    $ids = array_keys($lines);
    $stmtM = $conn->prepare("SELECT menu_id FROM {$schema}.menu WHERE is_active = 1 AND is_archived = 0 AND menu_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $stmtM->bind_param(str_repeat('s', count($ids)), ...$ids);
    $stmtM->execute();
    $known = array_column($stmtM->get_result()->fetch_all(MYSQLI_NUM), 0);
    $stmtM->close();
    $unknown = array_values(array_diff($ids, $known));
    if ($unknown) {
        jsonResponse(422, 'Menu tidak dikenal atau tidak aktif: ' . implode(', ', array_slice($unknown, 0, 5)), ['reason' => 'unknown_menu']);
    }

    // One shift per person: the check and the insert run under a per-user lock, so a double tap on "Mulai" cannot open two (A2-021).
    $lockName = 'raki_session:' . substr(hash('sha256', $company_id . '|' . $token_username), 0, 40);
    $gotLock = false;
    $stmtLock = $conn->prepare('SELECT GET_LOCK(?, 5)');
    $stmtLock->bind_param('s', $lockName);
    $stmtLock->execute();
    $gotLock = (int)($stmtLock->get_result()->fetch_row()[0] ?? 0) === 1;
    $stmtLock->close();
    if (!$gotLock) {
        jsonResponse(409, 'Permintaan sebelumnya masih diproses, coba lagi sebentar');
    }
    try {
        startSessionLocked($conn, $schema, $company_id, $token_username, $decoded, $cash_start_int, $lines);
    } finally {
        $stmtRel = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $stmtRel->bind_param('s', $lockName);
        $stmtRel->execute();
        $stmtRel->close();
    }
}

function startSessionLocked($conn, $schema, $company_id, $token_username, $decoded, int $cash_start_int, array $lines) {
    // 1) check active session first
    $stmtCheck = $conn->prepare("SELECT session_id FROM {$schema}.work_session WHERE company_id = ? AND user_id = ? AND status = 'active' ORDER BY started_at DESC LIMIT 1");
    $stmtCheck->bind_param('ss', $company_id, $token_username);
    $stmtCheck->execute();
    $row = $stmtCheck->get_result()->fetch_assoc();
    $stmtCheck->close();
    if ($row) {
        jsonResponse(409, 'You already have an active session', ['session_id' => $row['session_id']]);
    }

    // 2) begin transaction
    mysqli_begin_transaction($conn);

    try {
        $session_id = 'ses_' . bin2hex(random_bytes(10));

        $stmtIns = $conn->prepare("INSERT INTO {$schema}.work_session (session_id, company_id, user_id, started_at, cash_start, status, created_at) VALUES (?, ?, ?, NOW(), ?, 'active', NOW())");
        if (!$stmtIns) {
            throw new Exception('Failed to prepare work_session insert');
        }
        $stmtIns->bind_param('sssi', $session_id, $company_id, $token_username, $cash_start_int);
        if (!$stmtIns->execute()) {
            $stmtIns->close();
            throw new Exception('Failed to insert work_session');
        }
        $stmtIns->close();

        // Insert stock snapshot
        $stmtStock = $conn->prepare("INSERT INTO {$schema}.work_session_stock (session_stock_id, session_id, menu_id, qty_start, created_at) VALUES (?, ?, ?, ?, NOW())");
        if (!$stmtStock) {
            throw new Exception('Failed to prepare stock insert');
        }

        foreach ($lines as $menu_id => $qty_int) {
            $ssid = 'wss_' . bin2hex(random_bytes(10));
            $stmtStock->bind_param('sssi', $ssid, $session_id, $menu_id, $qty_int);
            $stmtStock->execute();
        }
        $stmtStock->close();

        mysqli_commit($conn);

        // Load back session + stock
        $stmtSess = $conn->prepare("SELECT session_id, company_id, user_id, started_at, ended_at, cash_start, cash_end, status FROM {$schema}.work_session WHERE session_id = ? LIMIT 1");
        $stmtSess->bind_param('s', $session_id);
        $stmtSess->execute();
        $rsess = $stmtSess->get_result();
        $session = $rsess ? $rsess->fetch_assoc() : null;
        $stmtSess->close();

        $stmtStockList = $conn->prepare("SELECT s.menu_id, m.menu_name, s.qty_start, s.qty_end FROM {$schema}.work_session_stock s LEFT JOIN {$schema}.menu m ON m.menu_id = s.menu_id WHERE s.session_id = ? ORDER BY m.menu_name ASC");
        $stmtStockList->bind_param('s', $session_id);
        $stmtStockList->execute();
        $rstock = $stmtStockList->get_result();
        $stockList = [];
        if ($rstock) {
            while ($row = $rstock->fetch_assoc()) {
                $stockList[] = $row;
            }
        }
        $stmtStockList->close();

        if (is_array($session)) {
            $session['stock'] = $stockList;
        }

        jsonResponse(200, 'Session started', $session);

    } catch (Throwable $e) {
        mysqli_rollback($conn);

        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/session/start.php',
            'method'        => 'POST',
            'error_message' => $e->getMessage(),
            'exception'     => $e,
            'user_identifier' => $decoded->username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);

        jsonResponse(500, 'Failed to start session');
    }
}

$decoded = requireAuth();

$conn = DB::conn();
$schema = DB_SCHEMA;
$token_username = $decoded->username;
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'POST':
        $input = readJsonBody();
        startSession($conn, $schema, $input, $token_username, $decoded);
        break;
    default:
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 405,
            'endpoint'      => '/session/start.php',
            'method'        => 'POST',
            'error_message' => 'Method Not Allowed',
            'user_identifier' => $decoded->username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(405, 'Method Not Allowed');
        break;
}
