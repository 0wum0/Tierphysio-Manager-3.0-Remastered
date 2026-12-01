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
