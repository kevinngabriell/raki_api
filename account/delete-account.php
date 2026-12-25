<?php
// DELETE /account/delete-account.php (D2-029). Store rule: an account that can be created in the app must be deletable in the app.
//   Body (JSON): { "username": "<account to delete, optional>", "current_password": "<required for self-deletion>" }
//
//   - Owner / Mitra delete a DRIVER (Abang) or EMPLOYEE (Outlet) account of an outlet they manage. No password needed.
//   - Owner / Mitra delete their own account. current_password is required.
//   - A driver or employee cannot delete anything in the app, not even themselves: 403.
//   - Owner and Mitra accounts of other people cannot be deleted here.
//
//   What happens: account_status = 'disabled', every session of that user is revoked (migration 013), and name, email,
//   phone numbers and password are removed. The username stays, so transaction history keeps pointing at a real row.
//   Idempotent: calling it again on an already deleted account gives the same answer.
//   -> { username, self, deleted: true }
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

// Roles that are deleted by an Owner/Mitra and cannot delete themselves in the app.
const ACCOUNT_DELETABLE_ROLE_IDS = [ACCESS_ROLE_ABANG, ACCESS_ROLE_OUTLET];
// Placeholder written where the name was. The row stays so that transactions still join to it.
const ACCOUNT_DELETED_NAME = 'Akun dihapus';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'DELETE') {
    jsonResponse(405, 'Method Not Allowed');
}

$decoded = requireAuth();
$conn    = DB::conn();
$input   = readJsonBody();

$coreSchema = MOVIRA_CORE_SCHEMA;
$appId      = ACCOUNT_RAKI_APP_ID;
$ownName    = (string)$decoded->username;
$target     = bodyString($input, 'username');
$self       = $target === '' || $target === $ownName;

// Loads the account row the deletion acts on (the caller's own, or the named one).
$loadRow = function (string $username) use ($conn, $coreSchema, $appId): ?array {
    $stmt = $conn->prepare("SELECT user_id, username, password, app_role_id, company_id, account_status
                            FROM {$coreSchema}.app_user WHERE username = ? AND app_id = ? LIMIT 1");
    $stmt->bind_param('ss', $username, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
};

if ($self) {
    if (!accessIsManager($decoded)) {
        jsonResponse(403, 'Akun driver atau karyawan tidak bisa dihapus dari dalam app. Hapus akun dilakukan oleh pemilik atau mitra.', ['reason' => 'not_allowed_role']);
    }
    $row = $loadRow($ownName);
    if ($row === null) {
        jsonResponse(404, 'User not found');
    }

    // Deleting your own account: prove it with the current password. Same lockout as the profile password check.
    $password = is_string($input['current_password'] ?? null) ? $input['current_password'] : '';
    if ($password === '') {
        jsonResponse(422, 'Password saat ini wajib diisi untuk menghapus akun.', ['field' => 'current_password']);
    }
    $pwKey = RateLimiter::key('delete_account_pw', $ownName);
    RateLimiter::enforce(RateLimiter::blocked($pwKey, 5, 900));
    if (authPasswordCheck($conn, $password, (string)$row['password']) === 'fail') {
        RateLimiter::enforce(RateLimiter::hit($pwKey, 5, 900));
        // 403, not 401: the token is fine, and 401 would sign the app out.
        jsonResponse(403, 'Password saat ini salah', ['field' => 'current_password', 'reason' => 'wrong_password']);
    }
    RateLimiter::clear($pwKey);
} else {
    if (!accessIsManager($decoded)) {
        jsonResponse(403, 'Hanya pemilik atau mitra yang bisa menghapus akun driver atau karyawan.', ['reason' => 'not_allowed_role']);
    }
    $row = $loadRow($target);
    if ($row === null) {
        jsonResponse(404, 'Akun tidak ditemukan');
    }
    if (!in_array((string)$row['app_role_id'], ACCOUNT_DELETABLE_ROLE_IDS, true)) {
        // Owner and Mitra accounts are not deleted from this endpoint.
        jsonResponse(403, 'Hanya akun driver atau karyawan yang bisa dihapus dari sini.', ['field' => 'username', 'reason' => 'not_deletable_role']);
    }
    $companyId = (string)($row['company_id'] ?? '');
    if ($companyId === '') {
        jsonResponse(403, 'Kamu tidak punya akses ke akun ini');
    }
    // Only inside an outlet the actor manages (Owner: any active outlet; Mitra: own outlet).
    requireCompanyAccess($conn, $decoded, $companyId);
}

$targetName = (string)$row['username'];
$userId     = (string)$row['user_id'];

$conn->begin_transaction();
try {
    $stmt = $conn->prepare("UPDATE {$coreSchema}.app_user
                            SET account_status = 'disabled', first_name = ?, email = NULL, phone_number = NULL, phone_e164 = NULL,
                                password = ?, updated_at = NOW()
                            WHERE user_id = ? AND app_id = ?");
    // The stored password becomes a random hash nobody knows, so even a re-enabled row cannot be signed into.
    $unusableHash = authPasswordHash(bin2hex(random_bytes(32)));
    $placeholder  = ACCOUNT_DELETED_NAME;
    $stmt->bind_param('ssss', $placeholder, $unusableHash, $userId, $appId);
    $stmt->execute();
    $stmt->close();

    // Every token issued so far stops working now (A1-005). requireActiveAccount also refuses a disabled account.
    authRevokeSessions($conn, $targetName);
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    throw $e;
}

auditLog(
    $conn,
    $decoded,
    'account.delete',
    'user',
    $userId,
    null,
    ['account_status' => 'disabled'],
    $self ? 'self-deletion' : 'deleted by ' . $ownName . ' (' . ($decoded->role ?? '') . ')'
);

if ($self && authCookieMode(getAuthHeaders())) {
    authClearCookie();
}

jsonResponse(200, 'Akun berhasil dihapus', ['username' => $targetName, 'self' => $self, 'deleted' => true]);
