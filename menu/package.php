<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/package_lib.php';
require_once __DIR__ . '/package_repo.php';

header("Content-Type: application/json");

function packageImageUpload() {
    if (empty($_FILES['image']) || !isset($_FILES['image']['error']) || $_FILES['image']['error'] === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(422, 'Upload error code: ' . $_FILES['image']['error']);
    }
    try {
        return handle_menu_image_upload($_FILES['image'], 'package');
    } catch (ApiException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        error_log('packageImageUpload: ' . $e->getMessage());
        jsonResponse(500, 'Image upload failed');
    }
}

function createPackage($conn, $schema, $input, $username) {
    $package_name  = isset($input['package_name']) ? trim($input['package_name']) : null;
    $package_price = isset($input['package_price']) ? $input['package_price'] : null;
    $items         = packageParseItems($input['items'] ?? null);
    $menu_ids      = packageMenuIds($input['menu_ids'] ?? null) ?? [];
    if ($items !== null && !$menu_ids) {
        $menu_ids = packageFixedMenuIds($items);
    }

    if (!$package_name || (empty($menu_ids) && $items === null) || !is_array($menu_ids)) {
        jsonResponse(422, 'package_name and menu_ids (array) or items are required');
    }

    if ($package_price !== null && $package_price !== '' && !is_numeric($package_price)) {
        jsonResponse(422, 'package_price must be numeric');
    }
    $price_val = ($package_price !== null && $package_price !== '') ? (float)$package_price : null;

    $stmt = $conn->prepare("SELECT package_id FROM {$schema}.package WHERE package_name = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $package_name);
    $stmt->execute();
    $dupResult = $stmt->get_result();
    if ($dupResult && $dupResult->num_rows > 0) {
        $stmt->close();
        jsonResponse(422, 'Package name already exists');
    }
    $stmt->close();

    packageAssertMenusExist($conn, $schema, array_merge($menu_ids, ...array_map(fn($it) => $it['type'] === 'slot' ? $it['options'] : [], $items ?? [])));
    [$extraSet, $extraTypes, $extraVals] = packageExtraColumns($input, $items);

    $package_id = 'pkg' . bin2hex(random_bytes(8));
    $now        = getCurrentDateTimeJakarta();

    [$image_url, $thumb_url] = packageImageUpload();

    mysqli_begin_transaction($conn);
    try {
        $stmt = $conn->prepare("INSERT INTO {$schema}.package (package_id, package_name, package_price, image_url, thumb_url, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
        if (!$stmt) {
            throw new Exception('Database query error');
        }
        $stmt->bind_param('ssdssss', $package_id, $package_name, $price_val, $image_url, $thumb_url, $username, $now);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Failed to insert package');
        }
        $stmt->close();

        packageInsertMenus($conn, $schema, $package_id, $menu_ids, $now);

        if ($extraSet) {
            $stmt = $conn->prepare("UPDATE {$schema}.package SET " . implode(', ', $extraSet) . " WHERE package_id = ?");
            $vals = array_merge($extraVals, [$package_id]);
            $stmt->bind_param($extraTypes . 's', ...$vals);
            $stmt->execute();
            $stmt->close();
        }

        mysqli_commit($conn);
        jsonResponse(201, 'Package created successfully', ['package_id' => $package_id, 'package_name' => $package_name, 'image_url' => $image_url, 'thumb_url' => $thumb_url]);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        delete_menu_image_urls([$image_url, $thumb_url]);
        throwIfDuplicateKey($e, 'Nama paket sudah dipakai');
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        RequestLogger::setException($e);
        jsonResponse(500, 'Failed to create package');
    }
}

/** The till's view of a page of packages (package_lib.php holds the rules). */
function packageFilterForTill($conn, $schema, array $packages): array {
    $menuOk = packageMenuAvailability($conn, $schema, packageReferencedMenuIds($packages));
    return packageApplyTillRules($packages, $menuOk, new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')));
}

function getAllPackages($conn, $schema, $params, $page = 1, $limit = 20, $showAll = false, $channel = null) {
    $page = (int)$page;
    $limit = pageLimit($limit);
    $page = pageNumber($page);
    $offset = ($page - 1) * $limit;
    $search = '%' . ($params ?? '') . '%';

    // The till only sees active, unarchived packages sold on its channel; availability and menu rules are applied below.
    $visible = $showAll ? '' : ' AND p.is_active = 1 AND p.is_archived = 0' . ($channel === 'outlet' ? ' AND p.sell_outlet = 1' : '') . ($channel === 'abang' ? ' AND p.sell_abang = 1' : '');

    $stmt = $conn->prepare("SELECT COUNT(*) as total FROM {$schema}.package p WHERE p.package_name LIKE ?{$visible}");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $search);
    $stmt->execute();
    $countResult = $stmt->get_result();
    $total = (int)$countResult->fetch_assoc()['total'];
    $stmt->close();

    // The till (not signed in as a manager) gets every package that is on sale RIGHT NOW. "On sale now" (time window, menus switched off)
    // is decided in PHP after the query, so paging in SQL would give short or empty pages: for the till the list is fetched whole (capped at
    // 300; a menu has a few dozen packages) and paged afterwards, and `total` is the number that is really available (A3-016).
    $audit = $showAll ? 'p.created_by, p.created_at, p.updated_by, p.updated_at,' : '';
    $query = "SELECT p.package_id, p.package_name, p.package_price, p.image_url, p.thumb_url,
                     {$audit}
                     p.items, p.sell_outlet, p.sell_abang, p.is_active, p.is_archived,
                     p.available_from, p.available_to, p.available_days, p.available_time_from, p.available_time_to
              FROM {$schema}.package p
              WHERE p.package_name LIKE ?{$visible}
              ORDER BY p.created_at DESC, p.package_id
              LIMIT ? OFFSET ?";
    $sqlLimit = $showAll ? $limit : 300;
    $sqlOffset = $showAll ? $offset : 0;
    $stmt = $conn->prepare($query);
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('sii', $search, $sqlLimit, $sqlOffset);
    $stmt->execute();
    $result = $stmt->get_result();

    if (!$result || $result->num_rows === 0) {
        $stmt->close();
        jsonEmptyList('No packages found');
    }

    $packages = array_map('packageDecorate', $result->fetch_all(MYSQLI_ASSOC));
    $stmt->close();

    $byPackage = packageMenusByPackage($conn, $schema, array_column($packages, 'package_id'));
    foreach ($packages as &$pkg) {
        $pkg['menus'] = $byPackage[$pkg['package_id']] ?? [];
    }
    unset($pkg);

    if (!$showAll) {
        $packages = packageFilterForTill($conn, $schema, $packages);
        $total = count($packages);
        $packages = array_slice($packages, $offset, $limit);
    }

    jsonResponse(200, 'Packages found', [
        'data' => $packages,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ]
    ]);
}

