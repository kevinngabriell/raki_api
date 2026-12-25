<?php
// Self-registration rules and account status, shared by account/register.php,
// account/login.php, account/otp.php and account/pending.php.
//
// The first half is pure (no DB) so it can be unit-tested; see
// account/tests/account_rules_test.php.

require_once __DIR__ . '/../core/Auth.php';

// RAKI's app_id in movira_core.app. The only definition: login, otp, forgot_password and refresh all use this one (A1-035).
const ACCOUNT_RAKI_APP_ID = '06660e87-37e7-491b-92c3-c772130eb57c';

// app_user.account_status values written by this API. The column is an ENUM (pending, waiting_payment, verified, suspended,
// disabled, rejected). Only 'verified' (and an empty value from a pre-registration row) may sign in; every other value, known or
// not, is refused (allowlist, A1-015). It used to be a blocklist, so 'waiting_payment' and any future status slipped through.
const ACCOUNT_STATUS_PENDING  = 'pending';
const ACCOUNT_STATUS_ACTIVE   = 'verified';
const ACCOUNT_STATUS_REJECTED = 'rejected';

// Roles an Owner may grant when approving a sign-up, by app_role_id (never by name: renaming or adding a role must not change
// who may be granted what). Owner is deliberately absent. ACCESS_ROLE_* live in core/Access.php.
const ACCOUNT_GRANTABLE_ROLE_IDS = ['app_role6902bc0633f27', 'app_role6902bc0cbb991', 'app_role6a2d1c8e22260']; // Mitra/Franchise, Abang, Outlet
// Roles that may look at other cashiers' sales (Owner, Mitra/Franchise).
const ACCOUNT_MANAGER_ROLE_IDS   = ['app_role6902bbb67a429', 'app_role6902bc0633f27'];

// Driver (Abang) sign-ups carry a company_id from the company code and wait for that outlet's owner.
// Mitra/Franchise sign-ups have no company yet and wait for the Movira team.
const ACCOUNT_TYPE_MITRA = 'mitra';
const ACCOUNT_TYPE_ABANG = 'abang';

// Characters for company codes: no 0/O/1/I/L so codes can be read out loud.
const ACCOUNT_COMPANY_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
const ACCOUNT_COMPANY_CODE_LENGTH = 8;
// Mitra/Franchise outlet name (app_company.company_name), same limit as Kasso's sign-up.
const ACCOUNT_BUSINESS_NAME_MAX = 100;

// Message shown on the login page as-is, or null when the account may log in.
// $driverSignup: the account has a company_id from a company code (Abang sign-up).
function accountStatusBlockMessage($status, bool $driverSignup = false): ?string {
    $status = strtolower(trim((string)$status));
    switch ($status) {
        case '':
        case ACCOUNT_STATUS_ACTIVE:
            return null;
        case ACCOUNT_STATUS_PENDING:
            return $driverSignup
                ? 'Akun kamu masih menunggu persetujuan owner outlet.'
                : 'Akun kamu masih menunggu verifikasi tim Movira.';
        case ACCOUNT_STATUS_REJECTED:
            return 'Pendaftaran akun kamu ditolak. Hubungi admin RAKI.';
        case 'suspended':
        case 'disabled':
        case 'inactive':
        case 'nonaktif':
            return 'Akun kamu nonaktif. Hubungi admin RAKI.';
        default:
            // waiting_payment and anything unknown: not verified, so not allowed.
            return 'Akun kamu belum aktif. Hubungi admin RAKI.';
    }
}

// True for a nonaktif account (deactivated, suspended or disabled). requireAuth() uses it to drop the
// session of a user who was deactivated while logged in.
function accountIsNonaktif($status): bool {
    return in_array(strtolower(trim((string)$status)), ['suspended', 'disabled', 'inactive', 'nonaktif'], true);
}

// Company code as typed by a driver: spaces and dashes dropped, upper case. "kr7-4qx2" => "KR74QX2".
function accountNormalizeCompanyCode($code): string {
    return strtoupper(preg_replace('/[\s\-]/', '', trim((string)$code)));
}

