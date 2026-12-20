-- Jalankan di schema MOVIRA CORE (movira_core_dev dulu, lalu movira_core):
--   mysql -h <host> -u <user> -p movira_core_dev < migrations/020_audit_log_movira.sql
-- Additive only (CREATE TABLE IF NOT EXISTS).
--
-- A1-027: jejak audit Raki dikirim ke database Movira (bersama log_request), bukan lagi ke schema `raki`.
-- Tabel dipakai bersama app Movira lain, jadi tiap baris membawa app_id; skrip retensi Raki (scripts/purge.php) hanya menghapus
-- baris dengan app_id Raki yang lebih tua dari 90 hari. Namanya sengaja `app_audit_log` supaya tidak bentrok dengan `audit_log`
-- milik app lain. Password/OTP/token tidak pernah ditulis (direduksi di core/Audit.php).
-- Kode jatuh kembali ke error log kalau tabel ini belum ada (aksi yang diaudit tetap jalan).
CREATE TABLE IF NOT EXISTS app_audit_log (
  audit_id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  app_id           VARCHAR(50)     NOT NULL,
  actor_username   VARCHAR(100)    NULL,
  actor_role       VARCHAR(64)     NULL,
  actor_company_id VARCHAR(64)     NULL,
  action           VARCHAR(64)     NOT NULL,
  target_type      VARCHAR(48)     NOT NULL,
  target_id        VARCHAR(100)    NULL,
  before_json      MEDIUMTEXT      NULL,
  after_json       MEDIUMTEXT      NULL,
  note             VARCHAR(255)    NULL,
  ip_address       VARCHAR(45)     NULL,
  request_id       VARCHAR(36)     NULL,
  created_at       DATETIME(3)     NOT NULL,
  PRIMARY KEY (audit_id),
  KEY idx_app_audit_retention (app_id, created_at),
  KEY idx_app_audit_target (app_id, target_type, target_id),
  KEY idx_app_audit_actor (app_id, actor_username, created_at),
  KEY idx_app_audit_action (app_id, action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Opsional, sekali jalan: pindahkan baris lama dari raki.audit_log (migrasi 016) ke tabel baru. Cek jumlahnya dulu.
--   INSERT INTO app_audit_log
--     (app_id, actor_username, actor_role, actor_company_id, action, target_type, target_id, before_json, after_json, note, ip_address, request_id, created_at)
--   SELECT '06660e87-37e7-491b-92c3-c772130eb57c', actor_username, actor_role, actor_company_id, action, target_type, target_id,
--          before_json, after_json, note, ip_address, request_id, created_at
--   FROM raki.audit_log;
-- Setelah itu `raki.audit_log` tidak ditulis lagi; skrip retensi tetap membersihkannya (>90 hari) sampai tabelnya di-DROP.
