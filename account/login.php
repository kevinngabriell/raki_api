<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

const LOGIN_MAX_FAILS_PER_USER = 5;
const LOGIN_MAX_FAILS_PER_IP   = 30;
const LOGIN_WINDOW_SECONDS     = 15 * 60;

/**
 * A1-027: a login refused because of a lockout is audited once per lockout window and subject, not once per request, so an attacker
 * hammering a locked account cannot flood the audit table. The "once" is the rate limiter itself (one allowed hit per window).
 */
function loginAuditLockout(mysqli $conn, string $username, int $byUser, int $byIp): void {
    if ($byUser <= 0 && $byIp <= 0) {
        return;
    }
    $scope = $byUser > 0 ? 'account' : 'IP';
    $subject = $byUser > 0 ? $username : getUserIP();
    if (RateLimiter::hit(RateLimiter::key('login_lock_audit_' . $scope, $subject), 1, LOGIN_WINDOW_SECONDS) === 0) {
        auditLog($conn, null, 'login.locked', 'user', mb_substr($username, 0, 100), null, null, 'locked by ' . $scope . ', retry after ' . max($byUser, $byIp) . 's');
    }
}

/** Counts one failed login against the account and the IP; answers 429 if that tipped it over. */
function loginRegisterFailure(mysqli $conn, string $username, string $userKey, string $ipKey): void {
    $a = RateLimiter::hit($userKey, LOGIN_MAX_FAILS_PER_USER, LOGIN_WINDOW_SECONDS);
    $b = RateLimiter::hit($ipKey, LOGIN_MAX_FAILS_PER_IP, LOGIN_WINDOW_SECONDS);
    if (random_int(1, 200) === 1) {
        RateLimiter::purge();
    }
    loginAuditLockout($conn, $username, $a, $b);
    RateLimiter::enforce(max($a, $b));
}

function login(array $input){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $conn = DB::conn();

    // Strings only: {"username": ["x"]} used to reach trim() and end as a 500 (A1-022).
    $username = bodyString($input, 'username');
    $password = is_string($input['password'] ?? null) ? $input['password'] : '';

    if ($username === '' || $password === '') {
        jsonResponse(422, 'Username and password are required');
    }
    if (strlen($username) > 100 || strlen($password) > 1024) {
        auditLog($conn, null, 'login.failed', 'user', mb_substr($username, 0, 100), null, null, 'input too long');
        jsonResponse(401, 'Invalid credentials');
    }

    // A1-004: lock out brute force per account (5 failures / 15 min) and per IP (30 failures / 15 min).
    $userKey = RateLimiter::key('login_user', $username);
    $ipKey   = RateLimiter::key('login_ip', getUserIP());
    $lockedUser = RateLimiter::blocked($userKey, LOGIN_MAX_FAILS_PER_USER, LOGIN_WINDOW_SECONDS);
    $lockedIp   = RateLimiter::blocked($ipKey, LOGIN_MAX_FAILS_PER_IP, LOGIN_WINDOW_SECONDS);
    loginAuditLockout($conn, $username, $lockedUser, $lockedIp);
    RateLimiter::enforce(max($lockedUser, $lockedIp));

    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt = $conn->prepare("SELECT user_id, username, password, company_id, app_role_id, account_status
                            FROM {$coreSchema}.app_user
                            WHERE username = ? AND app_id = ?
                            LIMIT 1");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // The hash check runs (against a dummy hash) even when the user does not exist, so the answer time does not tell (A1-013).
    $check = authPasswordCheck($conn, $password, $row['password'] ?? null);
    if ($row === null || $check === 'fail') {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 401,
            'endpoint'      => '/account/login.php',
            'method'        => 'POST',
            'error_message' => 'Invalid credentials',
            'user_identifier' => $username,
        ]);
        // A1-027: failed logins go to the audit trail too (the reason stays server side; the response is the same either way).
        auditLog($conn, null, 'login.failed', 'user', mb_substr($username, 0, 100), null, null, $row === null ? 'unknown username' : 'wrong password');
        loginRegisterFailure($conn, $username, $userKey, $ipKey);
        jsonResponse(401, 'Invalid credentials');
    }
    RateLimiter::clear($userKey);

    // The password was stored in the old escaped form (or with an outdated cost): rewrite it as the raw password's hash (A1-014).
    if ($check === 'upgrade') {
        authUpgradePasswordHash($conn, $row['username'], $password);
    }

    $blockedMessage = accountStatusBlockMessage($row['account_status'] ?? null, !empty($row['company_id']));
    if ($blockedMessage !== null) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 403,
            'endpoint'      => '/account/login.php',
            'method'        => 'POST',
            'error_message' => 'Login blocked, account_status=' . $row['account_status'],
            'user_identifier' => $username,
        ]);
        auditLog($conn, ['username' => $row['username'], 'role' => $row['app_role_id'], 'company_id' => $row['company_id']], 'login.blocked', 'user', (string)$row['user_id'], null, null, 'account_status=' . $row['account_status']);
        jsonResponse(403, $blockedMessage);
    }

    [$jwt, $payload] = authIssueToken($row['username'], $row['company_id'], $row['app_role_id'], null, $row['user_id']);

    RequestLogger::setActor([
        'username'   => $row['username'],
        'company_id' => $row['company_id'],
    ]);

    // A1-027: structured trail of successful logins (who, when, from which IP). Never throws.
    auditLog($conn, ['username' => $row['username'], 'role' => $row['app_role_id'], 'company_id' => $row['company_id']], 'login.success', 'user', (string)$row['user_id']);

    Response::success([
        'token' => $jwt,
        'expires_in' => $payload['exp'],
        'user' => $payload,
    ], null, 200, 'Login successful');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, 'Method Not Allowed');
}
login(readJsonBody());
