<?php
// Server-side check that a menu / package may be sold right now through this channel (A2-030).
// menu/snapshot sends the same rules to the devices, but a device is not a security boundary: a modified client could sell a
// package outside its hours or channel. Used by createTransaction() for online sales (an offline sale already happened).

/**
 * Pure: is a package inside its availability window at $now (Asia/Jakarta)? $p carries available_from/to (Y-m-d), available_days (list of 0..6), available_time_from/to (HH:MM).
 * Hours may run past midnight (22:00 to 02:00): the part after midnight still belongs to the day the window started, so the date
 * range and the weekday list are checked against the previous day then (A3-044). Both ends of the hours are inclusive.
 */
function sellableInWindow(array $p, DateTimeInterface $now): bool {
    $time = $now->format('H:i');
    $from = !empty($p['available_time_from']) ? substr((string)$p['available_time_from'], 0, 5) : null;
    $to   = !empty($p['available_time_to']) ? substr((string)$p['available_time_to'], 0, 5) : null;

    $day = $now;
    if ($from !== null && $to !== null && $from > $to) {
        // Overnight window: open from $from until midnight and again from midnight until $to.
        if ($time < $from && $time > $to) return false;
        if ($time <= $to) {
            $day = DateTimeImmutable::createFromInterface($now)->modify('-1 day');
        }
    } else {
        if ($from !== null && $time < $from) return false;
        if ($to !== null && $time > $to) return false;
    }

    $date = $day->format('Y-m-d');
    if (!empty($p['available_from']) && $date < $p['available_from']) return false;
    if (!empty($p['available_to']) && $date > $p['available_to']) return false;
    if (!empty($p['available_days']) && !in_array((int)$day->format('w'), $p['available_days'], true)) return false;
    return true;
}

/** 'outlet' / 'abang' for the sales channel of a request: the cashier's role wins over what the body claims; null = no channel rule (dashboard managers). */
function sellableChannel(?string $roleId, $claimed): ?string {
    if ($roleId === ACCESS_ROLE_OUTLET) return 'outlet';
    if ($roleId === ACCESS_ROLE_ABANG) return 'abang';
    return in_array($claimed, ['outlet', 'abang'], true) ? $claimed : null;
}

/**
 * Returns a message (Indonesian, shown to the cashier) when the item may not be sold, otherwise null.
 * $it: ['menu_id' => ...] or ['package_id' => ...].
 */
function sellableProblem(mysqli $conn, string $schema, array $it, ?string $channel, DateTimeInterface $now): ?string {
    if (isset($it['package_id'])) {
        $stmt = $conn->prepare("SELECT package_name, is_active, is_archived, sell_outlet, sell_abang, available_from, available_to, available_days, available_time_from, available_time_to FROM {$schema}.package WHERE package_id = ? LIMIT 1");
        $id = (string)$it['package_id'];
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $p = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$p || !(int)$p['is_active'] || (int)$p['is_archived']) {
            return 'Paket tidak tersedia';
        }
        $label = 'Paket ' . $p['package_name'];
        $p['available_days'] = $p['available_days'] !== null ? (json_decode($p['available_days'], true) ?: []) : [];
        if (!sellableInWindow($p, $now)) {
            return "$label sedang di luar jam/hari penjualannya";
        }
    } else {
        $stmt = $conn->prepare("SELECT menu_name, is_active, is_archived, sell_outlet, sell_abang FROM {$schema}.menu WHERE menu_id = ? LIMIT 1");
        $id = (string)$it['menu_id'];
        $stmt->bind_param('s', $id);
        $stmt->execute();
        $p = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$p || !(int)$p['is_active'] || (int)$p['is_archived']) {
            return 'Menu tidak tersedia';
        }
        $label = $p['menu_name'];
    }
    if ($channel === 'outlet' && !(int)$p['sell_outlet']) return "$label tidak dijual di outlet";
    if ($channel === 'abang' && !(int)$p['sell_abang']) return "$label tidak dijual lewat abang";
    return null;
}
