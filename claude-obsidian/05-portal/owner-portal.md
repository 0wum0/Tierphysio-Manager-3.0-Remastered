# Owner Portal

## Beschreibung
Besitzerportal für Tierhalter inkl. Nachrichten, Befunde, Rechnungen, Termine, Hausaufgaben.
Web-Portal (session-basiert) + Flutter Mobile App (token-basiert, seit Commit 0133cb9).

> **04.12.2026 – Anmeldesperre überarbeitet:** Nur noch *Fehl*versuche zählen; erfolgreiche Anmeldung löscht die Fehlversuche der E-Mail
> (`OwnerPortalRepository::clearAttempts`). Sperre: ≥ 5 Fehlversuche je E-Mail **oder** ≥ 20 je IP in 15 Minuten (gleitendes Fenster;
> vorher 5 je E-Mail-oder-IP → Mobilfunk-NAT sperrte Fremde). `secondsUntilUnlocked()` liefert die echte Restzeit:
> Mobile-API antwortet `429 {error, retry_after}` + Header `Retry-After`; Web-Login zeigt einen Countdown und sperrt den Knopf;
> Portal-App zählt herunter („Bitte warten · 4:32“) und gibt den Knopf selbst wieder frei.

> **04.12.2026:** Eigenständige Portal-App `portal_app/` komplett neu gebaut (Version 2.0.0) – siehe [[07-features/portal-app-v2]]. API unverändert.

## Auth-Architektur (Commit 0133cb9)

### Web-Portal (session-basiert)
- `POST /portal/login` → Session-Cookie → `owner_portal_user_id` in Session
- Controller-intern: `requireOwnerAuth()` prüft Session

### Flutter-App (token-basiert, NEU)
- `POST /api/portal/mobile-login` → JSON `{token, email, name, owner_id, practice_type, ...}`
- Token wird in `{PREFIX}owner_portal_users.mobile_token` gespeichert (90 Tage gültig)
- Alle `/api/portal/mobile/*` Endpoints: `Authorization: Bearer {token}`
- `OwnerAuthController::requireMobileAuth()` — sucht Token in allen `*_owner_portal_users` Tabellen
- `POST /api/portal/mobile-logout` — löscht Token aus DB

### Migration 068
- `mobile_token VARCHAR(64) NULL` und `mobile_token_expires DATETIME NULL` auf `owner_portal_users`

## Flutter Screens (alle rewritten, Commit 0133cb9)
- `owner_portal_login_screen.dart` — animated warm login
- `owner_portal_dashboard_screen.dart` — shimmer, stat cards, animated menu
- `owner_portal_pets_screen.dart` — hero cards, modal pet detail
- `owner_portal_appointments_screen.dart` — animated cards, status badges
- `owner_portal_invoices_screen.dart` — invoice cards, PDF download
- `owner_portal_messages_screen.dart` — thread list, FAB new thread
- `owner_portal_thread_screen.dart` — WhatsApp-style chat bubbles (NEU)
- `owner_portal_befunde_screen.dart` — befund cards, PDF button
- `owner_portal_homework_screen.dart` — exercise cards, video/PDF links (NEU)

## API Endpoints (Flutter → Backend)
| Endpoint | Methode | Beschreibung |
|---|---|---|
| `/api/portal/mobile-login` | POST | Login, gibt Token zurück |
| `/api/portal/mobile-logout` | POST | Token löschen |
| `/api/portal/mobile/dashboard` | GET | Stats: Tiere, Rechnungen, Termine, Nachrichten |
| `/api/portal/mobile/tiere` | GET | Tierliste des Besitzers |
| `/api/portal/mobile/tiere/{id}` | GET | Tierdetail |
| `/api/portal/mobile/termine` | GET | Terminliste |
| `/api/portal/mobile/rechnungen` | GET | Rechnungsliste |
| `/api/portal/mobile/rechnungen/{id}/pdf` | GET | PDF-URL |
| `/api/portal/mobile/befunde` | GET | Befundbögen |
| `/api/portal/mobile/befunde/{id}/pdf` | GET | PDF-URL |
| `/api/portal/mobile/hausaufgaben` | GET | Hausaufgabenpläne |
| `/api/portal/mobile/nachrichten` | GET | Thread-Liste |
| `/api/portal/mobile/nachrichten/ungelesen` | GET | Ungelesene Nachrichten count |
| `/api/portal/mobile/nachrichten/{id}` | GET | Thread + Nachrichten |
| `/api/portal/mobile/nachrichten/{id}/antworten` | POST | Antwort senden |
| `/api/portal/mobile/nachrichten/neu` | POST | Neuen Thread erstellen |
| `/api/portal/mobile/profil` | GET | Profilinfos (+ `contact` mit Anschrift) |
| `/api/portal/mobile/profil` | POST | Eigene Kontaktdaten ändern |
| `/api/portal/mobile/profil/passwort` | POST | Passwort ändern |
| `/api/portal/mobile/einwilligungen` | GET | Einwilligungen (DSGVO + Hundeschule) |
| `/api/portal/mobile/tiere/{id}` | POST | Tierdaten ändern |
| `/api/portal/mobile/tiere/{id}/foto` | POST | Tierfoto hochladen (multipart `photo`) |
| `/api/portal/mobile/tiere/{id}/verstorben` | POST | Tier als verstorben melden |

