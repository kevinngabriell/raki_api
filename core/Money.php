<?php
// Whole-number parsing for money and quantities that arrive as JSON (A2-015).

// Whole-number money/quantity from JSON (A2-015). Accepts 15000, "15000" and 15000.0; refuses 1.5, "2abc", "1e9", arrays, null and
// anything outside [$min, $max]. Returns null when it is not acceptable, so the caller answers 400.
function txnWholeNumber($v, int $min, int $max): ?int {
    if (is_int($v)) {
        $n = $v;
    } elseif (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 9.0e15) {
        $n = (int)$v;
    } elseif (is_string($v) && preg_match('/^-?\d{1,15}$/', trim($v))) {
        $n = (int)trim($v);
    } else {
        return null;
    }
    return ($n >= $min && $n <= $max) ? $n : null;
}

const TXN_MAX_QTY = 999;
const TXN_MAX_AMOUNT = 1000000000; // Rp1 miliar per line / payment: far above any real sale, far below int overflow

/**
 * Splits whole rupiah $total over parts in proportion to $weights (a package's price over its component menus, A2-042).
 * Every share is floored, the leftover rupiah go to the first part so the shares always add up to exactly $total.
 * Weights that are all zero or negative fall back to an equal split. Returns shares in the order of $weights.
 * @param int[] $weights
 * @return int[]
 */
function moneySplitProportional(int $total, array $weights): array {
    $weights = array_values(array_map(fn($w) => max(0, (int)$w), $weights));
    $n = count($weights);
    if ($n === 0) {
        return [];
    }
    $sum = array_sum($weights);
    if ($sum <= 0) {
        $weights = array_fill(0, $n, 1);
        $sum = $n;
    }
    $shares = [];
    $given = 0;
    foreach ($weights as $w) {
        $share = intdiv($total * $w, $sum);
        $shares[] = $share;
        $given += $share;
    }
    $shares[0] += $total - $given;
    return $shares;
}

/** A money value as an integer rupiah for a response: MySQL DECIMAL/float/string all come out as int (A2-047). */
function moneyInt($v): int {
    return (int)round((float)$v);
}
