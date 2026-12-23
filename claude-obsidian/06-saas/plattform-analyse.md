# Plattform-Analyse: Nutzung & Kunden-Umsatz (seit 2026-12-22)

## Beschreibung
Zwei neue Seiten im SaaS-Admin unter **Analyse** plus „Plattform-Puls" auf dem Dashboard:
- `/admin/analytics` – **Nutzung & Verhalten**: welche Bereiche Praxen/Hundeschulen/Tierhalter nutzen
- `/admin/analytics/umsatz` – **Kunden-Umsatz**: was die Kunden einnehmen (Monate, Saison, Top-Kunden, Volumen)

## Datenquelle Nutzung (Haupt-App)
- `app/Services/UsageTracker.php` – wird in `Application::run()` gestartet (`begin()`), schreibt per
  `register_shutdown_function` **nach** der Antwort. Fehler werden nur geloggt, nie geworfen.
- Kanäle: `web` (Praxis-Web), `praxis_app` (`/api/mobile/*`), `portal_web` (`/portal/*`), `halter_app` (`/api/portal/mobile/*`)
- Token-Zugriffe melden den Nutzer per `UsageTracker::actor()` (MobileApiController::authenticate, OwnerPortalMobileController::guard)
- **Nicht gezählt:** Status ≥ 400, GET-Weiterleitungen, Bilder/Dateien/PDFs/Exporte, Cron, Login/Logout,
  öffentliche Buchung/Anmeldung, Hintergrund-Polling (Nachrichten-Leiste, Feedback-Verlauf, Mahnwesen-Hinweis, Benachrichtigungen),
  Anfragen ohne Präfix oder ohne angemeldeten Nutzer
- Pfad → Bereich: Tabelle in `UsageTracker::staffArea()` bzw. Portal-Map in `classify()`. Bezeichnungen/Gruppen/Zielgruppe
  stehen in `PlatformAnalyticsService::AREAS` (SaaS) – **neuen Bereich immer an beiden Stellen ergänzen.**
- Tabellen (zentral, ohne Präfix, legen sich selbst an bei Fehler 1146):
  - `platform_usage_daily (tenant_prefix, day, channel, area, kind[view|action], user_hash, hits)`
  - `platform_usage_hours (tenant_prefix, day, hour, channel, hits)`
- `user_hash` = erste 16 Zeichen von HMAC-SHA256(APP_KEY, Präfix|Rolle|ID) – pseudonym, keine IP, keine Inhalte
- Aufbewahrung: Zeilen älter als 13 Monate werden zufällig (1/2000 Anfragen) gelöscht

## Wer war online (`/admin/online`, seit 2026-12-23)
- Zentrale Tabelle `platform_usage_sessions (tenant_prefix, channel, started_at, last_at)`, legt sich selbst an; nur Praxis/Hundeschule (`web`, `praxis_app`), keine Tierhalter, keine Person, keine IP.
- Neue Sitzung nach 15 Minuten ohne gezählte Aktion (`UsageTracker::SESSION_GAP`); Hintergrund-Abrufe zählen nicht. Zeiten in Europe/Berlin. Aufbewahrung 13 Monate.
- Für die Zeit davor zeigt die Seite stundengenaue Werte aus `platform_usage_hours` („ca.“).
- TODO: Online-Zeiten in AVV/Datenschutzerklärung mit nennen (bei Einzelpraxen personenbeziehbar).

## Datenquelle Umsatz (SaaS liest Kunden-Tabellen)
- `saas-platform/app/Services/PlatformAnalyticsService.php` liest je Kunde (`tenants.db_name` = Präfix) nur Monatssummen:
  `{prefix}invoices` (Rechnungsdatum, brutto, ohne draft/cancelled/cancellation; bezahlt = status paid nach paid_at),
  `{prefix}appointments` (ohne abgesagte, bis heute), `{prefix}patients.created_at`
- Kundenart aus `{prefix}settings.practice_type` (trainer → Hundeschule)
- **Widerspruch je Kunde:** Einstellung `platform_analytics_optout = 1` → Kunde fehlt in allen Umsatz-/Volumenzahlen.
  Schalter in der Praxis-App: Einstellungen → Datenschutz → „Plattform-Auswertung durch TheraPano".
  Die Nutzungszählung ist davon getrennt (Betrieb/Weiterentwicklung).
- Ergebnisse 15 Min. im Cache `saas-platform/storage/cache/analytics/*.json`; `?refresh=1` rechnet neu.

## Kennzahlen
Nutzung: Aufrufe, Aktionen, aktive Nutzer, aktive Kunden, DAU/WAU/MAU, Bindung (DAU/MAU), Tagesverlauf je Kanal,
Kanäle, meistgenutzte Bereiche mit Reichweite (% der passenden aktiven Kunden) und Trend, „kaum genutzt" (< 25 % Reichweite),
Heatmap Wochentag × Stunde, Praxis vs. Hundeschule, Portal-Bereiche, Abwanderungs-Warnung (14 Tage inaktiv / nie aktiv /
Nutzung −50 %), Tabelle je Kunde.
Umsatz: 12 Monate + Vorjahresvergleich, dieser Monat, Bezahlquote, Rechnungen, Ø Rechnung, Ø je Kunde, Termine, neue Patienten,
starke/schwache Monate, Saison-Index (Ø je Kunde je Kalendermonat, 100 = Durchschnitt), Top 10 mit Verlauf, Top Praxen,
Top Hundeschulen, stärkstes Wachstum, Praxis vs. Hundeschule, Plattform-Volumen.

## Design
- Neue Schicht `saas-platform/public/css/admin-luxe.css` (lädt nach admin-premium/admin-pro): Karten, Tabellen, Buttons,
  Seitenleiste, Kopfzeile, Verlaufshintergrund + Bausteine `lx-*` (hero, kpi, card, bar, heat, table, spark, season …).
- Twig-Makros `templates/admin/analytics/_lx.twig` (trend, eur, n, spark, typ).
- Seiten mit `.lx-hero` blenden den grauen Seitentitel aus. Menü markiert die aktive Seite per Skript (längster Pfad).

## Wichtige Regeln
- Nie einzelne Rechnungen/Patienten/Halter in der SaaS-Analyse lesen – nur Summen.
- Tracker darf keine Anfrage stören (alles in try/catch, Schreiben erst beim Shutdown).
- Kundennamen nicht in claude-obsidian oder Commits schreiben.

## TODOs
- [ ] AGB/AVV/Datenschutzerklärung um die Textbausteine ergänzen (Entwurf im Chat vom 22.12.2026, rechtlich prüfen lassen)
- [ ] Nach 2–4 Wochen Live-Daten: Bereichs-Zuordnung prüfen („Sonstiges" klein halten)
- [ ] Ideen: Onboarding-Trichter, Kohorten, In-App-NPS, Suchen ohne Treffer, Fehler-/Langsam-Seiten, App-Versionen, Upgrade-Kandidaten

## Verlinkungen
- [[saas-admin-erweiterte-funktionen]] · [[saas-platform-overview]] · [[../10-bugs/known-bugs]]
