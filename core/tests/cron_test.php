<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; } // tests run from the command line only (A3-041)
// core/Cron.php (no database). Run: php core/tests/cron_test.php
require_once __DIR__ . '/../Cron.php';

$checks = 0; $failures = 0;
function check(string $name, $actual, $expected): void {
    global $checks, $failures;
    $checks++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n";
    }
}

check('the script being run', cronRunMode(__FILE__), 'cli');
check('an included script does not run', cronRunMode(__DIR__ . '/../Cron.php'), null);
check('no debug on the CLI', cronDebugRequested(), false);
ob_start();
cronLog(new DateTime('2026-01-02 03:04:05'), 'hello');
check('log line', ob_get_clean(), "[2026-01-02 03:04:05] hello\n");

// Every cron script must load what it calls: notification.php once lost cron_lib.php and died on cronClaim().
foreach (['notification', 'daily_summary', 'outlet_daily_recap', 'weekly_report_cron', 'wa_recap_cron'] as $name) {
    $src = (string)file_get_contents(__DIR__ . "/../../notification/$name.php");
    check("$name.php loads core/Cron.php", str_contains($src, "/../core/Cron.php'"), true);
}

echo $failures ? "$failures of $checks checks FAILED\n" : "OK: $checks checks passed\n";
exit($failures ? 1 : 0);
