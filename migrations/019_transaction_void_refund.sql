-- A2-029 / B4: void dan refund transaksi. Rancangan: docs/DESIGN_VOID_REFUND.md.
--
-- Run on the RAKI schema (raki_dev first):
--   mysql -h <host> -u <user> -p raki_dev < migrations/019_transaction_void_refund.sql
--
-- URUTAN DEPLOY: jalankan migrasi INI DULU, baru deploy kode. Query laporan sekarang memakai `status = 'completed'`,
-- jadi kode baru tanpa kolom ini akan error. Kolom baru punya default, jadi kode lama tetap jalan setelah migrasi.
--
-- Tidak idempoten (ALTER ADD COLUMN): jalankan sekali. Bila sudah pernah, MySQL menolak dengan "Duplicate column name".
ALTER TABLE `transaction`
  ADD COLUMN `status` ENUM('completed','voided') NOT NULL DEFAULT 'completed',
  ADD COLUMN `voided_at` DATETIME NULL,
  ADD COLUMN `voided_by` VARCHAR(100) NULL,
  ADD COLUMN `void_reason` VARCHAR(255) NULL,
  ADD KEY `idx_txn_company_status_date` (`company_id`, `status`, `transaction_date`);

CREATE TABLE IF NOT EXISTS `transaction_refund` (
  `refund_id`      VARCHAR(64)  NOT NULL,
  `transaction_id` VARCHAR(64)  NOT NULL,
  `company_id`     VARCHAR(64)  NOT NULL,
  `refund_date`    DATE         NOT NULL,
  `amount`         BIGINT       NOT NULL,
  `method`         VARCHAR(32)  NOT NULL,
  `reason`         VARCHAR(255) NOT NULL,
  `items`          JSON         NULL,
  `created_by`     VARCHAR(100) NOT NULL,
  `created_at`     DATETIME     NOT NULL,
  PRIMARY KEY (`refund_id`),
  KEY `idx_refund_txn` (`transaction_id`),
  KEY `idx_refund_company_date` (`company_id`, `refund_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
