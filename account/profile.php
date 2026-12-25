<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';
require_once __DIR__ . '/../notification/notification.php';   // sendWhatsAppText


// otp_codes.purpose is an ENUM shared with the other Movira apps; 'change_contact' is the value meant for this.
const PROFILE_PHONE_OTP_PURPOSE = 'change_contact';

/**
 * B2 / A1-028: a new phone number is only saved once its owner has shown a code sent to THAT number over WhatsApp.
 * Step 1 (PATCH with phone_number, no phone_otp): validate, send the code to the new number, change nothing about the phone.
 * Step 2 (PATCH with phone_number + phone_otp): the code is checked and the number is saved.
 * The caller is logged in and has just given the password, so the answers here may be specific (unlike forgot_password.php).
 */
function profilePhoneOtpRequest(mysqli $conn, array $current, string $newPhone): array
{
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $purpose    = PROFILE_PHONE_OTP_PURPOSE;
    $identifier = '+' . $newPhone;
    $username   = (string)$current['username'];

    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('profile_phone_otp_user', $username), 5, 3600));

    $stmt = $conn->prepare("SELECT COUNT(*) AS n FROM {$coreSchema}.otp_codes WHERE identifier = ? AND purpose = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_assoc()['n'] ?? 0);
    $stmt->close();
    if ($n >= 10) {
        jsonResponse(429, 'Terlalu banyak permintaan kode ke nomor HP ini. Coba lagi besok.', ['field' => 'phone_number', 'reason' => 'too_many_requests']);
    }

    $otp      = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $otpId    = 'otp_' . bin2hex(random_bytes(10));
    $expireAt = date('Y-m-d H:i:s', time() + ACCOUNT_RESET_OTP_TTL_SECONDS);
    $otpHash  = otpHash($otp);
    $channel  = 'whatsapp';
    $ip       = getUserIP();
    $max      = ACCOUNT_RESET_OTP_MAX_ATTEMPTS;
    $cooldown = ACCOUNT_RESET_RESEND_SECONDS;
    $identity = $current['identity_id'] ?? null;

    $stmt = $conn->prepare("INSERT INTO {$coreSchema}.otp_codes (otp_id, identity_id, identifier, channel, purpose, otp_hash, expire_at, attempt_count, max_attempts, ip_address, created_at)
                            SELECT ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, NOW() FROM DUAL
                            WHERE NOT EXISTS (SELECT 1 FROM {$coreSchema}.otp_codes
                                              WHERE identifier = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND))");
    $stmt->bind_param('sssssssisssi', $otpId, $identity, $identifier, $channel, $purpose, $otpHash, $expireAt, $max, $ip, $identifier, $purpose, $cooldown);
    $stmt->execute();
    $created = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$created) {
        jsonResponse(429, 'Tunggu 2–3 menit sebelum meminta kode baru ke nomor HP ini', ['field' => 'phone_number', 'reason' => 'too_soon', 'retry_in' => $cooldown]);
    }

    $text = "Kode verifikasi nomor WhatsApp baru RAKI Anda: $otp\nBerlaku selama 5 menit.\nJangan bagikan kode ini kepada siapapun.";
    register_shutdown_function(static function () use ($conn, $coreSchema, $otpId, $newPhone, $text, $username): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            $sent = sendWhatsAppText($newPhone, $text);
        } catch (Throwable $e) {
            $sent = ['error' => $e->getMessage()];
        }
        if (empty($sent['success'])) {
            // Nothing reached the number: free the cooldown so the user can ask again right away.
            $stmt = $conn->prepare("DELETE FROM {$coreSchema}.otp_codes WHERE otp_id = ?");
            $stmt->bind_param('s', $otpId);
            $stmt->execute();
            $stmt->close();
            logApiError($conn, [
                'error_level'     => 'error',
                'http_status'     => 502,
                'endpoint'        => '/account/profile.php',
                'method'          => 'PATCH',
                'error_message'   => 'WhatsApp send failed (new phone OTP): ' . ($sent['error'] ?? ('HTTP ' . ($sent['httpCode'] ?? '?'))),
                'user_identifier' => $username,
            ]);
        }
    });

    $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET used_at = NOW() WHERE identifier = ? AND purpose = ? AND used_at IS NULL AND otp_id <> ?");
    $stmt->bind_param('sss', $identifier, $purpose, $otpId);
    $stmt->execute();
    $stmt->close();

    return [
        'phone_otp_required' => true,
        'masked_phone'       => accountMaskPhoneTail($newPhone),
        'otp_expires_in'     => ACCOUNT_RESET_OTP_TTL_SECONDS,
        'resend_in'          => ACCOUNT_RESET_RESEND_SECONDS,
    ];
}

