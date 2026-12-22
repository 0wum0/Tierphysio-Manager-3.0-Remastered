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

## Premium-Update Paket 1 – Kurse & Anwesenheit (22.12.2026)

**Baukasten:** `templates/dogschool/_ui.twig` (Makros `head`, `stat`, `empty`, `badge`, `cardhead`, `fill(cur,max,'quota')`, `dogpicker`) + CSS-Bausteine `.dsx-*` in `public/assets/css/dogschool-premium.css` (Teil 3). Alle weiteren Hundeschul-Seiten (Pakete 2–4) sollen diese Bausteine nutzen.

**Kursliste `/kurse`:** Kacheln statt Tabelle; Status-Reiter mit Zählern (`CourseRepository::countsByStatus`), Suche, Füllstand, nächster Termin, „Termin X von Y“ (`listPaginated` reichert `next_session`, `sessions_total`, `sessions_done` an).

**Kursdetail `/kurse/{id}`:**
- Teilnehmer mit Anwesenheitsquote (`attendanceQuotaForCourse`), Status-Dropdown (deutsch), Rechnung erstellen/ansehen, Entfernen; auf dem Handy als Karten.
- Einschreiben + Warteliste mit **Hundesuche** (`dogpicker`, Daten aus `CourseRepository::dogOptions`) statt Eingabe der Patienten-ID.
- Warteliste: „Nachrücken“ → `POST /kurse/{id}/warteliste/{wait_id}/nachruecken` (schreibt ein, Status `accepted`, `recalculateStatus`).
- Termine verwalten: `POST /kurse/{id}/termine` (hinzufügen), `/termine/{sid}` (Datum/Zeit/Thema/Status), `/termine/{sid}/loeschen` (inkl. Anwesenheit), `/termine/generieren` (wenn noch keine Termine).
- „Alle anschreiben“ = mailto mit BCC aller aktiven Teilnehmer.

**Kursformular:** Live-Vorschau der automatisch erzeugten Termine (gleiche Logik wie `generateSessions`).

**Anwesenheit:**
- `/anwesenheit`: KPIs (offen, heute, 7 Tage, Quote 30 Tage), „Zuletzt erfasst“ mit Quote.
- `/anwesenheit/session/{id}`: große Tipp-Buttons Da/Später/Entsch./Fehlt (Radio-Inputs, `attendance[eid]` unverändert), „Alle da“, Live-Zähler, Blättern zum vorherigen/nächsten Termin, Trainingsnotiz (`session_topic`, `session_notes` → `dogschool_course_sessions.topic/notes`). Seltene Status (left_early, no_show) bleiben erhalten.

Getestet lokal (Playwright): alle Aktionen inkl. DB-Prüfung, Dark/Light, Handy ohne horizontalen Überlauf, CI 10/10.

## Premium-Update Paket 2 – Kunden (22.12.2026)

**Interessenten `/interessenten`:** KPIs (neu, in Bearbeitung, Nachfassen fällig, Abschlussquote), Status-Reiter mit Zählern, Suche, Status direkt in der Liste ändern, Nachfass-Termin farbig (rot = überfällig).
- Neu: `POST /interessenten/{id}/status` (`LeadController::quickStatus`; `status` und/oder `next_followup_at`, `return_to`). „converted“ geht nur über `/konvertieren`, damit Kunde + Hund angelegt werden.
- Detailseite: Fortschritts-Pipeline (klickbar), Nachfassen „Morgen / In 3 Tagen / In 1 Woche / erledigt“, „Als verloren markieren“, Anrufen/E-Mail, „Als Kunden übernehmen“ mit Links zu Kunde/Hund. Löschen-Form liegt jetzt außerhalb des Speichern-Formulars.
- `LeadRepository::followupsDue()`, `newLast30()`.

**Warteliste `/warteliste`:** nach Kurs gruppiert mit freien Plätzen; „Platz anbieten“ (Status `offered` + `notified_at`, öffnet Mail), „Nachrücken“, „abgelehnt“, Entfernen. Filter Offen/Alle (`?alle=1`).
- Neu: `POST /kurse/{id}/warteliste/{wait_id}/status` (`CourseController::waitlistStatus`). Nachrücken/Entfernen/Status springen bei `return_to=/warteliste` zurück zur Übersicht.

**Buchungsanfragen `/anfragen`:** Karten mit voller Nachricht, Kurs, Kontakt; Annehmen (→ Interessent), Ablehnen, Spam, wieder offen; Reiter mit Zählern; Buchungslink-Karte mit Kopieren. Redirect behält den Filter (`return_status`).

