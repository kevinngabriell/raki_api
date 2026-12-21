<?php
// Everything the message-sending cron scripts in notification/ share: how they were started, the HTTP guard, which companies they
// message, the log line, the final answer (A3-042) and the once-per-period claim (A3-025).

/**
 * 'cli' or 'http' when $script (pass __FILE__) is the script being run, null when it was only include()d: a file that includes a cron
 * script for one of its functions must not send anything.
 */
function cronRunMode(string $script): ?string {
    $run = (string)($_SERVER['SCRIPT_FILENAME'] ?? '');
    if (PHP_SAPI === 'cli') {
        return realpath($run) === $script ? 'cli' : null;
    }
    return basename($run) === basename($script) ? 'http' : null;
}

/** HTTP calls need the cron secret (A1-033) and must be GET. A CLI run passes. */
function cronHttpGuard(): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    header('Content-Type: application/json');
    requireCronSecret();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        jsonResponse(405, 'Method not allowed. Use GET.');
    }
}

/** ?debug=1 lifts the time window and the once-per-period claim; never in production (A3-001). */
function cronDebugRequested(): bool {
    return PHP_SAPI !== 'cli' && APP_ENV !== 'production' && isset($_GET['debug']) && $_GET['debug'] == '1';
}

/** A timestamped progress line; only a CLI run prints it. */
function cronLog(DateTimeInterface $now, string $message): void {
    if (PHP_SAPI === 'cli') {
        echo '[' . $now->format('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    }
}

/** Ends a run that has nobody to send to: a warning line on the CLI, 404 over HTTP. */
function cronNothingToDo(DateTimeInterface $now, string $message): never {
    if (PHP_SAPI !== 'cli') {
        jsonResponse(404, $message);
    }
    cronLog($now, 'WARNING: ' . $message);
    exit;
}

/**
 * The companies to message, each ['company_id', 'company_name', 'pic_contact']: the one in ?company_id= (HTTP), otherwise every
 * Raki company that has a PIC number. Ends the run when there is none.
 */
function cronCompanyTargets(mysqli $conn, DateTimeInterface $now): array {
    $core = MOVIRA_CORE_SCHEMA;
    $one = PHP_SAPI !== 'cli' ? trim((string)($_GET['company_id'] ?? '')) : '';

    $column = $one !== '' ? 'company_id' : 'app_id';
    $value  = $one !== '' ? $one : ACCOUNT_RAKI_APP_ID;
    $stmt = $conn->prepare("SELECT company_id, company_name, pic_contact FROM {$core}.app_company WHERE {$column} = ?");
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $targets = [];
    foreach ($stmt->get_result() as $row) {
        if (!empty($row['pic_contact'])) {
            $targets[] = ['company_id' => $row['company_id'], 'company_name' => $row['company_name'] ?? '', 'pic_contact' => $row['pic_contact']];
        }
    }
    $stmt->close();

    if (!$targets) {
        cronNothingToDo($now, $one !== '' ? 'PIC WhatsApp number not found for this company_id.' : 'No companies with PIC contact found for this app_id.');
    }
    cronLog($now, 'Found ' . count($targets) . ' target(s)');
    return $targets;
}

/** The last line of a run: CLI prints the outcome, HTTP answers 200 when at least one message went out, 500 when none did. */
function cronFinish(DateTimeInterface $now, bool $anySuccess, string $okMessage, string $failMessage, array $data): never {
    if (PHP_SAPI !== 'cli') {
        jsonResponse($anySuccess ? 200 : 500, $anySuccess ? $okMessage : $failMessage, $data);
    }
    cronLog($now, 'Done. Overall success: ' . ($anySuccess ? 'YES' : 'NO'));
    exit;
}

// --- Once-per-period claims (A3-025) ---------------------------------------------------------------
// A job claims (job, scope, period) right before sending; if the claim is already there, a retry, an overlapping run or a manual test
// does not send the same message again. A failed send releases its claim so the next run can try again. Needs migration
// 025_cron_run.sql; without the table every claim succeeds.

/** True when this run may send (job, scope, period); false when an earlier run already did. */
function cronClaim(mysqli $conn, string $schema, string $job, string $scope, string $period): bool {
    try {
        $stmt = $conn->prepare("INSERT INTO {$schema}.cron_run (job, scope, period, claimed_at) VALUES (?, ?, ?, NOW())");
        $stmt->bind_param('sss', $job, $scope, $period);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) return false;          // already claimed
        if ((int)$e->getCode() === 1146) {                      // migration 025 not applied yet
            error_log('cron_run table missing: run migrations/025_cron_run.sql');
            return true;
        }
        throw $e;
    }
}

/** Gives the claim back after a failed send, so the next run sends it. */
function cronRelease(mysqli $conn, string $schema, string $job, string $scope, string $period): void {
    try {
        $stmt = $conn->prepare("DELETE FROM {$schema}.cron_run WHERE job = ? AND scope = ? AND period = ?");
        $stmt->bind_param('sss', $job, $scope, $period);
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('cronRelease failed: ' . $e->getMessage());
    }
}
