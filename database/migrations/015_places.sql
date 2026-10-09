-- Phase 6A-5: Google Places search (24-hour cache, monthly call counter), expiry of Google data,
-- website check. Safe to run more than once (IF NOT EXISTS; no information_schema lookup).

CREATE TABLE IF NOT EXISTS `places_searches` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `query_hash`   CHAR(64)     NOT NULL COMMENT 'SHA-256 of the normalised search',
  `params_json`  JSON         NOT NULL,
  `results_json` MEDIUMTEXT   NULL COMMENT 'emptied 24 hours after the search',
  `result_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `calls`        TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_places_searches_hash` (`query_hash`, `created_at`),
  KEY `idx_places_searches_day` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `places_usage` (
  `month` CHAR(7)      NOT NULL COMMENT 'YYYY-MM',
  `calls` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `prospects`
  ADD COLUMN IF NOT EXISTS `google_fetched_at`  DATETIME     NULL AFTER `source_ref`,
  ADD COLUMN IF NOT EXISTS `own_fields`         VARCHAR(200) NULL COMMENT 'fields edited or confirmed by hand: never expire, never cleared' AFTER `google_fetched_at`,
  ADD COLUMN IF NOT EXISTS `website_status`     VARCHAR(20)  NULL COMMENT 'ok | no_https | broken' AFTER `website`,
  ADD COLUMN IF NOT EXISTS `website_checked_at` DATETIME     NULL AFTER `website_status`;
