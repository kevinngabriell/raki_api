<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function getPointsHistory($conn, $schema, $username, $company_id, array $params) {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    // 1. Resolve user_id
    $stmtUser = $conn->prepare("SELECT user_id FROM {$coreSchema}.app_user WHERE username = ? AND app_id = ? LIMIT 1");

    if (!$stmtUser) {
        jsonResponse(500, 'Failed to prepare statement');
    }

    $raki_app_id = ACCOUNT_RAKI_APP_ID;
    $stmtUser->bind_param('ss', $username, $raki_app_id);
    $stmtUser->execute();
    $userResult = $stmtUser->get_result();

    if (!$userResult || $userResult->num_rows === 0) {
        jsonResponse(404, 'User not found');
    }

    $user_id = $userResult->fetch_assoc()['user_id'];
    $stmtUser->close();

    // 2. Pagination
    $page   = isset($params['page'])  ? max(1, (int)$params['page'])  : 1;
    $limit  = pageLimit($params['limit'] ?? null, 15);
    $page = pageNumber($page);
    $offset = ($page - 1) * $limit;
    $filterType = !empty($params['type']) ? $params['type'] : null;

    // 3. Count query
    $sqlCount = "SELECT COUNT(*) AS total FROM {$schema}.member_point_ledger WHERE user_id = ? AND company_id = ?";
    $bindTypes = 'ss';
    $bindVals = [$user_id, $company_id];
    if ($filterType) {
        $sqlCount .= " AND type = ?";
        $bindTypes .= 's';
        $bindVals[] = $filterType;
    }

    $stmtCount = $conn->prepare($sqlCount);
    if (!$stmtCount) {
        jsonResponse(500, 'Failed to prepare statement');
    }
    $stmtCount->bind_param($bindTypes, ...$bindVals);
    $stmtCount->execute();
    $total = (int) $stmtCount->get_result()->fetch_assoc()['total'];
    $stmtCount->close();

    // 4. Data query
    $sqlData = "SELECT ledger_id AS id,
                notes       AS description,
                points,
                type,
                created_at
         FROM {$schema}.member_point_ledger
         WHERE user_id = ? AND company_id = ?";
    $bindTypes2 = 'ss';
    $bindVals2 = [$user_id, $company_id];
    if ($filterType) {
        $sqlData .= " AND type = ?";
        $bindTypes2 .= 's';
        $bindVals2[] = $filterType;
    }
    $sqlData .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";
    $bindTypes2 .= 'ii';
    $bindVals2[] = $limit;
    $bindVals2[] = $offset;

    $stmtData = $conn->prepare($sqlData);
    if (!$stmtData) {
        jsonResponse(500, 'Failed to prepare statement');
    }
    $stmtData->bind_param($bindTypes2, ...$bindVals2);
    $stmtData->execute();
    $dataResult = $stmtData->get_result();

    $data = [];
    while ($row = $dataResult->fetch_assoc()) {
        $row['points'] = (int) $row['points'];
        $data[] = $row;
    }
    $stmtData->close();

    jsonResponse(200, 'Points history', [
        'data' => $data,
        'pagination' => paginationMeta((int)$total, (int)$page, (int)$limit),
    ]);
}

try {
    $decoded = requireAuth();

    $conn   = DB::conn();
    $schema = DB_SCHEMA;
    $method = $_SERVER['REQUEST_METHOD'];

    switch ($method) {
        case 'GET':
            getPointsHistory($conn, $schema, $decoded->username, $decoded->company_id, $_GET);
            break;
        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}

?>
