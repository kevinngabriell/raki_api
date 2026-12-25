<?php
require_once __DIR__ . '/../core/Money.php';
require_once __DIR__ . '/../transaction/lib.php';
// createTransaction() lives here so both POST /transaction/index.php and the offline batch sync
// (POST /pos/sync.php) use the same sale logic. Only the router differs.

require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../notification/notification.php';
require_once __DIR__ . '/../notification/email.php';
require_once __DIR__ . '/../log.php';
require_once __DIR__ . '/../promo/engine.php';
require_once __DIR__ . '/../voucher/engine.php';
require_once __DIR__ . '/../setoran/lib.php';

// Outcome of one sale when it runs in batch mode (see $GLOBALS['TXN_BATCH']). Carries what jsonResponse would send.
class TransactionReply extends Exception {
    public int $status;
    public array $data;
    public function __construct(int $status, string $message, array $data = []) {
        parent::__construct($message);
        $this->status = $status;
        $this->data = $data;
    }
}

// Normal requests answer straight away. In batch sync the reply is thrown so the caller can record it and go on.
function txnRespond(int $code, string $message, array $data = []): void {
    if (!empty($GLOBALS['TXN_BATCH'])) {
        throw new TransactionReply($code, $message, $data);
    }
    jsonResponse($code, $message, $data);
}

// Offline stock (docs §2.6, §4 nomor 4): true when this saved sale takes its menu past the session's stock.
// Counts the session's sales that happened BEFORE this sale: earlier created_at (the device time for offline sales, a full datetime),
// with transaction_id as the tie-break. transaction_date is a DATE, so using it made every sale of the day "earlier" than this one
// and flagged all of them as soon as the session went over (A2-014). Menus with no session stock row are not checked.
function offlineStockOverrun(mysqli $conn, string $schema, string $transaction_id): bool {
    $stmtSale = $conn->prepare("SELECT session_id, created_at FROM {$schema}.transaction WHERE transaction_id = ?");
    $stmtSale->bind_param('s', $transaction_id);
    $stmtSale->execute();
    $sale = $stmtSale->get_result()->fetch_assoc();
    $stmtSale->close();
    if (!$sale || empty($sale['session_id'])) {
        return false;
    }

    $stmtLines = $conn->prepare("SELECT td.menu_id, SUM(td.quantity) AS qty FROM {$schema}.transaction_detail td WHERE td.transaction_id = ? AND td.menu_id IS NOT NULL GROUP BY td.menu_id");
    $stmtLines->bind_param('s', $transaction_id);
    $stmtLines->execute();
    $lines = $stmtLines->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmtLines->close();

    $stmtLeft = $conn->prepare(
        "SELECT MAX(wss.qty_start) AS qty_start, COALESCE(SUM(" . trxNetQty('td') . "), 0) AS qty_before
         FROM {$schema}.work_session_stock wss
         LEFT JOIN {$schema}.`transaction` t ON t.session_id = wss.session_id AND t.status = 'completed' AND (t.created_at < ? OR (t.created_at = ? AND t.transaction_id < ?))
         LEFT JOIN {$schema}.transaction_detail td ON td.transaction_id = t.transaction_id AND td.menu_id = wss.menu_id
         WHERE wss.session_id = ? AND wss.menu_id = ?"
    );
    foreach ($lines as $line) {
        $stmtLeft->bind_param('sssss', $sale['created_at'], $sale['created_at'], $transaction_id, $sale['session_id'], $line['menu_id']);
        $stmtLeft->execute();
        $left = $stmtLeft->get_result()->fetch_assoc();
        if ($left['qty_start'] === null) {
            continue; // menu not in this session's stock
        }
        if ((int)$left['qty_before'] + (int)$line['qty'] > (int)$left['qty_start']) {
            $stmtLeft->close();
            return true;
        }
    }
    $stmtLeft->close();
    return false;
}

// Cashier roles (app_role.role_name) whose sales get a No. Antrian from pos_queue_counter.
// Outlet and Abang POS both save through this endpoint (the old /pos/transaction.php was removed: 0 calls in 58 days of logs, B6).
const QUEUE_NUMBER_ROLES = ['Outlet'];

// Offline sync (occurred_at): how far a device clock may run ahead, and how old a sale may be when it syncs.
// OFFLINE_SYNC_MAX_AGE_HOURS is a first value; confirm it with the product owner (docs §4.5).
const OFFLINE_SYNC_FUTURE_TOLERANCE_SECONDS = 300;
const OFFLINE_SYNC_MAX_AGE_HOURS = 72;   // was 24: a sale that is older is quarantined by pos/sync.php, never dropped (A2-007)

// D1-021: an offline sale's time comes from the device, so sync flags (never refuses: the money is already taken) a device
// clock that differs from the server's, or a sale that reaches the server long after it happened.
const OFFLINE_SYNC_CLOCK_SKEW_SECONDS = 300;
const OFFLINE_SYNC_LATE_HOURS = 24;

/**
 * $sentAt = the device's clock when it sent the batch (null from older clients), $occurredAt = the sale's time.
 * Returns ['flags' => any of 'device_clock' | 'late_sync', 'clock_skew_seconds' => device minus server, or null].
 */
function txnOfflineClockCheck(?string $sentAt, string $occurredAt, int $nowTs): array {
    $jakarta = new DateTimeZone('Asia/Jakarta');
    $parse = function (?string $value) use ($jakarta): ?int {
        if ($value === null || trim($value) === '') { return null; }
        try { return (new DateTimeImmutable(trim($value), $jakarta))->getTimestamp(); } catch (Exception $e) { return null; }
    };
    $sent = $parse($sentAt);
    $occurred = $parse($occurredAt);
    $skew = $sent === null ? null : $sent - $nowTs;
    $flags = [];
    if ($skew !== null && abs($skew) > OFFLINE_SYNC_CLOCK_SKEW_SECONDS) { $flags[] = 'device_clock'; }
    if ($occurred !== null && $nowTs - $occurred > OFFLINE_SYNC_LATE_HOURS * 3600) { $flags[] = 'late_sync'; }
    return ['flags' => $flags, 'clock_skew_seconds' => $skew];
}

// A2-006: how far back a manager may date a sale (staff always get today's date).
const TXN_BACKDATE_MAX_DAYS = 62;

