# Ausgabenverwaltung (mit OCR-Belegerfassung)

## Beschreibung
Strukturierte Ausgabenerfassung mit automatischer Beleg-Texterkennung (OCR) — vorher komplett undokumentiert.

## Status
**implemented** (verifiziert 2026-07-01, Tiefenaudit)

## Relevante Dateien im Repo
- `app/Controllers/ExpenseController.php`
- `app/Services/ReceiptParserService.php` (OCR/Text-Parsing)

## Funktionsumfang
- Felder: Datum, Beschreibung, Kategorie (Praxisbedarf, Miete, Fortbildung, Marketing, Bürobedarf, Software, Fahrtkosten, Versicherungen, Steuern, Sonstiges), Lieferant, Nettobetrag, Steuersatz (19/7/0 %), automatische Bruttoberechnung, Notizen
- **Belegfoto-Upload**: PDF/JPG/PNG/WEBP, max. 10 MB, tenant-gescoped gespeichert
- **OCR-Vorschau** (`previewReceipt()`): Beleg wird vor dem Speichern geparst — Datum, Betrag, Steuersatz, Lieferant werden automatisch extrahiert und dem Formular vorgeschlagen
- Ausgaben fließen direkt in den Steuerexport ein (siehe [[07-features/tax-export-pro]]), inkl. Beleg-Referenzierung im ZIP-Export

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- OCR-Ergebnis ist ein Vorschlag, keine automatische Übernahme ohne Nutzerbestätigung — Fehlinterpretation muss korrigierbar bleiben.

## TODOs
- Fachlichen Soll-/Ist-Vergleich ergänzen.
- E2E-Flow dokumentieren.

## Verlinkungen
- [[07-features/tax-export-pro]]

## Bugfix 2026-12-21: Ausgabe bearbeiten → 404 (Support #35)
- Ursache: `templates/expenses/form.twig` schickte beim Bearbeiten `_method=PUT`; `Router` wertet `_method` aus
  (`app/Core/Router.php`), es gab aber nur `POST /ausgaben/{id}` → keine Route → 404. Anlegen war nicht betroffen.
- Fix: `_method=PUT` aus dem Formular entfernt + zusätzlich `PUT /ausgaben/{id}` → `ExpenseController::update`
  (für noch geöffnete alte Seiten). Sonst nutzt kein Template `_method`.
- Getestet lokal (Playwright): anlegen → bearbeiten → Betrag ändern → 302 auf /ausgaben, Wert in DB geändert;
  ebenso mit nachträglich eingefügtem `_method=PUT`.
