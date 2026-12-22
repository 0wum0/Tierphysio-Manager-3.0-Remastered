# Masterplan: TheraPano Connect + Tierarztbereich + Self-Healing

## Beschreibung
Umsetzungsplan für den Master-Prompt des Inhabers (2026-12-22): berufsgruppenübergreifendes Netzwerk
„TheraPano Connect", neue Praxisart Tierarzt/Tierklinik, kostenloser Connect-Partnermodus, Besitzerfreigaben,
zentrales Database-Self-Healing. Oberste Regel: **bestehende Kunden, Daten, Abos, APIs dürfen nicht beschädigt werden.**

## Status
- Phase 1 (Bestandsanalyse): **erledigt** 2026-12-22 (dieses Dokument).
- Phasen 2–9: offen. Nichts davon ist umgesetzt.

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
