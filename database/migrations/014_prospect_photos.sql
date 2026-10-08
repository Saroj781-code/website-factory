-- Phase 6A-4: quick-add prospects (field / referral / social) with photos of the shop front,
-- visiting card or board. The files are in uploads/_prospects/{id}/ and are shown only to the admin.
-- Safe to run more than once.
ALTER TABLE `prospects`
  ADD COLUMN IF NOT EXISTS `photos_json` JSON NULL COMMENT 'file names in uploads/_prospects/{id}/' AFTER `notes`;
