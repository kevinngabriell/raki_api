-- A3-048: names of menus, categories and packages must be unique. The API checks it in PHP before inserting (and answers 409 when this
-- index refuses a race), but without an index two requests at the same moment can both pass the check.
--
-- Run on the RAKI schema (raki_dev first), once:
--   php scripts/migrate.php raki migrations/018_unique_names.sql
--
-- Menus that share a name are renamed first: the one that is not archived, active and newest keeps the name, the others get
-- " (lama)" (then " (lama 2)", ...). Sales rows point at menu_id, so they stay with the same menu and reports show the new name.
--
-- Category and package names are not renamed. Check first, both must return no rows, or the ALTER for that table fails:
--   SELECT category_name, COUNT(*) FROM category_menu GROUP BY category_name HAVING COUNT(*) > 1;
--   SELECT package_name, COUNT(*) FROM package GROUP BY package_name HAVING COUNT(*) > 1;
UPDATE `menu` m
JOIN (
  SELECT menu_id, ROW_NUMBER() OVER (PARTITION BY menu_name ORDER BY is_archived, is_active DESC, created_at DESC, menu_id) AS rn
  FROM `menu`
) d ON d.menu_id = m.menu_id
SET m.menu_name = CONCAT(m.menu_name, IF(d.rn = 2, ' (lama)', CONCAT(' (lama ', d.rn - 1, ')')))
WHERE d.rn > 1;

ALTER TABLE `menu` ADD UNIQUE KEY `uq_menu_name` (`menu_name`);
ALTER TABLE `category_menu` ADD UNIQUE KEY `uq_category_menu_name` (`category_name`);
ALTER TABLE `package` ADD UNIQUE KEY `uq_package_name` (`package_name`);
