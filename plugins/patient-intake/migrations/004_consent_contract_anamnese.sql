-- Nachweis Datenschutz-Kenntnisnahme + Behandlungsvertrag, Kurz-Anamnese.
-- Einzelne ALTER-Statements (idempotent über Errno-Tolerance 1060), siehe Migration 003.
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `privacy_accepted_at`  DATETIME NULL DEFAULT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `privacy_version`      VARCHAR(20) NOT NULL DEFAULT '';
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `contract_accepted_at` DATETIME NULL DEFAULT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `contract_version`     VARCHAR(20) NOT NULL DEFAULT '';
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `health_conditions`    TEXT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `medication`           TEXT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `allergies`            TEXT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `surgeries`            TEXT NULL;
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `vet_name`             VARCHAR(200) NOT NULL DEFAULT '';
