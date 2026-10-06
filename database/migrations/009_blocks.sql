-- Phase 7A-2: saved blocks and global blocks (both tables exist since 001, unused until now).
--   saved_blocks.custom_css      the section's own CSS travels with the block
--   saved_blocks.source_site_id  the site the block was saved from (no FK: the block stays when the site is deleted)
--   global_blocks.custom_css     same, for a block shared by several pages of one site
-- Safe to run more than once: MariaDB skips a column that is already there (ADD COLUMN IF NOT EXISTS).
-- (No information_schema lookup here on purpose — those queries have crashed this MariaDB before.)

ALTER TABLE `saved_blocks`
  ADD COLUMN IF NOT EXISTS `custom_css`     TEXT         NULL AFTER `style_json`,
  ADD COLUMN IF NOT EXISTS `source_site_id` INT UNSIGNED NULL AFTER `custom_css`;

ALTER TABLE `global_blocks`
  ADD COLUMN IF NOT EXISTS `custom_css` TEXT NULL AFTER `style_json`;