**Pakete `/pakete`:** KPIs (aktive Karten/offene Einheiten, fast leer ≤ 2, laufen in 30 Tagen ab, verkauft 30 Tage), Karten-Liste mit großer Restanzeige und „− 1 Einheit“ direkt aus der Liste (`return_to=/pakete`), Katalog mit Preis pro Einheit und Verkaufszahl.
- Verkaufen (Pakete-Seite **und** Dashboard): Hundesuche statt Halter-/Patienten-ID; Halter wird aus dem Hund ermittelt, Checkbox `for_owner=1` = Karte für alle Hunde des Halters.
- Kontostand `/pakete/balance/{id}`: Ring-Anzeige, Abbuchen mit +/−, Termin aus Liste wählen (`session_pick = enrollment_id|session_id`, `PackageRepository::sessionChoicesForOwner`), Rechnung erstellen/ansehen, „Kontostand mailen“.
- `PackageRepository::stats()`, `dogOptions()`, `findPatientOwner()`, `findBalanceDetailed()`.

**Einwilligungen `/einwilligungen`:** Vorlagen als Kacheln mit Anzahl Unterschriften; Detail mit Unterschreiben per Finger (Vollbild-Modus fürs Tablet), Hundesuche statt IDs (Halter automatisch), Text der Einwilligung sichtbar, Unterschriften-Liste mit Vorschaubild, Widerruf eintragen (offene Anfragen werden entfernt).
- **Bugfix:** Bearbeiten einer Vorlage lief ins Leere (keine Route `POST /einwilligungen/{id}`) und „Löschen“ war ein verschachteltes Formular (löste Speichern aus). Route ergänzt, Löschen-Form ausgelagert.
- Neu: `POST /einwilligungen/{id}/signaturen/{sig_id}/widerrufen`; `ConsentRepository::listWithCounts()`, `signedLast30()`, `ownerOfPatient()`, `dogOptions()`.

Getestet lokal (Playwright, alle Aktionen mit DB-Prüfung, Handy ohne Überlauf, CI 10/10).

## Premium-Update Paket 3 – Training (Dez. 2026)

**Trainingspläne** (`/trainingsplaene`)
- Übersicht „Laufende Pläne“: Hund, Plan, Fortschritt (x/y Übungen sicher), Zeitraum (Warnung bei Überschreitung) → `TrainingPlanRepository::listAssignments()`, `assignmentCounts()`
- „Plan zuweisen“ direkt aus der Übersicht und auf der Plan-Seite mit Hundesuche (`ui.dogpicker`) statt Patient-ID
- Plan-Detail: Wochen-Zeitleiste, Schwerpunkte je Bereich, Gesamt-Übungszeit
- **Neu:** `POST /trainingsplaene/{id}/kopieren` → `TrainingPlanController::copy` / `copyPlan()` – eigene Kopie auch von System-Vorlagen
- Übung hinzufügen: durchsuchbare Liste statt Übungs-ID
- Formular: Live-Hinweis „= N Trainingseinheiten“

**Zuweisung / Fortschritt** (`/trainingsplaene/zuweisung/{id}`)
- Stufen-Tasten (Neu/Geübt/Sicher/Top/Fertig) speichern per Klick über die bestehende Route `…/fortschritt`; „Details“-Modal für Wdh./Dauer/Erfolg/Notiz
- Hausaufgaben werden jetzt **angezeigt** (vorher nur anlegbar): Liste, erledigt/wieder öffnen; Auswahl der Übung statt ID; Fälligkeit +7 Tage vorbelegt
- Bugfix: leeres Feld „Erfolg %“ wurde als 0 % gespeichert (`recordProgress`)

**Übungen** (`/uebungen`): Bereich-Tabs, Live-Suche, Kachel zeigt „in N Plänen“ (`exerciseUsage()`); Detail mit nummerierten Schritten (Anleitung zeilenweise) und eingebettetem YouTube-Video (youtube-nocookie).

**Kursarten** (`/kursarten`): Kacheln mit Kursanzahl je Art, ein Modal für Neu/Bearbeiten/Löschen, Filter aktiv/ausgeblendet. Kurzname (Slug) optional – wird aus dem Namen gebildet. **„Kurs anlegen“** → `/kurse/neu?kursart={id}` belegt Typ, Beschreibung, Dauer, Plätze, Preis vor (`CourseController::create`, auch `?typ=workshop`).

**Events** (`/events`): Kalenderblatt-Liste, Kennzahlen (kommend, nächste 30 Tage, freie Plätze, vergangen), Filter nach Art, „Event anlegen“ mit Typ-Auswahl.

**Trainer** (`/trainer`): Team-Kacheln mit Wochentag-Leiste, Spezialgebieten, Terminen der Woche. Detail: Live-Vorschau des Profils, Kursliste, nächste Termine, Wochenansicht der festen Zeiten; Zeiten für **mehrere Wochentage auf einmal** (`weekdays[]`), Ende muss nach Beginn liegen (Server + Browser).

