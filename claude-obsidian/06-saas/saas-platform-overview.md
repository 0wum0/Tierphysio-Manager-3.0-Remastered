# SaaS Platform Overview

## Beschreibung
Admin-Plattform für Tenants, Pläne, Lizenz-API, Provisioning und SaaS-Abrechnung.

## Zweck
Trennung zur Praxis-App dokumentieren und SaaS-only Verantwortungen schützen.

## Relevante Dateien im Repo
- `saas-platform/app/Routes/web.php`
- `saas-platform/app/Services/TenantProvisioningService.php`
- `saas-platform/app/Services/PaymentService.php`
- `saas-platform/app/Repositories/TenantRepository.php`
- `saas-platform/cron/cron_runner.php`

## Datenfluss
SaaS Admin UI → SaaS Controller/Service → SaaS DB + Tenant-Provisioning + Lizenz/API + Zahlungsprozesse.

## Wichtige Regeln
- In `saas-platform` kein `$db->prefix()` verwenden.
- Tenant-Prefix wird dort als String-Parameter weitergereicht.

## Risiken
- SaaS/Praxis-Verantwortungen werden vermischt.
- Lizenz- oder Zahlungslogik unabsichtlich gebrochen.

## Tenant-seitige Routen (therapano.de)

Alle öffentlichen Routen für Kunden werden in `TenantAuthController` und `TenantAccountController` verwaltet.
In `saas-platform/app/Routes/web.php` registriert:

| Route | Methode | Controller |
|---|---|---|
| `/` | GET | TenantAuthController::landing |
| `/login` | GET/POST | TenantAuthController::loginForm/login |
| `/logout` | GET | TenantAuthController::logout |
| `/forgot-password` | GET/POST | TenantAuthController::forgotForm/forgotSubmit |
| `/reset-password` | GET/POST | TenantAuthController::resetForm/resetSubmit |
| `/account` | GET | TenantAccountController::index |
| `/account/update` | POST | TenantAccountController::update |
| `/account/change-password` | POST | TenantAccountController::changePassword |
| `/account/change-plan` | POST | TenantAccountController::changePlan |

## E-Mail System

- `MailService` liest SMTP-Kreds aus ENV: `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`
- Willkommens-E-Mail wird in `TenantProvisioningService::provision()` gesendet
- Mail-Fehler werden seit Branch `claude/saas-email-password-reset` per `error_log()` geloggt (vorher still geschluckt)
- DB-Spalten `reset_token` + `reset_token_expires_at` in `tenants`-Tabelle per Migration `002_tenant_auth_columns.sql`

## TODOs
- SaaS-Feature-Gating und Plan-Matrix separat dokumentieren.
- SMTP-Konfiguration auf Produktion verifizieren (MAIL_HOST etc. in .env)

## Verlinkungen
- [[06-saas/tenant-provisioning]]
- [[08-billing/billing-and-stripe]]
- [[01-architecture/multi-tenant-and-domains]]

## SaaS-Admin UI-Überarbeitung (Dez 2026)
- Neue Schicht `saas-platform/public/css/admin-pro.css` + `public/js/admin-pro.js`, geladen **nach** `admin-premium.css` in `templates/layouts/base.twig`.
- **Ursachen der groben Ansichtsfehler:** SmartAdmin-Grid (`--menu-width: 18rem`, Header 88px) und Premium-Sidebar (15rem, Header 56px) waren uneins →
  48px-Lücke zwischen Sidebar und Inhalt, überstehendes Header-Logo, doppeltes Logo (Header + Sidebar), abgeschnittenes Sidebar-Suchfeld.
  Jetzt: `html, body { --menu-width: 15rem; --app-header-height: 3.5rem }`, Logo nur im Header (Desktop), Sidebar-Logo nur mobil.
- `#topbar-update-btn` war immer sichtbar (`.btn-system { display:flex !important }` überschrieb das inline `display:none`) → eigene Regel.
- Kontrast: `--tp-tx-2/--tp-tx-3` angehoben (waren ~2:1), Hellmodus-Varianten für `.badge-*`, `.s-*`, `.cat-*`, `.badge-inv-*`, Bootstrap-Badges
  (`bg-secondary/warning/success/...`), `.text-warning`, `.settings-nav`. Regel: **neue Badges immer mit Hell- UND Dunkelvariante definieren.**
