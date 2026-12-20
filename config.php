<?php
// Single .env loader (A1-023). Dotenv understands quotes, `export` and inline comments; the old hand-written loadEnv() did not,
// and it ran first so Dotenv never took effect. Values already present in the real environment still win (immutable).
if (is_file(__DIR__ . '/.env')) {
    Dotenv\Dotenv::createImmutable(__DIR__)->safeLoad();
}

define('APP_ENV', strtolower((string)($_ENV['APP_ENV'] ?? 'production')));
define('DB_SCHEMA', $_ENV['DB_SCHEMA'] ?? 'raki');
define('MOVIRA_CORE_SCHEMA', $_ENV['MOVIRA_CORE_SCHEMA'] ?? 'movira_core');

$coreSchema = MOVIRA_CORE_SCHEMA;

define('SMTP_HOST',       $_ENV['SMTP_HOST']       ?? '');
define('SMTP_PORT',       (int)($_ENV['SMTP_PORT'] ?? 465));
define('SMTP_USER',       $_ENV['SMTP_USER']       ?? '');
define('SMTP_PASS',       $_ENV['SMTP_PASS']       ?? '');
define('SMTP_FROM_EMAIL', $_ENV['SMTP_FROM_EMAIL'] ?? '');
define('SMTP_FROM_NAME',  $_ENV['SMTP_FROM_NAME']  ?? 'Raki');

// No production fallback: a dev/CI box without WAHA settings must not send WhatsApp through the production session (A1-023).
// sendWhatsAppText() answers "not configured" when WAHA_BASE_URL is empty.
define('WAHA_BASE_URL',     $_ENV['WAHA_BASE_URL']     ?? '');
define('WAHA_SESSION',      $_ENV['WAHA_SESSION']      ?? '');
define('WAHA_API_KEY',      $_ENV['WAHA_API_KEY']      ?? '');

/**
 * Fail fast on a broken configuration instead of a confusing 500 later (A1-023).
 * Returns the list of problems; empty = fine.
 */
function configProblems(): array {
    $problems = [];
    foreach (['DB_USER', 'MOVIRA_CORE_SCHEMA', 'JWT_SECRET', 'OTP_PEPPER'] as $key) {
        if (trim((string)($_ENV[$key] ?? '')) === '') {
            $problems[] = "$key is not set";
        }
    }
    if (strlen((string)($_ENV['JWT_SECRET'] ?? '')) > 0 && strlen((string)$_ENV['JWT_SECRET']) < 32) {
        $problems[] = 'JWT_SECRET must be at least 32 characters';
    }
    return $problems;
}

if (!defined('RAKI_SKIP_ENV_VALIDATION')) {
    $__configProblems = configProblems();
    if ($__configProblems) {
        error_log('Raki config invalid: ' . implode('; ', $__configProblems));
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'data' => null, 'meta' => null, 'error' => [
                'code' => 'ERR_COMMON_005', 'message' => 'Server configuration error', 'http_status' => 500, 'details' => [],
            ]]);
        } else {
            fwrite(STDERR, 'Raki config invalid: ' . implode('; ', $__configProblems) . PHP_EOL);
        }
        exit(1);
    }
    unset($__configProblems);
}
