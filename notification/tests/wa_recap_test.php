<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
define('RAKI_SKIP_ENV_VALIDATION', true); // pure checks, no database: CI has no .env
// Run: php notification/tests/wa_recap_test.php
require_once __DIR__ . '/../wa_recap_lib.php';
$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures; $checks++;
    if ($actual !== $expected) { $failures++; echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n"; }
}
check('digits 08', waRecapDigits('0812-3456-7890'), '6281234567890');
check('digits +62', waRecapDigits('+62 812 3456 7890'), '6281234567890');
check('digits bad', waRecapDigits('12345'), null);
$msg = waRecapMessage('Raki Tebet', '2026-10-21', ['omzet' => 1500000, 'transactions' => 40, 'cups' => 95, 'last_week' => 1000000, 'top' => [['name' => 'Aren Latte', 'cups' => 30]]]);
check('message has omzet', str_contains($msg, 'Rp 1.500.000'), true);
check('message has diff', str_contains($msg, '+Rp 500.000'), true);
check('message has top menu', str_contains($msg, 'Aren Latte (30)'), true);
$msg2 = waRecapMessage('X', '2026-10-21', ['omzet' => 0, 'transactions' => 0, 'cups' => 0, 'last_week' => null, 'top' => []]);
check('no diff line without last week', str_contains($msg2, 'vs minggu lalu'), false);
check('waText strips WhatsApp markup', waText('*Bold* _it_ ~x~ `c`'), '∗Bold∗ ＿it＿ ∼x∼ ˋcˋ');
check('waText strips control characters', waText("a\x1bb\x00c"), 'abc');
check('waText keeps newline-free normal text', waText('Raki Tebet 2'), 'Raki Tebet 2');
check('waText on null', waText(null), '');
check('htmlText escapes markup', htmlText('<b>"x"</b> & \'y\''), '&lt;b&gt;&quot;x&quot;&lt;/b&gt; &amp; &#039;y&#039;');
$hostile = waRecapMessage('*Evil* outlet', '2026-10-21', ['omzet' => 0, 'transactions' => 0, 'cups' => 0, 'last_week' => null, 'top' => []]);
check('hostile outlet name cannot add formatting', str_contains($hostile, '*∗Evil∗ outlet*'), true);

check('waChatId from 08', waChatId('0812-3456-7890'), '6281234567890@c.us');
check('waChatId from +62', waChatId('+62 812 3456 7890'), '6281234567890@c.us');
check('waChatId passes a group id through', waChatId('120363000000@g.us'), '120363000000@g.us');

echo $failures === 0 ? "OK: $checks checks passed\n" : "\n$failures of $checks checks FAILED\n";
exit($failures === 0 ? 0 : 1);
