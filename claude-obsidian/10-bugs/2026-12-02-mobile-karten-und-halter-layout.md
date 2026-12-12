# 2026-12-02: Mobile Karten-Tabellen & Halter-Detailseite

Rückmeldung einer Praxis (Handy): Halter-Seite „komplett anders/komisch", Karte in der Halter-Liste ließ sich nicht öffnen, zweites Tier „verschwunden".

## Ursachen / Fixes
- `templates/owners/show.twig`: feste 300-px-Spalte + `flex:1;min-width:0` rechts → Tiere-Spalte auf Handy auf wenige Pixel gequetscht (statt Umbruch). Jetzt `flex:1 1 280px` / `flex:2 1 320px` (stapelt mobil). Gleiches Muster in `profile/index.twig`.
- `pro-polish.js/.css`: Tabellen werden mobil zu Karten (`pp-stack`); nur der kleine Namens-Link öffnete den Eintrag. Jetzt ist die ganze Karte antippbar (`tr.pp-row-link`, nicht bei Klick auf Links/Buttons/Dropdowns).
- Tier „Suki": `PatientRepository::findByOwner` filtert nur `owner_id` (kein Status-/Archivfilter), keine Migration/Reparatur löscht Patienten → Code löscht nichts. Wahrscheinlich einem anderen/doppelten Halter zugeordnet oder nie an Halter 15 verknüpft; Prüfung nur in der Praxis-DB möglich (Suche /patienten nach „Suki", Halter-Duplikate prüfen).

## Merke
Feste Pixelbreiten in Flex-Layouts nie mit `min-width:0` kombinieren, ohne dass die Spalte umbrechen darf (`flex-basis` + `flex-wrap`).

