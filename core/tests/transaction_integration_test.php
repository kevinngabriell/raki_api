<?php
// Integration test of createTransaction() against the DEV database (raki_dev / movira_core_dev). Run: php core/tests/transaction_integration_test.php
//
// Safety:
//  - refuses to run unless the schemas are raki_dev / movira_core_dev (the .env of a dev box may point at the production names);
//  - WhatsApp and SMTP are blanked before config loads, the sales use the Outlet role and client_platform=native (no notification path);
//  - all data is made with an `ittest` prefix on a made-up company and deleted at the end (and before, for a crashed earlier run).

chdir(__DIR__ . '/../..');
foreach (['DB_SCHEMA' => 'raki_dev', 'MOVIRA_CORE_SCHEMA' => 'movira_core_dev', 'APP_ENV' => 'development',
          'WAHA_BASE_URL' => '', 'WAHA_SESSION' => '', 'WAHA_API_KEY' => '', 'SMTP_HOST' => '', 'SMTP_USER' => '', 'SMTP_PASS' => ''] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
$GLOBALS['TXN_BATCH'] = true; // replies are thrown as TransactionReply so the test can read them

require 'transaction/create-transaction.php';

if (DB_SCHEMA !== 'raki_dev' || MOVIRA_CORE_SCHEMA !== 'movira_core_dev' || WAHA_BASE_URL !== '' || SMTP_HOST !== '') {
    fwrite(STDERR, "REFUSED: not running against raki_dev / movira_core_dev with notifications off.\n");
    exit(2);
}

set_exception_handler(function (Throwable $e) { fwrite(STDERR, 'ERROR: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n"); exit(1); });
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = DB::conn();
$schema = DB_SCHEMA;
$run = bin2hex(random_bytes(3));
$company = "ittest-co-$run";
$user = "ittest-user";
$ids = ['menu' => ["ittest-m1-$run", "ittest-m2-$run"], 'package' => "ittest-p1-$run", 'voucher' => ["ittest-v10-$run", "ittest-vfree-$run"], 'promo' => "ittest-promo-$run"];
$codes = ['IT10' . strtoupper($run), 'ITFREE' . strtoupper($run)];
$txns = [];

function cleanup(mysqli $conn, string $schema, string $company, array $ids): void {
    $in = fn(array $a) => "'" . implode("','", array_map([$conn, 'real_escape_string'], $a)) . "'";
    $tx = $conn->query("SELECT transaction_id FROM {$schema}.transaction WHERE company_id = '" . $conn->real_escape_string($company) . "'");
    $tids = array_column($tx->fetch_all(MYSQLI_ASSOC), 'transaction_id');
    if ($tids) {
        $t = $in($tids);
        foreach (['voucher_usage', 'transaction_promo', 'transaction_payment', 'transaction_detail', 'transaction_audit'] as $tbl) {
            try { $conn->query("DELETE FROM {$schema}.$tbl WHERE transaction_id IN ($t)"); } catch (Throwable $e) {}
        }
        $conn->query("DELETE FROM {$schema}.transaction WHERE transaction_id IN ($t)");
    }
    $conn->query("DELETE FROM {$schema}.voucher_usage WHERE voucher_id IN (" . $in($ids['voucher']) . ")");
    $conn->query("DELETE FROM {$schema}.voucher WHERE voucher_id IN (" . $in($ids['voucher']) . ")");
    if (!empty($ids['promo'])) {
        $conn->query("DELETE FROM {$schema}.promo_company WHERE promo_id = " . $in([$ids['promo']]));
        $conn->query("DELETE FROM {$schema}.promo WHERE promo_id = " . $in([$ids['promo']]));
    }
    $conn->query("DELETE FROM {$schema}.package_menu WHERE package_id = " . $in([$ids['package']]));
    $conn->query("DELETE FROM {$schema}.package WHERE package_id = " . $in([$ids['package']]));
    $conn->query("DELETE FROM {$schema}.menu WHERE menu_id IN (" . $in($ids['menu']) . ")");
    $conn->query("DELETE FROM {$schema}.pos_queue_counter WHERE company_id = " . $in([$company]));
    $conn->query("DELETE FROM {$schema}.setoran_day WHERE company_id = " . $in([$company]));
}
// Also clear leftovers of an earlier crashed run (any ittest-co-* company).
foreach ($conn->query("SELECT DISTINCT company_id FROM {$schema}.transaction WHERE company_id LIKE 'ittest-co-%'")->fetch_all(MYSQLI_ASSOC) as $r) {
    cleanup($conn, $schema, $r['company_id'], ['menu' => [''], 'package' => '', 'voucher' => [''], 'promo' => '']);
}
register_shutdown_function(function () use ($conn, $schema, $company, $ids) {
    try { cleanup($conn, $schema, $company, $ids); } catch (Throwable $e) { fwrite(STDERR, 'cleanup failed: ' . $e->getMessage() . "\n"); }
});

$fail = 0;
function check(string $name, bool $ok, string $extra = ''): void {
    global $fail;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : "  $extra") . "\n";
    if (!$ok) { $fail++; }
}
/** Runs createTransaction and returns [status, data]. */
function sale(array $input, ?string $role = ACCESS_ROLE_OUTLET, ?array $edit = null): array {
    global $conn, $schema, $user, $company;
    $input += ['client_platform' => 'native'];
    try {
        createTransaction($conn, $schema, $input, $user, $role, $company, $edit);
    } catch (TransactionReply $r) {
        if ($r->status === 500) { // show what the final catch hid behind "Failed to create transaction"
            $p = (new ReflectionClass('RequestLogger'))->getProperty('exceptionData');
            $p->setAccessible(true);
            fwrite(STDERR, '  (500 cause: ' . json_encode($p->getValue()['message'] ?? null) . ' @ ' . ($p->getValue()['file'] ?? '') . ':' . ($p->getValue()['line'] ?? '') . ")\n");
        }
        return [$r->status, $r->data, $r->getMessage()];
    }
    return [0, [], 'no reply'];
}
function rows(string $sql, ...$p): array {
    global $conn;
    $st = $conn->prepare($sql);
    if ($p) { $st->bind_param(str_repeat('s', count($p)), ...$p); }
    $st->execute();
    $r = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $r;
}

// ---- fixtures ----
$ins = $conn->prepare("INSERT INTO {$schema}.menu (menu_id, menu_name, price, is_active, is_archived, sell_outlet, sell_abang, created_at) VALUES (?, ?, ?, 1, 0, 1, 1, NOW())");
foreach ([[$ids['menu'][0], 'ittest kopi', 10000], [$ids['menu'][1], 'ittest teh', 15000]] as [$id, $name, $price]) {
    $ins->bind_param('ssi', $id, $name, $price);
    $ins->execute();
}
$conn->query("INSERT INTO {$schema}.package (package_id, package_name, package_price, is_active, is_archived, sell_outlet, sell_abang, created_at) VALUES ('{$ids['package']}', 'ittest paket', 20000, 1, 0, 1, 1, NOW())");
foreach ($ids['menu'] as $i => $m) {
    $conn->query("INSERT INTO {$schema}.package_menu (package_menu_id, package_id, menu_id, created_at) VALUES ('ittest-pm$i-$run', '{$ids['package']}', '$m', NOW())");
}
$conn->query("INSERT INTO {$schema}.voucher (voucher_id, voucher_code, voucher_name, discount_type, discount_value, usage_type, start_date, end_date, is_active, is_archived, created_by, created_at)
    VALUES ('{$ids['voucher'][0]}', '{$codes[0]}', 'ittest 10%', 'percentage', 10, 'multi_use', CURDATE() - INTERVAL 1 DAY, CURDATE() + INTERVAL 30 DAY, 1, 0, 'ittest', NOW()),
           ('{$ids['voucher'][1]}', '{$codes[1]}', 'ittest gratis', 'percentage', 100, 'multi_use', CURDATE() - INTERVAL 1 DAY, CURDATE() + INTERVAL 30 DAY, 1, 0, 'ittest', NOW())");

// promo.company_id is a foreign key to app_company, so the promo is owned by any existing company and aimed at the test company through promo_company.
$ownerCompany = $conn->query("SELECT company_id FROM " . MOVIRA_CORE_SCHEMA . ".app_company LIMIT 1")->fetch_assoc()['company_id'];
$conn->query("INSERT INTO {$schema}.promo (promo_id, company_id, promo_name, promo_type, buy_quantity, discount_amount, is_active, is_archived, created_by, created_at)
    VALUES ('{$ids['promo']}', '$ownerCompany', 'ittest beli 2 potong 3000', 'buy_n_nominal_off', 2, 3000, 1, 0, 'ittest', NOW())");
$conn->query("INSERT INTO {$schema}.promo_company (promo_id, company_id) VALUES ('{$ids['promo']}', '$company')");

[$m1, $m2] = $ids['menu'];
$twoItems = [['menu_id' => $m1, 'quantity' => 2, 'unit_price' => 10000], ['menu_id' => $m2, 'quantity' => 1, 'unit_price' => 15000]]; // 35000

// ---- 1. basic sale ----
$cid = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffff));
[$st, $d] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'client_transaction_id' => $cid, 'company_id' => $company]);
check('sale saved (201)', $st === 201 && !empty($d['transaction_id']), "status=$st");
$t1 = $d['transaction_id'] ?? '';
$h = rows("SELECT total_amount, total_item, queue_number, status, company_id FROM {$schema}.transaction WHERE transaction_id = ?", $t1)[0] ?? [];
check('header total/items/company', ($h['total_amount'] ?? 0) == 35000 && ($h['total_item'] ?? 0) == 3 && ($h['company_id'] ?? '') === $company, json_encode($h));
check('queue number issued for Outlet', ($h['queue_number'] ?? null) == 1, json_encode($h));
check('2 detail rows, subtotals sum', array_sum(array_column(rows("SELECT subtotal FROM {$schema}.transaction_detail WHERE transaction_id = ?", $t1), 'subtotal')) == 35000);
check('1 payment row of 35000', array_column(rows("SELECT amount FROM {$schema}.transaction_payment WHERE transaction_id = ?", $t1), 'amount') == [35000]);

// ---- 2. idempotency ----
[$st, $d] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'client_transaction_id' => $cid, 'company_id' => $company]);
check('same client_transaction_id returns the first sale', $st === 200 && ($d['duplicate'] ?? false) === true && ($d['transaction_id'] ?? '') === $t1);
check('no second row saved', (int)rows("SELECT COUNT(*) n FROM {$schema}.transaction WHERE company_id = ?", $company)[0]['n'] === 1);

