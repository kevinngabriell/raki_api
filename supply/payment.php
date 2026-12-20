<?php
// POST /supply/payment.php { supply_order_id, amount, paid_on (YYYY-MM-DD), method: tunai|transfer, proof_key? }
// proof_key comes from POST /supply/payment_upload.php (the file goes straight to the bucket). Legacy: multipart with proof (image) still works.
// Payments of a Mitra's completed supply order to pusat. Partial payments are allowed; paying more than the
// remaining bill is refused. recorded_by comes from the token. The payments come back on order.php (list + detail).
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

$decoded = requireAuth();
$conn = DB::conn();
$schema = DB_SCHEMA;
$proofUrl = null;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(405, 'Method Not Allowed');
    // A3-005: only pusat (Owner) confirms money coming in. A Mitra owes the bill, so they must not be able to settle it themselves.
    requireOwner($decoded);
    rejectOversizedBody();

    $in = !empty($_POST) ? $_POST : (json_decode(file_get_contents('php://input'), true) ?? []);
    $orderId = trim((string)($in['supply_order_id'] ?? ''));
    if ($orderId === '') jsonResponse(422, 'supply_order_id wajib diisi');
    $amount = $in['amount'] ?? null;
    if (!is_numeric($amount) || (int)$amount <= 0) jsonResponse(422, 'amount harus lebih dari 0');
    $amount = (int)$amount;
    $paidOn = (string)($in['paid_on'] ?? date('Y-m-d'));
    $d = DateTime::createFromFormat('Y-m-d', $paidOn);
    if (!$d || $d->format('Y-m-d') !== $paidOn) jsonResponse(422, 'paid_on harus berformat YYYY-MM-DD');
    $method = (string)($in['method'] ?? '');
    if (!in_array($method, ['tunai', 'transfer'], true)) jsonResponse(422, 'method must be tunai or transfer');

    $stmt = $conn->prepare("SELECT supply_order_id, from_company_id, to_company_id, status, total_amount, COALESCE(shipping_cost, 0) AS shipping_cost FROM {$schema}.supply_order WHERE supply_order_id = ?");
    $stmt->bind_param('s', $orderId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $mine = accessCompanyIds($conn, $decoded);
    if (!$order || !in_array($order['to_company_id'], $mine, true)) {
        jsonResponse(404, 'Supply order not found');
    }
    if ($order['status'] !== 'completed' || !accessCompanyIsMitra($conn, $order['from_company_id'])) {
        jsonResponse(409, 'Pembayaran hanya untuk order Mitra yang sudah diterima', ['reason' => 'not_billable']);
    }

    // The proof never needs to pass through PHP: the client PUTs it to the bucket with a presigned URL (supply/payment_upload.php)
    // and sends only proof_key here. Checked BEFORE the transaction opens so a slow object store cannot hold the order row locked,
    // and a failed payment removes the file again below (A3-029).
    $proofUrl = null;
    $proofKey = trim((string)($in['proof_key'] ?? ''));
    if ($proofKey !== '') {
        $proofUrl = DirectUpload::claim(ObjectStorage::fromEnv(), $proofKey);
        $stmt = $conn->prepare("SELECT 1 FROM {$schema}.supply_payment WHERE proof_url = ? LIMIT 1");
        $stmt->bind_param('s', $proofUrl);
        $stmt->execute();
        $used = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        if ($used) {
            $proofUrl = null;
            jsonResponse(409, 'Bukti ini sudah dipakai pembayaran lain', ['reason' => 'proof_used']);
        }
    } elseif (!empty($_FILES['proof']) && ($_FILES['proof']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        [$proofUrl] = handle_menu_image_upload($_FILES['proof'], 'supply-payment', false);
    }

    $conn->begin_transaction();
    try {
        // Lock the order so two payments cannot both pass the "remaining" check.
        $stmt = $conn->prepare("SELECT supply_order_id FROM {$schema}.supply_order WHERE supply_order_id = ? FOR UPDATE");
        $stmt->bind_param('s', $orderId);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("SELECT COALESCE(SUM(amount), 0) FROM {$schema}.supply_payment WHERE supply_order_id = ?");
        $stmt->bind_param('s', $orderId);
        $stmt->execute();
        $paid = (int)$stmt->get_result()->fetch_row()[0];
        $stmt->close();
        $remaining = (int)$order['total_amount'] + (int)$order['shipping_cost'] - $paid;
        if ($amount > $remaining) {
            $conn->rollback();
            jsonResponse(409, 'Jumlah melebihi sisa tagihan (Rp ' . number_format($remaining, 0, ',', '.') . ')', ['reason' => 'over_payment', 'remaining' => $remaining]);
        }

        $id = 'spay' . bin2hex(random_bytes(8));
        $by = $decoded->username;
        $stmt = $conn->prepare("INSERT INTO {$schema}.supply_payment (payment_id, supply_order_id, amount, paid_on, method, proof_url, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('ssissss', $id, $orderId, $amount, $paidOn, $method, $proofUrl, $by);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        if ($proofUrl) delete_menu_image_urls([$proofUrl]);
        throw $e;
    }

    jsonResponse(201, 'Pembayaran dicatat', ['payment_id' => $id, 'remaining' => $remaining - $amount]);
} catch (ApiException $e) {
    throw $e;
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/supply/payment.php', 'method' => 'POST',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
