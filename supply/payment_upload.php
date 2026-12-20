<?php
// POST /supply/payment_upload.php { content_type: image/jpeg|image/png|image/webp, size: bytes }
// -> { upload_url, method: "PUT", headers: { "Content-Type": ... }, proof_key, expires_in }
// The browser PUTs the file straight to the object store with upload_url (same Content-Type), then sends proof_key to
// POST /supply/payment.php. The bytes never pass through this server (A3-029).
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

$decoded = requireAuth();
$conn = DB::conn();

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(405, 'Method Not Allowed');
    requireOwner($decoded); // same rule as payment.php: only pusat records payments
    $in = !empty($_POST) ? $_POST : (json_decode(file_get_contents('php://input'), true) ?? []);
    $type = strtolower(trim((string)($in['content_type'] ?? '')));
    $size = $in['size'] ?? null;
    if (!is_numeric($size)) jsonResponse(422, 'size wajib diisi (byte)');

    jsonResponse(200, 'OK', DirectUpload::ticket(ObjectStorage::fromEnv(), $type, (int)$size));
} catch (ApiException $e) {
    throw $e;
} catch (Throwable $e) {
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/supply/payment_upload.php', 'method' => 'POST',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
