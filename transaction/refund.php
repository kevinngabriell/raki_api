<?php
// POST /transaction/refund.php  { transaction_id, amount, method, reason, items? }
// GET  /transaction/refund.php?transaction_id=...  -> refunds of one sale
// A2-029 / B4: gives money back for part (or all) of a sale, without touching the sale row. The refund is recorded on TODAY's
// date, not the sale's date, so a setoran that was already finished never changes; reports and setoran subtract it on its own
// date (docs/DESIGN_VOID_REFUND.md). Owner / Mitra only.
// Rules: sale must be 'completed'; within TRANSACTION_REFUND_WINDOW_DAYS of the sale; total refunded <= total_amount;
// method must be one the sale was paid with. `items` ([{detail_id, quantity}]) gives those cups back: bonus cups, session
// stock and cup reports subtract them (transaction_refund_item, trxNetQty). Without items only money is returned.

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/lib.php';

try {
    $decoded = requireAuth();
    $conn = DB::conn();
    $schema = DB_SCHEMA;
    requireManager($decoded);

    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        $trx = loadEditableTransaction($conn, $schema, $_GET['transaction_id'] ?? null, $decoded);
        $stmt = $conn->prepare("SELECT refund_id, refund_date, amount, method, reason, items, created_by, created_at FROM {$schema}.transaction_refund WHERE transaction_id = ? ORDER BY created_at");
        $stmt->bind_param('s', $trx['transaction_id']);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as &$r) {
            $r['amount'] = (int)$r['amount'];
            $r['items'] = $r['items'] !== null ? json_decode($r['items'], true) : null;
        }
        unset($r);
        jsonResponse(200, 'Refunds fetched', ['refunds' => $rows]);
    }
    if ($method !== 'POST') {
        jsonResponse(405, 'Method Not Allowed');
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
        jsonResponse(422, 'Invalid JSON body');
    }
    $trx = loadEditableTransaction($conn, $schema, $input['transaction_id'] ?? null, $decoded);
    $transactionId = (string)$trx['transaction_id'];
    $reason = transactionRequireReason($input['reason'] ?? null);

    $amountRaw = $input['amount'] ?? null;
    if (!is_int($amountRaw) && !(is_string($amountRaw) && ctype_digit($amountRaw))) {
        jsonResponse(422, 'amount harus berupa bilangan bulat rupiah');
    }
    $amount = (int)$amountRaw;
    if ($amount <= 0) {
        jsonResponse(422, 'amount harus lebih dari 0');
    }
    $payMethod = is_string($input['method'] ?? null) ? trim($input['method']) : '';
    if ($payMethod === '') {
        jsonResponse(422, 'method wajib diisi');
    }

    $items = null;
    if (isset($input['items'])) {
        if (!is_array($input['items'])) {
            jsonResponse(422, 'items harus berupa daftar');
        }
        $items = [];
        foreach ($input['items'] as $it) {
            $detailId = is_array($it) ? ($it['detail_id'] ?? null) : null;
            $qty = is_array($it) ? ($it['quantity'] ?? null) : null;
            if (!is_string($detailId) || $detailId === '' || !is_int($qty) || $qty <= 0) {
                jsonResponse(422, 'Setiap item butuh detail_id dan quantity bilangan bulat > 0');
            }
            if (isset($items[$detailId])) {
                jsonResponse(422, 'detail_id tidak boleh dobel', ['detail_id' => $detailId]);
            }
            $items[$detailId] = ['detail_id' => $detailId, 'quantity' => $qty];
        }
    }
    $actor = (string)$decoded->username;
    $refundId = 'rfd' . bin2hex(random_bytes(8));

    $conn->begin_transaction();
    try {
        // Lock the sale: concurrent refunds / a void cannot both pass the checks below.
        $stmt = $conn->prepare("SELECT status, company_id, transaction_date, total_amount, DATEDIFF(CURDATE(), transaction_date) AS age_days FROM {$schema}.transaction WHERE transaction_id = ? FOR UPDATE");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $locked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$locked) {
            $conn->rollback();
            jsonResponse(404, 'Transaction not found');
        }
        if ($locked['status'] !== 'completed') {
            $conn->rollback();
            jsonResponse(409, 'Transaksi yang sudah dibatalkan tidak bisa di-refund', ['reason' => 'voided']);
        }
        if ((int)$locked['age_days'] > TRANSACTION_REFUND_WINDOW_DAYS) {
            $conn->rollback();
            jsonResponse(409, 'Batas refund ' . TRANSACTION_REFUND_WINDOW_DAYS . ' hari sejak transaksi sudah lewat', ['reason' => 'refund_window_passed']);
        }

        $stmt = $conn->prepare("SELECT COUNT(*) FROM {$schema}.transaction_payment WHERE transaction_id = ? AND payment_method = ?");
        $stmt->bind_param('ss', $transactionId, $payMethod);
        $stmt->execute();
        $paidWith = (int)$stmt->get_result()->fetch_row()[0] > 0;
        $stmt->close();
        if (!$paidWith) {
            $conn->rollback();
            jsonResponse(422, 'method harus salah satu metode pembayaran transaksi asal');
        }

        $stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) FROM {$schema}.transaction_refund WHERE transaction_id = ?");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $already = (int)$stmt->get_result()->fetch_row()[0];
        $stmt->close();
        $total = moneyInt($locked['total_amount']);
        if ($already + $amount > $total) {
            $conn->rollback();
            jsonResponse(422, 'Total refund melebihi total transaksi', ['total_amount' => $total, 'already_refunded' => $already, 'max_refund' => max(0, $total - $already)]);
        }

        $itemRows = []; // one per transaction_detail row that gives its cups back
        if ($items !== null) {
            // Only lines of this sale, no more than what is left after earlier refunds. A package line is refunded as a whole:
            // its rows (same package_id and line_no) all carry the quantity.
            $stmt = $conn->prepare("SELECT d.detail_id, d.menu_id, d.package_id, d.line_no, d.quantity,
                    COALESCE((SELECT SUM(ri.quantity) FROM {$schema}.transaction_refund_item ri WHERE ri.detail_id = d.detail_id), 0) AS refunded
                FROM {$schema}.transaction_detail d WHERE d.transaction_id = ?");
            $stmt->bind_param('s', $transactionId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $byId = [];
            foreach ($rows as $r) { $byId[$r['detail_id']] = $r; }
            $lineRefund = []; // package line key => true, so one package line is not refunded twice in a request
            foreach ($items as $it) {
                $d = $byId[$it['detail_id']] ?? null;
                if ($d === null) {
                    $conn->rollback();
                    jsonResponse(422, 'Item bukan bagian dari transaksi ini', ['detail_id' => $it['detail_id']]);
                }
                $group = [$d];
                if ($d['package_id'] !== null) {
                    $key = $d['package_id'] . '|' . $d['line_no'];
                    if (isset($lineRefund[$key])) {
                        $conn->rollback();
                        jsonResponse(422, 'Satu paket tidak boleh dobel', ['detail_id' => $it['detail_id']]);
                    }
                    $lineRefund[$key] = true;
                    $group = array_values(array_filter($rows, fn($r) => $r['package_id'] === $d['package_id'] && $r['line_no'] === $d['line_no']));
                }
                foreach ($group as $g) {
                    if ((int)$g['quantity'] - (int)$g['refunded'] < $it['quantity']) {
                        $conn->rollback();
                        jsonResponse(422, 'Item refund melebihi yang masih tersisa', ['detail_id' => $g['detail_id'], 'remaining' => max(0, (int)$g['quantity'] - (int)$g['refunded'])]);
                    }
                    $itemRows[] = ['detail_id' => $g['detail_id'], 'quantity' => $it['quantity']];
                }
            }
        }

        $itemsJson = $items === null ? null : json_encode(array_values($items), JSON_UNESCAPED_UNICODE);
        $stmt = $conn->prepare("INSERT INTO {$schema}.transaction_refund (refund_id, transaction_id, company_id, refund_date, amount, method, reason, items, created_by, created_at) VALUES (?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param('sssissss', $refundId, $transactionId, $locked['company_id'], $amount, $payMethod, $reason, $itemsJson, $actor);
        $stmt->execute();
        $stmt->close();

        // Cups given back: bonus, session stock and cup reports read these rows (trxNetQty).
        if ($itemRows) {
            $stmt = $conn->prepare("INSERT INTO {$schema}.transaction_refund_item (refund_id, transaction_id, detail_id, quantity) VALUES (?, ?, ?, ?)");
            foreach ($itemRows as $ir) {
                $stmt->bind_param('sssi', $refundId, $transactionId, $ir['detail_id'], $ir['quantity']);
                $stmt->execute();
            }
            $stmt->close();
        }

        writeTransactionAudit($conn, $schema, $trx, 'refund', $decoded, $reason, transactionSnapshot($conn, $schema, $transactionId));
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    auditLog($conn, $decoded, 'transaction.refund', 'transaction', $transactionId, null,
        ['refund_id' => $refundId, 'amount' => $amount, 'method' => $payMethod], $reason);
    jsonResponse(201, 'Refund dicatat', ['refund_id' => $refundId, 'transaction_id' => $transactionId, 'amount' => $amount,
        'total_refunded' => $already + $amount, 'remaining' => $total - $already - $amount]);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError(DB::conn(), ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/transaction/refund.php', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