/** Answers 422/429 unless $otp is the live code that was sent to $newPhone for this user. Burns the code on success. */
function profilePhoneOtpVerify(mysqli $conn, array $current, string $newPhone, string $otp): void
{
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $purpose    = PROFILE_PHONE_OTP_PURPOSE;
    $identifier = '+' . $newPhone;
    $identity   = (string)($current['identity_id'] ?? '');
    $wrong      = static fn() => jsonResponse(422, 'Kode OTP nomor HP salah atau sudah kedaluwarsa', ['field' => 'phone_otp', 'reason' => 'invalid_otp']);

    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('profile_phone_verify_user', (string)$current['username']), 10, 900));

    $stmt = $conn->prepare("SELECT otp_id, otp_hash, expire_at, attempt_count FROM {$coreSchema}.otp_codes
                            WHERE identifier = ? AND purpose = ? AND used_at IS NULL AND (identity_id <=> NULLIF(?, ''))
                            ORDER BY created_at DESC LIMIT 1");
    $stmt->bind_param('sss', $identifier, $purpose, $identity);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $burn = function (string $id) use ($conn, $coreSchema): void {
        $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET used_at = NOW() WHERE otp_id = ? LIMIT 1");
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $stmt->close();
    };

    if (!$row || strtotime($row['expire_at']) < time()) {
        $wrong();
    }
    $max = ACCOUNT_RESET_OTP_MAX_ATTEMPTS;
    if ((int)$row['attempt_count'] >= $max) {
        $burn($row['otp_id']);
        jsonResponse(429, 'Terlalu banyak kode salah. Minta kode baru.', ['field' => 'phone_otp', 'reason' => 'too_many_attempts']);
    }

    // Claim the attempt before comparing, so parallel guesses cannot slip under the limit (same as forgot_password.php).
    $stmt = $conn->prepare("UPDATE {$coreSchema}.otp_codes SET attempt_count = attempt_count + 1 WHERE otp_id = ? AND used_at IS NULL AND attempt_count < ?");
    $stmt->bind_param('si', $row['otp_id'], $max);
    $stmt->execute();
    $claimed = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$claimed) {
        $burn($row['otp_id']);
        jsonResponse(429, 'Terlalu banyak kode salah. Minta kode baru.', ['field' => 'phone_otp', 'reason' => 'too_many_attempts']);
    }

    if (!hash_equals($row['otp_hash'], otpHash($otp))) {
        if ((int)$row['attempt_count'] + 1 >= $max) {
            $burn($row['otp_id']);
            jsonResponse(429, 'Terlalu banyak kode salah. Minta kode baru.', ['field' => 'phone_otp', 'reason' => 'too_many_attempts']);
        }
        $wrong();
    }
    $burn($row['otp_id']);
}

function getUserProfile($conn, $username) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $stmt = $conn->prepare("SELECT user_id, username, account_status, app_id, app_role_id, company_id,
                     phone_number, first_name, language, email, created_at, updated_at
                     FROM {$coreSchema}.app_user
                     WHERE username = ? AND app_id = ?
                     LIMIT 1");
    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    if (!$result) {
        jsonResponse(500, 'Internal Server Error');
    }

    if ($result->num_rows === 0) {
        jsonResponse(404, 'User not found');
    }

    $user = $result->fetch_assoc();

    jsonResponse(200, 'User profile', $user);
}

