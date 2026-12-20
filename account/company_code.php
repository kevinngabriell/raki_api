<?php
// Company codes that drivers (Abang) type when they sign up. Managed by the Movira team (Owner role).
//   GET   ?company_id=...                       current code and whether it is active (Owner, or Mitra for own outlet)
//   POST  { company_id }                        generate a new code; the previous one stops working at once
//   PATCH { company_id, is_active: true|false } switch the current code on or off
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

header("Content-Type: application/json");

function companyCodeRow($conn, string $companyId): array {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $app = ACCOUNT_RAKI_APP_ID;
    $stmt = $conn->prepare("SELECT company_id, company_name, company_code, company_code_active FROM {$coreSchema}.app_company WHERE company_id = ? AND app_id = ? LIMIT 1");
    $stmt->bind_param('ss', $companyId, $app);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        jsonResponse(404, 'Company not found');
    }
    return [
        'company_id'   => $row['company_id'],
        'company_name' => $row['company_name'],
        'company_code' => $row['company_code'],
        'is_active'    => (int)$row['company_code_active'] === 1,
    ];
}

try {
    $decoded = requireAuth();
    $conn = DB::conn();
    $method = $_SERVER['REQUEST_METHOD'];
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $app = ACCOUNT_RAKI_APP_ID;

    switch ($method) {
        case 'GET':
            // Owner (any outlet) and Mitra (own outlet only, via requireCompanyAccess) may read the code.
            requireManager($decoded);
            $companyId = requireCompanyAccess($conn, $decoded, $_GET['company_id'] ?? null);
            jsonResponse(200, 'Company code fetched', companyCodeRow($conn, $companyId));
            break;

        case 'POST':
            requireOwner($decoded);
            $input = json_decode(file_get_contents('php://input'), true);
            $companyId = requireCompanyAccess($conn, $decoded, is_array($input) ? ($input['company_id'] ?? null) : null);
            companyCodeRow($conn, $companyId); // 404 when the company does not exist

            // A new code replaces the old one. UNIQUE(company_code) makes a collision fail; retry with another code.
            $saved = false;
            for ($attempt = 0; $attempt < 5 && !$saved; $attempt++) {
                $code = accountGenerateCompanyCode();
                try {
                    $stmt = $conn->prepare("UPDATE {$coreSchema}.app_company SET company_code = ?, company_code_active = 1 WHERE company_id = ? AND app_id = ?");
                    $stmt->bind_param('sss', $code, $companyId, $app);
                    $stmt->execute();
                    $saved = true;
                    $stmt->close();
                } catch (mysqli_sql_exception $e) {
                    if ($e->getCode() !== 1062) {
                        throw $e;
                    }
                }
            }
            if (!$saved) {
                jsonResponse(500, 'Kode perusahaan gagal dibuat. Coba lagi.');
            }
            auditLog($conn, $decoded, 'company_code.regenerate', 'company', $companyId, null, null, 'old code stops working');
            jsonResponse(200, 'Kode perusahaan baru dibuat', companyCodeRow($conn, $companyId));
            break;

        case 'PATCH':
            requireOwner($decoded);
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input) || !array_key_exists('is_active', $input) || !is_bool($input['is_active'])) {
                jsonResponse(400, 'is_active wajib diisi (true atau false).');
            }
            $companyId = requireCompanyAccess($conn, $decoded, $input['company_id'] ?? null);
            $current = companyCodeRow($conn, $companyId);
            if ($current['company_code'] === null) {
                jsonResponse(409, 'Perusahaan ini belum punya kode. Buat kode dulu.');
            }
            $active = $input['is_active'] ? 1 : 0;
            $stmt = $conn->prepare("UPDATE {$coreSchema}.app_company SET company_code_active = ? WHERE company_id = ? AND app_id = ?");
            $stmt->bind_param('iss', $active, $companyId, $app);
            $stmt->execute();
            $stmt->close();
            auditLog($conn, $decoded, $active ? 'company_code.activate' : 'company_code.deactivate', 'company', $companyId);
            jsonResponse(200, $active ? 'Kode perusahaan diaktifkan' : 'Kode perusahaan dinonaktifkan', companyCodeRow($conn, $companyId));
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
    }
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError(DB::conn(), ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/account/company_code.php', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
