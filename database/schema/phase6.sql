-- =============================================================================
-- Hostorio AI Chatbot — Phase 6 schema (conversation visitor metadata)
--
-- Application database only.
-- Run: php tools/install.php   (or import here, adjusting the hoai_ prefix)
--
-- Adds the `metadata` column that Hostorio\Chat\ConversationStore::
-- setVisitorMetadata() has always written to (pre-chat form name/email/
-- department). It was missing from phase5.sql — every write to it failed
-- silently, which is also why some conversations show 0 messages: the
-- exception was swallowed by the caller and discarded the whole turn's
-- persistence, not just the metadata.
-- =============================================================================

-- No IF NOT EXISTS here: that clause needs MySQL 8.0.29+ / MariaDB 10.5.2+,
-- which shared cPanel hosting cannot be assumed to run. tools/install.php
-- instead tolerates the "duplicate column" error this throws on a re-run.
ALTER TABLE `hoai_conversations`
    ADD COLUMN `metadata` JSON NULL AFTER `total_cost_usd`;

INSERT INTO `hoai_settings` (`setting_key`, `setting_value`, `updated_at`)
VALUES ('schema_version', '6', UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = UTC_TIMESTAMP();
