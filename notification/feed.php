<?php
// In-app notification feed (the bell). Rows live in app_notification; company_id scopes who sees them, user_id
// NULL = everyone of that company.
//   GET   /notification/feed.php?page&limit&unread=1   -> { unread_count, items: [{ id, type, title, body, read, created_at, resource_type, resource_id, company_id }], pagination }
//         page/limit like the other lists (limit at most 15); ?before=<created_at> still works as a cursor (next_before).
//   PATCH /notification/feed.php { ids: [...] } | { all: true }    mark read
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';

if (!function_exists('notificationCreate')) {
    /** Adds a feed item for a company. type: supply_order | system | transaction. Never throws (a feed failure must not break the action). */
    function notificationCreate(mysqli $conn, string $schema, string $companyId, string $type, string $title, string $message, ?string $resourceType = null, ?string $resourceId = null, ?string $createdBy = null): void {
        try {
            $id = 'ntf' . bin2hex(random_bytes(8));
            $stmt = $conn->prepare("INSERT INTO {$schema}.app_notification (notification_id, company_id, type, title, message, resource_type, resource_id, channel, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'in_app', ?)");
            $title = mb_substr($title, 0, 200);
            $message = mb_substr($message, 0, 1000);
            $stmt->bind_param('ssssssss', $id, $companyId, $type, $title, $message, $resourceType, $resourceId, $createdBy);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            error_log('notificationCreate failed: ' . $e->getMessage());
        }
    }
}

// Included by another script (only for notificationCreate): stop here.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

$decoded = requireAuth();
$conn = DB::conn();
$schema = DB_SCHEMA;

/** Does the per-user read table exist (migration 024)? Without it the feed keeps using the shared is_read. */
function notificationPerUserRead(mysqli $conn, string $schema): bool {
    static $has = null;
    if ($has === null) {
        $stmt = $conn->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'app_notification_read' LIMIT 1");
        $stmt->bind_param('s', $schema);
        $stmt->execute();
        $has = $stmt->get_result()->num_rows > 0;
        $stmt->close();
    }
    return $has;
}

