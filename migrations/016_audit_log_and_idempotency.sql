-- Jalankan di schema RAKI (raki_dev dulu, lalu raki):
--   mysql -h <host> -u <user> -p raki_dev < migrations/016_audit_log_and_idempotency.sql
-- Additive only (CREATE TABLE IF NOT EXISTS). Kode tetap jalan tanpa tabel ini; fitur terkait dilewati dan dicatat di error log.

-- A1-027: jejak audit untuk aksi sensitif (persetujuan/penolakan akun, kode perusahaan, reset password, ubah profil,
-- bonus, setoran, dsb.). Dipakai lewat core/Audit.php. Password/OTP/token tidak pernah ditulis (direduksi di helper).
CREATE TABLE IF NOT EXISTS audit_log (
  audit_id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  KEY idx_audit_target (target_type, target_id),
  KEY idx_audit_actor (actor_username, created_at),
  KEY idx_audit_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
