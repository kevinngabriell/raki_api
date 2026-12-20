<?php
// Helpers shared by transaction/index.php, void.php and refund.php (A2-029). No dispatch here: safe to require.

// The transaction row if the caller may change it: same company as the token (legacy rule) or one of an Owner's outlets.
function loadEditableTransaction($conn, $schema, $transaction_id, object $decoded): array {
    if ($transaction_id === null || $transaction_id === '') {
        jsonResponse(422, 'Missing required fields (transaction_id)');
    }
    $stmt = $conn->prepare("SELECT * FROM {$schema}.transaction WHERE transaction_id = ? LIMIT 1");
    $stmt->bind_param('s', $transaction_id);
    $stmt->execute();
    $trx = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$trx) {
        jsonResponse(404, 'Transaction not found');
    }
    $own = $decoded->company_id ?? null;
    if ($trx['company_id'] !== $own && !in_array($trx['company_id'], accessCompanyIds($conn, $decoded), true)) {
        jsonResponse(403, 'You do not have permission to change this transaction');
    }
    return $trx;
}

/**
 * Full picture of a transaction (header, lines, payments, promos, voucher usage) as JSON, for the audit trail.
 */
function transactionSnapshot($conn, $schema, string $transaction_id): string {
    $snap = [];
    foreach (['transaction' => 'transaction', 'details' => 'transaction_detail', 'payments' => 'transaction_payment', 'promos' => 'transaction_promo', 'vouchers' => 'voucher_usage', 'refunds' => 'transaction_refund', 'refund_items' => 'transaction_refund_item'] as $key => $table) {
        $stmt = $conn->prepare("SELECT * FROM {$schema}.$table WHERE transaction_id = ?");
        $stmt->bind_param('s', $transaction_id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $snap[$key] = $key === 'transaction' ? ($rows[0] ?? null) : $rows;
    }
    return json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** Who did what to which sale, with the data as it was (A2-002 / A2-029). Throws when it cannot be written. */
function writeTransactionAudit($conn, $schema, array $trx, string $action, object $decoded, ?string $reason, string $snapshot): void {
    $stmt = $conn->prepare("INSERT INTO {$schema}.transaction_audit (transaction_id, company_id, action, actor, actor_role, reason, total_amount, snapshot, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $actor = (string)$decoded->username;
    $role  = (string)($decoded->role ?? '');
    $reason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;
    $total = (int)($trx['total_amount'] ?? 0);
    $stmt->bind_param('ssssssis', $trx['transaction_id'], $trx['company_id'], $action, $actor, $role, $reason, $total, $snapshot);
    $stmt->execute();
    $stmt->close();
}

/** Days after the sale during which it can still be refunded (decision 2026-12-20). */
const TRANSACTION_REFUND_WINDOW_DAYS = 7;

/** Shortest reason accepted for a void or refund. */
const TRANSACTION_REASON_MIN = 3;

/** The reason of a void / refund, or a 422 when it is missing or too short. */
function transactionRequireReason($raw): string {
    $reason = is_string($raw) ? trim($raw) : '';
    if (mb_strlen($reason) < TRANSACTION_REASON_MIN) {
        jsonResponse(422, 'reason wajib diisi (minimal ' . TRANSACTION_REASON_MIN . ' karakter)');
    }
    if (mb_strlen($reason) > 255) {
        jsonResponse(422, 'reason maksimal 255 karakter');
    }
    return $reason;
}

/**
 * Cash and non-cash money given back to customers on refund dates in [$from, $to] for one outlet, in whole rupiah.
 * Reports subtract this from the sales of the same period: a refund counts on the day it is made, not on the day of the sale,
 * so a setoran that was already finished never changes (docs/DESIGN_VOID_REFUND.md).
 * Refunds of a voided sale cannot exist (void is refused when a refund exists), so no join to the sale is needed.
 */
function transactionRefundedTotal(mysqli $conn, string $schema, string $companyId, string $from, string $to): int {
    $stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) FROM {$schema}.transaction_refund WHERE company_id = ? AND refund_date BETWEEN ? AND ?");
    $stmt->bind_param('sss', $companyId, $from, $to);
    $stmt->execute();
    $sum = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $sum;
}

/**
 * SQL for the quantity of one detail row after item refunds (A2-029). Use it wherever cups are counted: bonus, stock, dashboard.
 * Item refunds count against the SALE (its date, session and seller), unlike refund money which counts on the refund date.
 * A package line is refunded as a whole, so every row of that line carries the same refunded quantity.
 * $alias is the alias of transaction_detail in the query, never user input.
 */
function trxNetQty(string $alias): string {
    $s = DB_SCHEMA;
    return "({$alias}.quantity - COALESCE((SELECT SUM(ri.quantity) FROM {$s}.transaction_refund_item ri WHERE ri.detail_id = {$alias}.detail_id), 0))";
}

/** Subtotal of one detail row after item refunds, reduced in proportion to the refunded quantity. */
function trxNetSubtotal(string $alias): string {
    $s = DB_SCHEMA;
    return "({$alias}.subtotal * (1 - COALESCE((SELECT SUM(ri.quantity) FROM {$s}.transaction_refund_item ri WHERE ri.detail_id = {$alias}.detail_id), 0) / NULLIF({$alias}.quantity, 0)))";
}

/** The header's total_item after item refunds. $alias is the alias (or backticked table name) of `transaction` in the query. */
function trxNetTotalItem(string $alias): string {
    $s = DB_SCHEMA;
    return "({$alias}.total_item - COALESCE((SELECT SUM(ri.quantity) FROM {$s}.transaction_refund_item ri WHERE ri.transaction_id = {$alias}.transaction_id), 0))";
}
