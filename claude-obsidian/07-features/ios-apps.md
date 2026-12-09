# iOS-Apps (Praxis-App + Portal-App)

Stand: 08.12.2026 · Apple-Developer-Account vorhanden · noch kein Build auf einem Apple-Gerät getestet.

Beide iOS-Apps sind **dieselben Flutter-Projekte** wie Android (V2-Design, gleicher Funktionsstand):
- Praxis-App `flutter_app/` – Bundle-ID `de.therapano.app`, Name „TheraPano“, Version aus `pubspec.yaml`.
- Portal-App `portal_app/` – Bundle-ID `de.therapano.portal` (iOS, Entscheidung Inhaber 09.12.; vorher `de.therapano.therapanoPortal`), Name „TheraPano Portal“.
  Android behält seine bisherige Paket-ID (Play-Store-Kontinuität).

## Was im Projekt vorbereitet ist (08.12.)
- `ios/Podfile` (beide): `platform :ios, '13.0'`, Plugins auf 13.0 gezogen; `Flutter/Debug|Release.xcconfig` binden die Pods-Konfiguration ein.
- `Info.plist`:
  - Praxis: Kamera, Fotos, Mikrofon (Diktat)
  - Portal: Kamera, Fotos
  - beide: `LSApplicationQueriesSchemes` (tel, mailto, sms, http(s), whatsapp für `canLaunchUrl`) und `ITSAppUsesNonExemptEncryption=false` (nur HTTPS, keine Exportfrage bei jedem Upload)
- Portal-Icons ohne Alphakanal (App Store lehnt transparente 1024er-Icons ab); `remove_alpha_ios: true` in `flutter_launcher_icons`.
- Praxis-App:
  - lokale Benachrichtigungen jetzt auch unter iOS (`DarwinInitializationSettings`, Erlaubnis in `requestPermission()` nach dem Login)
  - Gerätename „TheraPano iOS“
  - In-App-Update (APK) bleibt Android/Windows-only
- Kontolöschung in der App (Richtlinie 5.1.1(v)) ist nicht nötig: beide Apps haben keine Registrierung, Konten legt die Praxis bzw. der SaaS an.

## Build & TestFlight: `.github/workflows/ios-release.yml`
- Start: GitHub → Actions → „iOS App“ → *Run workflow* (Auswahl beide/praxis/portal, Upload ja/nein) oder Tag `ios-v*`.
  Bewusst nicht bei jedem Push (macOS-Minuten sind teuer).
- Runner `macos-15`, Flutter 3.47.6, `flutter test`, `flutter build ios --no-codesign`, danach `xcodebuild archive` + `-exportArchive`:
  - automatische Signierung mit App-Store-Connect-API-Schlüssel (`-allowProvisioningUpdates`)
  - Export mit `destination=upload` direkt zu App Store Connect
- Build-Nummer = `github.run_number` (steigt automatisch), Version = `pubspec.yaml`.
- Ohne Secrets: nur Test + unsignierter Build als Kompilierprüfung.

### Einmalige Schritte (Inhaber, nicht im Chat!)
1. developer.apple.com → Identifiers: App-IDs `de.therapano.app` und `de.therapano.portal` anlegen. Xcode kann sie mit Admin-Schlüssel auch selbst registrieren.
2. App Store Connect → Apps → „+“ → beide Apps mit diesen Bundle-IDs anlegen.
3. App Store Connect → Benutzer und Zugriff → Integrationen → API-Schlüssel (Rolle **Admin**) erzeugen, `.p8` herunterladen.
4. GitHub → Settings → Secrets → Actions:
   - `APPLE_TEAM_ID`
   - `APP_STORE_CONNECT_KEY_ID`
   - `APP_STORE_CONNECT_ISSUER_ID`
   - `APP_STORE_CONNECT_KEY_P8` (Dateiinhalt)
5. Workflow starten → nach ca. 10–30 Min. Verarbeitung erscheint der Build in TestFlight.

## Für die App-Prüfung (Review) nötig
- Demo-Zugang für Apple (Praxis-Login und Portal-Login), nur in App Store Connect hinterlegen, **nie im Repo**.
- Datenschutz-URL, Support-URL, Screenshots (6,7"/6,5" iPhone, 12,9" iPad, da `TARGETED_DEVICE_FAMILY = 1,2`), App-Datenschutz-Angaben.

## TODOs
- [x] Bundle-IDs festgelegt: `de.therapano.app`, `de.therapano.portal` (09.12.)
- [ ] Inhaber: App-Einträge + API-Schlüssel + Secrets anlegen
- [x] Erster Workflow-Lauf ohne Signatur: beide Apps grün (09.12., Lauf 48199829778). Vorher behoben: Flutter-Download-Abbruch (Wiederholung eingebaut), Test-Datenbank für Bild-Cache auf macOS (`databaseFactoryFfi`)
- [ ] Erster signierter Lauf mit Apple-Secrets + Upload zu TestFlight
- [ ] Gerätetest per TestFlight: Kamera/Galerie, Diktat (Mikrofon), Benachrichtigungen, Karte, Datei-Öffnen (PDF im Support)
- [ ] Optional: Push über APNs statt nur lokaler Benachrichtigungen

## 2026-12-09 – Signatur ohne Testgerät
- Signierter Lauf scheiterte: Xcode wollte beim Archivieren ein *Development*-Profil anlegen („Your team has no devices…“).
- Lösung: Archiv wird unsigniert gebaut (`CODE_SIGNING_ALLOWED=NO`), signiert wird erst beim `-exportArchive` mit Methode `app-store-connect` (Verteilungszertifikat/-profil per API-Schlüssel, kein iPhone nötig).
- iOS-Mindestversion in beiden Apps auf 15.0 angehoben (Podfile + pbxproj), passend zu dem, was Flutter im CI ohnehin setzt.
- Erster echter Upload: Signatur klappte, App Store Connect lehnte ab („built with iOS 18.5 SDK … must be built with iOS 26 SDK“). Workflow läuft jetzt auf `macos-26` und wählt das neueste Xcode 26. Ab April 2027 verlangt Apple Xcode 27 → dann Runner/Xcode anheben.
- Fehler hinter `| tail` wurden verschluckt (falsche Erfolgsmeldung) → `shell: bash` (pipefail) als Standard im iOS-Job.
- **2026-12-09: Erster erfolgreicher Upload beider Apps zu App Store Connect** (Xcode 26 / iOS-26.5-SDK). Hinweis von Apple: ab April 2027 Xcode 27 nötig.
- Offen: TestFlight-Tester einladen, Store-Einträge (Screenshots, Beschreibung, Datenschutz-Angaben) für die Einreichung.
