# SaaS-Admin Android-App v2.0.0 (nativ, Dez 2026)

Quelle: `android_admin/` (Kotlin 2.0, **Jetpack Compose**, Material 3, minSdk 26, targetSdk 34, Paket `de.therapano.admin`). Fertige APK: `releases/TheraPano-Admin-v2.0.0.apk`. (v1.0.x war eine WebView-Hülle und ist abgelöst.)

## Architektur
- **Native Oberfläche** (Compose): Login, Dashboard (animierte Linien-/Balken-/Donut-Charts, Count-up, Skeleton-Shimmer), Praxen (Suche, Statusfilter, Detail mit Aktionen aktivieren/sperren/reaktivieren/kündigen), Support-Chat (WhatsApp-Stil, Bild-/Dokument-Upload beidseitig, Status ändern, Praxis-Link), Rechnungen (Filter, Detail), Pläne, Aktivitätsprotokoll, Einstellungen (App-Sperre, Benachrichtigungen). Dark/Light automatisch, schwebende Pill-Navigationsleiste.
- **Token-API** (`saas-platform/app/Core/ApiAuth.php`, `Controllers/AdminApiController.php`, Routen unter `/api/admin/v1/`): `POST login`, `POST logout`, `GET me|dashboard|tenants|tenants/{id}|invoices|invoices/{id}|plans|activity|web-session`. Token = 64 Hex, in `admin_api_tokens` nur als SHA-256 gespeichert, 90 Tage gültig, Header `Authorization: Bearer` oder `X-Admin-Token`.
- Token-Anfragen befüllen `$_SESSION` nur im Speicher (keine PHP-Session/Cookie), damit bestehende Controller unverändert laufen; CSRF wird für `_api` übersprungen (`Controller::verifyCsrf`).
- Vorhandene Endpunkte werden mitgenutzt: Support (`/api/admin/support/threads…`) und Admin-Aktionen (`/admin/tenants/{id}/activate|suspend|reactivate|cancel`, antworten mit 302 → App folgt Redirects nicht und wertet 2xx/3xx als Erfolg).
- **Ehrlicher Fallback:** Werkzeuge ohne native Ansicht (E-Mail-Vorlagen, Einstellungen, Admin-Verwaltung …) öffnen in einer eingebetteten WebView („Weitere Werkzeuge“), angemeldet über `GET /api/admin/v1/web-session?to=/admin/...` (erzeugt echte Cookie-Session, `to` nur `/admin/...`).
- Benachrichtigungen: WorkManager alle 15 Min. (`SupportPoller`), Meldung wenn `waiting` steigt. Kein FCM.

## Signieren / Bauen
- Keystore `android_admin/keystore.properties` + `.jks` NICHT im Repo. Updates brauchen denselben Schlüssel und höheren `versionCode` (aktuell 3).
- `cd android_admin && ANDROID_HOME=/opt/android-sdk gradle :app:assembleRelease` (Maven Central 429 → wiederholen).

## Offen / Grenzen
- Server-Änderungen (ApiAuth, AdminApiController, Routen) müssen VOR dem Login in der App deployt sein; Tabelle `admin_api_tokens` legt `ApiAuth::ensureTable` selbst an.
- Backend nicht gegen echte DB, App nicht auf Gerät/Emulator getestet (nur Build + Signatur geprüft).
- Benachrichtigungen nur im 15-Minuten-Raster.
- `/admin/repair-all-tenants/{secret}` ist jetzt nur noch für angemeldete Admins erreichbar.

## Fix v2.0.1: Absturz beim Start
`Theme.TheraPanoAdmin.Starting` erbt von `Theme.SplashScreen` (kein AppCompat). Ohne `installSplashScreen()` in `MainActivity.onCreate` (vor `super.onCreate`) wird `postSplashScreenTheme` nie angewendet und `AppCompatActivity` wirft sofort „You need to use a Theme.AppCompat theme“. Merke: Splash-Theme als Activity-Theme ⇒ immer `installSplashScreen()` aufrufen.
