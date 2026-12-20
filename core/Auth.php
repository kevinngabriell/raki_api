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
function authIssueToken(string $username, ?string $companyId, ?string $role, ?int $sessionStart = null, ?string $userId = null): array {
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
    ];
    return [JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256'), $payload];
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
