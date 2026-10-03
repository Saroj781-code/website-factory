-- Category photo: shown beside a menu item that has no photo of its own
-- (menu section → "Show item photos"). Holds a Media library reference ("media:12").
-- Safe to run more than once.

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'item_categories' AND COLUMN_NAME = 'image') = 0,
    'ALTER TABLE `item_categories` ADD COLUMN `image` VARCHAR(255) NULL AFTER `description`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
