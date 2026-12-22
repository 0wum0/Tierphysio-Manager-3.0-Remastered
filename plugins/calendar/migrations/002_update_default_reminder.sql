-- Spalte reminder_minutes zur appointments-Tabelle hinzufügen
ALTER TABLE `appointments` 
ADD COLUMN IF NOT EXISTS `reminder_minutes` SMALLINT UNSIGNED NULL DEFAULT 1440 COMMENT 'Erinnerung in Minuten vor Termin (15, 30, 60, 120, 1440)';

-- Früher stand hier zusätzlich ein Daten-UPDATE (reminder_minutes 60 → 1440). Weil diese Datei bei
-- jeder Anfrage erneut ausgeführt wurde, setzte es von Praxen gewählte 1-Stunden-Erinnerungen immer
-- wieder auf 24 Stunden zurück. Die einmalige Umstellung erledigt Kern-Migration 045 (versioniert).
-- Plugin-Migrationen enthalten deshalb nur noch additive Strukturänderungen.
