<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

function createUOM($conn, $schema, $input, $token_username) {
    if (!isset($input['uom_name'])) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'POST',
            'error_message' => 'Missing required fields (uom_name)',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(400, 'Missing required fields (uom_name)');
    }

    $uom_name = $input['uom_name'];
    $now = getCurrentDateTimeJakarta();

    $stmt = $conn->prepare("SELECT uom_id FROM {$schema}.unit_of_measurement WHERE uom_name = ?");
    if (!$stmt) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'POST',
            'error_message' => 'Database query error',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $uom_name);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $stmt->close();
        jsonResponse(400, 'Unit of measurement already exists in database');
    }
    $stmt->close();

    $uomID = "uom" . bin2hex(random_bytes(8));

    $stmt = $conn->prepare("INSERT INTO {$schema}.unit_of_measurement (uom_id, uom_name, created_by, created_at) VALUES (?, ?, ?, ?)");
    if (!$stmt) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'POST',
            'error_message' => 'Database query error',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(500, 'Database query error');
    }

    $stmt->bind_param('ssss', $uomID, $uom_name, $token_username, $now);

    if ($stmt->execute()) {
        $stmt->close();
        jsonResponse(201, 'New unit of measurement has been created successfully', ['uom_name' => $uom_name]);
    } else {
        $stmt->close();
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'POST',
            'error_message' => 'Failed to create a new unit of measurement',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(500, 'Failed to create a new unit of measurement');
    }
}

function getAllUOM($conn, $schema, $params, $page = 1, $limit = 10) {
    $page = (int)$page;
    $limit = pageLimit($limit);
    $page = pageNumber($page);
    $offset = ($page - 1) * $limit;
    $search = '%' . ($params ?? '') . '%';

    $stmt = $conn->prepare("SELECT COUNT(*) as total FROM {$schema}.unit_of_measurement WHERE uom_name LIKE ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $search);
    $stmt->execute();
    $result = $stmt->get_result();
    $totalRow = $result->fetch_assoc();
    $total = (int)$totalRow['total'];
    $stmt->close();

    $query = "SELECT uom_id, uom_name FROM {$schema}.unit_of_measurement WHERE uom_name LIKE ? ORDER BY uom_name, uom_id LIMIT ? OFFSET ?";
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('sii', $search, $limit, $offset);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $data = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $response = [
            'data' => $data,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ]
        ];
        jsonResponse(200, 'Unit of measurement found', $response);
    } else {
        $stmt->close();
        jsonResponse(404, 'Unit of measurement not found');
    }
}

function getDetailUOM($conn, $schema, $uom_id) {
    $stmt = $conn->prepare("SELECT * FROM {$schema}.unit_of_measurement WHERE uom_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $uom_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result && $result->num_rows > 0) {
        $data = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $response = [
            'data' => $data,
            'pagination' => [
                'total' => 1,
                'page' => 1,
                'limit' => 1,
                'total_pages' => 1,
            ]
        ];
        jsonResponse(200, 'Unit of measurement found', $response);
    } else {
        $stmt->close();
        jsonResponse(404, 'Unit of measurement not found');
    }
}

function updateUOM($conn, $schema, $input, $token_username) {
    if (!isset($input['uom_id']) || !isset($input['uom_name'])) {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'PUT',
            'error_message' => 'Missing required fields (uom_id and uom_name)',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(400, 'Missing required fields (uom_id and uom_name)');
    }

    $uom_id = $input['uom_id'];
    $uom_name = $input['uom_name'];

    $stmt = $conn->prepare("SELECT uom_id FROM {$schema}.unit_of_measurement WHERE uom_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $uom_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $stmt->close();

        $stmt = $conn->prepare("UPDATE {$schema}.unit_of_measurement SET uom_name = ? WHERE uom_id = ?");
        if (!$stmt) {
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/settings/uom.php',
                'method'        => 'PUT',
                'error_message' => 'Database query error',
                'user_identifier' => $token_username ?? null,
                'company_id'      => null,
            ]);
            jsonResponse(500, 'Database query error');
        }
        $stmt->bind_param('ss', $uom_name, $uom_id);

        if ($stmt->execute()) {
            $stmt->close();
            jsonResponse(200, 'Unit of measurement updated successfully', ['uom_id' => $uom_id]);
        } else {
            $stmt->close();
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/settings/uom.php',
                'method'        => 'PUT',
                'error_message' => 'Failed to update unit of measurement',
                'user_identifier' => $token_username ?? null,
                'company_id'      => null,
            ]);
            jsonResponse(500, 'Failed to update unit of measurement');
        }
    } else {
        $stmt->close();
        jsonResponse(404, 'Unit of measurement is not registered in systems');
    }
}

