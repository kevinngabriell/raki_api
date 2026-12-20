<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// core/Money.php. Run: php core/tests/money_test.php
require_once __DIR__ . '/../Money.php';

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

check('int', txnWholeNumber(15000, 0, TXN_MAX_AMOUNT), 15000);
check('numeric string', txnWholeNumber('15000', 0, TXN_MAX_AMOUNT), 15000);
check('padded string', txnWholeNumber(' 15000 ', 0, TXN_MAX_AMOUNT), 15000);
check('whole float', txnWholeNumber(15000.0, 0, TXN_MAX_AMOUNT), 15000);
check('fraction is refused, not cut', txnWholeNumber(1.5, 0, TXN_MAX_AMOUNT), null);
check('fraction string refused', txnWholeNumber('1.5', 0, TXN_MAX_AMOUNT), null);
check('trailing junk refused', txnWholeNumber('2abc', 1, TXN_MAX_QTY), null);
check('exponent refused', txnWholeNumber('1e9', 0, TXN_MAX_AMOUNT), null);
check('array refused', txnWholeNumber([1], 0, TXN_MAX_AMOUNT), null);
check('null refused', txnWholeNumber(null, 0, TXN_MAX_AMOUNT), null);
check('bool refused', txnWholeNumber(true, 0, TXN_MAX_AMOUNT), null);
check('NaN refused', txnWholeNumber(NAN, 0, TXN_MAX_AMOUNT), null);
check('INF refused', txnWholeNumber(INF, 0, TXN_MAX_AMOUNT), null);
check('below min', txnWholeNumber(0, 1, TXN_MAX_QTY), null);
check('negative price', txnWholeNumber(-1, 0, TXN_MAX_AMOUNT), null);
check('over max quantity', txnWholeNumber(1000, 1, TXN_MAX_QTY), null);
check('at max quantity', txnWholeNumber(999, 1, TXN_MAX_QTY), 999);
check('over max amount', txnWholeNumber(TXN_MAX_AMOUNT + 1, 0, TXN_MAX_AMOUNT), null);
check('huge digits', txnWholeNumber('99999999999999999999', 0, TXN_MAX_AMOUNT), null);

check('split: equal prices', moneySplitProportional(30000, [10000, 10000, 10000]), [10000, 10000, 10000]);
check('split: proportional to price', moneySplitProportional(20000, [10000, 30000]), [5000, 15000]);
check('split: remainder goes to first part', moneySplitProportional(10000, [1, 1, 1]), [3334, 3333, 3333]);
check('split: sums to total', array_sum(moneySplitProportional(17777, [12000, 18000, 9500])), 17777);
check('split: zero weights fall back to equal', moneySplitProportional(10, [0, 0]), [5, 5]);
check('split: negative weight counts as zero', moneySplitProportional(10, [-5, 10]), [0, 10]);
check('split: nothing to split', moneySplitProportional(10, []), []);
check('moneyInt string decimal', moneyInt('15000.00'), 15000);
check('moneyInt float', moneyInt(14999.6), 15000);
check('moneyInt null', moneyInt(null), 0);

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
