<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../notification/notification.php';
require_once '../notification/email.php';
require_once '../log.php';
require_once '../promo/engine.php';
require_once '../voucher/engine.php';
require_once '../setoran/lib.php';

require_once __DIR__ . '/create-transaction.php';

function getDetailTransaction($conn, $schema, $trx_id, $username, object $decoded){
    if (!$trx_id) {
        jsonResponse(400, 'trx_id is required');
    }

    // A2-001: only a transaction of an outlet the caller may access; staff (not Owner/Mitra) only their own sales.
    $allowedCompanies = accessCompanyIds($conn, $decoded);
    if (!$allowedCompanies) {
        jsonResponse(403, 'Kamu tidak punya akses ke transaksi ini');
    }
    [$inList, $inTypes] = accessInList($allowedCompanies);
    $scopeSql = " AND t.company_id IN ($inList)";
    $scopeTypes = $inTypes;
    $scopeParams = $allowedCompanies;
    if (!accessIsManager($decoded)) {
        $scopeSql .= " AND t.created_by = ?";
        $scopeTypes .= 's';
        $scopeParams[] = (string)$decoded->username;
    }

    $sql = "SELECT t.transaction_id, t.company_id, t.transaction_date, t.total_amount, t.created_at, t.created_by, t.updated_at, t.updated_by, t.queue_number, td.detail_id, td.menu_id, m.menu_name, td.package_id, p.package_name, td.quantity, td.subtotal, td.sugar_level, td.ice_level, t.total_item, tp.payment_id, tp.payment_method, tp.amount, tp.reference_no FROM {$schema}.transaction t JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id LEFT JOIN {$schema}.menu m ON m.menu_id = td.menu_id LEFT JOIN {$schema}.package p ON p.package_id = td.package_id LEFT JOIN {$schema}.transaction_payment tp ON tp.transaction_id = t.transaction_id WHERE t.transaction_id = ?" . $scopeSql;

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  $conn->error,
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
         ]);
        jsonResponse(500, 'Failed to prepare statement', ['error' => $conn->error]);
    }

    $stmt->bind_param('s' . $scopeTypes, $trx_id, ...$scopeParams);
    if (!$stmt->execute()) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  $stmt->error,
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
         ]);
        jsonResponse(500, 'Failed to execute statement', ['error' => $stmt->error]);
    }

    $result = $stmt->get_result();
    if ($result->num_rows === 0) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 404,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  'Transaction not found',
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
         ]);
        jsonResponse(404, 'Transaction not found');
    }

    $header = null;
    $items = [];
    $payments = [];

    // To avoid duplicated rows due to JOIN with transaction_payment,
    // track which detail_ids and payments we've already added.
    $seenDetailIds = [];
    $seenPayments = [];

    while ($row = $result->fetch_assoc()) {
        if ($header === null) {
            $header = [
                'transaction_id' => $row['transaction_id'],
                'company_id' => $row['company_id'],
                'transaction_date' => $row['transaction_date'],
                'total_item' => $row['total_item'],
                'total_amount' => moneyInt($row['total_amount']), // whole rupiah in every response (A2-047)
                'created_at' => $row['created_at'],
                'created_by' => $row['created_by'],
                'updated_at' => $row['updated_at'],
                'updated_by' => $row['updated_by'],
                'queue_number' => $row['queue_number'] !== null ? (int)$row['queue_number'] : null,
            ];
        }

        // Add each item only once per detail_id
        if (!isset($seenDetailIds[$row['detail_id']])) {
            $items[] = [
                'detail_id' => $row['detail_id'],
                'menu_id' => $row['menu_id'],
                'menu_name' => $row['menu_name'],
                'package_id' => $row['package_id'],
                'package_name' => $row['package_name'],
                'quantity' => (int)$row['quantity'],
                'subtotal' => moneyInt($row['subtotal']),
                'sugar_level' => $row['sugar_level'],
                'ice_level' => $row['ice_level'],
            ];
            $seenDetailIds[$row['detail_id']] = true;
        }

        // Add each payment only once (the detail JOIN repeats it per item)
        $paymentKey = $row['payment_id'];
        if ($paymentKey !== null && !isset($seenPayments[$paymentKey])) {
            $payments[] = [
                'payment_method' => $row['payment_method'],
                'amount' => moneyInt($row['amount']),
                'reference_no' => $row['reference_no'],
            ];
            $seenPayments[$paymentKey] = true;
        }
    }

    jsonResponse(200, 'Transaction detail fetched', [
        'transaction' => $header,
        'items' => $items,
        'payments' => $payments
    ]);
}

