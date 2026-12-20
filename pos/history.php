<?php

require_once '../connection/db.php';
require_once __DIR__ . '/../transaction/lib.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/../account/account_rules.php';
require_once __DIR__ . '/history_lines.php';
require_once __DIR__ . '/../setoran/lib.php';

function getPosHistory($conn, $schema, $params, $decoded){
    $company_id = trim((string)($params['company_id'] ?? ''));
    if ($company_id === '') {
        jsonResponse(422, 'company_id is required');
    }

    $bounds = posHistoryDateBounds($params['start_date'] ?? null, $params['end_date'] ?? null);
    if (isset($bounds['error'])) {
        jsonResponse(422, $bounds['error']);
    }

    $page  = max(1, (int)($params['page'] ?? 1));
    $limit = pageLimit($params['limit'] ?? null);
    $page = pageNumber($page);
    $offset = ($page - 1) * $limit;

    $where = ['t.company_id = ?', "t.status = 'completed'"];
    $args  = [$company_id];

    if (accessIsManager($decoded)) {
        requireCompanyAccess($conn, $decoded, $company_id);
        $cashier = trim((string)($params['username'] ?? ''));
        if ($cashier !== '') {
            // A bundle is recorded under the abang it belongs to (created_for), not under the Owner / Mitra who typed it.
            $where[] = 'COALESCE(t.created_for, t.created_by) = ?';
            $args[]  = $cashier;
        }
    } else {
        if ($company_id !== (string)($decoded->company_id ?? '')) {
            jsonResponse(403, 'Tidak bisa melihat transaksi perusahaan lain.');
        }
        $where[] = 't.created_by = ?';
        $args[]  = (string)$decoded->username;
    }

    if ($bounds['from'] !== null) {
        $where[] = 't.transaction_date >= ?';
        $args[]  = $bounds['from'];
    }
    if ($bounds['until'] !== null) {
        $where[] = 't.transaction_date < ?';
        $args[]  = $bounds['until'];
    }

    // A transaction matches when any of its lines is a menu or package whose name contains the term.
    $search = trim((string)($params['search'] ?? ''));
    if ($search !== '') {
        $pattern = posHistoryLikePattern(mb_strtolower($search));
        $where[] = "EXISTS (SELECT 1 FROM {$schema}.transaction_detail sd
                            LEFT JOIN {$schema}.menu sm ON sm.menu_id = sd.menu_id
                            LEFT JOIN {$schema}.package sp ON sp.package_id = sd.package_id
                            WHERE sd.transaction_id = t.transaction_id
                              AND (LOWER(sm.menu_name) LIKE ? OR LOWER(sp.package_name) LIKE ?))";
        $args[] = $pattern;
        $args[] = $pattern;
    }

    $whereSql = implode(' AND ', $where);

    // Summary covers every matching transaction, not just this page.
    $summaryRow = DB::query(
        "SELECT COUNT(*) AS transaction_count, COALESCE(SUM(" . trxNetTotalItem('t') . "), 0) AS items_sold, COALESCE(SUM(t.total_amount), 0) AS total_revenue
         FROM {$schema}.transaction t WHERE $whereSql",
        $args
    )->fetch_assoc();
    $total = (int)$summaryRow['transaction_count'];

    $pageRows = DB::query(
        "SELECT t.transaction_id, t.transaction_date, t.created_at, t.queue_number, t.total_item, t.total_amount, COALESCE(t.discount_amount, 0) AS discount_amount,
                t.created_by, t.created_for, t.session_id, t.source, t.notes, t.sell_start, t.sell_end
         FROM {$schema}.transaction t WHERE $whereSql
         ORDER BY t.transaction_date DESC, t.created_at DESC
         LIMIT ?, ?",
        array_merge($args, [$offset, $limit])
    )->fetch_all(MYSQLI_ASSOC);

    $transactions = [];
    if ($pageRows) {
        $ids = array_column($pageRows, 'transaction_id');
        $in  = implode(', ', array_fill(0, count($ids), '?'));

        $detailByTrx = [];
        $detailRows = DB::query(
            "SELECT d.detail_id, d.transaction_id, d.menu_id, m.menu_name, d.package_id, p.package_name, d.line_no, d.quantity, d.subtotal, d.discount_amount, d.sugar_level, d.ice_level,
                    COALESCE((SELECT SUM(ri.quantity) FROM {$schema}.transaction_refund_item ri WHERE ri.detail_id = d.detail_id), 0) AS refunded
             FROM {$schema}.transaction_detail d
             LEFT JOIN {$schema}.menu m ON m.menu_id = d.menu_id
             LEFT JOIN {$schema}.package p ON p.package_id = d.package_id
             WHERE d.transaction_id IN ($in)
             ORDER BY d.transaction_id, d.detail_id",
            $ids
        );
        foreach ($detailRows as $row) {
            $detailByTrx[$row['transaction_id']][] = $row;
        }

        $paymentsByTrx = [];
        $paymentRows = DB::query(
            "SELECT transaction_id, payment_method, amount, reference_no
             FROM {$schema}.transaction_payment
             WHERE transaction_id IN ($in)
             ORDER BY transaction_id, created_at, payment_id",
            $ids
        );
        foreach ($paymentRows as $row) {
            $paymentsByTrx[$row['transaction_id']][] = [
                'payment_method' => $row['payment_method'],
                'amount'         => (int)$row['amount'],
                'reference_no'   => $row['reference_no'],
            ];
        }

        // Refund money per sale, so the list can show "sudah di-refund" and how much is still refundable.
        $refundedByTrx = [];
        foreach (DB::query("SELECT transaction_id, SUM(amount) AS amount FROM {$schema}.transaction_refund WHERE transaction_id IN ($in) GROUP BY transaction_id", $ids) as $row) {
            $refundedByTrx[$row['transaction_id']] = (int)$row['amount'];
        }

        $promoByTrx = [];
        $promoRows = DB::query(
            "SELECT transaction_id, promo_name FROM {$schema}.transaction_promo WHERE transaction_id IN ($in)",
            $ids
        );
        foreach ($promoRows as $row) {
            $promoByTrx[$row['transaction_id']] = $row['promo_name'];
        }

        // Who is an abang (older bundles have no `source`), and which sales of each day match the settlement.
        $abangs = [];
        $creators = array_values(array_unique(array_column($pageRows, 'created_by')));
        if ($creators) {
            $core = MOVIRA_CORE_SCHEMA;
            $cin = implode(',', array_fill(0, count($creators), '?'));
            foreach (DB::query("SELECT username FROM {$core}.app_user WHERE app_role_id = '" . ACCESS_ROLE_ABANG . "' AND username IN ($cin)", $creators) as $r) {
                $abangs[$r['username']] = true;
            }
        }
        $matchedByDay = [];
        $doneDays = [];
        $days = array_values(array_unique(array_column($pageRows, 'transaction_date')));
        foreach ($days as $day) {
            $matchedByDay[$day] = setoranMatchedTransactions($conn, $schema, $company_id, $day);
            $doneDays[$day] = false;
        }
        if ($days) {
            // One query for every day on the page (it was one per day).
            $dayIn = implode(',', array_fill(0, count($days), '?'));
            $stmtDone = $conn->prepare("SELECT setoran_date, done FROM {$schema}.setoran_day WHERE company_id = ? AND setoran_date IN ($dayIn)");
            $stmtDone->bind_param('s' . str_repeat('s', count($days)), $company_id, ...$days);
            $stmtDone->execute();
            foreach ($stmtDone->get_result() as $dr) {
                $doneDays[substr((string)$dr['setoran_date'], 0, 10)] = (bool)$dr['done'];
            }
            $stmtDone->close();
        }

        // Cups given back by item refunds, per sale (total_item is what was sold).
        $itemsRefundedByTrx = array_fill_keys($ids, 0);
        foreach (DB::query("SELECT transaction_id, SUM(quantity) AS q FROM {$schema}.transaction_refund_item WHERE transaction_id IN ($in) GROUP BY transaction_id", $ids) as $row) {
            $itemsRefundedByTrx[$row['transaction_id']] = (int)$row['q'];
        }

        foreach ($pageRows as $row) {
            $id = $row['transaction_id'];
            $isBundle = ($row['source'] ?? null) === 'bundle'
                || (($row['source'] ?? null) === null && isset($abangs[$row['created_by']]) && $row['session_id'] === null);
            $totalAmount = (int)round((float)$row['total_amount']);
            $discount = (int)$row['discount_amount'];
            $transactions[] = [
                'transaction_id'   => $id,
                'transaction_date' => $row['transaction_date'],
                'created_at'       => $row['created_at'],
                'queue_number'     => $row['queue_number'] !== null ? (int)$row['queue_number'] : null,
                'total_item'       => (int)$row['total_item'] - $itemsRefundedByTrx[$id],
                'refunded_amount'  => $refundedByTrx[$id] ?? 0,
                'gross_amount'     => $totalAmount + $discount,
                'discount_amount'  => $discount,
                'total_amount'     => $totalAmount,
                'promo_name'       => $promoByTrx[$id] ?? null,
                'created_by'       => $row['created_for'] ?? $row['created_by'],
                'recorded_by'      => $row['created_by'],
                'source'           => $isBundle ? 'bundle' : 'outlet',
                'notes'            => $row['notes'],
                'sell_start'       => $row['sell_start'],
                'sell_end'         => $row['sell_end'],
                'setoran_matched'  => $doneDays[$row['transaction_date']] || isset($matchedByDay[$row['transaction_date']][$id]),
                'lines'            => posHistoryBuildLines($detailByTrx[$id] ?? []),
                'payments'         => $paymentsByTrx[$id] ?? [],
            ];
        }
    }

    jsonResponse(200, 'Success', [
        'summary' => [
            'transaction_count' => $total,
            'items_sold'        => (int)$summaryRow['items_sold'],
            'total_revenue'     => (int)round((float)$summaryRow['total_revenue']),
        ],
        'transactions' => $transactions,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

$decoded = requireAuth();

try {
    $conn = DB::conn();
    $schema = DB_SCHEMA;

    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        jsonResponse(405, 'Method Not Allowed');
    }

    getPosHistory($conn, $schema, $_GET, $decoded);

} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? null, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/pos/history.php',
        'method'        => $_SERVER['REQUEST_METHOD'] ?? null,
        'error_message' => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => $decoded->username ?? null,
        'company_id'      => $decoded->company_id ?? null,
    ]);

    jsonResponse(500, 'Internal Server Error');
}
