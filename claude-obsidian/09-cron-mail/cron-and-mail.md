# Cron & Mail

## Beschreibung
Übersicht zu zeitgesteuerten Jobs und Mail-Prozessen in Praxis und SaaS.

## Zweck
Sichere Wartung von Hintergrundjobs ohne Token-/Routingfehler.

## Relevante Dateien im Repo
- `app/Controllers/CronController.php` — Dispatcher + Birthday Cron
- `app/Controllers/CronPixelController.php`
- `app/Services/BirthdayMailService.php`
- `app/Services/MailService.php`
- `app/Services/FeatureRouteMap.php` — Cron-Pfade müssen als `null` eingetragen sein!
- `app/Services/FeatureGateService.php` — `requireFeature()` bypassed via X-Internal-Cron
- `app/Middleware/FeatureMiddleware.php` — bypassed via X-Internal-Cron
- `plugins/calendar/CalendarController.php` — `cronReminders()`
- `plugins/therapy-care-pro/TherapyCareController.php` — `cronReminders()`
- `saas-platform/cron/cron_runner.php`
- `saas-platform/app/Controllers/PraxisCronController.php`

## Cron-Architektur

```
SaaS cron_runner.php (PHP CLI, jede Stunde)
  → dispatchTenants()
    → HTTP GET https://app.therapano.de/cron/dispatcher?tid={tid}
      Header: X-Internal-Cron: true
      → FeatureRouteMap: /cron → null (kein Gate)
      → CronController::dispatcher()
        → executeJob('calendar_reminders') → /kalender/cron/erinnerungen?tid=&token=
        → executeJob('tcp_reminders')      → /tcp/cron/erinnerungen?tid=&token=
        → executeJob('birthday')           → /cron/geburtstag?tid=&token=
        → executeJob('google_sync')        → /google-kalender/cron?tid=&token=
        → executeJob('smart_reminders')    → /portal/cron/smart-erinnerungen?tid=&token=
        → executeJob('holiday_greetings')  → /api/holiday-cron?tid=&token=
```

## Cron-Job Inventar

| Job-Key | Endpunkt | Intervall | Token-Key |
|---------|----------|-----------|-----------|
| `birthday` | `/cron/geburtstag` | täglich 08:00 | `birthday_cron_token` |
| `calendar_reminders` | `/kalender/cron/erinnerungen` | alle 15 Min | `calendar_cron_secret` |
| `tcp_reminders` | `/tcp/cron/erinnerungen` | alle 15 Min | `tcp_cron_token` |
| `google_sync` | `/google-kalender/cron` | stündlich | `google_sync_cron_secret` |
| `smart_reminders` | `/portal/cron/smart-erinnerungen` | Dispatcher: täglich 09:00 (Übungs-Erinnerung intern auf Wochentag gegated, s.u.) | `portal_smart_reminder_token` |
| `holiday_greetings` | `/api/holiday-cron` | täglich 08:00 | `cron_secret` |
| `dispatcher` | `/cron/dispatcher` | alle 10 Min | `cron_dispatcher_token` |
| Kurse | `/kurse/cron/erinnerungen` | stündlich | `course_reminder_token` |

## Wichtige Regeln
- Cron-Tokens niemals hardcoden — immer aus Settings/Tenant-Kontext laden.
- **FeatureRouteMap**: Jeder neue Cron-Pfad MUSS als `null` in `FeatureRouteMap::MAP` eingetragen werden, sonst greift das übergeordnete Präfix-Gate.
- **Tenant-Prefix vor DB-Zugriff**: In jedem Cron-Controller `setPrefix()` aus `?tid=` BEVOR `settingsRepo` oder `repo` aufgerufen wird.
- **`?token=` vs `&token=`**: Wenn `?tid=` bereits in der URL ist, `&token=` verwenden — nie `?token=` (würde `?` doppeln, `tid` wird korrumpiert).
- **X-Internal-Cron Header**: Alle internen Cron-Aufrufe via `executeJob()` senden `X-Internal-Cron: true` → bypassed FeatureMiddleware und requireFeature().
- Cron-Endpunkte werden mit `[]` (kein Middleware-Array) in den Routes registriert — TOKEN-Prüfung erfolgt im Controller selbst.

## Bekannte Stolperfallen / Fixed Bugs

