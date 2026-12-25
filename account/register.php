<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';
require_once __DIR__ . '/turnstile.php';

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
    // Random ids: uniqid() is time based, guessable and can collide between two processes (A1-025).
    $customerId = 'cust' . bin2hex(random_bytes(10));
    $customerCode = 'V1-' . strtoupper(substr($customerId, -6));
    $companyId = 'comp' . bin2hex(random_bytes(10));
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
function register($conn, array $input){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $conn = DB::conn();

    // A1-004: public endpoint that creates company/user rows (and lets people guess company codes): cap per IP.
    RateLimiter::enforce(RateLimiter::hit(RateLimiter::key('register_ip', getUserIP()), 10, 3600));

    turnstileRequire($input);

    $validated = accountValidateRegistration($input);
    if (isset($validated['error'])) {
        logApiError($conn, [
            'error_level'   => 'warning',
            'http_status'   => 422,
            'endpoint'      => '/account/register.php',
            'method'        => 'POST',
            'error_message' => $validated['error'],
            'user_identifier' => is_string($input['username'] ?? null) ? $input['username'] : null,
            'company_id'      => null,
        ]);
        jsonResponse(422, $validated['error'], ['field' => $validated['field'] ?? null]);
    }
    $data = $validated['data'];
    $username = $data['username'];

    // The uniqueness checks below are SELECT-then-INSERT. Username has a UNIQUE index (caught as error 1062 further down), but the
    // phone number has none (the table is shared with the sibling apps), so two parallel sign-ups could both pass. A named
    // lock per phone number makes check + insert one critical section across all PHP processes (A1-025).
    $variants = accountPhoneVariants($data['phone_number']);
    $appId = $data['app_id'];
    $lockName = 'raki_register:' . $data['phone_number'];
    $stmtLock = $conn->prepare('SELECT GET_LOCK(?, 5)');
    $stmtLock->bind_param('s', $lockName);
    $stmtLock->execute();
    $gotLock = (int)($stmtLock->get_result()->fetch_row()[0] ?? 0) === 1;
    $stmtLock->close();
    if (!$gotLock) {
        jsonResponse(409, 'Pendaftaran dengan nomor ini sedang diproses. Coba lagi sebentar.');
    }
    try {
        registerCreateAccount($conn, $data, $variants, $appId);
    } finally {
        $stmtUnlock = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $stmtUnlock->bind_param('s', $lockName);
        $stmtUnlock->execute();
        $stmtUnlock->close();
    }
}

function registerCreateAccount($conn, array $data, array $variants, string $appId): never {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $username = $data['username'];

    // Usernames stay unique across every app: other endpoints (profile.php, forgot_password.php)
    // look users up by username alone.
    $stmtUser = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE username = ? LIMIT 1");
    $stmtUser->bind_param('s', $username);
    $stmtUser->execute();
    $usernameTaken = $stmtUser->get_result()->num_rows > 0;
    $stmtUser->close();
    if ($usernameTaken) {
        jsonResponse(409, 'Username sudah dipakai', ['field' => 'username', 'reason' => 'taken']);
    }

    // Phone numbers stay unique within RAKI: account/otp.php finds the user by phone_number,
    // and with two matches the login would be ambiguous.
    $stmtPhone = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE app_id = ? AND phone_number IN (?, ?, ?) LIMIT 1");
    $stmtPhone->bind_param('ssss', $appId, $variants[0], $variants[1], $variants[2]);
    $stmtPhone->execute();
    $phoneTaken = $stmtPhone->get_result()->num_rows > 0;
    $stmtPhone->close();
    if ($phoneTaken) {
        jsonResponse(409, 'Nomor HP sudah terdaftar', ['field' => 'phone_number', 'reason' => 'taken']);
    }

    // Driver (Abang): the company code picks the outlet. The account keeps that company while it
    // is pending, so the outlet's owner can approve it. Mitra/Franchise has no company yet.
    // Unknown and switched-off codes answer the same, so the message cannot be used to find which codes exist (A1-013).
    $companyId = null;
    if ($data['account_type'] === ACCOUNT_TYPE_ABANG) {
        $companyId = accountFindCompanyByCode($conn, $appId, $data['company_code']);
        if ($companyId === null || $companyId === false) {
            jsonResponse(422, 'Kode perusahaan tidak valid atau sudah tidak aktif. Minta kode terbaru ke owner outlet kamu.', ['field' => 'company_code']);
        }
    }

    // Raw password, hashed as typed (A1-014). Old accounts keep working: login.php upgrades their hash on the next sign-in.
    $hashedPassword = authPasswordHash($data['password']);
    $userID = 'user' . bin2hex(random_bytes(10));
    $status = ACCOUNT_STATUS_PENDING;

    // The outlet and the account are saved together: any failure below rolls both back.
    $conn->begin_transaction();
    try {
        $pendingCompanyId = null;
        if ($data['account_type'] === ACCOUNT_TYPE_MITRA) {
            $pendingCompanyId = registerCreateOutletCompany($conn, $appId, $data['business_name']);
        }

        $stmtInsert = $conn->prepare("INSERT INTO {$coreSchema}.app_user (user_id, username, password, app_id, app_role_id, company_id, pending_company_id, first_name, phone_number, email, account_status, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, NOW())");
        $stmtInsert->bind_param('ssssssssss', $userID, $username, $hashedPassword, $appId, $companyId, $pendingCompanyId, $data['full_name'], $data['phone_number'], $data['email'], $status);
        $stmtInsert->execute();
        $stmtInsert->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        // Lost a race with a concurrent sign-up for the same username.
        if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062) {
            jsonResponse(409, 'Username sudah dipakai', ['field' => 'username', 'reason' => 'taken']);
        }
        throw $e;
    }

    $message = $data['account_type'] === ACCOUNT_TYPE_ABANG
        ? 'Pendaftaran berhasil. Akun kamu menunggu persetujuan owner outlet.'
        : 'Pendaftaran berhasil. Tim Movira akan memverifikasi akun kamu sebelum bisa dipakai.';
    jsonResponse(201, $message, [
        'username'       => $username,
        'account_status' => $status,
        'account_type'   => $data['account_type'],
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    jsonResponse(405, 'Method Not Allowed');
}
register(DB::conn(), readJsonBody());
