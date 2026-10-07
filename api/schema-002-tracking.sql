-- Website Factory API app — demo view tracking (Phase 6A-3). Run in the API database, after schema.sql.
-- Safe to run again.
--
-- One row per event a demo page reports: it was opened, or a button on it was pressed.
-- Deliberately nothing about the visitor: no IP address, no cookie, no browser details.
-- The admin's "Sync views" reads these rows and then deletes them here.

CREATE TABLE IF NOT EXISTS `demo_events` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code`       CHAR(10)    NOT NULL COMMENT 'the demo link code (?r=<code>-<tag>)',
  `event`      ENUM('view','click') NOT NULL,
  `target`     VARCHAR(20) NULL COMMENT 'click: whatsapp | call | directions | menu',
  `page`       VARCHAR(80) NULL COMMENT 'which page of the demo: "home", "privacy-policy", "menu/paneer-tikka" ...',
  `created_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_demo_events_code` (`code`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
