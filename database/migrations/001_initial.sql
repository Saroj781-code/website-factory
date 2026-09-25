-- =====================================================================
-- Website Factory — 001_initial.sql
-- Creates the database and every table the project needs.
-- Run once in phpMyAdmin (Import tab, or paste into the SQL tab).
-- Safe to re-run: CREATE ... IF NOT EXISTS everywhere.
-- Works on MySQL 8 and MariaDB 10.4+ (XAMPP).
-- =====================================================================

SET NAMES utf8mb4;

CREATE DATABASE IF NOT EXISTS `website_factory`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `website_factory`;

-- ---------------------------------------------------------------------
-- Admin auth
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admins` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(100) NOT NULL,
  `email`         VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `last_login_at` DATETIME     NULL,
  `last_login_ip` VARCHAR(45)  NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_admins_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip`           VARCHAR(45)  NOT NULL,
  `email`        VARCHAR(190) NOT NULL DEFAULT '',
  `success`      TINYINT(1)   NOT NULL DEFAULT 0,
  `attempted_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_ip` (`ip`, `attempted_at`),
  KEY `idx_login_attempts_email` (`email`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Clients & sites
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `clients` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(150) NOT NULL,
  `business_name` VARCHAR(150) NULL,
  `phone`         VARCHAR(20)  NOT NULL,
  `alt_phone`     VARCHAR(20)  NULL,
  `email`         VARCHAR(190) NULL,
  `city`          VARCHAR(100) NULL,
  `address`       VARCHAR(500) NULL,
  `gst_no`        VARCHAR(20)  NULL,
  `notes`         TEXT         NULL,
  `archived_at`   DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_clients_name` (`name`),
  KEY `idx_clients_business_name` (`business_name`),
  KEY `idx_clients_phone` (`phone`),
  KEY `idx_clients_city` (`city`),
  KEY `idx_clients_archived` (`archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- business_type / website_type are VARCHAR (validated in PHP) so new types
-- don't need a migration. package / status are fixed ENUMs.
CREATE TABLE IF NOT EXISTS `sites` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `client_id`     INT UNSIGNED NOT NULL,
  `name`          VARCHAR(150) NOT NULL,
  `slug`          VARCHAR(100) NOT NULL,
  `business_type` VARCHAR(30)  NOT NULL,
  `website_type`  VARCHAR(30)  NOT NULL,
  `package`       ENUM('basic','standard','premium') NOT NULL DEFAULT 'basic',
  `status`        ENUM('draft','demo','live','suspended') NOT NULL DEFAULT 'draft',
  `domain`        VARCHAR(190) NULL,
  `preview_slug`  VARCHAR(40)  NULL,
  `theme_json`    JSON         NULL,
  `settings_json` JSON         NULL,
  `archived_at`   DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `published_at`  DATETIME     NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sites_slug` (`slug`),
  UNIQUE KEY `uq_sites_preview_slug` (`preview_slug`),
  KEY `idx_sites_client` (`client_id`),
  KEY `idx_sites_status` (`status`),
  KEY `idx_sites_business_type` (`business_type`),
  KEY `idx_sites_domain` (`domain`),
  KEY `idx_sites_archived` (`archived_at`),
  KEY `idx_sites_created` (`created_at`),
  CONSTRAINT `fk_sites_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `site_info` (
  `site_id`       INT UNSIGNED  NOT NULL,
  `logo`          VARCHAR(255)  NULL,
  `favicon`       VARCHAR(255)  NULL,
  `tagline`       VARCHAR(255)  NULL,
  `phones_json`   JSON          NULL,
  `whatsapp`      VARCHAR(20)   NULL,
  `email`         VARCHAR(190)  NULL,
  `address`       TEXT          NULL,
  `map_url`       VARCHAR(1000) NULL,
  `lat`           DECIMAL(10,7) NULL,
  `lng`           DECIMAL(10,7) NULL,
  `hours_json`    JSON          NULL,
  `social_json`   JSON          NULL,
  `branches_json` JSON          NULL,
  `updated_at`    DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`site_id`),
  CONSTRAINT `fk_site_info_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Site content: pages, blocks, sections
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `pages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`    INT UNSIGNED NOT NULL,
  `slug`       VARCHAR(100) NOT NULL,
  `title`      VARCHAR(200) NOT NULL,
  `type`       ENUM('normal','legal','collection-detail') NOT NULL DEFAULT 'normal',
  `in_menu`    TINYINT(1)   NOT NULL DEFAULT 1,
  `sort`       INT          NOT NULL DEFAULT 0,
  `seo_json`   JSON         NULL,
  `status`     ENUM('draft','published','hidden') NOT NULL DEFAULT 'published',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pages_site_slug` (`site_id`, `slug`),
  KEY `idx_pages_site_sort` (`site_id`, `sort`),
  KEY `idx_pages_status` (`status`),
  CONSTRAINT `fk_pages_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shared blocks for one site (header, footer, CTA strip) reused across pages.
CREATE TABLE IF NOT EXISTS `global_blocks` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`      INT UNSIGNED NOT NULL,
  `name`         VARCHAR(100) NOT NULL,
  `type`         VARCHAR(60)  NOT NULL,
  `variant`      VARCHAR(60)  NULL,
  `content_json` JSON         NULL,
  `style_json`   JSON         NULL,
  `is_enabled`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_global_blocks_site_type` (`site_id`, `type`),
  CONSTRAINT `fk_global_blocks_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sections` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `page_id`         INT UNSIGNED NOT NULL,
  `type`            VARCHAR(60)  NOT NULL,
  `variant`         VARCHAR(60)  NULL,
  `sort`            INT          NOT NULL DEFAULT 0,
  `is_enabled`      TINYINT(1)   NOT NULL DEFAULT 1,
  `visibility`      ENUM('all','desktop','mobile') NOT NULL DEFAULT 'all',
  `content_json`    JSON         NULL,
  `style_json`      JSON         NULL,
  `custom_css`      TEXT         NULL,
  `global_block_id` INT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sections_page_sort` (`page_id`, `sort`),
  KEY `idx_sections_type` (`type`),
  KEY `idx_sections_global_block` (`global_block_id`),
  CONSTRAINT `fk_sections_page` FOREIGN KEY (`page_id`) REFERENCES `pages` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sections_global_block` FOREIGN KEY (`global_block_id`) REFERENCES `global_blocks` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Media & collection items (menu, services, products, plans ...)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `media` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`    INT UNSIGNED NOT NULL,
  `filename`   VARCHAR(255) NOT NULL COMMENT 'Original upload name',
  `path`       VARCHAR(255) NOT NULL COMMENT 'Stored path relative to uploads/',
  `mime`       VARCHAR(100) NOT NULL,
  `size`       INT UNSIGNED NOT NULL DEFAULT 0,
  `width`      INT UNSIGNED NULL,
  `height`     INT UNSIGNED NULL,
  `alt`        VARCHAR(255) NULL,
  `folder`     VARCHAR(100) NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_media_site_folder` (`site_id`, `folder`),
  CONSTRAINT `fk_media_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `item_categories` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`     INT UNSIGNED NOT NULL,
  `parent_id`   INT UNSIGNED NULL,
  `type`        VARCHAR(40)  NOT NULL DEFAULT 'general' COMMENT 'Item type this category groups',
  `name`        VARCHAR(150) NOT NULL,
  `slug`        VARCHAR(150) NOT NULL,
  `description` TEXT         NULL,
  `sort`        INT          NOT NULL DEFAULT 0,
  `status`      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_item_categories_slug` (`site_id`, `type`, `slug`),
  KEY `idx_item_categories_site_sort` (`site_id`, `sort`),
  KEY `idx_item_categories_parent` (`parent_id`),
  KEY `idx_item_categories_status` (`status`),
  CONSTRAINT `fk_item_categories_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_item_categories_parent` FOREIGN KEY (`parent_id`) REFERENCES `item_categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `items` (
  `id`             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `site_id`        INT UNSIGNED  NOT NULL,
  `type`           VARCHAR(40)   NOT NULL COMMENT 'menu_item, service, product, plan, property ...',
  `category_id`    INT UNSIGNED  NULL,
  `name`           VARCHAR(200)  NOT NULL,
  `slug`           VARCHAR(200)  NOT NULL,
  `description`    TEXT          NULL,
  `price`          DECIMAL(12,2) NULL,
  `discount_price` DECIMAL(12,2) NULL,
  `sku`            VARCHAR(60)   NULL,
  `image_id`       INT UNSIGNED  NULL,
  `cta_json`       JSON          NULL,
  `extra_json`     JSON          NULL,
  `is_featured`    TINYINT(1)    NOT NULL DEFAULT 0,
  `status`         ENUM('active','inactive','draft') NOT NULL DEFAULT 'active',
  `sort`           INT           NOT NULL DEFAULT 0,
  `created_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_items_slug` (`site_id`, `type`, `slug`),
  KEY `idx_items_site_type_sort` (`site_id`, `type`, `sort`),
  KEY `idx_items_category` (`category_id`),
  KEY `idx_items_image` (`image_id`),
  KEY `idx_items_status` (`status`),
  KEY `idx_items_featured` (`is_featured`),
  CONSTRAINT `fk_items_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_items_category` FOREIGN KEY (`category_id`) REFERENCES `item_categories` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_items_image` FOREIGN KEY (`image_id`) REFERENCES `media` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Forms, leads, click tracking
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `forms` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`       INT UNSIGNED NOT NULL,
  `name`          VARCHAR(100) NOT NULL,
  `fields_json`   JSON         NULL,
  `settings_json` JSON         NULL COMMENT 'Notify email/WhatsApp, success message ...',
  `is_active`     TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_forms_site` (`site_id`),
  CONSTRAINT `fk_forms_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `leads` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`     INT UNSIGNED NOT NULL,
  `form_id`     INT UNSIGNED NULL,
  `name`        VARCHAR(150) NULL,
  `phone`       VARCHAR(20)  NULL,
  `email`       VARCHAR(190) NULL,
  `data_json`   JSON         NULL,
  `source_page` VARCHAR(255) NULL,
  `ip`          VARCHAR(45)  NULL,
  `user_agent`  VARCHAR(255) NULL,
  `status`      ENUM('new','contacted','converted','closed','spam') NOT NULL DEFAULT 'new',
  `note`        TEXT         NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_leads_site_status` (`site_id`, `status`),
  KEY `idx_leads_form` (`form_id`),
  KEY `idx_leads_created` (`created_at`),
  CONSTRAINT `fk_leads_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_leads_form` FOREIGN KEY (`form_id`) REFERENCES `forms` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `click_events` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`    INT UNSIGNED NOT NULL,
  `type`       VARCHAR(30)  NOT NULL COMMENT 'call, whatsapp, map, email, cta ...',
  `page`       VARCHAR(255) NULL,
  `label`      VARCHAR(150) NULL,
  `ip_hash`    CHAR(64)     NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_click_events_site_created` (`site_id`, `created_at`),
  KEY `idx_click_events_site_type` (`site_id`, `type`),
  CONSTRAINT `fk_click_events_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Library: presets & saved blocks (global, not tied to a site)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `presets` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `business_type` VARCHAR(30)  NOT NULL,
  `name`          VARCHAR(100) NOT NULL,
  `description`   VARCHAR(255) NULL,
  `data_json`     JSON         NULL,
  `is_default`    TINYINT(1)   NOT NULL DEFAULT 0,
  `sort`          INT          NOT NULL DEFAULT 0,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_presets_business_sort` (`business_type`, `sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `saved_blocks` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(100) NOT NULL,
  `section_type`  VARCHAR(60)  NOT NULL,
  `variant`       VARCHAR(60)  NULL,
  `business_type` VARCHAR(30)  NULL,
  `content_json`  JSON         NULL,
  `style_json`    JSON         NULL,
  `thumbnail`     VARCHAR(255) NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_saved_blocks_type` (`section_type`),
  KEY `idx_saved_blocks_business` (`business_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Versions & redirects
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_versions` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `site_id`       INT UNSIGNED NOT NULL,
  `version_no`    INT UNSIGNED NOT NULL,
  `snapshot_json` JSON         NOT NULL,
  `note`          VARCHAR(255) NULL,
  `created_by`    INT UNSIGNED NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_site_versions_no` (`site_id`, `version_no`),
  KEY `idx_site_versions_created_by` (`created_by`),
  CONSTRAINT `fk_site_versions_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_site_versions_admin` FOREIGN KEY (`created_by`) REFERENCES `admins` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `redirects` (
  `id`         INT UNSIGNED      NOT NULL AUTO_INCREMENT,
  `site_id`    INT UNSIGNED      NOT NULL,
  `from_path`  VARCHAR(255)      NOT NULL,
  `to_path`    VARCHAR(255)      NOT NULL,
  `code`       SMALLINT UNSIGNED NOT NULL DEFAULT 301 COMMENT '301 or 302',
  `hits`       INT UNSIGNED      NOT NULL DEFAULT 0,
  `created_at` DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_redirects_from` (`site_id`, `from_path`),
  CONSTRAINT `fk_redirects_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Money: quotations, invoices, payments, renewals
-- RESTRICT on client/site so financial history can't be deleted by accident
-- (archive the client/site instead).
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `quotations` (
  `id`         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `quote_no`   VARCHAR(30)   NOT NULL,
  `client_id`  INT UNSIGNED  NOT NULL,
  `site_id`    INT UNSIGNED  NULL,
  `items_json` JSON          NULL,
  `subtotal`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `tax`        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status`     ENUM('draft','sent','accepted','rejected','expired') NOT NULL DEFAULT 'draft',
  `valid_till` DATE          NULL,
  `note`       TEXT          NULL,
  `created_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_quotations_no` (`quote_no`),
  KEY `idx_quotations_client` (`client_id`),
  KEY `idx_quotations_site` (`site_id`),
  KEY `idx_quotations_status` (`status`),
  CONSTRAINT `fk_quotations_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_quotations_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `invoices` (
  `id`           INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `invoice_no`   VARCHAR(30)   NOT NULL,
  `client_id`    INT UNSIGNED  NOT NULL,
  `site_id`      INT UNSIGNED  NULL,
  `quotation_id` INT UNSIGNED  NULL,
  `items_json`   JSON          NULL,
  `subtotal`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `tax`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total`        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status`       ENUM('draft','unpaid','partial','paid','cancelled') NOT NULL DEFAULT 'unpaid',
  `issued_at`    DATE          NULL,
  `due_at`       DATE          NULL,
  `note`         TEXT          NULL,
  `created_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoices_no` (`invoice_no`),
  KEY `idx_invoices_client` (`client_id`),
  KEY `idx_invoices_site` (`site_id`),
  KEY `idx_invoices_quotation` (`quotation_id`),
  KEY `idx_invoices_status` (`status`),
  CONSTRAINT `fk_invoices_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_invoices_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_invoices_quotation` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `payments` (
  `id`         INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `site_id`    INT UNSIGNED  NULL,
  `client_id`  INT UNSIGNED  NOT NULL,
  `invoice_id` INT UNSIGNED  NULL,
  `amount`     DECIMAL(12,2) NOT NULL,
  `type`       ENUM('website','domain','renewal','addon','change') NOT NULL,
  `method`     VARCHAR(30)   NULL COMMENT 'cash, upi, bank, cheque, card',
  `date`       DATE          NOT NULL,
  `status`     ENUM('pending','received','failed','refunded') NOT NULL DEFAULT 'received',
  `reference`  VARCHAR(100)  NULL,
  `note`       TEXT          NULL,
  `created_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_payments_site` (`site_id`),
  KEY `idx_payments_client` (`client_id`),
  KEY `idx_payments_invoice` (`invoice_id`),
  KEY `idx_payments_status` (`status`),
  KEY `idx_payments_date` (`date`),
  CONSTRAINT `fk_payments_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_client` FOREIGN KEY (`client_id`) REFERENCES `clients` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `invoices` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `renewals` (
  `id`               INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `site_id`          INT UNSIGNED     NOT NULL,
  `domain_expiry`    DATE             NULL,
  `hosting_expiry`   DATE             NULL,
  `amount`           DECIMAL(12,2)    NULL,
  `reminder_stage`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = none sent, 1 = 30 days, 2 = 7 days, 3 = expired ...',
  `last_reminded_at` DATETIME         NULL,
  `status`           ENUM('active','due','renewed','expired','cancelled') NOT NULL DEFAULT 'active',
  `note`             TEXT             NULL,
  `created_at`       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`       DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_renewals_site` (`site_id`),
  KEY `idx_renewals_status` (`status`),
  KEY `idx_renewals_domain_expiry` (`domain_expiry`),
  KEY `idx_renewals_hosting_expiry` (`hosting_expiry`),
  CONSTRAINT `fk_renewals_site` FOREIGN KEY (`site_id`) REFERENCES `sites` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
