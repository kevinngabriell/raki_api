<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function showStaticQRIS($conn, $company_id, $username){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    // Only what the till needs to show the QR; a column added to the table later is not sent to every device by accident (A2-027).
    $stmt = $conn->prepare("SELECT static_payment_id, company_id, qris_url, updated_at FROM {$coreSchema}.app_static_payment WHERE company_id = ?");
    $stmt->bind_param('s', $company_id);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if ($data) {
        jsonResponse(200, 'Static QRIS found', $data);
    }
    // A missing QRIS is a normal "not set up yet", not a server error.
    jsonResponse(404, 'Static QRIS not found');
}

$decoded = requireAuth();

try {
    $conn = DB::conn();

    $token_username = $decoded->username;
    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'GET':
            // Own outlet by default; another outlet's QR only for someone who manages it (Owner, or its Mitra), not for any till (A2-027).
            $company_id = $_GET['company_id'] ?? ($decoded->company_id ?? null);
            if (!is_string($company_id) || trim($company_id) === '') {
                jsonResponse(422, 'company_id query parameter is required');
            }
            if ($company_id !== ($decoded->company_id ?? null)) {
                requireCompanyAccess($conn, $decoded, $company_id);
            }

            showStaticQRIS($conn, $company_id, $token_username);
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
    }

} catch (Throwable $e){
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? null, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/pos/qris-static.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => $decoded->username ?? null,
        'company_id'      => $decoded->company_id ?? null,
    ]);
    jsonResponse(500, 'Internal Server Error');
}

?>