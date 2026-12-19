-- Jalankan di schema RAKI (raki_dev dulu, lalu raki):
--   mysql -h <host> -u <user> -p raki_dev < migrations/015_audit_and_quarantine.sql
-- Additive only.

-- A2-002 / A2-029: jejak audit untuk hapus/ubah transaksi. DELETE transaksi menulis baris di sini DI DALAM transaksi DB
-- yang sama; kalau tabel ini belum ada, DELETE ditolak (500) supaya tidak ada penghapusan tanpa jejak.
CREATE TABLE IF NOT EXISTS transaction_audit (
  audit_id       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  transaction_id VARCHAR(64)     NOT NULL,
  company_id     VARCHAR(64)     NULL,
  action         VARCHAR(16)     NOT NULL,            -- delete | update
  actor          VARCHAR(100)    NOT NULL,
  actor_role     VARCHAR(64)     NULL,
  reason         VARCHAR(255)    NULL,
  total_amount   BIGINT          NULL,
  snapshot       LONGTEXT        NOT NULL,            -- JSON: header, detail, payment, promo, voucher sebelum perubahan
  created_at     DATETIME        NOT NULL,
  PRIMARY KEY (audit_id),
  KEY idx_txn_audit_txn (transaction_id),
  KEY idx_txn_audit_company (company_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A2-007: penjualan offline yang ditolak server (voucher tidak valid, terlalu lama, ...) disimpan utuh di sini supaya
-- uang yang sudah diterima kasir bisa direkonsiliasi manual. Satu baris per (company, client_transaction_id).
CREATE TABLE IF NOT EXISTS pos_sync_rejected (
  reject_id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_transaction_id VARCHAR(64)     NULL,
  company_id            VARCHAR(64)     NULL,
  username              VARCHAR(100)    NULL,
  payload               LONGTEXT        NOT NULL,
  reason                VARCHAR(255)    NOT NULL,
  attempts              INT UNSIGNED    NOT NULL DEFAULT 1,
  resolved_at           DATETIME        NULL,
  resolved_by           VARCHAR(100)    NULL,
  created_at            DATETIME        NOT NULL,
  last_seen_at          DATETIME        NOT NULL,
  PRIMARY KEY (reject_id),
  UNIQUE KEY uq_pos_sync_rejected (company_id, client_transaction_id),
  KEY idx_pos_sync_rejected_open (resolved_at, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
