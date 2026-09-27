-- =====================================================================
-- Website Factory — 005_exports.sql   (Phase 5A: exporter + versions)
--  * exports: history of static exports (folder + ZIP + check report), one "Live" per site
--  * site_versions: index for listing (the table itself exists since 001)
-- Run in phpMyAdmin after 004. Safe to re-run.
-- =====================================================================

SET NAMES utf8mb4;
USE `website_factory`;

CREATE TABLE IF NOT EXISTS `exports` (
  `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `site_id`     INT UNSIGNED  NOT NULL,
  `version_id`  INT UNSIGNED  NULL COMMENT 'site_versions snapshot taken with this export',
  `stamp`       VARCHAR(20)   NOT NULL COMMENT 'YYYYMMDD-HHMM(SS)',
  `folder`      VARCHAR(255)  NOT NULL COMMENT 'exports/{slug}/{stamp}/site',
  `zip_file`    VARCHAR(255)  NOT NULL COMMENT 'exports/{slug}/{slug}-{stamp}.zip',
  `zip_bytes`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `file_count`  INT UNSIGNED  NOT NULL DEFAULT 0,
  `page_count`  INT UNSIGNED  NOT NULL DEFAULT 0,
  `base_path`   VARCHAR(100)  NOT NULL DEFAULT '/',
  `status`      ENUM('ok','warnings','errors') NOT NULL DEFAULT 'ok',
  `report_json` JSON          NULL,
  `is_live`     TINYINT(1)    NOT NULL DEFAULT 0 COMMENT 'pinned: never auto-deleted; one per site',
  `created_by`  INT UNSIGNED  NULL,
  `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_exports_site_created` (`site_id`, `created_at`),
  CONSTRAINT `fk_exports_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_exports_version` FOREIGN KEY (`version_id`) REFERENCES `site_versions` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_exports_admin` FOREIGN KEY (`created_by`) REFERENCES `admins` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- site_versions: list newest first per site
SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_versions' AND INDEX_NAME = 'idx_site_versions_site_no') = 0,
    'ALTER TABLE `site_versions` ADD KEY `idx_site_versions_site_no` (`site_id`, `version_no`)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