**Technik:** gemeinsamer Trait `App\Repositories\Concerns\DogOptions` (Package-, Consent-, TrainingPlanRepository). CSS-Version `20261222d`.

## Premium-Update Paket 4 – Finanzen + öffentliche Buchung (22.12.2026)

**Kurs-Rechnungen (`/hundeschule/rechnungen`)**
- Neue Karte „Noch abzurechnen“ (`dogschool/invoices/_unbilled.twig`, nur bei `is_trainer_view` in der geteilten `invoices/index.twig` – Praxis-Ansicht unverändert): alle Kursanmeldungen (aktiv/abgeschlossen, Halter gesetzt, Preis > 0) und Paketkäufe ohne Rechnung, mit Summe.
- Einzeln („Rechnung“) oder als Sammelabrechnung: `POST /hundeschule/rechnungen/sammel` (`enrollments[]`, `balances[]`) → je Eintrag eine eigene Rechnung.
- `DogschoolInvoiceService::unbilled()`; Bugfix: `createForEnrollment` nutzt jetzt `COALESCE(e.price_cents, c.price_cents)` – individueller Anmeldepreis wurde vorher vom Kurspreis überschrieben.
- `return_to` bei Einzelrechnung nur noch lokale Pfade. Altes, ungenutztes `dogschool/invoices/index.twig` entfernt.

**DATEV-/Steuerexport (`/hundeschule/steuerexport`)**
- Server-seitige Schnellauswahl (Dieser Monat, Vormonat, Quartal, Vorquartal, Jahr, Vorjahr). Bugfix: altes JS nutzte `toISOString()` → UTC-Verschiebung, der 1. wurde zum Vortag.
- Datumsprüfung (von > bis wird getauscht), Kennzahlen Netto/USt/Brutto/bar, Steuersatz-Tabelle mit Erlöskonten 8400/8300/8200, „Woher kommt der Umsatz?“ (Kurse/Pakete/Sonstiges), Warnung bei Entwürfen im Zeitraum. `DatevExportService::breakdown()`.

**Auswertungen (`/auswertungen`)**
- Zeitraum 3/6/12 Monate, gestapeltes Monatsdiagramm (Kurse/Pakete/Sonstige + Anmeldungen), Anwesenheitsquote je Kurs (später = da), beliebteste Kursarten, Interessenten-Quellen.
- Bugfix: Auslastungs-Query nutzte `NULLS LAST` (MariaDB-Syntaxfehler) → Liste war immer leer. Jetzt in PHP sortiert, inkl. Warteliste (`waiting`/`offered`).

**Öffentliche Buchungsanfrage (`/buchung/{kennung}`)**
- Neues 3-Schritte-Formular (Anliegen als Karten, Kurs-Auswahl mit Preis/Plätzen/„ausgebucht · Warteliste“, Hund, Kontakt), Live-Zusammenfassung, Client-Prüfung. Eigenes CSS `public/assets/css/booking-public.css`.
- Bugfix: Fehlermeldungen wurden nie angezeigt (Template las `session_flash`, global heißt `flash`). Eingaben bleiben nach Fehler erhalten (`booking_old` in der Session).
- `?kurs=ID` wählt einen Kurs vor; auf der Kursseite gibt es den Button „Buchungslink“ (kopiert den Direktlink, nur mit Feature `dogschool_online_booking` und Kurs aktiv/voll).
- Server: `requested_for` nur aus fester Liste, `course_id` nur wenn Kurs existiert, aktiv/voll und nicht vorbei; auch volle Kurse (Warteliste) werden angezeigt.
- Danke-Seite mit „So geht’s weiter“ + „Noch eine Anfrage“; Hinweisseite für unvollständige Links überarbeitet.
- Unverändert: Honeypot, IP-Rate-Limit, DSGVO-Pflicht, Tiertherapie-Praxen werden auf `/anmeldung/{kennung}` weitergeleitet (getestet).

Tests: Playwright 36/36 (inkl. Therapeuten-Modus: `/rechnungen` ohne Hundeschul-Block, `/buchung` → `/anmeldung`), Mobil 390 px ohne Überlauf, CI 10/10. CSS `dogschool-premium.css?v=20261222e`.

