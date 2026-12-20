<?php
// Once-per-period claims for the cron jobs that message people (A3-025). A job claims (job, scope, period) right before sending;
// if the claim is already there, a retry, an overlapping run or a manual test does not send the same message again. A failed send
// releases its claim so the next run can try again. Needs migration 025_cron_run.sql; without the table every claim succeeds,
// which is the old behaviour (every call sends).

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