- Mobil: Tabellen werden unter 640px zu Karten (`admin-pro.js` setzt `data-label`, bündelt Zellen in `.ap-cell`; Opt-out: `no-stack`; Tabellen mit
  Eingabefeldern werden nicht umgebaut), Werkzeugleisten umbrechen, Menü-Knopf dezent, kompaktes Logo.
- Seiten mit eigener Überschrift im Inhalt: Seitenkopf wird per JS zur kleinen Orientierungszeile (`.subheader--crumb`), keine doppelte Überschrift.
- Markup-Fehler: `admin/migration/import.twig` hatte ein überzähliges `</div>` (schloss `.page-inner` zu früh → Inhalt ohne Rand, 12px Überlauf).
- Prüfung ohne DB: Twig-Harness (Platzhalter-Daten) + Playwright-Audit über alle 37 Admin-Seiten (Dunkel/Hell × Desktop/Handy):
  Überlauf, abgeschnittener Text, Kontrast. Offen: Landing-/Register-/Login-Seiten der Plattform, Seiten mit echten Daten (Diagramme, Stripe-Einstellungen).

### Support-Bubble + Design-Feinschliff (Dez 2026)
- Schwebende Chat-Bubble unten rechts auf **jeder** SaaS-Admin-Seite (`templates/layouts/base.twig`, nur eingeloggt): Liste offener Anfragen (Badge = wartet auf Antwort), Verlauf, direkt antworten (Strg+Enter). Assets: `public/css/support-bubble.css`, `public/js/support-bubble.js`.
- JSON-Endpunkte (Session-Auth + CSRF): `GET /api/admin/support/threads`, `GET /api/admin/support/threads/{id}` (markiert gelesen), `POST /api/admin/support/threads/{id}/reply`. Antwort nutzt `FeedbackController::storeAdminReply()` – identisch zur Detailseite (Notification, Push, Kunden-Mail).
- Praxis-Nachrichten sind in der DB HTML-escaped gespeichert → API dekodiert sie, JS rendert per textContent.
- `admin-pro.css` Abschnitt 19: Tiefe/Schatten, Tabellen, Formulare, Fokusringe, Dropdown/Modal, Scrollleisten, Seiteneintritt. Keine Animation mit Fill-Mode `both/forwards` auf `.page-inner > *` (würde Stacking-Context erzeugen, Dropdowns verschwinden).

### Öffentliche Seiten neu (Dez 2026)
- Ein Designsystem für alle öffentlichen Seiten: `public/css/public-pro.css` + `public/js/public-pro.js` (keine Abhängigkeiten, Bootstrap/Icons lokal statt CDN, kein GSAP mehr; `landing.css/js` entfernt).
- Layouts: `layouts/landing.twig` (Landing, Registrierung), `layouts/public.twig` (Rechtstexte, behält `tenant_name`-Logik), neu `layouts/auth.twig` (Split-Screen für `/login`, `/admin/login`, Passwort vergessen/zurücksetzen – Formulare, Feldnamen und Actions unverändert).
- Robustheit: Inhalte sind ohne JS sichtbar (`html.no-js`); Reveal per IntersectionObserver mit Sicherheitsnetz; `prefers-reduced-motion` schaltet Animationen ab. Vorher blieb die Landing leer, wenn das GSAP-CDN blockiert war.
- Animationen: Hero-Produktfenster (3D-Neigung per Maus, Linie zeichnet sich, schwebende Chips), wechselndes Hero-Wort, Marquee, Zähler, Spotlight-Karten, FAQ mit Höhenanimation, Scroll-Fortschritt, Sticky-Nav.
- Preiskarten sind klassenbasiert (`.pp-plan`), Plan-Daten/Variablen unverändert. Fehlerseiten (403/404) und Demo (`demo/index.twig`) nutzen noch das alte Design.

