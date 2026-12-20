<?php
// GET /pos/menu-snapshot.php[?company_id=]: what the offline POS keeps on the device (docs: raki-dashboard
// docs/pos-offline-mode-requirements.md §2.5 and §3). Menus, packages, active promos and active vouchers.
// The device refreshes it while online and checks `version` before sales. The server still recalculates every sale on sync.

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/../transaction/create-transaction.php';
require_once '../promo/engine.php';
require_once '../voucher/engine.php';

$decoded = requireAuth();

// Vouchers that can be used in this company today or later. Codes already used are left out.
function posSnapshotVouchers(mysqli $conn, string $schema, string $companyId): array {
    $stmt = $conn->prepare(
        "SELECT v.* FROM {$schema}.voucher v
         WHERE v.is_active = 1 AND v.is_archived = 0
           AND (v.end_date IS NULL OR v.end_date >= CURDATE())
           AND (EXISTS (SELECT 1 FROM {$schema}.voucher_company vc WHERE vc.voucher_id = v.voucher_id AND vc.company_id = ?)
                OR NOT EXISTS (SELECT 1 FROM {$schema}.voucher_company vc2 WHERE vc2.voucher_id = v.voucher_id))
         ORDER BY v.voucher_id"
    );
    $stmt->bind_param('s', $companyId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // One query per table for ALL vouchers (it was 4-5 queries per voucher, A2-032).
    $ids = array_column($rows, 'voucher_id');
    $codesBy = []; $scopeBy = []; $companiesBy = []; $usedBy = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('s', count($ids));
        $run = function (string $sql) use ($conn, $ids, $types) {
            $st = $conn->prepare($sql);
            $st->bind_param($types, ...$ids);
            $st->execute();
            $res = $st->get_result()->fetch_all(MYSQLI_ASSOC);
            $st->close();
            return $res;
        };
        foreach ($run("SELECT voucher_id, code FROM {$schema}.voucher_code WHERE used_at IS NULL AND voucher_id IN ($in) ORDER BY code") as $r) {
            $codesBy[$r['voucher_id']][] = $r['code'];
        }
        foreach ($run("SELECT voucher_id, scope_type, scope_id FROM {$schema}.voucher_scope WHERE voucher_id IN ($in) ORDER BY scope_id") as $r) {
            $scopeBy[$r['voucher_id']][$r['scope_type']][] = $r['scope_id'];
        }
        foreach ($run("SELECT voucher_id, company_id FROM {$schema}.voucher_company WHERE voucher_id IN ($in)") as $r) {
            $companiesBy[$r['voucher_id']][] = $r['company_id'];
        }
        foreach ($run("SELECT voucher_id, COUNT(*) AS n FROM {$schema}.voucher_usage WHERE voucher_id IN ($in) GROUP BY voucher_id") as $r) {
            $usedBy[$r['voucher_id']] = (int)$r['n'];
        }
    }

    $out = [];
    foreach ($rows as $v) {
        $uniqueCodes = $codesBy[$v['voucher_id']] ?? [];
        $scope = ['category' => $scopeBy[$v['voucher_id']]['category'] ?? [], 'menu' => $scopeBy[$v['voucher_id']]['menu'] ?? []];

        $isUnique = (int)($v['code_count'] ?? 0) > 0 || $uniqueCodes;
        $out[] = [
            'voucher_id' => $v['voucher_id'],
            'voucher_name' => $v['voucher_name'],
            // A plain code; batches of unique codes use unique_codes instead (same as voucherFindByCode).
            'voucher_code' => $isUnique ? null : voucherNormalizeCode($v['voucher_code'] ?? ''),
            // The unused codes themselves are NOT sent (A2-032): any cashier device could read and share them.
            // The device only gets how many are left; validation of a unique code stays on the server.
            'unique_codes_left' => count($uniqueCodes),
            'discount_type' => $v['discount_type'],
            'discount_value' => (int)$v['discount_value'],
            'max_discount' => $v['max_discount'] !== null ? (int)$v['max_discount'] : null,
            'min_transaction' => (int)($v['min_transaction'] ?? 0),
            'usage_type' => $v['usage_type'],
            'max_total_usage' => $v['max_total_usage'] !== null ? (int)$v['max_total_usage'] : null,
            'used_count' => $usedBy[$v['voucher_id']] ?? 0,
            'start_date' => $v['start_date'],
            'end_date' => $v['end_date'],
            'channels' => voucherChannels($v['channels'] ?? null),
            'company_ids' => $companiesBy[$v['voucher_id']] ?? [],
            'scope' => $scope,
        ];
    }
    return $out;
}

