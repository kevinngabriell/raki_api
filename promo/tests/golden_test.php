<?php
// Parity with the offline promo engine of the POS (raki-dashboard src/lib/promo/local-engine.ts, D1-014).
// golden/promo-golden.json holds carts with the result of THIS engine; the dashboard keeps an identical copy and runs
// its TypeScript port against it.
//   php promo/tests/golden_test.php          check this engine against the file
//   php promo/tests/golden_test.php --write  after an intended rule change: rewrite the file (and the dashboard's copy)
// CLI only: this directory is served by the PHP built-in server in production.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../engine.php';

const GOLDEN = __DIR__ . '/golden/promo-golden.json';
const DASHBOARD_COPY = __DIR__ . '/../../../raki-dashboard/src/lib/promo/__tests__/promo-golden.json';
const TODAY = '2026-09-21'; // a Monday
const MANAGERS = ['Owner', 'Mitra/Franchise'];

/** One case through the engine, the way POST /promo/check.php would. */
function goldenEvaluate(array $in): array {
    $parsed = promoParseCartLines($in['items']);
    $menuInfo = [];
    foreach ($in['menus'] as $m) $menuInfo[$m['menu_id']] = ['category_id' => $m['category_id']];
    $result = promoEvaluate($in['promos'], $parsed['lines'], $menuInfo, [
        'today' => $in['today'],
        'sale_date' => promoSaleDate($in['transactionDate'] ?? null, $in['today']),
        'role_name' => $in['roleName'],
        'channel' => $in['channel'],
        'allow_past' => in_array($in['roleName'], MANAGERS, true),
    ]);
    return json_decode(json_encode($result), true);
}

function pick(array $from) { return $from[mt_rand(0, count($from) - 1)]; }
function chance(int $percent): bool { return mt_rand(1, 100) <= $percent; }
function some(array $from, int $percent): array { return array_values(array_filter($from, fn() => chance($percent))); }

function goldenMenus(): array {
    return [
        ['menu_id' => 'coffee1', 'category_id' => 'catCoffee'], ['menu_id' => 'coffee2', 'category_id' => 'catCoffee'],
        ['menu_id' => 'non1', 'category_id' => 'catNon'], ['menu_id' => 'non2', 'category_id' => 'catNon'],
        ['menu_id' => 'topping', 'category_id' => 'catTop'], ['menu_id' => 'nocat', 'category_id' => null],
    ];
}

function goldenPromo(int $i): array {
    $type = pick(PROMO_TYPES);
    $amount = $type === PROMO_TYPE_PERCENT_OFF ? pick([1, 7, 10, 33, 50, 100, 150]) : pick([500, 1000, 3000, 7777, 20000, 100000]);
    return [
        'promo_id' => "promo$i", 'promo_name' => "Promo $i", 'promo_type' => chance(5) ? null : $type,
        'buy_quantity' => mt_rand(1, 4), 'discount_amount' => $amount,
        'max_applications' => chance(30) ? mt_rand(1, 3) : null,
        'min_item_price' => chance(15) ? pick([5000, 12000]) : null,
        'max_item_price' => chance(15) ? pick([12000, 20000]) : null,
        'min_eligible_subtotal' => chance(20) ? pick([10000, 30000, 1000000]) : null,
        'start_date' => chance(15) ? pick(['2026-09-01', TODAY, '2026-09-22']) : null,
        'end_date' => chance(15) ? pick(['2026-09-20', TODAY, '2026-12-31']) : null,
        'channels' => chance(20) ? [pick(['outlet', 'abang'])] : [],
        'conditions' => [
            'day_of_week' => chance(30) ? some([1, 2, 3, 4, 5, 6, 7], 40) : [],
            'category' => chance(40) ? some(['catCoffee', 'catNon', 'catTop'], 40) : [],
            'menu' => chance(20) ? some(['coffee1', 'non1', 'nocat'], 40) : [],
            'exclude_menu' => chance(20) ? some(['coffee2', 'non2', 'topping'], 40) : [],
            'outlet_type' => chance(20) ? [pick(['Outlet', 'outlet', 'Abang'])] : [],
        ],
    ];
}

function goldenRandomCase(int $n): array {
    $promos = [];
    for ($i = 0, $count = chance(5) ? 0 : mt_rand(1, 3); $i < $count; $i++) $promos[] = goldenPromo($i + 1);
    $items = [];
    for ($i = 0, $count = mt_rand(1, 5); $i < $count; $i++) {
        $item = chance(10) ? ['package_id' => 'pkg1'] : ['menu_id' => chance(5) ? 'gone' : pick(goldenMenus())['menu_id']];
        $items[] = $item + ['quantity' => mt_rand(1, 6), 'unit_price' => chance(5) ? 0 : pick([1, 3333, 9999, 12000, 15000, 18000, 23457])];
    }
    $in = [
        'today' => TODAY,
        'roleName' => pick([null, 'Outlet', 'Outlet', 'Abang', 'Abang', 'Owner', 'Mitra/Franchise']),
        'channel' => pick([null, 'outlet', 'abang']),
        'promos' => $promos, 'menus' => goldenMenus(), 'items' => $items,
    ];
    if (chance(30)) {
        $in['transactionDate'] = pick([TODAY . ' 00:00:00', '2026-09-20 00:00:00', '2026-09-14', '2026-09-28', '2026-02-30', '2026-13-01', 'kemarin', '']);
    }
    return ['name' => "random $n", 'input' => $in];
}

if (in_array('--write', $argv, true)) {
    mt_srand(20261221);
    $cases = [];
    for ($n = 1; $n <= 500; $n++) {
        $case = goldenRandomCase($n);
        $cases[] = json_encode($case + ['expected' => goldenEvaluate($case['input'])], JSON_UNESCAPED_SLASHES);
    }
    $json = "[\n" . implode(",\n", $cases) . "\n]\n";
    file_put_contents(GOLDEN, $json);
    echo "wrote " . count($cases) . " cases to " . GOLDEN . "\n";
    if (is_dir(dirname(DASHBOARD_COPY))) {
        file_put_contents(DASHBOARD_COPY, $json);
        echo "copied to the dashboard\n";
    } else {
        echo "dashboard not found next to raki_api: copy the file to src/lib/promo/__tests__/ yourself\n";
    }
    exit(0);
}

$cases = json_decode((string)file_get_contents(GOLDEN), true);
$failures = 0;
foreach ($cases ?: [] as $case) {
    if (goldenEvaluate($case['input']) !== $case['expected']) {
        $failures++;
        if ($failures <= 5) echo "FAIL: {$case['name']}\n";
    }
}
if (is_file(DASHBOARD_COPY) && file_get_contents(DASHBOARD_COPY) !== file_get_contents(GOLDEN)) {
    $failures++;
    echo "FAIL: the dashboard's copy of the golden file differs\n";
}
if (!$cases || $failures) {
    echo "$failures failure(s). If the rule change is intended: php promo/tests/golden_test.php --write, then update local-engine.ts.\n";
    exit(1);
}
echo "OK: " . count($cases) . " golden promo cases\n";
