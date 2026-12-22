# Masterplan: TheraPano Connect + Tierarztbereich + Self-Healing

## Beschreibung
Umsetzungsplan für den Master-Prompt des Inhabers (2026-12-22): berufsgruppenübergreifendes Netzwerk
„TheraPano Connect", neue Praxisart Tierarzt/Tierklinik, kostenloser Connect-Partnermodus, Besitzerfreigaben,
zentrales Database-Self-Healing. Oberste Regel: **bestehende Kunden, Daten, Abos, APIs dürfen nicht beschädigt werden.**

## Status
- Phase 1 (Bestandsanalyse): **erledigt** 2026-12-22 (dieses Dokument).
- Phase 2 (Praxisart zentral + sicheres Self-Healing + Datenbank-Status): **erledigt** 2026-12-22, Details unten.
- Phase 3 (SaaS-Admin, Tarife, Verkauf, Benutzerlimit): **erledigt** 2026-12-22, Details unten. Alles Neue ist AUS, bis der Inhaber freischaltet.
- Phase 4 (Connect + fallbezogene Halter-Freigabe + PDF-Befundaustausch beidseitig): **erledigt** 2026-12-22, Details unten. Flag `connect` global AUS bis Rechtsprüfung des Freigabetextes.
- Weitere Phasen (Tierarzt-Module, Apps/Abschluss): offen.

### Verbindliche Entscheidungen des Inhabers (Folgeprompt 2026-12-22)
1. Praxisart (auch therapeut↔trainer) ändert **nur der SaaS-Admin** – bei Buchung gesetzt, später nur mit Auswirkungsprüfung + Protokoll. Bestehende Mandanten behalten ihren Typ, keine Datenlöschung.
2. Benutzerlimits nur für neue Tierarzt-Tarife (Basic 4 / Pro 6 / Ultra 20). Bestehende Limits bleiben, niemand wird gesperrt. Connect in allen regulären Tarifen kostenlos; Partner-Rolle separat eingeschränkt.
3. Reihenfolge: Self-Healing/Praxisart → SaaS-Admin/Verkauf/Tarife → Connect inkl. Befundaustausch → Tierarzt-Module → Apps/Abschluss.
4. GOT nur aus amtlicher Quelle (gesetze-im-internet.de/got_2022), versionierter Import mit Validierung; historische Rechnungen unveränderlich. Rezepte/Bescheinigungen/Arzneimittel/Schweigepflicht erst nach fachlich-rechtlicher Prüfung produktiv.
5. Abnahmetest Connect: bestehender Therapie-Basic-Tarif ohne Vollportal + kostenloser Tierarzt-Partner + fiktiver Halter tauschen PDF-Befunde in beide Richtungen nach fallbezogener Freigabe; nach Widerruf alles gesperrt.

## Phase 4 – Ergebnis (2026-12-22): TheraPano Connect
### Grundregel
Ohne Halter-Freigabe sieht die Partnerpraxis nichts (Tiername/Halter geschwärzt, kein Up-/Download). Widerruf, Fallabschluss oder Ende der Verbindung sperren sofort alles – serverseitig, nicht nur in der Oberfläche.

### Datenmodell (zentral in der SaaS-DB, Migration `saas-migrations/010_connect.sql`, zusätzlich Self-Heal über `ConnectService::ensureSchema()`)
- `connect_invites` (Code nur als Hash, 14 Tage, einmalig), `connect_links` (Paar eindeutig, aktiv/beendet)
- `connect_cases` (Fall je Tier, Status awaiting_consent/active/revoked/closed)
- `connect_consents` (Token nur als Hash, 30 Tage, Version `connect-consent-v1`, IP nur gehasht)
- `connect_documents` (nur PDF, Magic-Byte-Prüfung, max. 20 MB, SHA-256, Ablage `storage/connect` mit Deny-.htaccess, Prüfsumme beim Download)
- `connect_audit` (Fall angelegt, Freigabe erteilt/abgelehnt/widerrufen, Upload, Download, Zugriff verweigert)

