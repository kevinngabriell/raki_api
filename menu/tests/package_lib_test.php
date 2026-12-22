<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// menu/package_lib.php. Run: php menu/tests/package_lib_test.php
require_once __DIR__ . '/../package_lib.php';

// Stand-in for general.php: a refusal becomes an exception the test can read.
function jsonResponse($code, $message, $data = []): never { throw new RuntimeException("$code $message"); }
function refused(Closure $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } }

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

check('menu_ids: null stays null', packageMenuIds(null), null);
check('menu_ids: JSON string', packageMenuIds('["a","b"]'), ['a', 'b']);
check('menu_ids: comma list', packageMenuIds('a, b,,'), ['a', 'b']);

$items = packageParseItems([['type' => 'fixed', 'menu_id' => 'm1', 'qty' => 2], ['type' => 'slot', 'name' => ' Pilih ', 'options' => ['m2', 'm3', 'm2'], 'extras' => ['m2' => '3000', 'm3' => 0]]]);
check('fixed item', $items[0], ['type' => 'fixed', 'menu_id' => 'm1', 'qty' => 2]);
check('slot: trimmed, unique options, pick 1, zero extra dropped', [$items[1]['name'], $items[1]['options'], $items[1]['pick'], (array)$items[1]['extras']], ['Pilih', ['m2', 'm3'], 1, ['m2' => 3000]]);
check('fixed menus repeated by qty', packageFixedMenuIds($items), ['m1', 'm1']);
check('no items', packageParseItems(''), null);
foreach ([
    'empty list' => [], 'bad type' => [['type' => 'x']], 'qty 0' => [['type' => 'fixed', 'menu_id' => 'm', 'qty' => 0]], 'qty 100' => [['type' => 'fixed', 'menu_id' => 'm', 'qty' => 100]],
    'slot without name' => [['type' => 'slot', 'options' => ['m']]], 'pick above options' => [['type' => 'slot', 'name' => 'n', 'options' => ['m'], 'pick' => 2]],
    'extra for a menu not offered' => [['type' => 'slot', 'name' => 'n', 'options' => ['m'], 'extras' => ['z' => 1]]],
] as $name => $bad) {
    check("items refused: $name", str_starts_with(refused(fn() => packageParseItems($bad)), '422 '), true);
}

[$set, $types, $vals] = packageExtraColumns(['sell_abang' => '0', 'available_from' => '', 'available_time_to' => '23:00', 'available_days' => [1, 1, 2]], null);
check('columns set', $set, ['sell_abang = ?', 'available_from = ?', 'available_time_to = ?', 'available_days = ?']);
check('columns values', [$types, $vals], ['isss', [0, null, '23:00', '[1,2]']]);
check('nothing sent, nothing set', packageExtraColumns([], null), [[], '', []]);
foreach ([['is_active' => 2], ['available_from' => '2026-13-01'], ['available_time_from' => '24:00'], ['available_days' => [7]]] as $bad) {
    check('column refused: ' . json_encode($bad), str_starts_with(refused(fn() => packageExtraColumns($bad, null)), '422 '), true);
}

$row = packageDecorate(['items' => '[{"type":"fixed","menu_id":"m1","qty":1}]', 'available_days' => null, 'is_active' => '1']);
check('decorate', [$row['items'][0]['menu_id'], $row['available_days'], $row['is_active']], ['m1', [], 1]);

// The till.
$now = new DateTimeImmutable('2026-12-21 10:00', new DateTimeZone('Asia/Jakarta')); // a Monday
$base = ['menus' => [['menu_id' => 'm1']], 'items' => null, 'available_days' => []];
$choice = ['menus' => [], 'available_days' => [], 'items' => [['type' => 'slot', 'name' => 's', 'pick' => 2, 'options' => ['m1', 'off']]]];
check('referenced menus', packageReferencedMenuIds([$base, $choice]), ['m1', 'off']);
check('plain package on sale', count(packageApplyTillRules([$base], ['m1' => true], $now)), 1);
check('plain package with a menu off', packageApplyTillRules([$base], ['m1' => false], $now), []);
check('outside the hours', packageApplyTillRules([$base + ['available_time_from' => '11:00']], ['m1' => true], $now), []);
$sold = packageApplyTillRules([$choice], ['m1' => true, 'off' => false], $now);
check('switched-off choice hidden, pick lowered', [$sold[0]['items'][0]['options'], $sold[0]['items'][0]['pick']], [['m1'], 1]);
check('no choice left', packageApplyTillRules([$choice], [], $now), []);
check('menu rules alone ignore the hours (offline snapshot)', count(packageApplyMenuRules([$base + ['available_time_from' => '11:00']], ['m1' => true])), 1);
check('menu rules alone still drop a switched-off menu', packageApplyMenuRules([$base], ['m1' => false]), []);

echo $failures ? "$failures of $checks checks FAILED\n" : "OK: $checks checks passed\n";
exit($failures ? 1 : 0);
