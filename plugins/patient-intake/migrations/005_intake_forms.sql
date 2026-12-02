-- Anamnesebögen: eigene Vorlagen pro Praxis + Antworten der Anmeldung.
-- Einzelne ALTER-Statements (Errno 1060 "Duplicate column" wird toleriert, siehe Migration 003/004).
CREATE TABLE IF NOT EXISTS `{{prefix}}intake_forms` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title`       VARCHAR(150) NOT NULL DEFAULT '',
    `description` VARCHAR(300) NOT NULL DEFAULT '',
    `schema_json` LONGTEXT     NOT NULL,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `form_key`     VARCHAR(40)  NOT NULL DEFAULT '';
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `form_title`   VARCHAR(150) NOT NULL DEFAULT '';
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `answers_json` LONGTEXT NULL;
