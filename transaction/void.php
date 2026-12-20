<?php
// POST /transaction/void.php  { transaction_id, reason }
// A2-029 / B4: cancels a sale without deleting it. The row stays with status = 'voided', who and why; every report reads
// status = 'completed' (docs/DESIGN_VOID_REFUND.md). Owner / Mitra only. Refused (409) when the day's setoran is finished,
// when the sale is already voided, or when it has a refund: after the day is closed only a refund is possible.
// Effects, in one DB transaction: audit snapshot, status change, voucher code usable again, voucher usage removed.
// Bonus cups, session stock and the omzet drop out through the status filter. The member's stamp is taken back (core/Stamp.php).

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

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        jsonResponse(405, 'Method Not Allowed');
    }
    requireManager($decoded);

    $input = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
        jsonResponse(422, 'Invalid JSON body');
    }
    $trx = loadEditableTransaction($conn, $schema, $input['transaction_id'] ?? null, $decoded);
    $transactionId = (string)$trx['transaction_id'];
    $reason = transactionRequireReason($input['reason'] ?? null);
    $actor = (string)$decoded->username;

    $conn->begin_transaction();
    try {
        // Lock the sale so two requests cannot void (or refund) it at the same time.
        $stmt = $conn->prepare("SELECT status, company_id, transaction_date, total_amount FROM {$schema}.transaction WHERE transaction_id = ? FOR UPDATE");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $locked = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$locked) {
            $conn->rollback();
            jsonResponse(404, 'Transaction not found');
        }
        if ($locked['status'] === 'voided') {
            $conn->rollback();
            jsonResponse(409, 'Transaksi sudah dibatalkan', ['reason' => 'already_voided']);
        }

        $stmt = $conn->prepare("SELECT COUNT(*) FROM {$schema}.transaction_refund WHERE transaction_id = ?");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $hasRefund = (int)$stmt->get_result()->fetch_row()[0] > 0;
        $stmt->close();
        if ($hasRefund) {
            $conn->rollback();
            jsonResponse(409, 'Transaksi sudah punya refund, tidak bisa dibatalkan', ['reason' => 'has_refund']);
        }

        $date = substr((string)$locked['transaction_date'], 0, 10);
        $stmt = $conn->prepare("SELECT done FROM {$schema}.setoran_day WHERE company_id = ? AND setoran_date = ?");
        $stmt->bind_param('ss', $locked['company_id'], $date);
        $stmt->execute();
        $day = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($day && (int)$day['done'] === 1) {
            $conn->rollback();
            jsonResponse(409, 'Setoran hari itu sudah ditutup. Gunakan refund, atau buka setoran lagi lebih dulu.', ['reason' => 'day_closed']);
        }

        // The audit row is part of the same DB transaction: no audit trail, no void.
        writeTransactionAudit($conn, $schema, $trx, 'void', $decoded, $reason, transactionSnapshot($conn, $schema, $transactionId));

        $stmt = $conn->prepare("UPDATE {$schema}.transaction SET status = 'voided', voided_at = NOW(), voided_by = ?, void_reason = ? WHERE transaction_id = ? AND status = 'completed'");
        $stmt->bind_param('sss', $actor, $reason, $transactionId);
        $stmt->execute();
        $stmt->close();

        // A voucher code used by this sale becomes usable again, and its use no longer counts toward the voucher's limits.
        $stmt = $conn->prepare("UPDATE {$schema}.voucher_code SET used_at = NULL, used_by = NULL, transaction_id = NULL WHERE transaction_id = ?");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("DELETE FROM {$schema}.voucher_usage WHERE transaction_id = ?");
        $stmt->bind_param('s', $transactionId);
        $stmt->execute();
        $stmt->close();

        // The sale's stamp goes back with it (A2-031).
        stampReverse($conn, $schema, $transactionId, $actor);

        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    auditLog($conn, $decoded, 'transaction.void', 'transaction', $transactionId,
        ['status' => 'completed', 'total_amount' => (int)$trx['total_amount']], ['status' => 'voided'], $reason);
    jsonResponse(200, 'Transaksi dibatalkan', ['transaction_id' => $transactionId, 'status' => 'voided']);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError(DB::conn(), ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/transaction/void.php', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
