# Patient-Intake (Öffentliches Anmeldeformular)

## Beschreibung
Öffentlicher Multi-Step-Wizard für Neuanmeldungen mit Admin-Freigabe-Workflow — Gegenstück zu [[07-features/patient-invite]], hier MIT Prüfpflicht.

## Status
**implemented** (verifiziert 2026-07-01, Vollaudit)

## Relevante Dateien im Repo
- `plugins/patient-intake/*` (Controller, Service, Repository, Templates)

## Funktionsumfang
- Multi-Step-Anmeldeformular (öffentlich, kein Login)
- Foto-Upload
- Admin-Eingangspostfach mit Freigabe-Workflow
- Dashboard-Widget + Header-Benachrichtigungen für neue Eingänge

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- Öffentliche Route ohne Auth — Spam-/Missbrauchsschutz prüfen (Vergleich mit [[07-features/online-booking]], das Honeypot + Rate-Limiting nutzt).

## TODOs
- Fachlichen Soll-/Ist-Vergleich ergänzen.
- E2E-Flow dokumentieren.

## Verlinkungen
- [[07-features/patient-invite]]
- [[07-features/online-booking]]

## Update Dez 2026: Datenschutz-Nachweis, Behandlungsvertrag, Kurz-Anamnese
- Migration `004_consent_contract_anamnese.sql`: `privacy_accepted_at/_version`, `contract_accepted_at/_version`,
  `health_conditions`, `medication`, `allergies`, `surgeries`, `vet_name` in `patient_intake_submissions`.
- Formular (`form.twig`): Schritt 3 mit freiwilliger Gesundheits-Anamnese (nur Therapeuten-Tenants); Schritt 4 mit
  Behandlungsvertrag (Volltext aufklappbar) + eigener Pflicht-Checkbox `contract_accepted`; Datenschutz-Checkbox
  jetzt als "Kenntnisnahme" (Art. 6 Abs. 1 lit. b DSGVO). Server lehnt Anmeldung ohne beide Haken ab.
- Versionen der Texte: `IntakeController::PRIVACY_VERSION` / `CONTRACT_VERSION` bei Textänderung erhöhen.
- Vertragsparameter per Settings: `contract_cancellation_hours` (Standard 24), `contract_no_show_percent`
  (Standard 50; 0 = Klausel entfällt).
- `accept()`: übernimmt Datenschutz-Zeitstempel in `owners.gdpr_consent_at`, Anamnese in `patients.notes`.
- Admin-Detailseite zeigt Anamnese + Zustimmungsnachweis (Zeitpunkt, Version, IP).
- **Rechtlich:** Text ist eine Vorlage (Recherche: Ausfallhonorar nur bei Verschulden + tatsächlichem Ausfall,
  ersparte Aufwendungen abziehen, Gegenbeweis vorbehalten; pauschale Klauseln wurden gerichtlich gekippt).
  Vor produktivem Einsatz anwaltlich prüfen lassen. Datenschutzerklärung `/datenschutz` ist weiterhin der Platzhalter-Text.

## Dashboard (Dez 2026)
`DashboardService::getStats()` liefert `new_owners_quarter` und `new_owners_year` (owners.created_at);
Anzeige in der Statistikliste neben "Besitzer gesamt".

## Befunde / Röntgenbilder hochladen (seit 2026-12-03)
Wunsch Praxis Wenzel (Eileen). Gilt für alle Anamnesebögen (Standard, ausführlich, eigene).
- **Formular** (Schritt 3, unter dem Anliegen): Feld `documents[]`, freiwillig, max. **5 Dateien je 15 MB**, nur **PDF, JPG, PNG, WEBP, HEIC/HEIF** (Prüfung per finfo/MIME, nicht per Endung). Auswahl wird mit Größe angezeigt; Browser prüft Grenzen vorab, Server prüft immer.
- **Speicher**: `tenant_storage_path('intake/docs')/befund_<32hex>.<ext>` (pro Praxis getrennt, nicht öffentlich). Spalte `documents_json` in `patient_intake_submissions` (Migration `006_intake_documents.sql`): Liste `{file,name,mime,size}`; Originalname gesäubert (`IntakeController::cleanDocumentName`). Bei mehreren Tieren in einer Anmeldung verweisen alle Zeilen auf dieselben Dateien.
- **Eingangsmeldung**: Karte „Befunde / Röntgenbilder“ mit Vorschau (Bilder) bzw. 📄 (PDF). Abruf nur eingeloggt: `GET /eingangsmeldungen/{id}/befund/{idx}` (inline für PDF/JPG/PNG/WEBP, sonst Download; `?download=1` erzwingt Download). Nur Dateinamen nach Muster `befund_<hex>.<ext>` werden ausgeliefert.
- **Übernehmen**: Dateien werden nach `patients/{id}/timeline/` kopiert und als **ein Verlaufseintrag Typ `document`** „Befunde aus der Online-Anmeldung“ angelegt (Liste der Originalnamen im Text). Fehler hier brechen die Übernahme nicht ab (Log `[PatientIntake] Befunde übernehmen fehlgeschlagen`).
- **Test**: `tests/ci/run_tests.php` (Namen säubern, Filter). Live getestet 03.12. in der Demo-Praxis: .txt abgelehnt, PDF+JPG hochgeladen, in Eingangsmeldung sichtbar/abrufbar, ohne Login → /login, Übernahme → Verlaufseintrag mit beiden Dateien (Testpatient „Befundtest Bello“, Halter „Claude Testanmeldung“).
- Offen: HEIC wird im Browser nicht als Vorschau angezeigt (nur Download). Kein automatisches Löschen der Originale in `intake/docs` (Aufbewahrung wie Anmeldung).
