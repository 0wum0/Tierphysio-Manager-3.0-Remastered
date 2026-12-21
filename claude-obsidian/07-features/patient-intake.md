# Patient-Intake (Öffentliches Anmeldeformular)

## Beschreibung
Öffentlicher Multi-Step-Wizard für Neuanmeldungen mit Admin-Freigabe-Workflow — Gegenstück zu [[07-features/patient-invite]], hier MIT Prüfpflicht.

## Status
**implemented** (verifiziert 2026-07-01, Vollaudit)

## Relevante Dateien im Repo
- `plugins/patient-intake/*` (Controller, Service, Repository, Templates)

## Funktionsumfang
- Multi-Step-Anmeldeformular (öffentlich, kein Login)
- Foto-Upload
- Admin-Eingangspostfach mit Freigabe-Workflow
- Dashboard-Widget + Header-Benachrichtigungen für neue Eingänge

## Wichtige Regeln
- API-Verträge dürfen nicht breaking geändert werden.
- Tenant-Isolation bleibt erhalten.
- Öffentliche Route ohne Auth — Spam-/Missbrauchsschutz prüfen (Vergleich mit [[07-features/online-booking]], das Honeypot + Rate-Limiting nutzt).

## TODOs
- Fachlichen Soll-/Ist-Vergleich ergänzen.
- E2E-Flow dokumentieren.

## Verlinkungen
- [[07-features/patient-invite]]
- [[07-features/online-booking]]

## Update Dez 2026: Datenschutz-Nachweis, Behandlungsvertrag, Kurz-Anamnese
- Migration `004_consent_contract_anamnese.sql`: `privacy_accepted_at/_version`, `contract_accepted_at/_version`,
  `health_conditions`, `medication`, `allergies`, `surgeries`, `vet_name` in `patient_intake_submissions`.
- Formular (`form.twig`): Schritt 3 mit freiwilliger Gesundheits-Anamnese (nur Therapeuten-Tenants); Schritt 4 mit
  Behandlungsvertrag (Volltext aufklappbar) + eigener Pflicht-Checkbox `contract_accepted`; Datenschutz-Checkbox
  jetzt als "Kenntnisnahme" (Art. 6 Abs. 1 lit. b DSGVO). Server lehnt Anmeldung ohne beide Haken ab.
- Versionen der Texte: `IntakeController::PRIVACY_VERSION` / `CONTRACT_VERSION` bei Textänderung erhöhen.
- Vertragsparameter per Settings: `contract_cancellation_hours` (Standard 24), `contract_no_show_percent`
  (Standard 50; 0 = Klausel entfällt).
- `accept()`: übernimmt Datenschutz-Zeitstempel in `owners.gdpr_consent_at`, Anamnese in `patients.notes`.
- Admin-Detailseite zeigt Anamnese + Zustimmungsnachweis (Zeitpunkt, Version, IP).
- **Rechtlich:** Text ist eine Vorlage (Recherche: Ausfallhonorar nur bei Verschulden + tatsächlichem Ausfall,
  ersparte Aufwendungen abziehen, Gegenbeweis vorbehalten; pauschale Klauseln wurden gerichtlich gekippt).
  Vor produktivem Einsatz anwaltlich prüfen lassen. Datenschutzerklärung `/datenschutz` ist weiterhin der Platzhalter-Text.

## Dashboard (Dez 2026)
`DashboardService::getStats()` liefert `new_owners_quarter` und `new_owners_year` (owners.created_at);
Anzeige in der Statistikliste neben "Besitzer gesamt".

## Befunde / Röntgenbilder hochladen (seit 2026-12-03)
Wunsch einer Pilotpraxis. Gilt für alle Anamnesebögen (Standard, ausführlich, eigene).
- **Formular** (Schritt 3, unter dem Anliegen): Feld `documents[]`, freiwillig, max. **5 Dateien je 15 MB**, nur **PDF, JPG, PNG, WEBP, HEIC/HEIF** (Prüfung per finfo/MIME, nicht per Endung). Auswahl wird mit Größe angezeigt; Browser prüft Grenzen vorab, Server prüft immer.
- **Speicher**: `tenant_storage_path('intake/docs')/befund_<32hex>.<ext>` (pro Praxis getrennt, nicht öffentlich). Spalte `documents_json` in `patient_intake_submissions` (Migration `006_intake_documents.sql`): Liste `{file,name,mime,size}`; Originalname gesäubert (`IntakeController::cleanDocumentName`). Bei mehreren Tieren in einer Anmeldung verweisen alle Zeilen auf dieselben Dateien.
- **Eingangsmeldung**: Karte „Befunde / Röntgenbilder“ mit Vorschau (Bilder) bzw. 📄 (PDF). Abruf nur eingeloggt: `GET /eingangsmeldungen/{id}/befund/{idx}` (inline für PDF/JPG/PNG/WEBP, sonst Download; `?download=1` erzwingt Download). Nur Dateinamen nach Muster `befund_<hex>.<ext>` werden ausgeliefert.
- **Übernehmen**: Dateien werden nach `patients/{id}/timeline/` kopiert und als **ein Verlaufseintrag Typ `document`** „Befunde aus der Online-Anmeldung“ angelegt (Liste der Originalnamen im Text). Fehler hier brechen die Übernahme nicht ab (Log `[PatientIntake] Befunde übernehmen fehlgeschlagen`).
- **Test**: `tests/ci/run_tests.php` (Namen säubern, Filter). Live getestet 03.12. in der Demo-Praxis: .txt abgelehnt, PDF+JPG hochgeladen, in Eingangsmeldung sichtbar/abrufbar, ohne Login → /login, Übernahme → Verlaufseintrag mit beiden Dateien (Testpatient „Befundtest Bello“, Halter „Claude Testanmeldung“).
- Offen: HEIC wird im Browser nicht als Vorschau angezeigt (nur Download). Kein automatisches Löschen der Originale in `intake/docs` (Aufbewahrung wie Anmeldung).