function getAllTransaction($conn, $schema, $company_id = null, $username = null, $page = 1, $limit = 10){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    $page = (int)$page;
    $limit = pageLimit($limit);
    if ($page < 1) { $page = 1; }

    $page = pageNumber($page);

    $offset = ($page - 1) * $limit;

    // company yang ingin di-exclude ketika tidak ada filter company_id
    $excludedCompanyId = ACCESS_DEV_COMPANY_ID;

    // Apakah ada filter company_id?
    $hasCompanyFilter = !empty($company_id);
    $hasUsernameFilter = !empty($username);

    // --- Hitung total data untuk pagination ---
    if ($hasCompanyFilter && $hasUsernameFilter) {
        $countSql = "SELECT COUNT(*) as total FROM {$schema}.transaction t WHERE t.company_id = ?  AND t.created_by = ?";
        $stmtCount = $conn->prepare($countSql);
        if (!$stmtCount) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/transaction/index.php',
                'method'        => 'GET',
                'error_message' =>  $conn->error,
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(500, 'Failed to prepare count statement', ['error' => $conn->error]);
        }
        $stmtCount->bind_param('ss', $company_id, $username);

    } else if ($hasCompanyFilter) {
        $countSql = "SELECT COUNT(*) as total FROM {$schema}.transaction t WHERE t.company_id = ?";
        $stmtCount = $conn->prepare($countSql);

        if (!$stmtCount) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/transaction/index.php',
                'method'        => 'GET',
                'error_message' =>  $conn->error,
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(500, 'Failed to prepare count statement', ['error' => $conn->error]);
        }

        $stmtCount->bind_param('s', $company_id);

    } else if ($hasUsernameFilter) {
        $countSql = "SELECT COUNT(*) as total FROM {$schema}.transaction t WHERE t.created_by = ?";
        $stmtCount = $conn->prepare($countSql);

        if (!$stmtCount) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/transaction/index.php',
                'method'        => 'GET',
                'error_message' =>  $conn->error,
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(500, 'Failed to prepare count statement', ['error' => $conn->error]);
        }

        $stmtCount->bind_param('s', $username);

    } else {
        $countSql = "SELECT COUNT(*) as total FROM {$schema}.transaction t WHERE t.company_id <> ?";
        $stmtCount = $conn->prepare($countSql);

        if (!$stmtCount) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/transaction/index.php',
                'method'        => 'GET',
                'error_message' =>  $conn->error,
                'user_identifier' => $username ?? null,
                'company_id'      => $decoded->company_id ?? null,
            ]);
            jsonResponse(500, 'Failed to prepare count statement', ['error' => $conn->error]);
        }

        $stmtCount->bind_param('s', $excludedCompanyId);
    }

    if (!$stmtCount->execute()) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  $stmtCount->error,
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(500, 'Failed to execute count statement', ['error' => $stmtCount->error]);
    }

    $countResult = $stmtCount->get_result();
    $totalRow = $countResult->fetch_assoc();
    $total = (int)($totalRow['total'] ?? 0);

    // --- Query data transaksi + nama company ---
    $baseSelect = "SELECT t.transaction_id, t.company_id, t.transaction_date, t.total_amount, t.created_at, t.created_by, t.updated_at, t.updated_by, t.total_item, ac.company_name FROM {$schema}.transaction t LEFT JOIN {$coreSchema}.app_company ac ON ac.company_id = t.company_id";

    if ($hasCompanyFilter && $hasUsernameFilter) {
        $sql = $baseSelect . " WHERE t.company_id = ? AND t.created_by = ? ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT ?, ?";
    } else if ($hasCompanyFilter) {
        $sql = $baseSelect . " WHERE t.company_id = ? ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT ?, ?";
    } else if ($hasUsernameFilter) {
        $sql = $baseSelect . " WHERE t.created_by = ? ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT ?, ?";
    } else {
        $sql = $baseSelect . " WHERE t.company_id <> ? ORDER BY t.transaction_date DESC, t.created_at DESC LIMIT ?, ?";
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  $conn->error,
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(500, 'Failed to prepare statement', ['error' => $conn->error]);
    }

    if ($hasCompanyFilter && $hasUsernameFilter) {
        $stmt->bind_param('ssii', $company_id, $username, $offset, $limit);

    } else if ($hasCompanyFilter) {
        $stmt->bind_param('sii', $company_id, $offset, $limit);

    } else if ($hasUsernameFilter) {
        $stmt->bind_param('sii', $username, $offset, $limit);

    } else {
        $stmt->bind_param('sii', $excludedCompanyId, $offset, $limit);
    }

    if (!$stmt->execute()) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'GET',
            'error_message' =>  $stmt->error,
            'user_identifier' => $username ?? null,
            'company_id'      => $decoded->company_id ?? null,
        ]);
        jsonResponse(500, 'Failed to execute statement', ['error' => $stmt->error]);
    }

    $result = $stmt->get_result();
    $transactions = [];
    while ($row = $result->fetch_assoc()) {
        // Whole rupiah / counts as numbers, like the detail and create responses (D8 / A2-047); MySQL hands DECIMAL back as a string.
        $row['total_amount'] = moneyInt($row['total_amount']);
        $row['total_item']   = $row['total_item'] !== null ? (int)$row['total_item'] : null;
        $transactions[] = $row;
    }

    $response = [
        'transactions' => $transactions,
        'pagination' => paginationMeta((int)$total, (int)$page, (int)$limit)
    ];

    jsonResponse(200, 'Success', $response);
}

