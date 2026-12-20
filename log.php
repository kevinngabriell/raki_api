<?php

require_once __DIR__ . '/connection/db.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/general.php';
require_once __DIR__ . '/config.php';

/**
 * Records an error on the current request. RequestLogger::flush() is the only writer of log_request, so one request is one row
 * (A1-018; this used to INSERT a second row with the same request_id). Accepts the same params as before, plus
 * 'exception' => Throwable to keep class/file/line/trace of the failure (A1-022).
 * Returns the request id, which is what the client sees in error.request_id, so a report can be matched to its log row.
 */
function logApiError($conn, array $params): ?string
{
    $status = (int)($params['http_status'] ?? 500);
    $message = (string)($params['error_message'] ?? '');
    $username = isset($params['user_identifier']) ? (string)$params['user_identifier'] : null;
    $companyId = isset($params['company_id']) ? (string)$params['company_id'] : null;

    if (($params['exception'] ?? null) instanceof Throwable) {
        RequestLogger::setException($params['exception']);
    }
    RequestLogger::noteError($status, $message, $username, $companyId);
    return RequestLogger::requestId();
}
