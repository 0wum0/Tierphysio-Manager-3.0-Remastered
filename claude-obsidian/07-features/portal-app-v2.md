# Portal-App 2.0 – Neubau „Wärme & Wiedererkennung“

**Status:** implemented (04.12.2026), Version 2.0.0+7 – Gerätetest durch den Inhaber steht aus.

## Beschreibung
Kompletter Neubau der eigenständigen Besitzerportal-App (`portal_app/`, Paket `de.therapano.therapano_portal`).
Alle bisherigen Funktionen bleiben erhalten; die Server-API (`/api/portal/mobile/*`) ist unverändert.

## Designsystem
- `lib/core/theme.dart`: Sonnenuntergangs-Verlauf Pfirsich `#FF9A62` → Rose `#EC5B7E` → Violett `#8B5CF0`, Mint `#2BB3A3`, Tinte `#1D1733`;
  Hintergrund Creme `#FBF6F1` / Nacht `#120E1D`; Material 3 hell + dunkel (folgt dem System).
- Schriften lokal als Assets (keine Laufzeit-Downloads): Fraunces (Überschriften) und Plus Jakarta Sans (Text), OFL-Lizenzen unter `assets/fonts/`,
  in der Lizenzseite registriert (`LicenseRegistry` in `main.dart`).
- `lib/ui/kit.dart`: `PCard`, `SunsetButton`, `SunsetMask`, `PageTitle`, `SectionTitle`, `Pill`, `IconBadge`, `PetAvatar`, `ProgressRing`,
  `EmptyState`, `ErrorState.friendly`, `SkeletonList`, `toast`, `Fmt`, `appointmentStatus`, `invoiceStatus`.
- `lib/ui/ticket.dart`: `AppointmentTicket` (Termin als Ticket mit Einkerbung), `TaskCheckTile`, `PlanCard`, `openExternal`.

## Architektur
- `lib/services/portal_data.dart` (`PortalData`): lädt Dashboard, Tiere, Termine, Hausaufgaben, Rechnungen, Nachrichten parallel; ein ausgefallener Bereich blockiert die anderen nicht.
  Häkchen optimistisch mit Rücknahme bei Fehler. `rebind()` verwirft alles bei An-/Abmeldung; späte Antworten einer alten Sitzung werden verworfen.
- `PortalData` hängt per `ChangeNotifierProxyProvider` **über** `MaterialApp`, damit auch gepushte Unterseiten (Rechnungen, Tierakte …) die Daten sehen.
- `apiOf(context)` liefert `PortalData.api` (in Tests austauschbar).

## Bildschirme
- Splash: Pfotenspur, Logo mit Herzschlag, „Ihr Tier. Ihre Praxis. Immer nah.“ (Daten laden bereits darunter).
- Login: Verlaufskopf mit Welle; kein „Passwort vergessen“ (Zugang nur per Einladung), keine Domain-Auswahl.
- Navigation: schwebende Glasleiste Heute · Tiere · Termine · Nachrichten · Ich; Zurück führt erst zu „Heute“.
- Heute: Begrüßung, Tier-Karussell mit Fotokarten (Hero in die Akte), nächster Termin als Ticket mit Countdown, Übungen mit Ring und Abhaken, Kacheln.
- Tierakte: großes Foto (SliverAppBar), Steckbrief-Chips, Übungspläne, Übungen (Bild/Video), Fotos & Dokumente (nur Einträge mit Medien bzw. Typ photo/document), Befunde.
- Termine: Bevorstehend/Vergangen, Absagen nur bei `can_cancel` (≥ 24 h) mit Bestätigung.
- Nachrichten: Liste mit Ungelesen-Badge, Chat-Blasen, neue Nachricht mit Betreff-Vorschlägen.
- Rechnungen: Summenkarte, Bezahl-Sheet (Karte/PayPal/QR, wenn die Praxis Online-Zahlung aktiviert hat; Überweisungsdaten mit Kopieren, IBAN in Vierergruppen).
- Ich: Profil (Daten bearbeiten, Einwilligungen – ab 2.0.2, s. [[portal-selbstverwaltung]])/Passwort, Rechnungen, Übungspläne, Befunde (nicht für Hundeschulen), Über die App, Abmelden.

## Anmeldesperre
Bei `429` zeigt der Login die Restzeit aus `retry_after` als Countdown (Fallback 15 Min bei alten Servern); Uhr in Tests über `LoginScreen.now` austauschbar.

## Build
- Flutter 3.47.6 (wie CI). Gradle-Wrapper 8.14.3, AGP 8.11.1, Kotlin 2.2.20 (angeglichen an `flutter_app`, sonst bricht 3.47.6 mit „Gradle < 8.14“ ab).
- Release ist mit dem Debug-Schlüssel signiert (wie bisher) → Update über eine ältere, anders signierte Version erfordert Deinstallation.

## Tests
`portal_app/test/widget_test.dart` (18 Tests, ab 2.0.2 inkl. Selbstverwaltung): Datenableitungen, Häkchen, Abmelden, alle Tabs ohne Überlauf bei 320 px/Schrift 1,8 und 412 px,
Rechnungen + Bezahl-Sheet, Tierakte, Login bei großer Schrift, Sperr-Countdown, Splash.

## Versionen
- 2.0.0+7 Neubau · 2.0.1+8 Sperr-Countdown · 2.0.2+9 eigene Daten, Einwilligungen, Tier bearbeiten/Foto, verstorben melden ([[portal-selbstverwaltung]]) · 2.0.3+10 Fehlertext beim Abhaken, Häkchen-Abgleich mit Web (Server-Fix)

## Offen
- Gerätetest durch den Inhaber.
- Push-Benachrichtigungen für neue Antworten (nicht Teil des Neubaus).

## Links
[[05-portal/owner-portal]] · [[online-zahlung-portal]] · [[android-app-v2]]
