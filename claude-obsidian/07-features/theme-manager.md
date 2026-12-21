# Theme-Manager

## Beschreibung
Tenant-individuelle Custom-Themes per ZIP-Upload — CSS/Twig-Layout-Override ohne Code-Deploy.

## Status
**implemented** (verifiziert 2026-07-01, Vollaudit)

## Relevante Dateien im Repo
- `plugins/theme-manager/ThemeManager.php`
- `plugins/theme-manager/ThemeController.php`
- `bundled-themes/material-pro/` (mitgeliefertes Beispiel-Theme)

## Funktionsumfang
- ZIP-Upload für komplette Custom-Themes (CSS/Twig)
- Tenant-spezifische Aktivierung
- Mindestens ein mitgeliefertes Theme ("material-pro")

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten — Theme-Upload muss gegen Path-Traversal/Zip-Slip abgesichert sein.

## TODOs
- Fachlichen Soll-/Ist-Vergleich ergänzen.
- Sicherheitsreview des ZIP-Upload-Pfads dokumentieren (Zip-Slip-Schutz verifizieren).

## Verlinkungen
- [[03-web/web-app]]

## Material Pro 3 „Obsidian & Jade“ (Dez. 2026)
- Dateien nur in `plugins/theme-manager/bundled-themes/material-pro/` (layout.twig, theme.css, theme.json, preview.svg, `assets/` mit Schriften). Die alte, veraltete Kopie in `storage/themes/material-pro/` wurde entfernt, weil storage vor bundled gewinnt.
- **Unabhängig von SmartAdmin:**
  - `layout.twig` setzt `html.tp-mp`, und jede Regel in theme.css ist darauf begrenzt.
  - Markup und JS bleiben die von SmartAdmin, sodass alle Funktionen identisch bleiben.
- **Wichtiger Bugfix:**
  - Viele Seiten überschreiben `{% block head %}` ohne `parent()`. Dadurch fiel das Theme-CSS dort weg, und Material Pro sah fast wie SmartAdmin aus.
  - Lösung: Das SmartAdmin-Layout hat jetzt einen leeren Block `theme_head` (vor `head`), und Themes hängen sich dort ein. Seiten dürfen `theme_head` nie überschreiben.
- **Design:**
  - Farben: Jade-Verlauf `#22c7b2 → #0a7e72`, Champagner `#c9a86a`, Indigo `#6f7cff`.
  - Seitenleiste in beiden Modi Obsidian.
  - Hintergrund mit Aurora-Verläufen.
  - Schriften: Manrope (Überschriften/Zahlen) und Inter (Text). Beide liegen lokal unter `/theme-assets/material-pro/assets/` (OFL, keine Google-Verbindung).
- **Überschriebene Variablen:**
  - `--pd-*`, `--bs-*`, `--primary-*`, `--accent*`
  - `--chart-color-*`, außerdem die Defaults von Chart.js und ApexCharts (`window.Apex`).
- **Regeln:**
  - Kein transform/filter auf Elementen, die Dropdowns enthalten.
  - Dropdown-Animation nur über opacity, weil Popper `transform` nutzt.
  - Modal-Inhalt ohne `overflow:hidden`.
  - Bei Änderungen an theme.css `?v=` in layout.twig hochzählen.
- **Getestet (lokal, Playwright):**
  - Seiten: Dashboard (Hundeschule und Praxis), Patienten, Rechnungen, Kalender, Halter, Einstellungen, Design.
  - Modi: Hell und Dunkel (echter Umschalter); Dropdown, Modal und Handy-Ansicht (iPhone 13). Keine JS-Fehler.
  - SmartAdmin vorher/nachher pixelgleich, abgesehen vom animierten Logo.
