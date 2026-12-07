# SaaS-Admin — Erweiterte Betreiber-Funktionen

## Beschreibung
Sammeldatei für sechs SaaS-Admin-Controller mit substantieller Business-Logik, die bisher nicht
dokumentiert waren. Betreffen den Betreiber (uns), nicht direkt die Praxis-Kunden — relevant für
interne Doku, nicht primär für den TheraTap-Wettbewerbsvergleich.

## Status
**implemented** (verifiziert 2026-07-01, Tiefenaudit)

## Revenue-Analytics
`saas-platform/app/Controllers/RevenueController.php` + `RevenueRepository` — MRR, ARR, ARPU,
Trial-Konversionsrate, Churn pro Monat (12-Monats-Trend), Revenue nach Plan, neue Tenants pro Monat.

## Feature-Gating (3-Ebenen)
`saas-platform/app/Controllers/FeaturesController.php` — (1) globale Kill-Switches je Feature,
(2) Plan-Feature-Matrix (JSON), (3) Per-Tenant-Override. Cache-Invalidierung sofort oder mit 5-Min-TTL.

## SaaS-Rechnungen (GoBD-konform, für Tenant-Abos)
`saas-platform/app/Controllers/SaasInvoiceController.php` — automatische Rechnungsnummern,
PDF-Generierung, Mahnwesen (3 Stufen mit Gebühren), Gutschrift/Storno, DATEV-/Steuer-Export,
Finalisierung mit Bearbeitungssperre.

## Zahlungsanbieter
`saas-platform/app/Controllers/PaymentSettingsController.php` — Stripe UND PayPal (inkl.
Sandbox-Mode), Verbindungstests für beide APIs.

## Zentrale Google-OAuth-Verwaltung
`saas-platform/app/Controllers/GoogleSettingsController.php` — eine zentrale Google-API-Konfiguration
für alle Tenants (Client-ID/Secret/Redirect-URI), Verbindungstest.

## Lizenz-API (Offline-Support)
`saas-platform/app/Controllers/LicenseApiController.php` — Token-Verify/Issue für Offline- bzw.
On-Premise-Betrieb, Features + Offline-Tage werden im Lizenz-Token mitgegeben.

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- Zahlungs-/OAuth-Credentials niemals loggen.

## TODOs
- Bei Bedarf einzelne Module auf eigene Detailseiten ausgliedern.

## Verlinkungen
- [[06-saas/plan-system]]
- [[06-saas/saas-platform-overview]]
- [[08-billing/billing-and-stripe]]

## Support-Nachrichten im Messenger-Stil (seit 2026-12-07)
- `/admin/feedback` = Gesprächsliste wie ein Messenger: Avatar (Initiale, Farbe aus Namenslänge), Praxis, letzte Nachricht
  („Du:“ bei eigener), Uhrzeit/Datum, Zähler ungelesen (Erstnachricht ungelesen + ungelesene Praxis-Antworten), Status-Chip, Betreff.
  Suche (`q`: Praxis, E-Mail, Betreff, Text) und Filter-Chips Alle/Ungelesen/Offen/Erledigt. Sortierung nach letzter Aktivität.
  Statistik-Kacheln und Kategorie-Filter entfallen; Massen-Nachricht = 📢-Knopf.
- `/admin/feedback/{id}` = Chat: Kopfzeile mit Status-Auswahl (sendet sofort, behält interne Notiz), Sprechblasen mit
  Tagestrennern, ✓✓ (blau = gelesen), Anhänge als Vorschau. Eingabe unten mit 📎 (`reply_file`, gleiche Prüfung wie Support-Bubble,
  `saveUpload`), Strg/Cmd+Enter sendet. Details (E-Mail, Plattform, Seite, interne Notiz, Löschen) eingeklappt.
- CSS: `templates/admin/feedback/_messenger_css.twig` (Bootstrap-Variablen, hell/dunkel). Getestet mit Test-DB (Migrationen 001/011/069–074)
  und Screenshots bei 412 px.

### „Für Claude kopieren“ (seit 2026-12-07)
- Im geöffneten Feedback-Gespräch (`admin/feedback/show.twig`) kopiert ein Knopf die Meldung als Klartext: Praxis, Tenant-ID,
  Kennung (tid), Konto-Status, Tarif, Art/Betreff, Melder, Plattform/App-Version, Seite (volle URL), Datum, Ticket-Status,
  Anhang-Hinweis, Nachricht, kompletten Verlauf, interne Notiz. Keine E-Mail-Adressen.
- `FeedbackController::show()` lädt dafür zusätzlich `tenants.tid` und `plans.name/slug` (Fallback-Query ohne Join bei Fehler).
- Kopieren über `navigator.clipboard`, Fallback `execCommand('copy')`.

### Ankündigungen (📢 Massen-Nachricht) nicht mehr als Feedback-Chats (seit 2026-12-07)
- `broadcast()` legt weiterhin pro Praxis einen `feedback`-Eintrag `type='broadcast'` an (Praxis sieht die Nachricht und kann
  antworten), setzt ihn für den Admin aber auf gelesen.
- `FeedbackController::VISIBLE_SQL` (Alias `f`): Broadcast-Gespräche erscheinen im Admin erst, wenn eine Antwort mit
  `sender_type='tenant'` existiert. Angewendet in: Feedback-Liste + Zähler, `apiThreads` (Chat-Menü), `apiUnreadCount`,
  `AdminApiController` (Stats, Tenant-Detail), `DashboardController` (ungelesen, letzte Feedbacks).
- Bereits gesendete Ankündigungen ohne Antwort verschwinden dadurch automatisch aus der Liste (Daten bleiben erhalten).
