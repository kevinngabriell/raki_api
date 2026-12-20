<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function getCompanyDetails($conn, $company_id, $username, object $decoded){
    // A1-003: explicit columns, scoped to this app. company_code (the driver sign-up code) is for managers only.
    $codeCol = accessIsManager($decoded) ? 'company_code, company_code_active,' : '';
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt = $conn->prepare("SELECT company_id, $codeCol company_name, city, app_id, status, created_at, updated_at, qris_image_url, pic_contact
                            FROM {$coreSchema}.app_company WHERE company_id = ? AND app_id = ?");
    $stmt->bind_param('ss', $company_id, $appId);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    if ($result && $result->num_rows > 0) {
        $data = $result->fetch_assoc();
        $response = [
            'data' => $data,
            'pagination' => [
                'total' => 1,
                'page' => 1,
                'limit' => 1,
                'total_pages' => 1,
            ]
        ];
        jsonResponse(200, 'Company found', $response);
    } else {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 404,
            'endpoint'      => '/account/company.php',
            'method'        => 'GET',
            'error_message' => 'Company not found',
            'user_identifier' => $username ?? null,
            'company_id'      => $company_id ?? null,
        ]);
        jsonResponse(404, 'Company not found');
    }
}

try {
    $decoded = requireAuth();
    $conn = DB::conn();
    $token_username = $decoded->username;
    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'GET':
            $company_id = $_GET['company_id'] ?? null;
            if (!$company_id) {
                jsonResponse(400, 'company_id is required');
            }
            // A1-003: Owner may read any RAKI outlet, everybody else only their own company.
            $company_id = requireCompanyAccess($conn, $decoded, (string)$company_id);
            getCompanyDetails($conn, $company_id, $token_username, $decoded);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e){
    $conn = DB::conn();

    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/account/company.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
    ]);

    jsonResponse(500, 'Internal Server Error');
}

?>
