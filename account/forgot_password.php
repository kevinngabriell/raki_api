<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../notification/notification.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

const RESET_PASSWORD_PURPOSE = 'forgot_password';
const OTP_MAX_ATTEMPTS = ACCOUNT_RESET_OTP_MAX_ATTEMPTS;

// Looks the account up by username or by phone number (62…, matched against older un-normalized rows too).
// Returns the row, or null when there is none. More than one match on a phone number is ambiguous: 'ambiguous'.
function findResetAccount($conn, string $coreSchema, string $appId, string $username, string $phone)
{
    if ($username !== '') {
        $stmt = $conn->prepare("SELECT username, phone_number, phone_e164, identity_id, account_status, password FROM {$coreSchema}.app_user WHERE username = ? AND app_id = ? LIMIT 1");
        $stmt->bind_param('ss', $username, $appId);
    } else {
        $normalized = accountNormalizePhone($phone);
        if ($normalized === null) {
            return null;
        }
        [$a, $b, $c] = accountPhoneVariants($normalized);
        $stmt = $conn->prepare("SELECT username, phone_number, phone_e164, identity_id, account_status, password FROM {$coreSchema}.app_user
                                WHERE app_id = ? AND (phone_number IN (?, ?, ?) OR phone_e164 IN (?, ?, ?)) LIMIT 2");
        $stmt->bind_param('sssssss', $appId, $a, $b, $c, $a, $b, $c);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    if (!$result) {
        jsonResponse(500, 'Internal Server Error');
    }
    if ($result->num_rows > 1) {
        return 'ambiguous';
    }
    return $result->num_rows === 1 ? $result->fetch_assoc() : null;
}

/** An account that may receive / use a reset code: found, unambiguous, active and with a number on file. */
function resetEligibleAccount($user): bool
{
    return is_array($user)
        && accountResetBlockReason($user['account_status'] ?? null) === null
        && !empty($user['phone_number']);
}

/**
 * B1 / A1-013 / D2-005: ONE answer for every outcome (unknown account, pending, inactive, no number, ambiguous number, too soon,
 * 24 h cap, WhatsApp down), so the endpoint cannot be used to find out which usernames or numbers exist, or in what state.
 * Only what the caller typed comes back: their own username, or the last 3 digits of their own number. The WhatsApp message goes
 * out after the response is flushed (php-fpm), which also keeps the response time the same whether or not a code was sent.
 */
function resetRequestAnswer(string $username, string $phone): never
{
    $normalized = $phone !== '' ? accountNormalizePhone($phone) : null;
    jsonResponse(200, 'Jika akun terdaftar, kode OTP dikirim ke WhatsApp-nya', [
        'username'       => $username,
        'masked_phone'   => $normalized !== null ? accountMaskPhoneTail($normalized) : null,
        'otp_expires_in' => ACCOUNT_RESET_OTP_TTL_SECONDS,
        'resend_in'      => ACCOUNT_RESET_RESEND_SECONDS,
    ]);
}

function requestPasswordResetOTP($conn, array $input)
{
    $conn = DB::conn();
    $appId = ACCOUNT_RAKI_APP_ID;
    $purpose = RESET_PASSWORD_PURPOSE;
    $coreSchema = MOVIRA_CORE_SCHEMA;

    // Either field, never both.
    $typedUsername = bodyString($input, 'username');
    $typedPhone    = bodyString($input, 'phone_number');

    // A1-004: each request sends a WhatsApp message; also stops username/phone enumeration at speed.
    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('reset_request_ip', getUserIP()), 10, 3600));

    if ($typedUsername === '' && $typedPhone === '') {
        jsonResponse(422, 'Username or phone_number is required');
    }
    if ($typedUsername !== '' && $typedPhone !== '') {
        jsonResponse(422, 'Send either username or phone_number, not both');
    }
    if ($typedPhone !== '' && accountNormalizePhone($typedPhone) === null) {
        // About the input only (not about any account): a malformed number can never match anything.
        jsonResponse(422, 'phone_number is not a valid WhatsApp number');
    }

    $user = findResetAccount($conn, $coreSchema, $appId, $typedUsername, $typedPhone);
    if (!resetEligibleAccount($user)) {
        resetRequestAnswer($typedUsername, $typedPhone);
    }

    $phone_number = $user['phone_number'];
    $username = $user['username'];
    $identifier = $user['phone_e164'] ?: $phone_number;
    $identityId = $user['identity_id'];

    // Per-number 24 h cap (WhatsApp cost).
    $stmt = $conn->prepare("SELECT COUNT(*) AS total_requests
                            FROM {$coreSchema}.otp_codes
                            WHERE identifier = ? AND purpose = ?
                            AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $lockData = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ((int)($lockData['total_requests'] ?? 0) >= 10) {
        resetRequestAnswer($typedUsername, $typedPhone);
    }

    $otp       = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otp_id    = 'otp_' . bin2hex(random_bytes(10));
    $expire_at = date('Y-m-d H:i:s', time() + ACCOUNT_RESET_OTP_TTL_SECONDS);

    $otpHash     = otpHash($otp);
    $channel     = 'whatsapp';
    $ip          = getUserIP();
    $maxAttempts = OTP_MAX_ATTEMPTS;
    $cooldown    = ACCOUNT_RESET_RESEND_SECONDS;

    // Cooldown check + insert in one statement, so a burst of parallel requests cannot all pass it (A1-012).
    $stmt = $conn->prepare("INSERT INTO {$coreSchema}.otp_codes (otp_id, identity_id, identifier, channel, purpose, otp_hash, expire_at, attempt_count, max_attempts, ip_address, created_at)
                            SELECT ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, NOW() FROM DUAL
                            WHERE NOT EXISTS (SELECT 1 FROM {$coreSchema}.otp_codes
                                              WHERE identifier = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND))");
    $stmt->bind_param('sssssssisssi', $otp_id, $identityId, $identifier, $channel, $purpose, $otpHash, $expire_at, $maxAttempts, $ip, $identifier, $purpose, $cooldown);
    $stmt->execute();
    $created = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$created) {
        resetRequestAnswer($typedUsername, $typedPhone);   // inside the resend cooldown: the earlier code is still valid
    }

    $text = "Kode OTP Reset Password RAKI Anda: $otp\nBerlaku selama 5 menit.\nJangan bagikan kode ini kepada siapapun.";

    // Send after the answer is out. Under `php -S` (no fastcgi_finish_request) it simply runs last.
    register_shutdown_function(static function () use ($conn, $coreSchema, $otp_id, $phone_number, $username, $text): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            $sent = sendWhatsAppText($phone_number, $text);
        } catch (Throwable $e) {
            $sent = ['error' => $e->getMessage()];
        }

        if (empty($sent['success'])) {
            // Nothing reached the user, so don't make them wait out the resend timer for a code they never got.
            $stmt = $conn->prepare("DELETE FROM {$coreSchema}.otp_codes WHERE otp_id = ?");
            $stmt->bind_param('s', $otp_id);
            $stmt->execute();
            $stmt->close();

            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 502,
                'endpoint'      => '/account/forgot_password.php',
                'method'        => 'POST',
                'error_message' => 'WhatsApp send failed: ' . ($sent['error'] ?? ('HTTP ' . ($sent['httpCode'] ?? '?'))),
                'user_identifier' => $username,
            ]);
        }
    });

    // The new code is valid from here on; retire the older ones (an earlier request must not be able to cancel a code you just got, A1-012).
    $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET used_at = NOW() WHERE identifier = ? AND purpose = ? AND used_at IS NULL AND otp_id <> ?");
    $stmt->bind_param('sss', $identifier, $purpose, $otp_id);
    $stmt->execute();
    $stmt->close();

    resetRequestAnswer($typedUsername, $typedPhone);
}

