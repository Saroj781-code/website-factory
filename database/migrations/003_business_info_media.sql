-- =====================================================================
-- Website Factory — 003_business_info_media.sql   (Phase 4A)
--  * site_info: city, pincode, dark logo, holiday mode
--  * media: kind, WebP variants, content hash, updated_at
--  * social links move from footer settings (settings_json) to site_info.social_json
-- Run in phpMyAdmin after 002. Safe to re-run: every change checks first.
-- Works on MySQL 8 and MariaDB (no ADD COLUMN IF NOT EXISTS needed).
-- =====================================================================

SET NAMES utf8mb4;
USE `website_factory`;

-- Helper pattern: run an ALTER only when the column / index is missing.

-- site_info.city
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_info' AND COLUMN_NAME = 'city') = 0,
    'ALTER TABLE `site_info` ADD COLUMN `city` VARCHAR(100) NULL AFTER `address`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- site_info.pincode
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_info' AND COLUMN_NAME = 'pincode') = 0,
    'ALTER TABLE `site_info` ADD COLUMN `pincode` VARCHAR(10) NULL AFTER `city`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- site_info.logo_dark
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_info' AND COLUMN_NAME = 'logo_dark') = 0,
    'ALTER TABLE `site_info` ADD COLUMN `logo_dark` VARCHAR(255) NULL AFTER `logo`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- site_info.holiday_json  ({"on": true, "message": "...", "until": "2026-10-05"})
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_info' AND COLUMN_NAME = 'holiday_json') = 0,
    'ALTER TABLE `site_info` ADD COLUMN `holiday_json` JSON NULL AFTER `hours_json`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- media.kind  (image | svg; video later)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND COLUMN_NAME = 'kind') = 0,
    'ALTER TABLE `media` ADD COLUMN `kind` VARCHAR(20) NOT NULL DEFAULT ''image'' AFTER `site_id`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- media.variants_json  ([{"w": 400, "path": "uploads/site-3/2026/09/ab12-400.webp", "size": 12345}, ...])
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND COLUMN_NAME = 'variants_json') = 0,
    'ALTER TABLE `media` ADD COLUMN `variants_json` JSON NULL AFTER `height`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- media.hash  (sha1 of the uploaded bytes, to spot duplicates)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND COLUMN_NAME = 'hash') = 0,
    'ALTER TABLE `media` ADD COLUMN `hash` CHAR(40) NULL AFTER `variants_json`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- media.updated_at  (cache-busting after crop / replace)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND COLUMN_NAME = 'updated_at') = 0,
    'ALTER TABLE `media` ADD COLUMN `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- index media(site_id, hash)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media' AND INDEX_NAME = 'idx_media_site_hash') = 0,
    'ALTER TABLE `media` ADD KEY `idx_media_site_hash` (`site_id`, `hash`)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Social links: copy from footer settings into site_info (only where site_info has none yet).
UPDATE `site_info` i
  JOIN `sites` s ON s.id = i.site_id
   SET i.social_json = JSON_EXTRACT(s.settings_json, '$.footer.settings.social')
 WHERE (i.social_json IS NULL OR JSON_LENGTH(i.social_json) = 0)
   AND s.settings_json IS NOT NULL
   AND JSON_EXTRACT(s.settings_json, '$.footer.settings.social') IS NOT NULL
   AND JSON_LENGTH(JSON_EXTRACT(s.settings_json, '$.footer.settings.social')) > 0;