## Lesbarkeit heller Modus + Material Pro (22.12.2026)
- Automatischer Kontrast-Check (Playwright, Kontrast < 3:1) über 21 Hundeschul-Seiten × SmartAdmin/Material Pro × hell/dunkel.
- Fixes in `dogschool-premium.css` (nur `html.tp-trainer`): im hellen Modus dunklere „Tinten“ (`--ds-ink-*`) für grüne/amber/rote/blaue Badges, Tags, Zähler, Links, Beträge; frei gewählte Kategorie-/Trainerfarben per `filter: brightness(.68)`; aktive Filter-Segmente und „nächster Termin“ mit abgedunkeltem Akzent (Material-Pro-Türkis war mit weißer Schrift zu hell); Zähler im aktiven Segment war unsichtbar; Outline-Primary-Buttons für Trainer im hellen Modus dunkler.
- **Bugfix für alle Nutzer** (`storage/themes/smart-tierphysio/layout.twig`): Die auf dem Server gespeicherte Design-Wahl (`ui_layout_settings`) wurde doppelt JSON-kodiert ausgegeben → `saveloadscript.js` sah einen String und ignorierte sie; nur localStorage griff (neues Gerät = immer dunkel). Jetzt wird geparst.
- Dabei aufgefallen: `saveloadscript.js` überschreibt `<html class>` mit den gespeicherten Klassen → `pd-js` (Einblend-Animationen) ging verloren. Wird jetzt nach dem Skript erneut gesetzt. Therapeuten-Seiten in SmartAdmin hell, Material hell/dunkel gegengeprüft.

