-- Phase 6A-1: prospecting. Businesses found outside (CSV / Excel now, Google Places later) are
-- scored, moved through a pipeline and — only when Won — become a client.
--   prospects              one business; separate from `clients` (a row there is made on Won) and
--                          from `leads` (enquiries from a site's own forms)
--   prospect_events        its timeline
--   prospect_suppressions  SHA-256 of the phone / place id of businesses that said "do not contact"
--                          and were deleted — so a later import cannot bring them back as new
--   app_settings           settings of the admin panel (score weights, category keywords ...)
-- Safe to run more than once (CREATE TABLE IF NOT EXISTS; no information_schema lookup).

CREATE TABLE IF NOT EXISTS `prospects` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `source`          VARCHAR(20)  NOT NULL DEFAULT 'csv' COMMENT 'csv | places | manual',
  `source_ref`      VARCHAR(150) NULL COMMENT 'file name / search',
  `place_id`        VARCHAR(120) NULL,
  `name`            VARCHAR(200) NOT NULL,
  `name_key`        VARCHAR(190) NOT NULL COMMENT 'normalised name|city, for dedupe',
  `category`        VARCHAR(150) NULL,
  `phone`           VARCHAR(30)  NULL,
  `phone_key`       VARCHAR(15)  NULL COMMENT 'digits without country code, for dedupe',
  `whatsapp`        VARCHAR(30)  NULL,
  `address`         VARCHAR(500) NULL,
  `city`            VARCHAR(100) NULL,
  `state`           VARCHAR(100) NULL,
  `country`         CHAR(2)      NOT NULL DEFAULT 'IN',
  `pincode`         VARCHAR(12)  NULL,
  `lat`             DECIMAL(10,7) NULL,
  `lng`             DECIMAL(10,7) NULL,
  `rating`          DECIMAL(2,1) NULL,
  `review_count`    INT UNSIGNED NULL,
  `website`         VARCHAR(500) NULL,
  `maps_url`        VARCHAR(600) NULL,
  `closed`          TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'permanently closed',
  `score`           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `score_label`     ENUM('hot','warm','cold','no_contact','excluded') NOT NULL DEFAULT 'cold',
  `score_json`      JSON         NULL COMMENT 'how the score was reached',
  `blueprint_key`   VARCHAR(40)  NULL COMMENT 'file:clinic | db:5 | NULL = no blueprint',
  `blueprint_manual` TINYINT(1)  NOT NULL DEFAULT 0,
  `stage`           ENUM('new','demo_ready','sent','viewed','replied','meeting','won','lost','dnc') NOT NULL DEFAULT 'new',
  `stage_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes`           TEXT         NULL,
  `next_followup`   DATE         NULL,
  `site_id`         INT UNSIGNED NULL COMMENT 'its demo site (6A-2)',
  `client_id`       INT UNSIGNED NULL COMMENT 'set when Won',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_prospects_place` (`place_id`),
  KEY `idx_prospects_phone` (`phone_key`),
  KEY `idx_prospects_name` (`name_key`),
  KEY `idx_prospects_stage` (`stage`, `stage_at`),
  KEY `idx_prospects_score` (`score_label`, `score`),
  KEY `idx_prospects_city` (`city`),
  KEY `idx_prospects_followup` (`next_followup`),
  CONSTRAINT `fk_prospects_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_prospects_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prospect_events` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `prospect_id` INT UNSIGNED NOT NULL,
  `type`        VARCHAR(30)  NOT NULL COMMENT 'imported | updated | stage | note | followup | ...',
  `detail`      VARCHAR(500) NULL,
  `meta_json`   JSON         NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_prospect_events` (`prospect_id`, `created_at`),
  CONSTRAINT `fk_prospect_events` FOREIGN KEY (`prospect_id`) REFERENCES `prospects` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `prospect_suppressions` (
  `key_hash`   CHAR(64) NOT NULL COMMENT 'SHA-256 of "phone:<digits>" or "place:<id>" — no name, no number',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`key_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `app_settings` (
  `name`       VARCHAR(60) NOT NULL,
  `value_json` JSON        NULL,
  `updated_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
