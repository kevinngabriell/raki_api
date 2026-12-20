<?php
// Weekly abang bonus rules shared by abang/bonus.php (display) and bonus/payout.php (what may be paid out), so the
// amount shown and the amount recorded can never drift apart (A3-023). Only functions here: no output, no auth.
require_once __DIR__ . '/../transaction/lib.php';

/** Active weekly tiers of an outlet, smallest target first: [{schema_id, schema_name, qty, bonus_nominal}]. */
function bonusWeeklySchemas(mysqli $conn, string $schema, string $companyId): array {
    $stmt = $conn->prepare("SELECT schema_id, schema_name, qty, bonus_nominal
         FROM {$schema}.bonus_schema
         WHERE company_id = ? AND frequency = 'weekly' AND is_active = 1
         ORDER BY qty ASC");
    $stmt->bind_param('s', $companyId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** The highest tier reached with $items cups in a week (tiers sorted by qty ASC), or null when none. */
function bonusTierFor(array $schemas, int $items): ?array {
    $tier = null;
    foreach ($schemas as $s) {
        if ((int)$s['qty'] <= $items) {
            $tier = [
                'schema_id'     => $s['schema_id'],
                'schema_name'   => $s['schema_name'],
                'achieved_qty'  => (int)$s['qty'],
                'bonus_nominal' => (int)$s['bonus_nominal'],
            ];
        }
    }
    return $tier;
}

/**
 * Cups sold per abang between two dates, keyed by lowercase username. Cups only: add-ons (Topping / Add-on category)
 * do not count, a package counts each menu inside it, and a bundle counts for the abang it was recorded for
 * (created_for), not for the Owner / Mitra who typed it.
 */
function bonusItemsByDriver(mysqli $conn, string $schema, string $companyId, string $from, string $to): array {
    $stmt = $conn->prepare("SELECT COALESCE(t.created_for, t.created_by) AS created_by, COALESCE(SUM(" . trxNetQty('td') . "), 0) AS total_item
             FROM {$schema}.transaction t
             JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id
             LEFT JOIN {$schema}.menu m ON m.menu_id = td.menu_id
             LEFT JOIN {$schema}.category_menu c ON c.category_id = m.category_id
             WHERE t.company_id = ?
             AND t.status = 'completed'
             AND t.transaction_date BETWEEN ? AND ?
             AND COALESCE(c.category_name, '') NOT REGEXP '^(topping|add-?on)$'
             GROUP BY COALESCE(t.created_for, t.created_by)");
    $stmt->bind_param('sss', $companyId, $from, $to);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result() as $row) {
        $out[mb_strtolower($row['created_by'])] = (int)$row['total_item'];
    }
    $stmt->close();
    return $out;
}

/** What an abang earned for the Mon-Sat week starting $weekStart (a Monday), in rupiah. */
function bonusWeekAmounts(mysqli $conn, string $schema, string $companyId, string $weekStart, array $usernames): array {
    $weekEnd = (new DateTime($weekStart))->modify('+5 days')->format('Y-m-d');
    $schemas = bonusWeeklySchemas($conn, $schema, $companyId);
    $items = bonusItemsByDriver($conn, $schema, $companyId, $weekStart, $weekEnd);
    $amounts = [];
    foreach ($usernames as $u) {
        $amounts[$u] = bonusTierFor($schemas, $items[mb_strtolower($u)] ?? 0)['bonus_nominal'] ?? 0;
    }
    return $amounts;
}