## Premium-Update Paket 5 – Hunde & Halter (22.12.2026)
- Neuer Dienst `App\Services\DogProfileService` (nur lesend, jede Abfrage einzeln abgesichert): `forDog()`, `forOwner()`, `options()` (buchbare Kurse/Events, aktive Pläne, Pakete), `listBadges()` (aktive Kurse/Pläne/Einheiten je Hund für Listen).
- **Hundeprofil** `/patienten/{id}` (nur `practice_type = trainer`, Partial `dogschool/dogs/_profile.twig`): Kennzahlen (Kurse, Anwesenheit, Pläne, Einheiten, Pflicht-Einwilligungen), nächster Termin, Hinweis auf nicht abgerechnete Kurse, Karten Kurse & Events (inkl. Warteliste, Anwesenheitsquote, abgerechnet/offen), Trainingspläne (Fortschritt, offene Hausaufgaben, überfällig rot), Pakete & Karten (inkl. Halter-Karten ohne Hund, „läuft bald ab“), Einwilligungen.
- Schnellaktionen direkt im Profil: „+ Einschreiben“ (`POST /kurse/{id}/einschreiben`, schon gebuchte Kurse ausgeblendet, voll → Warteliste), „+ Plan“ (`POST /trainingsplaene/{id}/zuweisen`), „+ Paket“ (`POST /pakete/verkaufen`). Rücksprung über neues `return_to`.
- `Controller::returnTo($default)`: nur lokale Pfade (kein `//`, kein `\`, keine Zeilenumbrüche). Ohne `return_to` bleibt das Verhalten der drei Aktionen exakt wie vorher (getestet).
- Status-Plakette im Hundeprofil für Trainer deutsch; „Tierhalter“ → „Halter“. Am Handy steht der Überblick vor Foto/Details.
- **Hundeliste** `/patienten`: Chips je Karte (Kursname bzw. „n Kurse“, Pläne, Einheiten).
- **Halterprofil** `/tierhalter/{id}` (Partial `dogschool/dogs/_owner.twig`): Kennzahlen inkl. „Abzurechnen“, Kurse aller Hunde („mit Luna“), Pakete, Einwilligungen; „2 Tiere“ → „2 Hunde“, Chips an den Hundekarten.
- Therapeuten: kein Block, keine Chips, Status/Labels unverändert (Playwright geprüft).
- Hinweis: TherapyCare Pro hängt „Fortschritt“/„Therapiebericht“ auch bei Trainern in den Profilkopf – bewusst unverändert gelassen.
- **Wichtig (Inhaber):** Im Alltag wird NICHT die Seite `/patienten/{id}` genutzt, sondern das **Akten-Modal** (`templates/partials/patient-modal-global.twig`, „Trainingsakte“ bei Trainern). Der Überblick ist deshalb seit Paket 6 zusätzlich als Reiter im Modal eingebaut (siehe unten).

## Premium-Update Paket 6 – Akten-Modal, Kalender, Ausgaben, Einstellungen, Menü (22.12.2026)
- **Akten-Modal** (`patient-modal-global.twig`): neuer Reiter **„Hundeschule“** direkt nach „Trainingsakte“ – nur wenn `is_trainer` und eines der Features `dogschool_courses|training_plans|packages` an ist. Inhalt wird beim ersten Öffnen per `GET /patienten/{id}/hundeschule-panel` geladen (`PatientController::dogschoolPanel`, Template `dogschool/dogs/_panel.twig` → `_profile.twig` mit `ds_in_modal`). Für Therapeuten liefert die Route 404.
  - Schnellaktionen (Einschreiben, Plan, Paket) laufen per `fetch` ohne `X-Requested-With`; `return_to` zeigt auf `/patienten/{id}/hundeschule-panel`, dadurch kommt der aktualisierte Reiter samt Flash-Meldung direkt zurück. Das Modal bleibt offen.
  - Wechsel auf einen anderen Hund setzt den Reiter zurück (`resetModal`).
- **Kalender** (`plugins/calendar/templates/calendar/index.twig`): Trainer sehen zusätzlich alle Kurs-/Event-Termine (🐾, Teilnehmer/max, durchgestrichen = gehalten). Quelle: `GET /hundeschule/kalender-feed?start&end` (`CourseController::calendarFeed`, Feature `dogschool_courses`), schreibgeschützt, Klick öffnet `/kurse/{id}#termine`. Schalter „Kurstermine“ (localStorage `tp_cal_ds`). **`/api/kalender/events` bleibt unverändert** (wird auch von anderen Stellen genutzt). „Warteliste“ heißt bei Trainern „Termin-Warteliste“ (Abgrenzung zur Kurs-Warteliste).
- **Ausgaben**: Trainer bekommen eigene Standard-Kategorien (Trainingsmaterial & Ausrüstung, Platz- & Hallenmiete, Leckerlis & Futter …), `ExpenseController::categoryList()`. Therapeuten unverändert.
- **Einstellungen**: neuer Bereich „Hundeschule“ (nur Trainer) mit öffentlichem Buchungslink (kopieren/ansehen) und Kacheln zu Kursarten, Trainer-Team, Einwilligungen, Pakete, Übungen, Trainingsplänen, Kurs-Rechnungen, DATEV. Bugfix für alle: aktiver Bereich in Material Pro hell war schwer lesbar.
- **Menü** (SmartAdmin-Layout, gilt auch für Material Pro): Plugin-Einträge bei Trainern in Abschnitte „Planung“ (Kalender), „Kommunikation“ (Mailbox, Kundenportal, Neuanmeldungen, Einladungslinks) und „Weitere Module“; Umbenennungen nur in der Anzeige (Besitzerportal → Kundenportal, Eingangsmeldungen → Neuanmeldungen, TherapyCare Pro → Fortschritt & Berichte). Therapeuten-Menü per Playwright-Vergleich identisch.
- Tests: Modal 14/14, Kalender 8/8, Ausgaben/Einstellungen/Therapeut 15/15, Kontrast hell/Material ok, Handy ohne Überlauf, CI 10/10.

## Trainer-Ansicht Akten-Modal: Therapie-Inhalte ausgeblendet (22.12.2026, Wunsch Inhaber)
- Für `is_trainer` ausgeblendet (Klasse `pd-therapist-only`, CSS nur bei Trainern; DOM bleibt, damit das bestehende JS nicht bricht): Reiter **Befundbögen**, **Schmerzanalyse**, **Tierarztbericht**, Kopf-Knopf „Tierarztbericht“, im Reiter Fortschritt die Abschnitte **Naturheilkunde** und **Therapieberichte** sowie deren Reiter in der TCP-Vollansicht.
- **Fortschritt-Kategorien:** `TherapyCareRepository` blendet bei `practice_type = trainer` die 6 Physio-Standardkategorien (Gangbild, Beweglichkeit, Schmerzreaktion, Muskelspannung, Belastbarkeit, Allgemeinzustand) samt deren Einträgen aus (`getAll/ActiveProgressCategories`, `getProgressEntriesForPatient`, `getLatestProgressForPatient`). Wirkt damit überall: Modal, Profil, Besitzerportal, App-API (gleiche Struktur, nur weniger Kategorien). Eigene Kategorien und die Hundeschul-Kategorien (DogschoolSeedService) bleiben sichtbar. Therapeuten unverändert.

## Paket 7 – Besitzerportal für Hundeschul-Kunden (Stand 22.12.2026)

Nur bei `practice_type = trainer`, das Therapeuten-Portal bleibt unverändert (getestet: neue Routen 404, Dashboard/Tierseite/Profil wie vorher).

- **Neuer Controller** `plugins/owner-portal/OwnerPortalDogschoolController.php` (ServiceProvider: require + Routen)
  - `GET /portal/training`: Trainingspläne je Hund mit Übungen nach Wochen (Stand aus `dogschool_training_progress`, ✓ ab Stufe 3), offene + erledigte Hausaufgaben (30 Tage)
  - `POST /portal/training/aufgaben/{id}`: erledigt (+ Rückmeldung `owner_feedback`, `completed_at`) bzw. `action=reopen`; CSRF + Besitzprüfung über `patients.owner_id`, fremde Aufgabe → 404
  - `GET /portal/einwilligungen`: aktive Einwilligungen mit Status (zugestimmt/offen/widerrufen, Pflicht/freiwillig)
  - `POST /portal/einwilligungen/{id}/unterschreiben`: Name + Bestätigungshäkchen; nutzt offene Anfrage (`pending`) oder legt eine an (`ConsentRepository::createSignature`), dann `sign()` mit IP + User-Agent; Notiz „Digital im Besitzerportal bestätigt."
- **Dashboard** (`owner_dashboard.twig`): bei Trainern statt der generischen Kacheln `dogschool/_overview.twig` (Hero nächster Kurstermin, Hinweis offene Einwilligungen, KPIs Kurse/Anwesenheit/Hausaufgaben/Guthaben, Meine Kurse inkl. Warteliste, Training, Karten). Daten: `DogProfileService::forOwner()` (next enthält jetzt auch `location`, `patient`). „Meine Hunde", Kurs-Chips je Hund, Titel „Mein Hundeportal".
- **Hundeseite** (`owner_pet_detail.twig`): Block `dogschool/_dog.twig` (`forDog`), deutscher Status; Naturheilkunde/Therapieberichte für Trainer ausgeblendet.
- **Kurse** (`owner_courses.twig`): oben „Meine Kurse" (Anwesenheit, nächster Termin), Pluralfix „1 Termin".
- **Navigation**: „Hunde", neuer Punkt „Training"; Profil verweist auf `/portal/einwilligungen` (Du-Form nur für Trainer).
- **CSS**: `public/assets/css/portal-dogschool.css?v=20261222b` (Präfix `pds-`, Bootstrap-Variablen, mobil umbrechend).
- **Hinweis Flash**: `View` liest Flash-Meldungen beim Start global aus (`flash`) → in Portal-Vorlagen `flash.success` nutzen, `getFlash()` im Controller ist dann schon leer.
- Rückmeldungen der Halter sieht der Trainer in `dogschool/training/assignment_show.twig`.
- **Offen/Ideen**: ~~Handschrift-Unterschrift im Portal~~ (erledigt in Paket 9), ~~Hausaufgaben in der Portal-App~~ (erledigt in Paket 8).

## Paket 8 – Halter-App: Hundeschul-Bereich (Stand 22.12.2026)

Nur bei Hundeschulen (`practice_type` trainer/dogschool/hundeschule), Therapie-Praxen unverändert.

**Server**
- Gemeinsamer Dienst `plugins/owner-portal/DogschoolPortalService.php` (Web-Portal **und** App): `overview()` (= `DogProfileService::forOwner`), `planExercises()`, `homework()`, `updateHomework()` (Besitzprüfung über `patients.owner_id`), `consents()`, `signConsent()` (pending-Anfrage nutzen oder anlegen, `sign()` mit IP/User-Agent, Notiz „Digital bestätigt (Besitzerportal|Halter-App).“). `OwnerPortalDogschoolController` nutzt ihn jetzt ebenfalls.
- Neue App-Schnittstellen (`OwnerPortalMobileController`, Bearer-Token, sonst 404 bei Nicht-Hundeschulen):
  - `GET /api/portal/mobile/hundeschule` – Überblick + `plans[].weeks[].exercises[]` + `homework_all`; interne Felder (`stats.unbilled`, `courses[].invoice_id/price_cents`) werden entfernt
  - `POST /api/portal/mobile/hundeschule/aufgaben/{id}` – `{action: done|reopen, feedback}`; fremde Aufgabe → 404
  - `GET /api/portal/mobile/hundeschule/einwilligungen` – alle aktiven inkl. Status + `owner_name`
  - `POST /api/portal/mobile/hundeschule/einwilligungen/{id}` – `{name, confirm: true}`; ohne Bestätigung 422
- Bestehende App-Schnittstellen (u. a. `/api/portal/mobile/einwilligungen`, `/dashboard`) unverändert.

**App (portal_app 2.0.4+11)**
- `PortalData` lädt `dogschool` nach dem Dashboard nur bei `is_trainer`; Getter `ds*`, `reloadDogschool()`, `setDogHomework()` (sofort sichtbar, bei Fehler zurück).
- Neu `screens/training_screen.dart` „Training & Kurse“: nächster Kurstermin, Hinweis offene Einwilligungen, Kennzahlen, Hausaufgaben (Erledigt + Rückmeldung im Bottom-Sheet, wieder öffnen per Kreis, „So geht's“, Video), Trainingspläne mit Wochen/Übungen (Details im Sheet), Kurse mit Anwesenheit, Warteliste, Karten.
- Neu `screens/dog_consents_screen.dart`: lesen + „Lesen & zustimmen“ (Häkchen + Name).
- Startseite: Abschnitt „Hundeschule“ + Kachel „Training & Kurse“; Mehr-Menü: „Training & Kurse“, „Einwilligungen“; Profil → Einwilligungen öffnet bei Hundeschulen die neue Seite. Alte Portal-Hausaufgabenpläne heißen bei Trainern „Hausaufgaben“.
- Tests: `test/widget_test.dart` Gruppe „Hundeschule“ (7 Tests, inkl. 320 px + Schrift 1,8), gesamt 25/25.
- Build: `/opt/flutter` (3.50) verlangt Gradle ≥ 9.3 → APK mit `/opt/flutter-3.47.6/flutter/bin` bauen.
- ~~Offen: Handschrift-Unterschrift, Kursbuchung direkt in der App.~~ → erledigt in Paket 9.

## Paket 9 – Kursbuchung in der App + handschriftliche Unterschrift (Stand 22.12.2026)

Nur für Hundeschulen (practice_type trainer/dogschool/hundeschule). Therapeuten-Seiten unverändert.

### Kursbuchung (Web + App, gemeinsame Logik)
- **Neu:** `plugins/owner-portal/DogschoolBookingService.php`
  - `catalog(ownerId)`: Kurse mit Status active/full und Ende ≥ heute. Liefert nur öffentliche Spalten (keine notes, trainer_user_id, tax_rate). Dazu `free_spots`, `is_full`, `next_date`, `enrolled_dog_ids` und `waitlist_dog_ids` (nur eigene Hunde).
  - `detail(courseId, ownerId)`: Kursdaten + `sessions` + `dogs[{id,name,status: enrolled|waitlist|free}]`.
  - `enroll(courseId, ownerId, patientId)` liefert eines dieser Ergebnisse: `invalid`, `not_owner`, `not_bookable`, `already`, `already_waiting`, `waitlist`, `waitlist_error`, `enrolled`, `error`.
    - Neu ist der Schutz vor doppelter Wartelisten-Eintragung.
    - Danach folgen `recalculateStatus`, automatische Rechnung (`DogschoolInvoiceService`, nicht fatal) und Push an die Trainer.
- Web: `OwnerPortalBookingController::courseDetail/courseEnroll` nutzen den Dienst.
  - Die Detailseite ist im pds-Design neu gestaltet, mit Status je Hund und Meldungen (flash success/info/error).
  - CSS `portal-dogschool.css?v=20261222c`.
- Mobile-API (Bearer-Token, 404 für Nicht-Hundeschulen):
  - `GET /api/portal/mobile/hundeschule/kurse` → `{items}`
  - `GET /api/portal/mobile/hundeschule/kurse/{id}` → Kurs, oder 404
  - `POST /api/portal/mobile/hundeschule/kurse/{id}/buchen` mit `{patient_id}`
    - 200 `{ok,result,message}`
    - 409 bei already, already_waiting oder not_bookable
    - 422 bei invalid
    - 404 bei not_owner
- App (ab 2.0.5):
  - `screens/course_booking_screen.dart` mit CourseCatalogScreen, CourseTile und CourseDetailScreen (Hundeauswahl, Bestätigungsdialog mit Preis, Warteliste).
  - Erreichbar über die Kachel „Kurs buchen“ auf der Startseite, „Weiteren Kurs buchen“ in Training & Kurse und den Punkt „Kurs buchen“ unter Mehr.

### Handschriftliche Unterschrift bei Einwilligungen
- `DogschoolPortalService::signConsent(..., ?signatureData)`: Eine Unterschrift muss ein echtes PNG als data-URL sein.
  - Prüfungen: höchstens 400 000 Zeichen, gültiges base64, PNG-Kennung, höchstens 2000×1000 px.
  - Ist sie ungültig, gibt der Dienst `bad_signature` zurück (Web: Meldung, App-API: 422).
  - Die Notiz lautet dann „Digital bestätigt (Kanal, mit Unterschrift).“
- Web (`owner_consents.twig`):
  - Canvas-Feld für Finger, Maus oder Stift (pointer events), mit „Neu zeichnen“.
  - „Zustimmen“ ist erst nach dem Zeichnen aktiv. Der Server verlangt die Unterschrift im Web zwingend.
  - Bereits erteilte Einwilligungen zeigen die eigene Unterschrift.
- App: `ui/signature_pad.dart` (SignatureController + SignaturePad, Export als PNG mit weißem Hintergrund, max. 1000 px breit). Ohne Unterschrift wird nicht gesendet.
- Mobile-API:
  - `POST .../einwilligungen/{id}` nimmt optional `signature` an. Ältere Apps (2.0.4) bestätigen weiter ohne Bild.
  - `GET .../einwilligungen` liefert nur `has_signature`, nicht das Bild.
- Praxis-Seite: Die Einwilligungs-Detailseite zeigt die Unterschrift als Vorschaubild (`dsx-sig-thumb`, war schon vorhanden).

### Tests (lokal)
- API:
  - Buchen 200; doppelt 409; fremder Hund 404; ohne Hund 422; unbekannter Kurs 404.
  - Voller Kurs → Warteliste 200, doppelt 409. Rechnung wird erzeugt.
  - Unterschrift kaputt 422, gültig 200 (PNG gespeichert), ohne Unterschrift 200.
- Web: t9 7/7 (Buchen, Unterschrift zeichnen, ohne Unterschrift abgelehnt, keine JS-Fehler). Trainer-Regression 8/8, Therapeut 5/5, Handy ohne Überlauf, CI 10/10.
- Flutter: 29/29 Tests (Unterschrift, Buchung, Warteliste, Überlauf bei 320 px und Schrift 1.8), analyze ohne neue Hinweise.
- Offen: Test mit echtem Hundeschul-Konto live und APK auf echtem Gerät.

## Paket 10 – Karten & Pakete in der App + Warteliste selbst verlassen (Stand 22.12.2026)

Nur für Hundeschulen; Therapeuten unverändert (`requireTrainerTenant` bzw. `dogschoolGuard`).

### Gemeinsame Logik (`DogschoolBookingService`)
- `packages(ownerId)` liefert `{packages, balances, dogs}`.
  - Katalog nur mit öffentlichen Feldern (id, name, description, type, total_units, valid_days, price_cents) und berechnetem `unit_cents`.
  - Karten mit `units_left` und `expiring` (≤ 14 Tage). Abgelaufene aktive Karten werden als `expired` angezeigt, auch wenn der Cron noch nicht lief.
- `buyPackage(packageId, ownerId, ?patientId, channel)` liefert `ok | not_found | not_owner | error`.
  - Ablauf: Karte anlegen → Rechnung (`createForPackage`) → Push an Trainer.
  - Notiz: „Gekauft über <Kanal> am …“.
- `leaveWaitlist(waitId, ownerId, channel)`:
  - Nur eigene Einträge (owner_id oder Hund des Halters), nur mit Status waiting/offered.
  - Setzt `declined` und schreibt die Notiz „Vom Halter selbst entfernt (Kanal) am …“.

### Web-Portal
- `/portal/pakete` im pds-Design neu gestaltet: „Deine Karten“ (Rest, Balken, Gültigkeit, Status deutsch) und „Zum Kaufen“ (Einheiten, Gültigkeit, Preis je Einheit, Hundeauswahl, Bestätigung).
- Alte Fehler behoben:
  - Gültigkeit wurde nie angezeigt (Feld `validity_days` statt `valid_days`).
  - Status erschien englisch.
  - Es gab keine Hundeauswahl.
- Neu `POST /portal/warteliste/{id}/verlassen` (CSRF, `return_to` nur `/portal/...`). Der Button steht auf der Übersicht und der Hundeseite.
- Die Übersicht (`_overview.twig`) zeigt jetzt Meldungen (flash) an. Vorher gingen sie verloren.
- CSS `portal-dogschool.css?v=20261222d`.

### Mobile-API
- `GET /api/portal/mobile/hundeschule/pakete`
- `POST /api/portal/mobile/hundeschule/pakete/{id}/kaufen` mit `{patient_id?}`
  - 200 `{ok, balance_id, message}`
  - 404 bei inaktivem Paket oder fremdem Hund
- `POST /api/portal/mobile/hundeschule/warteliste/{id}/verlassen` → 200 oder 404.

### App 2.0.6
- `screens/dog_packages_screen.dart` (DogPackagesScreen, BalanceCard, Kauf-Sheet mit Hundeauswahl).
- Erreichbar über „Karte kaufen“ in Training & Kurse und „Karten & Pakete“ unter Mehr.
- Warteliste in Training & Kurse: ✕-Knopf, Bestätigung, danach Neuladen.

### Tests (lokal)
- API: Kauf mit/ohne Hund 200 inkl. Rechnung; fremder Hund 404; inaktives Paket 404; Warteliste verlassen 200, doppelt/fremd 404; ohne Token 401.
- Web t10: 8/8 (Kauf, Abbrechen kauft nicht, Warteliste verlassen inkl. Meldung, kein fremder Redirect). Regression Trainer 8/8, Paket 9 7/7, Therapeut 5/5, Handy ohne Überlauf, CI 10/10.
- Flutter: 33/33.
- Offen: Live-Test mit echtem Hundeschul-Konto, APK auf echtem Gerät.