// $showAll = the caller is signed in as a manager/reader (show_all=1). Everybody else gets only an active, unarchived package and
// no audit columns (who created / edited it), the same as the list (A3-010).
function getDetailPackage($conn, $schema, $package_id, bool $showAll = false) {
    $audit = $showAll ? 'created_by, created_at, updated_by, updated_at, ' : '';
    $visible = $showAll ? '' : ' AND is_active = 1 AND is_archived = 0';
    $stmt = $conn->prepare("SELECT package_id, package_name, package_price, image_url, thumb_url, {$audit}items, sell_outlet, sell_abang, is_active, is_archived, available_from, available_to, available_days, available_time_from, available_time_to FROM {$schema}.package WHERE package_id = ?{$visible}");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $package_id);
    $stmt->execute();
    $result = $stmt->get_result();

    if (!$result || $result->num_rows === 0) {
        $stmt->close();
        jsonResponse(404, 'Package not found');
    }

    $package = packageDecorate($result->fetch_assoc());
    $stmt->close();

    $stmt = $conn->prepare("SELECT m.menu_id, m.menu_name, m.price, cm.category_name, m.image_url, m.thumb_url
             FROM {$schema}.package_menu pm
             JOIN {$schema}.menu m ON pm.menu_id = m.menu_id
             LEFT JOIN {$schema}.category_menu cm ON m.category_id = cm.category_id
             WHERE pm.package_id = ?");
    if ($stmt) {
        $stmt->bind_param('s', $package_id);
        $stmt->execute();
        $menuRes = $stmt->get_result();
        $package['menus'] = $menuRes ? $menuRes->fetch_all(MYSQLI_ASSOC) : [];
        $stmt->close();
    } else {
        $package['menus'] = [];
    }

    jsonResponse(200, 'Package found', $package);
}

