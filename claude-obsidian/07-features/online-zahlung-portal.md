# Online-Zahlung im Besitzerportal

Stand: 2026-12-03 · Roadmap P1. Geld geht immer **direkt an die Praxis** (kein Durchlauf über TheraPano).

## Einrichtung (Praxis → Einstellungen → Finanzen → „Online-Zahlung im Besitzerportal“)
- `online_pay_transfer` (Standard an): Überweisung mit **GiroCode** (EPC-QR), nutzt `bank_iban`/`bank_bic`/`company_name`. Nur aktiv bei gültiger IBAN (Prüfsumme).
- `online_pay_paypal_me`: PayPal.me-Name → Link mit vorausgefülltem Betrag (Bestätigung manuell durch die Praxis).
- `online_pay_stripe_enabled` + `online_pay_stripe_secret`: eigenes Stripe-Konto der Praxis (sk_… oder eingeschränkter rk_…). Schlüssel wird **nie** ausgegeben (Feld leer = unverändert, „löschen“ = entfernen). Mobile-API `settingsGet` gibt nur eine Whitelist aus.

## Ablauf für Tierhalter
Portal → „Meine Rechnungen“ → **💳 Bezahlen** (nur offene/überfällige Rechnungen > 0 €, keine Stornorechnungen) → Seite `/portal/rechnungen/{id}/bezahlen` mit den freigeschalteten Wegen.
Stripe: `POST …/bezahlen/karte` → Stripe Checkout (Zahlarten laut Stripe-Dashboard) → Rücksprung `…/bezahlt?session_id=` → Prüfung bei Stripe → Rechnung **bezahlt** + Verlaufseintrag „online bezahlt“ beim Patienten.

## Sicherheit / Bestätigung ohne Webhook
`OnlinePaymentService::verifyStripeSession()` akzeptiert nur Sessions aus der eigenen Tabelle `{prefix}online_payments` (lazy angelegt), prüft Rechnungs-ID, `payment_status=paid`, Betrag in Cent und Währung EUR. Nachprüfung offener Sessions (≤ 3 Tage) beim Öffnen von `/rechnungen` (`syncPending`) → auch Lastschrift/abgebrochene Rücksprünge werden erfasst. Rücksprung-URLs nur auf portal./app.therapano.de.

## Code
- `app/Services/OnlinePaymentService.php` (EPC-Payload, QR-SVG über TCPDF2DBarcode, IBAN-Prüfung, Stripe Checkout/Verify, markPaid)
- `plugins/owner-portal/OwnerPortalController.php` (`invoicePay`, `invoicePayStripe`, `invoicePaid`), Routen in `ServiceProvider.php`
- `plugins/owner-portal/templates/owner_invoice_pay.twig`, Knopf in `owner_invoices.twig`
- Mobile-API `GET /api/portal/mobile/rechnungen/{id}/zahlen`: neues Feld `online` {enabled, pay_url, card, paypal_url, girocode} – alte Felder unverändert.
- Einstellungen: `templates/settings/index.twig`, `SettingsController::update()`
- Test: `tests/ci/run_tests.php` „Online-Zahlung …“

## TODO
- [ ] GiroCode zusätzlich auf das Rechnungs-PDF drucken.
- [ ] Flutter-Besitzer-App: Feld `online` nutzen (Knopf „Online bezahlen“ → pay_url).
- [ ] Optional Stripe-Webhook für sofortige Bestätigung.