try {
    $conn = DB::conn();
    $schema = DB_SCHEMA;
    $token_username = $decoded->username;
    $token_company = $decoded->company_id ?? null;
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'GET') {
        jsonResponse(405, 'Method Not Allowed');
    }

    $company_id = isset($_GET['company_id']) && $_GET['company_id'] !== '' ? (string)$_GET['company_id'] : (string)$token_company;
    if ($company_id === '') {
        jsonResponse(422, 'company_id is required (not found in query or token).');
    }
    // Same rule as POST /transaction/index.php: other outlets only for an Owner with access to them.
    $actor = (object)['role' => $decoded->role ?? null, 'username' => $token_username, 'company_id' => $token_company];
    if ($company_id !== $token_company && !in_array($company_id, accessCompanyIds($conn, $actor), true)) {
        jsonResponse(403, 'Kamu tidak punya akses ke outlet ini');
    }

    $menus = [];
    $stmt = $conn->prepare("SELECT m.menu_id, m.menu_name, m.category_id, cm.category_name, m.price, m.image_url, m.thumb_url, m.sell_outlet, m.sell_abang, m.sugar_ice
        FROM {$schema}.menu m LEFT JOIN {$schema}.category_menu cm ON cm.category_id = m.category_id
        WHERE m.is_active = 1 AND m.is_archived = 0 ORDER BY m.menu_name, m.menu_id");
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $m) {
        $menus[] = [
            'menu_id' => $m['menu_id'],
            'menu_name' => $m['menu_name'],
            'category_id' => $m['category_id'],
            'category_name' => $m['category_name'],
            'price' => 0 + $m['price'],
            'image_url' => $m['image_url'],
            'thumb_url' => $m['thumb_url'],
            'sell_outlet' => (int)$m['sell_outlet'],
            'sell_abang' => (int)$m['sell_abang'],
            'sugar_ice' => $m['sugar_ice'] !== null ? (int)$m['sugar_ice'] : null,
        ];
    }
    $stmt->close();

    $packages = [];
    $stmt = $conn->prepare("SELECT p.package_id, p.package_name, p.package_price, p.image_url, p.thumb_url, p.sell_outlet, p.sell_abang,
        p.available_from, p.available_to, p.available_days, p.available_time_from, p.available_time_to
        FROM {$schema}.package p WHERE p.is_active = 1 AND p.is_archived = 0 ORDER BY p.package_name, p.package_id");
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $p) {
        $packages[$p['package_id']] = [
            'package_id' => $p['package_id'],
            'package_name' => $p['package_name'],
            'package_price' => 0 + $p['package_price'],
            'image_url' => $p['image_url'],
            'thumb_url' => $p['thumb_url'],
            'sell_outlet' => (int)$p['sell_outlet'],
            'sell_abang' => (int)$p['sell_abang'],
            'available_from' => $p['available_from'],
            'available_to' => $p['available_to'],
            'available_days' => $p['available_days'],
            'available_time_from' => $p['available_time_from'],
            'available_time_to' => $p['available_time_to'],
            'menu_ids' => [],
        ];
    }
    $stmt->close();
    $stmt = $conn->prepare("SELECT pm.package_id, pm.menu_id FROM {$schema}.package_menu pm JOIN {$schema}.menu m ON m.menu_id = pm.menu_id
        WHERE m.is_active = 1 AND m.is_archived = 0 ORDER BY pm.package_id, pm.menu_id");
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $pm) {
        if (isset($packages[$pm['package_id']])) {
            $packages[$pm['package_id']]['menu_ids'][] = $pm['menu_id'];
        }
    }
    $stmt->close();
    $packages = array_values($packages);

    $data = [
        'company_id' => $company_id,
        'menus' => $menus,
        'packages' => $packages,
        'promos' => promoLoadActive($conn, $schema, $company_id),
        'vouchers' => posSnapshotVouchers($conn, $schema, $company_id),
    ];
    // version changes whenever any price, rule, or availability in the snapshot changes. Volatile counters
    // (voucher used_count, unique_codes_left) are left out so one voucher use does not make every device redownload (A2-032).
    $stable = $data;
    foreach ($stable['vouchers'] as &$sv) { unset($sv['used_count'], $sv['unique_codes_left']); }
    unset($sv);
    $data = ['version' => sha1(json_encode($stable))] + $data;
    $data['generated_at'] = getCurrentDateTimeJakarta();

    jsonResponse(200, 'Menu snapshot', $data);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn ?? null, [
        'error_level' => 'error',
        'http_status' => 500,
        'endpoint' => '/pos/menu-snapshot.php',
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(),
        'exception'     => $e,
        'user_identifier' => $decoded->username ?? null,
        'company_id' => $decoded->company_id ?? null,
    ]);
    jsonResponse(500, 'Internal Server Error');
}
