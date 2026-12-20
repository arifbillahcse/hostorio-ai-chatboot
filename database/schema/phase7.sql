-- =============================================================================
-- Hostorio AI Chatbot — Phase 7 schema (human agent takeover)
--
-- Application database only.
-- Run: php tools/install.php   (or import here, adjusting the hoai_ prefix)
--
-- Adds the columns Hostorio\Chat\ConversationStore uses to track whether a
-- customer has asked for a human (`needs_human`, `escalated_at`) and whether
-- an agent has actually started replying (`human_takeover`). The distinction
-- matters: ChatEngine keeps answering while a customer is only waiting, and
-- stops generating AI replies entirely the moment an agent takes over, so the
-- assistant and a human never talk over each other in the same thread.
-- =============================================================================

-- No IF NOT EXISTS here: that clause needs MySQL 8.0.29+ / MariaDB 10.5.2+,
-- which shared cPanel hosting cannot be assumed to run. tools/install.php
-- instead tolerates the "duplicate column" error this throws on a re-run.
ALTER TABLE `hoai_conversations`
    ADD COLUMN `needs_human`    TINYINT(1) NOT NULL DEFAULT 0 AFTER `metadata`,
    ADD COLUMN `escalated_at`   DATETIME   NULL            AFTER `needs_human`,
    ADD COLUMN `human_takeover` TINYINT(1) NOT NULL DEFAULT 0 AFTER `escalated_at`;

-- MySQL has no CREATE INDEX IF NOT EXISTS either; tools/install.php tolerates
-- "Duplicate key name" the same way.
CREATE INDEX `idx_needs_human` ON `hoai_conversations` (`needs_human`, `updated_at`);

INSERT INTO `hoai_settings` (`setting_key`, `setting_value`, `updated_at`)
VALUES ('schema_version', '7', UTC_TIMESTAMP())
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`), `updated_at` = UTC_TIMESTAMP();