### Support-Chat: WhatsApp-Stil, Anhänge, Status (Dez 2026)
- Bubble (`support-bubble.js/css`) und Chat-Fenster der Praxis (`storage/themes/smart-tierphysio/layout.twig`, Tab „Meine Anfragen“) zeigen Verläufe wie WhatsApp: Blasen links/rechts, Tageswechsel, Uhrzeit, Haken (✓✓ blau = von der Praxis gelesen).
- **Anhänge in beide Richtungen** (Bilder, PDF, Word/Excel/PowerPoint, TXT/CSV/ZIP, max. 10 MB; Bild per Einfügen oder Drag & Drop). Speicher: `storage/feedback/`, Metadaten in `feedback_replies.attachment_*` (Migration `074`, zusätzlich Self-Heal per `ensureReplyAttachmentColumns()` in beiden FeedbackControllern). Auslieferung: Admin `GET /admin/feedback-file/{id}`, Praxis `GET /feedback/reply-file/{id}` (nur eigener Mandant).
- Bubble-Kopf: Praxisname ist Link auf `/admin/tenants/{tenant_id}`; Auswahlfeld ändert den Bearbeitungsstand (`POST /api/admin/support/threads/{id}/status`); „Erledigt/Geschlossen“ entfernt die Anfrage aus der Bubble-Liste.
- Handy: Panel folgt `visualViewport` (Tastatur verdeckt nichts mehr).
- 403/404 und Demo (`errors/*.twig`, `demo/index.twig`) im neuen Markendesign, lokales Bootstrap statt CDN.

### Review Dashboard + Praxen (Dez 2026)
- **Dashboard-Umsatzverlauf** hatte eine falsche Monatslogik (`MONTH(started_at) <= Monat` ignorierte das Jahr) → jetzt Datumsvergleich; Jahresabos zählen anteilig (1/12), `SubscriptionRepository::revenueThisMonth()` = MRR inkl. Jahresabos.
- Top-Praxen: keine Dubletten mehr bei mehreren aktiven Abos; Tarif-Verteilung „Ohne Tarif“ statt leerem Label; Monatsnamen deutsch.
- Chart.js lokal (`public/js/vendor/chart.umd.js`) statt CDN, Diagramme theme-abhängig (Hell/Dunkel), Hinweis statt leerer Fläche wenn nicht ladbar.
- **Praxen-Liste**: Suche und Seitenzahl hingen nicht zusammen (Suche ignorierte Paginierung, max. 50, ohne Abo-Daten) → `TenantRepository::listFiltered/countFiltered`, Status-Filter mit Zählern, Suche auch nach Ort, deutsche Statusnamen, Praxisname verlinkt, URL-Encoding der Suche.
- `sa/scripts/core/smartApp.js`: Absturz wegen fehlendem `.main-content` auf jeder Admin-Seite behoben (stoppte die restliche SmartAdmin-Initialisierung).
- Churn („Kündigungen diesen Monat“) zählt Praxen mit Status `cancelled` und `updated_at` im Monat – ungenau, solange es kein `cancelled_at` gibt (TODO).
- **Praxis-Zustand überall sichtbar:** Makro `templates/admin/_macros.twig` (`ui.state(status)`) zeigt neben dem Praxisnamen Pillen für Gesperrt/Gekündigt/Pausiert/Ausstehend – in Praxen-Liste (plus farbiger Zeilenmarker), Detailseite (plus Hinweisbanner), Dashboard (Zahlungen, Feedback), Feedback-Liste/-Detail, Umsatz, Praxis-Cron und Support-Bubble. Queries liefern dafür `tenant_status`. Abo-Status wird bei gesperrten/gekündigten Praxen nicht mehr daneben angezeigt (widersprach sich).

### Komplett-Review SaaS-Admin (Dez 2026)
- Geprüft: alle Admin-Templates rendern (Dunkel/Hell, Desktop/Handy) ohne Überlauf/Rohtext; alle Routen haben vorhandene Controller-Methoden; alle Twig-Dateien kompilieren; alle POST-Formulare tragen CSRF.
- Gefunden/behoben: Mahnung-Fälligkeitsdatum falsch vorbelegt (`date('Y-m-d','+7 days')` ist Zeitzone, kein Offset) in `invoices/dunning.twig`; `PraxisCronController::updateToken` ohne CSRF-Prüfung; Pastellfarben (für Dunkel gedacht) im Hellmodus unlesbar → Override-Block in `admin-pro.css` (Abschnitt 20); Praxis-App-Support-Fenster in Hell weiß-auf-weiß (`storage/themes/smart-tierphysio/layout.twig`, jetzt Bootstrap-Variablen statt fester Weißtöne).
- **OFFEN (Sicherheit, bewusst nicht geändert, Rückfrage an Inhaber):** `GET /admin/repair-all-tenants/{secret}` (`DataMigrationController::repairAllTenantsEmergency`) ist ohne Login erreichbar und nur durch ein fest einprogrammiertes Geheimwort geschützt.