## Nachtrag: Support-Chat in der Praxis-App (Gesendet/Gelesen)
- **Fehler:** `#feedback-success { display:none }` überstimmte `style.display=''` → nach dem Absenden war das Modal leer und schloss sich nach 2,8 s; keine Bestätigung sichtbar. Jetzt `display:block`, Bestätigung bleibt stehen (Datum/Uhrzeit, „Gesendete Nachricht ansehen").
- **Neu in `layouts/base.twig`:** Tabs „Neue Nachricht / Meine Nachrichten" (Badge für ungelesene Antworten), Verlauf (`/feedback/history`), Konversation (`/feedback/{id}/thread`) mit „✓ Gesendet / ✓✓ Gelesen", Antworten mit Anhang (`/feedback/{id}/reply`, Feld `file`), Toast.
- **Backend:** `FeedbackController::submit` liefert zusätzlich `feedback_id`, `sent_at`; `thread` liefert `original.seen`. SaaS-Admin (`show`, `apiThread`) markiert Praxis-Nachrichten (`feedback_replies.sender_type='tenant'`) beim Öffnen als gelesen.
- **Menü:** neuer Eintrag „Mahnwesen" (`/mahnwesen/erinnerungen`). Anleitung: `docs/anleitung-mahnwesen.md`. Hinweis: Mahnungs-Mailtext/-Gebühr/-Frist sind in den Einstellungen nicht editierbar (nur Erinnerungs-Mailtext).

## Nachtrag 2: Menüpunkt „Mahnwesen" fehlte
- Ursache (wahrscheinlich): Mahnwesen-Routen sind per `FeatureRouteMap` an die Features `reminders` (Standard ab Tarif „pro") und `dunning` (ab „ultra") gebunden (`saas_feature_flags.required_plan`, Plan-Matrix, `tenants.features_override`). Praxen ohne diese Features sehen keinen Eintrag; die Seiten sind gesperrt.
- Der Menüeintrag in `layouts/base.twig` hängt jetzt an `features.reminders or features.dunning` (statt nur `features.invoices`), damit er nicht in eine gesperrte Seite führt.
- Freischalten pro Praxis: SaaS-Admin → `/admin/features` (Tenant-Override) bzw. Praxis-Detail → Features.

## Nachtrag 3 (WICHTIG): Das LIVE-Layout ist das Theme-Layout, nicht base.twig
- Praxen mit Theme „smart-tierphysio" (alle Live-Praxen) rendern über `storage/themes/smart-tierphysio/layout.twig` (3000+ Zeilen, eigenständig, erweitert base.twig NICHT). `templates/layouts/base.twig` ist nur Fallback. **UI-Änderungen (Menü, Header, Chat-Dialog) müssen im Theme-Layout gemacht werden** — Änderungen nur in base.twig bleiben für Live-Nutzer unsichtbar (so fehlte der Mahnwesen-Menüpunkt und die Chat-Bestätigung trotz Push).
- Chat im Theme-Layout: Tabs „Neue Anfrage / Meine Anfragen / Neuigkeiten", Blasen mit ✓/✓✓. Fehler dort identisch: `#feedback-success { display:none }` überstimmte `style.display=''` → keine Bestätigung nach dem Senden. Jetzt `display:block` + Uhrzeit + Toast; Häkchen ✓ (gesendet) / ✓✓ (gelesen, `feedback_replies.is_read` bzw. `original.seen`).
- Menü „Mahnwesen" jetzt auch im Theme-Layout (nur bei Features `reminders`/`dunning`).
- **Header-Dropdowns hinter dem Inhalt:** Theme-Regel `@media (min-width:992px) .set-nav-collapsed.set-nav-full.set-header-fixed .app-header { z-index:1 }` (Spezifität 0,4,0) → Karten mit `z-index:1` überdeckten die Dropdowns. Fix in `pro-polish.css`: `.app-header { position:relative; z-index:1040 !important }`, `.set-header-fixed .app-header { position:fixed }`, Dropdown-Menüs 1045. Cache-Version `pro-polish.css?v=20261202a`. Im Test (Playwright, echtes Layout+CSS) vor/nach reproduziert; schmaler Handy-Viewport war schon vorher ok.
- Test-Harness: Twig-Layout mit Platzhalter-Funktionen rendern + `python3 -m http.server` auf Ordner mit Symlinks auf `public/assets` und `public/themes`.

## Nachtrag 4: Bezahlte Rechnungen im Mahnwesen
- Ursache: `ReminderDunningRepository::getAllReminders/getAllDunnings` joinen `invoices` ohne Statusfilter, daher blieben Einträge zu bezahlten Rechnungen sichtbar (mit "247 Tage überfällig").
- Fix: Listen nur für `i.status IN ('open','overdue')` (wirkt auch auf die Mobile-API `/api/mobile/mahnungen`). Zusätzlich Schutz in `ReminderDunningController` (`isCollectable`): Erinnerung/Mahnung erstellen und (erneut) senden nur bei offenen/überfälligen Rechnungen; ebenso `MobileApiController::dunningCreate` (422). Einträge werden nicht gelöscht; bei Status zurück auf "offen" erscheinen sie wieder.

## Nachtrag 5: Anmeldung (Intake/Einladung), Datenschutz, Kalender – Bestandsaufnahme
- **Pflichtfelder öffentliche Anmeldung:** Intake-Formular (`plugins/patient-intake`) und Einladungs-Formular (`plugins/patient-invite`) verlangten E-Mail, Telefon und Datenschutz-Haken schon vorher; neu: Straße, PLZ, Ort sind Pflicht (HTML `required` + serverseitig in `validateOwnerAndDogs`/`validateSubmission`/`validateFormData`). Interne Halter-Anlage (`OwnerController::store`) verlangt weiterhin nur Vor-/Nachname (bewusst, z. B. Laufkundschaft).
- **Datenschutz:** Text liegt pro Praxis in den Einstellungen (`gdpr_text`, Reiter „Datenschutz", Markdown mit Platzhaltern `{{company_name}}` …), öffentlich unter `/datenschutz`. Standardtext in `SettingsController` (Zeile ~84). Intake-Formular: Pflicht-Haken `consent` + `contract_accepted` (Behandlungsvertrag/Ausfall). Einladungs-Formular: Pflicht-Haken `gdpr_consent`. Der Haken wird serverseitig geprüft; Zeitpunkt wird in `owners.gdpr_consent_at` gespeichert (Intake).
- **Einladung vs. Anmeldebogen:** Einladungslink führt auf ein KURZES Formular (Halter + Tier-Stammdaten, ohne Anamnese/Vorerkrankungen/Medikamente/Upload). Das lange Intake-Formular (Anliegen, Vorerkrankungen, Medikamente, OPs, Tierarzt) ist der öffentliche Anmeldelink. Gewünscht (Praxis): immer Anmeldebogen + Datenschutz bei jeder Neuanmeldung → Entscheidung offen: Einladung auf das lange Formular umstellen / Anamnesebogen der Praxis (siehe Vorlage der Pilotpraxis) als neues Formular umsetzen.
- **Google-Kalender-Sync (`plugins/google-calendar-sync`):** zweiseitig, markiert eigene Termine mit `extendedProperties.private.tierphysio_source` und überspringt sie beim Zurückholen (`pullFromGoogle`). Doppelte entstehen v. a. wenn derselbe Termin manuell in beiden Kalendern angelegt wird oder der Sync nicht verbunden ist/der Cron nicht läuft. Beim Zurückholen werden ALLE Ereignisse des gewählten Google-Kalenders importiert (auch Geburtstage u. ä., `eventType` wird nicht gefiltert).

## Nachtrag 6: Google-Kalender nur noch Einweg (TheraPano → Google)
- Entscheidung des Betreibers: Google-Einträge (Geburtstage, private Termine) dürfen NICHT in den Praxiskalender. `GoogleSyncService::pullFromGoogle()` gibt jetzt sofort „übersprungen" zurück (gilt für Button, Cron, Mobile-API, CronPixel). `CalendarController::apiEvents` zeigt keine `google_calendar_imported_events` mehr.
- Bereits importierte Einträge: Button „Importierte Google-Einträge entfernen (n)" auf `/google-kalender` (`removeImported`, POST `/google-kalender/importierte-entfernen`). Löscht NUR Termine, die in `google_calendar_imported_events.appointment_id` stehen UND nicht in `google_calendar_sync_map` (also nie von TheraPano nach Google geschickt wurden). Rohdaten bleiben in `google_calendar_imported_events` als Archiv.
- Eigene Termine werden weiter nach Google übertragen (`syncCreated/Updated/Deleted`, `bulkSyncAll`).

## Nachtrag 7: Einladung = voller Anmeldebogen + Praxis-Logo
- `/einladung/{token}` leitet (bei gültigem Token) auf `/anmeldung/{slug}?invite={token}` weiter (Slug aus Tenant-Prefix, `IntakeController::deriveSlugFromPrefix`). Fällt auf das alte Kurzformular zurück, wenn kein Slug ableitbar oder `patient-intake` nicht aktiv ist.
- Intake-Formular: vorausgefüllt (E-Mail/Telefon aus der Einladung), Hidden-Feld `invite_token`; ungültiger/abgelaufener/verbrauchter Link zeigt die Seiten `@patient-invite/invalid|already_used`. Nach erfolgreicher Anmeldung wird die Einladung auf `angenommen` gesetzt (`accepted_at`); die Anmeldung liegt wie gewohnt unter „Eingangsmeldungen" zur Prüfung (kein Direkt-Anlegen mehr).
- **Logo:** `renderPublic()` bettet `company_logo` als `data:`-URI ein (`company_logo_data`). Grund: öffentliche Seiten laden Bilder (`/uploads/…`) ohne Praxis-Kontext → Logo wäre kaputt (das war der Grund für das erzwungene Pfoten-Logo). Ohne Upload: Pfoten-Logo.

## Nachtrag 8: Anamnesebögen (Vorlagen, eigener Bogen, Auswahl pro Praxis)
- **Neu in `plugins/patient-intake`:** `IntakeFormTemplates` (Vorlagen `standard` = bisheriges Kurzformular, `physio` = ausführlicher Bogen nach Vorlage der Praxis; Schema-Format + `sanitizeSchema()`), `IntakeFormRepository` (Tabelle `intake_forms`), `IntakeFormController` (Verwaltung, nur Admin) mit Seiten `/anamnesebogen` (Übersicht: aktiv setzen, Vorschau, Direktlink, kopieren, löschen) und Editor `/anamnesebogen/neu|{id}` (Baukasten: Abschnitte/Fragen, Typen text/textarea/number/date/radio/select/checkboxes/checkbox, Pflicht, „Sonstiges", Anlass-Markierung).
- **Aktiver Bogen:** Einstellung `intake_active_form` (`standard` | `physio` | `c{ID}`). Gilt für `/anmeldung/{slug}` und Einladungen; `?bogen=KEY` wählt gezielt einen Bogen (Vorschau/Direktlink).
- **Datenfluss:** Schritt 3 des öffentlichen Formulars rendert das Schema (`form.twig`); Antworten werden serverseitig nur gegen erlaubte Optionen gespeichert (`collectAnswers`), als `answers_json` (+ `form_key`, `form_title`) in `patient_intake_submissions` (Migration 005, wird bei Bedarf in `ensureMigrations()` ausgeführt, auch ohne Login). Eingangsmeldung zeigt die Antworten; „Übernehmen" schreibt sie in die Patientennotizen („Anamnesebogen …"). Anlass-Pflicht nur beim Standard-Bogen; Schema-Bögen bestimmen Pflichtfragen selbst.
- **Bewusst nicht enthalten (v1):** Datei-Upload (Röntgen/Befunde) im Bogen — Hinweis „per E-Mail/zum Termin mitbringen"; Behandlungsvertrag (Absagefrist/Ausfallhonorar aus Einstellungen) und Datenschutz bleiben im letzten Schritt für ALLE Bögen.
- **Menü:** Button „Anamnesebögen" auf der Eingangsmeldungen-Seite.

## Nachtrag 9: Support-Antworten kamen nicht in Echtzeit an
- **Zustellwege einer Admin-Antwort** (`saas-platform FeedbackController::storeAdminReply`): (1) Push über push-thera (`PushAdminNotificationService::notifyTenantUser`, nur wenn Push-Server + Internal-Secret eingerichtet; Socket.io live / Web-Push / FCM), (2) E-Mail an die Praxis (`MailService::sendSupportReplied`, Standard AN, Schalter `notify_support_reply_customer`), (3) Anzeige in der Praxis-App beim Öffnen/Polling. Fehler wurden bisher still verschluckt → keine Diagnose möglich.
- **Neu:** Zustellbericht. `storeAdminReply` sammelt `lastDelivery` (E-Mail: „gesendet an …" / „NICHT gesendet: Grund", Push: abgeschickt / Push-Server nicht eingerichtet / kein Empfänger). Die Support-Bubble zeigt ihn nach jedem Senden (grün ✓ bzw. gelb ⚠), die Web-Antwortseite im Hinweis; API liefert `delivery` + `delivery_warning`. `MailService::getLastError()` neu; `notifyTenantUser()` gibt jetzt bool zurück.
- **Praxis-App:** offene Unterhaltung aktualisiert sich alle 8 s selbst (nur bei sichtbarem Fenster), Hintergrund-Abgleich (Badge/Toast) alle 20 s statt 45 s.
- **Grenzen:** Echtzeit im Hintergrund (Seite zu) hängt vollständig an push-thera + Browser-/Geräte-Erlaubnis für Benachrichtigungen bzw. an der E-Mail; ob der Push-Server in Produktion läuft und SMTP korrekt ist, lässt sich nur dort prüfen (Bericht in der Bubble zeigt es jetzt an).
- **Klarstellung (Betreiber):** Es gibt KEINEN Push-Server (push-thera) mehr. Der Push-Weg ist daher inaktiv (`PushAdminNotificationService::isEnabled()` false). Zustellbericht behandelt das nicht als Fehler; Warnung nur bei fehlgeschlagener E-Mail. Echtzeit = Polling (offene Unterhaltung 8 s, Zähler/Hinweis 20 s) solange die Praxis-App offen ist; im Hintergrund nur E-Mail. Web-Push ohne Server wäre ein eigenes Vorhaben (VAPID-Verschlüsselung + Abo-Speicher; keine Web-Push-Bibliothek im Projekt).

## Nachtrag 10: Praxis sah Support-Antworten nicht (Praxis-Zuordnung)
- Der Status „Offen/In Bearbeitung" ist NICHT die Ursache: er ändert `unread_replies` nicht, und `history`/`replies` filtern nicht nach Status.
- **Schwachstelle:** `app/Controllers/FeedbackController::resolveTenantInfo()` ermittelte die Praxis nur über `tenants.email = E-Mail des angemeldeten Nutzers` UND `status IN ('active','trial')`. Anderer Login-Mail als Praxis-Mail oder pausierte/ausstehende Praxis → `tenant_id = NULL` → Nachricht wird gespeichert (SaaS sieht sie), aber `history`/`replies`/`thread`/`reply` liefern der Praxis nichts.
- **Fix:** Zuordnung zuerst über den DB-Prefix (`tenants.db_name`, mit/ohne `_`), Rückfall E-Mail (aktive zuerst, sonst jeder Status). Alte Zeilen mit `tenant_id IS NULL` und gleicher Nutzer-E-Mail werden in `history()` nachträglich zugeordnet. Verlauf sortiert nach letzter Aktivität (ungelesen zuerst), Limit 60 statt „15 neueste nach Erstelldatum" (ältere Unterhaltungen mit neuer Antwort fielen sonst aus der Liste).
- Hinweis: Wer sich als Praxis-Nutzer einloggt und eine Unterhaltung öffnet, markiert Admin-Antworten als gelesen (`thread()` setzt `is_read`/`unread_replies=0`) — dann gibt es für diese Praxis keinen „neu"-Hinweis mehr.

## Nachtrag 11 (03.12.): Rechnungsseite „hängt", Erinnerung wirkungslos, Fehler 500
- **Fenster „Offene Rechnungen – Handlungsbedarf"** (`templates/invoices/index.twig`):
  - Knopf „Erinnerung senden" zeigte IMMER „✅ gesendet", ohne die Serverantwort zu prüfen → bei Fehler 500 oder Mailfehler wirkungslos, aber scheinbar erfolgreich (Verlauf leer, keine Mail). Jetzt wertet er `{ok,sent,message}` aus und zeigt ✅ / ⚠ „angelegt, aber NICHT verschickt: Grund" / Fehlertext.
  - „seit 0 Tage": SQL lieferte `overdue_days`, JS las `days_open` → immer 0. Beides geliefert, Anzeige „n Tage überfällig / heute fällig / fällig in n Tagen".
  - Auswahl: nur wirklich fällige Rechnungen (`COALESCE(due_date, issue_date) < CURDATE()`), nicht solche mit Erinnerung/Mahnung der letzten 7 Tage.
  - **Neulade-Schleife:** `MutationObserver` auf `data-bs-theme` lud bei JEDEM Setzen des Attributs neu (auch gleicher Wert, z. B. durch das Theme-Skript beim Laden) → Seite „hängt" (nur Rechnungsseite). Jetzt nur bei echtem Wertwechsel.
- **View Transitions entfernt** (`pro-polish.css`: `@view-transition`, `view-transition-name`, `::view-transition-*`): können Seiten beim Laden einfrieren (Edge) und erzeugen Stacking-Contexts. CSS-Version `20261203a`.
- **Fehler 500 bei Erinnerung/Mahnung** (`ReminderDunningController`): PDF-Erzeugung/Mailversand waren nicht abgesichert (unbehandelte Ausnahme → 500). Neu: `deliverReminder()/deliverDunning()` fangen alles ab, der Datensatz wird immer angelegt, Grund steht in der Meldung bzw. im Log (`[Mahnwesen] …`). Gilt auch für „erneut senden". Die tatsächliche Ursache des 500 ist aus dem Code allein nicht ermittelbar — die neue Meldung nennt sie beim nächsten Versuch.

## Nachtrag 12: Mehrere Fotos/Dateien (Support + Patientenakte)
- Neu `public/assets/js/multi-file.js` (`window.TPFiles`): `init(input)` sammelt Auswahlen (jede neue Auswahl wird HINZUGEFÜGT, Vorschau-Chips mit „✕"; für `<input type=file data-multi-add>`), `shrink(file)` verkleinert Fotos > 1,2 MB auf max. 2000 px JPEG. Grund: Android-Dateiwähler erlaubt bei gemischten `accept`-Typen oft nur 1 Datei pro Tipp; große Handyfotos scheiterten an Größenlimits (Support 5 MB).
- Support-Chat (Theme-Layout): Antworten mit mehreren Dateien (jede als eigene Nachricht, Text an der ersten), Neue Anfrage mit mehreren Dateien (erste mit der Anfrage, weitere als Folge-Nachrichten über `/feedback/{id}/reply`; nutzt `feedback_id` aus `/feedback/submit`). Fotos werden vor dem Upload verkleinert; max. 10 Dateien/10 MB je Datei.
- Patientenakte: `pd-attachment` (Dialog), `media[]` (Vorher/Nachher) und `attachment[]` (Patientenseite) mit `data-multi-add`. Bilder der Akte werden NICHT verkleinert (Originale bleiben).

## Nachtrag 13: QR-Code + fester Anmeldelink
- `GET /anmelde-qr` (auth, `IntakeController::qr`): QR-Code (SVG, TCPDF2DBarcode `QRCODE,Q`) für `APP_URL/anmeldung/{slug}`; `?download=1` als Datei. **TCPDF-SVG hat keine `viewBox`** → wird per Regex ergänzt, sonst wird es beim Skalieren (Vorschau, PNG-Export, Druck) abgeschnitten und ist nicht scanbar (mit OpenCV `QRCodeDetector` gegen den exportierten PNG geprüft).
- Eingangsmeldungen-Seite: unter dem Link-Panel QR-Vorschau, „QR-Code herunterladen (PNG)" (Canvas 1200 px + weißer Rand), „SVG (zum Drucken)", „Per WhatsApp senden" (`wa.me`), „Aufsteller drucken". Der Link bleibt immer gleich und zeigt den jeweils aktiven Anamnesebogen.

## Nachtrag 14 (03.12., neue Sitzung): Live-Server war nicht aktuell + Fehler 500 beim Anlegen
- **Deployment hing:** Auf Hostinger lief noch etwa der Stand vom 02.12. nachmittags (z. B. `FeedbackController.php` 30313 Bytes = `72f8e33`, `multi-file.js` fehlte). Die Fixes ab `d297f04` (Support-Zuordnung, Rechnungsseite, Mahnwesen-500-Absicherung, Mehrfach-Upload, QR) waren also NICHT live. Ursache: Das Repo ist auf Hostinger als Git-Repository verknüpft (`therapano.de`, Branch `main`, Ordner = Document Root), aber der GitHub-Webhook für Auto-Deploy greift offenbar nicht (aus der Sitzung nicht prüfbar, GitHub-Hooks-API gesperrt). **Ab jetzt nach jedem Push manuell deployen** über den Hostinger-Connector: `hosting_git_deploy-website-repository` (username `u772175418`, domain `therapano.de`, repo `https://github.com/0wum0/Tierphysio-Manager-3.0-Remastered`, branch `main`, directory leer). Danach Dateigrößen per `hosting_files_list-website-and-directories` gegenprüfen und `app.therapano.de/login`, `portal.therapano.de/login`, `therapano.de` aufrufen.
- **Fehler 500 „Erinnerung erstellen" — wahrscheinliche Ursache:** `invoice_reminders.created_by` / `invoice_dunnings.created_by` haben einen Fremdschlüssel auf `t_<praxis>_users` (Migration 023, `fk_ir_user`/Gegenstück). Der Controller speicherte `(int)session.user_id` — bei 0/leer oder einer ID, die in der Praxis-Benutzertabelle nicht existiert (Login über Admin, Datenbank-Rücksprung im Oktober), lehnt MySQL das INSERT ab (1452) → unbehandelte Ausnahme → 500. Das INSERT lag VOR der Absicherung aus Nachtrag 11.
- **Fix:** `ReminderDunningRepository::safeCreatedBy()` speichert `created_by` nur, wenn die ID in `users` existiert, sonst `NULL` (wirkt für Web UND Mobile-API `reminderCreate`/`dunningCreate`). `ReminderDunningController::reminderStore/dunningStore`: INSERT in try/catch → klare Meldung „konnte nicht gespeichert werden (Grund)" statt 500, Log `[Mahnwesen] … anlegen`.
- Nicht live mit echtem Login getestet (keine Zugangsdaten in der Sitzung); nur `php -l` und Code-Review.

## Nachtrag 15 (03.12.): Live-Test mit Demo-Praxis — Patientenfotos über das Hostinger-CDN
- Live-Test (Demo-Praxis „Max Musterman", Ultra) mit Playwright: alle 23 Menüseiten 200, keine JS-Fehler, Rechnungsseite + Mahnwesen laden normal.
- **Fund:** Patientenfotos in `/patienten` lieferten 422 „Invalid source image". Quelle ist NICHT PHP, sondern die Bildoptimierung des Hostinger-CDN (`x-hcdn-request-id …-imm-edge…`; CDN ist für `therapano.de`/`app.therapano.de` an). Fehlt die Datei, liefert `PatientController::servePhoto` den Pfoten-Platzhalter (SVG) unter einer `.jpg/.png`-URL → CDN-Optimierer scheitert → kaputtes Bild.
- **Datenschutz-Risiko:** Fotos wurden mit `Cache-Control: public, max-age=86400` ausgeliefert. Ein Abruf OHNE Login bekam vom CDN 200 + Bild statt Weiterleitung zum Login (getestet am Platzhalter). Patientenfotos dürfen nicht öffentlich zwischengespeichert werden.
- **Fix:** `PatientController::servePhoto` + `servePawPlaceholder` und `OwnerPortalController` (Tierfoto im Portal) senden jetzt `Cache-Control: private, …, no-transform`.
- **Offen (nicht geändert, braucht Auftrag — Tenant-Trennung):** `SettingsController::uploadPdfRechnungBild/VielenDankBild/QuittungBild/BarzahlungBild` speichern Praxis-Uploads nach `public/assets/img/<fester-name>` — gemeinsam für ALLE Praxen (eine Praxis überschreibt das Bild der anderen) und Git-getrackt (Deploy setzt sie zurück). Richtig wäre `tenant_storage_path('uploads')` + Anpassung `PdfService` und `templates/settings/index.twig`. `quittung-script.png` fehlt im Repo (404 in den Einstellungen; PDF fällt sauber auf Text zurück).

## Nachtrag 16 (03.12.): Live-Test Erinnerung → kein 500 mehr; E-Mail scheitert mit „data not accepted"
- Live in der Demo-Praxis „Erinnerung senden" (RE-1010, Halter-Mail = Florians eigene Adresse): Antwort `{"ok":true,"sent":false,"message":"SMTP Error: data not accepted."}` — **Fehler 500 ist weg**, Erinnerung wird angelegt, Meldung ehrlich.
- SMTP der Demo-Praxis: `smtp.hostinger.com:465 ssl`, Benutzer = Absender = `info@therapano.de` (Absender passt). Postfach laut Hostinger-API aktiv, SMTP-out an, Speicher frei; Tarif „Free Business Email" (Versandlimits/Spamfilter).
- **Verbesserung:** `MailService::getLastError()` liefert jetzt PHPMailer-`ErrorInfo` (Server-Antwort mit Grund + SMTP-Code) statt nur der Kurzfassung (`lastMailer` in `createMailer()`/`testConnection()`). Mit Fake-SMTP (554 beim DATA-Ende) geprüft. Wirkt überall, wo `getLastError()` angezeigt wird (Mahnwesen, Support-Zustellbericht, Rechnungsversand …).

## Nachtrag 17 (03.12.): PDF-Schriftzüge getrennt + Demo-Fotos
- Auftrag Florian: Schriftzüge pro Praxis trennen, bestehende nicht verlieren. Umgesetzt, Details in [[07-features/invoice-branding]]. Vorher geprüft: Server-`public/assets/img` = Git-Stand (keine Praxis-Uploads vorhanden, die verloren gehen könnten).
- Demo-Praxis: 6 Tiere ohne Foto bekamen gemeinfreie Fotos (CC0/Public-Domain-Mark von Flickr, über Openverse gesucht), über die normale Upload-Funktion `/patienten/{id}/foto` hochgeladen. Wikimedia/Openverse drosseln Anfragen aus der Cloud schnell (429).

## Nachtrag 14 (10.12.) – Einladungslink „ungültig", Mahnung-Anlage
- Einladungslinks blockieren die Anmeldung nie mehr: unbekannt/abgelaufen/benutzt → normaler Anmeldebogen mit freundlichem Hinweis (`invite_notice`), Gültigkeit 30 statt 7 Tage, Landing leitet bei bekannter Praxis (`tid`) immer weiter, Grund wird mit `[Einladung]` geloggt.
- Erinnerung/Mahnung: `created_by` wird NULL statt 0 (FK auf users), Anlage in try/catch mit klarer Meldung; Hinweis, wenn kein SMTP eingerichtet ist (`MailService::usesSmtp()`).
- Offen: Datenschutzerklärung für Therapeuten – Text von Eileen liegt nicht vor; Standardtext ist nicht juristisch geprüft.

## Nachtrag 2026-12-12 – Erinnerung/Mahnung: „Duplicate entry '0' for key PRIMARY“ (Support #60)
- **Ursache:** Bei der Pilotpraxis fehlt seit dem DB-Rücksprung (Okt. 2026) das `AUTO_INCREMENT` auf `id` in `{prefix}invoice_reminders` (vermutlich auch `invoice_dunnings`). Der erste Eintrag bekam id=0, jeder weitere scheiterte mit 1062.
- **Fix:** `ReminderDunningRepository::insertRow()` prüft die `id`-Spalte (`SHOW COLUMNS … Extra`). Ohne AUTO_INCREMENT:
  - keine Zeile mit id=0 → `ALTER TABLE … MODIFY id … AUTO_INCREMENT` (ändert keine Daten);
  - Zeile mit id=0 vorhanden → Tabelle bleibt unverändert, neue Einträge bekommen `MAX(id)+1` explizit. Bestehende Einträge werden weder geändert noch gelöscht.
- Lokal getestet (MariaDB): beide Fälle, Erinnerung + Mahnung.
- **Generischer Self-Heal (gleicher Tag):** `Database::query()` fängt bei JEDEM einzeiligen `INSERT … (cols) VALUES (…)` ohne `id` die Fehler 1062 „Duplicate entry '0' for key PRIMARY“ und 1364 „Field 'id' doesn't have a default value“ ab und repariert sofort, die Aktion des Nutzers klappt im selben Klick:
  - keine Zeile id=0, keine offene Transaktion → `ALTER … MODIFY id <Typ> NOT NULL AUTO_INCREMENT`, INSERT wiederholen (scheitert ALTER z. B. wegen Fremdschlüsseln → explizite ID);
  - sonst → INSERT mit `id = MAX(id)+1` wiederholen; `insert()`/`lastInsertId()` liefern diese ID.
  - Nie werden bestehende Zeilen geändert/gelöscht. Andere Duplikat-Fehler (z. B. UNIQUE) bleiben unverändert Fehler. Log-Präfix `[DB-Self-Heal]`.
  - Grenze: Leere Tabelle ohne AUTO_INCREMENT im nicht-strikten Modus → der allererste INSERT bekommt still id=0 (kein Fehler, nichts abzufangen); ab dem zweiten greift der Heal.
  - Lokal getestet: strikt/nicht-strikt, mit/ohne Zeile 0, benannte und ?-Parameter, Transaktion, normaler UNIQUE-Fehler.
