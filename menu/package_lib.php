<?php
// Package rules without a database: parsing the request body, the columns it sets, decoding a row and what the till may sell.
// The SQL is in package_repo.php, the handlers in package.php. Invalid input answers 422 through jsonResponse().
require_once __DIR__ . '/../core/Sellable.php';

function packageMenuIds($value) {
    if ($value === null) {
        return null;
    }
    if (is_string($value)) {
        $decoded = json_decode($value, true);
        $value = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $value)), 'strlen');
    }
    return is_array($value) ? array_values($value) : $value;
}

// --- Contents with choices -------------------------------------------------------------------------
// items: [{ type:"fixed", menu_id, qty } | { type:"slot", name, pick, options:[menu_id], extras:{menu_id:rupiah} }]
// menu_ids keeps being sent/stored for the fixed menus (a menu listed twice = qty 2), so older clients keep working.

function packageParseItems($raw): ?array {
    if ($raw === null || $raw === '') {
        return null;
    }
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    if (!is_array($raw) || !$raw) {
        jsonResponse(422, 'items must be a non-empty array');
    }
    $out = [];
    foreach (array_values($raw) as $i => $it) {
        $type = is_array($it) ? ($it['type'] ?? '') : '';
        if ($type === 'fixed') {
            $qty = (int)($it['qty'] ?? 1);
            if (empty($it['menu_id']) || $qty < 1 || $qty > 99) {
                jsonResponse(422, "items[$i]: fixed needs menu_id and qty 1-99");
            }
            $out[] = ['type' => 'fixed', 'menu_id' => (string)$it['menu_id'], 'qty' => $qty];
        } elseif ($type === 'slot') {
            $options = array_values(array_unique(array_map('strval', (array)($it['options'] ?? []))));
            $pick = (int)($it['pick'] ?? 1);
            $name = trim((string)($it['name'] ?? ''));
            if ($name === '' || !$options || $pick < 1 || $pick > count($options)) {
                jsonResponse(422, "items[$i]: slot needs name, options and pick between 1 and the number of options");
            }
            $extras = [];
            foreach ((array)($it['extras'] ?? []) as $mid => $rupiah) {
                if (!in_array((string)$mid, $options, true) || !is_numeric($rupiah) || $rupiah < 0) {
                    jsonResponse(422, "items[$i]: extras must be rupiah (>= 0) for menus in options");
                }
                if ((int)$rupiah > 0) $extras[(string)$mid] = (int)$rupiah;
            }
            $out[] = ['type' => 'slot', 'name' => $name, 'pick' => $pick, 'options' => $options, 'extras' => (object)$extras];
        } else {
            jsonResponse(422, "items[$i]: type must be fixed or slot");
        }
    }
    return $out;
}

/** menu_ids for the fixed menus of items (repeated by qty). */
function packageFixedMenuIds(array $items): array {
    $ids = [];
    foreach ($items as $it) {
        if ($it['type'] === 'fixed') {
            for ($q = 0; $q < $it['qty']; $q++) $ids[] = $it['menu_id'];
        }
    }
    return $ids;
}

function packageTimeOrNull($v, string $field): ?string {
    if ($v === null || $v === '') return null;
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v)) jsonResponse(422, "$field must be HH:MM");
    return (string)$v;
}

function packageDateOrNull($v, string $field): ?string {
    if ($v === null || $v === '') return null;
    $d = DateTime::createFromFormat('Y-m-d', (string)$v);
    if (!$d || $d->format('Y-m-d') !== $v) jsonResponse(422, "$field must be YYYY-MM-DD");
    return (string)$v;
}

/**
 * Columns of the revamp that are present in $input, as [assignments, types, values]:
 * channels, status, availability, items and remove_image.
 */
