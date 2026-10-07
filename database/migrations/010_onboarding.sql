-- Phase 7B: client onboarding links.
-- One row per link sent to a client. The link itself is a signed token (see includes/Onboarding.php);
-- what the client fills in lives in the separate api/ app until "Sync" copies it into data_json.
-- Safe to run more than once (CREATE TABLE IF NOT EXISTS; no information_schema lookup).

CREATE TABLE IF NOT EXISTS `onboarding_links` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`       INT UNSIGNED NOT NULL,
  `token_id`      CHAR(32)     NOT NULL,
  `fields_json`   JSON         NULL COMMENT 'Parts of the form that were asked for',
  `expires_at`    DATETIME     NOT NULL,
  `status`        ENUM('sent','submitted','synced','applied','cancelled') NOT NULL DEFAULT 'sent',
  `data_json`     JSON         NULL COMMENT 'What the client sent, after Sync',
  `submitted_at`  DATETIME     NULL,
  `synced_at`     DATETIME     NULL,
  `applied_at`    DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_onboarding_token` (`token_id`),
  KEY `idx_onboarding_site` (`site_id`),
  CONSTRAINT `fk_onboarding_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