// The transaction row if the caller may change it: same company as the token (legacy rule) or one of an Owner's outlets.
function loadEditableTransaction($conn, $schema, $transaction_id, object $decoded): array {
    if ($transaction_id === null || $transaction_id === '') {
        jsonResponse(400, 'Missing required fields (transaction_id)');
    }
    $stmt = $conn->prepare("SELECT * FROM {$schema}.transaction WHERE transaction_id = ? LIMIT 1");
    $stmt->bind_param('s', $transaction_id);
    $stmt->execute();
    $trx = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$trx) {
        jsonResponse(404, 'Transaction not found');
    }
    $own = $decoded->company_id ?? null;
    if ($trx['company_id'] !== $own && !in_array($trx['company_id'], accessCompanyIds($conn, $decoded), true)) {
        jsonResponse(403, 'You do not have permission to change this transaction');
    }
    return $trx;
}

/**
 * Full picture of a transaction (header, lines, payments, promos, voucher usage) as JSON, for the audit trail.
 */
function transactionSnapshot($conn, $schema, string $transaction_id): string {
    $snap = [];
    foreach (['transaction' => 'transaction', 'details' => 'transaction_detail', 'payments' => 'transaction_payment', 'promos' => 'transaction_promo', 'vouchers' => 'voucher_usage'] as $key => $table) {
        $stmt = $conn->prepare("SELECT * FROM {$schema}.$table WHERE transaction_id = ?");
        $stmt->bind_param('s', $transaction_id);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $snap[$key] = $key === 'transaction' ? ($rows[0] ?? null) : $rows;
    }
    return json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** Who did what to which sale, with the data as it was (A2-002 / A2-029). Throws when it cannot be written. */
function writeTransactionAudit($conn, $schema, array $trx, string $action, object $decoded, ?string $reason, string $snapshot): void {
    $stmt = $conn->prepare("INSERT INTO {$schema}.transaction_audit (transaction_id, company_id, action, actor, actor_role, reason, total_amount, snapshot, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())");
    $actor = (string)$decoded->username;
    $role  = (string)($decoded->role ?? '');
    $reason = $reason !== null ? mb_substr(trim($reason), 0, 255) : null;
    $total = (int)($trx['total_amount'] ?? 0);
    $stmt->bind_param('ssssssis', $trx['transaction_id'], $trx['company_id'], $action, $actor, $role, $reason, $total, $snapshot);
    $stmt->execute();
    $stmt->close();
}

function deleteTransaction ($conn, $schema, $transaction_id, object $decoded, $reason = null){
    $trx = loadEditableTransaction($conn, $schema, $transaction_id, $decoded);

    $conn->begin_transaction();

    try {
        // The audit row is part of the same DB transaction: no audit trail, no delete.
        writeTransactionAudit($conn, $schema, $trx, 'delete', $decoded, is_string($reason) ? $reason : null, transactionSnapshot($conn, $schema, (string)$transaction_id));

        // A voucher code used by this sale becomes usable again.
        $stmt = $conn->prepare("UPDATE {$schema}.voucher_code SET used_at = NULL, used_by = NULL, transaction_id = NULL WHERE transaction_id = ?");
        $stmt->bind_param('s', $transaction_id);
        $stmt->execute();
        $stmt->close();

        foreach (['transaction_detail', 'transaction_payment', 'transaction_promo', 'voucher_usage', 'setoran_qris_flag', 'transaction'] as $table) {
            $stmt = $conn->prepare("DELETE FROM {$schema}.$table WHERE transaction_id = ?");
            $stmt->bind_param('s', $transaction_id);
            $stmt->execute();
            $stmt->close();
        }

        $conn->commit();
        setoranReopen($conn, $schema, $trx['company_id'], $trx['transaction_date']);
        jsonResponse(200, 'Transaction deleted successfully');
    } catch (Throwable $e) {
        $conn->rollback();
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'DELETE',
            'error_message' => 'Failed to delete transaction: ' . $e->getMessage(),
            'exception'     => $e,
        ]);
        jsonResponse(500, 'Failed to delete transaction');
    }
}

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

