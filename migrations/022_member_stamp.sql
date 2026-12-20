-- A2-031: stamp loyalty. A sale can carry the member whose card was scanned; the stamp is a member_point_ledger row.
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that reads/writes these:
--   mysql -h <host> -u <user> -p raki_dev < migrations/022_member_stamp.sql
--
-- Not idempotent (ALTER ADD): run once. Existing rows stay valid (member_user_id is NULL = no member).
ALTER TABLE `transaction`
  ADD COLUMN `member_user_id` VARCHAR(64) NULL,
  ADD KEY `idx_txn_member` (`member_user_id`);

-- One earn row and one void-reversal per sale, enforced by the database as a backstop to the NOT EXISTS in core/Stamp.php.
-- Pre-check in production first; it must return 0 rows or the ALTER fails:
--   SELECT type, reference_type, reference_id, COUNT(*) FROM member_point_ledger
--   WHERE reference_id IS NOT NULL GROUP BY type, reference_type, reference_id HAVING COUNT(*) > 1;
ALTER TABLE `member_point_ledger`
  ADD UNIQUE KEY `uq_ledger_ref` (`reference_type`, `reference_id`, `type`);
