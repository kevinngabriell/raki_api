<?php

// POST /account/sso.php   Body: { "assertion": "<from Movira Core POST /auth/sso/assertion>" }
//
// Single sign-on entry. Replaces typing a password: Movira Core already authenticated the person.
// Issues the SAME token as account/login.php (same claims, same 8 h lifetime) and applies the
// same account-status rules, so nothing else in this API changes.
// See movira_api/docs/SSO_Implementation_Notes.md.

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';
require_once '../sso/MoviraSso.php';

function sso_login($conn, array $input){
    $conn = DB::conn();

    $assertion = bodyString($input, 'assertion');
    if ($assertion === '') {
        jsonResponse(422, 'assertion is required');
    }

    $coreSchema = MOVIRA_CORE_SCHEMA;

    try {
        $claims = movira_sso_verify($assertion, ACCOUNT_RAKI_APP_ID);
        movira_sso_consume_jti($conn, $coreSchema, $claims);
        $row    = movira_sso_load_user($conn, $coreSchema, $claims);
    } catch (MoviraSsoException $e) {
        // A failing logger must never change the verdict (401 must not become 500).
        try {
            logApiError($conn, [
                'error_level'   => $e->httpStatus() >= 500 ? 'error' : 'warning',
                'http_status'   => $e->httpStatus(),
                'endpoint'      => '/account/sso.php',
                'method'        => 'POST',
                'error_message' => 'SSO rejected: ' . $e->getMessage(),
                'user_identifier' => null,
                'company_id'      => null,
            ]);
        } catch (Throwable $logError) {
            error_log('[sso] could not write api error log: ' . $logError->getMessage());
        }
        jsonResponse($e->httpStatus(), $e->getMessage());
    }

    // Same gate as login.php (the allowlist in accountStatusBlockMessage() and movira_sso_load_user() agree: only 'verified').
    // Note: the assertion's jti is consumed before the user is loaded, so an assertion burns even when the account is then
    // refused. That is the safe order (a replay can never win); a user simply asks Movira Core for a new assertion.
    $blockedMessage = accountStatusBlockMessage($row['account_status'] ?? null, !empty($row['company_id']));
    if ($blockedMessage !== null) {
        jsonResponse(403, $blockedMessage);
    }

    [$jwt, $payload] = authIssueToken($row['username'], $row['company_id'], $row['app_role_id'], null, $row['user_id']);
    $expirationTime = $payload['exp'];

    RequestLogger::setActor([
        'username'   => $row['username'],
        'company_id' => $row['company_id'],
    ]);

    Response::success([
        'token' => $jwt,
        'expires_in' => $expirationTime,
        'user' => $payload,
    ], null, 200, 'Login successful');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, 'Method Not Allowed');
}
sso_login(DB::conn(), readJsonBody());