try {
    $decoded = requireAuth();

    $conn = DB::conn();
    $schema = DB_SCHEMA;

    $token_username = $decoded->username;
    $token_company = $decoded->company_id ?? null;
    $method = $_SERVER['REQUEST_METHOD'];

    switch($method){
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                jsonResponse(400, 'Invalid JSON body');
            }
            createTransaction($conn, $schema, $input, $token_username, $decoded->role ?? null, $token_company);
            break;
        case 'GET':
            $company_id = $_GET['company_id'] ?? null;
            $username = $_GET['username'] ?? null;
            $page = $_GET['page'] ?? 1;
            $limit = $_GET['limit'] ?? 10;
            $trx_id = $_GET['trx_id'] ?? null;
            if($trx_id != null){
                getDetailTransaction($conn, $schema, (string)$trx_id, $token_username, $decoded);
            } else {
                // A2-001: query-string filters are requests, not rights.
                //  - staff: always their own company and their own sales;
                //  - Mitra: their own company, or an outlet they have access to;
                //  - Owner: any RAKI outlet, or (no company_id) all of them.
                if (!accessIsManager($decoded)) {
                    $company_id = (string)$token_company;
                    $username   = $token_username;
                } elseif (!empty($company_id)) {
                    requireCompanyAccess($conn, $decoded, (string)$company_id);
                } elseif (!accessIsOwner($decoded)) {
                    $company_id = (string)$token_company;
                }
                getAllTransaction($conn, $schema, $company_id, $username, $page, $limit);
            }
            break;
        case 'DELETE':
            // A2-002: deleting a sale is a manager action (Owner/Mitra). Staff cannot make their own sales disappear.
            requireManager($decoded);
            $transaction_id = $_GET['transaction_id'] ?? null;
            deleteTransaction($conn, $schema, $transaction_id, $decoded, $_GET['reason'] ?? null);
            break;
        case 'PUT':
            requireManager($decoded);
            $input = json_decode(file_get_contents('php://input'), true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
                jsonResponse(400, 'Invalid JSON body');
            }
            $existing = loadEditableTransaction($conn, $schema, $input['transaction_id'] ?? null, $decoded);
            if (!empty($existing['voucher_id'])) {
                jsonResponse(409, 'Transaksi dengan voucher tidak bisa diedit. Hapus lalu catat ulang.', ['reason' => 'has_voucher']);
            }
            $input['company_id'] = $existing['company_id'];
            // A2-029: keep what the sale looked like before this edit (best effort: a missing audit table must not block edits).
            try {
                writeTransactionAudit($conn, $schema, $existing, 'update', $decoded, null, transactionSnapshot($conn, $schema, (string)$existing['transaction_id']));
            } catch (Throwable $e) {
                error_log('transaction_audit (update) failed: ' . $e->getMessage());
            }
            createTransaction($conn, $schema, $input, $token_username, $decoded->role ?? null, $token_company, $existing);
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
        'endpoint'      => '/transaction/index.php',
        'method'        => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
    ]);

    jsonResponse(500, 'Internal Server Error');
}

?>