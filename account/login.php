<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

use Firebase\JWT\JWT;

const RAKI_APP_ID = '06660e87-37e7-491b-92c3-c772130eb57c';
const LOGIN_MAX_FAILS_PER_USER = 5;
const LOGIN_MAX_FAILS_PER_IP   = 30;
const LOGIN_WINDOW_SECONDS     = 15 * 60;

/** Counts one failed login against the account and the IP; answers 429 if that tipped it over. */
function loginRegisterFailure(string $userKey, string $ipKey): void {
    $a = RateLimiter::hit($userKey, LOGIN_MAX_FAILS_PER_USER, LOGIN_WINDOW_SECONDS);
    $b = RateLimiter::hit($ipKey, LOGIN_MAX_FAILS_PER_IP, LOGIN_WINDOW_SECONDS);
    if (random_int(1, 200) === 1) {
        RateLimiter::purge();
    }
    RateLimiter::enforce(max($a, $b));
}

function login($conn, $input){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $conn = DB::conn();

    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';

    if ($username === '' || $password === '') {
        jsonResponse(400, 'Username and password are required');
    }

    // A1-004: lock out brute force per account (5 failures / 15 min) and per IP (30 failures / 15 min).
    $userKey = RateLimiter::key('login_user', $username);
    $ipKey   = RateLimiter::key('login_ip', getUserIP());
    RateLimiter::enforce(max(
        RateLimiter::blocked($userKey, LOGIN_MAX_FAILS_PER_USER, LOGIN_WINDOW_SECONDS),
        RateLimiter::blocked($ipKey, LOGIN_MAX_FAILS_PER_IP, LOGIN_WINDOW_SECONDS)
    ));

    $appId = RAKI_APP_ID;
    $stmt = $conn->prepare("SELECT user_id, username, password, company_id, app_role_id, account_status
                            FROM {$coreSchema}.app_user
                            WHERE username = ? AND app_id = ?");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $user_result = $stmt->get_result();
    $stmt->close();

    if (!$user_result) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/account/login.php',
            'method'        => 'POST',
            'error_message' => 'DB query failed',
            'user_identifier' => $username,
        ]);
        jsonResponse(500, 'Internal Server Error');
    }

    if ($user_result->num_rows !== 1) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 401,
            'endpoint'      => '/account/login.php',
            'method'        => 'POST',
            'error_message' => 'Invalid credentials',
            'user_identifier' => $username,
        ]);
        loginRegisterFailure($userKey, $ipKey);
        jsonResponse(401, 'Invalid credentials');
    }

    $row = $user_result->fetch_assoc();

    $escapedPassword = mysqli_real_escape_string($conn, $password);
    if (!password_verify($escapedPassword, $row['password'])) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 401,
            'endpoint'      => '/account/login.php',
            'method'        => 'POST',
            'error_message' => 'Invalid credentials',
            'user_identifier' => $username,
        ]);
        loginRegisterFailure($userKey, $ipKey);
        jsonResponse(401, 'Invalid credentials');
    }
    RateLimiter::clear($userKey);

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
        jsonResponse(403, $blockedMessage);
    }

    $company_id = $row['company_id'];
    $role = $row['app_role_id'];

    [$jwt, $payload] = authIssueToken($username, $company_id, $role);
    $expirationTime = $payload['exp'];

    RequestLogger::setActor([
        'username'   => $username,
        'company_id' => $company_id,
    ]);

    Response::success([
        'token' => $jwt,
        'expires_in' => $expirationTime,
        'user' => $payload,
    ], null, 200, 'Login successful');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn = DB::conn();

    switch($method){
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            login($conn, $input);
            break;
        default:
            logApiError($conn, [
                'error_level'   => 'warning',
                'http_status'   => 405,
                'endpoint'      => '/account/login.php',
                'method'        => $method,
                'error_message' => 'Method Not Allowed',
            ]);
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Exception $e){
    $conn = DB::conn();

    logApiError($conn, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/account/login.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
    ]);

    jsonResponse(500, 'Internal Server Error');
}

?>
