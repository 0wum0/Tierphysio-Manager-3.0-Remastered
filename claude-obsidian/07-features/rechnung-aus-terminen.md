# Rechnungsentwurf aus Terminen

Stand: 2026-12-03 · Roadmap P1.

## Bedienung
Patienten-Modal → „Rechnung“ → im Rechnungs-Fenster erscheint die Karte **„Unberechnete Termine“** (nur wenn es welche gibt). Alle sind vorausgewählt → „Ausgewählte übernehmen“ legt je Termin eine Position an („<Behandlungsart> am TT.MM.JJJJ“, Preis der Behandlungsart, Behandlungsart vorausgewählt). Beim Speichern werden die Termine mit der Rechnung verknüpft (`appointments.invoice_id`). Wird eine übernommene Position wieder gelöscht, wird der Termin freigegeben. Patient im Fenster gewechselt → Liste lädt neu.

## „Unberechnet“ heißt
- `patient_id` = Patient, Start in der Vergangenheit, letzte 12 Monate
- Status nicht `cancelled`/`noshow`
- `invoice_id` leer **oder** Rechnung gelöscht **oder** Rechnung storniert (`status='cancelled'`) → nach Storno wieder abrechenbar.

## Code
- `InvoiceRepository::findUnbilledAppointments()` / `linkAppointments()` (prüft serverseitig erneut, nur Termine dieses Patienten, max. 100; fehlt die Kalender-Tabelle → leere Liste)
- `InvoiceService` delegiert; `InvoiceController::unbilledAppointments()` → `GET /api/patienten/{id}/unberechnete-termine`
- `InvoiceController::store()` verknüpft `appointment_ids[]` nach dem Anlegen.
- UI: `templates/partials/patient-modal-global.twig` (`#im-apt-card`, `imLoadAppointments`)
- Test: `tests/ci/run_tests.php` „Rechnung aus Terminen …“

## Offen / Ideen
- [ ] Termine ohne Patient (nur Titel) werden nicht erfasst → Hinweis im Kalender „Termin ohne Patient“.
- [ ] Gleiche Karte auch in der Mobile-API (Flutter) anbieten.
