-- Website Factory API app — its own database (NOT the admin database).
-- Run once in the API database on the hosting (phpMyAdmin). Safe to run again.

-- What a client has typed / uploaded through an onboarding link.
CREATE TABLE IF NOT EXISTS `submissions` (
  `token_id`     CHAR(32)    NOT NULL,
  `data_json`    JSON        NULL,
  `files_json`   JSON        NULL COMMENT '[{id, kind, name, stored, size, mime, sha256}]',
  `status`       ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
  `ip`           VARCHAR(45) NULL,
  `created_at`   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `submitted_at` DATETIME    NULL,
  PRIMARY KEY (`token_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fixed-window counters: "ip:1.2.3.4:view", "token:abc…:upload" …
CREATE TABLE IF NOT EXISTS `rate_limits` (
  `bucket`     VARCHAR(80)  NOT NULL,
  `hits`       INT UNSIGNED NOT NULL DEFAULT 0,
  `window_end` DATETIME     NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
