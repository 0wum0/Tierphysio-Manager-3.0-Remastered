# Rechnung: Zahlungsart (Bar / Überweisung) nachträglich ändern

Stand: 2026-12-21 · Anlass: Support-Ticket #61 (Pilotpraxis, Jahresabschluss Kasse).

## Problem
Eine bereits als „bezahlt“ (per Überweisung/Rechnung) markierte Rechnung ließ sich nicht auf **Bar** umbuchen.
„Bezahlt per“ gab es nur auf der Detailseite (`templates/invoices/show.twig`, seit 2026-12-07) –
nicht im Rechnungs-Fenster der Liste und nicht im Inline-Status-Select.

## Lösung
- `templates/invoices/index.twig`: Status-Formular im Rechnungs-Fenster (`.tp-inv-status-form`) zeigt bei Status „Bezahlt“
  den Block `.tp-inv-paid-wrap` mit `payment_method` (rechnung/bar) und `paid_at` (max. heute).
- Inline-Select in der Liste: Auswahl „Bezahlt“ öffnet jetzt das Rechnungs-Fenster mit diesem Block
  (statt direkt per fetch zu speichern), damit die Zahlungsart immer gewählt wird.
- `InvoiceController::updateStatus()`: war die Rechnung schon bezahlt und bleibt bezahlt → nur Zahlungsart/Datum ändern,
  Timeline-Eintrag „Zahlungsart geändert“ (nur bei echter Änderung), Flash, Redirect auf `/rechnungen/{id}`.
  Kein zweiter Push und kein doppelter „bezahlt“-Timeline-Eintrag. Kein Storno, Rechnungsnummer bleibt.
- Barzahlungen-KPI und DATEV-Kassenbuch zählen `status='paid' AND payment_method='bar'` → Umbuchung wirkt dort sofort.

## Bedienung
Rechnungen → Zeile anklicken → Status „Bezahlt“ → „Bezahlt per: Bar“ → Datum prüfen → „Status speichern“.
Alternativ auf der Detailseite.

## Getestet
Lokal per Playwright (Inline-Select → Fenster, Überweisung speichern, danach auf Bar umbuchen, DB + Timeline geprüft).

## Offen
- [ ] Gleiche Umbuchung in der Flutter-Praxis-App / Mobile-API anbieten.

## Nachbesserung 21.12.2026 (Ticket #61 wieder geöffnet)
- **Ursache, warum „Bar“ bei der Praxis nicht ankam:**
  - Auf `/rechnungen` lief zuerst der Diagramm-Code (ApexCharts vom CDN).
  - Ohne geladenes ApexCharts (CDN blockiert, z. B. Tracking-Schutz im Browser) brach das ganze Skript ab.
  - Folgen: Das Feld „Bezahlt per“ wurde bei „Bezahlt“ nicht eingeblendet, sodass immer Überweisung gespeichert wurde. Außerdem blieb „Lade Positionen…“ hängen.
- **Fix:**
  - Diagramme nur mit `typeof ApexCharts !== 'undefined'`.
  - Die Status-Auswahl hat jetzt direkt **„Bezahlt – Überweisung“ (`paid_rechnung`)** und **„Bezahlt – Bar (Kassenbuch)“ (`paid_bar`)**. Das gilt im Rechnungs-Fenster, auf der Detailseite und in der Listen-Auswahl.
  - Der Server zerlegt das in `status=paid` + `payment_method` (`InvoiceController::splitPaidStatus`, für `/status` und `/status-inline`).
  - Ohne JavaScript ist nur noch das Datum ein Zusatzfeld.
  - Das alte Feld „Bezahlt per“ ist entfernt. Der Parameter `payment_method` wird weiter akzeptiert (z. B. von der App).
  - Positionen und Vorschau laden jetzt beim Öffnen des Fensters (`show.bs.modal`), nicht nur beim Klick auf die Tabellenzeile.
- **Getestet (lokal, ApexCharts absichtlich blockiert):**
  - Bezahlt Überweisung → Bar über das Fenster.
  - Detailseite zurück auf Überweisung.
  - Listen-Auswahl „Bezahlt – Bar“ öffnet das Fenster mit vorgewählter Option.
  - Offen → Bezahlt – Bar mit eigenem Datum.
  - Inline „Überfällig“.
  - Die Barzahlung-Kennzahl zählt mit. CI 10/10.