// ---- 3. rejections (nothing saved) ----
[$st, $d] = sale(['items' => [['menu_id' => $m1, 'quantity' => 1, 'unit_price' => 9999]], 'payments' => [['payment_method' => 'cash', 'amount' => 9999]], 'company_id' => $company]);
check('client price differs from server price -> 409 price_changed', $st === 409 && ($d['reason'] ?? '') === 'price_changed' && ($d['server_price'] ?? 0) === 10000, "status=$st " . json_encode($d));
[$st] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 34000]], 'company_id' => $company]);
check('payments not equal to total -> 422', $st === 422, "status=$st");
[$st] = sale(['items' => [], 'payments' => [], 'company_id' => $company]);
check('empty items -> 422', $st === 422);
[$st] = sale(['items' => [['menu_id' => 'ittest-nope', 'quantity' => 1, 'unit_price' => 1]], 'payments' => [['payment_method' => 'cash', 'amount' => 1]], 'company_id' => $company]);
check('unknown menu -> 422', $st === 422, "status=$st");
[$st] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'bitcoin', 'amount' => 35000]], 'company_id' => $company]);
check('unknown payment method -> 422', $st === 422);
[$st] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => 'someone-elses-company']);
check('other company without access -> 403', $st === 403, "status=$st");
check('rejected sales left nothing behind', (int)rows("SELECT COUNT(*) n FROM {$schema}.transaction WHERE company_id = ?", $company)[0]['n'] === 1);

