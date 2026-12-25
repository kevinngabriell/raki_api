-- D2-025: bahan bought and counted in kg or liter must take fractions (2.5 kg). Quantities become DECIMAL(12,3):
-- up to 3 decimals, 9 whole digits, the same as the API validation in supply/lib.php (supplyQtyNormalize).
-- pcs-based bahan keep whole numbers (enforced by the API, not by the column).
--
-- Run on the RAKI schema (raki_dev first), BEFORE deploying the code that writes these:
--   SHOW COLUMNS FROM supply_order_detail LIKE 'qty';   -- check the current type and NULL/DEFAULT first
--   mysql -h <host> -u <user> -p raki_dev < migrations/031_supply_decimal_qty.sql
--
-- Not idempotent in the sense that re-running it is harmless (MODIFY to the same type), but run it once.
-- Widening only: no existing value changes. supply_order_detail was not defined in this repo; if its qty has a DEFAULT,
-- add the same DEFAULT to the MODIFY below.

ALTER TABLE `supply_stock_count_item`
  MODIFY COLUMN `qty` DECIMAL(12,3) NOT NULL;

ALTER TABLE `supply_order_detail`
  MODIFY COLUMN `qty` DECIMAL(12,3) NOT NULL;
