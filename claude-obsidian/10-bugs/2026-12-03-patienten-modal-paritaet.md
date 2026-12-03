# Patienten-Modal: Abgleich mit der alten Akte (2026-12-03)

Anlass: Florian – „Wir nutzen alles ausschließlich über das Patienten-Modal. Im Modal darf nichts fehlen, was in der alten Akte drin war.“

## Vorgehen
Live in der Demo-Praxis: alte Seite `/patienten/8` und Modal (`window.showPatientModal(8)`) per Playwright geöffnet, alle sichtbaren Knöpfe/Reiter/Felder verglichen, danach Quelltext-Abgleich (Adressen/Funktionen).

## Gefunden + behoben
| # | Problem | Schwere | Lösung |
|---|---|---|---|
| 1 | **Speichern im Modal löschte Gewicht, Impfpass-Nr., Versicherung (Art/Gesellschaft/Police), „Verstorben am“** – Felder fehlten im Modal-Formular, `PatientController::update` setzte nicht gesendete Felder leer | **Datenverlust** | Server: nicht gesendete Felder behalten den gespeicherten Wert (Liste in `update()`); Modal: Felder ergänzt + Anzeige im Infobereich (Gewicht, Impfpass, Verstorben am, Versicherung) |
| 2 | Naturheilkunde im Modal nur lesen, bei 0 Einträgen gar nicht sichtbar; Einträge ohne Typ zeigten keinen Namen | Funktion fehlte | „+ Maßnahme“, Bearbeiten ✎, Löschen ✕ im Modal (Fortschritt-Reiter); Endpunkte `/patienten/{id}/naturheilkunde…` antworten bei AJAX mit JSON; Typenliste kommt in `/api/tcp/patienten/{id}/modal-data` als `natural_types` |
| 3 | Therapieberichte: kein „Neuer Bericht“, Bereich ohne Berichte unsichtbar | Funktion fehlte | „+ Neuer Bericht“ → `/patienten/{id}/berichte/neu`, Bereich immer sichtbar |
| 4 | Einzel-Hausaufgaben + Therapieplan-Details + Therapieplan-PDF + „E-Mail senden“ fehlten im Modal (nur neue Hausaufgabenpläne) | Funktion fehlte | Block „Einzel-Hausaufgaben & Therapieplan“ im Hausaufgaben-Reiter (anlegen aus Vorlage/eigene, bearbeiten, löschen, Therapieplan, PDF, E-Mail; E-Mail nur mit Feature `bulk_mail` + Halter-E-Mail) |
| 5 | Hausaufgabe anlegen → **Fehler 500 nach dem Speichern** (auch in der alten Akte): `HomeworkRepository::createPatientHomework` gab String statt int zurück (strict_types) | Bug | `(int)` + `catch (\Throwable)` |
| 6 | Hausaufgabe löschen/Status → **Fehler 500**: `$this->db->rowCount()` existiert nicht (Löschen passierte, Oberfläche meldete Fehler) | Bug | Zeilenzahl vom PDOStatement |
| 7 | Leeres Geburtsdatum wurde als `0000-00-00` gespeichert und im Modal angezeigt | klein | `birth_date` leer → NULL; Anzeige blendet 0000-… aus |

Tests: `tests/ci/run_tests.php` (Hausaufgaben anlegen/löschen/Status). Live getestet 03.12. am Testpatienten „Befundtest Bello“ (ID 8): Felder speichern + zweimal speichern ohne Verlust, Naturheilkunde anlegen/ändern/löschen, Bericht-Link, Hausaufgabe anlegen/ändern/löschen, Therapieplan speichern, PDF (200, application/pdf), keine JS-Fehler.
**Nicht live getestet:** „E-Mail senden“ (Hausaufgaben) – Knopf vorhanden, Versand nicht ausgelöst (Testhalter hat example.com-Adresse).

## Bereits vorher im Modal vorhanden (geprüft)
Akte/Verlauf inkl. Anhänge, Bearbeiten/Löschen von Einträgen, KI-Zusammenfassung, Termine, Rechnung, PDF-Export, Tierarztbericht, Befundbögen, 3D-Schmerzanalyse, Fortschritt (Werte 1–10, Grafik, Vorher/Nachher-Medien), Hausaufgabenpläne, Portal-Checkliste, Foto, Patient löschen.

## Hinweis
Anlegen einer Einzel-Hausaufgabe schickt dem Halter automatisch eine Info-Mail (bestehendes Verhalten, unverändert).
