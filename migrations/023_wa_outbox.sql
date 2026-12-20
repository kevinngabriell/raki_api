-- A2-038 / A3-019: WhatsApp outbox. A message is saved here inside the request and sent by scripts/wa_outbox.php (cron, every minute), so a slow or
-- down WAHA no longer holds a PHP worker and a failed send is retried instead of lost.
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that writes to it:
--   mysql -h <host> -u <user> -p raki_dev < migrations/023_wa_outbox.sql
-- Then add the cron entry (see scripts/wa_outbox.php). Idempotent (IF NOT EXISTS).
-- Without this table the code falls back to sending right after the response, as before.
CREATE TABLE IF NOT EXISTS `wa_outbox` (
  `outbox_id`       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`      VARCHAR(64)  NULL,
  `kind`            VARCHAR(40)  NOT NULL,
  `chat_id`         VARCHAR(64)  NOT NULL,
  `message`         TEXT         NOT NULL,
  `dedupe_key`      VARCHAR(100) NULL,
  `status`          ENUM('pending','sending','sent','failed') NOT NULL DEFAULT 'pending',
  `attempts`        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `next_attempt_at` DATETIME     NOT NULL,
  `locked_at`       DATETIME     NULL,
  `last_error`      VARCHAR(255) NULL,
  `created_at`      DATETIME     NOT NULL,
  `sent_at`         DATETIME     NULL,
  PRIMARY KEY (`outbox_id`),
  UNIQUE KEY `uq_wa_outbox_dedupe` (`dedupe_key`),
  KEY `idx_wa_outbox_due` (`status`, `next_attempt_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