### HTTP 302 bei `/kalender/cron/erinnerungen` und `/tcp/cron/erinnerungen` (Fix 2026-05-11)
**Ursache:** FeatureRouteMap mappte `/kalender` → `calendar` und `/tcp` → `therapy_care`.
Cron-Requests ohne Session → Feature disabled → `header('Location: /dashboard')` → 302.
**Fix:** Alle Cron-Pfade explizit als `null` in FeatureRouteMap + X-Internal-Cron Bypass in FeatureMiddleware + FeatureGateService.
→ Details: [[10-bugs/known-bugs#Cron HTTP 302]]

### Google Cron ohne Tenant-Prefix → Sync lief für niemanden (Fix Mai 2026, 2. Runde)
**Ursache:** `GoogleCalendarController::cron()` rief `$db->setPrefix()` nie auf.
→ Alle DB-Zugriffe (getConnection etc.) liefen ohne Tenant → kein Google-Konto gefunden.
**Fix:** Prefix-Setzung ganz oben in `cron()`, vor jedem DB-Zugriff.
**Regel:** Jeder Cron-Controller der `?tid=` bekommt, MUSS als erstes `setPrefix()` aufrufen.

### cron_dispatcher_log last_run ohne tid-Filter → Cross-Tenant-Scheduling-Fehler (Fix Mai 2026)
**Ursache:** `SELECT created_at FROM cron_dispatcher_log WHERE job_key = ?` hatte keinen tid-Filter.
Tenant A führte google_sync aus → Dispatcher für Tenant B: "Job kürzlich gelaufen → skip".
**Fix:** `WHERE job_key = ? AND status IN ('success','partial_error') AND (? = '' OR tid = ?)`.
**Neue Felder in `cron_dispatcher_log`:** `tid`, `http_code`, `response_excerpt` (Migration 054).

### KRITISCH: Smart Erinnerungen HTTP 401 + Feiertagsgrüße HTTP 403 + Geburtstagsmail HTTP 500 (Fix Mai 2026)

**Ursache 1 — Smart Erinnerungen 401:**
`OwnerPortalAdminController::cronSmartReminders()` las `?tid=` nicht und setzte keinen Tenant-Prefix.
`settings->get('portal_smart_reminder_token')` lief gegen falschen Tenant → Token = null → self-heal
generiert neuen Token → Dispatcher sendet alten Token → 401 bei JEDER Ausführung.
**Fix:** `$db->setPrefix($prefix)` BEVOR `settings->get()` aufgerufen wird.

**Ursache 2 — Feiertagsgrüße 403:**
`HolidayController::cron()` prüfte `if ($expected === '' || $key !== $expected) → 403`.
Bei leerem `cron_secret` (neuer Tenant, Token nie gesetzt) → sofort 403, kein Self-Healing.
Außerdem: kein `setPrefix($tid)` vor `settings->get()`.
**Fix:** Self-Healing Pattern wie `CronController::ensureCronToken()` implementiert.
Token fehlt/korrupt → auto-generieren + speichern + weiterausführen.

**Ursache 3 — Geburtstagsmail HTTP 500:**
`BirthdayMailService::alreadySentThisYear()` fragte `birthday_emails_sent` Tabelle direkt ab
ohne zu prüfen ob sie existiert → `Table not found` Exception → unkontrollierter Crash.
**Fix:** `tableExists()` + `ensureBirthdayEmailsSentTable()` (CREATE TABLE IF NOT EXISTS) +
try/catch in `alreadySentThisYear()` und `markSent()`.

### Übungs-/Hausaufgaben-Erinnerung: täglich → wöchentlich (Sonntag) (Fix Dez 2026)
**Ursache:** `SmartReminderService::sendExerciseReminders()` hatte keine Wochentags-Sperre,
nur `sentCutoff = -1 day` ("max 1x pro Tag"). Der Dispatcher-Job `smart_reminders` läuft
täglich 09:00 → Besitzer mit überfälligen Hausaufgaben bekamen JEDEN Tag eine Mail, bis sie
eine Aufgabe abhaken. Kundenbeschwerde: "Tgl ist sehr nervig".
**Fix:** Neues Setting `portal_exercise_reminder_weekday` (ISO 1=Mo...7=So, Standard: 7=So).
Methode bricht sofort ab, wenn `date('N')` nicht dem konfigurierten Wochentag entspricht.
`sentCutoff` auf `-7 days` angehoben ("max 1x pro Woche"), damit kein Doppelversand bei
mehrfachem Cron-Lauf am selben Sonntag. Der Dispatcher-Job selbst läuft weiterhin täglich
(günstiger Early-Return an 6 von 7 Tagen) — nur `sendExerciseReminders()` ist gated.
Die Inaktivitäts-Erinnerung (`sendInactivityReminders()`) ist unverändert (war bereits
auf max. 1x/Woche begrenzt).
→ Datei: `plugins/owner-portal/SmartReminderService.php`

**Ursache 4 — Google Sync no_connection als SUCCESS:**
`CronController::executeJob()` klassifizierte HTTP 200 + `status=skipped` + `reason=no_connection`
als `success=true`. Cron-Monitor sah "alles OK" obwohl keine Google-Verbindung bestand.
**Fix:** `executeJob()` erkennt jetzt `status=skipped` + alle skip-reasons → `finalStatus='skipped'`,
`success=false`. Dispatcher-Log erhält Status `'skipped'` statt `'success'`.

### Migration v064: Self-Healing Cron-Token-Seeding (Mai 2026)
`saas-platform/migrations/064_selfhealing_cron_tokens.sql`
Setzt `'__PENDING__'` als Platzhalter für alle 7 Cron-Tokens via `INSERT IGNORE`.
Beim ersten Cron-Aufruf: `isValidCronToken('__PENDING__') = false` → sofort echten Token generieren.

## Risiken
- Falsche Cron-URL oder Token führt zu Ausfällen.
- Fehlender `null`-Eintrag in FeatureRouteMap → 302 Redirect bei neuen Cron-Pfaden.
- Mailfehler bleiben unentdeckt ohne Monitoring.
- Tenant-Prefix nicht gesetzt → Cron verarbeitet leere Queue (falscher Tenant).
- `cron_dispatcher_log` ohne `tid`-Filter → Cross-Tenant Job-Scheduling-Fehler bei Multi-Tenant.

## TODOs
- Cron-Status in SaaS-Dashboard weiter ausbauen (letzte Ausführungszeit je Tenant, aufgeschlüsselt nach tid).
- Google Sync: Prüfen ob `sync_token` nach langer Pause noch gültig ist.

## Verlinkungen
- [[00-start/CRITICAL-RULES]]
- [[10-bugs/known-bugs]]

### Portal-Erinnerungen nur mit echten Aufgaben + beide Typen wöchentlich (Fix Dez 2026, Nachtrag)
**Meldung (Pilotpraxis):** Besitzer bekamen täglich "Wir vermissen Sie", obwohl keine Aufgaben existierten
(nur eine Testaufgabe verschickt).
**Fix in `SmartReminderService`:** Wochentag-Gate (`portal_exercise_reminder_weekday`, Standard Sonntag)
gilt jetzt für Übungs- UND Inaktivitäts-Erinnerung (`isReminderWeekday()`). Beide senden nur an Besitzer
mit aktivem Plan (`portal_homework_plans.status='active'`) mit mindestens einer Aufgabe in
`portal_homework_plan_tasks`. Fehlen Plan-/Task-Tabellen → nichts senden (konservativ).

### Beleg-Parser: Beschreibung war Absenderadresse (Fix Dez 2026)
`ReceiptParserService::extractDescription()` nahm im Fallback die 2. Zeile (meist Straße/PLZ).
Jetzt werden Adress-, Kontakt-, IBAN-/Steuer- und Belegkopf-Zeilen übersprungen.

### 3D-Anatomie: Einzelmuskel-Modus deaktiviert (Dez 2026)
`public/assets/js/anatomy-3d-viewer.js`: `MUSCLE_MODE_ENABLED = false` — Muskelmodell/Schalter
ausgeblendet, Regionen-Flächenfärbung bleibt. Gespeicherte Befunde bleiben unberührt.
Wiederaktivierung nach fachlicher Abstimmung (geplant 2027).


### Support-Chat: dringende E-Mail an den Betreiber (Dez 2026)
- Auslöser: neue Anfrage (`FeedbackController::submit`), Antwort einer Praxis (`replyFromPractice`) und App-Feedback (SaaS `FeedbackController::apiSubmit`).
- Praxis-App: `app/Services/SupportAlertMailer.php` liest SMTP/Empfänger aus der SaaS-DB (`saas_settings`), Fallback MAIL_* der Praxis-App. SaaS: `MailService::sendSupportAlert()`.
- Mail: Betreff `[DRINGEND] …`, Header X-Priority 1 / Importance High / Priority urgent, Reply-To = Absender, Link `{platform_url}/admin/feedback/{id}` (Setting `platform_url`, optional).
- Empfänger: `notify_email` (mehrere mit Komma), leer → alle aktiven `saas_admins`. Schalter `notify_support_message` (Standard an) unter SaaS-Admin → Einstellungen → Benachrichtigungen.
- Versand nach `fastcgi_finish_request()`, Timeout 8 s, Fehler nur im Error-Log – Chat wird nie blockiert.
- Voraussetzung: SMTP unter SaaS-Admin → Einstellungen → E-Mail gepflegt. Echter Versand lokal nicht getestet.
- Gegenrichtung: Antwortet der Admin im SaaS-Support (`FeedbackController::reply`), bekommt die Praxis eine Mail „Ihre Support-Anfrage wurde beantwortet“ mit Antworttext und Link zu app.therapano.de (`MailService::sendSupportReplied`). Empfänger: `feedback.email`, sonst `tenants.email`. Sendefehler blockieren die Antwort nicht.
- Schalter `notify_support_reply_customer` (Standard an) unter SaaS-Admin → Einstellungen → Benachrichtigungen schaltet die Kunden-Mail bei Support-Antworten ab.
