# Rechnungsdesign / Invoice-Branding

## Beschreibung
Vollständig individualisierbares Rechnungslayout — Praxen können Rechnungen mit eigenem Logo,
Farben, Schriftart und Texten gestalten. Vorher komplett undokumentiert.

## Status
**implemented** (verifiziert 2026-07-01, Tiefenaudit)

## Relevante Dateien im Repo
- `app/Controllers/SettingsController.php` (Zeile 151–348) — Speicherung aller Branding-Einstellungen
- `app/Services/PdfService.php` (TCPDF-basiert) — Rendering

## Funktionsumfang
- **Logo-Upload**: `SettingsController::uploadLogo()` — tenant-scoped, erscheint in der PDF-Sidebar
- **Farben**: `pdf_primary_color` (Sidebar), `pdf_accent_color` (Akzentlinien), separate Farben für Firmenname, Firmeninfo, Empfänger, Tabellenkopf, Tabellenzellen, Summen-Label, Gesamtbetrag, Fußzeile
- **Typografie**: `pdf_font` (Helvetica/Times/Courier/…), `pdf_font_size`
- **Individuelle Bilder pro Dokumenttyp**: separates Bild für Rechnung, "Vielen Dank"-Text, Quittung, Barzahlung, Erinnerung, Mahnung
- **Firmendaten im PDF**: Anschrift, Telefon, E-Mail, Website, IBAN/BIC, Steuernummer/USt-ID
- **Rechnungsnummernkreis**: `invoice_prefix` + `invoice_start_number` (freie Durchnummerierung)
- **Zahlungskonditionen**: frei konfigurierbarer `payment_terms`-Text
- **Anzeigeoptionen**: Logo/Patient/Chip/IBAN/Steuernummer/Website ein-/ausblendbar, Wasserzeichen (`pdf_watermark`, z.B. "ENTWURF")
- **Freitexte**: Intro-, Schluss- und Fußzeilentext frei editierbar

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- Logo-/Bild-Uploads müssen MIME-validiert und tenant-gescoped bleiben (kein Cross-Tenant-Zugriff auf Branding-Assets).

## TODOs
- Fachlichen Soll-/Ist-Vergleich ergänzen.
- E2E-Flow dokumentieren.

## Verlinkungen
- [[07-features/tax-export-pro]]
- [[07-features/gobd-audit-log]]

## PDF-Schriftzüge pro Praxis getrennt (seit 03.12.2026)
Betrifft die Bilder „Rechnung", „Vielen Dank!", „Quittung", „Barzahlung", „Erinnerung", „Mahnung" (Einstellungen → PDF).
- **Vorher:** Upload nach `public/assets/img/<fester-name>` — ein Ordner für ALLE Praxen (eine Praxis überschrieb das Bild der anderen), Git-getrackt (jeder Deploy setzte Uploads zurück).
- **Jetzt:** `SettingsController::storePdfScriptImage()` speichert in den Praxis-Ordner `tenant_storage_path('uploads')` als `pdf-<art>-<zufall>.<ext>`; Einstellung = `uploads/<datei>`; das vorherige eigene Bild der Praxis wird gelöscht (nie die Standardbilder).
- **Standardbilder** `public/assets/img/rechnung-script.png`, `vielen-dank-script.png`, `barzahlung-script.png` bleiben unverändert (= der Standard, den u. a. Tierphysio Wenzel nutzt) und werden nur noch gelesen. Alte Einstellungswerte (`rechnung-script.png` …) zeigen weiter darauf → nichts geht verloren. `quittung-script.png` existiert nicht (PDF nutzt Text).
- **Lesen:** `PdfService::resolveAssetImg($wert, $standard)` — `uploads/…` → Praxis-Ordner (fehlt die Datei → Standardbild), sonst `public/assets/img/<basename>`. Anzeige in `settings/index.twig` und `invoices/preview.twig`: `uploads/…` → `/uploads/<datei>` (Route `serveStorageFile('uploads')`, wie das Logo), sonst `/assets/img/<datei>`.
