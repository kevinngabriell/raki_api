<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/account_rules.php';

// Owner review of self-registered accounts (account/register.php creates them pending).
//   GET   ?page=1&limit=20                        list pending sign-ups
//   PATCH { user_id, action: approve, app_role_id, company_id? }
//   PATCH { user_id, action: reject, reason? }

// Which pending sign-ups this reviewer may see. Owner: every sign-up without a company (Mitra
// sign-ups) plus pending drivers of the companies they can access. Mitra/Franchise: only pending
// drivers of their own outlet. $companyIds is the reviewer's accessible companies.
function pendingScopeSql(bool $isOwner, array $companyIds, array &$params): string {
    if (!$companyIds) {
        return $isOwner ? 'company_id IS NULL' : '1 = 0';
    }
    $marks = implode(', ', array_fill(0, count($companyIds), '?'));
    foreach ($companyIds as $id) {
        $params[] = $id;
    }
    return $isOwner
        ? "(company_id IS NULL OR company_id IN ($marks))"
        : "company_id IN ($marks)";
}

function getPendingAccounts($conn, $decoded, bool $isOwner, $page, $limit){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $page  = max(1, (int)$page);
    $limit = pageLimit($limit);
    $page = pageNumber($page);
    $offset = ($page - 1) * $limit;

    $appId  = ACCOUNT_RAKI_APP_ID;
    $status = ACCOUNT_STATUS_PENDING;
    $scopeParams = [];
    $scope = pendingScopeSql($isOwner, accessCompanyIds($conn, $decoded), $scopeParams);

    $countParams = array_merge([$appId, $status], $scopeParams);
    $stmtCount = $conn->prepare("SELECT COUNT(*) AS total FROM {$coreSchema}.app_user WHERE app_id = ? AND account_status = ? AND $scope");
    $stmtCount->bind_param(str_repeat('s', count($countParams)), ...$countParams);
    $stmtCount->execute();
    $total = (int)$stmtCount->get_result()->fetch_assoc()['total'];
    $stmtCount->close();

    // Oldest first: whoever has been waiting longest gets reviewed first.
    $listParams = array_merge([$appId, $status], $scopeParams, [$offset, $limit]);
    $stmt = $conn->prepare("SELECT user_id, username, first_name AS full_name, phone_number, email, company_id, created_at FROM {$coreSchema}.app_user WHERE app_id = ? AND account_status = ? AND $scope ORDER BY created_at ASC, user_id ASC LIMIT ?, ?");
    $stmt->bind_param(str_repeat('s', count($listParams) - 2) . 'ii', ...$listParams);
    $stmt->execute();
    $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    // Driver = signed up with a company code (company_id set); Mitra/Franchise = none yet.
    foreach ($users as &$u) {
        $u['account_type'] = ($u['company_id'] ?? '') !== '' ? 'abang' : 'mitra';
    }
    unset($u);

    jsonResponse(200, 'Success', [
        'users' => $users,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function reviewPendingAccount($conn, $input, $decoded, bool $isOwner){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $userId = trim((string)($input['user_id'] ?? ''));
    $action = strtolower(trim((string)($input['action'] ?? '')));

    if ($userId === '') {
        jsonResponse(422, 'user_id wajib diisi.');
    }
    if (!in_array($action, ['approve', 'reject'], true)) {
        jsonResponse(422, "action harus 'approve' atau 'reject'.");
    }

    $appId = ACCOUNT_RAKI_APP_ID;
    $stmtUser = $conn->prepare("SELECT user_id, username, account_status, company_id, pending_company_id FROM {$coreSchema}.app_user WHERE user_id = ? AND app_id = ? LIMIT 1");
    $stmtUser->bind_param('ss', $userId, $appId);
    $stmtUser->execute();
    $user = $stmtUser->get_result()->fetch_assoc();
    $stmtUser->close();

    if (!$user) {
        jsonResponse(404, 'Akun tidak ditemukan.');
    }
    if (strtolower((string)$user['account_status']) !== ACCOUNT_STATUS_PENDING) {
        jsonResponse(409, 'Akun ini tidak sedang menunggu persetujuan.');
    }

    // Requested company: set when the sign-up used a company code (driver). Mitra may only review those of their own company.
    $requestedCompanyId = trim((string)($user['company_id'] ?? ''));
    $accessIds = accessCompanyIds($conn, $decoded);
    $isOutletDriver = $requestedCompanyId !== '';
    if ($isOutletDriver ? !in_array($requestedCompanyId, $accessIds, true) : !$isOwner) {
        jsonResponse(403, 'Akun ini bukan pendaftar outlet kamu.');
    }

    if ($action === 'reject') {
        $newStatus = ACCOUNT_STATUS_REJECTED;
        $pending = ACCOUNT_STATUS_PENDING;
        // The status change and the outlet cleanup succeed or fail together.
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("UPDATE {$coreSchema}.app_user SET account_status = ?, updated_at = NOW() WHERE user_id = ? AND account_status = ?");
            $stmt->bind_param('sss', $newStatus, $userId, $pending);
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                $conn->rollback();
                jsonResponse(409, 'Akun ini tidak sedang menunggu persetujuan.');
            }

            $rejectedOutletId = trim((string)($user['pending_company_id'] ?? ''));
            if ($rejectedOutletId !== '') {
                // A rejected Mitra's outlet and customer were never used. Soft-delete them: the rows stay for audit
                // and can be restored. Only rows still pending are touched.
                $stmtCustomer = $conn->prepare("UPDATE {$coreSchema}.customer c JOIN {$coreSchema}.app_company co ON co.customer_id = c.customer_id SET c.status = 'inactive' WHERE co.company_id = ? AND c.status = 'pending'");
                $stmtCustomer->bind_param('s', $rejectedOutletId);
                $stmtCustomer->execute();
                $stmtCustomer->close();
                $stmtOutlet = $conn->prepare("UPDATE {$coreSchema}.app_company SET is_deleted = 1, deleted_at = NOW(), status = 'inactive' WHERE company_id = ? AND status = 'pending'");
                $stmtOutlet->bind_param('s', $rejectedOutletId);
                $stmtOutlet->execute();
                $stmtOutlet->close();
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }

        // Who rejected whom, when and why lives in audit_log (A1-027); the reason is also echoed back to the reviewer.
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : null;
        auditLog($conn, $decoded, 'account.reject', 'user', $userId, ['account_status' => ACCOUNT_STATUS_PENDING], ['account_status' => $newStatus], $reason);
        jsonResponse(200, 'Pendaftaran ditolak', [
            'user_id'        => $userId,
            'username'       => $user['username'],
            'account_status' => $newStatus,
            'reason'         => $reason,
        ]);
    }

    // approve
    if ($requestedCompanyId !== '') {
        // Driver: the outlet is fixed by the company code they used.
        $givenCompany = trim((string)($input['company_id'] ?? ''));
        if ($givenCompany !== '' && $givenCompany !== $requestedCompanyId) {
            jsonResponse(422, 'Driver ini mendaftar dengan kode perusahaan lain.');
        }
        $companyId = $requestedCompanyId;
    } elseif (trim((string)($user['pending_company_id'] ?? '')) !== '') {
        // Mitra/Franchise: the outlet created at sign-up becomes this account's company.
        $companyId = trim((string)$user['pending_company_id']);
        $activatesOutlet = true;
    } else {
        $ownerCompanyId = $decoded->company_id ?? null;
        if (!$ownerCompanyId) {
            jsonResponse(422, 'Akun owner tidak terhubung ke perusahaan.');
        }
        $companyId = trim((string)($input['company_id'] ?? '')) ?: $ownerCompanyId;
        if ($companyId !== $ownerCompanyId && !in_array($companyId, $accessIds, true)) {
            jsonResponse(403, 'Hanya bisa menyetujui akun untuk outlet milikmu sendiri.');
        }
    }

    $appRoleId = trim((string)($input['app_role_id'] ?? ''));
    if ($appRoleId === '') {
        jsonResponse(422, 'app_role_id wajib diisi.');
    }
    $roleName = accountRoleName($conn, $appRoleId);
    if ($roleName === null) {
        jsonResponse(422, 'app_role_id tidak valid.');
    }
    // By role id, not by name: a new role called e.g. "Outlet Admin" must not become grantable by accident (A1-015).
    if (!accountIsGrantableRole($appRoleId)) {
        jsonResponse(403, "Role $roleName tidak bisa diberikan lewat persetujuan akun.");
    }
    if ($requestedCompanyId !== '' && $appRoleId !== ACCESS_ROLE_ABANG) {
        jsonResponse(403, 'Pendaftar kode perusahaan hanya bisa disetujui sebagai Abang.');
    }

    $newStatus = ACCOUNT_STATUS_ACTIVE;
    $pending = ACCOUNT_STATUS_PENDING;
    $stmtReviewer = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE username = ? AND app_id = ? LIMIT 1");
    $reviewerName = (string)($decoded->username ?? '');
    $stmtReviewer->bind_param('ss', $reviewerName, $appId);
    $stmtReviewer->execute();
    $reviewerUserId = $stmtReviewer->get_result()->fetch_row()[0] ?? null;
    $stmtReviewer->close();
    // Everything the approval touches (user, outlet, customer, company code) succeeds or fails together; before, a failure
    // while issuing the code left a verified user next to a pending outlet with no code (A1-026).
    $conn->begin_transaction();
    try {
        // Who approved and when are kept on the row too (columns already in app_user).
        $stmt = $conn->prepare("UPDATE {$coreSchema}.app_user SET account_status = ?, app_role_id = ?, company_id = ?, approved_by_user_id = ?, approved_at = NOW(), updated_at = NOW() WHERE user_id = ? AND account_status = ?");
        $stmt->bind_param('ssssss', $newStatus, $appRoleId, $companyId, $reviewerUserId, $userId, $pending);
        $stmt->execute();
        $approved = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$approved) {
            $conn->rollback();
            jsonResponse(409, 'Akun ini tidak sedang menunggu persetujuan.');
        }

        if (!empty($activatesOutlet)) {
            // The outlet and its customer were 'pending' since sign-up; approval makes them active.
            $stmtOutlet = $conn->prepare("UPDATE {$coreSchema}.app_company SET status = 'active' WHERE company_id = ? AND status = 'pending'");
            $stmtOutlet->bind_param('s', $companyId);
            $stmtOutlet->execute();
            $stmtOutlet->close();
            $stmtCustomer = $conn->prepare("UPDATE {$coreSchema}.customer c JOIN {$coreSchema}.app_company co ON co.customer_id = c.customer_id SET c.status = 'active' WHERE co.company_id = ? AND c.status = 'pending'");
            $stmtCustomer->bind_param('s', $companyId);
            $stmtCustomer->execute();
            $stmtCustomer->close();
            // The outlet is live now: its drivers need a company code to sign up (none exists until this point).
            accountIssueCompanyCodeIfMissing($conn, $companyId);
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }

    auditLog($conn, $decoded, 'account.approve', 'user', $userId, ['account_status' => ACCOUNT_STATUS_PENDING], ['account_status' => $newStatus, 'app_role_id' => $appRoleId, 'company_id' => $companyId]);

    jsonResponse(200, 'Akun disetujui', [
        'user_id'        => $userId,
        'username'       => $user['username'],
        'account_status' => $newStatus,
        'app_role_id'    => $appRoleId,
        'role_name'      => $roleName,
        'company_id'     => $companyId,
    ]);
}

$decoded = requireAuth(); // also records the actor in the request log (A1-026)
$conn = DB::conn();

// Owner (Movira team) reviews every sign-up; Mitra/Franchise reviews drivers of its own outlet.
$isOwner = accessIsOwner($decoded);
if (!$isOwner && !accessIsMitra($decoded)) {
    jsonResponse(403, 'Hanya Owner atau Mitra yang bisa meninjau pendaftaran akun.');
}

switch ($_SERVER['REQUEST_METHOD']) {
    case 'GET':
        getPendingAccounts($conn, $decoded, $isOwner, $_GET['page'] ?? 1, $_GET['limit'] ?? 20);
        break;

    case 'PATCH':
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            jsonResponse(422, 'Invalid JSON body');
        }
        reviewPendingAccount($conn, $input, $decoded, $isOwner);
        break;

    default:
        jsonResponse(405, 'Method Not Allowed');
}