try {
    $companies = accessCompanyIds($conn, $decoded) ?: ['-'];
    [$in, $types] = accessInList($companies);
    $user = (string)($decoded->username ?? '');
    $perUser = notificationPerUserRead($conn, $schema);

    switch ($_SERVER['REQUEST_METHOD']) {
        case 'GET':
            $limit = pageLimit($_GET['limit'] ?? null, 15);
            $page = pageNumber($_GET['page'] ?? 1);
            $unreadOnly = in_array((string)($_GET['unread'] ?? ''), ['1', 'true'], true);
            // Read state is per user (A3-024): for a notification meant for everyone, the user's own row in app_notification_read;
            // for one addressed to this user, its is_read. A shared row with is_read = 1 was read before migration 024 and stays read for all.
            $join = $perUser ? "LEFT JOIN {$schema}.app_notification_read r ON r.notification_id = n.notification_id AND r.username = ?" : '';
            $isRead = $perUser ? '(CASE WHEN n.user_id IS NULL THEN (n.is_read = 1 OR r.notification_id IS NOT NULL) ELSE n.is_read = 1 END)' : '(n.is_read = 1)';
            $where = "n.company_id IN ($in) AND (n.user_id IS NULL OR n.user_id = ?)";
            $params = array_merge($perUser ? [$user] : [], $companies, [$user]);
            $baseTypes = ($perUser ? 's' : '') . $types . 's';

            $stmt = $conn->prepare("SELECT COUNT(*) FROM {$schema}.app_notification n $join WHERE $where AND NOT $isRead");
            $stmt->bind_param($baseTypes, ...$params);
            $stmt->execute();
            $unread = (int)$stmt->get_result()->fetch_row()[0];
            $stmt->close();

            // Pages like the other lists (?page&limit); ?before=<created_at of the last item> still works as a cursor (A3-024).
            $pageWhere = $where . ($unreadOnly ? " AND NOT $isRead" : '');
            $pageTypes = $baseTypes;
            $before = isset($_GET['before']) && is_string($_GET['before']) ? trim($_GET['before']) : '';
            if ($before !== '') {
                $b = DateTime::createFromFormat('Y-m-d H:i:s', $before);
                if (!$b || $b->format('Y-m-d H:i:s') !== $before) jsonResponse(422, 'before harus berformat YYYY-MM-DD HH:MM:SS');
                $pageWhere .= ' AND n.created_at < ?';
                $params[] = $before;
                $pageTypes .= 's';
            }
            $stmt = $conn->prepare("SELECT COUNT(*) FROM {$schema}.app_notification n $join WHERE $pageWhere");
            $stmt->bind_param($pageTypes, ...$params);
            $stmt->execute();
            $total = (int)$stmt->get_result()->fetch_row()[0];
            $stmt->close();
            $offset = ($page - 1) * $limit;
            $stmt = $conn->prepare("SELECT n.notification_id, n.type, n.title, n.message, $isRead AS is_read, n.created_at, n.resource_type, n.resource_id, n.company_id
                FROM {$schema}.app_notification n $join
                WHERE $pageWhere ORDER BY n.created_at DESC, n.notification_id DESC LIMIT ? OFFSET ?");
            $params[] = $limit;
            $params[] = $offset;
            $stmt->bind_param($pageTypes . 'ii', ...$params);
            $stmt->execute();
            $items = [];
            foreach ($stmt->get_result() as $r) {
                $items[] = ['id' => $r['notification_id'], 'type' => $r['type'], 'title' => $r['title'], 'body' => $r['message'], 'read' => (bool)$r['is_read'],
                            'created_at' => $r['created_at'], 'resource_type' => $r['resource_type'], 'resource_id' => $r['resource_id'], 'company_id' => $r['company_id']];
            }
            $stmt->close();
            jsonResponse(200, 'Notifications fetched', ['unread_count' => $unread, 'items' => $items, 'pagination' => paginationMeta($total, $page, $limit),
                'next_before' => count($items) === $limit ? $items[count($items) - 1]['created_at'] : null]);
            break;

        case 'PATCH':
            $inp = readJsonBody();
            $idSql = '';
            $idParams = [];
            $idTypes = '';
            if (empty($inp['all'])) {
                $ids = array_values(array_filter(array_map('strval', (array)($inp['ids'] ?? []))));
                if (!$ids) jsonResponse(422, 'ids (array) or all: true is required');
                [$iin, $idTypes] = accessInList($ids);
                $idSql = " AND n.notification_id IN ($iin)";
                $idParams = $ids;
            }
            $updated = 0;

            // Notifications addressed to this user (or, without migration 024, everyone's too): is_read on the row.
            $own = $perUser ? 'n.user_id = ?' : '(n.user_id IS NULL OR n.user_id = ?)';
            $stmt = $conn->prepare("UPDATE {$schema}.app_notification n SET n.is_read = 1, n.read_at = NOW() WHERE n.company_id IN ($in) AND $own AND n.is_read = 0$idSql");
            $stmt->bind_param($types . 's' . $idTypes, ...array_merge($companies, [$user], $idParams));
            $stmt->execute();
            $updated += $stmt->affected_rows;
            $stmt->close();

            // Notifications for everyone: only this user's own read row is added, nobody else's badge changes.
            if ($perUser) {
                $stmt = $conn->prepare("INSERT INTO {$schema}.app_notification_read (notification_id, username)
                    SELECT n.notification_id, ? FROM {$schema}.app_notification n
                    LEFT JOIN {$schema}.app_notification_read r ON r.notification_id = n.notification_id AND r.username = ?
                    WHERE n.company_id IN ($in) AND n.user_id IS NULL AND n.is_read = 0 AND r.notification_id IS NULL$idSql
                    ON DUPLICATE KEY UPDATE notification_id = notification_id");
                $stmt->bind_param('ss' . $types . $idTypes, ...array_merge([$user, $user], $companies, $idParams));
                $stmt->execute();
                $updated += $stmt->affected_rows;
                $stmt->close();
            }
            jsonResponse(200, 'Ditandai dibaca', ['updated' => $updated]);
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
    }
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/notification/feed.php', 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
