<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// supply/lib.php (pure parts). Run: php supply/tests/lib_test.php
require_once __DIR__ . '/../lib.php';
function waText($v): string { return strtr((string)$v, ['*' => '∗']); } // stand-in for notification.php

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

// State machine: every (from, to, actor) pair against the allowed list.
$statuses = ['pending', 'approved', 'rejected', 'processing', 'shipped', 'completed', 'cancelled'];
$allowed = [
    'pusat'  => ['pending>approved', 'pending>rejected', 'approved>processing', 'approved>cancelled', 'processing>shipped', 'processing>cancelled', 'shipped>completed'],
    'outlet' => ['pending>cancelled', 'approved>cancelled', 'shipped>completed'],
];
foreach ($allowed as $actor => $list) {
    $got = [];
    foreach ($statuses as $from) foreach ($statuses as $to) if (supplyTransitionError($from, $to, $actor) === null) $got[] = "$from>$to";
    sort($got); sort($list);
    check("transitions of $actor", $got, $list);
}
check('message: impossible move', supplyTransitionError('pending', 'completed', 'pusat'), 'Status order tidak bisa berubah dari pending ke completed');
check('message: outlet may not approve', supplyTransitionError('pending', 'approved', 'outlet'), 'Hanya pusat yang bisa mengubah status ini');
check('outlet cannot cancel once processing', supplyTransitionError('processing', 'cancelled', 'outlet'), 'Hanya pusat yang bisa mengubah status ini');
check('pusat rejects a pending order, not cancels', supplyTransitionError('pending', 'cancelled', 'pusat') !== null, true);
check('unknown current status', supplyTransitionError('bogus', 'approved', 'pusat') !== null, true);

check('total rounds per line', supplyOrderTotal([['qty' => 2.5, 'unit_price' => 333.0], ['qty' => 0.5, 'unit_price' => 1.0]]), 834.0);
check('total of nothing', supplyOrderTotal([]), 0.0);

check('approve stamps approved_at', supplyStatusUpdate('approved', 'u', 'T', null, null, null, ''),
    ['status = ?, updated_by = ?, updated_at = ?, approved_at = ?', 'ssss', ['approved', 'u', 'T', 'T']]);
check('ship writes shipping data', supplyStatusUpdate('shipped', 'u', 'T', 12000, 'AWB', 'JNE', ''),
    ['status = ?, updated_by = ?, updated_at = ?, shipping_cost = ?, shipping_awb = ?, shipping = ?, shipped_at = ?', 'sssisss', ['shipped', 'u', 'T', 12000, 'AWB', 'JNE', 'T']]);
check('free shipping (0) is written', supplyStatusUpdate('shipped', 'u', 'T', 0, null, null, '')[2], ['shipped', 'u', 'T', 0, 'T']);
check('reject keeps the reason', supplyStatusUpdate('rejected', 'u', 'T', null, null, null, 'habis'),
    ['status = ?, updated_by = ?, updated_at = ?, rejected_at = ?, reason = ?', 'sssss', ['rejected', 'u', 'T', 'T', 'habis']]);
foreach (['processing' => 'processing_at', 'completed' => 'completed_at', 'cancelled' => 'cancelled_at'] as $st => $col) {
    check("$st stamps $col", str_contains(supplyStatusUpdate($st, 'u', 'T', null, null, null, '')[0], "$col = ?"), true);
}

$msg = supplyNewOrderMessage('Outlet *A*', 'SO1', '01-02-2026 10:00', 2, 5.5, 'cepat *ya*');
check('message has code, counts and date', str_contains($msg, '*Kode Order:* SO1') && str_contains($msg, '2 jenis') && str_contains($msg, '5.5 unit') && str_contains($msg, '01-02-2026 10:00'), true);
check('message escapes names and notes', str_contains($msg, 'Outlet ∗A∗') && str_contains($msg, '"cepat ∗ya∗"'), true);
check('no notes block without notes', str_contains(supplyNewOrderMessage('A', 'SO1', 'x', 1, 1, null), 'Catatan'), false);

// D2-025: decimal quantities (max 3 decimals, no negatives), whole-only units refuse fractions.
check('qty 2.5 kg accepted as string', supplyQtyNormalize('2.5'), '2.5');
check('qty number 2.5 accepted', supplyQtyNormalize(2.5), '2.5');
check('qty 0.125 accepted', supplyQtyNormalize('0.125'), '0.125');
check('qty with 4 decimals refused', supplyQtyNormalize('1.2345'), null);
check('qty with comma refused', supplyQtyNormalize('2,5'), null);
check('qty zero refused unless allowed', supplyQtyNormalize('0'), null);
check('qty zero allowed for counts', supplyQtyNormalize(0, true), '0');
check('qty negative refused', supplyQtyNormalize('-1', true), null);
check('whole-only refuses fraction', supplyQtyNormalize('3.5', false, true), null);
check('whole-only accepts 3.0', supplyQtyNormalize('3.0', false, true), '3.0');
check('out value rounds to 3 decimals', supplyQtyOut('2.5000'), 2.5);

echo $failures ? "$failures of $checks checks FAILED\n" : "OK: $checks checks passed\n";
exit($failures ? 1 : 0);
