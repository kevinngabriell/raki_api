<?php
// A2-038 / A3-019: WhatsApp outbox. Handlers save the message with waOutboxEnqueue() (one INSERT, no network); scripts/wa_outbox.php sends it
// with waOutboxDrain(). A failed send is retried with a growing delay and gives up after WA_OUTBOX_MAX_ATTEMPTS. Table: migrations/023_wa_outbox.sql.

const WA_OUTBOX_MAX_ATTEMPTS = 5;
const WA_OUTBOX_STUCK_MINUTES = 10;                 // a 'sending' row older than this was left by a crashed worker and is retried
const WA_OUTBOX_BACKOFF_MINUTES = [1, 5, 15, 60];   // wait after attempt 1, 2, 3, 4

/**
 * Saves a message to send. Returns true when it is queued (or was already queued under the same $dedupeKey), false when it could not be queued
 * (e.g. the table does not exist yet), so the caller can send it the old way instead of losing it.
 */
function waOutboxEnqueue(mysqli $conn, string $schema, string $chatId, string $text, string $kind, ?string $companyId = null, ?string $dedupeKey = null): bool {
    try {
        $stmt = $conn->prepare("INSERT INTO {$schema}.wa_outbox (company_id, kind, chat_id, message, dedupe_key, status, next_attempt_at, created_at) VALUES (?, ?, ?, ?, ?, 'pending', NOW(), NOW())");
        $stmt->bind_param('sssss', $companyId, $kind, $chatId, $text, $dedupeKey);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) {
            return true; // same dedupe key: already queued
        }
        error_log('wa_outbox enqueue failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Sends due messages. $send(chatId, text) returns ['success' => bool, ...] (sendWhatsAppText by default). Safe to run from two processes at once:
 * a row is claimed with an UPDATE before it is sent. Returns counts: sent, retry (will try again), failed (gave up).
 */
function waOutboxDrain(mysqli $conn, string $schema, int $limit = 20, ?callable $send = null): array {
    $send ??= 'sendWhatsAppText';
    $result = ['sent' => 0, 'retry' => 0, 'failed' => 0];

    $stuck = WA_OUTBOX_STUCK_MINUTES;
    $conn->query("UPDATE {$schema}.wa_outbox SET status = 'pending' WHERE status = 'sending' AND locked_at < NOW() - INTERVAL {$stuck} MINUTE");

    $limit = max(1, min($limit, 200));
    $due = $conn->query("SELECT outbox_id FROM {$schema}.wa_outbox WHERE status = 'pending' AND next_attempt_at <= NOW() ORDER BY outbox_id LIMIT {$limit}")
        ->fetch_all(MYSQLI_NUM);

    foreach ($due as [$id]) {
        $id = (int)$id;
        $claim = $conn->prepare("UPDATE {$schema}.wa_outbox SET status = 'sending', locked_at = NOW(), attempts = attempts + 1 WHERE outbox_id = ? AND status = 'pending'");
        $claim->bind_param('i', $id);
        $claim->execute();
        $won = $claim->affected_rows === 1;
        $claim->close();
        if (!$won) {
            continue;
        }

        $row = $conn->query("SELECT chat_id, message, attempts FROM {$schema}.wa_outbox WHERE outbox_id = {$id}")->fetch_assoc();
        try {
            $res = $send($row['chat_id'], $row['message']);
            $ok = !empty($res['success']);
            $error = $ok ? null : mb_substr((string)($res['error'] ?? $res['raw'] ?? ('HTTP ' . ($res['httpCode'] ?? '?'))), 0, 255);
        } catch (Throwable $e) {
            $ok = false;
            $error = mb_substr($e->getMessage(), 0, 255);
        }

        if ($ok) {
            $conn->query("UPDATE {$schema}.wa_outbox SET status = 'sent', sent_at = NOW(), locked_at = NULL, last_error = NULL WHERE outbox_id = {$id}");
            $result['sent']++;
        } elseif ((int)$row['attempts'] >= WA_OUTBOX_MAX_ATTEMPTS) {
            $upd = $conn->prepare("UPDATE {$schema}.wa_outbox SET status = 'failed', locked_at = NULL, last_error = ? WHERE outbox_id = ?");
            $upd->bind_param('si', $error, $id);
            $upd->execute();
            $upd->close();
            error_log("wa_outbox #{$id} gave up after {$row['attempts']} attempts: {$error}");
            $result['failed']++;
        } else {
            $wait = WA_OUTBOX_BACKOFF_MINUTES[min((int)$row['attempts'], count(WA_OUTBOX_BACKOFF_MINUTES)) - 1];
            $upd = $conn->prepare("UPDATE {$schema}.wa_outbox SET status = 'pending', locked_at = NULL, last_error = ?, next_attempt_at = NOW() + INTERVAL {$wait} MINUTE WHERE outbox_id = ?");
            $upd->bind_param('si', $error, $id);
            $upd->execute();
            $upd->close();
            $result['retry']++;
        }
    }
    return $result;
}

/** Deletes sent rows older than $sentDays and failed rows older than $failedDays. Returns the number of rows removed. */
function waOutboxPurge(mysqli $conn, string $schema, int $sentDays = 30, int $failedDays = 90): int {
    $sentDays = max(1, $sentDays);
    $failedDays = max(1, $failedDays);
    $conn->query("DELETE FROM {$schema}.wa_outbox WHERE (status = 'sent' AND created_at < NOW() - INTERVAL {$sentDays} DAY) OR (status = 'failed' AND created_at < NOW() - INTERVAL {$failedDays} DAY)");
    return $conn->affected_rows;
}

/**
 * For handlers: after the response has gone out, try to send what was just queued right away (the cron then only has retries to do).
 * Under php-fpm the response is flushed first; under the built-in server this is simply the last thing the script does.
 */
function waOutboxSendAfterResponse(mysqli $conn, string $schema): void {
    register_shutdown_function(static function () use ($conn, $schema): void {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            waOutboxDrain($conn, $schema, 5);
        } catch (Throwable $e) {
            error_log('wa_outbox send after response failed: ' . $e->getMessage());
        }
    });
}
