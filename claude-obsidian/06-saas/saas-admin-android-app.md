# SaaS-Admin Android-App (Dez 2026)

Quelle: `android_admin/` (Kotlin, Material 3, minSdk 26, targetSdk 34, Paket `de.therapano.admin`). Fertige APK: `releases/TheraPano-Admin-v1.0.1.apk`.

## Architektur
- Native Hülle um die vorhandene SaaS-Verwaltung `https://therapano.de/admin` (WebView) – bewusst KEINE zweite Implementierung der Funktionen: jede Admin-Funktion (inkl. Support-Bubble, Rechnungen, Tarife, Einstellungen) ist sofort verfügbar und bleibt automatisch aktuell.
- App-Modus der Weboberfläche: User-Agent-Zusatz `TheraPanoAdminApp/<Version>` → `html.in-app` (Skript in `saas-platform/templates/layouts/base.twig`, CSS Abschnitt 21 in `saas-platform/public/css/admin-pro.css`): Web-Kopfzeile und Seitenleiste werden ausgeblendet, die native Navigation übernimmt.
- Native Navigation: Bottom-Bar (Übersicht, Praxen, Support, Rechnungen, Mehr) + Bottom-Sheet „Alle Bereiche“ (alle Admin-Routen aus der Seitenleiste, Export-Seiten, Einstellungen, Abmelden, Im Browser öffnen).
- Native Zusatzfunktionen: Datei-Upload (Kamera/Galerie/Dateien) für den Support-Chat, Download-Manager, Pull-to-Refresh (im offenen Support-Chat deaktiviert über JS-Brücke `TPAdmin.bubbleOpen`), Offline-Ansicht, Edge-to-Edge, Tastatur-Handling, Biometrie-/Geräte-PIN-Sperre (+ `FLAG_SECURE`), Support-Badge.
- Benachrichtigungen: WorkManager alle 15 Min. (`SupportPoller`) ruft `GET /api/admin/support/threads` mit den WebView-Cookies ab und meldet, wenn `waiting` steigt. Kein FCM/Push-Server nötig; echte Sofort-Push wären über den vorhandenen push-thera-Dienst nachrüstbar.
- Externe Links/`tel:`/`mailto:` öffnen außerhalb der App; nur Host `therapano.de` bleibt in der WebView.

## Signieren / Bauen
- Release-Signatur über `android_admin/keystore.properties` (+ `.jks`), beides NICHT im Repo (`android_admin/.gitignore`). Ohne diese Dateien entsteht eine unsignierte APK. Updates müssen mit demselben Schlüssel signiert und mit höherem `versionCode` gebaut werden.
- Build-Umgebung (Cloud-Session): Android SDK 34 unter `/opt/android-sdk`, `gradle :app:assembleRelease` (Maven Central drosselt gelegentlich mit HTTP 429 → Build wiederholen).

## Offen / Grenzen
- Nicht auf einem Gerät/Emulator getestet (kein KVM in der Build-Umgebung) – Erstinstallation und Anmeldung bitte prüfen.
- Benachrichtigungen sind nicht in Echtzeit (15-Minuten-Raster von Android).
- Domain der Verwaltung steht in `app/build.gradle.kts` (`ADMIN_BASE_URL`).

## Fix v1.0.1: JSON statt Seite
Android-WebView sendet bei jeder Anfrage `X-Requested-With: <Paketname>`. `Core/Controller::requireAuth()/verifyCsrf()` hielt jede Anfrage mit irgendeinem Wert in diesem Header für AJAX und antwortete bei fehlender Sitzung mit JSON (`Session abgelaufen`) statt mit der Weiterleitung zum Login. Behoben serverseitig (nur noch `XMLHttpRequest` zählt) UND in der App (Header wird per `REQUESTED_WITH_HEADER_ALLOW_LIST` entfernt). Merke: AJAX nie an „Header gesetzt“, sondern an den Wert `XMLHttpRequest` knüpfen.
