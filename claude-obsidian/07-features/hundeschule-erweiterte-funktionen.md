# Hundeschule — Erweiterte Business-Funktionen

## Beschreibung
Vier zusätzliche, substantielle Hundeschul-Module, die bisher nicht in [[07-features/hundeschulen-support]]
bzw. [[07-features/kurs-system-hundeschulen]] erfasst waren.

## Status
**implemented** (verifiziert 2026-07-01, Tiefenaudit)

## Anwesenheitsverwaltung
`app/Controllers/AttendanceController.php` — Anwesenheits-Matrix pro Kurs-Session mit Status
present/absent/excused/late/left_early/no_show + Notizfeld pro Teilnehmer. Vergangene Sessions
werden automatisch auf "abgeschlossen" gesetzt.

## Trainerverwaltung
`app/Controllers/TrainerController.php` — Trainerprofile mit Bio, Spezialisierungen, Avatar, Farbe,
plus eigenständiges Verfügbarkeitssystem (Wochentag/Uhrzeit), getrennt von der normalen User-Auth.

## Trainings-Reports (Business-Analytics)
`app/Controllers/DogschoolReportController.php` — aggregiertes Reporting: Kursauslastung,
Anwesenheitsquote in %, Umsatz aus Enrollments + Paketverkäufen, Lead-Konversionsrate.

## Hundeschul-Rechnungen
`app/Controllers/DogschoolInvoiceController.php` — eigenständiges Rechnungsmodul für Hundeschulen,
verzahnt mit dem zentralen Invoice-Service; automatische Rechnungserstellung aus
Kurs-Enrollments und Paketverkäufen mit Hundeschul-Terminologie.

## Eigenständiges Kalender-Plugin
`plugins/calendar/CalendarController.php` — separates Modul (nicht zu verwechseln mit
[[07-features/google-calendar-sync]], das nur das bidirektionale Sync-Backend ist): eigene
Warteliste-Ansicht, Stats-Dashboard, Reminder-Service über das Cron-Pixel-System.

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.

## TODOs
- Jedes der vier Module ggf. auf eigene Detailseite ausgliedern, falls fachlicher Vertiefungsbedarf entsteht.

## Verlinkungen
- [[07-features/hundeschulen-support]]
- [[07-features/kurs-system-hundeschulen]]
- [[07-features/cron-pixel-system]]

## Premium-Update Hundeschule (2026-12-22)

### Seitenleiste (funktionaler Fix)
- Im Standard-Design SmartAdmin (`storage/themes/smart-tierphysio/layout.twig`, gilt auch für Material Pro) fehlten bisher alle Hundeschul-Menüpunkte. Erreichbar waren sie nur über Dashboard-Links.
- Neu: gruppiertes Menü, jeder Punkt nur sichtbar, wenn sein Feature aktiv ist (`features.dogschool_*`):
  - Kurse & Training
  - Kunden
  - Hundeschul-Finanzen
  - Einrichtung
- „Dashboard“ führt Trainer direkt auf `/hundeschule`.
- Bugfix: `DogschoolDashboardController` und `CourseController::dogschoolFeatures()` haben `features` mit einer Teilliste überschrieben. Dadurch fehlten auf diesen Seiten Menüpunkte. Jetzt wird die Teilliste mit `FeatureGateService::all()` zusammengeführt (`array_merge`).

### Premium-Dashboard `/hundeschule`
- **Hero:** Begrüßung nach Tageszeit, deutsches Datum (vorher englisch), Tageszusammenfassung, Box „Als Nächstes“, Schnellaktionen (Termin, Kurs, Hund, Interessent, Paket, Rechnung).
- **Wochenleiste:** 7 Tage mit Terminanzahl. Ein Klick öffnet `/kalender?date=YYYY-MM-DD` (neu: Deep-Link öffnet die Tagesansicht).
- **Kennzahlen:**
  - Hunde (+ neu im Monat), aktive Kurse und freie Plätze.
  - Einnahmen des Monats mit Trend zum Vormonat; offene und überfällige Rechnungen.
  - Chips für Warteliste, Anfragen, Interessenten, Jahresumsatz.
- **Bereiche:** Zeitstrahl „Heute“ (Kurs und Kalender getrennt markiert, nächster Termin hervorgehoben), „Nächste 7 Tage“ nach Tagen gruppiert, offene Anwesenheiten, Kursauslastung, bald leere Mehrfachkarten (≤ 1 Einheit oder Ablauf ≤ 14 Tage), Hunde-Geburtstage der nächsten 14 Tage.
- **Daten:** `DogschoolDashboardController::premiumInsights()`, alle Abfragen über `safeFetch*`, damit eine fehlende Tabelle nichts bricht.
- **Deep-Link:** `/patienten?neu=1` öffnet den Assistenten „Neuen Hund anlegen“.

### Designschicht für alle Trainer-Seiten
- `public/assets/css/dogschool-premium.css` wird nur bei `is_trainer` geladen (SmartAdmin-Layout und `layouts/base.twig`), Klasse `html.tp-trainer`.
- Nutzt nur die Theme-Tokens (`--pd-*`, `--bs-*`) und passt damit zu SmartAdmin und Material Pro, hell und dunkel.
- Kalendertermine haben ein festes Himmelblau (`--ds-sky`), damit sie sich auch in Material Pro (Akzent = Türkis) von Kursen unterscheiden.
- Unterseiten bekommen:
  - Akzentlinie unter dem Seitentitel
  - Akzentpunkt in Kartenköpfen
  - Kennzahl-Karten mit Seitenleiste und gleicher Höhe
  - Tabellenköpfe in Großbuchstaben mit Hover
  - Pfotensymbol bei leeren Zuständen
  - horizontales Scrollen für breite Tabellen
- Praxis-Tenants (Therapeut) sind nicht betroffen: kein CSS und keine Menüänderung (getestet).

### Getestet (lokal, Playwright)
- Dashboard in SmartAdmin hell/dunkel, Material Pro hell/dunkel und iPhone-Breite.
- Alle 16 Hundeschul-Seiten mit Status 200 und ohne JS-Fehler.
- Schnellaktionen: Kurs anlegen, Fenster für Paket und Interessent öffnen.
- Kalender-Deep-Link, Assistent „Neuer Hund“.
- Therapeuten-Ansicht unverändert; `/kurse` als Praxis leitet weiterhin um.
- CI 10/10.