function updatePackage($conn, $schema, $input, $username) {
    $package_id = trim((string)($input['package_id'] ?? ''));
    if ($package_id === '') {
        jsonResponse(422, 'package_id is required');
    }

    $stmt = $conn->prepare("SELECT package_name, image_url, thumb_url FROM {$schema}.package WHERE package_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $package_id);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existing) {
        jsonResponse(404, 'Package not found');
    }

    $fields = [];
    $types = '';
    $values = [];
    $now = getCurrentDateTimeJakarta();

    if (isset($input['package_name'])) {
        $name = trim((string)$input['package_name']);
        if ($name === '') {
            jsonResponse(422, 'package_name cannot be empty');
        }
        if ($name !== $existing['package_name']) {
            $stmt = $conn->prepare("SELECT package_id FROM {$schema}.package WHERE package_name = ? AND package_id <> ?");
            if (!$stmt) {
                jsonResponse(500, 'Database query error');
            }
            $stmt->bind_param('ss', $name, $package_id);
            $stmt->execute();
            $taken = $stmt->get_result()->num_rows > 0;
            $stmt->close();
            if ($taken) {
                jsonResponse(422, 'Package name already exists');
            }
        }
        $fields[] = "package_name = ?";
        $types .= 's';
        $values[] = $name;
    }
    if (isset($input['package_price']) && $input['package_price'] !== '') {
        if (!is_numeric($input['package_price']) || (float)$input['package_price'] < 0) {
            jsonResponse(422, 'package_price must be a non-negative number');
        }
        $fields[] = "package_price = ?";
        $types .= 'd';
        $values[] = (float)$input['package_price'];
    }

    // Validate the menu list up front so bad input is a 422, not a rolled-back 500.
    $items = packageParseItems($input['items'] ?? null);
    $menuIdsSent = array_key_exists('menu_ids', $input); // sent by the client, not worked out from items
    $menu_ids = packageMenuIds($input['menu_ids'] ?? null);
    if ($items !== null && $menu_ids === null) {
        $menu_ids = packageFixedMenuIds($items);
    }
    if ($items !== null) {
        packageAssertMenusExist($conn, $schema, array_merge(...array_map(fn($it) => $it['type'] === 'slot' ? $it['options'] : [$it['menu_id']], $items)));
    }
    if ($menu_ids !== null) {
        // A package made only of "pick one" slots has no fixed menus, so an empty list is right when it comes from items (A3-015).
        if (!is_array($menu_ids) || (empty($menu_ids) && ($menuIdsSent || $items === null))) {
            jsonResponse(422, 'menu_ids must be a non-empty array');
        }
        $menu_ids = array_values(array_map('strval', $menu_ids));
        packageAssertMenusExist($conn, $schema, $menu_ids);
    }

    [$extraSet, $extraTypes, $extraVals] = packageExtraColumns($input, $items);
    foreach ($extraSet as $i => $clause) {
        $fields[] = $clause;
    }
    $types .= $extraTypes;
    $values = array_merge($values, $extraVals);

    [$image_url, $thumb_url] = packageImageUpload();
    if ($image_url !== null) {
        $fields[] = "image_url = ?";
        $types .= 's';
        $values[] = $image_url;
        $fields[] = "thumb_url = ?";
        $types .= 's';
        $values[] = $thumb_url;
    }

    $removeImage = $image_url === null && filter_var($input['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($removeImage) {
        $fields[] = "image_url = NULL";
        $fields[] = "thumb_url = NULL";
    }

    if (empty($fields) && $menu_ids === null) {
        jsonResponse(422, 'No fields provided for update');
    }

    mysqli_begin_transaction($conn);
    try {
        if (!empty($fields)) {
            $fields[] = "updated_by = ?";
            $types .= 's';
            $values[] = $username;
            $fields[] = "updated_at = ?";
            $types .= 's';
            $values[] = $now;
            $types .= 's';
            $values[] = $package_id;

            $stmt = $conn->prepare("UPDATE {$schema}.package SET " . implode(', ', $fields) . " WHERE package_id = ?");
            if (!$stmt) {
                throw new Exception('Database query error');
            }
            $stmt->bind_param($types, ...$values);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new Exception('Failed to update package');
            }
            $stmt->close();
        }

        if ($menu_ids !== null) {
            $stmt = $conn->prepare("DELETE FROM {$schema}.package_menu WHERE package_id = ?");
            if (!$stmt) {
                throw new Exception('Database query error');
            }
            $stmt->bind_param('s', $package_id);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new Exception('Failed to remove old menus');
            }
            $stmt->close();

            packageInsertMenus($conn, $schema, $package_id, $menu_ids, $now);
        }

        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        delete_menu_image_urls([$image_url, $thumb_url]);
        throwIfDuplicateKey($e, 'Nama paket sudah dipakai');
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        RequestLogger::setException($e);
        jsonResponse(500, 'Failed to update package');
    }

    if ($image_url !== null || $removeImage) {
        delete_menu_image_urls([$existing['image_url'], $existing['thumb_url']]);
    }
    jsonResponse(200, 'Package updated successfully', ['package_id' => $package_id]);
}

