# TheraPano Admin – Android-App (SaaS-Verwaltung)

Native Android-Hülle (Kotlin, Material 3) um die komplette SaaS-Verwaltung `https://therapano.de/admin`.
Alle Funktionen der Web-Verwaltung stehen sofort zur Verfügung – ohne doppelte Pflege.

## Was die App kann
- Native Navigation (Übersicht, Praxen, Support, Rechnungen, Mehr) + Menü „Alle Bereiche“ mit jedem Admin-Bereich
- Web-Kopfzeile/-Seitenleiste werden im App-Modus ausgeblendet (User-Agent `TheraPanoAdminApp`, CSS `html.in-app` in `saas-platform/public/css/admin-pro.css`)
- Support-Chat-Bubble inkl. Foto-/Dokument-Upload (Kamera, Galerie, Dateien), Downloads über den Download-Manager
- Pull-to-Refresh (im geöffneten Support-Chat automatisch aus), Offline-Ansicht, Fortschrittsbalken
- Hintergrund-Benachrichtigungen für Support-Anfragen, die auf Antwort warten (alle 15 Min., nutzt `GET /api/admin/support/threads`)
- Badge am Support-Tab, optionale Biometrie-/PIN-Sperre (inkl. Screenshot-Schutz), Abmelden, „Im Browser öffnen“

## Bauen
```bash
export ANDROID_HOME=/opt/android-sdk        # SDK 34 + build-tools 34.0.0
cd android_admin
gradle :app:assembleRelease                  # signiert, wenn keystore.properties vorhanden ist
```
`keystore.properties` und die `.jks`-Datei gehören NICHT ins Repository (`.gitignore`). Ohne sie entsteht eine unsignierte Release-APK.
Server-Adresse: `buildConfigField ADMIN_BASE_URL` in `app/build.gradle.kts`.

## Updates der App
Mit demselben Schlüssel signieren und `versionCode` erhöhen, sonst lässt sich eine installierte App nicht überinstallieren.
