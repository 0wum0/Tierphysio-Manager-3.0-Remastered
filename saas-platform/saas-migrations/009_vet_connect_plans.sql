-- ────────────────────────────────────────────────────────────────
-- Migration 009: Tarife für Tierärzte + Connect-Partner (Masterplan Phase 3)
-- Additiv + idempotent. ALLES INAKTIV: neue Tarife is_active=0, neue
-- Feature-Schalter global_enabled=0, Praxisarten nicht freigeschaltet.
-- Bestehende Tarife/Limits/Kunden werden nicht verändert – einzige Ausnahme:
-- der (global ausgeschaltete) Schlüssel "connect" wird in alle regulären
-- Tarife aufgenommen (Entscheidung Inhaber: Connect in allen Tarifen kostenlos).
-- Preise der neuen Tarife sind 0,00 und MÜSSEN vor der Freischaltung im
-- SaaS-Admin festgelegt werden (werden hier bewusst nicht erfunden).
-- ────────────────────────────────────────────────────────────────

-- 1. Tarif-Eigenschaften
ALTER TABLE `plans` ADD COLUMN `practice_type` VARCHAR(30) NULL DEFAULT NULL;
ALTER TABLE `plans` ADD COLUMN `enforce_user_limit` TINYINT(1) NOT NULL DEFAULT 0;

-- 2. Neue Feature-Schalter (global AUS bis zur fachlichen Abnahme)
INSERT IGNORE INTO `saas_feature_flags` (`feature_key`, `label`, `description`, `required_plan`, `global_enabled`) VALUES
('connect',                 'TheraPano Connect',            'Praxisübergreifendes Netzwerk: Verbindungen, Überweisungen, freigegebener Befundaustausch', 'basic', 0),
('tierarzt_records',        'Tierärztliche Akte',           'Anamnese, Befunde, Diagnosen (Praxisart Tierarzt)',                                        'basic', 0),
('tierarzt_vaccinations',   'Impfungen',                    'Impfungen und Erinnerungen (Praxisart Tierarzt)',                                           'basic', 0),
('tierarzt_medications',    'Medikamente & Chargen',        'Arzneimittel-Dokumentation – nur nach fachlich-rechtlicher Prüfung',                       'pro',   0),
('tierarzt_surgery',        'OP & Narkose',                 'OP-/Narkoseprotokolle (Praxisart Tierarzt)',                                               'pro',   0),
('tierarzt_lab',            'Labor & Bildgebung',           'Labor- und Röntgenbefunde (Praxisart Tierarzt)',                                           'pro',   0),
('tierarzt_got_billing',    'GOT-Abrechnung',               'Abrechnung nach amtlichem GOT-Katalog – nur mit geprüftem Import',                         'ultra', 0);

-- 3. Neue Tarife (inaktiv, Preise vor Freischaltung festlegen)
INSERT IGNORE INTO `plans` (`slug`, `name`, `description`, `price_month`, `price_year`, `max_users`, `features`, `is_active`, `sort_order`, `practice_type`, `enforce_user_limit`) VALUES
('tierarzt_basic', 'Tierarzt Basic', 'Für Tierarztpraxen – bis 4 Benutzer. Preis vor Freischaltung festlegen.', 0.00, 0.00, 4,
 '["patients","owners","appointments","calendar","invoices","uploads","notifications","befunde","connect","tierarzt_records","tierarzt_vaccinations"]',
 0, 20, 'tierarzt', 1),
('tierarzt_pro', 'Tierarzt Pro', 'Für Tierarztpraxen – bis 6 Benutzer. Preis vor Freischaltung festlegen.', 0.00, 0.00, 6,
 '["patients","owners","appointments","calendar","invoices","uploads","notifications","befunde","reminders","templates","mobile_api","exports","connect","tierarzt_records","tierarzt_vaccinations","tierarzt_medications","tierarzt_surgery","tierarzt_lab"]',
 0, 21, 'tierarzt', 1),
('tierarzt_ultra', 'Tierarzt Ultra', 'Für Tierkliniken – bis 20 Benutzer. Preis vor Freischaltung festlegen.', 0.00, 0.00, 20,
 '["patients","owners","appointments","calendar","invoices","uploads","notifications","befunde","reminders","templates","mobile_api","exports","dunning","expenses","analytics","connect","tierarzt_records","tierarzt_vaccinations","tierarzt_medications","tierarzt_surgery","tierarzt_lab","tierarzt_got_billing"]',
 0, 22, 'tierarzt', 1),
('connect_partner', 'Connect-Partner', 'Kostenloser Zugang zum TheraPano-Connect-Netzwerk (Überweisungen und freigegebene Befunde) – ohne Praxisverwaltung.', 0.00, 0.00, 2,
 '["connect"]',
 0, 30, 'connect_partner', 1);

-- 4. Connect in alle regulären Tarife (Schlüssel bleibt global AUS, bis Connect abgenommen ist)
UPDATE `plans`
   SET `features` = JSON_ARRAY_APPEND(COALESCE(`features`, JSON_ARRAY()), '$', 'connect')
 WHERE `practice_type` IS NULL
   AND JSON_VALID(COALESCE(`features`, '[]'))
   AND NOT JSON_CONTAINS(COALESCE(`features`, JSON_ARRAY()), '"connect"');

-- 5. Freischaltung neuer Praxisarten (aus)
INSERT IGNORE INTO `saas_settings` (`key`, `value`) VALUES
('release_practice_tierarzt', '0'),
('release_practice_connect_partner', '0');
