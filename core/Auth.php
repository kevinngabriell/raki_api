<?php
// Token session lifecycle (A1-005). One place that issues access tokens, so login, OTP login, SSO, refresh and
// profile-rename all produce the same claims and obey the same limits.
//
//  - Access token: 8 hours (the contract in docs/SESSION_REFRESH.md).
//  - `ses` claim: when the user really authenticated (password / OTP / SSO). Refresh keeps it, so a chain of refreshes can
//    never outlive AUTH_SESSION_MAX_AGE since the last real login.
//  - Revocation: movira_core.app_user.session_valid_after (unix seconds, written from PHP so it shares the clock of `iat`).
//    A token whose `iat` is at or before that moment is dead. Bumped on password reset / password change.
//    Needs migrations/013_session_revocation.sql; without the column the check is skipped (and logged), nothing else breaks.

use Firebase\JWT\JWT;

const AUTH_ACCESS_TTL         = 8 * 60 * 60;        // seconds, access token lifetime
const AUTH_REFRESH_WINDOW     = 30 * 24 * 60 * 60;  // an expired token can still be refreshed this long after `exp` ...
const AUTH_SESSION_MAX_AGE    = 30 * 24 * 60 * 60;  // ... but never later than this after the real login (`ses`)
// Token types (A1-010). Both are signed with the same key, so the audience is what keeps a password-reset token from being
// used as a session token and the other way round. Tokens issued before this change have no `aud` and count as access tokens.
const AUTH_AUD_ACCESS         = 'raki-access';
const AUTH_AUD_RESET          = 'raki-reset';
// bcrypt only looks at the first 72 bytes; refuse longer passwords instead of silently truncating them (A1-014).
const AUTH_PASSWORD_MIN_BYTES = 8;
const AUTH_PASSWORD_MAX_BYTES = 72;

/**
 * Builds and signs an access token. $sessionStart is the original login time; omit it for a fresh login.
 * Returns [jwt, payload].
 */
