<?php
// POST /pos/sync.php: the offline POS queue sends its saved sales in one request (docs: raki-dashboard
// docs/pos-offline-mode-requirements.md §2.3). Each sale is saved on its own, with the same rules as
// POST /transaction/index.php. One bad sale does not stop the others.

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/../transaction/create-transaction.php';

const POS_SYNC_MAX_BATCH = 50;

// A2-007: a sale the server refuses (too old, voucher no longer valid, ...) has already been paid for. Keep its payload
// in pos_sync_rejected so nothing is lost and someone can reconcile it by hand. Best effort: never breaks the sync reply.
function posSyncQuarantine($conn, string $schema, ?string $clientId, ?string $companyId, ?string $username, $payload, string $reason): void {
    try {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $clientId = $clientId !== null ? mb_substr($clientId, 0, 64) : null;
        $reason = mb_substr($reason, 0, 255);
        $stmt = $conn->prepare("INSERT INTO {$schema}.pos_sync_rejected (client_transaction_id, company_id, username, payload, reason, attempts, created_at, last_seen_at)
                                VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
                                ON DUPLICATE KEY UPDATE attempts = attempts + 1, reason = VALUES(reason), last_seen_at = NOW()");
        $stmt->bind_param('sssss', $clientId, $companyId, $username, $json, $reason);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('pos_sync_rejected insert failed (run migrations/015_audit_and_quarantine.sql): ' . $e->getMessage());
    }
}

$decoded = requireAuth();

try {
    $conn = DB::conn();
    $schema = DB_SCHEMA;
    $token_username = $decoded->username;
    $token_company = $decoded->company_id ?? null;
    $method = $_SERVER['REQUEST_METHOD'];

    if ($method !== 'POST') {
        jsonResponse(405, 'Method Not Allowed');
    }

    $input = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($input)) {
        jsonResponse(422, 'Invalid JSON body');
    }
    $batch = $input['transactions'] ?? null;
    if (!is_array($batch) || count($batch) === 0) {
        jsonResponse(422, 'transactions wajib berisi minimal 1 transaksi');
    }
    if (count($batch) > POS_SYNC_MAX_BATCH) {
        jsonResponse(422, 'transactions maksimal ' . POS_SYNC_MAX_BATCH . ' per permintaan');
    }

    // D1-021: compared once, on arrival, so a slow batch does not look like a wrong device clock.
    $receivedTs = time();
    $sentAt = is_string($input['sent_at'] ?? null) ? $input['sent_at'] : null;

    $results = [];
    foreach ($batch as $trx) {
        $clientId = is_array($trx) && isset($trx['client_transaction_id']) ? (string)$trx['client_transaction_id'] : null;
        $row = ['client_transaction_id' => $clientId];

        if (!is_array($trx)) {
            $results[] = $row + ['status' => 'rejected', 'reason' => 'Transaksi tidak valid'];
            posSyncQuarantine($conn, $schema, $clientId, $token_company, $token_username, $trx, 'Transaksi tidak valid');
            continue;
        }
        if (!isset($trx['occurred_at']) || trim((string)$trx['occurred_at']) === '') {
            $results[] = $row + ['status' => 'rejected', 'reason' => 'occurred_at wajib diisi untuk sinkronisasi'];
            posSyncQuarantine($conn, $schema, $clientId, $token_company, $token_username, $trx, 'occurred_at wajib diisi untuk sinkronisasi');
            continue;
        }

        $GLOBALS['TXN_BATCH'] = true;
        try {
            createTransaction($conn, $schema, $trx, $token_username, $decoded->role ?? null, $token_company);
            // createTransaction always replies through txnRespond, so reaching this line is a bug.
            $results[] = $row + ['status' => 'rejected', 'reason' => 'Respons tidak dikenali'];
        } catch (TransactionReply $reply) {
            if ($reply->status === 201) {
                $data = $reply->data;
                $clock = txnOfflineClockCheck($sentAt, (string)$trx['occurred_at'], $receivedTs);
                if ($clock['flags']) {
                    auditLog($conn, $decoded, 'pos.clock_flag', 'transaction', $data['transaction_id'] ?? null, null, $clock + [
                        'occurred_at' => (string)$trx['occurred_at'],
                        'sent_at' => $sentAt,
                        'received_at' => (new DateTimeImmutable("@$receivedTs"))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('c'),
                        'company_id' => $data['company_id'] ?? null,
                    ]);
                }
                $results[] = $row + [
                    'clock_flags' => $clock['flags'],
                    'status' => 'created',
                    'transaction_id' => $data['transaction_id'] ?? null,
                    'queue_number' => $data['queue_number'] ?? null,
                    'total_amount' => $data['total_amount'] ?? null,
                    'sync_diff_amount' => $data['sync_diff_amount'] ?? null,
                    'stock_overrun' => (bool)($data['stock_overrun'] ?? false),
                ];
            } elseif ($reply->status === 200 && !empty($reply->data['duplicate'])) {
                $data = $reply->data;
                $results[] = $row + [
                    'status' => 'duplicate',
                    'transaction_id' => $data['transaction_id'] ?? null,
                    'queue_number' => $data['queue_number'] ?? null,
                    'total_amount' => $data['total_amount'] ?? null,
                    'stock_overrun' => (bool)($data['stock_overrun'] ?? false),
                ];
            } elseif ($reply->status >= 400 && $reply->status < 500) {
                $results[] = $row + ['status' => 'rejected', 'reason' => $reply->getMessage(), 'quarantined' => true] + array_intersect_key($reply->data, ['reason' => true]);
                posSyncQuarantine($conn, $schema, $clientId, $token_company, $token_username, $trx, $reply->getMessage());
            } else {
                $results[] = $row + ['status' => 'error', 'reason' => 'Gagal menyimpan transaksi'];
            }
        } catch (Throwable $e) {
            // Whatever half-finished state this sale left on the shared connection must not leak into the next sale of the batch (A2-017).
            try { $conn->rollback(); } catch (Throwable $ignored) {}
            logApiError($conn, [
                'error_level'   => 'error',
                'http_status'   => 500,
                'endpoint'      => '/pos/sync.php',
                'method'        => 'POST',
                'error_message' => $e->getMessage(),
                'user_identifier' => $token_username,
                'company_id'      => $token_company,
                'exception'       => $e,
            ]);
            $results[] = $row + ['status' => 'error', 'reason' => 'Gagal menyimpan transaksi'];
        }
        $GLOBALS['TXN_BATCH'] = false;
    }

    $counts = array_count_values(array_column($results, 'status'));
    jsonResponse(200, 'Sync processed', [
        'results' => $results,
        'summary' => [
            'created' => $counts['created'] ?? 0,
            'stock_overrun' => count(array_filter($results, fn($r) => !empty($r['stock_overrun']))),
            'duplicate' => $counts['duplicate'] ?? 0,
            'rejected' => $counts['rejected'] ?? 0,
            'error' => $counts['error'] ?? 0,
        ],
    ]);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}
