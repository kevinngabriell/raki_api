<?php

final class RequestLogger
{
    private static string $requestId;
    private static string $clientRequestId = '';
    private static float $startTime;
    private static ?array $actor = null;
    private static int $httpCode = 200;
    private static ?string $errorCode = null;
    private static ?string $errorMessage = null;
    private static ?string $endpoint = null;
    private static ?array $exceptionData = null;
    private static bool $flushed = false;
    /** Errors reported through logApiError() while the request kept going or ended with a different status (A1-018). */
    private static array $notes = [];

    public static function init(?string $endpointPattern = null): void
    {
        self::$startTime = microtime(true);
        self::$requestId = self::generateUuidV7();
        self::$clientRequestId = self::validClientRequestId($_SERVER['HTTP_X_REQUEST_ID'] ?? null) ?? '';
        self::$endpoint = $endpointPattern ?? self::detectEndpoint();

        register_shutdown_function(fn() => self::flush());
    }

    /** A1-017: the header is client controlled; accept only a short, boring token (it goes into a VARCHAR(64) column and into logs). */
    public static function validClientRequestId(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value) === 1 ? $value : null;
    }

    public static function requestId(): string
    {
        return self::$requestId ?? '00000000-0000-7000-8000-000000000000';
    }

    public static function setActor(array $payload): void
    {
        self::$actor = $payload;
    }

    public static function hasActor(): bool
    {
        return self::$actor !== null;
    }

    public static function setOutcome(int $httpCode, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        self::$httpCode = $httpCode;
        if ($errorCode !== null) {
            self::$errorCode = $errorCode;
        }
        if ($errorMessage !== null) {
            self::$errorMessage = $errorMessage;
        }
    }

    public static function setException(Throwable $e): void
    {
        self::$exceptionData = [
            'class'   => $e::class,
            'message' => $e->getMessage(),
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
            // Argument values are never part of the trace (A1-021): php.ini may leave them on, so build it without them.
            'trace'   => self::traceWithoutArgs($e),
        ];
    }

    /**
     * What logApiError() used to INSERT as a row of its own. It now only records the event on this request so flush() writes
     * exactly one row (A1-018). $note: ['status', 'message', 'level', 'username', 'company_id'].
     */
    public static function noteError(int $status, string $message, ?string $username = null, ?string $companyId = null): void
    {
        if (count(self::$notes) < 20) {
            self::$notes[] = ['status' => $status, 'message' => $message]; // capped: a 50-sale sync batch must not write 50 extra rows
        }
        if ($username !== null && self::$actor === null) {
            self::$actor = ['username' => $username, 'company_id' => $companyId];
        }
        if (self::$errorMessage === null && $status >= 400) {
            self::$errorMessage = $message;
        }
    }

    /** Strips what must not sit in a log table: values quoted by MySQL duplicate-key errors, e-mail addresses and long digit runs (phone numbers). */
    public static function sanitize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text = preg_replace("/Duplicate entry '.*?' for key/s", "Duplicate entry '<redacted>' for key", $text) ?? $text;
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '<email>', $text) ?? $text;
        $text = preg_replace('/\b\d{9,}\b/', '<number>', $text) ?? $text;
        return $text;
    }

    public static function retryable(int $httpCode): int
    {
        // Worth retrying: server faults and "slow down" answers. A 400/401/403/404/422 will fail again the same way.
        return ($httpCode >= 500 || in_array($httpCode, [408, 423, 425, 429], true)) ? 1 : 0;
    }

    /** Successful GETs dominate the table; keep a sample (LOG_SAMPLE_SUCCESS_GET, 0..1, default 0.25). Errors and writes are always kept. */
    private static function shouldPersist(int $httpCode): bool
    {
        if ($httpCode >= 400 || self::$notes) {
            return true;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'CLI';
        if ($method !== 'GET') {
            return true;
        }
        $rate = (float)($_ENV['LOG_SAMPLE_SUCCESS_GET'] ?? 0.25);
        if ($rate >= 1) {
            return true;
        }
        return $rate > 0 && (mt_rand() / mt_getrandmax()) < $rate;
    }

    public static function flush(): void
    {
        if (self::$flushed) {
            return;
        }
        self::$flushed = true;

        $httpCode = self::$httpCode;
        // A1-016: a fatal error (memory limit, timeout, TypeError outside try) never reaches Response, and legacy endpoints
        // may answer with their own http_response_code(); record what the client really got.
        $fatal = error_get_last();
        if ($fatal && ($fatal['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_PARSE | E_USER_ERROR | E_RECOVERABLE_ERROR))) {
            $httpCode = 500;
            if (self::$exceptionData === null) {
                self::$exceptionData = [
                    'class'   => 'FatalError',
                    'message' => $fatal['message'] ?? '',
                    'file'    => $fatal['file'] ?? null,
                    'line'    => $fatal['line'] ?? null,
                    'trace'   => '',
                ];
            }
            self::$errorCode ??= 'ERR_COMMON_005';
            self::$errorMessage ??= (string)($fatal['message'] ?? 'Fatal error');
        } else {
            $sent = PHP_SAPI === 'cli' ? false : http_response_code();
            if (is_int($sent) && $sent >= 400 && $httpCode < 400) {
                $httpCode = $sent;
            }
        }

        ResponseCache::noteRequest((string)($_SERVER['REQUEST_METHOD'] ?? 'CLI'), $httpCode); // A3-018: a successful write drops cached reports

        if (!self::shouldPersist($httpCode)) {
            return;
        }

        $durationMs = (int) round((microtime(true) - (self::$startTime ?? microtime(true))) * 1000);
        $row = self::buildRow($httpCode, $durationMs);

        try {
            self::insert($row);
            // Events reported through logApiError() that do not match the final outcome keep a row of their own.
            foreach (self::$notes as $note) {
                if ((int)$note['status'] === $httpCode) {
                    continue;
                }
                $extra = $row;
                $extra['http_code']       = (int)$note['status'];
                $extra['outcome']         = $extra['http_code'] < 400 ? 'success' : 'error';
                $extra['level']           = $extra['http_code'] >= 500 ? 'error' : 'warning';
                $extra['error_code']      = null;
                $extra['error_message']   = mb_substr((string)self::sanitize((string)$note['message']), 0, 500);
                $extra['retryable']       = self::retryable($extra['http_code']);
                $extra['exception_class'] = $extra['exception_message'] = $extra['exception_file'] = $extra['stack_trace'] = null;
                $extra['exception_line']  = null;
                self::insert($extra);
            }
        } catch (Throwable $e) {
            self::writeFallback($row);
        }
    }

    private static function buildRow(int $httpCode, int $durationMs): array
    {
        $excMessage = self::$exceptionData['message'] ?? null;
        $errMessage = self::$errorMessage;
        return [
            'request_id'        => self::$requestId,
            'client_request_id' => self::$clientRequestId !== '' ? self::$clientRequestId : null,
            'endpoint'          => self::$endpoint,
            'http_method'       => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
            'http_code'         => $httpCode,
            'outcome'           => $httpCode < 400 ? 'success' : 'error',
            'level'             => match (true) { $httpCode >= 500 => 'error', $httpCode >= 400 => 'warning', default => 'info' },
            'error_code'        => self::$errorCode,
            'error_message'     => $errMessage !== null ? mb_substr((string)self::sanitize($errMessage), 0, 500) : null,
            'retryable'         => self::retryable($httpCode),
            'username'          => self::$actor['username'] ?? null,
            'company_id'        => self::$actor['company_id'] ?? null,
            'app_id'            => self::$actor['app_id'] ?? null,
            'ip_address'        => getUserIP(),
            'user_agent'        => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            'duration_ms'       => $durationMs,
            'exception_class'   => self::$exceptionData['class'] ?? null,
            'exception_message' => $excMessage !== null ? mb_substr((string)self::sanitize($excMessage), 0, 65535) : null,
            'exception_file'    => self::$exceptionData['file'] ?? null,
            'exception_line'    => self::$exceptionData['line'] ?? null,
            'stack_trace'       => isset(self::$exceptionData['trace']) ? mb_substr((string)self::$exceptionData['trace'], 0, 65535) : null,
        ];
    }

    private static function insert(array $r): void
    {
        $conn = DB::connectOrThrow();
        $stmt = $conn->prepare(
            "INSERT INTO " . MOVIRA_CORE_SCHEMA . ".log_request
                (request_id, client_request_id, timestamp, endpoint, http_method,
                 status_code, outcome, level, error_code, error_message, retryable,
                 username, company_id, app_id,
                 ip_address, user_agent, duration_ms, db_connected,
                 exception_class, exception_message, exception_file, exception_line, stack_trace)
             VALUES
                (?, ?, NOW(3), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param(
            'ssssissssisssssisssis',
            $r['request_id'], $r['client_request_id'], $r['endpoint'], $r['http_method'], $r['http_code'],
            $r['outcome'], $r['level'], $r['error_code'], $r['error_message'], $r['retryable'],
            $r['username'], $r['company_id'], $r['app_id'], $r['ip_address'], $r['user_agent'], $r['duration_ms'],
            $r['exception_class'], $r['exception_message'], $r['exception_file'], $r['exception_line'], $r['stack_trace'],
        );
        $stmt->execute();
        $stmt->close();
    }

    /**
     * The database could not take the row. Append it to a file instead, with the same facts (A1-017).
     * LOG_FALLBACK_DIR should point outside the rsync'd tree; the default (storage/logs) is excluded from deploy --delete.
     */
    private static function writeFallback(array $row): void
    {
        $dir = (string)($_ENV['LOG_FALLBACK_DIR'] ?? '') ?: (__DIR__ . '/../storage/logs');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $row['timestamp'] = date('Y-m-d H:i:s');
        unset($row['stack_trace']);
        @file_put_contents($dir . '/request-' . date('Y-m-d') . '.jsonl', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Stack trace of $e as "#0 file(line): Class->method()" lines, never printing arguments. */
    private static function traceWithoutArgs(Throwable $e): string
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $f) {
            $where = isset($f['file']) ? ($f['file'] . '(' . ($f['line'] ?? 0) . ')') : '[internal function]';
            $lines[] = '#' . $i . ' ' . $where . ': ' . ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '') . '()';
        }
        $lines[] = '#' . count($lines) . ' {main}';
        return implode("\n", $lines);
    }

    private static function detectEndpoint(): string
    {
        $script = $_SERVER['SCRIPT_NAME'] ?? '/';
        $path = str_replace('/raki-api/', '', $script);
        $segments = explode('/', trim($path, '/'));
        $pattern = count($segments) > 0
            ? preg_replace('/[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}|^[a-zA-Z0-9_]{10,}$/', '{id}', implode('/', $segments))
            : '/';
        return $pattern;
    }

    private static function generateUuidV7(): string
    {
        $ts = floor(microtime(true) * 1000);
        $tsHex = sprintf('%012x', $ts);

        $rand = random_bytes(10);
        $rand[0] = chr((ord($rand[0]) & 0x0F) | 0x70);
        $rand[2] = chr((ord($rand[2]) & 0x3F) | 0x80);

        $uuid = substr($tsHex, 0, 8) . '-'
              . substr($tsHex, 8, 4) . '-'
              . bin2hex(substr($rand, 0, 2)) . '-'
              . bin2hex(substr($rand, 2, 2)) . '-'
              . bin2hex(substr($rand, 4, 6));

        return $uuid;
    }
}
