<?php
// Structured audit trail for sensitive actions (A1-027): who did what to which record, when, from where, with before/after.
// Table: {MOVIRA_CORE_SCHEMA}.app_audit_log (migrations/020_audit_log_movira.sql), shared with the other Movira apps, one app_id per row.
// It replaced {DB_SCHEMA}.audit_log (migration 016). Retention: 90 days, scripts/purge.php. The transaction delete/edit trail has its
// own table (transaction_audit, migration 015) because it stores whole-transaction snapshots.
//
// auditLog() never throws: a missing table or a failed insert must not break the action being audited. It logs to the PHP error log
// instead. Use auditLogStrict() when the action must not happen without its trail.

/** Values that must never be written to an audit row, at any depth. */
const AUDIT_REDACT_KEYS = ['password', 'new_password', 'current_password', 'otp', 'otp_hash', 'token', 'reset_token', 'jwt', 'secret'];

function auditRedact($value) {
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $k => $v) {
        if (is_string($k) && in_array(strtolower($k), AUDIT_REDACT_KEYS, true)) {
            $value[$k] = '<redacted>';
        } else {
            $value[$k] = auditRedact($v);
        }
    }
    return $value;
}

/**
 * @param object|array|null $actor token payload (username, role, company_id) or ['username'=>..., ...]; null = system/anonymous
 */
function auditLogStrict(mysqli $conn, $actor, string $action, string $targetType, ?string $targetId, $before = null, $after = null, ?string $note = null): void {
    $a = is_object($actor) ? (array)$actor : (array)$actor;
    $username = isset($a['username']) ? (string)$a['username'] : null;
    $role     = isset($a['role']) ? (string)$a['role'] : null;
    $company  = isset($a['company_id']) ? (string)$a['company_id'] : null;
    $beforeJson = $before === null ? null : json_encode(auditRedact($before), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $afterJson  = $after === null ? null : json_encode(auditRedact($after), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $ip = getUserIP();
    $requestId = RequestLogger::requestId();
    $note = $note === null ? null : mb_substr($note, 0, 255);

    $appId = ACCOUNT_RAKI_APP_ID;
    $stmt = $conn->prepare('INSERT INTO ' . MOVIRA_CORE_SCHEMA . '.app_audit_log
        (app_id, actor_username, actor_role, actor_company_id, action, target_type, target_id, before_json, after_json, note, ip_address, request_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3))');
    $stmt->bind_param('ssssssssssss', $appId, $username, $role, $company, $action, $targetType, $targetId, $beforeJson, $afterJson, $note, $ip, $requestId);
    $stmt->execute();
    $stmt->close();
}

function auditLog(mysqli $conn, $actor, string $action, string $targetType, ?string $targetId, $before = null, $after = null, ?string $note = null): void {
    try {
        auditLogStrict($conn, $actor, $action, $targetType, $targetId, $before, $after, $note);
    } catch (Throwable $e) {
        error_log('auditLog failed (run migrations/020_audit_log_movira.sql): ' . $action . ' ' . $targetType . ' ' . $targetId . ': ' . $e->getMessage());
    }
}
