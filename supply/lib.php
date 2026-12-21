<?php
// Supply order rules and helpers: the status state machine, the money total, the WhatsApp text, payments and visibility.
// The handlers are in order.php. supplyTransitionError, supplyOrderTotal, supplyStatusUpdate and supplyNewOrderMessage need no
// database and are covered by supply/tests/lib_test.php.

const SUPPLY_NEXT_STATUS = [
    'pending'    => ['approved', 'rejected', 'cancelled'],
    'approved'   => ['processing', 'cancelled'],
    'processing' => ['shipped', 'cancelled'],
    'shipped'    => ['completed'],
];

/** Pure: may `$actor` move an order from `$from` to `$to`? $actor is 'pusat' or 'outlet'. Returns an error message or null. */
function supplyTransitionError(string $from, string $to, string $actor): ?string {
    if (!in_array($to, SUPPLY_NEXT_STATUS[$from] ?? [], true)) {
        return "Status order tidak bisa berubah dari $from ke $to";
    }
    // Like a marketplace order: the outlet may cancel until the warehouse starts processing it. Pusat rejects a pending order instead.
    if ($actor === 'outlet' && $to === 'cancelled' && in_array($from, ['pending', 'approved'], true)) {
        return null;
    }
    if ($from === 'pending' && $to === 'cancelled') {
        return 'Order yang masih menunggu ditolak, bukan dibatalkan';
    }
    if ($to !== 'completed' && $actor !== 'pusat') {
        return 'Hanya pusat yang bisa mengubah status ini';
    }
    return null;
}

/** payments + bill of orders: order_id => ['payments' => [...], 'paid' => int]. */
function supplyPaymentsFor(mysqli $conn, string $schema, array $orderIds): array {
    if (!$orderIds) return [];
    [$in, $types] = accessInList($orderIds);
    $stmt = $conn->prepare("SELECT supply_order_id, amount, paid_on, method, recorded_by, proof_url FROM {$schema}.supply_payment WHERE supply_order_id IN ($in) ORDER BY paid_on, created_at");
    $stmt->bind_param($types, ...$orderIds);
    $stmt->execute();
    $out = [];
    $storage = null;
    foreach ($stmt->get_result() as $r) {
        // Proofs are private: hand out a link that expires, never the stored URL (A3-029).
        if ($r['proof_url']) {
            try {
                $storage ??= ObjectStorage::fromEnv();
                $r['proof_url'] = DirectUpload::readUrl($storage, $r['proof_url']);
            } catch (Throwable $e) {
                error_log('supplyPaymentsFor: ' . $e->getMessage());
            }
        }
        $out[$r['supply_order_id']]['payments'][] = ['amount' => (int)$r['amount'], 'paid_on' => $r['paid_on'], 'method' => $r['method'], 'recorded_by' => $r['recorded_by'], 'proof_url' => $r['proof_url']];
        $out[$r['supply_order_id']]['paid'] = ($out[$r['supply_order_id']]['paid'] ?? 0) + (int)$r['amount'];
    }
    $stmt->close();
    return $out;
}

/** Companies of the caller that may see an order (as the ordering outlet or as pusat). */
function supplyOrderVisible(mysqli $conn, object $decoded, array $order): bool {
    $mine = accessCompanyIds($conn, $decoded);
    return in_array($order['from_company_id'], $mine, true) || in_array($order['to_company_id'], $mine, true);
}

/** Whole rupiah per line, so the order total is the sum of what the lines say. $items: [['qty' => float, 'unit_price' => float], ...]. */
function supplyOrderTotal(array $items): float {
    $total = 0.0;
    foreach ($items as $it) {
        $total += round($it['qty'] * $it['unit_price']);
    }
    return $total;
}

/**
 * The columns a status change writes: [SET clause, bind types, values]. Each status stamps its own time column; shipping data and the
 * reason are written only when given. 'pending' is never a target (supplyTransitionError refuses it).
 */
function supplyStatusUpdate(string $status, ?string $username, string $now, ?int $shippingCost, $awb, $courier, string $reason): array {
    $set = ['status = ?', 'updated_by = ?', 'updated_at = ?'];
    $types = 'sss';
    $values = [$status, $username, $now];
    $add = function (string $column, string $type, $value) use (&$set, &$types, &$values) {
        $set[] = "$column = ?";
        $types .= $type;
        $values[] = $value;
    };
    if ($shippingCost !== null) $add('shipping_cost', 'i', $shippingCost);
    if ($awb !== null) $add('shipping_awb', 's', $awb);
    if ($courier !== null) $add('shipping', 's', $courier);
    $stamps = ['approved' => 'approved_at', 'processing' => 'processing_at', 'shipped' => 'shipped_at', 'completed' => 'completed_at',
        'rejected' => 'rejected_at', 'cancelled' => 'cancelled_at'];
    if (isset($stamps[$status])) $add($stamps[$status], 's', $now);
    if ($reason !== '') $add('reason', 's', $reason);
    return [implode(', ', $set), $types, $values];
}

