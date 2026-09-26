-- =====================================================================
-- Website Factory — 002_theme_presets.sql
-- User-saved theme presets ("Save as Preset" in the Design tab).
-- System presets stay as files in themes/{name}/tokens.json.
-- Run once in phpMyAdmin after 001_initial.sql. Safe to re-run.
-- =====================================================================

SET NAMES utf8mb4;
USE `website_factory`;

CREATE TABLE IF NOT EXISTS `theme_presets` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`           VARCHAR(100) NOT NULL,
  `slug`           VARCHAR(100) NOT NULL,
  `base_preset`    VARCHAR(40)  NOT NULL COMMENT 'System preset it was built on, e.g. modern',
  `theme_json`     JSON         NOT NULL COMMENT 'choices, colors, overrides, custom_css (same shape as sites.theme_json)',
  `settings_json`  JSON         NULL     COMMENT 'Header/footer/site-element defaults (Phase 3B)',
  `source_site_id` INT UNSIGNED NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_theme_presets_slug` (`slug`),
  KEY `idx_theme_presets_source_site` (`source_site_id`),
  CONSTRAINT `fk_theme_presets_site` FOREIGN KEY (`source_site_id`) REFERENCES `sites` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
