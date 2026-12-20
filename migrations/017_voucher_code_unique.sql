-- A2-040: a voucher code can exist only once. The API already checks both tables before inserting; this index closes the race
-- between two admins creating the same code at the same moment (the API answers 409 on error 1062).
--
-- Run on the RAKI schema (raki_dev first):
--   mysql -h <host> -u <user> -p raki_dev < migrations/017_voucher_code_unique.sql
--
-- Check first, it must return no rows (otherwise merge or rename those vouchers, the ALTER would fail):
--   SELECT voucher_code, COUNT(*) FROM voucher GROUP BY voucher_code HAVING COUNT(*) > 1;
ALTER TABLE `voucher` ADD UNIQUE KEY `uq_voucher_code` (`voucher_code`);
