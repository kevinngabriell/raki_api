-- Offline POS sync (docs: raki-dashboard docs/pos-offline-mode-requirements.md §2.1, §2.2, §3b).
-- Additive only. Run once per RAKI schema (raki_dev first, then raki):
--   mysql -h <host> -u <user> -p raki_dev < migrations/010_pos_offline_sync.sql

-- §2.1 Client-generated UUID per sale. A retry with the same id returns the saved sale instead of
-- inserting it again. NULL for sales that never went through the offline queue (UNIQUE allows many NULLs).
ALTER TABLE `transaction`
  ADD COLUMN `client_transaction_id` varchar(36) DEFAULT NULL,
  ADD COLUMN `synced_at` datetime DEFAULT NULL,
  ADD COLUMN `sync_diff_amount` int DEFAULT NULL;

ALTER TABLE `transaction`
  ADD UNIQUE KEY `uq_transaction_client_id` (`company_id`, `client_transaction_id`);
`