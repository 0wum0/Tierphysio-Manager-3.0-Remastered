-- Migration 074: Anhänge (Bilder, Dokumente) in Support-Chat-Antworten
ALTER TABLE `feedback_replies` ADD COLUMN `attachment_path` VARCHAR(255) DEFAULT NULL;
ALTER TABLE `feedback_replies` ADD COLUMN `attachment_name` VARCHAR(255) DEFAULT NULL;
ALTER TABLE `feedback_replies` ADD COLUMN `attachment_mime` VARCHAR(100) DEFAULT NULL;
ALTER TABLE `feedback_replies` ADD COLUMN `attachment_size` INT UNSIGNED DEFAULT NULL;