/** The WhatsApp text pusat gets for a new order. Names and notes are user text and go through waText() (A3-046). */
function supplyNewOrderMessage(string $fromCompanyName, string $orderCode, string $requestedAt, int $itemCount, $totalQty, $notes): string {
    return "Halo, tim *Raki*\n\n"
        . "Ada permintaan suplai baru dari mitra *" . waText($fromCompanyName) . "*.\n\n"
        . "*Kode Order:* {$orderCode}\n"
        . "*Tgl Permintaan:* {$requestedAt}\n"
        . "*Jumlah Item:* {$itemCount} jenis\n"
        . "*Total Kuantitas:* {$totalQty} unit\n\n"
        . (!empty($notes) ? "*Catatan dari mitra:*\n\"" . waText($notes) . "\"\n\n" : "")
        . "Silakan dicek dan diproses melalui *Dashboard Raki* pada menu *Supply Order*.\n\n"
        . "Terima kasih dan semangat selalu!";
}

/**
 * After a new order is committed: the in-app notification for pusat and the WhatsApp message to its PIC number.
 * $order: supply_order_id, order_code, from_company_id, to_company_id, item_count, total_qty, notes, requested_at.
 */
function supplyNotifyNewOrder(mysqli $conn, string $schema, array $order, ?string $username): void {
    $coreSchema = MOVIRA_CORE_SCHEMA;
    ['supply_order_id' => $supply_order_id, 'order_code' => $order_code, 'from_company_id' => $from_company_id, 'to_company_id' => $to_company_id,
        'item_count' => $item_count, 'total_qty' => $total_qty, 'notes' => $notes, 'requested_at' => $now] = $order;

    notificationCreate($conn, $schema, $to_company_id, 'supply_order', 'Order supply baru', "Order {$order_code} masuk dari outlet.", 'supply_order', $supply_order_id, $username);

    $ownerPhone      = '';
    $fromCompanyName = '';

    $sqlPhone = "SELECT pic_contact FROM {$coreSchema}.app_company WHERE company_id = ?";
    $stmtPhone = $conn->prepare($sqlPhone);
    if ($stmtPhone) {
        $stmtPhone->bind_param('s', $to_company_id);
        if ($stmtPhone->execute()) {
            $resultPhone = $stmtPhone->get_result();
            if ($rowPhone = $resultPhone->fetch_assoc()) {
                $ownerPhone = preg_replace('/[^0-9]/', '', (string)$rowPhone['pic_contact']);
            }
        }
        $stmtPhone->close();
    }

    $sqlFrom = "SELECT company_name FROM {$coreSchema}.app_company WHERE company_id = ?";
    $stmtFrom = $conn->prepare($sqlFrom);
    if ($stmtFrom) {
        $stmtFrom->bind_param('s', $from_company_id);
        if ($stmtFrom->execute()) {
            $resFrom = $stmtFrom->get_result();
            if ($rowFrom = $resFrom->fetch_assoc()) {
                $fromCompanyName = $rowFrom['company_name'];
            }
        }
        $stmtFrom->close();
    }

    if (!empty($ownerPhone)) {
        $chatId = $ownerPhone . '@c.us';
        $text = supplyNewOrderMessage($fromCompanyName, $order_code, date('d-m-Y H:i', strtotime($now)), $item_count, $total_qty, $notes);

        // A2-038 / A3-019: queued (retried by scripts/wa_outbox.php) and tried right after the answer. Sent inline only when the outbox is not available.
        require_once __DIR__ . '/../core/WaOutbox.php';
        if (waOutboxEnqueue($conn, $schema, $chatId, $text, 'supply_order', (string)$to_company_id, 'supply_order:' . $supply_order_id)) {
            waOutboxSendAfterResponse($conn, $schema);
        } else {
            $result = sendWhatsAppText($chatId, $text);
            if (!$result['success']) {
                error_log('Gagal kirim WhatsApp: ' . ($result['raw'] ?? ''));
            }
        }
    }
}