// ---- 4. split payments + EDC reference ----
[$st, $d] = sale(['items' => [['menu_id' => $m2, 'quantity' => 1, 'unit_price' => 15000]], 'company_id' => $company,
    'payments' => [['payment_method' => 'cash', 'amount' => 5000], ['payment_method' => 'edc_flazz', 'amount' => 10000, 'reference_no' => 'APP123']]]);
check('split payment saved', $st === 201, "status=$st");
$p = rows("SELECT payment_method, amount, reference_no FROM {$schema}.transaction_payment WHERE transaction_id = ? ORDER BY amount", $d['transaction_id'] ?? '');
check('edc reference kept, cash has none', count($p) === 2 && $p[1]['reference_no'] === 'APP123' && $p[0]['reference_no'] === null, json_encode($p));

// ---- 5. package: price spread over component menus ----
[$st, $d] = sale(['items' => [['package_id' => $ids['package'], 'quantity' => 1, 'unit_price' => 20000]], 'payments' => [['payment_method' => 'qris', 'amount' => 20000]], 'company_id' => $company]);
check('package sale saved', $st === 201, "status=$st " . json_encode($d));
$det = rows("SELECT menu_id, subtotal FROM {$schema}.transaction_detail WHERE transaction_id = ?", $d['transaction_id'] ?? '');
check('package spread over 2 menus, sum = package price', count($det) === 2 && array_sum(array_column($det, 'subtotal')) == 20000, json_encode($det));

