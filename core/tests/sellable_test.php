<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// Pure parts of core/Sellable.php (A2-030). Run: php core/tests/sellable_test.php
require_once __DIR__ . '/../Access.php';
require_once __DIR__ . '/../Sellable.php';

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

$tz = new DateTimeZone('Asia/Jakarta');
$monday10 = new DateTimeImmutable('2026-10-05 10:30:00', $tz); // a Monday (w = 1)
$p = ['available_from' => null, 'available_to' => null, 'available_days' => [], 'available_time_from' => null, 'available_time_to' => null];

check('no window = always', sellableInWindow($p, $monday10), true);
check('before start date', sellableInWindow(['available_from' => '2026-10-06'] + $p, $monday10), false);
check('after end date', sellableInWindow(['available_to' => '2026-10-04'] + $p, $monday10), false);
check('on the end date', sellableInWindow(['available_to' => '2026-10-05'] + $p, $monday10), true);
check('listed weekday', sellableInWindow(['available_days' => [1, 2]] + $p, $monday10), true);
check('other weekday', sellableInWindow(['available_days' => [0, 6]] + $p, $monday10), false);
check('before opening time', sellableInWindow(['available_time_from' => '11:00:00'] + $p, $monday10), false);
check('after closing time', sellableInWindow(['available_time_to' => '10:00'] + $p, $monday10), false);
check('inside hours (TIME with seconds)', sellableInWindow(['available_time_from' => '08:00:00', 'available_time_to' => '12:00:00'] + $p, $monday10), true);

// Hours past midnight (A3-044): 22:00 to 02:00. The small hours belong to the day the window opened.
$night = ['available_time_from' => '22:00', 'available_time_to' => '02:00'] + $p;
$at = fn(string $t) => new DateTimeImmutable($t, $tz);
check('overnight: 23:00 is open', sellableInWindow($night, $at('2026-10-05 23:00:00')), true);
check('overnight: 01:30 is open', sellableInWindow($night, $at('2026-10-06 01:30:00')), true);
check('overnight: 02:00 is open (inclusive)', sellableInWindow($night, $at('2026-10-06 02:00:00')), true);
check('overnight: 12:00 is closed', sellableInWindow($night, $at('2026-10-05 12:00:00')), false);
check('overnight: 21:59 is closed', sellableInWindow($night, $at('2026-10-05 21:59:00')), false);
check('overnight: 01:30 Tuesday needs Monday listed', sellableInWindow(['available_days' => [1]] + $night, $at('2026-10-06 01:30:00')), true);
check('overnight: 01:30 Tuesday, only Tuesday listed', sellableInWindow(['available_days' => [2]] + $night, $at('2026-10-06 01:30:00')), false);
check('overnight: last date covers the small hours after it', sellableInWindow(['available_to' => '2026-10-05'] + $night, $at('2026-10-06 01:30:00')), true);
check('overnight: first date does not cover the hours before it', sellableInWindow(['available_from' => '2026-10-06'] + $night, $at('2026-10-06 01:30:00')), false);

check('outlet role -> outlet channel', sellableChannel(ACCESS_ROLE_OUTLET, 'abang'), 'outlet');
check('abang role -> abang channel', sellableChannel(ACCESS_ROLE_ABANG, 'outlet'), 'abang');
check('manager uses what the body says', sellableChannel(ACCESS_ROLE_OWNER, 'abang'), 'abang');
check('manager with nothing -> no rule', sellableChannel(ACCESS_ROLE_OWNER, null), null);
check('manager with junk -> no rule', sellableChannel(ACCESS_ROLE_OWNER, 'x'), null);

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
