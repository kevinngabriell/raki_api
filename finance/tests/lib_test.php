<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// Run: php finance/tests/lib_test.php
require_once __DIR__ . '/../lib.php';
$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures; $checks++;
    if ($actual !== $expected) { $failures++; echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n"; }
}
check('date clamped to month end', financeRecurringDate('2026-02', 31), '2026-02-28');
check('date kept', financeRecurringDate('2026-10', 5), '2026-10-05');
check('months between', financeMonthsBetween('2026-09-15', '2026-11-02'), ['2026-09', '2026-10', '2026-11']);
check('pct royalty', financeRoyalty(['type' => 'pct', 'percent' => 5, 'fixed' => 0], 25180000, '2026-10-01', '2026-10-31'), 1259000);
check('fixed royalty full month', financeRoyalty(['type' => 'fix', 'percent' => 0, 'fixed' => 3100000], 0, '2026-10-01', '2026-10-31'), 3100000);
check('fixed royalty pro-rata (to 10 Oct)', financeRoyalty(['type' => 'fix', 'percent' => 0, 'fixed' => 3100000], 0, '2026-10-01', '2026-10-10'), 1000000);
check('both', financeRoyalty(['type' => 'both', 'percent' => 2, 'fixed' => 1000000], 10000000, '2026-10-01', '2026-10-31'), 1200000);
check('fixed across two months', financeRoyalty(['type' => 'fix', 'percent' => 0, 'fixed' => 3000000], 0, '2026-09-16', '2026-10-15'), 2951613);
$old = ['effective_from' => '2000-01-01', 'type' => 'pct', 'percent' => 5, 'fixed' => 0];
$new = ['effective_from' => '2026-11-01', 'type' => 'pct', 'percent' => 10, 'fixed' => 0];
check('rule at: before the change', financeRuleAt([$new, $old], '2026-10-31')['percent'], 5);
check('rule at: from the change', financeRuleAt([$old, $new], '2026-11-01')['percent'], 10);
check('rule at: none started yet', financeRuleAt([$new], '2026-10-01'), null);
check('history: past month keeps its old rule', financeRoyaltyHistory([$old, $new], ['2026-10' => 1000000], '2026-10-01', '2026-10-31'), 50000);
check('history: new rule from its month', financeRoyaltyHistory([$old, $new], ['2026-11' => 1000000], '2026-11-01', '2026-11-30'), 100000);
check('history: range over the change', financeRoyaltyHistory([$old, $new], ['2026-10' => 1000000, '2026-11' => 1000000], '2026-10-01', '2026-11-30'), 150000);
check('history: month before any rule owes nothing', financeRoyaltyHistory([$new], ['2026-10' => 1000000], '2026-10-01', '2026-10-31'), 0);
check('history: fixed is pro-rata per month', financeRoyaltyHistory([['effective_from' => '2000-01-01', 'type' => 'fix', 'percent' => 0, 'fixed' => 3100000]], [], '2026-10-01', '2026-10-10'), 1000000);
echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
