-- A2-029: refund per item. A refund with items gives the cups back: bonus cups, session stock and cup reports
-- read transaction_detail.quantity minus the sum of this table (transaction/lib.php trxNetQty).
--
-- Run on the RAKI schema (raki_dev first), AFTER 019:
--   mysql -h <host> -u <user> -p raki_dev < migrations/021_transaction_refund_item.sql
-- Additive (CREATE TABLE IF NOT EXISTS). Deploy order: migration first, then code (cup queries read this table).
--
-- One row per refunded detail row. Refunding a package line writes one row per row of that line (same quantity).
CREATE TABLE IF NOT EXISTS `transaction_refund_item` (
  `refund_item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `refund_id`      VARCHAR(64)     NOT NULL,
  `transaction_id` VARCHAR(64)     NOT NULL,
  `detail_id`      VARCHAR(64)     NOT NULL,
  `quantity`       INT             NOT NULL,
  PRIMARY KEY (`refund_item_id`),
  KEY `idx_refund_item_detail` (`detail_id`),
  KEY `idx_refund_item_refund` (`refund_id`),
  KEY `idx_refund_item_txn` (`transaction_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