/** The one answer for a wrong, unknown, expired or unusable code (B1): nothing says which of those it was. */
function resetInvalidOtp(): never
{
    jsonResponse(422, 'Invalid OTP', ['field' => 'otp']);
}

function resetTooManyAttempts(): never
{
    jsonResponse(429, 'Too many failed OTP attempts. Please request a new OTP.', ['reason' => 'too_many_attempts']);
}

function verifyPasswordResetOTP($conn, array $input)
{
    $conn = DB::conn();
    $appId = ACCOUNT_RAKI_APP_ID;
    $purpose = RESET_PASSWORD_PURPOSE;
    $coreSchema = MOVIRA_CORE_SCHEMA;

    // Same two ways to say who you are as the request step: username, or the WhatsApp number the code went to.
    $typedUsername = bodyString($input, 'username');
    $typedPhone    = bodyString($input, 'phone_number');
    $otp           = is_string($input['otp'] ?? null) || is_int($input['otp'] ?? null) ? (string)$input['otp'] : '';

    if (($typedUsername === '' && $typedPhone === '') || $otp === '') {
        jsonResponse(422, 'Username or phone_number, and OTP are required');
    }
    if ($typedUsername !== '' && $typedPhone !== '') {
        jsonResponse(422, 'Send either username or phone_number, not both');
    }
    $subject = $typedUsername !== '' ? $typedUsername : (accountNormalizePhone($typedPhone) ?? $typedPhone);

    // A1-004: guesses are limited per OTP (below), per account across OTPs, and per IP.
    RateLimiter::enforce(max(
        RateLimiter::hit(RateLimiter::key('reset_verify_user', $subject), 15, 900),
        RateLimiter::hit(RateLimiter::key('reset_verify_ip', getUserIP()), 40, 900)
    ));

    $user = findResetAccount($conn, $coreSchema, $appId, $typedUsername, $typedPhone);

    if (!resetEligibleAccount($user)) {
        // No such account (or one that can never have been sent a code). Behave like a real account whose code is being guessed:
        // 422 for the first wrong tries, 429 once the third is used, so the two cannot be told apart by guessing.
        $ghostLeft = RateLimiter::hit(RateLimiter::key('reset_verify_ghost', $subject), ACCOUNT_RESET_OTP_MAX_ATTEMPTS - 1, ACCOUNT_RESET_OTP_TTL_SECONDS);
        $ghostLeft > 0 ? resetTooManyAttempts() : resetInvalidOtp();
    }

    $username   = $user['username'];
    $identifier = $user['phone_e164'] ?: $user['phone_number'];

    $stmt = $conn->prepare("SELECT otp_id, otp_hash, expire_at, attempt_count
                            FROM {$coreSchema}.otp_codes
                            WHERE identifier = ? AND purpose = ? AND used_at IS NULL
                            ORDER BY created_at DESC LIMIT 1");
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $otp_result = $stmt->get_result();
    $stmt->close();

    if (!$otp_result || $otp_result->num_rows !== 1) {
        resetInvalidOtp();
    }

    $otp_row = $otp_result->fetch_assoc();
    $maxAttempts = ACCOUNT_RESET_OTP_MAX_ATTEMPTS;

    if ((int)$otp_row['attempt_count'] >= $maxAttempts) {
        burnResetOtp($conn, $coreSchema, $otp_row['otp_id']);
        resetTooManyAttempts();
    }

    if (strtotime($otp_row['expire_at']) < time()) {
        resetInvalidOtp();   // the client already counts the 5 minutes down; the server does not need to say "expired"
    }

    // Claim the attempt atomically BEFORE comparing (A1-011): concurrent guesses cannot all slip under the limit, and the counter
    // can no longer be overwritten with a stale value.
    $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET attempt_count = attempt_count + 1 WHERE otp_id = ? AND used_at IS NULL AND attempt_count < ?");
    $stmt->bind_param('si', $otp_row['otp_id'], $maxAttempts);
    $stmt->execute();
    $claimed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$claimed) {
        burnResetOtp($conn, $coreSchema, $otp_row['otp_id']);
        resetTooManyAttempts();
    }
    $attempts = (int)$otp_row['attempt_count'] + 1;

    if (!hash_equals($otp_row['otp_hash'], otpHash($otp))) {
        if ($attempts >= $maxAttempts) {
            // Last allowed wrong code: burn it, a new one must be requested.
            burnResetOtp($conn, $coreSchema, $otp_row['otp_id']);
            resetTooManyAttempts();
        }
        resetInvalidOtp();
    }

    burnResetOtp($conn, $coreSchema, $otp_row['otp_id']);

    $issuedAt       = time();
    $expirationTime = $issuedAt + 10 * 60;

    // Typed (aud = raki-reset, so it is useless as a session token, A1-010) and single use: `pv` fingerprints the password
    // hash it was issued against, so the moment the password changes the token stops matching.
    $payload = [
        'iat'      => $issuedAt,
        'exp'      => $expirationTime,
        'aud'      => AUTH_AUD_RESET,
        'purpose'  => RESET_PASSWORD_PURPOSE,
        'username' => $username,
        'pv'       => resetPasswordFingerprint((string)$user['password']),
    ];

    $resetToken = JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256');

    // The username is only revealed here, to someone who has just proved they hold the account's WhatsApp (step 3 shows it).
    jsonResponse(200, 'OTP verified', [
        'reset_token' => $resetToken,
        'expires_in'  => $expirationTime,
        'username'    => $username,
    ]);
}

