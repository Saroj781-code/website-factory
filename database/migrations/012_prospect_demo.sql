-- Phase 6A-2: a prospect's demo site and the pitch sent for it.
--   demo_code        in the demo link: …/{slug}/?r=<code> (views are counted in 6A-3)
--   demo_expires_at  30 days after the demo was made; expired demos are listed for removal from the server
--   sent_at          when the first pitch was opened in WhatsApp (daily counter, follow-ups)
--   sent_count       how many pitch / follow-up messages were opened for it
-- Safe to run more than once: MariaDB skips a column that is already there. No information_schema lookup.

ALTER TABLE `prospects`
  ADD COLUMN IF NOT EXISTS `demo_code`       CHAR(10) NULL AFTER `site_id`,
  ADD COLUMN IF NOT EXISTS `demo_expires_at` DATETIME NULL AFTER `demo_code`,
  ADD COLUMN IF NOT EXISTS `sent_at`         DATETIME NULL AFTER `demo_expires_at`,
  ADD COLUMN IF NOT EXISTS `sent_count`      SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `sent_at`;
