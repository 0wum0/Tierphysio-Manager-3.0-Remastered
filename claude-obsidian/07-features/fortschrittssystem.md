# Fortschrittssystem

## Beschreibung
Feature-Dokumentation für Fortschrittssystem.

## Zweck
Gemeinsames Verständnis für Implementierung, Grenzen und nächste Schritte.

## Relevante Dateien im Repo
- `plugins/therapy-care-pro/TherapyCareRepository.php`
- `plugins/therapy-care-pro/templates/progress_index.twig`
- `flutter_app/lib/screens/tcp/tcp_progress_screen.dart`

## Datenfluss
Client/Web/Portal → Route/Controller/Plugin → Repository/Service → UI/Response.

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- Status: **implemented** (via TherapyCarePro, verifiziert 2026-07-01).

## Audit-Befund (2026-07-01, gegen echten Code verifiziert)
`migrations/001_therapy_care_pro.sql` definiert 6 automatisch angelegte Fortschritts-Kategorien
(je 1–10 Skala): Gangbild, Beweglichkeit, Schmerzreaktion, Muskelspannung, Belastbarkeit,
Allgemeinzustand. `TherapyCareRepository::createProgressEntry()` speichert Score+Notes pro
Datum, `getProgressEntriesForPatient()` lädt den Verlauf, `TherapyCareController::buildChartData()`
baut die Chart-Daten. Vollständig und produktiv nutzbar.

## Risiken
- Teilimplementierungen können zu falschen Erwartungen führen.

## TODOs
- E2E-Flow dokumentieren.

## Verlinkungen
- [[02-api/mobile-api]]
- [[03-web/web-app]]
- [[04-flutter/flutter-app]]
- [[11-decisions/decision-log]]

## Fix Dez 2026: "TherapyCare Pro nicht aktiv / Daten nicht verfügbar" in der Patientenakte
- **Symptom:** Plugin aktiv, aber Akte zeigt "TherapyCare Pro nicht aktiv" bzw. "Daten nicht verfügbar — Plugin prüfen".
  Die Meldung kam bei JEDEM Serverfehler von `/api/tcp/patienten/{id}/modal-data` (u. a. fehlende `tcp_*`-Tabellen im Tenant).
- **Wahrscheinliche Ursache:** `ServiceProvider::runMigrations()` lief teils ohne Tenant-Prefix (ungeprefixte `tcp_*`-Tabellen in der
  Gesamt-DB als Beleg), Tenant-Tabellen fehlten; FK-Fehler beim CREATE TABLE verhinderten zudem das Anlegen (nur geloggt).
  (Ohne Zugriff auf die Live-DB nicht abschließend bewiesen.)
- **Fix:** Neue `plugins/therapy-care-pro/TcpSchemaService.php` (nur mit Prefix, exakte Tabellenprüfung statt `LIKE`,
  CREATE TABLE bei FK-Fehler ohne FK-Klauseln wiederholen, 10-Min-Throttle bei dauerhaftem Fehlschlag).
  `apiModalData`/`apiProgressData`: bei Fehler Schema reparieren + ein Retry (`withSchemaHeal`); optionale Bereiche
  (Naturheilkunde, Berichte, Sichtbarkeit, Medien) fallen einzeln aus (`warnings`), blockieren den Fortschritt nicht.
- **UI:** `patient-modal-global.twig` zeigt jetzt die echte Fehlerursache + "Erneut versuchen" statt "nicht aktiv".
- **Diagnose bei erneutem Auftreten:** Fehlertext steht in der Akte; Server-Log: `[TherapyCare Pro schema]`, `[TherapyCare Pro modal-data]`.
