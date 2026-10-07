-- Phase 6A-3: who looked at their demo, and follow-ups.
--   first_viewed_at / last_viewed_at / view_count / view_days   from the demo's beacon, pulled by "Sync views"
--   views_json       per day: views, pages seen, clicks (WhatsApp, call, directions, menu)
--   followups_sent   how many follow-up messages went out after the first pitch
-- Nothing about the visitor is kept: no IP address, no cookie, no browser details.
-- Safe to run more than once: MariaDB skips a column that is already there. No information_schema lookup.

ALTER TABLE `prospects`
  ADD COLUMN IF NOT EXISTS `first_viewed_at` DATETIME NULL AFTER `sent_count`,
  ADD COLUMN IF NOT EXISTS `last_viewed_at`  DATETIME NULL AFTER `first_viewed_at`,
  ADD COLUMN IF NOT EXISTS `view_count`      INT UNSIGNED NOT NULL DEFAULT 0 AFTER `last_viewed_at`,
  ADD COLUMN IF NOT EXISTS `view_days`       SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `view_count`,
  ADD COLUMN IF NOT EXISTS `views_json`      JSON NULL AFTER `view_days`,
  ADD COLUMN IF NOT EXISTS `followups_sent`  TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `views_json`;