### Code
- `app/Services/ConnectService.php`, `app/Controllers/ConnectController.php`, Routen `/connect…` (auth + Feature `connect` über `FeatureRouteMap`), öffentlich `/connect-freigabe/{token}` (Halter, CSRF, Bestätigungshaken)
- Templates `templates/connect/*` (Übersicht, Fall anlegen, Fall, Halter-Seite)
- Menü: SmartAdmin-Layout (`storage/themes/smart-tierphysio/layout.twig`, Abschnitt „Netzwerk") + `base.twig`; Praxisart `connect_partner` sieht nur Connect und landet nach dem Login direkt dort
- Mandantenauflösung über `tenants.db_name` = aktueller Präfix; jede Abfrage prüft Fall-Beteiligung (kein IDOR)

### Abnahmetest `p4.js` (lokal, echte Ergebnisse): **42/42**
Therapie-Basic ohne Besitzerportal + kostenloser Tierarzt-Partner + fiktiver Halter: Einladungscode → Verbindung → Fall → Halter-Freigabe → PDF Tierarzt→Therapie und Therapie→Tierarzt (Bytes identisch) → Widerruf sperrt Up-/Download beidseitig und schwärzt wieder; Nicht-PDF abgelehnt; fremder Fall/ohne Login abgewiesen; Hundeschule Basic beidseitig; Verbindung beenden sperrt; Flag aus sperrt Seite + Menü; Halter-Link bleibt für Widerruf erreichbar. Keine JS-Fehler.
Regression: CI 10/10, Provisionierung 7/7, Strip 6/6, Self-Healing 22/22, Webhook 9/9, Praxisart 22/22, Support 19/19, Phase-3 26/26 + 19/19, Hundeschule 8/8, Portal 7/7, Direktnachrichten 7/7, Therapeut 5/5, Smoke 8/9 (bekannt: Testlink `/statistik` existiert nicht).

### Offen aus Phase 4 (vor Freischaltung)
- **Rechtsprüfung** des Freigabetextes (`connect-consent-v1`) und der Halter-Mail; ggf. AV-/Datenweitergabe-Hinweis in den AGB.
- Flag `connect` im SaaS-Admin global einschalten (bzw. je Mandant) erst danach; Connect-Partner-Tarif aktivieren + Praxisart freischalten.
- Später: Verzeichnis/Suche der Partner, Fall-Chat, Benachrichtigung per Mail bei neuem Befund, Portal-Anzeige der Freigaben.

## Phase 3 – Ergebnis (2026-12-22)
### Datenmodell (SaaS-Migration `009_vet_connect_plans.sql`, additiv/idempotent)
- `plans.practice_type` (NULL = regulärer Tarif für Therapie + Hundeschule) und `plans.enforce_user_limit` (0 = wie bisher, kein Limit).
- Neue Tarife, alle **inaktiv, Preis 0 €** (Preis vor Freischaltung setzen!): `tierarzt_basic` (4 Benutzer), `tierarzt_pro` (6), `tierarzt_ultra` (20), `connect_partner` (2 Benutzer, nur `connect`).
- Feature-Flags (alle `global_enabled=0`): `connect`, `tierarzt_records`, `tierarzt_vaccinations`, `tierarzt_medications`, `tierarzt_surgery`, `tierarzt_lab`, `tierarzt_got_billing`. Präfix `tierarzt_`, weil `vet_report` schon die Therapeuten-Funktion „Tierarztberichte“ ist.
- `connect` wird allen regulären Tarifen hinzugefügt (kostenlos, wirkt erst nach globaler Freigabe).
- Schalter `saas_settings.release_practice_tierarzt` / `release_practice_connect_partner` = 0.
### SaaS-Admin / Verkauf
- Abo-Pläne: Block „Freischaltung neuer Praxisarten“ mit Prüfpunkten (Tarif angelegt, aktiv, Preis gesetzt, Hinweis auf fachlich-rechtliche Abnahme). Freischalten nur Superadmin, nur wenn alle Punkte erfüllt sind, mit Audit-Log `plans.practice_release`; Sperren ist immer möglich und lässt bestehende Kunden unverändert.
- Tarif-Editor/Neu: Feld „Für Praxisart“ (gesperrt, solange der Tarif aktive Kunden hat) und „Benutzerlimit verbindlich“. Badges in der Liste. Der Editor schreibt nur Spalten, die es gibt (ältere DBs).
- Registrierung/Startseite zeigen nur buchbare Tarife (`PracticeTypeService::bookablePlans`). Tarife mit Praxisart legen sie fest (kein Auswahlfeld); Direktaufruf/POST bei nicht freigeschalteter Praxisart wird abgewiesen; reguläre Tarife buchen weiter nur therapeut/trainer (Manipulation → therapeut). Auch die Provisionierung prüft die Freischaltung.
- Praxis bearbeiten: ein Tarif, der nicht zur Praxisart passt, wird abgewiesen (nichts gespeichert). Die Auswirkungsprüfung beim Praxisart-Wechsel warnt bei unpassendem Tarif.
- Stripe-Webhooks: Idempotenz pro Ereignis-ID (`saas_webhook_events`, Schlüssel `evt:<id>`), Zeitstempel älter als 10 min wird abgelehnt (Replay), Warnung im Log, wenn kein Webhook-Secret gesetzt ist.
- Provisionierung: Bei Fehlschlag werden jetzt alle Tabellen des (vorher nachweislich freien) Präfixes entfernt; vorher blieben ca. 22 Tabellen liegen.
### Praxis-App
- `FeatureGateService`: `tierarzt_*` nur für Praxisart `tierarzt` (wie `dogschool_*` nur für trainer); `connect*` und `tierarzt_*` nie über den Top-Tarif-Fallback. Neuer Cache-Wert `user_limit` (nur bei `enforce_user_limit=1`), mit Rückfall-Abfrage, falls die Spalte live noch fehlt.
- Benutzerlimit greift nur beim Anlegen (Web-Einstellungen + `POST /api/mobile/benutzer`) und Reaktivieren (API); bestehende Benutzer werden nie gesperrt. Anzeige „x von y Benutzern laut Tarif“ in Einstellungen → Benutzer. API-Antwort 403 `{error}` (Format wie bisher).
### Tests (tatsächliche Ergebnisse, lokal)
- SaaS Tarife/Freischaltung/Registrierung (Browser): 26/26. Praxis-App Limit + Gate (Browser/API): 19/19. Stripe-Webhook: 9/9.
- Regression: CI 10/10, Praxisart 22/22, Self-Healing 22/22 + 19/19, Provisionierung 7/7, SQL-Kommentare 6/6, Hundeschule 8/8 + 7/7, Therapeut-Portal 5/5, Smoke 8/9 (einziger Fehler: Testlink `/statistik` existiert nicht, wie in Phase 2).
- Migration 009 lokal zweimal eingespielt (idempotent). Nicht getestet: Live-DB, echte Stripe-Zustellung.
### Offen aus Phase 3
- Preise der Tierarzt-Tarife festlegen, Tarife aktivieren, dann freischalten (erst nach Phase 4/5 sinnvoll).
- Connect-Partner-Registrierung ohne Zahlung (Preis 0) ist technisch möglich, aber erst nach Phase 4 freischalten.

## Phase 2 – Ergebnis (2026-12-22)
### 2a Praxisart zentral
- `tenants.practice_type` (SaaS-Migration `007_tenants_practice_type.sql`, additiv) + Tabelle `practice_type_changes` (Protokoll). Service `saas-platform/app/Services/PracticeTypeService.php` (TYPES therapeut/trainer/tierarzt/connect_partner, freigegeben nur therapeut/trainer).
- SaaS-Admin Praxis-Detail → Reiter Technik → „Praxisart": Auswirkungsprüfung (zählt Hundeschul-Daten/Tiere, löscht nichts), Pflicht-Begründung + Bestätigung, Audit-Log `tenant.practice_type`, Cache-Invalidierung.
- Praxis-App: Einstellungen zeigen die Praxisart nur noch an (Änderung „über den Support"); `practice_type` aus der Settings-Whitelist entfernt. `FeatureGateService::syncPracticeType()` übernimmt den zentralen Wert; ist er leer, meldet die App ihren lokalen Wert einmalig hoch (Backfill, protokolliert).
- Provisionierung: freies Präfix wird geprüft (`prefixInUse`), sonst hätte ein fehlgeschlagenes Anlegen fremde Tabellen gelöscht; `ensureSchema()` vor der Transaktion (DDL committet implizit).
### 2b Sicheres Self-Healing
- **Gefährliches Verhalten entfernt:** „Reparieren" (SaaS `forceSyncTenant`, Notfall-Reparatur aller Mandanten, Praxis-App `forceSync`) leerte früher die Versionsführung und führte ALLE Migrationen erneut aus – inkl. Daten-UPDATEs (z. B. 045: Termin-Erinnerungen 60 min → 1 Tag). Jetzt: nur ausstehende Migrationen + **rein additive** Ergänzung (CREATE TABLE IF NOT EXISTS, ADD COLUMN/INDEX; nie MODIFY/DROP/FK/Daten).
- Fehlende Spalten aus dem ursprünglichen `CREATE TABLE` werden jetzt ebenfalls ergänzt (vorher nur Spalten aus `ALTER … ADD`).
- **Keine leere Ersatz-DB:** fehlen Kerntabellen (`users`/`settings`) eines Mandanten → Verweigerung + Protokoll „Backup prüfen". Nicht erreichbare DB wird als „nicht erreichbar" erkannt, nicht als Schemafehler.
- **Sperre gegen Parallelität:** `GET_LOCK('tp_schema_'+md5(prefix))` gemeinsam für SaaS und Praxis-App.
- **Protokoll:** Tabelle `schema_repair_log` (SaaS-Migration `008`), Quellen `saas`/`app`, Aktionen migrate/safe_repair/reactive, Status ok/nothing/error/refused, Meldungen ohne Werte/Passwörter (`SchemaRepairLog::clean`).
- **Admin-Seite** `/admin/datenbank` („Datenbank-Status", Menü System): je Mandant Praxisart, Präfix, Zustand, Version + ausstehend, letzte Reparatur; Knöpfe „Migrieren" / „Prüfen & ergänzen" / „Alle ausstehenden nachziehen" (CSRF, Audit-Log); Protokoll der letzten 40 Läufe; ehrlicher Backup-Hinweis (keine eigenen Backups, Hostinger-Backups nicht geprüft).
- **Mitbehobene Alt-Fehler** (siehe [[10-bugs/known-bugs]]): Präfix-Maskierung bis Dateiende in SaaS-Migrationen; `{PREFIX}`-Platzhalter in Plugin-Migrationen bei Neuanlage; Kalender-Plugin setzte bei jeder Anfrage 1-Stunden-Erinnerungen auf 24 h zurück.
### Tests (tatsächliche Ergebnisse, lokal, getrennte Test-DB/Test-Präfixe)
- Self-Healing (eigene Test-DB `schematest`): 22/22 – fehlender Mandant ⇒ nichts angelegt; fehlende Spalte/Tabelle ergänzt; Kundendaten (Erinnerung 60 min) unverändert; Migrationsprotokoll/Version unverändert; idempotent; Sperre blockiert Parallellauf; unterbrochene Migration fortgesetzt; Kerntabelle fehlt ⇒ verweigert; Verbindungsabbruch ⇒ „nicht erreichbar"; Protokoll ohne Inhalte; fremder Mandant unberührt; keine globalen Tabellen ohne Präfix.
- Praxis-App + Admin (Browser): 19/19 – reaktive Heilung + Protokoll + Drosselung, Termin unverändert, Admin-Seite, „Prüfen & ergänzen" an Test-Mandant, Kerntabellen fehlen ⇒ „manuell prüfen", direkter POST legt nichts an, ohne CSRF keine Aktion.
- Praxisart: 22/22, Provisionierung 7/7, Präfix-Funktion 2/2 (+ alle SaaS-Migrationsdateien geprüft).
- Regression: CI 10/10, Hundeschule 8/8, Therapeut-Portal 5/5, Therapeut-Seiten 8/8, Portal-Kurse/Einwilligungen 7/7, Support-Direktnachricht 7/7.
- Nicht getestet: Live-Datenbank (wird nur additiv berührt), echte Hostinger-Backups, sql_mode der Live-DB.
### Offen aus Phase 2
- Live: verwaiste Tabellen ohne Präfix (`appointments`, `users` …) bzw. `t_xxx_{PREFIX}…` aus den Alt-Fehlern **nicht löschen** – nur nach Rücksprache/Backup aufräumen.
- `google-calendar-sync`-Plugin führt seine Migrationen bei jeder Anfrage ohne Präfix aus (trifft nur globale Tabellen, keine Praxisdaten) → auf versionierten `PluginMigrationService` umstellen.
- Zwei getrennte Migrationsreihen (Praxis-App `migrations/` 082 vs. SaaS `saas-platform/migrations/` 074) mit eigener Versionsführung → langfristig zusammenführen.

## Phase 1 – Bestandsanalyse (Ergebnis)

### Praxisart (heute)
- Gespeichert als `{prefix}settings.practice_type` mit Werten `therapeut` (Default) und `trainer`.
- Gesetzt bei Registrierung (`saas-platform/.../RegistrationController.php` → `TenantProvisioningService::saveTenantSetting`).
- Ausgewertet in ~67 Stellen: `Application.php` (Twig-Global `practice_type`), `FeatureGateService::isTrainerTenant()`
  (blendet `dogschool_*`-Features für Nicht-Trainer hart aus), Controller (Patient, Owner, Invoice, Settings, Mobile-API …),
  Plugins (therapy-care-pro, owner-portal, patient-intake, patient-invite).
- **Lücke:** `practice_type` steht in `SettingsController::$allowed` → eine Praxis kann ihre Praxisart selbst umschalten.
  Der Master-Prompt verlangt, dass das nicht möglich ist. Für Tierarzt zwingend zu sperren (Entscheidung Inhaber nötig,
  ob auch therapeut↔trainer gesperrt wird).
- Die Praxisart liegt in der Mandanten-Tabelle, nicht zentral in `tenants` → für Admin-Übersicht/Abrechnung
  sollte eine zentrale Spalte `tenants.practice_type` (Quelle der Wahrheit) ergänzt werden, die Mandanten-Einstellung wird daraus gespiegelt.

### Tarife / Funktionen
- SaaS-Tabelle `plans` (slug, price_month, price_year, max_users, features JSON, is_active, sort_order).
  Bekannte Slugs laut Verkaufsseite: basic, pro, ultra, praxis, business, enterprise, beta(_tester), dogschool_basic/pro, hundeschule_basic.
- Feature-Gating 3-stufig: `saas_feature_flags.global_enabled` (Kill-Switch) → `tenants.features_override` → `plans.features`;
  lokal gecacht in `{prefix}settings._features_cache` (TTL 15 s, Invalidator aus dem SaaS-Admin).
  Datei-/Routen-Schutz über `FeatureRouteMap` (serverseitig, nicht nur optisch) — wiederverwendbar für Tierarzt + Connect.
- **Lücke:** `max_users` wird nur in SaaS/Lizenz ausgeliefert, in der Praxis-App **nicht durchgesetzt** (kein Limit beim Anlegen von Benutzern).
  Für die Tierarzttarife (4/6/20 Benutzer) muss die Durchsetzung neu gebaut werden — ohne bestehende Kunden über ihrem Limit auszusperren.

### Migrationen / Self-Healing (vorhanden)
- Mandanten-Migrationen `migrations/*.sql` (082 aktuell), Versionsführung je Mandant, `app/Services/MigrationService::repairSchema()`.
- Reaktive Selbstheilung in `Application::trySelfHealSchema()` bei MySQL 1054/1146: höchstens 1× je 10 min je Mandant (Sperrdatei),
  Log `storage/logs/migrations.log`, Nutzer wiederholt Aktion. Kein automatischer Retry (gut: keine Doppel-Einträge).
- Plugin-Migrationen `PluginMigrationService`; SaaS-Migrationen `saas-platform/migrations` (074) + `saas-migrations` (006).
- SaaS: `SelfHealingService` (Settings, Cron-Tokens, Migrationen, Storage-Ordner), `TenantHealthService`, `MigrationService`
  (migrateTenant/forceSyncTenant), Admin-Aktionen „repair"/„run-migrations" auf der Praxis-Seite.
- Datenmodell: **eine gemeinsame Datenbank, Mandantentrennung über Tabellen-Präfix** `t_<id>_` — bleibt so.
- Fehlt laut Master-Prompt: zentrale Schema-Übersicht aller Mandanten im Admin, Migrationssperre gegen Parallelität
  (DB-Lock statt Datei), Protokoll-Tabelle der Reparaturen, Backup-Status, Unterscheidung Verbindungsfehler vs. Schemafehler.

### Vorhandene Bausteine für Connect / Tierarzt
- Plugin `vet-report` (Tierarzt-Bericht aus Physio-Sicht) — Ausgangspunkt für Überweisungs-/Berichtsaustausch.
- Besitzerportal (`plugins/owner-portal`) inkl. Einwilligungen (DSGVO) — Basis für „Meine Praxisverbindungen".
- Support-/Nachrichten-Infrastruktur, Push (`PushAdminNotificationService`), Mail-Services, Datei-Uploads mit MIME-Prüfung.
- Hundeschul-Hausaufgaben/Trainingspläne — Basis für freigegebene Belastungsgrenzen/Trainingshinweise.

## Architekturentscheidungen (Vorschlag)
1. **Praxisart zentral:** `tenants.practice_type` ENUM-artig (`therapeut`, `trainer`, `tierarzt`, `connect_partner`); Mandanten-Setting wird nur noch aus dem SaaS gesetzt.
2. **Connect = eigenes Plugin** `plugins/connect` + **zentrale SaaS-Tabellen** (`connect_*`) für das praxisübergreifende Netzwerk
   (Verzeichnis, Verbindungen, Überweisungen, Fälle, Freigaben, Audit). Mandantendaten bleiben in den Mandanten-Tabellen;
   geteilt wird nur, was ausdrücklich freigegeben ist (Kopie mit Herkunft, nie Live-Zugriff auf fremde Tabellen).
3. **Tierarzt = weitere Praxisart** mit Feature-Präfix `vet_` (analog `dogschool_`), gleicher Schutzmechanismus im FeatureGate.
4. **Connect-Partner** = Mandant mit `practice_type=connect_partner` + Plan `connect_free` (nur `connect_*`-Features) → Upgrade = Plan-/Typwechsel, Daten bleiben.
5. **Alles hinter Feature-Flags, global AUS**, bis abgenommen (wegen Auto-Deploy auf main).

## Phasenplan
| # | Phase | Kern-Ergebnis |
|---|---|---|
| 2 | Datenmodelle, Migrationen, Self-Healing | `tenants.practice_type`, Schema-Manager mit DB-Lock, Reparatur-Protokoll, Admin-Seite „Datenbank-Status" |
| 3 | SaaS-Admin | Praxisart je Mandant, Tierarzt- und Connect-Tarife, Benutzerlimits, Audit-Log Admin-Änderungen |
| 4 | Verkaufsplattform | Praxisart Tierarzt + Connect-Partner bei Registrierung, Tarifanzeige aus DB, idempotente Webhooks |
| 5 | Connect-Netzwerk | Verzeichnis, Einladungen, Verbindungen, Überweisungen, Fall-Chat |
| 6 | Besitzerfreigaben | Freigaben je Tier/Empfänger/Kategorie/Zweck, Widerruf, Nachweis |
| 7 | Tierarzt-Fachmodule | Akte, Impfungen, Medikamente/Chargen, OP/Narkose, Labor/Röntgen (GOT nur mit geprüftem Katalog) |
| 8 | Apps + Portal | Flutter + Besitzerportal |
| 9 | Sicherheit/Regression | IDOR-, Rechte-, Widerrufs-, Self-Healing-Tests |

## Offene fachliche/rechtliche Prüfungen (vor Produktiv-Freischaltung)
- GOT-Gebührenkatalog: nur aus rechtmäßig nutzbarer Quelle — wird nicht erfunden.
- Schweigepflicht-Entbindung, Datenschutz (Art. 9 DSGVO nicht direkt, aber Halterdaten), AV-Verträge zwischen Praxen.
- Tierärztliche Rezepte/Bescheinigungen, TÄHAV-Dokumentation, Arzneimittel-Nachweise.

## Verlinkungen
- [[00-start/CRITICAL-RULES]]
- [[01-architecture/tenant-system]]
- [[01-architecture/migrations]]
- [[06-saas/feature-mapping]]
- [[06-saas/plan-system]]
- [[12-roadmap/roadmap]]