Details Selbstverwaltung: [[portal-selbstverwaltung]]

## Relevante Dateien
- `plugins/owner-portal/OwnerAuthController.php` — mobileLogin/mobileLogout/requireMobileAuth
- `plugins/owner-portal/OwnerPortalMobileController.php` — alle API-Datenpunkte (NEU)
- `plugins/owner-portal/ServiceProvider.php` — Route-Registrierung
- `plugins/owner-portal/OwnerPortalRepository.php` — DB-Zugriff
- `flutter_app/lib/services/owner_portal_auth_service.dart` — Token-Persistenz, Login/Logout
- `flutter_app/lib/services/api_service.dart` — portalGet/portalPost/portalLogin*
- `flutter_app/lib/screens/owner_portal/*` — alle Portal-Screens
- `saas-platform/migrations/068_portal_mobile_token.sql`

## Wichtige Regeln
- Portal-Auth-System KOMPLETT getrennt von Praxis-App-Auth (kein Token-Sharing)
- Mobile-Token in `owner_portal_users.mobile_token` — NICHT in `api_tokens`
- `OwnerPortalAuthService` in main.dart als Provider registriert — nicht vergessen
- Portal-Domain: `app.therapano.de` (mobile API unter app.therapano.de/api/portal/*)
- Session-Auth (Web) und Token-Auth (Mobile) koexistieren — kein Umbau der Web-Auth

## Portal-Admin Hausaufgaben — Bekannte Pitfalls

### Bootstrap Modal Stacking (Mai 2026, gefixt)
`/portal-admin/Tiere/{id}/Hausaufgaben` nutzt verschachtelte Modals.
Regel: **immer `getOrCreateInstance(el)` statt `new bootstrap.Modal(el)`**.
Nach `hidden.bs.modal` eines Sub-Modals: `body.modal-open` und Backdrop für das Eltern-Modal wiederherstellen.
Details: `claude-obsidian/10-bugs/known-bugs.md`

## TODOs
- ~~Profil-Passwort-Änderung Backend-Endpoint implementieren~~ (vorhanden)
- ~~Tierfoto-Upload via API ergänzen~~ (04.12., [[portal-selbstverwaltung]])
- Praxis-App: sichtbarer Hinweis bei `pet_deceased`

## Verlinkungen
- [[07-features/whatsapp-style-chat]]
- [[07-features/terminbuchung]]
- [[02-api/mobile-api]]

## Hundeschul-Kunden (Trainer-Tenants)
Seit 22.12.2026 eigener Bereich: `/portal/training` (Pläne + Hausaufgaben abhaken) und `/portal/einwilligungen` (online zustimmen), Hunde-Dashboard. Details: [[hundeschule-erweiterte-funktionen]] → Paket 7.
Halter-App (ab 2.0.4): gleicher Bereich als „Training & Kurse“ + „Einwilligungen“, Schnittstellen `/api/portal/mobile/hundeschule*` → Paket 8.
Ab 2.0.5: Kurse direkt in der App buchen + handschriftliche Unterschrift bei Einwilligungen (Web + App) → Paket 9.
Ab 2.0.6: Karten & Pakete in der App kaufen, Warteliste selbst verlassen (Web + App), Web-Paketseite neu → Paket 10.
