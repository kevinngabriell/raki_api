<?php
// PUT /finance/royalty.php { company_id, type: "pct"|"fix"|"both", percent, fixed, effective_from? } - the royalti rule of a Mitra outlet (Owner only).
// Royalti = omzet x percent (+ fixed per month, pro-rata for a partial month); see financeRoyalty().
// Rules are a history (A3-030): a rule counts from effective_from (first day of a month, "YYYY-MM" or "YYYY-MM-01") on and never
// changes earlier months. Default: the first rule of an outlet counts from the beginning, a later one from next month.
// A date at or before a month that already has a payment is refused (409 period_locked): it would change what was billed.
require_once '../connection/db.php';
require_once '../vendor/autoload.php';
require_once '../general.php';
require_once '../config.php';
require_once '../log.php';
require_once 'lib.php';

$decoded = requireAuth();
$conn = DB::conn();
$schema = DB_SCHEMA;

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') jsonResponse(405, 'Method Not Allowed');
    requireOwner($decoded);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) jsonResponse(422, 'Invalid JSON body');

    $companyId = trim((string)($in['company_id'] ?? ''));
    if ($companyId === '' || !accessCompanyIsMitra($conn, $companyId)) jsonResponse(422, 'company_id harus outlet Mitra');
    $type = (string)($in['type'] ?? '');
    if (!in_array($type, ['pct', 'fix', 'both'], true)) jsonResponse(422, 'type must be pct, fix or both');
    $percent = (float)($in['percent'] ?? 0);
    $fixed = (int)($in['fixed'] ?? 0);
    if ($percent < 0 || $percent > 100) jsonResponse(422, 'percent harus 0-100');
    if ($fixed < 0) jsonResponse(422, 'fixed harus >= 0');
    if (in_array($type, ['pct', 'both'], true) && $percent <= 0) jsonResponse(422, 'percent harus lebih dari 0');
    if (in_array($type, ['fix', 'both'], true) && $fixed <= 0) jsonResponse(422, 'fixed harus lebih dari 0');
    if ($type === 'pct') $fixed = 0;
    if ($type === 'fix') $percent = 0;

    $by = $decoded->username;

    $stmt = $conn->prepare("SELECT effective_from, type, percent, fixed FROM {$schema}.finance_royalty_rule WHERE company_id = ? ORDER BY effective_from");
    $stmt->bind_param('s', $companyId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $from = trim((string)($in['effective_from'] ?? ''));
    if ($from === '') {
        $from = $existing ? date('Y-m-01', strtotime('first day of next month')) : '2000-01-01';
    } elseif (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $from)) {
        $from .= '-01';
    }
    $d = DateTime::createFromFormat('Y-m-d', $from);
    if (!$d || $d->format('Y-m-d') !== $from || substr($from, 8) !== '01') jsonResponse(422, 'effective_from harus tanggal 1 (YYYY-MM-01)');

    $period = substr($from, 0, 7);
    $stmt = $conn->prepare("SELECT MIN(period) FROM {$schema}.finance_royalty_payment WHERE company_id = ? AND period >= ? AND voided_at IS NULL");
    $stmt->bind_param('ss', $companyId, $period);
    $stmt->execute();
    $lockedFrom = $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($lockedFrom !== null) {
        jsonResponse(409, "Bulan $lockedFrom sudah punya pembayaran royalti; mulai berlaku harus setelah bulan itu", ['reason' => 'period_locked', 'period' => $lockedFrom]);
    }

    $before = null;
    foreach ($existing as $r) if ($r['effective_from'] === $from) $before = $r;
    $stmt = $conn->prepare("INSERT INTO {$schema}.finance_royalty_rule (company_id, effective_from, type, percent, fixed, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE type = VALUES(type), percent = VALUES(percent), fixed = VALUES(fixed), updated_by = VALUES(updated_by), updated_at = NOW()");
    $stmt->bind_param('sssdis', $companyId, $from, $type, $percent, $fixed, $by);
    $stmt->execute();
    $stmt->close();
    $after = ['company_id' => $companyId, 'effective_from' => $from, 'type' => $type, 'percent' => $percent, 'fixed' => $fixed];
    auditLog($conn, $decoded, 'royalty.rule', 'finance_royalty_rule', $companyId, $before, $after);
    jsonResponse(200, 'Aturan royalti disimpan', $after);
} catch (Throwable $e) {
    if ($e instanceof ApiException) { throw $e; } // answered by the global handler with its own status
    logApiError($conn, ['error_level' => 'error', 'http_status' => 500, 'endpoint' => '/finance/royalty.php', 'method' => 'PUT',
        'error_message' => $e->getMessage(), 'user_identifier' => $decoded->username ?? null,
        'exception'     => $e, 'company_id' => $decoded->company_id ?? null]);
    jsonResponse(500, 'Internal Server Error');
}
