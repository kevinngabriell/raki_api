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
check('never revoked', authTokenRevoked($tok, ['session_valid_after' => null]), false);
check('no account row', authTokenRevoked($tok, null), false);
check('issued before revocation', authTokenRevoked($tok, ['session_valid_after' => 2000]), true);
check('issued at the revocation second', authTokenRevoked($tok, ['session_valid_after' => 1000]), true);
check('issued after revocation', authTokenRevoked($tok, ['session_valid_after' => 999]), false);

echo $failures === 0 ? "OK ($checks checks)\n" : "$failures of $checks FAILED\n";
exit($failures === 0 ? 0 : 1);