## Ein fester Anmeldebogen + Praxis-Datenschutz (seit 2026-12-04)
Praxis-Wunsch: keine Bogen-Auswahl, ausführlicher Fragebogen und Datenschutz immer bei Neuanmeldung.
- **Standardbogen:** `IntakeFormTemplates::defaultKey(practice_type)` → Therapie-Praxen `physio` (ausführlich), Hundeschulen `standard`.
  Gilt, solange `intake_active_form` nicht gesetzt ist (vorher Standard = Kurzbogen).
- **Seite `/anamnesebogen` („Anmeldebogen“):** zeigt Bestandteile jeder Neuanmeldung (Halter/Tier, Fragebogen, Behandlungsvertrag mit
  Absagefrist/Ausfall-%, Datenschutz); Knöpfe „So sehen Kunden den Bogen“, „Fragen bearbeiten“, „Datenschutzerklärung ansehen/bearbeiten“.
  Andere Bögen eingeklappt unter „Weitere Bögen“. „Fragen bearbeiten“ einer Vorlage = `/anamnesebogen/neu?kopie=KEY&aktiv=1`;
  beim Speichern (`make_active`) wird die eigene Fassung automatisch aktiv. Warnung, wenn als Datenschutz noch der Software-Mustertext
  hinterlegt ist (`IntakeFormTemplates::isSoftwarePrivacyText`: leer oder „cloudbasierte Softwarelösung“).
- **Behandlungsvertrag einstellbar:** `POST /anamnesebogen/einstellungen` (`contract_cancellation_hours` 1–168, `contract_no_show_percent` 0–100).
  Checkbox-Text nennt jetzt Absagefrist UND Ausfallhonorar-%.
- **Datenschutz im Formular:** Link ging auf `/datenschutz` → ohne Login kein Tenant → leere Seite (live geprüft 04.12.).
  Jetzt `GET /anmeldung/{slug}/datenschutz` (Praxis-Text `gdpr_text`, HTML-escaped, Markdown light, druckbar) + Aufklapper
  „Datenschutzerklärung lesen“ über dem Pflicht-Haken. Software-Mustertext wird Kunden nicht gezeigt.
- **Einladung schon benutzt:** `/einladung/{token}` zeigt bei Status `angenommen` „Bereits registriert“ statt „Link ungültig“.
- Lokal getestet (Test-Tenant): ausführlicher Bogen als Standard, Datenschutz-Seite + Aufklapper, Bearbeiten → automatisch aktiv,
  Absagefrist 48 h erscheint im Formular.
- ~~Offen: globales `/datenschutz` ohne Login bleibt leer~~ (erledigt 2026-12-21, s. u.); Kurzformular-Notnagel `patient-invite/templates/form.twig` verlinkt noch
  `/datenschutz`; Default-`gdpr_text` in `SettingsController` ist ein Software-Text, keine Praxis-DSE.

## Datenschutz beim Anlegen vor Ort (seit 2026-12-07)
- Legt die Praxis einen Tierhalter selbst an („Neuer Patient“-Seite, Modal in Patienten- und Tierhalterliste → alle
  `POST /patienten/wizard`), gibt es die Checkbox „Datenschutzerklärung erhalten und zugestimmt“ (Partial
  `templates/partials/owner_gdpr_consent.twig`, Link auf `/datenschutz` zum Ansehen/Drucken).
- Gespeichert in `owners.gdpr_consent` / `gdpr_consent_at` (gleiche Felder wie Anmeldebogen/Einladung) über
  `OwnerRepository::setGdprConsent()` (legt Spalten bei Bedarf an; erster Zeitpunkt bleibt erhalten).
