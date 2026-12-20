<?php
// A2-031: stamp loyalty. A member card scanned at the till gives one stamp per paid sale; 10 stamps buy any drink
// (a reward_catalog row with point_cost = 10). Stamps never expire (member_point_ledger.expired_at stays NULL).
// The ledger is the source of truth: 1 stamp = 1 point, type 'earn', reference = the sale.

const STAMP_PER_SALE = 1;

// The member must be an app_user of the sale's outlet. Returns the user_id, or null when it is not one.
function stampResolveMember(mysqli $conn, string $coreSchema, $memberId, string $companyId): ?string {
    if (!is_string($memberId) || trim($memberId) === '' || strlen($memberId) > 64) {
        return null;
    }
    $memberId = trim($memberId);
    $stmt = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE user_id = ? AND company_id = ? LIMIT 1");
    $stmt->bind_param('ss', $memberId, $companyId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['user_id'] : null;
}

// Links the sale to the member and writes the stamp. Idempotent per sale: a retry or an edit never gives a second stamp.
// Call inside the sale's DB transaction. A free sale (total 0, e.g. a 100% voucher) earns nothing.
function stampAward(mysqli $conn, string $schema, string $memberId, string $companyId, string $transactionId, int $totalAmount, string $actor): bool {
    $stmt = $conn->prepare("UPDATE {$schema}.transaction SET member_user_id = ? WHERE transaction_id = ?");
    $stmt->bind_param('ss', $memberId, $transactionId);
    $stmt->execute();
    $stmt->close();
    if ($totalAmount <= 0) {
        return false;
    }
    $ledgerId = 'ledger' . bin2hex(random_bytes(8));
    $points   = STAMP_PER_SALE;
    $notes    = 'Stamp: pembelian';
    $stmt = $conn->prepare("INSERT INTO {$schema}.member_point_ledger
                (ledger_id, user_id, company_id, type, points, reference_type, reference_id, notes, created_by, created_at)
            SELECT ?, ?, ?, 'earn', ?, 'transaction', ?, ?, ?, NOW() FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM {$schema}.member_point_ledger WHERE type = 'earn' AND reference_type = 'transaction' AND reference_id = ?)");
    $stmt->bind_param('sssissss', $ledgerId, $memberId, $companyId, $points, $transactionId, $notes, $actor, $transactionId);
    $stmt->execute();
    $given = $stmt->affected_rows > 0;
    $stmt->close();
    return $given;
}

// A voided sale takes its stamp back (once). The balance may go below zero if the stamps were already spent: that is a debt the
// manager can see in the ledger, not a reason to refuse the void.
function stampReverse(mysqli $conn, string $schema, string $transactionId, string $actor): bool {
    $ledgerId = 'ledger' . bin2hex(random_bytes(8));
    $notes    = 'Stamp dibatalkan: transaksi dibatalkan';
    $stmt = $conn->prepare("INSERT INTO {$schema}.member_point_ledger
                (ledger_id, user_id, company_id, type, points, reference_type, reference_id, notes, created_by, created_at)
            SELECT ?, e.user_id, e.company_id, 'adjustment', -e.points, 'transaction_void', e.reference_id, ?, ?, NOW()
            FROM {$schema}.member_point_ledger e
            WHERE e.type = 'earn' AND e.reference_type = 'transaction' AND e.reference_id = ?
              AND NOT EXISTS (SELECT 1 FROM {$schema}.member_point_ledger v WHERE v.type = 'adjustment' AND v.reference_type = 'transaction_void' AND v.reference_id = e.reference_id)
            LIMIT 1");
    $stmt->bind_param('ssss', $ledgerId, $notes, $actor, $transactionId);
    $stmt->execute();
    $done = $stmt->affected_rows > 0;
    $stmt->close();
    return $done;
}
