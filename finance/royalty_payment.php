<?php
// Royalti payments of a Mitra to pusat (Owner only; partial payments allowed, over-payment refused).
//   POST   { company_id, month: "YYYY-MM", amount, paid_on, method: tunai|transfer }
//   DELETE ?payment_id        void a wrong payment (kept with voided_at/voided_by, ignored by every sum)
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once '../transaction/lib.php';
require_once 'lib.php';

$decoded = requireAuth();
$conn = DB::conn();
$schema = DB_SCHEMA;

try {
    requireOwner($decoded);
    switch ($_SERVER['REQUEST_METHOD']) {
        case 'POST':
            $in = json_decode(file_get_contents('php://input'), true);
            if (!is_array($in)) jsonResponse(422, 'Invalid JSON body');
            $companyId = trim((string)($in['company_id'] ?? ''));
            if ($companyId === '' || !accessCompanyIsMitra($conn, $companyId)) jsonResponse(422, 'company_id harus outlet Mitra');
            $month = (string)($in['month'] ?? '');
            if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) jsonResponse(422, 'month harus berformat YYYY-MM');
            if (!isset($in['amount']) || !is_numeric($in['amount']) || (int)$in['amount'] <= 0) jsonResponse(422, 'amount harus lebih dari 0');
            $amount = (int)$in['amount'];
            $paidOn = (string)($in['paid_on'] ?? date('Y-m-d'));
            $d = DateTime::createFromFormat('Y-m-d', $paidOn);
            if (!$d || $d->format('Y-m-d') !== $paidOn) jsonResponse(422, 'paid_on harus berformat YYYY-MM-DD');
            $method = (string)($in['method'] ?? '');
            if (!in_array($method, ['tunai', 'transfer'], true)) jsonResponse(422, 'method must be tunai or transfer');

            // One named lock per outlet and month, taken BEFORE the amount owed is read: "SUM(...) FOR UPDATE" locks nothing when there is
            // no payment yet, and an owed amount read earlier could be stale, so two payments could both pass the check (A3-030).
            $lockName = 'raki_royalty:' . substr(hash('sha256', $companyId . '|' . $month), 0, 40);
            $stmt = $conn->prepare('SELECT GET_LOCK(?, 5)');
            $stmt->bind_param('s', $lockName);
            $stmt->execute();
            $gotLock = (int)($stmt->get_result()->fetch_row()[0] ?? 0) === 1;
            $stmt->close();
            if (!$gotLock) jsonResponse(409, 'Pembayaran lain untuk bulan ini sedang diproses, coba lagi');

            try {
                // What the Mitra owes for that whole month, with the rule in force that month.
                $stmt = $conn->prepare("SELECT effective_from, type, percent, fixed FROM {$schema}.finance_royalty_rule WHERE company_id = ?");
                $stmt->bind_param('s', $companyId);
                $stmt->execute();
                $rules = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $stmt->close();
                $first = $month . '-01';
                $last = $month . '-' . financeDaysInMonth($month);
                if (!$rules) jsonResponse(409, 'Atur aturan royalti outlet ini dulu', ['reason' => 'no_rule']);
                if (!financeRuleAt($rules, $first)) jsonResponse(409, 'Belum ada aturan royalti yang berlaku di bulan ini', ['reason' => 'no_rule']);
                $stmt = $conn->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM {$schema}.transaction WHERE company_id = ? AND status = 'completed' AND transaction_date BETWEEN ? AND ?");
                $stmt->bind_param('sss', $companyId, $first, $last);
                $stmt->execute();
                $omzetMonth = (int)$stmt->get_result()->fetch_row()[0];
                $stmt->close();
                $net = max(0, $omzetMonth - transactionRefundedTotal($conn, $schema, $companyId, $first, $last));
                $owed = financeRoyaltyHistory($rules, [$month => $net], $first, $last);

                $conn->begin_transaction();
                try {
                    $stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) FROM {$schema}.finance_royalty_payment WHERE company_id = ? AND period = ? AND voided_at IS NULL FOR UPDATE");
                    $stmt->bind_param('ss', $companyId, $month);
                    $stmt->execute();
                    $paid = (int)$stmt->get_result()->fetch_row()[0];
                    $stmt->close();
                    if ($paid + $amount > $owed) {
                        $conn->rollback();
                        jsonResponse(409, 'Jumlah melebihi sisa royalti bulan ini (Rp ' . number_format(max(0, $owed - $paid), 0, ',', '.') . ')', ['reason' => 'over_payment', 'remaining' => max(0, $owed - $paid)]);
                    }
                    $id = 'rpay' . bin2hex(random_bytes(8));
                    $by = $decoded->username;
                    $stmt = $conn->prepare("INSERT INTO {$schema}.finance_royalty_payment (payment_id, company_id, period, amount, paid_on, method, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->bind_param('sssisss', $id, $companyId, $month, $amount, $paidOn, $method, $by);
                    $stmt->execute();
                    $stmt->close();
                    $conn->commit();
                    auditLog($conn, $decoded, 'royalty.payment', 'finance_royalty_payment', $id, null, ['company_id' => $companyId, 'period' => $month, 'amount' => $amount, 'method' => $method]);
                } catch (Throwable $e) {
                    $conn->rollback();
                    throw $e;
                }
            } finally {
                $stmtRel = $conn->prepare('SELECT RELEASE_LOCK(?)');
                $stmtRel->bind_param('s', $lockName);
                $stmtRel->execute();
                $stmtRel->close();
            }
            jsonResponse(201, 'Pembayaran royalti dicatat', ['payment_id' => $id, 'remaining' => $owed - $paid - $amount]);
            break;

        case 'DELETE':
            $id = trim((string)($_GET['payment_id'] ?? ''));
            if ($id === '') jsonResponse(422, 'payment_id wajib diisi');
            // Whose payment is it? Only somebody with access to that outlet may void it. The row stays (who voided it and when), so a
            // correction leaves a trail (A3-030).
            $stmt = $conn->prepare("SELECT company_id, period, amount, paid_on, method, recorded_by FROM {$schema}.finance_royalty_payment WHERE payment_id = ? AND voided_at IS NULL");
            $stmt->bind_param('s', $id);
            $stmt->execute();
            $before = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$before) jsonResponse(404, 'Pembayaran tidak ditemukan');
            requireCompanyAccess($conn, $decoded, $before['company_id']);
            $by = $decoded->username;
            $stmt = $conn->prepare("UPDATE {$schema}.finance_royalty_payment SET voided_at = NOW(), voided_by = ? WHERE payment_id = ? AND voided_at IS NULL");
            $stmt->bind_param('ss', $by, $id);
            $stmt->execute();
            $n = $stmt->affected_rows;
            $stmt->close();
            if ($n === 0) jsonResponse(404, 'Pembayaran tidak ditemukan');
            auditLog($conn, $decoded, 'royalty.payment_void', 'finance_royalty_payment', $id, $before, ['voided_by' => $by]);
            jsonResponse(200, 'Pembayaran dibatalkan');
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
    }
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/finance/royalty_payment.php', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
