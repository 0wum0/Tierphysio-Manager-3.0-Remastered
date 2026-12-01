# Web App (Praxis)

## Beschreibung
Server-rendered Praxisoberfläche (Twig) mit klinischem und dogschool-spezifischem UI.

## Zweck
Dokumentiert UI-Referenzverhalten, das Flutter fachlich spiegeln muss.

## Relevante Dateien im Repo
- `templates/layouts/base.twig`
- `templates/dashboard/*`
- `templates/settings/index.twig`
- `templates/dogschool/*`
- `app/Controllers/*Controller.php`

## Datenfluss
Browser → Web-Routen → Controller → Repositories → Twig-Template.

## Wichtige Regeln
- Web ist fachliche Referenz für mobile Flows.
- CSRF in POST-Formularen.
- Feature-Flags steuern sichtbare Menüs/Funktionen.

## Risiken
- UI-Änderungen ohne API-Angleich erzeugen Drift zu Flutter.

## TODOs
- Kritische Screens als Prozesskarten dokumentieren (Patient, Rechnung, Termine).

## Verlinkungen
- [[04-flutter/flutter-app]]
- [[07-features/terminbuchung]]
- [[07-features/kurs-system-hundeschulen]]

## UI-Polish-Schicht (Dez 2026)
- `public/assets/css/pro-polish.css` + `public/assets/js/pro-polish.js`, geladen nach `bridge.css` in
  `storage/themes/smart-tierphysio/layout.twig` (produktives Layout!) und `templates/layouts/base.twig` (Fallback).
- Inhalt: weiche Seitenwechsel (CSS View Transitions, Sidebar/Header bleiben stehen), ruhige Tabellen (keine Gitterlinien,
  heller `.table-light`-Kopf im Dark-Mode korrigiert), einheitliche Kennzahlen-Karten (gleiche Label-Höhe), Fokus-/Button-Übergänge,
  `prefers-reduced-motion`.
- Mobil: kein horizontales Scrollen mehr (9px-Überlauf behoben), dezenter Menü-Knopf, Panel-Header umbrechen, Chat-Button
  verdeckt keine Inhalte, Tabellen werden unter 640px automatisch zu Karten (`data-label` per JS; Opt-out: Klasse `no-stack`).
- Rechnung erstellen: Positions-Spaltenköpfe fluchten mit den Eingaben (Lösch-Button feste 36px), Positionen stapeln mobil.
- Formulare: Absende-Knopf zeigt Ladezustand und verhindert Doppel-Absenden (8 s Sperre; Opt-out: `data-no-lock`).
- Prüfen ohne DB: Twig-Harness mit Stub-Funktionen + Playwright-Screenshots (siehe Session-Notiz; nicht im Repo).
- Offen: weitere Seiten (Patient-Detail, Einstellungen, Kalender, Besitzerportal, Flutter) noch nicht systematisch geprüft.
