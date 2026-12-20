<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

header("Content-Type: application/json");

/**
 * Online/offline + last-seen status for every driver belonging to a company.
 *
 * "Online" means the driver currently has a work_session with status='active'.
 * For offline drivers, last_seen is the end of their most recent session
 * (or its start, if it was never properly closed).
 */
function getDriverStatus($conn, $schema, $company_id) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $stmtRoster = $conn->prepare("SELECT username, first_name, last_name, phone_number, account_status, updated_at FROM {$coreSchema}.app_user WHERE company_id = ? AND app_id = '" . ACCOUNT_RAKI_APP_ID . "' AND app_role_id = '" . ACCESS_ROLE_ABANG . "' AND account_status NOT IN ('suspended', 'disabled', 'rejected') ORDER BY first_name ASC, username ASC");

    if (!$stmtRoster) {
        logApiError($conn, [
            'error_level'     => 'error',
            'http_status'     => 500,
            'endpoint'        => '/abang/status.php',
            'method'          => 'GET',
            'error_message'   => 'Failed to prepare statement for driver roster: ' . $conn->error,
            'user_identifier' => null,
            'company_id'      => $company_id,
        ]);
    }

    $stmtRoster->bind_param('s', $company_id);
    $stmtRoster->execute();
    $drivers = $stmtRoster->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtRoster->close();

    if (empty($drivers)) {
        jsonResponse(200, 'Driver status fetched', [
            'company_id'    => $company_id,
            'total_drivers' => 0,
            'online_count'  => 0,
            'drivers'       => [],
        ]);
    }

    // Latest work_session per driver. work_session.user_id may hold a username,
    // phone_number, or user_id depending on how the session was opened (same
    // ambiguity handled in session/active-drivers.php and nearby-abang.php), so
    // resolve it back to app_user.username before matching against the roster.
    $stmtSessions = $conn->prepare(
        "SELECT COALESCE(au1.username, au2.username, ws.user_id) AS driver_username, ws.session_id, ws.status, ws.started_at, ws.ended_at
         FROM {$schema}.work_session ws
         INNER JOIN (
             SELECT user_id, MAX(started_at) AS max_started
             FROM {$schema}.work_session
             WHERE company_id = ?
             GROUP BY user_id
         ) latest ON latest.user_id = ws.user_id AND latest.max_started = ws.started_at
         LEFT JOIN {$coreSchema}.app_user au1 ON au1.username = ws.user_id AND au1.app_id = '" . ACCOUNT_RAKI_APP_ID . "' LEFT JOIN {$coreSchema}.app_user au2 ON au2.user_id = ws.user_id
         WHERE ws.company_id = ?"
    );

    if (!$stmtSessions) {
        logApiError($conn, [
            'error_level'     => 'error',
            'http_status'     => 500,
            'endpoint'        => '/abang/status.php',
            'method'          => 'GET',
            'error_message'   => 'Failed to prepare statement for latest sessions: ' . $conn->error,
            'user_identifier' => null,
            'company_id'      => $company_id,
        ]);
    }

    $stmtSessions->bind_param('ss', $company_id, $company_id);
    $stmtSessions->execute();

    $sessionsByUser = [];
    $resSessions = $stmtSessions->get_result();
    while ($row = $resSessions->fetch_assoc()) {
        $sessionsByUser[$row['driver_username']] = $row;
    }
    $stmtSessions->close();

    $online_count = 0;
    $result = [];

    foreach ($drivers as $driver) {
        $session  = $sessionsByUser[$driver['username']] ?? null;
        $isOnline = $session && $session['status'] === 'active' && !accountIsNonaktif($driver['account_status']);

        if ($isOnline) {
            $online_count++;
        }

        $nonaktif = accountIsNonaktif($driver['account_status']);
        $result[] = [
            'username'      => $driver['username'],
            'first_name'    => $driver['first_name'],
            'full_name'     => trim(($driver['first_name'] ?? '') . ' ' . ($driver['last_name'] ?? '')) ?: $driver['username'],
            'account_status' => $nonaktif ? 'suspended' : 'active',
            'deactivated_at' => $nonaktif ? $driver['updated_at'] : null,
            'phone_number'  => $driver['phone_number'] ?? null,
            'status'        => $isOnline ? 'online' : 'offline',
            'session_id'    => $session['session_id'] ?? null,
            'last_seen'     => $isOnline ? $session['started_at'] : ($session['ended_at'] ?? $session['started_at'] ?? null),
        ];
    }

    // Online drivers first
    usort($result, fn($a, $b) => ($b['status'] === 'online') <=> ($a['status'] === 'online'));

    jsonResponse(200, 'Driver status fetched', [
        'company_id'    => $company_id,
        'total_drivers' => count($result),
        'online_count'  => $online_count,
        'drivers'       => $result,
    ]);
}

// ─────────────────────────────────────────────
// ROUTING
// ─────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];

try {
    $decoded = requireAuth();
    requireManager($decoded); // roster with phone numbers and who is on the road: Owner / Mitra only (A3-033)

    $conn       = DB::conn();
    $schema     = DB_SCHEMA;
    $company_id = $decoded->company_id;

    switch ($method) {
        case 'GET':
            $company_id = $_GET['company_id'] ?? $company_id;

            if (!$company_id) {
                logApiError($conn, [
                    'error_level'     => 'error',
                    'http_status'     => 400,
                    'endpoint'        => '/abang/status.php',
                    'method'          => $method,
                    'error_message'   => 'company_id is required',
                    'user_identifier' => $decoded->username ?? null,
                    'company_id'      => null,
                ]);
                jsonResponse(400, 'company_id is required');
            }

            requireCompanyAccess($conn, $decoded, $company_id);
            getDriverStatus($conn, $schema, $company_id);
            break;

        default:
            logApiError($conn, [
                'error_level'     => 'error',
                'http_status'     => 405,
                'endpoint'        => '/abang/status.php',
                'method'          => $method,
                'error_message'   => 'Method Not Allowed',
                'user_identifier' => $decoded->username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e) {
    $conn = DB::conn();
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, [
        'error_level'     => 'error',
        'http_status'     => 500,
        'endpoint'        => '/abang/status.php',
        'method'          => $method ?? '',
        'error_message'   => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => null,
        'company_id'      => null,
    ]);
    jsonResponse(500, 'Internal Server Error');
}