// ---- 6. voucher ----
[$st, $d] = sale(['items' => $twoItems, 'voucher_code' => $codes[0], 'payments' => [['payment_method' => 'cash', 'amount' => 31500]], 'company_id' => $company, 'channel' => 'outlet']);
check('10% voucher: pay 31500 for 35000', $st === 201, "status=$st " . json_encode($d) . ' ' . ($d['message'] ?? ''));
$tv = $d['transaction_id'] ?? '';
$h = rows("SELECT total_amount, discount_amount FROM {$schema}.transaction WHERE transaction_id = ?", $tv)[0] ?? [];
check('voucher: total 31500, discount 3500', ($h['total_amount'] ?? 0) == 31500 && ($h['discount_amount'] ?? 0) == 3500, json_encode($h));
check('voucher: usage recorded once', (int)rows("SELECT COUNT(*) n FROM {$schema}.voucher_usage WHERE transaction_id = ?", $tv)[0]['n'] === 1);
check('voucher: detail subtotals sum to net total', array_sum(array_column(rows("SELECT subtotal FROM {$schema}.transaction_detail WHERE transaction_id = ?", $tv), 'subtotal')) == 31500);
[$st, $d] = sale(['items' => $twoItems, 'voucher_code' => $codes[0], 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => $company, 'channel' => 'outlet']);
check('voucher: paying the undiscounted amount -> 422 with the expected totals', $st === 422 && ($d['total_amount'] ?? null) === 31500, "status=$st " . json_encode($d));
[$st, $d] = sale(['items' => $twoItems, 'voucher_code' => 'NOSUCHCODE', 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => $company, 'channel' => 'outlet']);
check('unknown voucher -> 422', $st === 422, "status=$st");
[$st, $d] = sale(['items' => $twoItems, 'voucher_code' => $codes[1], 'company_id' => $company, 'channel' => 'outlet']);
check('100% voucher: free sale with no payments', $st === 201, "status=$st " . json_encode($d) . ($d['message'] ?? ''));
$tf = $d['transaction_id'] ?? '';
check('free sale: total 0, no payment rows', (int)(rows("SELECT total_amount FROM {$schema}.transaction WHERE transaction_id = ?", $tf)[0]['total_amount'] ?? -1) === 0
    && (int)rows("SELECT COUNT(*) n FROM {$schema}.transaction_payment WHERE transaction_id = ?", $tf)[0]['n'] === 0);

// ---- 6b. promo (apply_promo) ----
[$st, $d] = sale(['items' => $twoItems, 'apply_promo' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 32000]], 'company_id' => $company, 'channel' => 'outlet']);
check('promo buy 2 get 3000 off: pay 32000 for 35000', $st === 201 && ($d['discount_amount'] ?? 0) === 3000 && ($d['gross_amount'] ?? 0) === 35000, "status=$st " . json_encode($d) . ($d['message'] ?? ''));
$tp = $d['transaction_id'] ?? '';
check('promo: stored net, promo row written', (int)(rows("SELECT total_amount FROM {$schema}.transaction WHERE transaction_id = ?", $tp)[0]['total_amount'] ?? 0) === 32000
    && array_sum(array_column(rows("SELECT subtotal FROM {$schema}.transaction_detail WHERE transaction_id = ?", $tp), 'subtotal')) == 32000
    && (int)(rows("SELECT discount_amount d FROM {$schema}.transaction_promo WHERE transaction_id = ?", $tp)[0]['d'] ?? 0) === 3000);