// Offline sync (docs §4.3): the server's current price for one cart line, from the live menu or package.
// Null when the menu/package is not active or does not exist; the sale is then rejected.
// $activeOnly = false: used for offline sales, which already happened: a menu switched off or archived after the sale is still priced.
function offlineServerUnitPrice($conn, string $schema, array $it, bool $hasPackage, bool $activeOnly = true): ?float {
    $table  = $hasPackage ? 'package' : 'menu';
    $idCol  = $hasPackage ? 'package_id' : 'menu_id';
    $priceCol = $hasPackage ? 'package_price' : 'price';
    $id = (string)($hasPackage ? $it['package_id'] : $it['menu_id']);
    $activeSql = $activeOnly ? ' AND is_active = 1 AND is_archived = 0' : '';
    $stmt = $conn->prepare("SELECT $priceCol AS server_price FROM {$schema}.$table WHERE $idCol = ?$activeSql LIMIT 1");
    if (!$stmt) {
        throw new Exception('Prepare price lookup failed: ' . $conn->error);
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (float)$row['server_price'] : null;
}

// GPS of the driver (§6): optional, sent together or not at all. Only the native app sends it. Returns [lat, lng] as floats or nulls.
function txnParseGps($latitude, $longitude): array {
    if (($latitude === null) !== ($longitude === null)) {
        txnRespond(422, 'latitude dan longitude harus dikirim bersamaan');
    }
    if ($latitude !== null && (!is_numeric($latitude) || abs((float)$latitude) > 90)) {
        txnRespond(422, 'Invalid latitude');
    }
    if ($longitude !== null && (!is_numeric($longitude) || abs((float)$longitude) > 180)) {
        txnRespond(422, 'Invalid longitude');
    }
    $latitude = $latitude === null ? null : (float)$latitude;
    $longitude = $longitude === null ? null : (float)$longitude;
    return [$latitude, $longitude];
}

// A2-006: the sale date is never taken on trust from the client.
//  - offline sale: the device time, already checked by the caller (not in the future, not older than OFFLINE_SYNC_MAX_AGE_HOURS);
//  - staff: always today (Jakarta). Backdating would let an expired voucher be used and move revenue between days;
//  - Owner/Mitra: a real date, not in the future, at most TXN_BACKDATE_MAX_DAYS back (an edit may keep its original date).
function txnResolveSaleDate(array $input, ?string $occurred_at, object $actor, ?array $edit): string {
    $todayJakarta = getCurrentDateTimeJakarta();
    if ($occurred_at !== null) {
        $transaction_date = $occurred_at;
    } elseif (!accessIsManager($actor)) {
        $transaction_date = $todayJakarta;
    } else {
        $rawDate = $input['transaction_date'] ?? null;
        if ($rawDate === null || trim((string)$rawDate) === '') {
            $transaction_date = $todayJakarta;
        } else {
            $transaction_date = normalizeDateTimeOrNull($rawDate);
            if ($transaction_date === null) {
                try {
                    $transaction_date = (new DateTimeImmutable(trim((string)$rawDate), new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
                } catch (Exception $e) {
                    txnRespond(422, 'transaction_date tidak valid');
                }
            }
            $keepsOwnDate = $edit && substr($transaction_date, 0, 10) === substr((string)$edit['transaction_date'], 0, 10);
            if (!$keepsOwnDate) {
                $day   = substr($transaction_date, 0, 10);
                $today = substr($todayJakarta, 0, 10);
                if ($day > $today) {
                    txnRespond(422, 'transaction_date tidak boleh di masa depan');
                }
                if ($day < date('Y-m-d', strtotime($today . ' -' . TXN_BACKDATE_MAX_DAYS . ' days'))) {
                    txnRespond(422, 'transaction_date terlalu lama (maksimal ' . TXN_BACKDATE_MAX_DAYS . ' hari ke belakang)');
                }
            }
        }
    }
    return $transaction_date;
}

// Payment rows of a sale: every payment needs a method from the allowed list and a positive whole amount. Returns [rows, total paid].
function txnPreparePayments(array $payments): array {
    $allowed_methods = ['cash', 'qris', 'edc_flazz']; // kalau nanti ada transfer, qris_midtrans tinggal tambahin
    $prepared_payments = [];
    $total_paid = 0;

    foreach ($payments as $idx => $p) {
        if (!is_array($p) || !isset($p['payment_method']) || !isset($p['amount']) || !is_string($p['payment_method'])) {
            txnRespond(422, "Invalid payment at index $idx. Require payment_method and amount.");
        }

        $method = $p['payment_method'];
        $amount = txnWholeNumber($p['amount'], 1, TXN_MAX_AMOUNT) ?? 0;

        if (!in_array($method, $allowed_methods, true)) {
            txnRespond(422, "Invalid payment_method at index $idx.");
        }

        if ($amount <= 0) {
            txnRespond(422, "Invalid payment amount at index $idx.");
        }

        // Optional EDC receipt number ("No. Referensi"). Only kept for edc_flazz; ignored on other methods.
        $reference_no = null;
        // reference_no: the EDC approval code only. QRIS gets no reference by design: field sales are entered in a batch after the round, so no RRN is available at entry time (A2-028).
        if ($method === 'edc_flazz' && isset($p['reference_no']) && is_scalar($p['reference_no']) && trim((string)$p['reference_no']) !== '') {
            $reference_no = trim((string)$p['reference_no']);
            if (mb_strlen($reference_no) > 50) {
                txnRespond(422, "reference_no at index $idx must be at most 50 characters.");
            }
        }

        $total_paid += $amount;
        $prepared_payments[] = [
            'payment_method' => $method,
            'amount' => $amount,
            'reference_no' => $reference_no,
        ];
    }
    return [$prepared_payments, $total_paid];
}

// Prices and checks every cart line against the server's menus/packages. Packages are expanded into their menus.
// $offline = the sale comes from the offline queue (server price wins, hours/channel are not re-checked).
// Returns [total before discounts, prepared detail rows, promo-engine lines, total cups].
function txnPriceCart(mysqli $conn, string $schema, array $items, bool $offline, bool $trust_client_price, ?string $sale_channel_for_check): array {
    $total_amount = 0;
    $prepared_items = [];
    $promo_lines = []; // the cart as the promo engine sees it, see apply_promo below

    foreach ($items as $idx => $it) {
        if (!is_array($it)) {
            txnRespond(422, "Invalid item at index $idx.");
        }
        $has_menu    = isset($it['menu_id']);
        $has_package = isset($it['package_id']);
        if (($has_menu && !is_string($it['menu_id'])) || ($has_package && !is_string($it['package_id']))) {
            txnRespond(422, "Invalid item at index $idx. menu_id / package_id must be a string.");
        }

        if (!$has_menu && !$has_package) {
            txnRespond(422, "Invalid item at index $idx. Require menu_id or package_id, quantity, unit_price.");
        }

        if (!isset($it['quantity']) || !isset($it['unit_price'])) {
            txnRespond(422, "Invalid item at index $idx. Require quantity and unit_price.");
        }

        $quantity   = txnWholeNumber($it['quantity'], 1, TXN_MAX_QTY) ?? 0;
        $unit_price = txnWholeNumber($it['unit_price'], 0, TXN_MAX_AMOUNT);

        if ($quantity <= 0 || $unit_price === null) {
            txnRespond(422, "Invalid item values at index $idx.");
        }

        // The price is always the server's menu/package price, never the device's (A2-003).
        //  - offline sale (docs §4.3): the server price silently replaces the device price, which is only kept as the sale's
        //    record in the difference (sync_diff_amount). A menu switched off after the sale is still priced;
        //  - online sale: the device price must equal the server price, otherwise 409 with the current price so the POS can refresh;
        //  - Owner/Mitra bundle and edits are manager actions that set their own price.
        if ($offline) {
            $server_price = offlineServerUnitPrice($conn, $schema, $it, $has_package, false);
            if ($server_price === null) {
                txnRespond(422, $has_package
                    ? "Paket tidak ditemukan: {$it['package_id']}"
                    : "Menu tidak ditemukan: {$it['menu_id']}");
            }
            $unit_price = $server_price;
        } elseif (!$trust_client_price) {
            $server_price = offlineServerUnitPrice($conn, $schema, $it, $has_package);
            if ($server_price === null) {
                txnRespond(422, $has_package
                    ? "Paket tidak aktif atau tidak ditemukan: {$it['package_id']}"
                    : "Menu tidak aktif atau tidak ditemukan: {$it['menu_id']}");
            }
            if ((int)round($server_price) !== (int)round($unit_price)) {
                txnRespond(409, 'Harga berubah. Muat ulang menu lalu coba lagi.', [
                    'reason'       => 'price_changed',
                    'menu_id'      => $has_package ? null : (string)$it['menu_id'],
                    'package_id'   => $has_package ? (string)$it['package_id'] : null,
                    'server_price' => (int)round($server_price),
                    'client_price' => (int)round($unit_price),
                ]);
            }
            $unit_price = $server_price;
        }
        $unit_price = (int)round($unit_price);

        // Online sale of a menu/package that is off, outside its hours or not for this channel is refused on the server too (A2-030).
        if (!$offline && !$trust_client_price) {
            $problem = sellableProblem($conn, $schema, $it, $sale_channel_for_check, new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')));
            if ($problem !== null) {
                txnRespond(409, $problem, ['reason' => 'not_sellable']);
            }
        }

        $subtotal = $quantity * $unit_price;
        $total_amount += $subtotal;

        $promo_lines[] = [
            'index'      => $idx,
            'menu_id'    => $has_package ? null : (string)$it['menu_id'],
            'package_id' => $has_package ? (string)$it['package_id'] : null,
            'quantity'   => $quantity,
            'unit_price' => $unit_price,
        ];

        // Optional per-item modifiers (Outlet role sugar/ice customization). Only meaningful
        // for individually-sold menu items, not packages — see docs/pos-sugar-ice-level-outlet.md.
        $sugar_level = isset($it['sugar_level']) && $it['sugar_level'] !== '' ? (string)$it['sugar_level'] : null;
        $ice_level   = isset($it['ice_level']) && $it['ice_level'] !== '' ? (string)$it['ice_level'] : null;

        if ($has_package) {
            // Expand package → individual menus
            $stmtPkg = $conn->prepare("SELECT pm.menu_id, m.price FROM {$schema}.package_menu pm
                 JOIN {$schema}.menu m ON m.menu_id = pm.menu_id
                 WHERE pm.package_id = ? AND m.is_active = 1");
            $stmtPkg->bind_param('s', $it['package_id']);
            $stmtPkg->execute();
            $pkg_menus = $stmtPkg->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmtPkg->close();

            if (!$pkg_menus) {
                txnRespond(404, "package_id '{$it['package_id']}' not found or has no active menus");
            }

            // The package price is spread over its component menus in proportion to their own prices, so "menu terlaris" and revenue
            // per menu are not skewed towards the cheap or the expensive component (A2-042). Remainder rupiah go to the first row.
            $pkg_shares = moneySplitProportional($subtotal, array_column($pkg_menus, 'price'));

            foreach ($pkg_menus as $i => $pm) {
                $prepared_items[] = [
                    'menu_id'    => $pm['menu_id'],
                    'quantity'   => $quantity,
                    'subtotal'   => $pkg_shares[$i],
                    'package_id' => $it['package_id'],
                    'sugar_level' => null,
                    'ice_level'   => null,
                    'cart_index'  => $idx,
                    'discount_amount' => 0,
                ];
            }
        } else {
            $prepared_items[] = [
                'menu_id'    => $it['menu_id'],
                'quantity'   => $quantity,
                'subtotal'   => $subtotal,
                'package_id' => null,
                'sugar_level' => $sugar_level,
                'ice_level'   => $ice_level,
                'cart_index'  => $idx,
                'discount_amount' => 0,
            ];
        }
    }

    // Compute total_item server-side (each menu in a package counts individually)
    $total_items = 0;
    foreach ($prepared_items as $pi) {
        $total_items += $pi['quantity'];
    }
    return [$total_amount, $prepared_items, $promo_lines, $total_items];
}

// Promo, then voucher (stacks with the promo), then the bundle's manual discount, all recomputed from the server's rules. Discounted
// sales are stored net: every detail subtotal and the total are after discount. $prepared_items are updated with each line's share.
function txnApplyDiscounts(mysqli $conn, string $schema, array $input, string $company_id, ?string $role, ?string $username, bool $offline,
                           array $promo_lines, array $prepared_items, $total_amount, int $manual_discount): array {
    // --- Promo (opt-in) ---
    // Only requests that send apply_promo are discounted, so POS builds that don't know about
    // promos keep the exact behaviour above. The discount is always recomputed here from the saved
    // rules (never taken from the client) by the same engine POST /promo/check.php previews with,
    // and payments must then add up to the discounted total. Discounted sales are stored net:
    // transaction.total_amount and every detail subtotal are after discount.
    // Offline sync (docs §4.3, §4.3 promo): the server always works out the promo itself, so a device that
    // leaves apply_promo off cannot lose it silently. Online sales keep the opt-in flag.
    $apply_promo = $offline || filter_var($input['apply_promo'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $gross_amount = $total_amount;
    $discount_amount = 0;
    $promo_applied = null;
    $promo_discount = 0;
    $promo_result = null;

    if ($apply_promo) {
        $promo_result = promoEvaluateRequest(
            $conn, $schema, (string)$company_id, promoResolveRoleName($conn, $role),
            $input['transaction_date'] ?? null, $promo_lines,
            ['channel' => in_array($input['channel'] ?? null, ['outlet', 'abang'], true) ? $input['channel'] : null,
             'allow_past' => $offline || promoIsManagerRole($role)]
        );
        $discount_amount = $promo_result['discount_amount'];
        $promo_applied = $promo_result['applied'];
        $promo_discount = $discount_amount;

        if ($discount_amount > 0) {
            $line_discounts = array_column($promo_result['lines'], 'discount_amount', 'index');
            promoApplyLineDiscounts($prepared_items, $line_discounts);
            $total_amount = $gross_amount - $discount_amount;
        }
    }

    // --- Voucher (optional, stacks with the promo) ---
    // Computed on the cart after the promo and validated again here; the use is recorded inside the
    // DB transaction below. A bad code rejects the sale (the POS shows the reason).
    $voucher_code = voucherNormalizeCode($input['voucher_code'] ?? '');
    $voucher_applied = null;
    $voucher_discount = 0;
    $sale_channel = in_array($input['channel'] ?? null, ['outlet', 'abang'], true) ? $input['channel'] : null;
    if ($voucher_code !== '') {
        voucherGuessGate($username ?? null);
        $voucher_row = voucherFindByCode($conn, $schema, $voucher_code);
        if (!$voucher_row) {
            voucherGuessMiss($username ?? null);
        }
        $cart_after_promo = $promo_result['lines'] ?? voucherPlainCart($promo_lines);
        $ve = $voucher_row
            ? voucherEvaluate($conn, $schema, $voucher_row, (string)$company_id, $sale_channel, $cart_after_promo,
                promoLoadMenuInfo($conn, $schema, array_column($promo_lines, 'menu_id')), promoSaleDate($input['transaction_date'] ?? null, promoTodayJakarta()))
            : voucherRejected('not_found');
        if (!$ve['valid']) {
            txnRespond(422, $ve['message'], ['reason' => $ve['reason']]);
        }
        $voucher_discount = $ve['discount_amount'];
        promoApplyLineDiscounts($prepared_items, $ve['line_discounts'] ?? []);
        $discount_amount += $voucher_discount;
        $total_amount = $gross_amount - $discount_amount;
        $voucher_applied = ['voucher_id' => $ve['voucher_id'], 'voucher_name' => $ve['voucher_name'], 'code' => $ve['code'], 'discount_amount' => $voucher_discount];
    }

    // Bundle: manual discount spread over the lines in proportion to their value.
    if ($manual_discount > 0) {
        $manual_discount = min($manual_discount, (int)$gross_amount);
        $shares = promoAllocate($manual_discount, array_map(fn($pi) => (int)$pi['subtotal'], $prepared_items));
        foreach ($prepared_items as $i => &$pi) {
            $pi['discount_amount'] += $shares[$i] ?? 0;
            $pi['subtotal'] -= $shares[$i] ?? 0;
        }
        unset($pi);
        $discount_amount += $manual_discount;
        $total_amount = $gross_amount - $discount_amount;
    }
    return [
        'prepared_items' => $prepared_items, 'total_amount' => $total_amount, 'gross_amount' => $gross_amount, 'discount_amount' => $discount_amount,
        'apply_promo' => $apply_promo, 'promo_applied' => $promo_applied, 'promo_discount' => $promo_discount,
        'voucher_applied' => $voucher_applied, 'voucher_code' => $voucher_code, 'voucher_discount' => $voucher_discount, 'sale_channel' => $sale_channel,
    ];
}

// After the sale is committed: WhatsApp to the outlet's PIC (e-mail to the Owner if WhatsApp fails). Outlet and native sales are summarised
// by the daily recap instead. Never throws: an error here must not turn a saved sale into a reported failure.
function txnNotifySale(mysqli $conn, string $company_id, ?string $username, $total_amount, $total_cups, ?string $creatorRoleName, bool $isNativeClient): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    try {
        if ($creatorRoleName !== 'Outlet' && !$isNativeClient) {
            // Fetch PIC contact from app_company
            $sqlPhone = "SELECT pic_contact FROM {$coreSchema}.app_company WHERE company_id = ?";
            $stmtPhone = $conn->prepare($sqlPhone);

            if ($stmtPhone) {
                $stmtPhone->bind_param('s', $company_id);
                if ($stmtPhone->execute()) {
                    $resultPhone = $stmtPhone->get_result();
                    if ($rowPhone = $resultPhone->fetch_assoc()) {
                        $ownerPhone = preg_replace('/[^0-9]/', '', $rowPhone['pic_contact']); // sanitize
                    }
                }
            }

            if (!empty($ownerPhone)) {
                $chatId = $ownerPhone . '@c.us';

                // WhatsApp-friendly message
                $text = "Halo! 👋\n\n"
                    . "Berikut adalah rekap penjualan *Raki Coffee* hari ini oleh *{$username}*:\n\n"
                    . "*Total Penjualan:* Rp " . number_format($total_amount, 0, ',', '.') . "\n"
                    . "*Jumlah Cup:* " . $total_cups . " cup\n\n"
                    . "Detail lengkap dapat dilihat melalui *Dashboard Raki*.\n"
                    . "Terima kasih dan semangat selalu! ☕😊";

                $waResult = sendWhatsAppText($chatId, $text);

                if (!$waResult['success']) {
                    error_log('Gagal kirim WhatsApp: ' . ($waResult['raw'] ?? ''));

                    // Fallback: send email to business owner
                    $sqlOwnerEmail = "SELECT u.email FROM {$coreSchema}.app_user u JOIN {$coreSchema}.app_role r ON r.app_role_id = u.app_role_id WHERE u.company_id = ? AND r.role_name = 'Owner' AND u.email IS NOT NULL AND u.email != '' LIMIT 1";
                    $stmtOwnerEmail = $conn->prepare($sqlOwnerEmail);
                    if ($stmtOwnerEmail) {
                        $stmtOwnerEmail->bind_param('s', $company_id);
                        if ($stmtOwnerEmail->execute()) {
                            $ownerEmailResult = $stmtOwnerEmail->get_result();
                            if ($ownerEmailRow = $ownerEmailResult->fetch_assoc()) {
                                $ownerEmail   = $ownerEmailRow['email'];
                                $emailSubject = 'Rekap Penjualan Raki Coffee - ' . date('d M Y');
                                $emailBody    = "<p>Halo!</p>"
                                    . "<p>Berikut adalah rekap penjualan <strong>Raki Coffee</strong> hari ini oleh <strong>" . htmlspecialchars((string)$username, ENT_QUOTES, 'UTF-8') . "</strong>:</p>"
                                    . "<p><strong>Total Penjualan:</strong> Rp " . number_format($total_amount, 0, ',', '.') . "</p>"
                                    . "<p><strong>Jumlah Cup:</strong> {$total_cups} cup</p>"
                                    . "<p>Detail lengkap dapat dilihat melalui <strong>Dashboard Raki</strong>.</p>"
                                    . "<p>Terima kasih dan semangat selalu!</p>";
                                $emailFallback = sendEmail($ownerEmail, $emailSubject, $emailBody);
                                if (!$emailFallback['success']) {
                                    error_log('Gagal kirim email fallback: ' . ($emailFallback['error'] ?? ''));
                                }
                            }
                        }
                        $stmtOwnerEmail->close();
                    }
                }
            }
        }
    } catch (Throwable $notifyError) {
        error_log('Notifikasi transaksi gagal (transaksi tetap tersimpan): ' . $notifyError->getMessage());
    }
}

// The writes of one sale, run inside the caller's DB transaction (the caller begins, commits and rolls back): header, queue number, session
// link, offline/GPS facts, detail rows, payments, promo and voucher use, offline stock flag and stamp. Throws on any failure.
// $edit = the existing row when this rebuilds a sale. Returns what the reply and the notification need.
function txnPersistSale(mysqli $conn, string $schema, array $sale, ?array $edit): array {
    ['apply_promo' => $apply_promo, 'client_transaction_id' => $client_transaction_id, 'company_id' => $company_id, 'created_for' => $created_for, 'creatorRoleName' => $creatorRoleName, 'discount_amount' => $discount_amount, 'extra_columns' => $extra_columns, 'latitude' => $latitude, 'longitude' => $longitude, 'member_user_id' => $member_user_id, 'notes' => $notes, 'occurred_at' => $occurred_at, 'prepared_items' => $prepared_items, 'prepared_payments' => $prepared_payments, 'promo_applied' => $promo_applied, 'promo_discount' => $promo_discount, 'sale_channel' => $sale_channel, 'sell_end' => $sell_end, 'sell_start' => $sell_start, 'source' => $source, 'sync_diff_amount' => $sync_diff_amount, 'total_amount' => $total_amount, 'total_items' => $total_items, 'transaction_date' => $transaction_date, 'username' => $username, 'voucher_applied' => $voucher_applied, 'voucher_code' => $voucher_code, 'voucher_discount' => $voucher_discount] = $sale;
    // Generate IDs
    $transaction_id = $edit ? $edit['transaction_id'] : 'trx' . bin2hex(random_bytes(8));
    if ($edit) {
        // An edit keeps the member the sale already had (the stamp is already in the ledger); only a sale without one can gain one.
        $stmtOld = $conn->prepare("SELECT member_user_id FROM {$schema}.transaction WHERE transaction_id = ?");
        $stmtOld->bind_param('s', $transaction_id);
        $stmtOld->execute();
        $oldMember = $stmtOld->get_result()->fetch_assoc()['member_user_id'] ?? null;
        $stmtOld->close();
        if ($oldMember !== null) {
            $member_user_id = $oldMember;
        }
        foreach (['transaction_detail', 'transaction_payment', 'transaction_promo', 'voucher_usage', 'transaction'] as $table) {
            $stmtClear = $conn->prepare("DELETE FROM {$schema}.$table WHERE transaction_id = ?");
            $stmtClear->bind_param('s', $transaction_id);
            $stmtClear->execute();
            $stmtClear->close();
        }
    }

    // No. Antrian: POS sales take the next number from the same per-company, per-day counter
    // as /pos/queue-next.php, inside this DB transaction so a failed sale doesn't burn a number.
    // The day is the real (DB) date, not transaction_date: the number goes on the ticket handed
    // out now. Dashboard entries by other roles are left NULL.
    // An offline sale (occurred_at set) is synced later and its customer already holds the device's own "O-001" label, so it takes
    // no number here: a number issued at sync time would be unseen by that customer and would push the queue of those waiting (A2-045).
    $queue_number = null;
    if (!$edit && $occurred_at === null && in_array($creatorRoleName, QUEUE_NUMBER_ROLES, true)) {
        $stmtQueue = $conn->prepare("INSERT INTO {$schema}.pos_queue_counter (company_id, queue_date, counter) VALUES (?, CURDATE(), LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE counter = LAST_INSERT_ID(counter + 1)");
        if (!$stmtQueue) {
            throw new Exception('Prepare queue number failed: ' . $conn->error);
        }
        $stmtQueue->bind_param('s', $company_id);
        if (!$stmtQueue->execute()) {
            throw new Exception('Execute queue number failed: ' . $stmtQueue->error);
        }
        $queueRes = $conn->query("SELECT LAST_INSERT_ID() AS queue_number");
        $queue_number = (int)$queueRes->fetch_assoc()['queue_number'];
    }

    // Insert into `transaction` (header)
    // Only a discounted sale touches the promo-era columns/tables, so ordinary sales run the
    // original statements and don't depend on promo/promo_migration.sql having been applied.
    if ($discount_amount > 0) {
        $sqlHeader = "INSERT INTO {$schema}.transaction (transaction_id, company_id, transaction_date, total_amount, created_at, created_by, updated_at, updated_by, total_item, queue_number, discount_amount) VALUES (?, ?, ?, ?, NOW(), ?, NOW(), ?, ?, ?, ?)";
    } else {
        $sqlHeader = "INSERT INTO {$schema}.transaction (transaction_id, company_id, transaction_date, total_amount, created_at, created_by, updated_at, updated_by, total_item, queue_number) VALUES (?, ?, ?, ?, NOW(), ?, NOW(), ?, ?, ?)";
    }
    $stmtHeader = $conn->prepare($sqlHeader);

    if (!$stmtHeader) {
        throw new Exception('Prepare header failed: ' . $conn->error);
    }

    if ($discount_amount > 0) {
        $stmtHeader->bind_param('sssissiii', $transaction_id, $company_id, $transaction_date, $total_amount, $username, $username, $total_items, $queue_number, $discount_amount);
    } else {
        $stmtHeader->bind_param('sssissii', $transaction_id, $company_id, $transaction_date, $total_amount, $username, $username, $total_items, $queue_number);
    }
    
    if (!$stmtHeader->execute()) {
        throw new Exception('Execute header failed: ' . $stmtHeader->error);
    }

    // Stok per sesi (Kasir Abang, §2.6): link a new sale to the driver's work session that was open
    // at the sale time (transaction_date, which is occurred_at for offline sales). Bundles are not linked.
    if (!$edit && $source !== 'bundle') {
        $stmtSess = $conn->prepare("UPDATE {$schema}.transaction SET session_id = (SELECT ws.session_id FROM {$schema}.work_session ws WHERE ws.company_id = ? AND ws.user_id = ? AND ws.started_at <= ? AND (ws.ended_at IS NULL OR ws.ended_at >= ?) ORDER BY ws.started_at DESC LIMIT 1) WHERE transaction_id = ?");
        if (!$stmtSess) {
            throw new Exception('Prepare session link failed: ' . $conn->error);
        }
        $stmtSess->bind_param('sssss', $company_id, $username, $transaction_date, $transaction_date, $transaction_id);
        if (!$stmtSess->execute()) {
            throw new Exception('Execute session link failed: ' . $stmtSess->error);
        }
        $stmtSess->close();
    }

    // Jam penjualan (docs §2.2, §7): created_at is the time of day used by the apps and reports, so an offline
    // sale takes its occurred_at here. The time it reached the server is kept in synced_at.
    if (!$edit && $occurred_at !== null) {
        $stmtAt = $conn->prepare("UPDATE {$schema}.transaction SET created_at = ? WHERE transaction_id = ?");
        if (!$stmtAt) {
            throw new Exception('Prepare sale time failed: ' . $conn->error);
        }
        $stmtAt->bind_param('ss', $occurred_at, $transaction_id);
        if (!$stmtAt->execute()) {
            throw new Exception('Execute sale time failed: ' . $stmtAt->error);
        }
        $stmtAt->close();
    }

    if ($edit) {
        // Keep who and when it was originally recorded.
        // client_transaction_id and the sync facts stay too: an edit rewrites the row, and without them a later retry of the
        // same offline sale would not be recognised as a duplicate and would be saved twice (A2-011).
        $stmtKeep = $conn->prepare("UPDATE {$schema}.transaction SET created_at = ?, created_by = ?, queue_number = ?, session_id = ?, latitude = ?, longitude = ?, source_type = ?, client_transaction_id = ?, synced_at = ?, sync_diff_amount = ?, stock_overrun = ? WHERE transaction_id = ?");
        $keepOverrun = (int)($edit['stock_overrun'] ?? 0);
        $keepDiff = isset($edit['sync_diff_amount']) ? (int)$edit['sync_diff_amount'] : null;
        $stmtKeep->bind_param('ssisddsssiis', $edit['created_at'], $edit['created_by'], $edit['queue_number'], $edit['session_id'], $edit['latitude'], $edit['longitude'], $edit['source_type'], $edit['client_transaction_id'], $edit['synced_at'], $keepDiff, $keepOverrun, $transaction_id);
        $stmtKeep->execute();
        $stmtKeep->close();
    }
    if ($extra_columns) {
        $stmtExtra = $conn->prepare("UPDATE {$schema}.transaction SET source = ?, created_for = ?, notes = ?, sell_start = ?, sell_end = ? WHERE transaction_id = ?");
        $stmtExtra->bind_param('ssssss', $source, $created_for, $notes, $sell_start, $sell_end, $transaction_id);
        $stmtExtra->execute();
        $stmtExtra->close();
    }
    // Offline sync and GPS (§2.1, §2.2, §3b, §6). Written only when the request sent them, so other sales are unchanged.
    if ($client_transaction_id !== null || $occurred_at !== null || $latitude !== null || $sync_diff_amount !== null) {
        $synced_at = $occurred_at !== null ? getCurrentDateTimeJakarta() : null;
        $stmtMeta = $conn->prepare("UPDATE {$schema}.transaction SET client_transaction_id = ?, synced_at = ?, sync_diff_amount = ?, latitude = ?, longitude = ? WHERE transaction_id = ?");
        $stmtMeta->bind_param('ssidds', $client_transaction_id, $synced_at, $sync_diff_amount, $latitude, $longitude, $transaction_id);
        if (!$stmtMeta->execute()) {
            throw new Exception('Execute sync metadata failed: ' . $stmtMeta->error);
        }
        $stmtMeta->close();
    }

    // Insert details
    // package_id + line_no (the cart index) let /pos/history.php fold a package's component
    // rows back into the one "Paket" line the cashier sold.
    if ($discount_amount > 0) {
        $sqlDetail = "INSERT INTO {$schema}.transaction_detail (detail_id, transaction_id, menu_id, quantity, subtotal, discount_amount, sugar_level, ice_level, package_id, line_no, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    } else {
        $sqlDetail = "INSERT INTO {$schema}.transaction_detail (detail_id, transaction_id, menu_id, quantity, subtotal, sugar_level, ice_level, package_id, line_no, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    }
    $stmtDetail = $conn->prepare($sqlDetail);

    if (!$stmtDetail) {
        throw new Exception('Prepare detail failed: ' . $conn->error);
    }

    $response_items = [];
    foreach ($prepared_items as $pi) {
        $detail_id = 'trd' . bin2hex(random_bytes(8));
        $menu_id = $pi['menu_id'];
        $qty = $pi['quantity'];
        $subtotal = $pi['subtotal'];
        $sugar_level = $pi['sugar_level'];
        $ice_level = $pi['ice_level'];
        $line_discount = $pi['discount_amount'];
        $package_id = $pi['package_id'];
        $line_no = (int)$pi['cart_index'];
        if ($discount_amount > 0) {
            $stmtDetail->bind_param('sssiiisssi', $detail_id, $transaction_id, $menu_id, $qty, $subtotal, $line_discount, $sugar_level, $ice_level, $package_id, $line_no);
        } else {
            $stmtDetail->bind_param('sssiisssi', $detail_id, $transaction_id, $menu_id, $qty, $subtotal, $sugar_level, $ice_level, $package_id, $line_no);
        }

        if (!$stmtDetail->execute()) {
            throw new Exception('Execute detail failed: ' . $stmtDetail->error);
        }

        $response_items[] = [
            'detail_id' => $detail_id,
            'menu_id' => $menu_id,
            'quantity' => $qty,
            'subtotal' => $subtotal,
            'sugar_level' => $sugar_level,
            'ice_level' => $ice_level,
        ];
        if ($apply_promo) {
            $response_items[count($response_items) - 1]['discount_amount'] = $line_discount;
        }
    }

    // Insert payment breakdown ke transaction_payment_daily
    $sqlPayment = "INSERT INTO {$schema}.transaction_payment (payment_id, transaction_id, payment_method, amount, company_id, reference_no, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())";
    $stmtPayment = $conn->prepare($sqlPayment);

    if (!$stmtPayment) {
        throw new Exception('Prepare payment failed: ' . $conn->error);
    }

    foreach ($prepared_payments as $pay) {
        $payment_id = 'pay' . bin2hex(random_bytes(8));
        $method = $pay['payment_method'];
        $amount = $pay['amount'];
        $reference_no = $pay['reference_no'];

        $stmtPayment->bind_param('sssiss', $payment_id, $transaction_id, $method, $amount, $company_id, $reference_no);
        if (!$stmtPayment->execute()) {
            throw new Exception('Execute payment failed: ' . $stmtPayment->error);
        }
    }

    // Audit which promo discounted this sale (promo_name is a snapshot; see promo_migration.sql).
    if ($promo_applied && $promo_discount > 0) {
        $stmtPromo = $conn->prepare("INSERT INTO {$schema}.transaction_promo (transaction_promo_id, transaction_id, promo_id, promo_name, applications, discount_amount) VALUES (?, ?, ?, ?, ?, ?)");
        $promo_row_id = 'trp' . bin2hex(random_bytes(8));
        $promo_id = $promo_applied['promo_id'];
        $promo_name = $promo_applied['promo_name'];
        $promo_applications = $promo_applied['applications'];
        $stmtPromo->bind_param('ssssii', $promo_row_id, $transaction_id, $promo_id, $promo_name, $promo_applications, $promo_discount);
        if (!$stmtPromo->execute()) {
            throw new Exception('Execute promo usage failed: ' . $stmtPromo->error);
        }
    }

    if ($voucher_applied) {
        voucherRecordUse($conn, $schema, $voucher_code, $transaction_id, (string)$username, (string)$company_id, $sale_channel, $voucher_discount);
    }

    // compute total cups (exclude certain menu IDs, e.g. non-cup items)
    $total_cups = 0;
    $excluded_menu_ids = BUSINESS_NON_CUP_MENU_IDS; // not counted as a cup

    foreach ($prepared_items as $pi) {
        if (!in_array($pi['menu_id'], $excluded_menu_ids, true)) {
            $total_cups += $pi['quantity'];
        }
    }

    // Stok offline (§2.6): an offline sale is saved even when it goes past the session's stock. It is flagged instead.
    // Inside the DB transaction, so the flag and the sale are saved together.
    $stock_overrun = false;
    if (!$edit && $occurred_at !== null && $source !== 'bundle') {
        $stock_overrun = offlineStockOverrun($conn, $schema, $transaction_id);
        if ($stock_overrun) {
            $stmtOverrun = $conn->prepare("UPDATE {$schema}.transaction SET stock_overrun = 1 WHERE transaction_id = ?");
            $stmtOverrun->bind_param('s', $transaction_id);
            if (!$stmtOverrun->execute()) {
                throw new Exception('Execute stock overrun flag failed: ' . $stmtOverrun->error);
            }
            $stmtOverrun->close();
        }
        // A sale that arrives late (it happened BEFORE sales already saved) can push those over the stock. Look at the sales of the
        // session that happened after this one and flag the ones that now go over, so the result does not depend on the order the
        // device sent them in (A2-014).
        $stmtLater = $conn->prepare("SELECT transaction_id FROM {$schema}.transaction WHERE session_id = (SELECT session_id FROM {$schema}.transaction WHERE transaction_id = ?) AND transaction_id <> ? AND stock_overrun = 0 AND synced_at IS NOT NULL AND (created_at > (SELECT created_at FROM {$schema}.transaction WHERE transaction_id = ?) OR (created_at = (SELECT created_at FROM {$schema}.transaction WHERE transaction_id = ?) AND transaction_id > ?)) LIMIT 100");
        $stmtLater->bind_param('sssss', $transaction_id, $transaction_id, $transaction_id, $transaction_id, $transaction_id);
        $stmtLater->execute();
        $laterIds = array_column($stmtLater->get_result()->fetch_all(MYSQLI_NUM), 0);
        $stmtLater->close();
        foreach ($laterIds as $laterId) {
            if (offlineStockOverrun($conn, $schema, $laterId)) {
                $stmtFlag = $conn->prepare("UPDATE {$schema}.transaction SET stock_overrun = 1 WHERE transaction_id = ?");
                $stmtFlag->bind_param('s', $laterId);
                $stmtFlag->execute();
                $stmtFlag->close();
            }
        }
    }

    // Stamp: one per paid sale, inside the same DB transaction so the sale and its stamp are saved together or not at all.
    $stamp_given = false;
    if ($member_user_id !== null) {
        $stamp_given = stampAward($conn, $schema, $member_user_id, (string)$company_id, $transaction_id, (int)$total_amount, (string)$username);
    }
    return compact('member_user_id', 'queue_number', 'response_items', 'stamp_given', 'stock_overrun', 'total_cups', 'transaction_id');
}

// $edit = the existing transaction row when this is a PUT: the sale is rebuilt under the same id, time and kasir.
function createTransaction($conn, $schema, $input, $username, $role = null, $token_company_id = null, ?array $edit = null){
    $coreSchema = MOVIRA_CORE_SCHEMA;
    // Basic validation
    if (!$input || !isset($input['items']) || !is_array($input['items']) || count($input['items']) === 0) {
        txnRespond(422, 'Invalid payload. Require non-empty items array.');
    }

    // Prefer client-supplied company_id, but fall back to the company_id mapped to
    // this authenticated user in the JWT (mirrors session/start.php's resolution order).
    $company_id = $input['company_id'] ?? $token_company_id;

    if (!$company_id) {
        txnRespond(422, 'company_id is required (not found in payload or token).');
    }

    // Acting on another outlet needs access to it (an Owner's own outlets); a Mitra / cashier stays in their company.
    $actor = (object)['role' => $role, 'username' => $username, 'company_id' => $token_company_id];
    if ($edit) {
        if ($company_id !== $edit['company_id']) {
            txnRespond(422, 'company_id does not match the transaction');
        }
        $input['transaction_date'] = $input['transaction_date'] ?? $edit['transaction_date'];
    }
    if ($company_id !== $token_company_id && !in_array($company_id, accessCompanyIds($conn, $actor), true)) {
        txnRespond(403, 'Kamu tidak punya akses ke outlet ini');
    }

    // Idempotency for offline sync (§2.1): the device sends one UUID per sale. If that sale is already saved,
    // return it again (200) instead of recording it twice.
    $client_transaction_id = null;
    // Online clients (dashboard, abang app) that do not send client_transaction_id in the body can send the same UUID as the
    // X-Idempotency-Key header: a double click or a retry after a timeout then returns the first sale instead of making a second (A2-012).
    if (!$edit && !isset($input['client_transaction_id']) && !empty($_SERVER['HTTP_X_IDEMPOTENCY_KEY'])) {
        $input['client_transaction_id'] = (string)$_SERVER['HTTP_X_IDEMPOTENCY_KEY'];
    }
    if (!$edit && isset($input['client_transaction_id']) && is_string($input['client_transaction_id']) && trim($input['client_transaction_id']) !== '') {
        $client_transaction_id = strtolower(trim((string)$input['client_transaction_id']));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $client_transaction_id)) {
            txnRespond(422, 'client_transaction_id harus berformat UUID');
        }
        $stmtDup = $conn->prepare("SELECT transaction_id, transaction_date, total_amount, queue_number, stock_overrun FROM {$schema}.transaction WHERE company_id = ? AND client_transaction_id = ? LIMIT 1");
        $stmtDup->bind_param('ss', $company_id, $client_transaction_id);
        $stmtDup->execute();
        $dup = $stmtDup->get_result()->fetch_assoc();
        $stmtDup->close();
        if ($dup) {
            txnRespond(200, 'Transaction already saved', [
                'transaction_id' => $dup['transaction_id'],
                'company_id' => $company_id,
                'transaction_date' => $dup['transaction_date'],
                'total_amount' => moneyInt($dup['total_amount']),
                'queue_number' => $dup['queue_number'] !== null ? (int)$dup['queue_number'] : null,
                'client_transaction_id' => $client_transaction_id,
                'stock_overrun' => (bool)$dup['stock_overrun'],
                'duplicate' => true,
            ]);
        }
    }

    // Abang day bundle: recorded by an Owner / Mitra on behalf of an abang, with a manual discount and no promo.
    $source = ($input['source'] ?? 'outlet') === 'bundle' ? 'bundle' : 'outlet';
    $created_for = null;
    $manual_discount = 0;
    if ($source === 'bundle') {
        if (!accessIsManager($actor)) {
            txnRespond(403, 'Hanya Owner atau Mitra yang bisa mencatat bundle abang');
        }
        $created_for = trim((string)($input['created_for'] ?? ''));
        if ($created_for === '') {
            txnRespond(422, 'created_for (username abang) wajib diisi untuk bundle');
        }
        $stmtAb = $conn->prepare("SELECT 1 FROM {$coreSchema}.app_user WHERE username = ? AND company_id = ? AND app_role_id = ? LIMIT 1");
        $abangRole = ACCESS_ROLE_ABANG;
        $stmtAb->bind_param('sss', $created_for, $company_id, $abangRole);
        $stmtAb->execute();
        if (!$stmtAb->get_result()->fetch_row()) {
            txnRespond(422, 'created_for bukan abang di outlet ini');
        }
        $stmtAb->close();
        $input['apply_promo'] = false;
        unset($input['voucher_code']);
        $manual_discount = max(0, (int)($input['discount_amount'] ?? 0));
    }
    $notes = isset($input['notes']) && trim((string)$input['notes']) !== '' ? mb_substr(trim((string)$input['notes']), 0, 500) : null;
    $time_ok = fn($t) => $t === null || $t === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$t);
    $sell_start = $input['sell_start'] ?? null;
    $sell_end = $input['sell_end'] ?? null;
    if (!$time_ok($sell_start) || !$time_ok($sell_end)) {
        txnRespond(422, 'sell_start / sell_end harus berformat HH:MM');
    }
    $sell_start = $sell_start === '' ? null : $sell_start;
    $sell_end = $sell_end === '' ? null : $sell_end;
    $extra_columns = $source === 'bundle' || $notes !== null || $sell_start !== null || $sell_end !== null || $edit !== null;

    // Jakarta explicitly: the promo day check is judged on this date, and PHP's default timezone isn't guaranteed to be Asia/Jakarta.
    // occurred_at (§2.2): the time the sale happened on the device, sent by the offline queue. It becomes the sale date.
    $occurred_at = null;
    if (isset($input['occurred_at']) && trim((string)$input['occurred_at']) !== '') {
        try {
            $jakarta = new DateTimeZone('Asia/Jakarta');
            $occurred = (new DateTimeImmutable(trim((string)$input['occurred_at']), $jakarta))->setTimezone($jakarta);
        } catch (Exception $e) {
            txnRespond(422, 'occurred_at harus berformat ISO 8601');
        }
        $nowTs = (new DateTimeImmutable('now', $jakarta))->getTimestamp();
        if ($occurred->getTimestamp() > $nowTs + OFFLINE_SYNC_FUTURE_TOLERANCE_SECONDS) {
            txnRespond(422, 'occurred_at ada di masa depan');
        }
        if ($occurred->getTimestamp() < $nowTs - OFFLINE_SYNC_MAX_AGE_HOURS * 3600) {
            txnRespond(422, 'occurred_at terlalu lama (maksimal ' . OFFLINE_SYNC_MAX_AGE_HOURS . ' jam)');
        }
        $occurred_at = $occurred->format('Y-m-d H:i:s');
        // The promo and voucher checks below read the sale date from $input, so they must see the device time too.
        $input['transaction_date'] = $occurred_at;
    }

    [$latitude, $longitude] = txnParseGps($input['latitude'] ?? null, $input['longitude'] ?? null);

    $transaction_date = txnResolveSaleDate($input, $occurred_at, $actor, $edit);
    // Promo and voucher below judge the sale date from $input, so they must see this validated date.
    $input['transaction_date'] = $transaction_date;

    // D2-033: an Owner/Mitra sale dated before today (or an edit that moves the sale to an earlier day) needs a reason.
    // It is written to the audit log after the commit (see below).
    $backdate_reason = null;
    $saleDay = substr((string)$transaction_date, 0, 10);
    if ($occurred_at === null && accessIsManager($actor) && $saleDay < substr(getCurrentDateTimeJakarta(), 0, 10)
        && (!$edit || $saleDay !== substr((string)$edit['transaction_date'], 0, 10))) {
        $backdate_reason = transactionRequireReason($input['reason'] ?? null);
    }

    // Items structure: [{ menu_id, quantity, unit_price }] or [{ package_id, quantity, unit_price }]
    $items = $input['items'];
    $sale_channel_for_check = sellableChannel($role, $input['channel'] ?? null);
    $trust_client_price = $source === 'bundle' || $edit !== null;

    [$total_amount, $prepared_items, $promo_lines, $total_items] = txnPriceCart(
        $conn, $schema, $items, $occurred_at !== null, $trust_client_price, $sale_channel_for_check);

    $disc = txnApplyDiscounts($conn, $schema, $input, (string)$company_id, $role, $username, $occurred_at !== null,
        $promo_lines, $prepared_items, $total_amount, $manual_discount);
    [$prepared_items, $total_amount, $gross_amount, $discount_amount] = [$disc['prepared_items'], $disc['total_amount'], $disc['gross_amount'], $disc['discount_amount']];
    [$apply_promo, $promo_applied, $promo_discount] = [$disc['apply_promo'], $disc['promo_applied'], $disc['promo_discount']];
    [$voucher_applied, $voucher_code, $voucher_discount, $sale_channel] = [$disc['voucher_applied'], $disc['voucher_code'], $disc['voucher_discount'], $disc['sale_channel']];

    // Sanity: discounts can never make a saved line negative (A2-008).
    foreach ($prepared_items as $pi) {
        if ($pi['subtotal'] < 0) {
            error_log('createTransaction: negative line subtotal for menu ' . $pi['menu_id'] . ' (cart_index ' . $pi['cart_index'] . ')');
            txnRespond(500, 'Perhitungan transaksi tidak konsisten. Coba lagi atau hubungi admin.');
        }
    }

    // --- Payment breakdown (cash / qris) ---
    // A sale that is free after discounts (a 100% voucher, a complimentary bundle) has a total of 0 and needs no payment rows (A2-016).
    // Any other sale must bring at least one payment, and every payment must be a positive whole amount.
    $payments = $input['payments'] ?? null;
    $isFreeSale = (int)$total_amount === 0;

    if ($payments !== null && !is_array($payments)) {
        txnRespond(422, 'Invalid payload. payments must be an array.');
    }
    if (!$payments) {
        if (!$isFreeSale) {
            txnRespond(422, 'Invalid payload. Require payments array with at least one item.');
        }
        $payments = [];
    }

    [$prepared_payments, $total_paid] = txnPreparePayments($payments);

    // Offline sync (§3b): the server's total is the truth. A sync whose device total differs is saved and the
    // difference is kept in sync_diff_amount (promo or voucher changed since the snapshot). Online sales still must match.
    $sync_diff_amount = null;
    if ($occurred_at !== null && $total_paid !== (int)$total_amount) {
        $sync_diff_amount = $total_paid - (int)$total_amount;
    }

    // pastikan total payment = total transaksi
    if ($total_paid !== (int)$total_amount && $occurred_at === null) {
        // With apply_promo, tell the POS what the server expects so it can refresh its numbers.
        txnRespond(422, "Total payment (sum of all payment_method entries) must equal total_amount. total_paid=$total_paid, total_amount=$total_amount",
            ($apply_promo || $voucher_applied) ? ['gross_amount' => $gross_amount, 'discount_amount' => $discount_amount, 'total_amount' => $total_amount, 'promo' => $promo_applied, 'voucher' => $voucher_applied] : []);
    }

    // Decides both the queue number below and the per-transaction notification after commit.
    $creatorRoleName = promoResolveRoleName($conn, $role);
    // Sales made in the native app (client_platform = 'native', also set on offline-synced sales) are not sent to
    // WhatsApp one by one: one WA per sale, and a sync batch of up to 50 at once, gets the business number blocked.
    // They are summarised by the daily recap (notification/wa_recap_cron.php) instead. Web sales keep the per-sale message.
    $isNativeClient = ($input['client_platform'] ?? null) === 'native';

    // Stamp (A2-031): the native app sends the member_id of the scanned card. An unknown member refuses an online sale (the cashier
    // sees it at once); an offline sale is already made, so it is saved without the stamp instead of being lost.
    $member_user_id = null;
    if (isset($input['member_user_id']) && $input['member_user_id'] !== '') {
        $member_user_id = stampResolveMember($conn, $coreSchema, $input['member_user_id'], (string)$company_id);
        if ($member_user_id === null && $occurred_at === null) {
            txnRespond(422, 'Member tidak ditemukan di outlet ini', ['reason' => 'member_not_found']);
        }
    }

    // Start transaction
    $conn->begin_transaction();

    try {
        ['member_user_id' => $member_user_id, 'queue_number' => $queue_number, 'response_items' => $response_items, 'stamp_given' => $stamp_given,
         'stock_overrun' => $stock_overrun, 'total_cups' => $total_cups, 'transaction_id' => $transaction_id]
            = txnPersistSale($conn, $schema, compact('apply_promo', 'client_transaction_id', 'company_id', 'created_for', 'creatorRoleName', 'discount_amount', 'extra_columns', 'latitude', 'longitude', 'member_user_id', 'notes', 'occurred_at', 'prepared_items', 'prepared_payments', 'promo_applied', 'promo_discount', 'sale_channel', 'sell_end', 'sell_start', 'source', 'sync_diff_amount', 'total_amount', 'total_items', 'transaction_date', 'username', 'voucher_applied', 'voucher_code', 'voucher_discount'), $edit);

        // Commit
        $conn->commit();

        // A sale added to or changed on a finished day reopens that day's setoran.
        setoranReopen($conn, $schema, (string)$company_id, (string)$transaction_date);
        if ($edit) {
            setoranReopen($conn, $schema, (string)$company_id, (string)$edit['transaction_date']);
        }
        if ($backdate_reason !== null) {
            auditLog($conn, $actor, $edit ? 'transaction.backdate_edit' : 'transaction.backdate', 'transaction', (string)$transaction_id,
                null, ['transaction_date' => $transaction_date, 'total_amount' => (int)$total_amount], $backdate_reason);
        }

        // Outlet-created transactions are recapped once a day (18:00 WIB) instead of
        // notifying on every transaction — see notification/outlet_daily_recap.php.
        // ($creatorRoleName is resolved before the DB transaction.)

        txnNotifySale($conn, (string)$company_id, $username, $total_amount, $total_cups, $creatorRoleName, $isNativeClient);

        $response = [
            'transaction_id' => $transaction_id,
            'company_id' => $company_id,
            'transaction_date' => $transaction_date,
            'total_amount' => (int)$total_amount,
            'queue_number' => $queue_number,
            'items' => $response_items,
        ];
        // Only for apply_promo requests, so the response for existing clients is unchanged.
        if ($apply_promo) {
            $response['gross_amount'] = $gross_amount;
            $response['discount_amount'] = $discount_amount;
            $response['promo'] = $promo_applied;
        }
        if ($voucher_applied) {
            $response['gross_amount'] = $gross_amount;
            $response['discount_amount'] = $discount_amount;
            $response['voucher'] = $voucher_applied;
        }
        if ($member_user_id !== null) {
            $response['member_user_id'] = $member_user_id;
            $response['stamp_given'] = $stamp_given;
        }
        $response['source'] = $source;
        if ($client_transaction_id !== null) {
            $response['client_transaction_id'] = $client_transaction_id;
        }
        if ($sync_diff_amount !== null) {
            $response['sync_diff_amount'] = $sync_diff_amount;
        }
        if ($occurred_at !== null) {
            $response['stock_overrun'] = $stock_overrun;
        }
        txnRespond($edit ? 200 : 201, $edit ? 'Transaction updated' : 'Transaction created', $response);
    } catch (VoucherRaceException $e) {
        $conn->rollback();
        txnRespond(409, VOUCHER_REASON_MESSAGES[$e->getMessage()] ?? 'Voucher tidak bisa dipakai', ['reason' => $e->getMessage()]);
    } catch (TransactionReply $reply) {
        $conn->rollback();
        throw $reply;
    } catch (Throwable $e) {
        // Throwable, not Exception: a TypeError / DivisionByZeroError after begin_transaction() must not leave the transaction open
        // on the shared connection (A2-017).
        $conn->rollback();
        // Two requests with the same client_transaction_id raced and this one lost on the unique key: it is a retry, so answer
        // "already saved" with the winner's data instead of a 500 (A2-011).
        if ($client_transaction_id !== null && $e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062 && str_contains($e->getMessage(), 'uq_transaction_client_id')) {
            $stmtDup = $conn->prepare("SELECT transaction_id, transaction_date, total_amount, queue_number, stock_overrun FROM {$schema}.transaction WHERE company_id = ? AND client_transaction_id = ? LIMIT 1");
            $stmtDup->bind_param('ss', $company_id, $client_transaction_id);
            $stmtDup->execute();
            $dup = $stmtDup->get_result()->fetch_assoc();
            $stmtDup->close();
            if ($dup) {
                txnRespond(200, 'Transaction already saved', [
                    'transaction_id' => $dup['transaction_id'],
                    'company_id' => $company_id,
                    'transaction_date' => $dup['transaction_date'],
                    'total_amount' => moneyInt($dup['total_amount']),
                    'queue_number' => $dup['queue_number'] !== null ? (int)$dup['queue_number'] : null,
                    'client_transaction_id' => $client_transaction_id,
                    'stock_overrun' => (bool)$dup['stock_overrun'],
                    'duplicate' => true,
                ]);
            }
        }
        if ($e instanceof ApiException) { throw $e; }
        logApiError($conn, [
            'error_level'   => 'error',
            'http_status'   => 500,
            'endpoint'      => '/transaction/index.php',
            'method'        => 'POST',
            'error_message' =>  $e->getMessage(),
            'user_identifier' => $username ?? null,
            'company_id'      => $company_id ?? null,
            'exception'       => $e,
         ]);
        txnRespond(500, 'Failed to create transaction');
    }
}

