-- Phase 5B-1: the `redirects` table from 001 gets what automatic redirects need.
--   kind    page / item: recorded when a slug changes, the target is the row's current address
--           manual: from_path → to_path (a path of the site or a full https:// URL)
--   ref_id  pages.id or items.id (no FK: the redirect is skipped when the row is gone)
--   to_path now NULL-able (page / item redirects compute their target at export time)
-- `code` and `hits` stay unused: static exports forward with a meta-refresh page.
-- Safe to run more than once.

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'redirects' AND COLUMN_NAME = 'kind') = 0,
    'ALTER TABLE `redirects` ADD COLUMN `kind` ENUM(''page'',''item'',''manual'') NOT NULL DEFAULT ''manual'' AFTER `site_id`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'redirects' AND COLUMN_NAME = 'ref_id') = 0,
    'ALTER TABLE `redirects` ADD COLUMN `ref_id` INT UNSIGNED NULL AFTER `kind`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `redirects` MODIFY `to_path` VARCHAR(500) NULL COMMENT 'manual: site path or https:// URL; NULL for page / item';
