-- Offline POS stock (docs: raki-dashboard docs/pos-offline-mode-requirements.md §2.6, §4 nomor 4).
-- Additive only. Run once per RAKI schema (raki_dev first, then raki):
--   mysql -h <host> -u <user> -p raki_dev < migrations/011_pos_stock_overrun.sql

-- An offline sale is never refused for stock. When it uses up more of its session's stock than the
-- session has (work_session_stock), it is saved with stock_overrun = 1 so it can be reconciled.
-- Existing rows default to 0 (no overrun).
ALTER TABLE `transaction`
  ADD COLUMN `stock_overrun` tinyint(1) NOT NULL DEFAULT 0;
