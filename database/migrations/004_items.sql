-- =====================================================================
-- Website Factory — 004_items.sql   (Phase 4B: items manager)
--  * items.status: active / hidden / out_of_stock   (inactive, draft → hidden)
--  * items.short_description, items.images_json
--  * index (site_id, type, status, sort)
-- Run in phpMyAdmin after 003. Safe to re-run: every change checks first.
-- =====================================================================

SET NAMES utf8mb4;
USE `website_factory`;

-- 1) Widen the ENUM so old and new values can coexist, map old values, then narrow it.
SET @sql = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'status') NOT LIKE '%out_of_stock%',
    'ALTER TABLE `items` MODIFY `status` ENUM(''active'',''inactive'',''draft'',''hidden'',''out_of_stock'') NOT NULL DEFAULT ''active''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE `items` SET `status` = 'hidden' WHERE `status` IN ('inactive', 'draft');

SET @sql = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'status') LIKE '%inactive%',
    'ALTER TABLE `items` MODIFY `status` ENUM(''active'',''hidden'',''out_of_stock'') NOT NULL DEFAULT ''active''', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) items.short_description (description stays the long, richtext one)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'short_description') = 0,
    'ALTER TABLE `items` ADD COLUMN `short_description` VARCHAR(300) NULL AFTER `slug`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) items.images_json  (["media:12", "media:15", "https://…"]; the first one is also kept in image_id)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'images_json') = 0,
    'ALTER TABLE `items` ADD COLUMN `images_json` JSON NULL AFTER `image_id`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4) index for the admin list and the renderer
SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND INDEX_NAME = 'idx_items_site_type_status_sort') = 0,
    'ALTER TABLE `items` ADD KEY `idx_items_site_type_status_sort` (`site_id`, `type`, `status`, `sort`)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