[$st, $d] = sale(['items' => $twoItems, 'apply_promo' => true, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => $company, 'channel' => 'outlet']);
check('promo: paying the undiscounted amount -> 422 with expected totals', $st === 422 && ($d['total_amount'] ?? null) === 32000 && ($d['discount_amount'] ?? null) === 3000, "status=$st " . json_encode($d));
[$st, $d] = sale(['items' => $twoItems, 'apply_promo' => true, 'voucher_code' => $codes[0], 'payments' => [['payment_method' => 'cash', 'amount' => 28800]], 'company_id' => $company, 'channel' => 'outlet']);
check('promo + 10% voucher stack on the cart after promo (35000 - 3000 - 3200)', $st === 201 && ($d['discount_amount'] ?? 0) === 6200, "status=$st " . json_encode($d) . ($d['message'] ?? ''));
[$st, $d] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => $company, 'channel' => 'outlet']);
check('online sale without apply_promo gets no promo', $st === 201 && ($d['discount_amount'] ?? 0) === 0, "status=$st " . json_encode($d));

// ---- 6c. notification path (Owner, web client): runs after commit, WhatsApp/SMTP are off, so it must stay silent and the sale saved ----
[$st, $d] = sale(['items' => $twoItems, 'payments' => [['payment_method' => 'cash', 'amount' => 35000]], 'company_id' => $company, 'client_platform' => 'web'], ACCESS_ROLE_OWNER);
check('Owner web sale saved (notify path runs, no queue number)', $st === 201 && array_key_exists('queue_number', $d) && $d['queue_number'] === null, "status=$st " . json_encode($d));

// ---- 7. offline sale: server price wins, difference recorded, no queue number ----
$cid2 = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffff));
$when = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->modify('-30 minutes')->format('c');
[$st, $d] = sale(['items' => [['menu_id' => $m1, 'quantity' => 1, 'unit_price' => 8000]], 'payments' => [['payment_method' => 'cash', 'amount' => 8000]],
    'client_transaction_id' => $cid2, 'occurred_at' => $when, 'company_id' => $company]);
check('offline sale saved despite a stale device price', $st === 201, "status=$st " . json_encode($d) . ($d['message'] ?? ''));
$h = rows("SELECT total_amount, sync_diff_amount, queue_number, synced_at FROM {$schema}.transaction WHERE transaction_id = ?", $d['transaction_id'] ?? '')[0] ?? [];
check('offline: server price 10000, diff -2000, no queue number, synced_at set',
    ($h['total_amount'] ?? 0) == 10000 && ($h['sync_diff_amount'] ?? null) == -2000 && $h['queue_number'] === null && !empty($h['synced_at']), json_encode($h));
[$st] = sale(['items' => [['menu_id' => $m1, 'quantity' => 1, 'unit_price' => 10000]], 'payments' => [['payment_method' => 'cash', 'amount' => 10000]],
    'occurred_at' => (new DateTimeImmutable('+2 days'))->format('c'), 'company_id' => $company]);
check('offline sale dated in the future -> 422', $st === 422, "status=$st");

// ---- 8. edit (PUT): same id, rebuilt rows ----
// The edit path reads transaction.member_user_id (migration 022). Without it an edit answers 500, so say so instead of failing blindly.
if (!rows("SHOW COLUMNS FROM {$schema}.transaction LIKE 'member_user_id'")) {
    echo "SKIP edit (PUT): migration 022 (transaction.member_user_id) is not applied on {$schema}; an edit would answer 500 until it is\n";
} else {
    $edit = rows("SELECT * FROM {$schema}.transaction WHERE transaction_id = ?", $t1)[0];
    [$st, $d] = sale(['items' => [['menu_id' => $m1, 'quantity' => 1, 'unit_price' => 10000]], 'payments' => [['payment_method' => 'cash', 'amount' => 10000]], 'company_id' => $company], ACCESS_ROLE_OWNER, $edit);
    check('edit saved under the same id', $st === 200 && ($d['transaction_id'] ?? '') === $t1, "status=$st " . json_encode($d) . ($d['message'] ?? ''));
    check('edit replaced detail/payment rows (no leftovers)',
        (int)rows("SELECT COUNT(*) n FROM {$schema}.transaction_detail WHERE transaction_id = ?", $t1)[0]['n'] === 1
        && array_column(rows("SELECT amount FROM {$schema}.transaction_payment WHERE transaction_id = ?", $t1), 'amount') == [10000]
        && (int)rows("SELECT total_amount FROM {$schema}.transaction WHERE transaction_id = ?", $t1)[0]['total_amount'] === 10000);
}

echo $fail ? "\nFAILED: $fail check(s)\n" : "\nALL OK\n";
exit($fail ? 1 : 0);