function deleteUOM($conn, $schema, $uom_id, $token_username) {
    if ($uom_id === null || $uom_id === '') {
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 400,
            'endpoint'      => '/settings/uom.php',
            'method'        => 'DELETE',
            'error_message' => 'Missing required fields (uom_id)',
            'user_identifier' => $token_username ?? null,
            'company_id'      => null,
        ]);
        jsonResponse(400, 'Missing required fields (uom_id)');
    }

    $stmt = $conn->prepare("SELECT uom_id FROM {$schema}.unit_of_measurement WHERE uom_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $uom_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $stmt->close();

        // A3-007: a unit that an ingredient still uses cannot go (it would turn into a bare FK error / 500).
        if (referenceCount($conn, "SELECT COUNT(*) FROM {$schema}.ingredient WHERE uom = ?", (string)$uom_id) > 0) {
            jsonResponse(409, 'Satuan ini masih dipakai oleh bahan, jadi tidak bisa dihapus', ['reason' => 'in_use']);
        }

        $stmt = $conn->prepare("DELETE FROM {$schema}.unit_of_measurement WHERE uom_id = ?");
        if (!$stmt) {
            jsonResponse(500, 'Database query error');
        }
        $stmt->bind_param('s', $uom_id);

        if ($stmt->execute()) {
            $stmt->close();
            jsonResponse(200, 'Unit of measurement deleted successfully');
        } else {
            $stmt->close();
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/settings/uom.php',
                'method'        => 'DELETE',
                'error_message' => 'Failed to delete unit of measurement',
                'user_identifier' => $token_username ?? null,
                'company_id'      => null,
            ]);
            jsonResponse(500, 'Failed to delete unit of measurement');
        }
    } else {
        $stmt->close();
        jsonResponse(404, 'Unit of measurement is not registered in systems');
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$conn = DB::conn();
$schema = DB_SCHEMA;

$token_username = null;

if ($method !== 'GET') {
    $decoded = requireAuth();
    $token_username = $decoded->username;
    // A3-007: units of measurement are global master data. Only a menu manager may change them.
    if ($method !== 'OPTIONS' && !isMenuManager($decoded)) {
        jsonResponse(403, 'Hanya Owner yang bisa mengubah satuan');
    }
}

try {
    switch ($method) {
        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            createUOM($conn, $schema, $input, $token_username);
            break;
        case 'GET':
            $params = $_GET['params'] ?? null;
            $page = $_GET['page'] ?? 1;
            $limit = $_GET['limit'] ?? 10;
            $uom_id = $_GET['uom_id'] ?? null;
            if ($uom_id != null) {
                getDetailUOM($conn, $schema, $uom_id);
            } else {
                getAllUOM($conn, $schema, $params, $page, $limit);
            }
            break;
        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updateUOM($conn, $schema, $input, $token_username);
            break;
        case 'DELETE':
            $uom_id = $_GET['uom_id'] ?? null;
            deleteUOM($conn, $schema, $uom_id, $token_username);
            break;
    }

} catch (Throwable $e) {
    $conn = DB::conn();

    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, [
        'error_level'   => 'error',
        'http_status'   => 500,
        'endpoint'      => '/settings/uom.php',
        'method'        => $method ?? '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => $token_username ?? null,
        'company_id'      => null,
    ]);

    jsonResponse(500, 'Internal Server Error');
}

?>
