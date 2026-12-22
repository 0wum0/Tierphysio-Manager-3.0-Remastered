# SaaS-Admin — Erweiterte Betreiber-Funktionen

## Beschreibung
Sammeldatei für sechs SaaS-Admin-Controller mit substantieller Business-Logik, die bisher nicht
dokumentiert waren. Betreffen den Betreiber (uns), nicht direkt die Praxis-Kunden — relevant für
interne Doku, nicht primär für den TheraTap-Wettbewerbsvergleich.

## Status
**implemented** (verifiziert 2026-07-01, Tiefenaudit)

## Plattform-Analyse (Nutzung + Kunden-Umsatz, seit 2026-12-22)
Siehe [[plattform-analyse]] – `/admin/analytics`, `/admin/analytics/umsatz`, Plattform-Puls auf dem Dashboard, Premium-Design `admin-luxe.css`.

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

## Einzel-Nachricht an eine Praxis / Hundeschule (seit 2026-12-22)
Der Support kann einen einzelnen Kunden von sich aus anschreiben.
- **Einstiege:** `/admin/feedback/neu` (Empfänger-Suche, `?tenant=ID` wählt vor), ✉️-Knopf im Support-Postfach,
  Stift-Knopf im Kopf der Support-Bubble, Knopf „Nachricht senden" auf `/admin/tenants/{id}` (Modal) und „Neue Nachricht" im Reiter Support.
- **Datenmodell:** `feedback` mit `type = category = 'direct'`, `status='in_progress'`, `user_name='TheraPano Support'`,
  `is_read=1`, `unread_replies=1`; die erste Nachricht steht in `feedback.message` (keine doppelte Admin-Antwort).
  Optionaler Anhang als `feedback_replies`-Zeile (admin, leerer Text).
- **ENUM:** `FeedbackController::ensureDirectType()` hängt `'direct'` beim ersten Senden an die ENUMs `type`/`category` an
  (bestehende Werte/Default bleiben). Keine Migrationsdatei nötig.
