<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

// Company id for a company code: the id, false when the code is inactive, or null when no active
// company has it. A code that was replaced no longer exists, so it reads as "not found".
function accountFindCompanyByCode($conn, string $appId, string $code) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $stmt = $conn->prepare("SELECT company_id, company_code_active FROM {$coreSchema}.app_company WHERE company_code = ? AND app_id = ? AND status = 'active' LIMIT 1");
    $stmt->bind_param('ss', $code, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return null;
    }
    return (int)$row['company_code_active'] === 1 ? $row['company_id'] : false;
}

// Mitra/Franchise sign-up: creates the customer (one business, movira_core.customer) and its outlet
// (app_company) named by the owner. Both stay 'pending' until Owner approves (pending.php).
// No company code is issued (company_code NULL, inactive), so no driver can join through this outlet.
// The customer code follows the v1 rule in Movira's schema doc (§2.2.2): "V1-" + 6 chars of the id.
// Returns the new company_id.
function registerCreateOutletCompany($conn, string $appId, string $outletName): string {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $customerId = 'cust' . uniqid();
    $customerCode = 'V1-' . strtoupper(substr($customerId, -6));
    $companyId = 'comp' . uniqid();
    $status = 'pending';

    $stmtCustomer = $conn->prepare("INSERT INTO {$coreSchema}.customer (customer_id, customer_code, customer_name, status, notes, created_at, updated_at) VALUES (?, ?, ?, ?, 'Dibuat otomatis dari pendaftaran mitra', NOW(), NOW())");
    $stmtCustomer->bind_param('ssss', $customerId, $customerCode, $outletName, $status);
    $stmtCustomer->execute();
    $stmtCustomer->close();

    $stmt = $conn->prepare("INSERT INTO {$coreSchema}.app_company (company_id, customer_id, company_code, company_code_active, company_name, app_id, status, created_at, updated_at) VALUES (?, ?, NULL, 0, ?, ?, ?, NOW(), NOW())");
    $stmt->bind_param('sssss', $companyId, $customerId, $outletName, $appId, $status);
    $stmt->execute();
    $stmt->close();
    return $companyId;
}

// Self-registration. The account is created pending, with no role. Its company is set only from a valid company code (driver):
// any app_role_id the client sends is ignored (this endpoint is public, so trusting
// it would let anyone create an Owner). An Owner grants the role through
// account/pending.php, and login.php refuses pending/rejected accounts until then.
function register($conn, $input){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $conn = DB::conn();

    // A1-004: public endpoint that creates company/user rows (and lets people guess company codes): cap per IP.
    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('register_ip', getUserIP()), 10, 3600));

    $validated = accountValidateRegistration($input);
    if (isset($validated['error'])) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 400,
            'endpoint'      => '/account/register.php',
            'method'        => 'POST',
            'error_message' => $validated['error'],
            'user_identifier' => is_array($input) ? ($input['username'] ?? null) : null,
            'company_id'      => null,
        ]);
        jsonResponse(400, $validated['error']);
    }
    $data = $validated['data'];
    $username = $data['username'];

    // Usernames stay unique across every app: other endpoints (profile.php, forgot_password.php)
    // look users up by username alone.
    $stmtUser = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE username = ? LIMIT 1");
    $stmtUser->bind_param('s', $username);
    $stmtUser->execute();
    if ($stmtUser->get_result()->num_rows > 0) {
        jsonResponse(409, 'Username sudah dipakai');
    }

    // Phone numbers stay unique within RAKI: account/otp.php finds the user by phone_number,
    // and with two matches it would auto-create yet another account instead of logging in.
    $variants = accountPhoneVariants($data['phone_number']);
    $appId = $data['app_id'];
    $stmtPhone = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE app_id = ? AND phone_number IN (?, ?, ?) LIMIT 1");
    $stmtPhone->bind_param('ssss', $appId, $variants[0], $variants[1], $variants[2]);
    $stmtPhone->execute();
    if ($stmtPhone->get_result()->num_rows > 0) {
        jsonResponse(409, 'Nomor HP sudah terdaftar');
    }

    // Driver (Abang): the company code picks the outlet. The account keeps that company while it
    // is pending, so the outlet's owner can approve it. Mitra/Franchise has no company yet.
    $companyId = null;
    if ($data['account_type'] === ACCOUNT_TYPE_ABANG) {
        $companyId = accountFindCompanyByCode($conn, $appId, $data['company_code']);
        if ($companyId === null) {
            jsonResponse(400, 'Kode perusahaan tidak ditemukan. Cek lagi kode dari owner outlet kamu.');
        }
        if ($companyId === false) {
            jsonResponse(400, 'Kode perusahaan ini sudah tidak aktif. Minta kode terbaru ke owner outlet kamu.');
        }
    }

    // login.php escapes the password before password_verify(), so it has to be hashed the same way.
    $hashedPassword = password_hash(mysqli_real_escape_string($conn, $data['password']), PASSWORD_DEFAULT);
    $userID = "user" . uniqid();
    $status = ACCOUNT_STATUS_PENDING;

    // The outlet and the account are saved together: if the account insert fails, the outlet is rolled back too.
    $conn->begin_transaction();
    $pendingCompanyId = null;
    if ($data['account_type'] === ACCOUNT_TYPE_MITRA) {
        $pendingCompanyId = registerCreateOutletCompany($conn, $appId, $data['business_name']);
    }

    $stmtInsert = $conn->prepare("INSERT INTO {$coreSchema}.app_user (user_id, username, password, app_id, app_role_id, company_id, pending_company_id, first_name, phone_number, email, account_status, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, NOW())");
    $stmtInsert->bind_param('ssssssssss', $userID, $username, $hashedPassword, $appId, $companyId, $pendingCompanyId, $data['full_name'], $data['phone_number'], $data['email'], $status);

    try {
        $inserted = $stmtInsert->execute();
        $errno = $inserted ? 0 : $stmtInsert->errno;
        $error = $inserted ? '' : $stmtInsert->error;
    } catch (mysqli_sql_exception $e) {
        $inserted = false;
        $errno = $e->getCode();
        $error = $e->getMessage();
    }

    if (!$inserted) {
        $conn->rollback();
        // Lost a race with a concurrent sign-up for the same username.
        if ($errno === 1062) {
            jsonResponse(409, 'Username sudah dipakai');
        }
        throw new Exception('Failed to create user: ' . $error);
    }
    $conn->commit();

    $message = $data['account_type'] === ACCOUNT_TYPE_ABANG
        ? 'Pendaftaran berhasil. Akun kamu menunggu persetujuan owner outlet.'
        : 'Pendaftaran berhasil. Tim Movira akan memverifikasi akun kamu sebelum bisa dipakai.';
    jsonResponse(201, $message, [
        'username'       => $username,
        'account_status' => $status,
        'account_type'   => $data['account_type'],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $conn = DB::conn();

    switch($method){
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            register($conn, $input);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Exception $e){
    $conn = DB::conn();

    logApiError($conn, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/account/register.php',
        'method'        => '',
        'error_message' => $e->getMessage(),
    ]);

    jsonResponse(500, 'Internal Server Error');
}


?>