function authIssueToken(string $username, ?string $companyId, ?string $role, ?int $sessionStart = null, ?string $userId = null, ?string $sessionId = null): array {
    $now = time();
    $payload = [
        'iat'        => $now,
        'exp'        => $now + AUTH_ACCESS_TTL,
        'aud'        => AUTH_AUD_ACCESS,
        'username'   => $username,
        // user_id pins the token to the account, not to the name: a user renamed (profile.php) or deleted, whose username is later
        // taken by somebody else, must not leave a token that works as the new owner (A1-009, A1-028).
        'uid'        => $userId,
        'company_id' => $companyId,
        'role'       => $role,
        'ses'        => $sessionStart ?? $now,
        // One id per real login, kept by refresh, so logout can end this session and no other (D1-006).
        'sid'        => $sessionId ?? bin2hex(random_bytes(16)),
    ];
    return [JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256'), $payload];
}

/** The session a token belongs to. Tokens issued before `sid` existed are identified by account and login time. */
function authSessionId(object $decoded): string {
    return (string)($decoded->sid ?? hash('sha256', ($decoded->username ?? '') . '|' . ($decoded->ses ?? $decoded->iat ?? 0)));
}

/** A missing session_revoked table (migration 027 not applied) is tolerated and logged; any other database error is not. */
function authSessionTableMissing(mysqli_sql_exception $e): void {
    if ((int)$e->getCode() !== 1146) {
        throw $e;
    }
    error_log('auth: session_revoked missing, logout does not revoke (run migrations/027_session_revoked.sql)');
}

/** Ends one session (logout). False when the table is missing. */
function authRevokeSession(mysqli $conn, string $schema, object $decoded): bool {
    $sid = authSessionId($decoded);
    $username = (string)$decoded->username;
    $now = date('Y-m-d H:i:s');
    try {
        $stmt = $conn->prepare("INSERT IGNORE INTO {$schema}.session_revoked (sid, username, revoked_at) VALUES (?, ?, ?)");
        $stmt->bind_param('sss', $sid, $username, $now);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (mysqli_sql_exception $e) {
        authSessionTableMissing($e);
        return false;
    }
}

/** True when this session was logged out. */
function authSessionRevoked(mysqli $conn, string $schema, object $decoded): bool {
    $sid = authSessionId($decoded);
    try {
        $stmt = $conn->prepare("SELECT 1 FROM {$schema}.session_revoked WHERE sid = ?");
        $stmt->bind_param('s', $sid);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $found;
    } catch (mysqli_sql_exception $e) {
        authSessionTableMissing($e);
        return false;
    }
}

/** True when the column from migration 013 exists in this database (memoised per request). */
function authRevocationAvailable(mysqli $conn): bool {
    static $available = null;
    if ($available !== null) {
        return $available;
    }
    try {
        $core = MOVIRA_CORE_SCHEMA;
        $res = $conn->query("SELECT session_valid_after FROM {$core}.app_user LIMIT 0");
        $available = $res !== false;
    } catch (mysqli_sql_exception $e) {
        error_log('auth: app_user.session_valid_after missing, token revocation is OFF (run migrations/013_session_revocation.sql)');
        $available = false;
    }
    return $available;
}

/** Kills every token this user holds that was issued before now. Call after a password reset/change. */
function authRevokeSessions(mysqli $conn, string $username): void {
    if (!authRevocationAvailable($conn)) {
        return;
    }
    $core  = MOVIRA_CORE_SCHEMA;
    $appId = ACCOUNT_RAKI_APP_ID;
    $now   = time();
    $stmt = $conn->prepare("UPDATE {$core}.app_user SET session_valid_after = ? WHERE username = ? AND app_id = ?");
    $stmt->bind_param('iss', $now, $username, $appId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Account row used by every auth check, or null when the user does not exist:
 * [user_id, account_status, app_role_id, company_id, session_valid_after|null]. Role and company come from here, not from the token,
 * so a demoted or moved user loses the old rights on the very next request (A1-009).
 */
function authLoadAccount(mysqli $conn, string $username): ?array {
    $core  = MOVIRA_CORE_SCHEMA;
    $appId = ACCOUNT_RAKI_APP_ID;
    $cols  = 'user_id, account_status, app_role_id, company_id, ' . (authRevocationAvailable($conn) ? 'session_valid_after' : 'NULL AS session_valid_after');
    $stmt = $conn->prepare("SELECT $cols FROM {$core}.app_user WHERE username = ? AND app_id = ? LIMIT 1");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** True when the token was issued at or before the user's last revocation. */
function authTokenRevoked(object $decoded, ?array $account): bool {
    $after = $account['session_valid_after'] ?? null;
    if ($after === null || $after === '') {
        return false;
    }
    return (int)($decoded->iat ?? 0) <= (int)$after;
}

/**
 * Verifies the signature and returns the payload of a token that may already be expired.
 * php-jwt checks the signature before `exp`, so the payload carried by ExpiredException is authentic.
 * (No more global JWT::$leeway juggling.)
 */
function authDecodeAllowExpired(string $token): object {
    try {
        return JWT::decode($token, new Firebase\JWT\Key($_ENV['JWT_SECRET'], 'HS256'));
    } catch (Firebase\JWT\ExpiredException $e) {
        return $e->getPayload();
    }
}

/** True when the token is a session token: not a reset token, and (if it names an audience at all) raki-access. */
function authIsAccessToken(object $decoded): bool {
    if (isset($decoded->purpose)) {
        return false;
    }
    return !isset($decoded->aud) || $decoded->aud === AUTH_AUD_ACCESS;
}

// --- Session cookie (D1-006) ------------------------------------------------------------------------------------------
// The dashboard keeps its token in an HttpOnly cookie, so script on the page cannot read it. It asks for that with the header
// `X-Raki-Auth: cookie`; such answers carry no token in the body. Clients without the header (Bearer) work as before.
// The same header is the CSRF guard: a browser only lets another origin send it after a CORS preflight, which only the
// origins in CORS_ALLOWED_ORIGINS pass. A cookie without the header is ignored.
const AUTH_COOKIE = 'raki_session';

function authCookieMode(array $headers): bool {
    return ($headers['x-raki-auth'] ?? '') === 'cookie';
}

/**
 * The token of a request: the Bearer header, else the cookie (cookie mode, and not from a foreign origin).
 * $headers has lower-case names. Returns null when there is none.
 */
function authRequestToken(array $headers, array $cookies, string $origin, array $allowedOrigins): ?string {
    $header = (string)($headers['authorization'] ?? '');
    if (str_starts_with($header, 'Bearer ')) {
        return substr($header, 7);
    }
    $cookie = $cookies[AUTH_COOKIE] ?? null;
    if (!authCookieMode($headers) || !is_string($cookie) || $cookie === '') {
        return null;
    }
    if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
        return null;
    }
    return $cookie;
}

/** Host-only cookie, limited to the API path (AUTH_COOKIE_PATH). $expires = 0 is not used: 1 deletes it. */
function authWriteCookie(string $value, int $expires): void {
    $production = APP_ENV === 'production';
    setcookie(AUTH_COOKIE, $value, [
        'expires'  => $expires,
        'path'     => $_ENV['AUTH_COOKIE_PATH'] ?? ($production ? '/raki-api/' : '/'),
        'secure'   => $production || !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function authClearCookie(): void {
    authWriteCookie('', 1);
}

/**
 * The session part of a login/refresh answer. Cookie mode: the token goes into the cookie only. The cookie lives as long as
 * the session can (not the 8 h token), because an expired token is still needed to refresh.
 */
function authSessionData(array $headers, string $jwt, array $payload): array {
    $data = ['expires_in' => $payload['exp'], 'user' => $payload];
    if (!authCookieMode($headers)) {
        return ['token' => $jwt] + $data;
    }
    authWriteCookie($jwt, (int)$payload['ses'] + AUTH_SESSION_MAX_AGE);
    return $data;
}

// --- Passwords (A1-014) -------------------------------------------------------------------------------------------------
// Passwords are hashed exactly as typed. Until this change every path ran them through mysqli_real_escape_string() first,
// which changed what was hashed whenever the password held \ ' " or a newline, and made the hashes in the shared app_user
// table incompatible with the sibling apps. Old hashes are still accepted and are rewritten as soon as their owner logs in.

/** Why a password may not be set, or null when it is fine. Shown to the user as-is. */
function authPasswordPolicyError(string $password): ?string {
    $bytes = strlen($password);
    if ($bytes < AUTH_PASSWORD_MIN_BYTES) {
        return 'Password minimal ' . AUTH_PASSWORD_MIN_BYTES . ' karakter.';
    }
    if ($bytes > AUTH_PASSWORD_MAX_BYTES) {
        return 'Password maksimal ' . AUTH_PASSWORD_MAX_BYTES . ' karakter.';
    }
    return null;
}

function authPasswordHash(string $raw): string {
    return password_hash($raw, PASSWORD_DEFAULT);
}

/**
 * Checks $raw against a stored hash. Returns 'ok', 'upgrade' (valid, but the stored hash is a legacy one that should be rewritten
 * with authPasswordHash()), or 'fail'. A missing hash is always 'fail' and still costs one bcrypt round, so the answer time does not
 * reveal whether the user exists (A1-013).
 */
function authPasswordCheck(mysqli $conn, string $raw, ?string $hash): string {
    static $dummy = null;
    if ($hash === null || $hash === '') {
        $dummy ??= password_hash('raki-dummy-password', PASSWORD_DEFAULT);
        password_verify($raw, $dummy);
        return 'fail';
    }
    if (password_verify($raw, $hash)) {
        return password_needs_rehash($hash, PASSWORD_DEFAULT) ? 'upgrade' : 'ok';
    }
    $escaped = $conn->real_escape_string($raw);
    if ($escaped !== $raw && password_verify($escaped, $hash)) {
        return 'upgrade';
    }
    return 'fail';
}

/** Rewrites the stored hash for a user whose password just verified through the legacy path. Never throws. */
function authUpgradePasswordHash(mysqli $conn, string $username, string $raw): void {
    try {
        $core  = MOVIRA_CORE_SCHEMA;
        $appId = ACCOUNT_RAKI_APP_ID;
        $hash  = authPasswordHash($raw);
        $stmt  = $conn->prepare("UPDATE {$core}.app_user SET password = ? WHERE username = ? AND app_id = ?");
        $stmt->bind_param('sss', $hash, $username, $appId);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('authUpgradePasswordHash: ' . $e->getMessage());
    }
}
