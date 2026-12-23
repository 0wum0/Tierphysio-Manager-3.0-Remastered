-- ────────────────────────────────────────────────────────────────
-- Migration 012: Tierarzt-Preise + Tarife aktivieren, Connect einschalten
-- Vorgabe des Inhabers (23.12.2026). Läuft einmal; Preise werden nur gesetzt,
-- solange noch keiner eingetragen ist (spätere Änderungen bleiben erhalten).
-- Die Praxisart Tierarzt wird NICHT freigeschaltet (Knopf „Freischalten“).
-- ────────────────────────────────────────────────────────────────
UPDATE `plans` SET `price_month` = 49.00,  `price_year` = 490.00,  `description` = 'Für Tierarztpraxen – bis 4 Benutzer.'  WHERE `slug` = 'tierarzt_basic' AND `price_month` = 0;
UPDATE `plans` SET `price_month` = 89.00,  `price_year` = 890.00,  `description` = 'Für Tierarztpraxen – bis 6 Benutzer.'  WHERE `slug` = 'tierarzt_pro'   AND `price_month` = 0;
UPDATE `plans` SET `price_month` = 129.00, `price_year` = 1290.00, `description` = 'Für Tierkliniken – bis 20 Benutzer.'   WHERE `slug` = 'tierarzt_ultra' AND `price_month` = 0;
UPDATE `plans` SET `is_active` = 1 WHERE `slug` IN ('tierarzt_basic','tierarzt_pro','tierarzt_ultra','connect_partner');
UPDATE `saas_feature_flags` SET `global_enabled` = 1 WHERE `feature_key` = 'connect';
INSERT INTO `saas_settings` (`key`, `value`) VALUES ('release_practice_connect_partner', '1')
    ON DUPLICATE KEY UPDATE `value` = '1';
