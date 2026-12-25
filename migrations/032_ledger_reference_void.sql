-- A2-031 / B8 follow-up: a voided or refunded sale takes its stamp back. core/Stamp.php (stampReverse) writes the reversal
-- with type='adjustment' and reference_type='transaction_void'. That value was missing from member_point_ledger.reference_type,
-- so under STRICT mode the reversal INSERT failed and the void/refund of a stamped sale failed with it.
-- Widening only: existing rows and values are unchanged. Run once on raki_dev, then on production.
ALTER TABLE `member_point_ledger`
  MODIFY COLUMN `reference_type` ENUM('transaction','redemption','manual','transaction_void') NOT NULL;
