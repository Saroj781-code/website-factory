-- Phase 5B-1: SEO
--   * items.seo_json  SEO title / description / noindex of an item's detail page
-- Site-level SEO lives in sites.settings_json → seo, page-level in pages.seo_json (both exist).
-- Redirect columns: see 007_redirects_columns.sql (the `redirects` table itself is from 001).
-- Safe to run more than once.

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'seo_json') = 0,
    'ALTER TABLE `items` ADD COLUMN `seo_json` JSON NULL AFTER `extra_json`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
