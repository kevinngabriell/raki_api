<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// Pure parts of voucher/engine.php and the new promo types. Run: php voucher/tests/engine_test.php
require_once __DIR__ . '/../engine.php';

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

check('nominal', voucherComputeDiscount('nominal', 5000, null, 40000), 5000);
check('nominal capped by cart', voucherComputeDiscount('nominal', 50000, null, 30000), 30000);
check('percentage', voucherComputeDiscount('percentage', 10, null, 40000), 4000);
check('percentage with max', voucherComputeDiscount('percentage', 50, 8000, 40000), 8000);
check('percentage floors', voucherComputeDiscount('percentage', 15, null, 999), 149);

check('code normalized', voucherNormalizeCode(' tst-ab12 '), 'TST-AB12');
$code = voucherRandomCode('TST');
check('code shape', preg_match('/^TST-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{6}$/', $code), 1);

// promo types
$promoBase = ['promo_id' => 'p', 'promo_name' => 'P', 'buy_quantity' => 1, 'max_applications' => null, 'min_item_price' => null,
    'max_item_price' => null, 'min_eligible_subtotal' => null, 'channels' => [], 'start_date' => null, 'end_date' => null,
    'conditions' => promoEmptyConditions()];
$lines = [['index' => 0, 'menu_id' => 'm1', 'package_id' => null, 'quantity' => 3, 'unit_price' => 10000]];
$info = ['m1' => ['category_id' => null]];
$ctx = ['today' => '2026-10-22', 'sale_date' => '2026-10-22', 'role_name' => null];

$pct = ['promo_type' => PROMO_TYPE_PERCENT_OFF, 'discount_amount' => 10] + $promoBase;
check('percent_off', promoEvaluateOne($pct, $lines, $info, $ctx)['discount_amount'], 3000);
$per = ['promo_type' => PROMO_TYPE_NOMINAL_OFF_PER_ITEM, 'discount_amount' => 1500] + $promoBase;
check('nominal_off_per_item', promoEvaluateOne($per, $lines, $info, $ctx)['discount_amount'], 4500);
$perCap = ['max_applications' => 2] + $per;
check('nominal_off_per_item capped', promoEvaluateOne($perCap, $lines, $info, $ctx)['discount_amount'], 3000);
check('before start', promoEvaluateOne(['start_date' => '2026-11-01'] + $pct, $lines, $info, $ctx)['reason'], 'not_started');
check('after end', promoEvaluateOne(['end_date' => '2026-10-01'] + $pct, $lines, $info, $ctx)['reason'], 'expired');
check('wrong channel', promoEvaluateOne(['channels' => ['outlet']] + $pct, $lines, $info, $ctx + ['channel' => 'abang'])['reason'], 'wrong_channel');
$past = ['sale_date' => '2026-10-20'] + $ctx;
check('past sale rejected by default', promoEvaluateOne($pct, $lines, $info, $past)['reason'], 'sale_date_not_today');
check('past sale allowed for managers', promoEvaluateOne($pct, $lines, $info, $past + ['allow_past' => true])['applicable'], true);
check('largest promo wins', promoEvaluate([$pct, $per], $lines, $info, $ctx)['applied']['promo_type'], PROMO_TYPE_NOMINAL_OFF_PER_ITEM);

// A2-008: a package is saved as one detail row per component menu sharing one cart_index. Its discount is split across them,
// not applied in full to each (which used to make the rows sum to more than the discount and go negative).
$rows = [
    ['cart_index' => 0, 'subtotal' => 5000, 'discount_amount' => 0],   // package component 1
    ['cart_index' => 0, 'subtotal' => 5000, 'discount_amount' => 0],   // package component 2
    ['cart_index' => 1, 'subtotal' => 8000, 'discount_amount' => 0],   // plain menu line
];
promoApplyLineDiscounts($rows, [0 => 10000, 1 => 2000]);
check('package voucher 100%: rows sum to the discount', $rows[0]['discount_amount'] + $rows[1]['discount_amount'], 10000);
check('package voucher 100%: no negative subtotal', min($rows[0]['subtotal'], $rows[1]['subtotal']) >= 0, true);
check('package voucher 100%: each component fully discounted', [$rows[0]['subtotal'], $rows[1]['subtotal']], [0, 0]);
check('plain line gets its own share', [$rows[2]['discount_amount'], $rows[2]['subtotal']], [2000, 6000]);
$odd = [['cart_index' => 0, 'subtotal' => 3333, 'discount_amount' => 0], ['cart_index' => 0, 'subtotal' => 3334, 'discount_amount' => 0]];
promoApplyLineDiscounts($odd, [0 => 1001]);
check('odd split keeps the exact total', $odd[0]['discount_amount'] + $odd[1]['discount_amount'], 1001);
$zero = [['cart_index' => 0, 'subtotal' => 0, 'discount_amount' => 0]];
promoApplyLineDiscounts($zero, [0 => 500]);
check('zero-value line is left alone (no division by zero)', $zero[0]['discount_amount'], 0);

// A2-006: an unreadable sale date must not skip the validity window.
$mysqli = (new ReflectionClass('mysqli'))->newInstanceWithoutConstructor();
$voucher = ['is_active' => 1, 'is_archived' => 0, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'];
check('null sale date rejected', voucherEvaluate($mysqli, 'raki', $voucher, 'c', null, [], [], null)['reason'], 'invalid_date');
check('sale date after end rejected', voucherEvaluate($mysqli, 'raki', $voucher, 'c', null, [], [], '2026-11-02')['reason'], 'expired');
check('sale date before start rejected', voucherEvaluate($mysqli, 'raki', $voucher, 'c', null, [], [], '2026-09-30')['reason'], 'not_started');

// A2-019: dates are strict Y-m-d, and one rule set judges the terms.
check('date ok', voucherNormalizeDate('2026-10-05'), '2026-10-05');
check('date word rejected', voucherNormalizeDate('tomorrow'), null);
check('date without zero padding rejected', voucherNormalizeDate('2026-1-5'), null);
check('impossible date rejected', voucherNormalizeDate('2026-02-31'), null);
check('date array rejected', voucherNormalizeDate(['2026-10-05']), null);
$terms = ['discount_type' => 'percentage', 'discount_value' => 10, 'min_transaction' => 0, 'max_discount' => null, 'max_total_usage' => null, 'start_date' => '2026-10-01', 'end_date' => '2026-10-31'];
check('terms ok', voucherCheckTerms($terms), null);
check('percentage over 100', voucherCheckTerms(['discount_value' => 500] + $terms), 'percentage discount cannot be more than 100');
check('end before start', voucherCheckTerms(['end_date' => '2026-09-01'] + $terms), 'start_date cannot be greater than end_date');
check('negative minimum', voucherCheckTerms(['min_transaction' => -1] + $terms), 'min_transaction cannot be negative');
check('negative cap', voucherCheckTerms(['max_discount' => -5] + $terms), 'max_discount cannot be negative');
check('zero usage cap', voucherCheckTerms(['max_total_usage' => 0] + $terms), 'max_total_usage must be at least 1');
check('bad date', voucherCheckTerms(['start_date' => null] + $terms), 'Invalid date format (use YYYY-MM-DD)');

// A2-015: spreading a discount over lines that are all free must not divide by zero.
check('allocate over zero total', promoAllocate(500, [0, 0]), [0, 0]);
check('allocate keeps the total', array_sum(promoAllocate(1001, [3000, 3000, 4000])), 1001);

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
