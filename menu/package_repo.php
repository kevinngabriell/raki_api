<?php
// SQL of the package endpoint that is used in more than one place or feeds package_lib.php.

function packageAssertMenusExist($conn, $schema, array $ids): void {
    foreach (array_unique($ids) as $mid) {
        // Nonaktif / archived menus are allowed: the package simply becomes unavailable.
        if (referenceCount($conn, "SELECT COUNT(*) FROM {$schema}.menu WHERE menu_id = ?", (string)$mid) === 0) {
            jsonResponse(404, "menu_id not found: $mid");
        }
    }
}

/** menu_id => aktif and not archived, for these ids only (A3-016: not the whole menu table). */
function packageMenuAvailability(mysqli $conn, string $schema, array $ids): array {
    if (!$ids) {
        return [];
    }
    $st = $conn->prepare("SELECT menu_id, is_active, is_archived FROM {$schema}.menu WHERE menu_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->bind_param(str_repeat('s', count($ids)), ...$ids);
    $st->execute();
    $ok = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $m) {
        $ok[$m['menu_id']] = (int)$m['is_active'] === 1 && (int)$m['is_archived'] === 0;
    }
    $st->close();
    return $ok;
}

/** package_id => its menus, for all these packages in one query (it was one query per package). */
function packageMenusByPackage(mysqli $conn, string $schema, array $packageIds): array {
    $in = implode(',', array_fill(0, count($packageIds), '?'));
    $stmt = $conn->prepare("SELECT pm.package_id, m.menu_id, m.menu_name, m.price, cm.category_name, m.image_url, m.thumb_url, m.is_active, m.is_archived
             FROM {$schema}.package_menu pm
             JOIN {$schema}.menu m ON pm.menu_id = m.menu_id
             LEFT JOIN {$schema}.category_menu cm ON m.category_id = cm.category_id
             WHERE pm.package_id IN ($in)");
    $stmt->bind_param(str_repeat('s', count($packageIds)), ...$packageIds);
    $stmt->execute();
    $byPackage = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $pid = $r['package_id'];
        unset($r['package_id']);
        $byPackage[$pid][] = $r;
    }
    $stmt->close();
    return $byPackage;
}

/** Inserts one package_menu row per entry of $menuIds (a menu listed twice = quantity 2). Call inside a transaction. */
function packageInsertMenus(mysqli $conn, string $schema, string $packageId, array $menuIds, string $now): void {
    foreach ($menuIds as $mid) {
        $pmId = 'pkgmenu' . bin2hex(random_bytes(8));
        $stmt = $conn->prepare("INSERT INTO {$schema}.package_menu (package_menu_id, package_id, menu_id, created_at) VALUES (?, ?, ?, ?)");
        if (!$stmt) {
            throw new Exception('Database query error');
        }
        $stmt->bind_param('ssss', $pmId, $packageId, $mid, $now);
        if (!$stmt->execute()) {
            $stmt->close();
            throw new Exception('Failed to insert package_menu');
        }
        $stmt->close();
    }
}