- Tierhalter-Ansicht zeigt den Status; im Bearbeiten-Fenster nachtragen bzw. ausdrücklich widerrufen (`gdpr_revoke`).
- ~~Offen: Praxis-App (Flutter) + Mobile-API kennen die Versicherungsfelder beim Tier nicht und haben keine Datenschutz-Checkbox.~~
  **Erledigt 2026-12-21 (App 2.0.4+25):**
  - Mobile-API `POST /api/mobile/patients[/{id}]` nimmt `insurance_type`, `insurance_company`, `insurance_policy` an
    (nur mitgeschickte Schlüssel, `''` leert; Spalten per `ensureColumn` bei alten Schemata) → `MobileApiController::insuranceFields()`.
  - `POST /api/mobile/owners[/{id}]`: `gdpr_consent: true` setzt Einwilligung (erster Zeitpunkt bleibt), `gdpr_revoke: true` widerruft
    → `applyGdprConsent()` → `OwnerRepository::setGdprConsent()`. Antwort enthält `gdpr_consent`/`gdpr_consent_at` (SELECT *).
  - Flutter: Tier-Formular mit Versicherungsart (gleiche Auswahl wie Web, eigener Wert bleibt erhalten), Gesellschaft, Police-Nr.;
    Patientenakte zeigt Versicherungs-Karte. Tierhalter-Formular: Checkbox „Datenschutzerklärung erhalten und zugestimmt“,
    bei vorhandener Einwilligung Anzeige „seit TT.MM.JJJJ“ + „Einwilligung widerrufen“.
  - **Mitgefixt:** App-Tierhalter anlegen/bearbeiten schrieb in Spalte `address`, die Tabelle hat `street` → SQL-Fehler 1054.
    API nimmt jetzt `street` (und `address` von alten App-Versionen) und schreibt `street`; App sendet/liest `street`.
    Leeres Update (nur `gdpr_revoke`) erzeugt kein kaputtes UPDATE mehr.
  - Getestet lokal per curl gegen die Mobile-API (anlegen mit/ohne Haken, normales Update behält Einwilligung, Widerruf,
    Versicherung setzen/leeren/behalten, Straße). App-Oberfläche nur per `flutter analyze` + Release-Build geprüft, nicht auf Gerät.

## Datenschutz-Hinweis in der Tierakte (seit 2026-12-21, App 2.0.5+26)
Die Einwilligung gehört zum Tierhalter; die Tierakte zeigt sie jetzt beim Halter an.
- **Web Detailseite** `templates/patients/show.twig` (Halter-Karte, `.tp-gdpr-hint`) und **Patienten-Fenster**
  `templates/partials/patient-modal-global.twig` (`#pd-owner .pd-gdpr`): „✓ Datenschutz zugestimmt am …“ bzw.
  „⚠ Datenschutz: keine Einwilligung erfasst · nachtragen“.
- „nachtragen“ → `/tierhalter/{id}?datenschutz=1`; `templates/owners/show.twig` öffnet dann das Bearbeiten-Fenster mit dem Häkchen.
- **Mobile-API** `GET /api/mobile/patients/{id}`: zusätzliche Felder `owner_gdpr_consent` (0/1) und `owner_gdpr_consent_at` (nur ergänzt).
- **App**: Patientenakte → Karte „Datenschutz“ (fehlend: orange, ganz vorne; vorhanden: grün, hinten) → tippt auf Tierhalter bearbeiten,
  danach Neuladen. Tierhalter-Ansicht: Zeile unter den Kontakt-Knöpfen mit „nachtragen“/„ändern“.
- Getestet: Web lokal per Playwright (beide Zustände, Detailseite + Fenster, `?datenschutz=1` öffnet Fenster, keine JS-Fehler);
  API lokal per curl. App nur `flutter analyze` + Release-Build, nicht auf Gerät.

## App: Anlegen vor Ort (seit 2026-12-21, App 2.0.6+27, Support #13)
- Nach „Neuer Tierhalter“ fragt die App „Tier jetzt anlegen?“ → `/patienten/neu?halter=ID` (Halter vorausgewählt).
- Tierhalter-Ansicht „Tier hinzufügen“ → ebenfalls `?halter=ID`.
- Tier-Formular lädt bis 500 Halter (vorher 100 → neu angelegte Halter fehlten bei großen Praxen in der Auswahl);
  vorausgewählter Halter wird notfalls einzeln nachgeladen.
- Damit sind vor Ort in App und Web erfassbar: Geburtsdatum, Chip-Nr., Geschlecht, Versicherung (Art/Gesellschaft/Police)
  und die DSGVO-Einwilligung. Getestet: `flutter analyze` (keine neuen Warnungen) + Release-Build, nicht auf Gerät.
