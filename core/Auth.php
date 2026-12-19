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

/**
 * Builds and signs an access token. $sessionStart is the original login time; omit it for a fresh login.
 * Returns [jwt, payload].
 */
function authIssueToken(string $username, ?string $companyId, ?string $role, ?int $sessionStart = null): array {
    $now = time();
    $payload = [
        'iat'        => $now,
        'exp'        => $now + AUTH_ACCESS_TTL,
        'username'   => $username,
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

/** Account row used by every auth check: [account_status, session_valid_after|null], or null when the user does not exist. */
function authLoadAccount(mysqli $conn, string $username): ?array {
    $core  = MOVIRA_CORE_SCHEMA;
    $appId = ACCOUNT_RAKI_APP_ID;
    $cols  = authRevocationAvailable($conn) ? 'account_status, session_valid_after' : 'account_status, NULL AS session_valid_after';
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
