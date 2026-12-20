<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

// A2-010: this endpoint is customer-facing (no login), so it must not identify anybody. The driver is shown as
// "Abang" plus a short code that is stable for one session but cannot be traced back to a phone number or username,
// positions are rounded to ~110 m, and only sessions that reported a position in the last NEARBY_FRESH_MINUTES appear.
const NEARBY_FRESH_MINUTES = 30;
const NEARBY_MAX_RESULTS   = 20;

function nearbyOpaque(string $sessionId, int $len = 16): string {
    return substr(hash_hmac('sha256', $sessionId, (string)($_ENV['JWT_SECRET'] ?? 'raki')), 0, $len);
}

function getNearbyAbang(mysqli $conn, string $schema, float $lat, float $lng, float $radius): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    // ── Step 1: active sessions with last known GPS + distance ────────────────
    $qSessions = "
        SELECT
            ws.session_id,
            loc.latitude,
            loc.longitude,
            (6371 * acos(
                GREATEST(-1, LEAST(1,
                    cos(radians(?)) * cos(radians(loc.latitude))
                        * cos(radians(loc.longitude) - radians(?))
                    + sin(radians(?)) * sin(radians(loc.latitude))
                ))
            )) AS distance_km
        FROM {$schema}.work_session ws
        INNER JOIN (
            SELECT t1.session_id, t1.latitude, t1.longitude
            FROM {$schema}.transaction t1
            INNER JOIN (
                SELECT session_id, MAX(created_at) AS max_at
                FROM {$schema}.transaction
                WHERE latitude IS NOT NULL AND longitude IS NOT NULL
                  AND created_at >= DATE_SUB(NOW(), INTERVAL " . NEARBY_FRESH_MINUTES . " MINUTE)
                GROUP BY session_id
            ) t2 ON t1.session_id = t2.session_id AND t1.created_at = t2.max_at
        ) loc ON loc.session_id = ws.session_id
        WHERE ws.status = 'active'
        HAVING distance_km <= ?
        ORDER BY distance_km ASC
        LIMIT " . NEARBY_MAX_RESULTS . "
    ";

    $stmtSessions = $conn->prepare($qSessions);
    if (!$stmtSessions) {
        logApiError($conn, [
            'error_level'     => 'error',
            'http_status'     => 500,
            'endpoint'        => '/session/nearby-abang.php',
            'method'          => 'GET',
            'error_message'   => 'Database query error',
            'user_identifier' => null,
            'company_id'      => null,
        ]);
        jsonResponse(500, 'Database query error');
    }
    $stmtSessions->bind_param('dddd', $lat, $lng, $lat, $radius);
    $stmtSessions->execute();
    $rSessions = $stmtSessions->get_result();
    $stmtSessions->close();

    $sessions = [];
    $sessionIds = [];

    while ($row = $rSessions->fetch_assoc()) {
        $sid = $row['session_id'];
        $sessionIds[] = $sid;
        $sessions[$sid] = [
            'id'          => nearbyOpaque($sid),
            'name'        => 'Abang ' . strtoupper(nearbyOpaque($sid, 4)),
            'lat'         => round((float)$row['latitude'], 3),
            'lng'         => round((float)$row['longitude'], 3),
            'distance_km' => round((float)$row['distance_km'], 2),
            'stocks'      => [],
        ];
    }

    if (empty($sessions)) {
        jsonResponse(200, 'No nearby abang found', []);
    }

    // ── Step 2: stocks for the found sessions ─────────────────────────────────
    $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
    $types = str_repeat('s', count($sessionIds));

    $qStocks = "
        SELECT
            ws.session_id,
            m.menu_id,
            m.menu_name,
            m.thumb_url,
            m.price,
            wss.qty_start,
            COALESCE(SUM(td.quantity), 0) AS qty_sold
        FROM {$schema}.work_session ws
        JOIN {$schema}.work_session_stock wss ON wss.session_id = ws.session_id
        JOIN {$schema}.menu m ON m.menu_id = wss.menu_id
        LEFT JOIN {$schema}.transaction t  ON t.session_id = ws.session_id
        LEFT JOIN {$schema}.transaction_detail td
            ON td.transaction_id = t.transaction_id AND td.menu_id = m.menu_id
        WHERE ws.session_id IN ($placeholders)
        GROUP BY ws.session_id, m.menu_id, m.menu_name, m.thumb_url, m.price, wss.qty_start
        ORDER BY m.menu_name ASC
    ";

    $stmtStocks = $conn->prepare($qStocks);
    if ($stmtStocks) {
        $stmtStocks->bind_param($types, ...$sessionIds);
        $stmtStocks->execute();
        $rStocks = $stmtStocks->get_result();
        $stmtStocks->close();

        while ($row = $rStocks->fetch_assoc()) {
            $sid      = $row['session_id'];
            $qtyLeft  = max(0, (int)$row['qty_start'] - (int)$row['qty_sold']);

            if (isset($sessions[$sid])) {
                $sessions[$sid]['stocks'][] = [
                    'menu_id'   => $row['menu_id'],
                    'menu_name' => $row['menu_name'],
                    'thumb_url' => $row['thumb_url'],
                    'price'     => (int)$row['price'],
                    'qty_left'  => $qtyLeft,
                ];
            }
        }
    }

    jsonResponse(200, 'Nearby abang found', array_values($sessions));
}

try {
    $conn   = DB::conn();
    $schema = DB_SCHEMA;
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'GET') {
        jsonResponse(405, 'Method Not Allowed');
    }

    // Public endpoint with a heavy query: bound it per IP (30 requests / minute).
    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('nearby_ip', getUserIP()), 30, 60));

    $lat    = isset($_GET['lat'])    ? (float)$_GET['lat']    : null;
    $lng    = isset($_GET['lng'])    ? (float)$_GET['lng']    : null;
    $radius = isset($_GET['radius']) ? (float)$_GET['radius'] : 3.0;

    if ($lat === null || $lng === null || ($lat === 0.0 && $lng === 0.0)) {
        jsonResponse(400, 'lat and lng are required');
    }

    if ($radius <= 0 || $radius > 50) {
        jsonResponse(400, 'radius must be between 0 and 50 km');
    }

    getNearbyAbang($conn, $schema, $lat, $lng, $radius);

} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? DB::conn(), [
        'error_level'     => 'error',
        'http_status'     => 500,
        'endpoint'        => '/session/nearby-abang.php',
        'method'          => $method ?? 'GET',
        'error_message'   => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => null,
        'company_id'      => null,
    ]);
    jsonResponse(500, 'Internal Server Error');
}
