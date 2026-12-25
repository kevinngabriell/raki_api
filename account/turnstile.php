<?php
// D2-006: public registration is protected by Cloudflare Turnstile. The browser sends `cf_turnstile_response`
// (the token from the widget); the server verifies it with the secret key before creating anything.
// If TURNSTILE_SECRET_KEY is not set, verification is OFF (so a deploy without the key does not block sign-ups).

const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

function turnstileEnabled(): bool {
    return trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: '')) !== '';
}

// Returns true when the request may continue. Calls jsonResponse(422) when the token is missing or rejected.
function turnstileRequire(array $input): bool {
    if (!turnstileEnabled()) {
        return true;
    }
    $token = is_string($input['cf_turnstile_response'] ?? null) ? trim($input['cf_turnstile_response']) : '';
    if ($token === '' || strlen($token) > 2048) {
        jsonResponse(422, 'Verifikasi keamanan belum selesai. Coba lagi.', ['field' => 'captcha', 'reason' => 'missing']);
    }
    $secret = trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY')));
    $payload = ['secret' => $secret, 'response' => $token];
    $ip = getUserIP();
    if (is_string($ip) && $ip !== '') {
        $payload['remoteip'] = $ip;
    }
    $ch = curl_init(TURNSTILE_VERIFY_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
    ]);
    $raw = curl_exec($ch);
    $err = curl_errno($ch);
    curl_close($ch);
    if ($raw === false || $err !== 0) {
        // Fail closed: when Cloudflare cannot be reached we refuse sign-up rather than let bots through.
        jsonResponse(503, 'Verifikasi keamanan sedang tidak tersedia. Coba lagi sebentar.');
    }
    $res = json_decode((string)$raw, true);
    if (!is_array($res) || empty($res['success'])) {
        jsonResponse(422, 'Verifikasi keamanan gagal. Muat ulang halaman lalu coba lagi.', ['field' => 'captcha', 'reason' => 'invalid']);
    }
    return true;
}
