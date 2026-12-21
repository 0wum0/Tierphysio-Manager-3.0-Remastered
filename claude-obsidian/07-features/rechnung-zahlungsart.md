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
