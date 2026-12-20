-- A3-048: names of categories and packages must be unique. The API checks it in PHP before inserting (and answers 409 when this index
-- refuses a race), but without an index two requests at the same moment can both pass the check.
--
-- Run on the RAKI schema (raki_dev first):
--   mysql -h <host> -u <user> -p raki_dev < migrations/018_unique_names.sql
--
-- Check first, both must return no rows (otherwise rename the duplicates, the ALTER would fail). Production on 2026-12-20: no rows.
--   SELECT category_name, COUNT(*) FROM category_menu GROUP BY category_name HAVING COUNT(*) > 1;
--   SELECT package_name, COUNT(*) FROM package GROUP BY package_name HAVING COUNT(*) > 1;
--
-- menu.menu_name is NOT included: production holds 3 repeated names (two "(harga lama)" menus and one active/inactive pair),
-- so that index needs a decision on which to rename, see KEPUTUSAN_CODE_REVIEW.md.
ALTER TABLE `category_menu` ADD UNIQUE KEY `uq_category_menu_name` (`category_name`);
ALTER TABLE `package` ADD UNIQUE KEY `uq_package_name` (`package_name`);
