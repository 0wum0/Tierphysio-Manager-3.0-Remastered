-- Befunde/Röntgenbilder, die der Halter im Anamnesebogen hochlädt (Liste als JSON: file, name, mime, size).
ALTER TABLE `{{prefix}}patient_intake_submissions` ADD COLUMN `documents_json` LONGTEXT NULL;
