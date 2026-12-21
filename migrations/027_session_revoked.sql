-- D1-006: logout ends the session on the server, not only on the device. One row per logged-out session (`sid` claim of the
-- token); other devices of the same user keep working. scripts/purge.php deletes rows older than any session can live.
--
-- Run on the RAKI schema (raki_dev first):
--   php scripts/migrate.php raki migrations/027_session_revoked.sql
-- Idempotent. Without this table logout only clears the device, as before (and the API logs it).
CREATE TABLE IF NOT EXISTS `session_revoked` (
  `sid`        VARCHAR(64)  NOT NULL,
  `username`   VARCHAR(100) NOT NULL,
  `revoked_at` DATETIME     NOT NULL,
  PRIMARY KEY (`sid`),
  KEY `idx_session_revoked_at` (`revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
