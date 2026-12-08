# Android-App 2.0 – Neubau „Ruhe & Klarheit“

**Status:** implemented (03.12.2026), Version 2.0.0+21 – Gerätetest durch den Inhaber steht aus.

## Beschreibung
Kompletter Neubau der Praxis-App (`flutter_app`) mit neuem Designsystem und neuer Navigation.
Alle bisherigen Funktionen bleiben erreichbar; Kern-Bildschirme sind neu, Fachmodule übernehmen das neue Theme.

## Designsystem
- `lib/core/theme.dart`: Indigo `#4F5BD5`, Violett `#8A5CC2`, Petrol `#128A7E`, Akzent Koralle; `AppTheme.brandGradient`; Radien 22/14; Material 3 hell + dunkel.
  Die alten statischen Farbnamen (`AppTheme.primary` …) bleiben, damit Alt-Screens weiter kompilieren.
- `lib/ui/kit.dart`: Baukasten (`TpCard`, `TpSliverHeader`, `TpPill`, `TpAvatar`, `TpPhotoAvatar`, `TpStat`, `TpEmpty`, `TpError`, `TpSkeleton`, `showTpSheet`, `tpToast`, `Fmt`, `TpStatus`).
- `lib/ui/dictation.dart`: Diktat-Sheet (record, AAC 16 kHz mono, max. 15 min) + `DictationButton` für jedes Textfeld. Nur Ultra (`ki_assistance`).

## Navigation
- `lib/app/app_shell.dart`: Smartphone = schwebende Leiste (Heute, Kalender, Patienten, Rechnungen, Mehr); ab 900 px Seitenleiste mit allen Bereichen. Hintergrundaufgaben (Polling, Benachrichtigungen, Offline-Prüfung, Google-Sync) wie bisher.
- `lib/app/quick_actions.dart`: Schnellaktions-Knopf (Termin, Patient, Rechnung, Diktat, Tour, Nachricht, Halter, Suche).

## Neue Bildschirme (`lib/app/screens/`)
| Datei | Inhalt |
|---|---|
| `today_screen.dart` | „Heute“: Fokus-Karte (laufender/nächster Termin, Erledigt, Diktat), Aufmerksamkeit, Tagesablauf, Kennzahlen, Umsatz |
| `agenda_screen.dart` | Kalender: Wochenstreifen / Monat, Tageskopf, Tour-Knopf |
| `appointment_editor.dart` | Termin anlegen/bearbeiten als Sheet, `PatientPicker` |
| `patient_list_screen.dart` | Patienten mit Status-Filter (Web-Werte), endlos scrollend |
| `patient_record_screen.dart` | Neue Akte: Hero, Schnellaktionen, Info-Leiste, Modulreihe, Verlauf, Eintrag/Datei |
| `invoice_list_screen.dart` | Rechnungen mit Summenkarten und Filtern |
| `tours_screen.dart` | Tourenplanung mit Karte (flutter_map/OSM), Vorschlag übernehmen |
| `dictation_note_screen.dart` | Diktat direkt in die Akte |
| `search_screen.dart` | Globale Suche inkl. App-Bereichen |
| `notification_center.dart` | Benachrichtigungen |
| `more_screen.dart` | Alle Module, Theme, Abmelden |
| `login_view.dart` | Neuer Login (ohne Domain-Auswahl) |

Die Akte öffnet die bisherigen Fachmodule (Übungen, Befunde, TCP, Berichte, Portal, 3D-Schmerz …) über `/patienten/:id/module/:tab` → `PatientDetailScreen(initialTab)`.
Rechnungsformular: „Aus Terminen übernehmen“ + `appointment_ids` beim Speichern.

## Neue Mobile-Endpunkte
Siehe [[02-api/mobile-api]] – `features`, `diktat`, `touren`, `patients/{id}/unberechnete-termine`; `invoices` POST nimmt optional `appointment_ids`.

