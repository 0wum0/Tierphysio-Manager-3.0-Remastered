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
- Automatischer Sweep über alle 127 Seiten (Dez 2026) fand und behob: Besitzerportal lud `smartApp.js` ohne dessen Module
  (`ListFilter`, `smartSlimScroll`, Waves, Sortable → JS-Fehler auf JEDER Portalseite, restliche Initialisierung brach ab;
  jetzt Module geladen + `ListFilter`-Init in `smartApp.js` abgesichert); Rechnung bearbeiten: gleiche Spaltenversatz-Korrektur wie
  "erstellen"; `var(--bs-light)` kippt im Dark-Mode nicht (weiße Karte mit hellem Text im Steuerexport) → in pro-polish.css umgebogen;
  Kalender-Statistik-Label Kontrast; Eingangsmeldung-Aktionsleiste umbricht mobil.
- Offen: Flutter-App, Kalender-Detailansichten, echte Browser-Prüfung mit Live-Daten (Sweep lief mit Fake-Daten, Diagramm-Libs blockiert).

### Fixes nach Praxis-Meldung (Dez 2026)
- **Dropdowns hinter dem Inhalt:** `view-transition-name` auf `.app-header` erzeugte einen Stacking-Context → Nachrichten-/Benachrichtigungs-/Profil-Menü
  wurden vom Seiteninhalt überdeckt. Entfernt (nur `.app-sidebar` behält einen Namen). **Regel:** keine `view-transition-name` auf Elemente mit Dropdowns.
- **Mobil-Menü schließt bei Klick daneben:** `layout.twig` hatte den SmartAdmin-Backdrop (`.backdrop[data-toggleclass=app-mobile-menu-open]`) nicht → ergänzt.
- **Dashboard:** Verschieben (Sortable) nur ab 992px; mobil/Tablet feste Reihenfolge per CSS `order` (Termine → Geburtstage → Umsatz → Aktivität → Rest),
  unabhängig vom serverseitig gespeicherten Desktop-Layout. Es gibt aktuell kein eigenes Ausgaben-Panel auf dem Dashboard.
- **Patienten-Dialog mobil:** Info-Karte (Foto neben Patientendaten, Besitzer darunter), Tab-Leisten ohne Scrollbalken mit Rand-Ausblendung, Upload-Formular
  einspaltig, Vollansicht-Dialog als Vollbild mit abgedunkeltem Hintergrund.


### Pro Design – Praxis- und Hundeschul-App (Dez 2026)
- Neue Veredelungsschicht `public/assets/css/pro-design.css` + `public/assets/js/pro-design.js`, geladen NACH Theme, `bridge.css` und `pro-polish.css` (Theme-Layout `storage/themes/smart-tierphysio/layout.twig` und Fallback `templates/layouts/base.twig`). Praxis- und Hundeschul-App teilen sich dieses Layout.
- Anknüpfung an die Markenfarbe Lila `#886ab5`; Tokens `--pd-*` für Hell/Dunkel (Fläche, Karten, Linien, Schatten). Sidebar mit Verlauf, aktivem Marker und Hover-Bewegung; ruhige Kopfzeile (Schatten erst beim Scrollen, Klasse `pd-scrolled`).
- Karten/Panels/Kennzahlen mit Tiefe und Hover; Buttons mit Verlauf; Formulare, Tabellen, Tabs, Seitenzahlen, Dropdowns, Modals (Einblend-Animation + Blur-Backdrop), Scrollleisten vereinheitlicht.
- Bewegung: Seitenkopf und Karten blenden gestaffelt ein (IntersectionObserver, Sicherheitsnetz nach 2,2 s, ohne JS sichtbar), Kennzahlen zählen hoch (`.stat-card-value`), Tabs blenden ein. `prefers-reduced-motion` schaltet alles ab.
- Regeln: KEIN `backdrop-filter`/`transform`/`view-transition-name` auf der Kopfzeile oder Elementen mit Dropdowns (Stacking-Context, Dropdowns verschwänden hinter dem Inhalt); Animationen mit Fill-Mode `backwards`; `.kpi-filter-card` ist ein Link-Wrapper und darf keine Kartenoptik bekommen.

### Pro Design – Bereichs-Schichten (Dez 2026, Teil 2)
- `public/assets/css/pro-areas.css` (nach `pro-design.css`): Kalender (Statistik-Kacheln, FullCalendar-Variablen/Buttons/Events/Heute-Marker), Akte-Zeitverlauf, Tabs mobil scrollbar, Hinweise (`alert-*`), Support-Knopf, Fortschrittsbalken.
- `public/assets/css/portal-pro.css`: **Besitzerportal** (Aurora-Hintergrund, Glas-Kopfzeile, Pillen-Navigation, **mobile Tab-Leiste unten** – dafür darf `.portal-topbar` mobil KEIN `backdrop-filter` haben, sonst bindet es `position:fixed`), Tierkarten, Login/Passwort/Einladung; dieselben Klassen (`login-wrap`, `login-card`, `btn-login`) gelten auch für die Praxis-Login-Seiten (`templates/auth/*`).
- Öffentliche Formulare: Klassen `pf-*` (`pf-shell`, `pf-head`, `pf-card`, `pf-check`) – umgesetzt in `templates/dogschool/booking/public_form.twig` / `public_thanks.twig` (vorher unstyled, Bootstrap per CDN → jetzt lokal).
- Geladen in: Theme-Layout, `templates/layouts/base.twig`, `plugins/owner-portal/templates/portal_layout.twig` und den Portal-Einstiegsseiten.
- Geprüft: alle 127 Seiten ohne horizontalen Überlauf am Handy (390 px).
