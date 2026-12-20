-- A3-024 / B12: read state per user for notifications meant for everyone of a company (app_notification.user_id IS NULL).
-- Until now one user's "mark as read" cleared the badge for everybody; now each user has their own row here. Notifications
-- addressed to one user (user_id set) keep using app_notification.is_read.
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that uses it:
--   mysql -h <host> -u <user> -p raki_dev < migrations/024_notification_read.sql
-- Idempotent. Without this table the feed falls back to the old shared is_read.
-- The columns copy app_notification's charset/collation so the join between the two tables never hits "illegal mix of collations".
SET @coll = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_notification' AND COLUMN_NAME = 'notification_id');
SET @chs = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_notification' AND COLUMN_NAME = 'notification_id');
SET @sql = CONCAT('CREATE TABLE IF NOT EXISTS `app_notification_read` (
  `notification_id` VARCHAR(64)  CHARACTER SET ', @chs, ' COLLATE ', @coll, ' NOT NULL,
  `username`        VARCHAR(190) CHARACTER SET ', @chs, ' COLLATE ', @coll, ' NOT NULL,
  `read_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`notification_id`, `username`),
  KEY `idx_notif_read_user` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=', @chs, ' COLLATE=', @coll);
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;
