<?php
// Unit tests for core/DirectUpload.php (no network).
//   php core/tests/direct_upload_test.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../ApiException.php';
require_once __DIR__ . '/../ObjectStorage.php';
require_once __DIR__ . '/../DirectUpload.php';

$failures = 0; $checks = 0;
function check(string $name, $actual, $expected): void {
    global $failures, $checks;
    $checks++;
    if ($actual === $expected) return;
    $failures++;
    echo "FAIL: $name\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n";
}
function throwsStatus(callable $fn): ?int {
    try { $fn(); } catch (ApiException $e) { return $e->httpStatus; }
    return null;
}

$_ENV = ['S3_KEY_PREFIX' => 'raki', 'IMAGE_MAX_BYTES' => '1000'];
$st = new ObjectStorage('https://e.example', 'auto', 'b', 'AK', 'SECRET', 'https://api.example/media.php?key=', null);

$key = DirectUpload::newKey('image/png');
check('new key shape', (bool)preg_match('#^raki/supply-payment/\d{4}-\d{2}/[0-9a-f]{32}\.png$#', $key), true);
check('new key is own', DirectUpload::isOwnKey($key), true);
check('new key is private', ObjectStorage::isPrivateKey($key), true);
check('other folder is not own', DirectUpload::isOwnKey('raki/menu/2026-12/' . str_repeat('a', 32) . '.png'), false);
check('traversal is not own', DirectUpload::isOwnKey('raki/supply-payment/../menu/2026-12/' . str_repeat('a', 32) . '.png'), false);
check('wrong extension is not own', DirectUpload::isOwnKey('raki/supply-payment/2026-12/' . str_repeat('a', 32) . '.php'), false);
check('bad type 422', throwsStatus(fn() => DirectUpload::newKey('application/pdf')), 422);

$t = DirectUpload::ticket($st, 'image/jpeg', 500);
check('ticket method', $t['method'], 'PUT');
check('ticket header', $t['headers'], ['Content-Type' => 'image/jpeg']);
check('ticket url hits bucket', str_starts_with($t['upload_url'], 'https://e.example/b/' . $t['proof_key'] . '?'), true);
check('ticket too big 422', throwsStatus(fn() => DirectUpload::ticket($st, 'image/jpeg', 1001)), 422);
check('ticket empty 422', throwsStatus(fn() => DirectUpload::ticket($st, 'image/jpeg', 0)), 422);
check('claim foreign key 422', throwsStatus(fn() => DirectUpload::claim($st, 'raki/menu/x.jpg')), 422);

$proofUrl = $st->publicUrl($key);
check('readUrl presigns private', str_contains((string)DirectUpload::readUrl($st, $proofUrl), 'X-Amz-Signature='), true);
check('readUrl leaves menu photo', DirectUpload::readUrl($st, 'https://api.example/media.php?key=raki%2Fmenu%2Fa.webp'), 'https://api.example/media.php?key=raki%2Fmenu%2Fa.webp');
check('readUrl leaves legacy url', DirectUpload::readUrl($st, 'https://old.example/b/supply-payment/a.jpg'), 'https://old.example/b/supply-payment/a.jpg');
check('readUrl null', DirectUpload::readUrl($st, null), null);

echo $failures === 0 ? "OK ($checks checks)\n" : "$failures of $checks FAILED\n";
exit($failures === 0 ? 0 : 1);
