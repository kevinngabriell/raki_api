<?php
// POST /account/logout.php
// Ends this session on the server (D1-006): the token, and every token refreshed from the same login, stops working.
// Other devices of the same user are not affected.
//   Authorization: Bearer <token>, or the session cookie with X-Raki-Auth: cookie (which is then deleted).
//   The token may already be expired: an expired token can still be refreshed, so it must be revocable.
//   -> { revoked: bool }   false = migration 027 is not applied yet
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, 'Method Not Allowed');
}

RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('logout_ip', getUserIP()), 120, 600));

$token = requestToken();
// Cleared whatever the token turns out to be: a browser must be able to drop a cookie that is no longer valid.
if (authCookieMode(getAuthHeaders())) {
    authClearCookie();
}
if ($token === null) {
    Response::error('ERR_AUTH_002', 'Authorization header tidak ditemukan', 401);
}
try {
    $decoded = authDecodeAllowExpired($token);
} catch (Exception $e) {
    Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
}
if (!authIsAccessToken($decoded) || (string)($decoded->username ?? '') === '') {
    Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
}

RequestLogger::setActor(['username' => $decoded->username, 'company_id' => $decoded->company_id ?? null]);

$revoked = authRevokeSession(DB::conn(), DB_SCHEMA, $decoded);
Response::success(['revoked' => $revoked], null, 200, 'Logged out');