// A new random company code. Callers retry on a duplicate key (UNIQUE app_company.company_code).
function accountGenerateCompanyCode(): string {
    $alphabet = ACCOUNT_COMPANY_CODE_ALPHABET;
    $max = strlen($alphabet) - 1;
    $code = '';
    for ($i = 0; $i < ACCOUNT_COMPANY_CODE_LENGTH; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return $code;
}

// 0812…, +62 812…, 62-812… => 62812…. Returns null when the result isn't 62 + digits, 10–15 long.
function accountNormalizePhone($phone): ?string {
    $digits = preg_replace('/[\s\-().]/', '', trim((string)$phone));
    if (str_starts_with($digits, '+')) {
        $digits = substr($digits, 1);
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    }
    return preg_match('/^62\d{8,13}$/', $digits) ? $digits : null;
}

// The ways the same number may already be stored (older rows weren't normalized).
function accountPhoneVariants(string $normalized): array {
    $local = substr($normalized, 2);
    return [$normalized, '+' . $normalized, '0' . $local];
}

// Validates a self-registration body. Returns ['error' => message] (Indonesian, shown
// to the user as-is) or ['data' => cleaned fields].
function accountValidateRegistration($input): array {
    if (!is_array($input)) {
        return ['error' => 'Data pendaftaran tidak valid.'];
    }

    $username = trim((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $fullName = trim((string)($input['full_name'] ?? ''));
    $email    = trim((string)($input['email'] ?? ''));
    $appId    = trim((string)($input['app_id'] ?? ACCOUNT_RAKI_APP_ID));

    if ($username === '') {
        return ['error' => 'Username wajib diisi.', 'field' => 'username'];
    }
    if (!preg_match('/^[a-z0-9.]+$/', $username)) {
        return ['error' => 'Username hanya boleh berisi huruf kecil, angka, dan titik.', 'field' => 'username'];
    }
    if (strlen($username) > 50) {
        return ['error' => 'Username maksimal 50 karakter.', 'field' => 'username'];
    }
    if (($pwError = authPasswordPolicyError($password)) !== null) {
        return ['error' => $pwError, 'field' => 'password'];
    }
    if (accountIsBlockedPassword($password)) {
        return ['error' => 'Password ini tidak boleh dipakai. Buat password lain.', 'field' => 'password'];
    }
    if ($fullName === '') {
        return ['error' => 'Nama lengkap wajib diisi.', 'field' => 'full_name'];
    }
    if (mb_strlen($fullName) > 100) {
        return ['error' => 'Nama lengkap maksimal 100 karakter.', 'field' => 'full_name'];
    }
    if (trim((string)($input['phone_number'] ?? '')) === '') {
        return ['error' => 'Nomor HP wajib diisi.', 'field' => 'phone_number'];
    }
    $phone = accountNormalizePhone($input['phone_number']);
    if ($phone === null) {
        return ['error' => 'Nomor HP tidak valid. Gunakan nomor Indonesia yang diawali 62, 10–15 digit.', 'field' => 'phone_number'];
    }
    if ($email === '') {
        return ['error' => 'Email wajib diisi.', 'field' => 'email'];
    }
    if (strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['error' => 'Format email tidak valid.', 'field' => 'email'];
    }
    // This endpoint only signs people up for RAKI (login.php only accepts RAKI users).
    if ($appId !== ACCOUNT_RAKI_APP_ID) {
        return ['error' => 'App ID tidak valid.', 'field' => 'app_id'];
    }

    // Missing account_type = Mitra/Franchise (what older clients send).
    $accountType = strtolower(trim((string)($input['account_type'] ?? ACCOUNT_TYPE_MITRA)));
    if (!in_array($accountType, [ACCOUNT_TYPE_MITRA, ACCOUNT_TYPE_ABANG], true)) {
        return ['error' => 'Jenis akun tidak valid.', 'field' => 'account_type'];
    }
    $companyCode = '';
    $businessName = '';
    if ($accountType === ACCOUNT_TYPE_ABANG) {
        $companyCode = accountNormalizeCompanyCode($input['company_code'] ?? '');
        if ($companyCode === '') {
            return ['error' => 'Masukkan kode perusahaan dari owner outlet kamu.', 'field' => 'company_code'];
        }
    } else {
        // Mitra/Franchise names the outlet it owns; sign-up creates that outlet (app_company).
        $businessName = trim((string)($input['business_name'] ?? ''));
        if ($businessName === '') {
            return ['error' => 'Nama outlet wajib diisi.', 'field' => 'business_name'];
        }
        if (mb_strlen($businessName) > ACCOUNT_BUSINESS_NAME_MAX) {
            return ['error' => 'Nama outlet maksimal ' . ACCOUNT_BUSINESS_NAME_MAX . ' karakter.', 'field' => 'business_name'];
        }
    }

    return ['data' => [
        'username'      => $username,
        'password'      => $password,
        'full_name'     => $fullName,
        'phone_number'  => $phone,
        'email'         => $email,
        'app_id'        => $appId,
        'account_type'  => $accountType,
        'company_code'  => $companyCode,
        'business_name' => $businessName,
    ]];
}

// Languages the app can show.
const ACCOUNT_LANGUAGES = ['id', 'en'];

// Profile fields that change how the user signs in, so they need current_password.
const ACCOUNT_SENSITIVE_PROFILE_FIELDS = ['username', 'email', 'phone_number'];

// Validates a PATCH account/profile.php body against the user's current row. Only fields
// present in the body are touched, and a value equal to the current one is not a change.
// Returns ['error' => message] (Indonesian, shown as-is) or
// ['changes' => [column => new value], 'needs_password' => bool].
function accountValidateProfileUpdate($input, array $current): array {
    if (!is_array($input)) {
        return ['error' => 'Data profil tidak valid.'];
    }

    $changes = [];

    if (array_key_exists('first_name', $input)) {
        $firstName = is_string($input['first_name']) ? trim($input['first_name']) : '';
        if ($firstName === '') {
            return ['error' => 'Nama depan wajib diisi.', 'field' => 'first_name'];
        }
        if (mb_strlen($firstName) > 100) {
            return ['error' => 'Nama depan maksimal 100 karakter.', 'field' => 'first_name'];
        }
        if ($firstName !== (string)($current['first_name'] ?? '')) {
            $changes['first_name'] = $firstName;
        }
    }

    if (array_key_exists('username', $input)) {
        $username = is_string($input['username']) ? trim($input['username']) : '';
        if ($username === '') {
            return ['error' => 'Username wajib diisi.', 'field' => 'username'];
        }
        if (!preg_match('/^[a-z0-9.]+$/', $username)) {
            return ['error' => 'Username hanya boleh berisi huruf kecil, angka, dan titik.', 'field' => 'username'];
        }
        if (strlen($username) > 50) {
            return ['error' => 'Username maksimal 50 karakter.', 'field' => 'username'];
        }
        if ($username !== (string)($current['username'] ?? '')) {
            $changes['username'] = $username;
        }
    }

    if (array_key_exists('email', $input)) {
        $email = is_string($input['email']) ? trim($input['email']) : '';
        if ($email === '' || strlen($email) > 100 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['error' => 'Format email tidak valid.', 'field' => 'email'];
        }
        if ($email !== (string)($current['email'] ?? '')) {
            $changes['email'] = $email;
        }
    }

    if (array_key_exists('phone_number', $input)) {
        $phone = accountNormalizePhone(is_string($input['phone_number']) ? $input['phone_number'] : '');
        if ($phone === null) {
            return ['error' => 'Nomor HP tidak valid. Gunakan nomor Indonesia yang diawali 62, 10–15 digit.', 'field' => 'phone_number'];
        }
        // Older rows may hold 08… or +62…; the same number in another format is not a change.
        $currentPhone = accountNormalizePhone($current['phone_number'] ?? '');
        if ($phone !== $currentPhone) {
            $changes['phone_number'] = $phone;
        }
    }

    if (array_key_exists('language', $input)) {
        $language = is_string($input['language']) ? strtolower(trim($input['language'])) : '';
        if (!in_array($language, ACCOUNT_LANGUAGES, true)) {
            return ['error' => "Bahasa harus 'id' atau 'en'.", 'field' => 'language'];
        }
        if ($language !== (string)($current['language'] ?? '')) {
            $changes['language'] = $language;
        }
    }

    if (!$changes) {
        return ['error' => 'Tidak ada perubahan untuk disimpan.'];
    }

    return [
        'changes'        => $changes,
        'needs_password' => count(array_intersect(array_keys($changes), ACCOUNT_SENSITIVE_PROFILE_FIELDS)) > 0,
    ];
}

function accountIsGrantableRole(?string $appRoleId): bool {
    return $appRoleId !== null && in_array($appRoleId, ACCOUNT_GRANTABLE_ROLE_IDS, true);
}

function accountIsManagerRole(?string $appRoleId): bool {
    return $appRoleId !== null && in_array($appRoleId, ACCOUNT_MANAGER_ROLE_IDS, true);
}

// --- DB helpers ---

// app_role.role_name for a RAKI app_role_id (the JWT's `role` claim), or null.
function accountRoleName(mysqli $conn, ?string $appRoleId): ?string {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    if ($appRoleId === null || $appRoleId === '') {
        return null;
    }
    $stmt = $conn->prepare("SELECT role_name FROM {$coreSchema}.app_role WHERE app_role_id = ? AND app_id = ?");
    if (!$stmt) {
        return null;
    }
    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt->bind_param('ss', $appRoleId, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['role_name'] ?? null;
}

// Gives an outlet a company code and switches it on, when the outlet has none yet. A Mitra outlet starts
// with NULL (account/register.php), so its drivers could never sign up. An existing code is kept.
function accountIssueCompanyCodeIfMissing(mysqli $conn, string $companyId): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $app = ACCOUNT_RAKI_APP_ID;
    // UNIQUE(company_code): on a collision, retry with another code.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $code = accountGenerateCompanyCode();
        try {
            $stmt = $conn->prepare("UPDATE {$coreSchema}.app_company SET company_code = ?, company_code_active = 1 WHERE company_id = ? AND app_id = ? AND company_code IS NULL");
            $stmt->bind_param('sss', $code, $companyId, $app);
            $stmt->execute();
            $stmt->close();
            return;
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() !== 1062) {
                throw $e;
            }
        }
    }
    throw new Exception("Failed to issue company code for $companyId");
}

// --- Forgot password (account/forgot_password.php) ---

// Team decisions (docs/backend-endpoints-revamp.md §1): OTP valid 5 minutes, 3 wrong attempts burn the code
// (login OTP allows 5, see account/otp.php; the reset code is the stricter one because it leads to a password change),
// 8+ characters, and the old shared default password is never accepted as a new one.
const ACCOUNT_RESET_OTP_TTL_SECONDS = 300;
const ACCOUNT_RESET_RESEND_SECONDS  = 180;
const ACCOUNT_RESET_OTP_MAX_ATTEMPTS = 3;
const ACCOUNT_RESET_MIN_PASSWORD_LENGTH = 8; // same as AUTH_PASSWORD_MIN_BYTES (core/Auth.php)
const ACCOUNT_SHARED_DEFAULT_PASSWORD = 'raki12345';

function accountIsBlockedPassword($password): bool {
    return strtolower(trim((string)$password)) === ACCOUNT_SHARED_DEFAULT_PASSWORD;
}

// Why an account may not reset its password: 'pending' (waiting for approval), 'inactive' (rejected,
// suspended, disabled or nonaktif), or null when it may. NULL status = account from before self-registration.
function accountResetBlockReason($status): ?string {
    switch (strtolower(trim((string)$status))) {
        case ACCOUNT_STATUS_PENDING:
            return 'pending';
        case ACCOUNT_STATUS_REJECTED:
        case 'suspended':
        case 'disabled':
        case 'inactive':
        case 'nonaktif':
            return 'inactive';
        default:
            return null;
    }
}

// 6281234567890 => ••••••890 (last 3 digits only, B1/D2-005): shown back to the person who typed the number, nothing more.
function accountMaskPhoneTail(string $phone): string {
    $digits = preg_replace('/\D/', '', $phone);
    return '••••••' . substr($digits, -3);
}


// ---------------------------------------------------------------------------
// Username references (A3-032)
// ---------------------------------------------------------------------------

/**
 * Every raki-schema column that stores an app_user.username of a person who works in the app (abang, outlet, owner).
 * A rename moves them all, so history stays attached to the account. Deliberately left alone: log_request and audit_log (the log
 * records who they saw at that moment), and voucher_usage.user_id (that is the member who used the voucher, not an account username).
 * Add a column here when a new feature stores a username.
 */
const ACCOUNT_USERNAME_COLUMNS = [
    ['transaction', 'created_by'], ['transaction', 'created_for'], ['transaction', 'updated_by'], ['transaction', 'voided_by'],
    ['transaction_refund', 'created_by'], ['transaction_audit', 'actor'], ['work_session', 'user_id'],
    ['bonus_payout', 'username'], ['bonus_payout', 'paid_by'],
    ['user_notification_settings', 'username'], ['app_notification_read', 'username'],
    ['app_notification', 'user_id'], ['app_notification', 'created_by'],
    ['supply_payment', 'recorded_by'], ['finance_royalty_payment', 'recorded_by'], ['finance_royalty_payment', 'voided_by'],
    ['finance_royalty_rule', 'updated_by'], ['finance_expense', 'created_by'], ['finance_recurring', 'created_by'],
    ['setoran_cash', 'updated_by'], ['setoran_qris_flag', 'updated_by'], ['pos_sync_rejected', 'username'],
    ['sales_target', 'updated_by'], ['wa_recap_setting', 'updated_by'],
];

/**
 * Moves every stored reference from $old to $new. Call inside the transaction that renames the account.
 * A table or column this database does not have yet (a migration not applied) is skipped instead of failing the rename.
 * Returns the number of rows moved per "table.column", for the audit log.
 */
function accountRenameReferences(mysqli $conn, string $schema, string $old, string $new): array {
    $stmt = $conn->prepare('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = ?');
    $stmt->bind_param('s', $schema);
    $stmt->execute();
    $present = [];
    foreach ($stmt->get_result() as $r) $present[strtolower($r['table_name']) . '.' . strtolower($r['column_name'])] = true;
    $stmt->close();

    $moved = [];
    foreach (ACCOUNT_USERNAME_COLUMNS as [$table, $col]) {
        if (!isset($present["$table.$col"])) continue;
        $stmt = $conn->prepare("UPDATE {$schema}.`$table` SET `$col` = ? WHERE `$col` = ?");
        $stmt->bind_param('ss', $new, $old);
        $stmt->execute();
        if ($stmt->affected_rows > 0) $moved["$table.$col"] = $stmt->affected_rows;
        $stmt->close();
    }
    return $moved;
}
