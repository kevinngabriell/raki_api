-- A3-025 / B16: one row per message a cron job has claimed for a period, so a retried or overlapping run (or a manual test)
-- does not send the same daily/weekly message twice. UNIQUE(job, scope, period) is the claim.
--   daily_summary / outlet_daily_recap / weekly_wa_recap: scope = company_id; period = date (weekly: ISO week, e.g. 2026-W51)
--   weekly_report_email: scope = user_id; period = Monday of the reported week
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that uses it:
--   mysql -h <host> -u <user> -p raki_dev < migrations/025_cron_run.sql
-- Idempotent. Without this table the cron scripts send on every call, as before.
CREATE TABLE IF NOT EXISTS `cron_run` (
  `job`        VARCHAR(60)  NOT NULL,
  `scope`      VARCHAR(100) NOT NULL,
  `period`     VARCHAR(20)  NOT NULL,
  `claimed_at` DATETIME     NOT NULL,
  PRIMARY KEY (`job`, `scope`, `period`),
  KEY `idx_cron_run_claimed` (`claimed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
