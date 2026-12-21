<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function getAllCompany($conn){
    $core = MOVIRA_CORE_SCHEMA;
    $stmt = $conn->prepare("SELECT company_id, company_name, EXISTS (SELECT 1 FROM {$core}.app_user u WHERE u.company_id = c.company_id AND u.app_id = c.app_id AND u.app_role_id = '" . ACCESS_ROLE_MITRA . "') AS is_mitra FROM {$core}.app_company c WHERE c.app_id = '" . ACCOUNT_RAKI_APP_ID . "' AND c.company_id != '" . ACCESS_DEV_COMPANY_ID . "' AND c.status = 'active' ORDER BY c.company_name");

    if (!$stmt) {
        jsonResponse(500, 'Failed to prepare statement');
    }

    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $data = array_map(fn($r) => ['is_mitra' => (bool)$r['is_mitra']] + $r, $result->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
        jsonResponse(200, 'Company found', ['data' => $data]);
    } else {
        $stmt->close();
        jsonResponse(404, 'Company not found');
    }
}

try {
    $decoded = requireAuth();
    requireOwner($decoded); // the list of ALL outlets: Owner only; a Mitra reads its own via account/company.php (A3-012)

    $conn = DB::conn();

    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'GET':
            getAllCompany($conn);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e){
    $conn = DB::conn();

    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}

?>