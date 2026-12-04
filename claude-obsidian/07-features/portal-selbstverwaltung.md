# Besitzerportal: Selbstverwaltung (eigene Daten, Einwilligungen, Tier, „verstorben“)

Stand: 04.12.2026 · Server-Commit `cd061d0` · Portal-App 2.0.2+9

## Beschreibung
Tierbesitzer können im Web-Portal und in der Portal-App selbst:
- **Eigene Daten ändern**: Vorname, Nachname, Geburtsdatum, Telefon, Straße, PLZ, Ort.
  Die **Login-E-Mail** ist bewusst nicht änderbar (sie ist der Login und muss tenantübergreifend eindeutig sein) → Hinweis „bitte Praxis anschreiben“.
- **Einwilligungen einsehen** (nur lesen): DSGVO-Einwilligung aus `owners.gdpr_consent/gdpr_consent_at` + Hundeschul-Einwilligungen
  (`dogschool_consent_signatures` ⨝ `dogschool_consents`, nur Status signed/revoked; ausstehende werden nicht gezeigt). Widerruf: per Nachricht an die Praxis.
- **Tierdaten ändern**: Name, Tierart, Rasse, Geburtsdatum, Geschlecht (ENUM männlich/weiblich/kastriert/sterilisiert/unbekannt), Gewicht, Farbe, Chip.
- **Tierfoto ändern**: Upload → `tenant_storage_path('patients/{id}')/portal_YYYYmmdd_His_xxxx.ext`; MIME per finfo (jpg/png/webp/gif), max. `storage.max_size` (10 MB).
- **Tier als verstorben melden** (idempotent): `patients.status='verstorben'`, `deceased_date`; aktive `portal_homework_plans` → `archived`
  (sonst liefen Übungs-Erinnerungen weiter); Timeline-Eintrag „Verstorben (vom Besitzer im Portal gemeldet)“; Portal-Nachricht „{Tier} ist verstorben“
  im Namen des Besitzers (Team kann direkt antworten); Push `pet_deceased` (priority high) an alle Therapeuten; E-Mail an `mail_from`/`smtp_user`, falls gesetzt.
- Bei geänderten Kontaktdaten: Push `owner_data_changed` an das Team (welche Felder).

## Architektur
- `plugins/owner-portal/OwnerSelfService.php` – gemeinsame Logik/Validierung für Web und App. Speichert wie `Controller::sanitize()`
  (HTML-Entities), liefert für JSON/Formulare dekodiert (`OwnerSelfService::plain`).
- Eigentümerprüfung immer über `OwnerPortalRepository::getPetByIdAndOwner()` (fremdes Tier → 404, getestet).

## Mobile-API (neu, alle mit Bearer-Token)
| Endpoint | Methode | Body / Antwort |
|---|---|---|
| `/api/portal/mobile/profil` | GET | wie bisher **+ `contact`** {first_name,last_name,phone,birth_date,street,zip,city,email} |
| `/api/portal/mobile/profil` | POST | JSON Felder s. o. → `{ok, changed[], contact}` / 422 `{error}` |
| `/api/portal/mobile/einwilligungen` | GET | `{items:[{id,title,type,text,status,signed_at,revoked_at,version,pet_name,signed_by}]}` |
| `/api/portal/mobile/tiere?alle=1` | GET | zusätzlich verstorbene Tiere (+ `status`, `deceased_date`); ohne Parameter unverändert |
| `/api/portal/mobile/tiere/{id}` | POST | JSON Tierfelder → `{ok}` / 422 |
| `/api/portal/mobile/tiere/{id}/foto` | POST | multipart Feld `photo` → `{ok, photo_url}` |
| `/api/portal/mobile/tiere/{id}/verstorben` | POST | `{date: YYYY-MM-DD (optional, Standard heute), note}` → `{ok, thread_id}` bzw. `{ok, already:true}` |

## Web-Portal
- Neue Seite `/portal/profil` (Menüpunkt „Profil“): Formular + Einwilligungen (`owner_profile.twig`).
- `owner_pet_edit.twig`: Feld Gewicht, Karte „{Tier} ist verstorben?“ (POST `/portal/tiere/{id}/verstorben`, mit Bestätigung).
- `owner_pet_detail.twig`: Erfolgsmeldung + Hinweis „In liebevoller Erinnerung“.
- **Bugfix**: Flash-Meldungen im Portal wurden nie angezeigt, weil `View` beim Start alle Flashes in die Twig-Globale `flash` verschiebt
  (`Session::allFlash()`), bevor der Controller `getFlash()` aufruft. Vorlagen nutzen jetzt `success ?? flash.success`.

## Portal-App (2.0.2+9)
- Ich → Profil: Daten mit Anschrift, „Daten bearbeiten“ (`profile_edit_screen.dart`), „Meine Einwilligungen“ (`consents_screen.dart`).
- Tierakte: Stift oben rechts → `pet_edit_screen.dart` (Foto aus Galerie/Kamera über `image_picker`, Steckbrief, Gewicht, Geschlecht-Chips),
  unten „{Tier} ist verstorben“ → einfühlsames Sheet (Datum, optionale Nachricht) → Praxis informiert.
- Tierliste: Abschnitt „In Erinnerung“ (graues Foto, Datum). `PortalData.allPets` / `pets` (lebend) / `memorial`.
- Formularbausteine: `lib/ui/form_kit.dart` (LabeledField, DateField, FormSection, confirmDiscard).
- Bugfix: `setState(() => _future = f)` gibt in Dart das Future zurück → Assertion; betraf u. a. „Erneut versuchen“ bei Befunden. Jetzt Block-Schreibweise.

## Tests
- Server lokal gegen MariaDB (Präfix `t_`): alle Endpunkte inkl. Validierung (422), Fremdzugriff (404), Foto-Upload + Abruf (identische Bytes),
  verstorben inkl. Timeline/Nachricht/Idempotenz, Einwilligungen mit Hundeschul-Tabellen; Web: Login, Profil speichern/Fehler, Tier bearbeiten + Foto, verstorben.
- App: 18 Widget-Tests (neu: Profil bearbeiten, ungültige Telefonnummer, Einwilligungen, Tier bearbeiten mit Foto, verstorben melden, Tierliste „In Erinnerung“).
- Nicht getestet: Push-Zustellung und Praxis-E-Mail (lokal keine Geräte/SMTP), Kamera auf echtem Gerät.

## Offen
- Praxisseite: eigener Hinweis/Badge in der Praxis-App für `pet_deceased` (aktuell: Push + Portal-Nachricht + Timeline).
- E-Mail-Änderung mit Bestätigungslink (bewusst noch nicht).

## Links
[[portal-app-v2]] · [[05-portal/owner-portal]] · [[consent-management]] · [[push-notification-system]]