function packageExtraColumns(array $input, ?array $items): array {
    $set = [];
    $types = '';
    $vals = [];
    $add = function (string $col, string $t, $v) use (&$set, &$types, &$vals) {
        $set[] = "$col = ?";
        $types .= $t;
        $vals[] = $v;
    };
    foreach (['sell_outlet', 'sell_abang', 'is_active', 'is_archived'] as $f) {
        if (isset($input[$f]) && $input[$f] !== '') {
            $v = filter_var($input[$f], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1]]);
            if ($v === false) jsonResponse(422, "$f must be 0 or 1");
            $add($f, 'i', $v);
        }
    }
    foreach (['available_from', 'available_to'] as $f) {
        if (array_key_exists($f, $input)) $add($f, 's', packageDateOrNull($input[$f], $f));
    }
    foreach (['available_time_from', 'available_time_to'] as $f) {
        if (array_key_exists($f, $input)) $add($f, 's', packageTimeOrNull($input[$f], $f));
    }
    if (array_key_exists('available_days', $input)) {
        $days = $input['available_days'];
        if (is_string($days)) $days = json_decode($days, true);
        if ($days !== null && $days !== [] && (!is_array($days) || array_diff(array_map('intval', $days), range(0, 6)))) {
            jsonResponse(422, 'available_days must be an array of 0 (Minggu) .. 6 (Sabtu)');
        }
        $add('available_days', 's', $days ? json_encode(array_values(array_unique(array_map('intval', $days)))) : null);
    }
    if ($items !== null) $add('items', 's', json_encode($items));
    return [$set, $types, $vals];
}

/** Decodes the JSON columns and casts flags; adds `available_now` (is the package inside its window right now). */
function packageDecorate(array $p): array {
    $p['items'] = isset($p['items']) && $p['items'] !== null ? json_decode($p['items'], true) : null;
    $p['available_days'] = isset($p['available_days']) && $p['available_days'] !== null ? json_decode($p['available_days'], true) : [];
    foreach (['sell_outlet', 'sell_abang', 'is_active', 'is_archived'] as $f) {
        if (array_key_exists($f, $p)) $p[$f] = (int)$p[$f];
    }
    return $p;
}

/** Pure: is a package inside its availability window at $now (Asia/Jakarta)? Shared with the sale check (core/Sellable.php, A2-030). */
function packageInWindow(array $p, DateTimeInterface $now): bool {
    return sellableInWindow($p, $now);
}

/** Every menu id a list of packages mentions, as a fixed menu or as a choice. */
function packageReferencedMenuIds(array $packages): array {
    $wanted = [];
    foreach ($packages as $p) {
        foreach ($p['menus'] as $m) $wanted[$m['menu_id']] = true;
        foreach (($p['items'] ?? []) as $it) {
            if (($it['type'] ?? '') === 'fixed') $wanted[$it['menu_id']] = true;
            else foreach (($it['options'] ?? []) as $id) $wanted[$id] = true;
        }
    }
    return array_keys($wanted);
}

/**
 * POS rules: inside the window, every fixed menu aktif and unarchived, every choice with at least one aktif option (nonaktif options are hidden).
 * $menuOk: menu_id => may be sold.
 */
function packageApplyTillRules(array $packages, array $menuOk, DateTimeInterface $now): array {
    return packageApplyMenuRules(array_values(array_filter($packages, fn($p) => packageInWindow($p, $now))), $menuOk);
}

/** The menu half of the till rules, without the clock: for the offline snapshot, where the device checks the window itself. */
function packageApplyMenuRules(array $packages, array $menuOk): array {
    $out = [];
    foreach ($packages as $p) {
        if ($p['items'] === null) {
            // Legacy package: only its plain menus.
            foreach ($p['menus'] as $m) if (empty($menuOk[$m['menu_id']])) continue 2;
            $out[] = $p;
            continue;
        }
        $items = [];
        foreach ($p['items'] as $it) {
            if ($it['type'] === 'fixed') {
                if (empty($menuOk[$it['menu_id']])) continue 2;
            } else {
                $it['options'] = array_values(array_filter($it['options'], fn($id) => !empty($menuOk[$id])));
                if (!$it['options']) continue 2;
                $it['pick'] = min($it['pick'], count($it['options']));
            }
            $items[] = $it;
        }
        $p['items'] = $items;
        $out[] = $p;
    }
    return $out;
}
