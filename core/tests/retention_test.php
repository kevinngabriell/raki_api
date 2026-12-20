<?php
// Tests for scripts/retention.php (90-day retention). No DB.   php core/tests/retention_test.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../../scripts/retention.php';

$failures = 0; $checks = 0;
function check(string $name, $actual, $expected): void {
    global $failures, $checks;
    $checks++;
    if ($actual !== $expected) { $failures++; echo "FAIL: $name\n  expected: " . json_encode($expected) . "\n  actual:   " . json_encode($actual) . "\n"; }
}

check('default is 90 days', RETENTION_LOG_DAYS, 90);
$now = new DateTimeImmutable('2026-12-20 10:00:00');
check('cutoff 90d', retentionCutoff($now, 90), '2026-09-21 10:00:00');
check('cutoff crosses year', retentionCutoff(new DateTimeImmutable('2027-01-10 00:00:00'), 90), '2026-10-12 00:00:00');
check('cutoff 7d', retentionCutoff($now, 7), '2026-12-13 10:00:00');
check('parse 90', retentionParseDays('90'), 90);
check('parse 7 (minimum)', retentionParseDays('7'), 7);
check('parse 6 rejected', retentionParseDays('6'), null);
check('parse 0 rejected', retentionParseDays('0'), null);
check('parse negative rejected', retentionParseDays('-5'), null);
check('parse text rejected', retentionParseDays('abc'), null);
check('parse empty rejected', retentionParseDays(''), null);
check('parse null rejected', retentionParseDays(null), null);

echo $failures === 0 ? "OK: $checks checks passed\n" : "$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
