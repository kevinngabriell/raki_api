<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// core/Stamp.php (A2-031) against a recording fake connection: no database needed. It checks which statements run, in which order,
// with which bound values, and how the result flags are derived. The SQL itself (NOT EXISTS idempotency) needs a database run on raki_dev.
// Run: php core/tests/stamp_test.php
require_once __DIR__ . '/../Stamp.php';

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

class FakeStmt {
    public int $affected_rows;
    public function __construct(private FakeConn $conn, public string $sql, private array $script) { $this->affected_rows = $script['affected'] ?? 0; }
    public function bind_param(string $types, &...$vars): bool { $this->conn->log[] = ['sql' => $this->sql, 'types' => $types, 'params' => $vars]; return true; }
    public function execute(): bool { return true; }
    public function get_result() { return new FakeResult($this->script['row'] ?? null); }
    public function close(): bool { return true; }
}
class FakeResult {
    public function __construct(private ?array $row) {}
    public function fetch_assoc(): ?array { return $this->row; }
}
class FakeConn extends mysqli {
    public array $log = [];
    public array $scripts = []; // consumed in order, one per prepare()
    public function __construct() {} // no real connection
    #[\ReturnTypeWillChange]
    public function prepare(string $query) { return new FakeStmt($this, $query, array_shift($this->scripts) ?? []); }
}
function fresh(array $scripts): FakeConn { $c = new FakeConn(); $c->scripts = $scripts; return $c; }

// --- stampResolveMember ---
$c = fresh([]);
check('non-string id refused without a query', stampResolveMember($c, 'core', 123, 'co1'), null);
check('empty id refused', stampResolveMember($c, 'core', '   ', 'co1'), null);
check('over-long id refused', stampResolveMember($c, 'core', str_repeat('a', 65), 'co1'), null);
check('refused ids never reach the database', count($c->log), 0);

$c = fresh([['row' => ['user_id' => 'u1']]]);
check('known member returns its user_id', stampResolveMember($c, 'core', ' u1 ', 'co1'), 'u1');
check('lookup is scoped to the sale outlet', $c->log[0]['params'], ['u1', 'co1']);
check('lookup reads app_user in the core schema', str_contains($c->log[0]['sql'], 'core.app_user'), true);

$c = fresh([['row' => null]]);
check('unknown member -> null', stampResolveMember($c, 'core', 'ghost', 'co1'), null);

// --- stampAward ---
$c = fresh([[], ['affected' => 1]]);
check('paid sale gives a stamp', stampAward($c, 'raki', 'u1', 'co1', 'trx1', 25000, 'kasir'), true);
check('first statement links the sale to the member', str_contains($c->log[0]['sql'], 'UPDATE raki.transaction SET member_user_id'), true);
check('link params', $c->log[0]['params'], ['u1', 'trx1']);
check('second statement writes the ledger', str_contains($c->log[1]['sql'], 'INSERT INTO raki.member_point_ledger'), true);
check('ledger row is an earn of the sale', str_contains($c->log[1]['sql'], "'earn'") && str_contains($c->log[1]['sql'], "'transaction'"), true);
check('insert is guarded by NOT EXISTS (idempotent)', str_contains($c->log[1]['sql'], 'NOT EXISTS'), true);
check('ledger params: user, outlet, 1 point, sale (twice), actor', [$c->log[1]['params'][1], $c->log[1]['params'][2], $c->log[1]['params'][3], $c->log[1]['params'][4], $c->log[1]['params'][7], $c->log[1]['params'][6]],
    ['u1', 'co1', STAMP_PER_SALE, 'trx1', 'trx1', 'kasir']);
check('exactly 1 stamp per sale', STAMP_PER_SALE, 1);
check('stamps never expire: no expired_at written', str_contains($c->log[1]['sql'], 'expired_at'), false);

$c = fresh([[], ['affected' => 0]]);
check('retry of the same sale gives no second stamp', stampAward($c, 'raki', 'u1', 'co1', 'trx1', 25000, 'kasir'), false);

$c = fresh([[]]);
check('free sale (total 0) gives no stamp', stampAward($c, 'raki', 'u1', 'co1', 'trx1', 0, 'kasir'), false);
check('free sale still links the member', count($c->log), 1);
check('free sale writes no ledger row', str_contains($c->log[0]['sql'], 'member_point_ledger'), false);

// --- stampReverse ---
$c = fresh([['affected' => 1]]);
check('void takes the stamp back', stampReverse($c, 'raki', 'trx1', 'owner'), true);
check('reversal is a negative of the earn row', str_contains($c->log[0]['sql'], '-e.points'), true);
check('reversal reads only the earn of that sale', str_contains($c->log[0]['sql'], "e.type = 'earn'") && str_contains($c->log[0]['sql'], 'e.reference_id = ?'), true);
check('reversal happens once (NOT EXISTS on its own marker)', str_contains($c->log[0]['sql'], 'NOT EXISTS') && str_contains($c->log[0]['sql'], "'transaction_void'"), true);
check('reversal params: note, actor, sale', array_slice($c->log[0]['params'], 1), ['Stamp dibatalkan: transaksi dibatalkan', 'owner', 'trx1']);

$c = fresh([['affected' => 0]]);
check('void of a sale with no stamp (or already reversed) is a no-op', stampReverse($c, 'raki', 'trx1', 'owner'), false);

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
