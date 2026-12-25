<?php

require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once __DIR__ . '/../account/account_rules.php';
require_once __DIR__ . '/../core/Access.php';
require_once __DIR__ . '/../core/Stamp.php';

// Bytes of randomness in a redemption code (2 hex characters per byte).
const REDEEM_CODE_BYTES = 4;

// resolveUserId() is accessResolveUserId() in core/Access.php, scoped to Raki's app_id (A2-046).
function resolveUserId($conn, $username) {
    return accessResolveUserId($conn, (string)$username);
}

function getRedemptions($conn, $schema, $user_id, $company_id) {
    $stmt = $conn->prepare("SELECT r.redemption_id, r.reward_id, c.reward_name, c.point_cost, c.image_url,
                r.points_used, r.status, r.redemption_code, r.claimed_at, r.expired_at,
                r.notes, r.created_at
         FROM {$schema}.reward_redemption r
         JOIN {$schema}.reward_catalog c ON c.reward_id = r.reward_id
         WHERE r.user_id = ? AND r.company_id = ?
         ORDER BY r.created_at DESC
         LIMIT 50");
    $stmt->bind_param('ss', $user_id, $company_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $stmt->close();

    $data = [];
    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
    }

    jsonResponse(200, 'Redemption history', $data);
}

function createRedemption($conn, $schema, $input, $user_id, $company_id, $username) {
    $reward_id  = $input['reward_id'] ?? null;
    if (!$reward_id) jsonResponse(422, 'reward_id is required');

    $today = date('Y-m-d');

    $stmt = $conn->prepare("SELECT * FROM {$schema}.reward_catalog
         WHERE reward_id = ?
           AND company_id = ?
           AND is_active = 1
           AND (valid_from IS NULL OR valid_from <= ?)
           AND (valid_until IS NULL OR valid_until >= ?)
         LIMIT 1");
    $stmt->bind_param('ssss', $reward_id, $company_id, $today, $today);
    $stmt->execute();
    $reward_result = $stmt->get_result();
    $stmt->close();

    if (!$reward_result || $reward_result->num_rows === 0) {
        jsonResponse(404, 'Reward not found or not available');
    }
    $reward = $reward_result->fetch_assoc();

    if ($reward['stock'] !== null && (int)$reward['stock'] <= 0) {
        jsonResponse(422, 'Reward is out of stock');
    }

    $point_cost = (int)$reward['point_cost'];

    // Serialize redemptions per member so the balance check can't race.
    $lock_name = 'redeem_' . md5($company_id . '|' . $user_id);
    $stmt = $conn->prepare("SELECT GET_LOCK(?, 5) AS got");
    $stmt->bind_param('s', $lock_name);
    $stmt->execute();
    $got_lock = (int)$stmt->get_result()->fetch_assoc()['got'];
    $stmt->close();
    if ($got_lock !== 1) jsonResponse(409, 'Another redemption is in progress, please retry');

    $release_lock = function () use ($conn, $lock_name) {
        $s = $conn->prepare("SELECT RELEASE_LOCK(?)");
        $s->bind_param('s', $lock_name);
        $s->execute();
        $s->close();
    };

    $redemption_code = strtoupper(bin2hex(random_bytes(REDEEM_CODE_BYTES))); // 8 hex characters, shown to the cashier

    $redemption_id = 'redeem' . bin2hex(random_bytes(8));
    $ledger_id     = 'ledger' . bin2hex(random_bytes(8));
    $now           = getCurrentDateTimeJakarta();
    $notes         = $input['notes'] ?? null;
    $status        = 'pending';
    $ref_type      = 'redemption';
    $ledger_notes  = 'Redeemed: ' . $reward['reward_name'];
    $negative_pts  = -$point_cost;

    mysqli_begin_transaction($conn);

    try {
        $stmt = $conn->prepare("SELECT COALESCE(SUM(points), 0) AS balance
             FROM {$schema}.member_point_ledger
             WHERE user_id = ? AND company_id = ?");
        $stmt->bind_param('ss', $user_id, $company_id);
        $stmt->execute();
        $balance = (int)$stmt->get_result()->fetch_assoc()['balance'];
        $stmt->close();

        if ($balance < $point_cost) {
            mysqli_rollback($conn);
            $release_lock();
            jsonResponse(422, 'Insufficient points', [
                'balance'  => $balance,
                'required' => $point_cost,
            ]);
        }

        // redemption_code has a unique index (migrations/002): on a collision, draw a new code.
        for ($attempt = 1; ; $attempt++) {
            $stmt = $conn->prepare("INSERT INTO {$schema}.reward_redemption
                        (redemption_id, reward_id, user_id, company_id, points_used, status, redemption_code, notes, created_at)
                    VALUES
                        (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param('ssssissss', $redemption_id, $reward_id, $user_id, $company_id, $point_cost, $status, $redemption_code, $notes, $now);
            try {
                $inserted = $stmt->execute();
                $dupCode  = !$inserted && $stmt->errno === 1062;
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== 1062) throw $e;
                $inserted = false;
                $dupCode  = true;
            }
            $stmt->close();
            if ($inserted) break;
            if (!$dupCode || $attempt >= 5) throw new Exception('Failed to create redemption');
            $redemption_code = strtoupper(bin2hex(random_bytes(REDEEM_CODE_BYTES))); // 8 hex characters, shown to the cashier
        }

        $stmt = $conn->prepare("INSERT INTO {$schema}.member_point_ledger
                    (ledger_id, user_id, company_id, type, points, reference_type, reference_id, notes, created_by, created_at)
                VALUES
                    (?, ?, ?, 'redeem', ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('sssisssss', $ledger_id, $user_id, $company_id, $negative_pts, $ref_type, $redemption_id, $ledger_notes, $username, $now);
        if (!$stmt->execute()) throw new Exception('Failed to record point deduction');
        $stmt->close();

        if ($reward['stock'] !== null) {
            $stmt = $conn->prepare("UPDATE {$schema}.reward_catalog SET stock = stock - 1 WHERE reward_id = ? AND stock > 0");
            $stmt->bind_param('s', $reward_id);
            if (!$stmt->execute()) throw new Exception('Failed to update stock');
            $stock_updated = $stmt->affected_rows;
            $stmt->close();
            if ($stock_updated < 1) {
                mysqli_rollback($conn);
                $release_lock();
                jsonResponse(422, 'Reward is out of stock');
            }
        }

        mysqli_commit($conn);
        $release_lock();

    } catch (Throwable $e) {
        mysqli_rollback($conn);
        $release_lock();
        if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
        RequestLogger::setException($e);
        jsonResponse(500, 'Redemption failed');
    }

    $new_balance = $balance - $point_cost;

    jsonResponse(201, 'Redemption created successfully', [
        'redemption_id'   => $redemption_id,
        'redemption_code' => $redemption_code,
        'reward_name'     => $reward['reward_name'],
        'points_used'     => $point_cost,
        'new_balance'     => $new_balance,
        'status'          => 'pending',
    ]);
}

function updateRedemption($conn, $schema, $input, $actor_username, $company_id) {
    $redemption_id = $input['redemption_id'] ?? null;
    $status        = $input['status']        ?? null;

    if (!$redemption_id || !$status) {
        jsonResponse(422, 'redemption_id and status are required');
    }

    $allowed_statuses = ['approved', 'rejected', 'claimed', 'expired'];
    if (!in_array($status, $allowed_statuses)) {
        jsonResponse(422, 'Invalid status. Allowed: ' . implode(', ', $allowed_statuses));
    }

    mysqli_begin_transaction($conn);

    $stmt = $conn->prepare("SELECT * FROM {$schema}.reward_redemption WHERE redemption_id = ? AND company_id = ? LIMIT 1 FOR UPDATE");
    $stmt->bind_param('ss', $redemption_id, $company_id);
    $stmt->execute();
    $check = $stmt->get_result();
    $stmt->close();

    if ($check->num_rows === 0) {
        mysqli_rollback($conn);
        jsonResponse(404, 'Redemption not found');
    }

    $redemption = $check->fetch_assoc();

    $transitions = [
        'pending'  => ['approved', 'rejected', 'expired'],
        // A manager can cancel a reward that was approved but cannot be handed over (out of stock, customer never came): points go back (A2-031).
        'approved' => ['claimed', 'rejected', 'expired'],
    ];
    if (!in_array($status, $transitions[$redemption['status']] ?? [], true)) {
        mysqli_rollback($conn);
        jsonResponse(409, "Cannot change status from '{$redemption['status']}' to '{$status}'");
    }
    $now        = getCurrentDateTimeJakarta();

    $fields = [];
    $types  = '';
    $values = [];

    $fields[] = "status = ?";
    $types .= 's';
    $values[] = $status;

    if ($status === 'claimed') {
        $actor_user_id = resolveUserId($conn, $actor_username) ?? $actor_username;
        $fields[] = "claimed_at = ?";
        $types .= 's';
        $values[] = $now;
        $fields[] = "claimed_by = ?";
        $types .= 's';
        $values[] = $actor_user_id;
    }

    if ($status === 'expired') {
        $fields[] = "expired_at = ?";
        $types .= 's';
        $values[] = $now;
    }

    // Points and stock go back whenever the reward is not handed over: turned down, never answered, or approved but never collected (A2-031).
    $refunds = in_array($status, ['rejected', 'expired'], true);
    if ($refunds) {
        $ledger_id    = 'ledger' . bin2hex(random_bytes(8));
        $refund_pts   = (int)$redemption['points_used'];
        $user_id      = $redemption['user_id'];
        $ledger_type  = 'adjustment';
        $ref_type     = 'redemption';
        $refund_notes = $status === 'rejected' ? 'Refund: rejected redemption'
            : ($redemption['status'] === 'pending' ? 'Refund: redemption expired before approval' : 'Refund: approved redemption expired unclaimed');

        $stmt = $conn->prepare("INSERT INTO {$schema}.member_point_ledger
                    (ledger_id, user_id, company_id, type, points, reference_type, reference_id, notes, created_by, created_at)
                VALUES
                    (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('ssssisssss', $ledger_id, $user_id, $company_id, $ledger_type, $refund_pts, $ref_type, $redemption_id, $refund_notes, $actor_username, $now);
        if (!$stmt->execute()) {
            mysqli_rollback($conn);
            jsonResponse(500, 'Failed to refund points');
        }
        $stmt->close();

        $reward_id = $redemption['reward_id'];
        $stmt = $conn->prepare("UPDATE {$schema}.reward_catalog SET stock = stock + 1 WHERE reward_id = ? AND stock IS NOT NULL");
        $stmt->bind_param('s', $reward_id);
        $stmt->execute();
        $stmt->close();
    }

    $fields[] = "updated_at = ?";
    $types .= 's';
    $values[] = $now;

    $setClause = implode(', ', $fields);
    $types .= 's';
    $values[] = $redemption_id;

    $stmt = $conn->prepare("UPDATE {$schema}.reward_redemption SET {$setClause} WHERE redemption_id = ?");
    $stmt->bind_param($types, ...$values);

    if (!$stmt->execute()) {
        mysqli_rollback($conn);
        jsonResponse(500, 'Failed to update redemption');
    }
    $stmt->close();
    mysqli_commit($conn);

    jsonResponse(200, 'Redemption updated successfully', [
        'redemption_id' => $redemption_id,
        'status'        => $status,
    ]);
}

try {
    $decoded = requireAuth();

    $conn           = DB::conn();
    $schema         = DB_SCHEMA;
    $token_username = $decoded->username;
    $token_company  = $decoded->company_id;
    $method         = $_SERVER['REQUEST_METHOD'];

    if ($method === 'PUT') {
        if (!accessIsManager($decoded)) {
            jsonResponse(403, 'Only Owner/Mitra/Franchise can update redemption status');
        }
    }

    switch ($method) {
        case 'GET':
            $user_id = resolveUserId($conn, $token_username);
            if (!$user_id) jsonResponse(404, 'User not found');
            getRedemptions($conn, $schema, $user_id, $token_company);
            break;

        case 'POST':
            $input = json_decode(file_get_contents('php://input'), true);
            $member_user_id = is_array($input) ? ($input['member_user_id'] ?? null) : null;
            if ($member_user_id !== null) {
                // A2-031 / B8: the till redeems a free drink for a member. Only staff of the member's own outlet may do it.
                if (accessIsManager($decoded)) {
                    requireCompanyAccess($conn, $decoded, $token_company);
                }
                $user_id = stampResolveMember($conn, MOVIRA_CORE_SCHEMA, $member_user_id, $token_company);
                if (!$user_id) jsonResponse(404, 'Member tidak ditemukan di outlet ini');
            } else {
                $user_id = resolveUserId($conn, $token_username);
                if (!$user_id) jsonResponse(404, 'User not found');
            }
            createRedemption($conn, $schema, $input, $user_id, $token_company, $token_username);
            break;

        case 'PUT':
            $input = json_decode(file_get_contents('php://input'), true);
            updateRedemption($conn, $schema, $input, $token_username, $token_company);
            break;

        default:
            jsonResponse(405, 'Method Not Allowed');
            break;
    }

} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    RequestLogger::setException($e);
    jsonResponse(500, 'Internal Server Error');
}

?>
