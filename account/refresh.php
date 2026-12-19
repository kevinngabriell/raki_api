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

// Verifies the signature and accepts an expired token inside the refresh window (core/Auth.php).
// Besides the 30 days after `exp`, a session can never be refreshed past AUTH_SESSION_MAX_AGE since the real login (`ses`),
// so a stolen token cannot be kept alive forever by refreshing it (A1-005).
function decodeRefreshableToken(string $token): object {
    try {
        $decoded = authDecodeAllowExpired($token);
    } catch (Exception $e) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }

    if (isset($decoded->purpose) || !isset($decoded->exp) || (int)$decoded->exp + AUTH_REFRESH_WINDOW < time()) {
        Response::error('ERR_AUTH_003', 'Sesi sudah terlalu lama tidak aktif. Silakan login ulang.', 401);
    }
    // Tokens issued before this change have no `ses`: their own iat is the best we know.
    $sessionStart = (int)($decoded->ses ?? $decoded->iat ?? 0);
    if ($sessionStart <= 0 || $sessionStart + AUTH_SESSION_MAX_AGE < time()) {
        Response::error('ERR_AUTH_003', 'Sesi sudah terlalu lama. Silakan login ulang.', 401, ['reason' => 'session_expired']);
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

    // Password reset/change since this token was issued: no refresh, the user must log in again.
    if (authTokenRevoked($decoded, authLoadAccount($conn, $username))) {
        Response::error('ERR_AUTH_002', 'Sesi sudah berakhir. Silakan login ulang.', 401, ['reason' => 'revoked']);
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

    [$jwt, $payload] = authIssueToken($username, $row['company_id'], $row['app_role_id'], (int)($decoded->ses ?? $decoded->iat));

    Response::success([
        'token'      => $jwt,
        'expires_in' => $payload['exp'],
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

    // Generous (apps refresh in the background) but bounded per IP.
    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('refresh_ip', getUserIP()), 120, 600));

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
