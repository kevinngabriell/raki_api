<?php
// Tests for core/Auth.php (A1-005): token claims, bounded sessions, revocation. No DB, no network.
//   php core/tests/auth_test.php
// CLI only.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../Auth.php';

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

$failures = 0;
$checks = 0;
function check(string $name, $actual, $expected): void {
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
    }
}

$_ENV['JWT_SECRET'] = str_repeat('k', 48);

// A new login: 8 hours, session start == issue time.
[$jwt, $payload] = authIssueToken('budi', 'comp1', 'role1');
$decoded = JWT::decode($jwt, new Key($_ENV['JWT_SECRET'], 'HS256'));
check('claims', [$decoded->username, $decoded->company_id, $decoded->role], ['budi', 'comp1', 'role1']);
check('8 hour lifetime', $decoded->exp - $decoded->iat, AUTH_ACCESS_TTL);
check('session start = iat on login', $decoded->ses, $decoded->iat);

// A refresh keeps the original session start.
[, $refreshed] = authIssueToken('budi', 'comp1', 'role1', 1000);
check('refresh keeps ses', $refreshed['ses'], 1000);

// An expired token still verifies (for refresh) and yields its payload; a forged one never does.
$old = JWT::encode(['iat' => time() - 90000, 'exp' => time() - 3600, 'username' => 'budi', 'ses' => time() - 90000], $_ENV['JWT_SECRET'], 'HS256');
check('expired token payload readable', authDecodeAllowExpired($old)->username, 'budi');
$forged = JWT::encode(['iat' => time() - 90000, 'exp' => time() - 3600, 'username' => 'owner'], 'some-other-secret-some-other-secret', 'HS256');
try {
    authDecodeAllowExpired($forged);
    check('forged expired token rejected', 'accepted', 'rejected');
} catch (Throwable $e) {
    check('forged expired token rejected', 'rejected', 'rejected');
}
$none = base64_encode('{"alg":"none","typ":"JWT"}') . '.' . base64_encode('{"username":"owner","exp":1}') . '.';
try {
    authDecodeAllowExpired($none);
    check('alg=none rejected', 'accepted', 'rejected');
} catch (Throwable $e) {
    check('alg=none rejected', 'rejected', 'rejected');
}

// Revocation: only tokens issued at or before session_valid_after die.
$tok = (object)['iat' => 1000];
[, $first] = authIssueToken('budi', 'comp1', 'role1');
[, $second] = authIssueToken('budi', 'comp1', 'role1');
check('every login has its own session id', $first['sid'] !== $second['sid'], true);
[, $kept] = authIssueToken('budi', 'comp1', 'role1', $first['ses'], null, authSessionId((object)$first));
check('refresh keeps the session id', $kept['sid'], $first['sid']);
$old = (object)['username' => 'budi', 'ses' => 1000, 'iat' => 1000];
check('old token: id is stable across refreshes', authSessionId($old), authSessionId((object)['username' => 'budi', 'ses' => 1000, 'iat' => 5000]));
check('old token: another login, another id', authSessionId($old) !== authSessionId((object)['username' => 'budi', 'ses' => 2000]), true);
$allowed = ['https://raki.example'];
$jar = [AUTH_COOKIE => 'ck'];
$mode = ['x-raki-auth' => 'cookie'];
check('bearer wins', authRequestToken(['authorization' => 'Bearer b'] + $mode, $jar, '', $allowed), 'b');
check('cookie with header', authRequestToken($mode, $jar, 'https://raki.example', $allowed), 'ck');
check('cookie without header is ignored (CSRF)', authRequestToken([], $jar, 'https://raki.example', $allowed), null);
check('cookie from a foreign origin is ignored', authRequestToken($mode, $jar, 'https://evil.example', $allowed), null);
check('no token at all', authRequestToken($mode, [], '', $allowed), null);
check('without cookie mode the token is in the body', authSessionData([], 'jwt', ['exp' => 9, 'ses' => 1]), ['token' => 'jwt', 'expires_in' => 9, 'user' => ['exp' => 9, 'ses' => 1]]);
check('never revoked', authTokenRevoked($tok, ['session_valid_after' => null]), false);
check('no account row', authTokenRevoked($tok, null), false);
check('issued before revocation', authTokenRevoked($tok, ['session_valid_after' => 2000]), true);
check('issued at the revocation second', authTokenRevoked($tok, ['session_valid_after' => 1000]), true);
check('issued after revocation', authTokenRevoked($tok, ['session_valid_after' => 999]), false);

// --- A1-009/A1-010: token types and identity ---
[, $acc] = authIssueToken('budi', 'comp1', 'role1', null, 'user1');
check('access token carries aud raki-access', $acc['aud'], AUTH_AUD_ACCESS);
check('access token pinned to the user id', $acc['uid'], 'user1');
check('access token is an access token', authIsAccessToken((object)$acc), true);
check('legacy token without aud is still accepted', authIsAccessToken((object)['username' => 'budi']), true);
check('reset token (purpose) is not an access token', authIsAccessToken((object)['purpose' => 'forgot_password', 'username' => 'budi']), false);
check('reset audience is not an access token', authIsAccessToken((object)['aud' => AUTH_AUD_RESET, 'username' => 'budi']), false);

// --- A1-014: passwords are hashed as typed; the old escaped hash still verifies and asks for an upgrade ---
check('policy: too short', authPasswordPolicyError('abc'), 'Password minimal 8 karakter.');
check('policy: too long', authPasswordPolicyError(str_repeat('a', 73)), 'Password maksimal 72 karakter.');
check('policy: fine', authPasswordPolicyError("pa'ss\\word 1"), null);
$raw = "pa'ss\\\"word";
// A missing hash never reaches real_escape_string(), so a handle that was never connected is enough here:
$mysqli = (new ReflectionClass(mysqli::class))->newInstanceWithoutConstructor();
$newHash = authPasswordHash($raw);
check('raw hash verifies the raw password', password_verify($raw, $newHash), true);
check('missing hash is always a failure (and still costs one hash)', authPasswordCheck($mysqli, 'whatever1', null), 'fail');

echo $failures === 0 ? "OK ($checks checks)\n" : "$failures of $checks FAILED\n";
exit($failures === 0 ? 0 : 1);