- Offen: Halter-Auswahl im Tier-Formular ist ein einfaches Dropdown (keine Suche); bei >500 Haltern fehlen weiterhin welche.

## Öffentliche Datenschutz-Seite je Praxis (seit 2026-12-21)
Jede Praxis hat ihren eigenen DSGVO-Text (Einstellungen → `gdpr_text`). Da app.therapano.de geteilt ist, braucht der Link die Praxis-Kennung.
- **`GET /datenschutz/{kennung}`** (öffentlich) → `IntakeController::privacy` (gleiche Seite wie `/anmeldung/{kennung}/datenschutz`,
  ohne „Zur Anmeldung“-Link). Kennung = Hex-Teil des DB-Präfixes (= Anmeldelink-Slug). Unbekannte/ungültige Kennung → Redirect `/datenschutz`.
- **`GET /datenschutz`**: eingeloggt → Redirect auf eigene `/datenschutz/{kennung}`; `?praxis={kennung}` → Redirect;
  sonst **neutraler Hinweis ohne Praxis-Text** (vorher: Text aus Bootstrap-Kontext → leer/evtl. falsche Praxis).
- Software-Mustertext wird Kunden nie gezeigt (`IntakeFormTemplates::isSoftwarePrivacyText`) → Hinweis „noch nicht hinterlegt“.
- Helper `App\Services\PrivacyLink` (slugFromPrefix/currentSlug/currentPath/currentUrl); Twig `privacy_url()` / `privacy_url(true)`
  wird zur Renderzeit aufgelöst → stimmt auch in öffentlichen Formularen nach Tenant-Umschaltung.
- Links umgestellt: Datenschutz-Häkchen (`partials/owner_gdpr_consent.twig`), Einladungsformular (`patient-invite/templates/form.twig`),
  Hundeschul-Buchung (`dogschool/booking/public_form.twig`), Einstellungen (Vorschau + kopierbarer öffentlicher Link).
- Getestet lokal mit 2 Praxen (Playwright): jede Kennung zeigt nur ihren Text, ungültig → Hinweis, eingeloggt → eigene,
  Fremdseite ändert eigene Sitzung nicht.
- ~~Offen: `/buchung` ohne Kennung~~ erledigt 2026-12-21 (s. u.). Vorher: `/buchung` (Hundeschul-Buchungsanfrage) hatte keine Praxis-Kennung in der URL → ohne Login unklar, für welche
  Hundeschule; Datenschutz-Link zeigt dort dann den neutralen Hinweis. Lösung wäre `/buchung/{kennung}` analog Anmeldelink.

## Fester Buchungslink je Hundeschule (seit 2026-12-21)
- **`/buchung/{kennung}`** (GET/POST) und **`/buchung/{kennung}/danke`**; Kennung wie beim Anmeldelink.
  Auflösung über neuen Core-Helper `App\Services\TenantSlugResolver::apply()` (gleiche Logik wie IntakeController:
  SaaS-DB `tenants.db_name` → Fallback `t_*_users`), stellt DB-Präfix nur für diesen Request um.
- **`/buchung` ohne Kennung**: eingeloggt → Redirect auf eigene `/buchung/{kennung}`; sonst neutrale Seite
  (`dogschool/booking/public_unknown.twig`) – nie das Formular einer zufälligen Hundeschule. Ungültige Kennung → dieselbe Seite.
- **Tiertherapie-Praxen** (practice_type ≠ trainer; `dogschool_*` ist Trainer-only, `/anfragen` für sie nicht sichtbar):
  `/buchung/{kennung}` → Redirect auf `/anmeldung/{kennung}` (ihre Online-Anmeldung). POST wird nicht gespeichert.
- POST `/buchung` ohne Kennung und ohne Login speichert nichts mehr (Redirect `/buchung`); eingeloggt wie bisher.
- Formular zeigt Hundeschul-Namen, Ziel `/buchung/{kennung}`, Datenschutz-Link `/datenschutz/{kennung}`.
  `/anfragen` zeigt den Buchungslink zum Kopieren. FeatureRouteMap `/buchung` = öffentlich (Prefix-Match deckt `/buchung/{kennung}`).
- Getestet lokal (Playwright): Hundeschule Formular + Absenden + Danke + Anfrage im Admin; Therapie-Praxis → Anmeldung;
  ohne/ungültige Kennung → Hinweis; alter POST ohne Kennung speichert nichts. `tests/ci/run_tests.php` 10/10.
- **Hinweis Kunden:** Bisher verteilte `/buchung`-Links (ohne Kennung) funktionieren ohne Login nicht mehr sinnvoll
  (taten es vorher auch nicht zuverlässig) → Hundeschulen müssen den neuen Link aus `/anfragen` übernehmen.