- **Zustellung:** E-Mail `MailService::sendSupportMessage()` an `tenants.email` (unabhängig vom Schalter
  „E-Mail bei Antworten"), Push über `notifyTenantUser` an bis zu 5 aktive Nutzer (`{prefix}users`, Admins zuerst), nur wenn Push-Server aktiv.
  Erfolgsmeldung nennt E-Mail-/Push-Ergebnis.
- **Praxis-Seite (Haupt-App):** Thread-API liefert für `direct` `sender_type='admin'`, `sender_name='TheraPano Support'`;
  Liste `last_sender` fällt ohne Antworten auf `admin` zurück. Messenger: ✉️ „Nachricht vom Support", bleibt unter
  „Meine Anfragen", Praxis kann antworten und als erledigt markieren. Praxis-App (Flutter) nutzt dieselbe API —
  Beschriftung in `support_common.dart` ergänzt (greift ab nächster APK; ältere APKs zeigen es bereits richtig als Support-Nachricht).
- **Admin-Ansicht:** `show()`/`apiThread()` zeigen die erste Nachricht bei `direct` als Support-Blase.
- **Test (lokal):** senden → Zähler am Support-Knopf → Chat sichtbar → Praxis antwortet → Antwort im Admin; App-API geprüft.
  E-Mail-Versand lokal ohne Mailserver nicht geprüft.

## Support-Bubble v4 + Galerie-Blasen (Dezember 2026)

**Warum Bilder einzeln erschienen:** Pro Datenbankzeile (`feedback_replies`) gibt es nur einen Anhang. Schickt die Praxis mehrere Dateien,
entstehen mehrere Zeilen (erste mit Text, weitere mit leerem Text) → wurden als einzelne Nachrichten angezeigt.

**Lösung (nur Anzeige, kein Schema-Umbau):** Nachrichten **ohne Text mit Anhang**, die innerhalb von **5 Minuten** auf eine Nachricht derselben Seite
(Praxis/Support) folgen, werden zu **einer Blase mit Galerie** zusammengefasst (2er-Raster, bei 3 Bildern erstes breit, ab 5 Bildern „+N“; Dokumente als Liste; „N Dateien · Uhrzeit“).
Umgesetzt an drei Stellen:
- Admin-Detailseite `admin/feedback/show.twig` über `FeedbackController::groupMessages()` (PHP, Variable `bubbles`; `replies` bleibt für „Für Claude kopieren“) + Bildvorschau mit Blättern (←/→, Esc)
- Admin-Bubble `public/js/support-bubble.js` (JS `group()`)
- Praxis-Messenger `templates/partials/support_messenger.twig` (JS `groupMsgs()`), Lightbox ebenfalls mit Blättern

**Support-Bubble v4** (`public/css/support-bubble.css`, `public/js/support-bubble.js`, Markup in `templates/layouts/base.twig`, Cache-Version `?v=4`):
- FAB mit Verlauf, Hover-Label („3 Anfragen warten“), Puls + Zähler
- Liste: Suche (Praxis/Betreff/Text/Nutzer/#ID), Filter **Wartet / Alle offen / Dringend** mit Zählern, farbige Initialen-Avatare, roter Punkt bei „wartet“, Priorität, Art, Status, relative Zeit
- Verlauf: Infozeile (Art, Priorität, Nutzer, Seite mit Link, Plattform, „Details →“), gruppierte Blasen mit Avatar, Links klickbar, Statusnotizen der Praxis („✅ Als erledigt markiert“) als mittige Zeile
- Antworten: **Textbausteine** (⚡), **mehrere Dateien** (Auswahl, Drag & Drop, Strg+V, Vorschau-Chips), **„Senden & erledigt“** (✓-Knopf; ohne Text = nur erledigt), Enter sendet
- Fenster vergrößerbar (`localStorage sb_wide`), Handy Vollbild wie bisher (visualViewport)
- API additiv: `/api/admin/support/threads` liefert zusätzlich `type`, `user_name`; `/threads/{id}` im `thread` zusätzlich `type`, `priority`, `user_name`, `current_url`, `platform`, `created_at`
- `/threads/{id}/reply` neue optionale Felder `notify=0|1` und `mail_text`: bei Mehrfach-Sendung benachrichtigen nur die letzte Teil-Nachricht (eine E-Mail/Push statt einer pro Bild); `mail_text` liefert den Text für die Mail, wenn die letzte Teil-Nachricht nur eine Datei ist. Ohne die Felder Verhalten wie bisher.

## Praxis-Übersicht & Detailansicht neu (2026-12-08)

**Übersicht `/admin/tenants`** (`templates/admin/tenants/index.twig`)
- Kennzahlen-Kopf: Praxen/aktiv, Testphase (endet ≤ 7 Tage), MRR (`RevenueRepository::mrr()`), Neu im Monat/Kündigungen, offene Support-Anfragen.
- Suche (Taste `/`), Sortierung `?sort=new|oldest|name|trial|login|idle`, Status-Reiter, Schnellfilter `?flag=trial_soon|trial_over|idle|never|founder|no_db` (mit Anzahl).
- Liste ↔ Kacheln (localStorage `tn_view`), farbige Initialen-Avatare, Status-Streifen, Testphasen-Countdown mit Balken, „Letzter Login vor X T.", Badge offene Tickets, Aktionsmenü (Öffnen, Bearbeiten, Support, Aktivitätslog, E-Mail, kopieren, Telefon).
- CSV-Export der aktuellen Auswahl: `?export=csv` (Semikolon, UTF-8 BOM, Audit-Log `tenant.export_csv`).
- `TenantRepository::listFiltered/countFiltered` haben optionale Parameter `$sort`, `$flag` (abwärtskompatibel); `hasColumn()` prüft Spalten wie `last_login_at`/`is_founder`, die per Migration kommen; `flagCounts()`.

**Detail `/admin/tenants/{id}`** (`show.twig`)
- Hero mit Avatar, Kontakt, Status-/Plan-/Lizenz-/Sonderpreis-Pillen, Kennzahlen (Plan & Preis, Lizenz-Countdown, letzter Login, Support, Kunde seit).
- Reiter (per `#hash` verlinkbar): Übersicht · Abo & Lizenz · Funktionen · Support · Technik · Verlauf.
- Neu: letzte Support-Anfragen der Praxis (`feedback.tenant_id`, ohne Broadcasts), Nutzungszahlen (nur `COUNT(*)` aus `{prefix}patients/owners/appointments/invoices/users`, keine Inhalte), Kopier-Knöpfe (E-Mail, Präfix, UUID), Testphase-Schnellwahl 14/30/90/365 mit Datumsvorschau, Health-Check läuft beim Öffnen von „Technik" automatisch, Feature-Flag-Suche + Speicher-Rückmeldung, Hinweisbanner bei Testphase ≤ 7 Tage oder abgelaufen.
- Alle bisherigen POST-Formulare (activate, suspend, reactivate, cancel, delete, set-trial, set-grandfathered, set-founder, license, run-migrations, repair, features) unverändert mit CSRF übernommen. Löschen liegt in „Technik → Gefahrenzone" (nur superadmin), Kündigen im ⋯-Menü.
- Gemeinsame Styles in `_tenant_css.twig` (nur `--tp-*` Variablen → hell & dunkel), Makros `_tenant_macros.twig`, Paginierung `_pager.twig`.

TODO: Nutzungszahlen ggf. um Speicherplatz (Storage-Ordnergröße) ergänzen; Impersonation („Als Praxis anmelden") existiert nicht — bewusst nicht gebaut.
