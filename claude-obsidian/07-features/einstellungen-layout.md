# Einstellungen – Layout (seit 2026-12-07)

Datei: `templates/settings/index.twig`. **Nur Optik/Navigation geändert, alle Formulare/Felder unverändert**
(Bestandsliste von Formular-Actions, Feldnamen, Bereichs-IDs vor/nach verglichen: identisch).

## Aufbau
- `.stg-shell` = Raster: links `.stg-side` (Menü), rechts `.stg-main` (Kopfzeile + alle `#tab-*`-Bereiche).
- Menü gruppiert: Praxis & Team (Firma, Benutzer, Datenschutz) · Finanzen (Finanzen & Rechnungen, PDF-Design) ·
  Kommunikation (E-Mail-Versand=smtp, E-Mail-Vorlagen, Geburtstagsgrüße) · Behandlung/Training (Behandlungs-/Trainingsarten,
  Hausaufgaben/Übungsvorlagen) · System (Darstellung, Integrationen, Plugins). Jeder Eintrag mit Kurzbeschreibung (`data-desc`).
- **Umschalt-Logik unverändert kompatibel:** Container behält `class="settings-tabs" id="settingsTabs"`, Knöpfe
  `class="settings-tab" data-tab="…"` → Theme-Skript (storage/themes/smart-tierphysio/layout.twig) funktioniert weiter;
  eigenes Skript im Template schaltet zusätzlich selbst um (falls anderes Layout), setzt Kopfzeile, wertet `?tab=…` aus
  (Controller-Redirects wie `/einstellungen?tab=pdf` öffnen jetzt wirklich den Bereich), sonst sessionStorage.
- Handy (<992px): Menü wird zur Auswahl „Bereich ▾“ (aufklappbar, schließt bei Auswahl/Escape/Außenklick).
- 992–1600px: kompaktes Menü ohne Beschreibung; <1500px: E-Mail-Vorlagen- und PDF-Editor mit Vorschau untereinander.
- Animation nur über opacity (kein transform → Bootstrap-Modals in den Bereichen bleiben korrekt positioniert).

## Hinweise
- `#tab-updates` (Datenbankversionen) ist wie zuvor über keinen Menüpunkt erreichbar – bewusst unverändert gelassen.
- Neue Bereiche: Knopf im passenden `stg-group`-Abschnitt ergänzen (Klasse `settings-tab`, `data-tab`, `data-desc`,
  Spans `.stg-ico/.stg-label/.stg-desc`) + `<div class="settings-tab-content" id="tab-…">` innerhalb `.stg-main`.
- TODO: Gleiche Überarbeitung in der Praxis-App (Flutter) – Erinnerung für 2026-12-14 gesetzt; dort außerdem Versicherung beim
  Tier + Datenschutz-Checkbox beim Anlegen vor Ort.
