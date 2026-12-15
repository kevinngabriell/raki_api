<?php
// POST /account/refresh.php
// Sliding session for the native apps. Exchanges a token that expired at most 30 days ago for a new
// 8-hour token. Spec: docs/SESSION_REFRESH.md.
//   Authorization: Bearer <token>   (the token may already be expired)
//   -> { token, expires_in, user: { iat, exp, username, company_id, role } }
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

const SESSION_ACCESS_TTL     = 8 * 60 * 60;       // same lifetime as login.php
const SESSION_REFRESH_WINDOW = 30 * 24 * 60 * 60; // how long after exp a token can still be refreshed

// Verifies the signature and accepts an expired token inside the refresh window.
// JWT::$leeway is raised only for this decode and restored straight after, so other requests are unaffected.
function decodeRefreshableToken(string $token): object {
    $previousLeeway = JWT::$leeway;
    JWT::$leeway = SESSION_REFRESH_WINDOW;
    try {
        $decoded = JWT::decode($token, new Key($_ENV['JWT_SECRET'], 'HS256'));
    } catch (Exception $e) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    } finally {
        JWT::$leeway = $previousLeeway;
    }

    if (!isset($decoded->exp) || (int)$decoded->exp + SESSION_REFRESH_WINDOW < time()) {
        Response::error('ERR_AUTH_003', 'Sesi sudah terlalu lama tidak aktif. Silakan login ulang.', 401);
    }
    return $decoded;
}

function refreshSession(object $decoded): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $conn = DB::conn();
    $appId = ACCOUNT_RAKI_APP_ID;
    $username = (string)($decoded->username ?? '');

    // Claims come from the database, not the old token, so a role or outlet change applies on refresh.
    $stmt = $conn->prepare("SELECT username, company_id, app_role_id, account_status
                            FROM {$coreSchema}.app_user
                            WHERE username = ? AND app_id = ?
                            LIMIT 1");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }

    // Same check as requireActiveAccount(): nonaktif accounts lose the session (reason = inactive).
    // Pending and rejected accounts cannot log in, so they cannot refresh either.
    if (accountIsNonaktif($row['account_status'] ?? null)) {
        Response::error('ERR_AUTH_002', 'Akun kamu nonaktif. Hubungi admin RAKI.', 401, ['reason' => 'inactive']);
    }
    $blockedMessage = accountStatusBlockMessage($row['account_status'] ?? null, !empty($row['company_id']));
    if ($blockedMessage !== null) {
        Response::error('ERR_AUTH_002', $blockedMessage, 401, ['reason' => 'blocked']);
    }

    RequestLogger::setActor([
        'username'   => $username,
        'company_id' => $row['company_id'],
    ]);

    $issuedAt = time();
    $expiresAt = $issuedAt + SESSION_ACCESS_TTL;
    $payload = [
        'iat'        => $issuedAt,
        'exp'        => $expiresAt,
        'username'   => $username,
        'company_id' => $row['company_id'],
        'role'       => $row['app_role_id'],
    ];

    Response::success([
        'token'      => JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256'),
        'expires_in' => $expiresAt,
        'user'       => $payload,
    ], null, 200, 'Session refreshed');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        jsonResponse(405, 'Method Not Allowed');
    }

    $headers = getAuthHeaders();
    $authHeader = $headers['authorization'] ?? null;
    if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
        Response::error('ERR_AUTH_002', 'Authorization header tidak ditemukan', 401);
    }

    $decoded = decodeRefreshableToken(substr($authHeader, 7));
    refreshSession($decoded);

} catch (Exception $e) {
    $conn = DB::conn();

    logApiError($conn, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/account/refresh.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
    ]);

    jsonResponse(500, 'Internal Server Error');
}

?>