// PATCH: first_name, language change freely; username, email and phone_number need
// current_password. Only the fields sent are touched. A username change returns a fresh
// token, because the JWT (and created_by on sessions/transactions) carries the username.
function updateUserProfile($conn, $decoded, $input) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $tokenUsername = $decoded->username;

    $stmt = $conn->prepare("SELECT user_id, username, password, app_id, first_name, phone_number, email, language, identity_id
                            FROM {$coreSchema}.app_user
                            WHERE username = ? AND app_id = ?
                            LIMIT 1");
    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt->bind_param('ss', $tokenUsername, $appId);
    $stmt->execute();
    $current = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$current) {
        jsonResponse(404, 'User not found');
    }

    $validated = accountValidateProfileUpdate($input, $current);
    if (isset($validated['error'])) {
        jsonResponse(422, $validated['error'], ['field' => $validated['field'] ?? null]);
    }
    $changes = $validated['changes'];

    if ($validated['needs_password']) {
        $password = is_array($input) ? ($input['current_password'] ?? '') : '';
        if (!is_string($password) || $password === '') {
            jsonResponse(422, 'Password saat ini wajib diisi untuk mengubah username, email, atau nomor HP.', ['field' => 'current_password']);
        }
        // A1-004: current_password is a password oracle (403 vs 200): lock it out like login.
        $pwKey = RateLimiter::key('profile_pw', $tokenUsername);
        RateLimiter::enforce(RateLimiter::blocked($pwKey, 5, 900));
        if (authPasswordCheck($conn, $password, (string)$current['password']) === 'fail') {
            RateLimiter::enforce(RateLimiter::hit($pwKey, 5, 900));
            // 403, not 401: the token is fine, and 401 would sign the app out.
            jsonResponse(403, 'Password saat ini salah', ['field' => 'current_password', 'reason' => 'wrong_password']);
        }
        RateLimiter::clear($pwKey);
    }

    if (isset($changes['username'])) {
        // Usernames stay unique across every app (see register.php).
        $newUsername = $changes['username'];
        $stmt = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE username = ? AND user_id <> ? LIMIT 1");
        $stmt->bind_param('ss', $newUsername, $current['user_id']);
        $stmt->execute();
        $taken = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($taken) {
            jsonResponse(409, 'Username sudah dipakai', ['field' => 'username', 'reason' => 'taken']);
        }
    }

    if (isset($changes['phone_number'])) {
        // Phone numbers stay unique within RAKI (see register.php).
        $variants = accountPhoneVariants($changes['phone_number']);
        $stmt = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE app_id = ? AND user_id <> ? AND phone_number IN (?, ?, ?) LIMIT 1");
        $stmt->bind_param('sssss', $current['app_id'], $current['user_id'], $variants[0], $variants[1], $variants[2]);
        $stmt->execute();
        $taken = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($taken) {
            jsonResponse(409, 'Nomor HP sudah terdaftar', ['field' => 'phone_number', 'reason' => 'taken']);
        }
    }

    // B2: the new number must be proved with a code sent to it. Without the code, send one and leave the phone as it is.
    $phoneOtpPending = [];
    if (isset($changes['phone_number'])) {
        $otpIn = is_array($input) && (is_string($input['phone_otp'] ?? null) || is_int($input['phone_otp'] ?? null)) ? trim((string)$input['phone_otp']) : '';
        if ($otpIn === '') {
            $phoneOtpPending = profilePhoneOtpRequest($conn, $current, $changes['phone_number']);
            unset($changes['phone_number']);
        } else {
            profilePhoneOtpVerify($conn, $current, $changes['phone_number'], $otpIn);
        }
    }

    if ($changes) {
    // Column names come from accountValidateProfileUpdate's fixed set, never from the client.
    $assignments = implode(', ', array_map(fn($col) => "$col = ?", array_keys($changes)));
    $values = array_values($changes);
    if (isset($changes['phone_number'])) {
        // OTP login and password reset identify the user by phone_e164 when it is filled in (A1-028); keep it in step, never invent one.
        $assignments .= ', phone_e164 = IF(phone_e164 IS NULL OR phone_e164 = \'\', phone_e164, ?)';
        $values[] = '+' . $changes['phone_number'];
    }
    $stmt = $conn->prepare("UPDATE {$coreSchema}.app_user SET $assignments, updated_at = NOW() WHERE user_id = ?");
    $values[] = $current['user_id'];
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);

    try {
        $stmt->execute();
    } catch (mysqli_sql_exception $e) {
        // Lost a race with a concurrent change to the same username.
        if ($e->getCode() === 1062) {
            jsonResponse(409, 'Username sudah dipakai', ['field' => 'username', 'reason' => 'taken']);
        }
        throw $e;
    }
    $stmt->close();

    // Sensitive changes leave a trail: who changed which sign-in field, from where (values of email/phone are not stored).
    $sensitive = array_values(array_intersect(array_keys($changes), ACCOUNT_SENSITIVE_PROFILE_FIELDS));
    if ($sensitive) {
        auditLog($conn, $decoded, 'profile.update', 'user', (string)$current['user_id'], null, ['fields' => $sensitive], isset($changes['username']) ? 'username: ' . $tokenUsername . ' -> ' . $changes['username'] : null);
    }
    }

    $response = ['changed' => array_keys($changes)] + $phoneOtpPending;

    if (isset($changes['username'])) {
        // New username, same company/role, and the same session start so the 30-day cap of the login still applies.
        [$newJwt, $newPayload] = authIssueToken($changes['username'], $decoded->company_id ?? null, $decoded->role ?? null, (int)($decoded->ses ?? $decoded->iat ?? time()), (string)$current['user_id'], authSessionId($decoded));
        $session = authSessionData(getAuthHeaders(), $newJwt, $newPayload);
        $response['expires_in'] = $session['expires_in'];
        $response['session']    = $session['user']; // `user` below is the profile row
        if (isset($session['token'])) {
            $response['token'] = $session['token'];
        }
    }

    $stmt = $conn->prepare("SELECT user_id, username, account_status, app_id, app_role_id, company_id,
                     phone_number, first_name, language, email, created_at, updated_at
                     FROM {$coreSchema}.app_user
                     WHERE user_id = ?
                     LIMIT 1");
    $stmt->bind_param('s', $current['user_id']);
    $stmt->execute();
    $response['user'] = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    jsonResponse(200, 'Profil berhasil diperbarui', $response);
}

$decoded = requireAuth();
$conn = DB::conn();

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        getUserProfile($conn, $decoded->username);
        break;
    case 'PATCH':
        updateUserProfile($conn, $decoded, readJsonBody());
        break;
    default:
        jsonResponse(405, 'Method Not Allowed');
}
