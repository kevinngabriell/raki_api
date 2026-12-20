-- A3-030 / B15: royalty rules become a history, and a wrong payment is voided instead of deleted.
--   * finance_royalty_rule: one row per (company, effective_from). Existing rows get effective_from = 2000-01-01, so every past
--     month keeps the rule it was always computed with. A new rule applies from its effective_from (first day of a month) on.
--   * finance_royalty_payment: voided_at / voided_by. Voided rows stay for the audit trail and are ignored by every sum.
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that uses it:
--   php scripts/migrate.php raki migrations/026_royalty_history.sql
-- Not idempotent: run once. Rollback: see the bottom.
ALTER TABLE `finance_royalty_rule`
  ADD COLUMN `effective_from` DATE NOT NULL DEFAULT '2000-01-01' AFTER `company_id`,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`company_id`, `effective_from`);

ALTER TABLE `finance_royalty_payment`
  ADD COLUMN `voided_at` DATETIME NULL AFTER `created_at`,
  ADD COLUMN `voided_by` VARCHAR(50) NULL AFTER `voided_at`;

-- Rollback (only while every company still has a single rule row):
--   ALTER TABLE finance_royalty_rule DROP PRIMARY KEY, ADD PRIMARY KEY (company_id), DROP COLUMN effective_from;
--   ALTER TABLE finance_royalty_payment DROP COLUMN voided_by, DROP COLUMN voided_at;