function deletePackage($conn, $schema, $package_id, $username) {
    if (!$package_id) {
        jsonResponse(422, 'package_id is required');
    }

    $stmt = $conn->prepare("SELECT image_url, thumb_url FROM {$schema}.package WHERE package_id = ?");
    if (!$stmt) {
        jsonResponse(500, 'Database query error');
    }
    $stmt->bind_param('s', $package_id);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$existing) {
        jsonResponse(404, 'Package not found');
    }

    $sales = referenceCount($conn,
        "SELECT COUNT(DISTINCT transaction_id) FROM {$schema}.transaction_detail WHERE package_id = ?", $package_id);
    if ($sales > 0) {
        jsonResponse(409, "Can't delete this package: it appears in $sales sale(s) and is needed for sales history.");
    }

    mysqli_begin_transaction($conn);
    try {
        $stmt = $conn->prepare("DELETE FROM {$schema}.package_menu WHERE package_id = ?");
        if (!$stmt) {
            throw new Exception('Database query error');
        }
        $stmt->bind_param('s', $package_id);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Failed to delete package menus');
        }
        $stmt->close();

        $stmt = $conn->prepare("DELETE FROM {$schema}.package WHERE package_id = ?");
        if (!$stmt) {
            throw new Exception('Database query error');
        }
        $stmt->bind_param('s', $package_id);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Failed to delete package');
        }
        $stmt->close();

        mysqli_commit($conn);
    } catch (Throwable $e) {
        mysqli_rollback($conn);
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        RequestLogger::setException($e);
        jsonResponse(500, 'Failed to delete package');
    }

    delete_menu_image_urls([$existing['image_url'], $existing['thumb_url']]);
    jsonResponse(200, 'Package deleted successfully');
}

$method         = $_SERVER['REQUEST_METHOD'];
$conn           = DB::conn();
$schema         = DB_SCHEMA;
$token_username = null;

$showAll = $method === 'GET' && in_array((string)($_GET['show_all'] ?? ''), ['1', 'true'], true);

if ($method !== 'GET' || $showAll) {
    $decoded = requireAuth();
    $token_username = $decoded->username;
    if (!isMenuManager($decoded) && !($method === 'GET' && isMenuReader($decoded))) {
        jsonResponse(403, 'Only the Owner can manage packages');
    }
    if ($method === 'POST' || $method === 'PUT') {
        rejectOversizedBody();
    }
}

try {
    switch ($method) {
        case 'GET':
            $package_id = $_GET['package_id'] ?? null;
            if ($package_id) {
                getDetailPackage($conn, $schema, $package_id, $showAll);
            } else {
                $params = $_GET['params'] ?? null;
                $page   = $_GET['page']   ?? 1;
                $limit  = $_GET['limit']  ?? 20;
                $channel = in_array($_GET['channel'] ?? null, ['outlet', 'abang'], true) ? $_GET['channel'] : null;
                getAllPackages($conn, $schema, $params, $page, $limit, $showAll, $channel);
            }
            break;

        case 'POST':
            $input = !empty($_POST) ? $_POST : (json_decode(file_get_contents('php://input'), true) ?? []);

            if (!empty($input['package_id'])) {
                updatePackage($conn, $schema, $input, $token_username);
            } else {
                createPackage($conn, $schema, $input, $token_username);
            }
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true) ?? [];
            updatePackage($conn, $schema, $input, $token_username);
            break;

        case 'DELETE':
            $package_id = $_GET['package_id'] ?? null;
            deletePackage($conn, $schema, $package_id, $token_username);
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (ApiException $e) {
    throw $e;
} catch (Throwable $e) {
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}