## 2.0.1 (04.12.2026) – Rückmeldung Inhaber
- **Splash:** animierter Splash (Pfote, Partikel, Schriftzug) wiederhergestellt (`lib/screens/splash_screen.dart`). Deckkraft-Werte begrenzt (easeOutBack > 1 löste in Debug Assertions aus), Schriftzug per FittedBox für schmale Geräte/große Schrift. Fehler beim Sitzungsladen blockieren den Start nicht.
- **Schreiben in der Akte:** neuer Vollbild-Editor `lib/app/screens/entry_composer.dart` (Behandlung/Notiz, Behandlungsart, Datum, Markierung, Fett/Aufzählung, Textbausteine, Diktat, Entwurf wird auf dem Gerät gesichert, Bearbeiten bestehender Einträge über `timeline/{eid}/update` mit allen Feldern).
  Einstiege: Knopf „Schreiben“, Schreibfeld über dem Verlauf, Schnellaktion „Schreiben“, Antippen eines Eintrags = Bearbeiten.
- Textumwandlung `lib/ui/entry_text.dart` (`plainToHtml`/`htmlToPlain`): Absätze, `- ` Aufzählung, `**fett**`.
- **Shell:** Navigationsleiste nur noch auf den 5 Hauptseiten. Vorher lag sie (extendBody) über den Plus-Knöpfen aller Unterseiten – deshalb war „Eintrag“ in der Akte unsichtbar.
- Tests: 40/40.

## 2.0.2 (04.12.2026) – Zurück-Navigation
- Module aus „Mehr“, Suche und „Heute“ öffnen per `context.push` (Zurück-Pfeil + Zurück-Geste führen zurück). Vorher `context.go` → kein Stapel → System-Zurück beendete die App.
- Sicherheitsnetz `AppShell.backTarget`: ohne vorherige Seite führt Zurück eine Ebene höher (Unterseite → Hauptseite/„Mehr“, Hauptseite → „Heute“). Nur auf „Heute“ schließt die App.
- Tests in `test/shell_navigation_test.dart` simulieren die System-Zurück-Geste.

## 2.0.3 (08.12.2026) – Support-Chat neu + iOS
- Support-Messenger komplett neu im V2-Design, gleicher Stand wie der Web-Messenger (s. [[feedback-system]] → „Mobile-API + App-Messenger“).
  Vorher hatte die V2-App gar keinen Support-Zugang (der alte Feedback-Knopf hing an der nicht mehr gerouteten `ShellScreen`).
- iOS: lokale Benachrichtigungen jetzt auch auf iOS (Darwin-Einstellungen, Erlaubnis nach dem Login), Gerätename „TheraPano iOS“ beim Login. Details [[ios-apps]].
- Tests: 54/54.

## Noch im alten Aufbau (neues Theme)
Halter, Rechnungsdetail/-formular, Akte-Module, Einstellungen, Nachrichten, Warteliste, Kurse, Statistik usw.
Alte Dateien `screens/shell_screen.dart`, `dashboard_screen.dart`, `login_screen.dart` … sind nicht mehr geroutet, aber noch von Tests genutzt.

## Tests
`flutter test`: 25/25 (inkl. `test/redesign_screens_test.dart`). `flutter analyze`: 0 Fehler.

## Lokaler APK-Build (03.12.2026)
- Mit **Flutter 3.47.6** bauen (wie CI). Flutter 3.50 verlangt Gradle ≥ 9.3.1 und passt nicht zur aktuellen Android-Konfiguration.
- `pubspec.lock` muss mit 3.47.6 erzeugt sein, sonst scheitert `pub get --enforce-lockfile` in der CI.
- `THERAPANO_PREVIEW=true` → Paket `de.tierphysio.manager.preview`, Name „TheraPano Vorschau“, Debug-signiert, installierbar neben der Store-App.
- Bei Maven-Central-Drosselung (HTTP 429) half ein lokales Gradle-Init-Skript mit Googles Maven-Central-Spiegel (nicht im Repo).

## TODOs
- [ ] Gerätetest auf echtem Android-Telefon (Diktat-Mikrofon, Karte, Uploads)
- [ ] Halter-, Rechnungsdetail- und Einstellungs-Screens ebenfalls im neuen Stil neu bauen
- [ ] Alte, nicht mehr geroutete Screens entfernen, wenn die Tests umgestellt sind
- [ ] CI-Flutter-Version (3.47.6) auf aktuelle Version anheben

## Verlinkungen
- [[04-flutter/flutter-app]] · [[07-features/diktat]] · [[07-features/tourenplanung]] · [[07-features/rechnung-aus-terminen]]