/** Short fingerprint of a password hash; changes whenever the password does. */
function resetPasswordFingerprint(string $passwordHash): string
{
    return substr(hash_hmac('sha256', $passwordHash, (string)$_ENV['JWT_SECRET']), 0, 24);
}

function burnResetOtp($conn, string $coreSchema, string $otpId): void
{
    $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET used_at = NOW() WHERE otp_id = ? LIMIT 1");
    $stmt->bind_param('s', $otpId);
    $stmt->execute();
    $stmt->close();
}

function resetPassword($conn, array $input)
{
    $conn = DB::conn();
    $appId = ACCOUNT_RAKI_APP_ID;
    $coreSchema = MOVIRA_CORE_SCHEMA;

    $resetToken  = is_string($input['reset_token'] ?? null) ? $input['reset_token'] : '';
    $newPassword = is_string($input['new_password'] ?? null) ? $input['new_password'] : '';

    if ($resetToken === '' || $newPassword === '') {
        jsonResponse(422, 'Reset token and new password are required');
    }

    if (($policy = authPasswordPolicyError($newPassword)) !== null) {
        jsonResponse(422, $policy, ['field' => 'new_password', 'reason' => strlen($newPassword) < AUTH_PASSWORD_MIN_BYTES ? 'too_short' : 'too_long']);
    }

    if (accountIsBlockedPassword($newPassword)) {
        jsonResponse(422, 'Password ini tidak boleh dipakai. Buat password lain.', ['field' => 'new_password', 'reason' => 'blocked_password']);
    }

    try {
        $decoded = JWT::decode($resetToken, new Key($_ENV['JWT_SECRET'], 'HS256'));
    } catch (Exception $e) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 401,
            'endpoint'      => '/account/forgot_password.php',
            'method'        => 'PATCH',
            'error_message' => 'Invalid or expired reset token',
        ]);
        jsonResponse(401, 'Invalid or expired reset token');
    }

    if (($decoded->purpose ?? null) !== RESET_PASSWORD_PURPOSE || ($decoded->aud ?? null) !== AUTH_AUD_RESET
        || empty($decoded->username) || !is_string($decoded->username)) {
        jsonResponse(401, 'Invalid reset token');
    }

    $username = $decoded->username;

    $stmt = $conn->prepare("SELECT password, account_status FROM {$coreSchema}.app_user WHERE username = ? AND app_id = ? LIMIT 1");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // The token is bound to the password it was issued against: used once, or the password changed some other way = dead.
    if (!$current || !hash_equals(resetPasswordFingerprint((string)$current['password']), (string)($decoded->pv ?? ''))) {
        jsonResponse(401, 'Invalid reset token');
    }

    $blockReason = accountResetBlockReason($current['account_status'] ?? null);
    if ($blockReason !== null) {
        jsonResponse(403, 'Akun ini tidak bisa mengatur ulang password.', ['reason' => $blockReason]);
    }

    if (authPasswordCheck($conn, $newPassword, (string)$current['password']) !== 'fail') {
        jsonResponse(409, 'Password baru tidak boleh sama dengan password lama.', ['field' => 'new_password', 'reason' => 'same_as_old']);
    }

    $hashedPassword = authPasswordHash($newPassword);

    // Compare-and-set on the old hash: two parallel requests with the same token cannot both win.
    $oldHash = (string)$current['password'];
    $stmt = $conn->prepare("UPDATE {$coreSchema}.app_user SET password = ? WHERE username = ? AND app_id = ? AND password = ?");
    $stmt->bind_param('ssss', $hashedPassword, $username, $appId, $oldHash);
    $stmt->execute();
    $changed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$changed) {
        jsonResponse(401, 'Invalid reset token');
    }

    // A1-005: every token issued before this moment (a stolen phone, an old tablet) stops working now.
    authRevokeSessions($conn, $username);
    auditLog($conn, ['username' => $username], 'password.reset', 'user', $username, null, null, 'via WhatsApp OTP');

    jsonResponse(200, 'Password has been reset, please log in with your new password');
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'POST':
        requestPasswordResetOTP(DB::conn(), readJsonBody());
        break;
    case 'PUT':
        verifyPasswordResetOTP(DB::conn(), readJsonBody());
        break;
    case 'PATCH':
        resetPassword(DB::conn(), readJsonBody());
        break;
    default:
        jsonResponse(405, 'Method Not Allowed');
}
