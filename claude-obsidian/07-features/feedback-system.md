# Feedback & Support System

> Status: **Implementiert** (Mai 2026)

Das Feedback-System ist gleichzeitig das Support-System für Praxisinhaber, Therapeuten und Trainer.

## Überblick

- **Floating Action Button (FAB)** rechts unten auf allen Praxis-Seiten (in `base.twig`)
- Öffnet ein Bootstrap-5-Modal mit Formular
- Speichert direkt in der zentralen SaaS-Tabelle `feedback`
- SaaS-Admin kann Status setzen, interne Notiz hinterlassen, Anhänge öffnen

## UI-Integration (Praxis-App)

### FAB-Positionierungsregel
```css
#feedback-fab {
    position: fixed;
    right: 1.25rem;
    bottom: 1.25rem;
    z-index: 1040;
}
/* Seiten mit festem unterem Bereich: body[data-chat-bar="1"] → bottom: 5rem */
```

- **Standard**: `bottom: 1.25rem`
- **Mit Chat-/Send-Bar**: `<body data-chat-bar="1">` → FAB rutscht auf `bottom: 5rem`
- Alle Seiten über `layouts/base.twig` — nur für eingeloggte Nutzer sichtbar (`{% if current_user %}`)

## Praxis-Messenger „Hilfe & Support“ (Neubau Dezember 2026)

Aktives Theme `smart-tierphysio` bindet die Oberfläche über
`templates/partials/support_messenger.twig` ein (vorher Inline-Block in `storage/themes/smart-tierphysio/layout.twig`).
`templates/layouts/base.twig` (nicht aktives Standard-Layout) hat noch die alte Variante.

- **FAB**: Verlauf-Button, beim Überfahren Text „Hilfe & Support“, Puls-Ring + Zähler bei ungelesenen Antworten.
  Klick bei ungelesenen Antworten öffnet direkt „Meine Anfragen“. FAB wird ausgeblendet, solange das Fenster offen ist (`body.fbx-open`).
- **Fenster**: Desktop schwebend unten rechts (420 px, per Knopf auf 760 px vergrößerbar, gemerkt in `localStorage tp_fb_wide`), Handy Vollbild.
  Bootstrap-Modal `#feedback-modal`; Tab-IDs `fb-tab-new|inbox|news` unverändert (Glocke in der Topbar nutzt sie).
- **Neue Anfrage**: Kategorie-Kacheln (Radio `type`), Priorität als Segment (Radio `priority`), Platzhalter/Tipp je Kategorie,
  Zeichenzähler, mehrere Anhänge mit Vorschau (Auswahl, Drag & Drop, Strg+V), Entwurf in `localStorage tp_fb_draft`,
  Strg+Enter sendet. Erste Datei geht mit `/feedback/submit`, weitere als Folge-Antworten. Nach dem Senden „Zur Unterhaltung →“ öffnet direkt den neuen Verlauf.
- **Meine Anfragen**: Suche, Filter (Alle/Ungelesen/Offen/Erledigt mit Zählern), letzte Nachricht mit „Du:/Support:“, relative Zeit, Status-/Prioritäts-Pills.
- **Unterhaltung**: gruppierte Blasen mit Avatar, Tagestrenner, Trenner „Neue Nachrichten“ (springt dorthin), Links klickbar, Bild-Lightbox
  (Esc schließt nur die Vorschau), mehrere Anhänge (Auswahl/Drag & Drop/Einfügen), Schnellantworten, Enter sendet, Shift+Enter Zeilenumbruch,
  „Unterhaltung kopieren“, **Als erledigt markieren / Wieder öffnen**. Offener Verlauf aktualisiert sich alle 8 s.
- **Neuigkeiten**: Ankündigungen von TheraPano.de als Liste + Verlauf mit Antwortfeld.
- Erfolgs-Toasts werden unterdrückt, solange das Fenster offen ist (würden sonst das Eingabefeld verdecken); Fehler-Toasts erscheinen.
- `window.TPSupport.open('new'|'inbox'|'news', id?)` öffnet das Fenster von anderen Stellen aus.

### Endpunkte (Praxis)
- `GET /feedback/history` liefert zusätzlich (additiv) `priority`, `last_at` (letzte Aktivität), `last_sender` (`admin`/`tenant`).
- **Neu** `POST /feedback/{id}/status` (`status=resolved|open`, CSRF) → `FeedbackController::setStatus`: nur eigene, keine Ankündigungen;
  setzt Status und legt eine Verlaufsnotiz der Praxis an („✅ Als erledigt markiert …“ / „🔄 Anfrage wieder geöffnet.“), die der Support im Admin sieht
  und die im Praxis-Chat als mittige Statuszeile erscheint. Kein Mail-Alarm.

## Formularfelder

| Feld | Pflicht | Beschreibung |
|---|---|---|
| type | Ja | bug / feature / support / question / praise / other |
| subject | Nein | max. 255 Zeichen |
| message | Ja | Freitext |
| priority | Nein | low / normal / high / critical |
| attachment | Nein | Bild (JPEG, PNG, WebP, GIF) oder PDF, max. 5 MB |

### Automatisch erfasst
- `current_url` — aktuelle Seite (window.location.pathname)
- `user_id`, `user_name` — aus Session
- `tenant_id`, `tenant_name` — via SaaS-DB-Lookup (aus tenant_table_prefix)
- `user_agent` — Browser HTTP-Header
- `platform` — immer `'web'`
- Timestamp — MySQL `DEFAULT CURRENT_TIMESTAMP`

## Architektur

### Praxis-App → SaaS-DB

```
POST /feedback/submit
  → app/Controllers/FeedbackController.php::submit()
  → PDO-Verbindung zur SaaS-DB (saas_db.* Config)
  → INSERT INTO feedback (...)
```

- `FeedbackController` liegt unter `app/Controllers/FeedbackController.php`
- Route: `POST /feedback/submit` mit `['auth']`-Middleware
- CSRF via `_csrf_token` POST-Parameter (Session::validateCsrfToken)
- Anhänge landen unter `storage/feedback/feedback_<random>.{ext}`

### SaaS-Admin

- Übersicht: `GET /admin/feedback`
- Detail: `GET /admin/feedback/{id}`
- Status-Update: `POST /admin/feedback/{id}/status`
- Löschen: `POST /admin/feedback/{id}/delete`
- Alle gelesen: `POST /admin/feedback/mark-all-read`

## DB-Schema (SaaS `feedback`-Tabelle)

Migration `011_feedback_and_payment.sql` — Grundstruktur  
Migration `069_feedback_support_fields.sql` — Erweiterung

Neue Felder (v069):
- `subject` VARCHAR(255)
- `type` ENUM(bug, feature, support, question, praise, other)
- `status` ENUM(open, in_progress, resolved, closed) DEFAULT 'open'
- `priority` ENUM(low, normal, high, critical) DEFAULT 'normal'
- `current_url` VARCHAR(500)
- `user_id` INT UNSIGNED
- `user_name` VARCHAR(200)
- `user_agent` TEXT
- `attachment_path` VARCHAR(500)
- `admin_note` TEXT
- `resolved_at` DATETIME

## Sicherheit

- Nur eingeloggte Praxis-Nutzer (`['auth']` Middleware)
- CSRF-Token-Prüfung im Controller
- XSS: `htmlspecialchars + strip_tags` auf allen Inputs
- Anhänge: MIME-Type-Validierung via `finfo`, nur Bilder + PDF
- Kein Tenant-Cross-Leak: Feedback wird pro Tenant gespeichert

## Performance (2026-12-08)
Support-Chat lud in Praxis und SaaS-Admin sehr langsam. Ursachen und Abhilfe:
- **Sitzungssperre:** PHP sperrt die Session pro Anfrage → Liste, Verlauf, Abruf und jedes Galerie-Bild warteten aufeinander.
  Lesende Endpunkte geben die Sperre früh frei (`session_write_close()`): Praxis `history`, `thread`, Datei-Auslieferung;
  SaaS `apiThreads`, `apiThread`, `apiUnreadCount`, `attachment`, `replyFile`. Nur dort, wo danach nichts mehr in die Session geschrieben wird.
- **SaaS-Verbindung:** Praxis-`FeedbackController` öffnet nur noch eine PDO-Verbindung pro Anfrage (vorher bis zu 3);
  die Praxis-Zuordnung (`resolveTenantInfo`) wird pro Sitzung gemerkt (`$_SESSION['_fb_tenant']`, Schlüssel Präfix|E-Mail).
- **information_schema:** Spaltenprüfung für Anhänge per `SHOW COLUMNS … LIKE` und pro Sitzung gemerkt (`_fb_att_cols`).
- **Abfragen:** Liste nutzt eine gesammelte „letzte Antwort je Anfrage" (`MAX(id)`) statt 4–5 Unterabfragen pro Zeile.
  Das nachträgliche Zuordnen alter Nachrichten ohne `tenant_id` (UPDATE per E-Mail) läuft nur noch einmal pro Sitzung.
- **Bilder:** `sendFeedbackFile()` (beide Apps) liefert mit `?thumb=1` ein Vorschaubild (max. 640 px JPEG, einmalig in
  `storage/feedback/.thumbs/` erzeugt, GD nötig; Rückfall aufs Original, wenn GD fehlt oder die Vorschau nicht kleiner ist),
  dazu ETag/304 und 7 Tage Browser-Cache. Galerie/Blasen laden die Vorschau, die Großansicht (Lightbox, `data-full`) das Original.
- Bubble-JS auf `?v=5` gehoben.

## Mobile-API + App-Messenger (2026-12-08, App 2.0.3)
Die Praxis-App (Android/iOS) nutzt **denselben** `FeedbackController` wie der Web-Messenger – keine zweite Logik.
`MobileApiController::supportController()` prüft den Bearer-Token und ruft `FeedbackController->forMobileUser($user)`.
Im Mobil-Modus: Benutzer aus dem Token statt `Auth::user()`, kein CSRF (Token reicht), `platform` = android|ios,
Datei-URLs zeigen auf `/api/mobile/support/...` (brauchen den Bearer-Header). Web-Verhalten unverändert
(geprüft 08.12. lokal: CSRF 403 ohne Token, Antwort/Erledigt/Wieder öffnen/Neue Anfrage 200, `platform=web`).

| Methode | Pfad | Zweck |
|---|---|---|
| GET | `/api/mobile/support` | Liste + `unread` (wie `/feedback/history`) |
| POST | `/api/mobile/support` | Neue Anfrage (multipart: type, priority, subject, message, platform, attachment ≤ 5 MB Bild/PDF) |
| GET | `/api/mobile/support/{id}` | Verlauf (markiert Support-Antworten gelesen) |
| POST | `/api/mobile/support/{id}/reply` | Antwort (multipart: message, file ≤ 10 MB) |
| POST | `/api/mobile/support/{id}/status` | `status=resolved|open` + Systemnotiz |
| GET | `/api/mobile/support/file/{id}` | Anhang einer Antwort (`?thumb=1` Vorschau) |
| GET | `/api/mobile/support/{id}/attachment` | Anhang der ursprünglichen Anfrage |

App-Seite (`flutter_app/lib/screens/support/`): `support_inbox_screen.dart` (Suche, Filter Alle/Ungelesen/Offen/Erledigt,
Neuigkeiten, Ungelesen-Zähler, Abruf alle 20 s), `support_thread_screen.dart` (Tagestrenner, „Neue Nachrichten“,
Gruppierung Datei-ohne-Text ≤ 5 Min → Galerie 1/2/3/4/+N, Lightbox mit Wischen, Dokumente öffnen, Links klickbar,
Schnellantworten, Erledigt/Wieder öffnen, Systemnotizen, Verlauf kopieren, Abruf alle 8 s),
`support_compose.dart` (Kategorie-Kacheln, Dringlichkeit, mehrere Dateien – erste Bild/PDF ≤ 5 MB an die Anfrage,
weitere als Antworten wie im Web, Entwurf bleibt erhalten), `support_common.dart` (Texte/Farben wie Web).
Einstieg: „Mehr“ → Konto → **Support** (Badge = ungelesene Antworten, Abruf mit dem Nachrichten-Zähler alle 60 s). Route `/support`, `/support/:id`.
Tests: `flutter_app/test/support_messenger_test.dart` (320/412/900 px, hell/dunkel, Gruppierung, Trenner, Systemnotiz).

## Bekannte TODOs
- [ ] Index `feedback_replies(feedback_id, created_at)` per SaaS-Migration ergänzen, falls die Tabelle groß wird.

- [ ] E-Mail-Benachrichtigung an Betreiber bei neuem Feedback
- [ ] Filterschaltflächen im Admin für `status=open`, `type=support`, `priority=high`
- [ ] Anhang-Preview im SaaS-Admin (derzeit nur externer Link)
- [ ] `templates/layouts/base.twig` (Standard-Layout ohne Theme) auf `partials/support_messenger.twig` umstellen
- [x] Praxis-App (Flutter): Support-Chat an neue Funktionen angleichen – erledigt 2026-12-08 (App 2.0.3, s. unten)

## Fehler direkt an den Support senden (2026-12-12)
- Jede **Fehler-Einblendung** (`showAppToast` mit type/color `error`/`danger`, auch Flash-Fehler als Toast) und die rote **Flash-Fehlerbox** (`flash.error` in `smart-tierphysio/layout.twig` und `layouts/base.twig`) haben den Knopf **„An Support senden“**.
- Klick → `window.TPSupport.reportError(text)` (in `partials/support_messenger.twig`): öffnet „Neue Anfrage“ mit Art **Fehler**, Priorität **Hoch**, Betreff „Fehlermeldung: …“ und Nachricht mit Fehlertext, Seite und Zeitpunkt + „Was wollte ich gerade tun?“. Der Nutzer ergänzt und sendet; Screenshot kann angehängt werden.
- Fehler-Toasts bleiben dafür mindestens 15 s sichtbar, die Flash-Fehlerbox 20 s.
- Lokal getestet (Playwright): Toast-Knopf und Flash-Knopf öffnen das vorausgefüllte Formular, Absenden → 200, Eintrag in `feedback` mit type=bug, priority=high.
- TODO: gleicher Knopf in den Apps (Fehler-SnackBars → Support-Chat vorausgefüllt).

## Support-Statistik im SaaS-Admin (2026-12-12)
- Route `GET /admin/feedback/statistik` → `FeedbackController::stats()` → `templates/admin/feedback/stats.twig`; Knopf 📊 im Kopf der Nachrichten-Liste.
- Zeitraum `?range=30|90|365|all` (Standard 90; ab 12 Monaten monatlich, sonst wöchentlich). Ankündigungen ohne Praxis-Antwort zählen nicht (`VISIBLE_SQL`).
- Kennzahlen „Aktueller Stand“: offen / in Bearbeitung / erledigt (resolved+closed) / offene Störungen (Art bug) + kritische.
- Kennzahlen „Zeitraum“: gemeldet, davon Störungen, erledigt, Median erste Antwort (erste Admin-Antwort) und Median Lösungszeit (`resolved_at`).
- Diagramme (Chart.js 4.4.3): gemeldet vs. erledigt je Woche/Monat (Tooltip „davon Störungen“), unerledigte Anfragen im Verlauf (Ende jedes Abschnitts), Status nach Art (gestapelt), Störungen nach Praxis (Top 8), unerledigte nach Dringlichkeit, Plattform; Tabelle „Übersicht nach Art“ als Textansicht.
- Farben: Offen orange, In Bearbeitung blau, Erledigt aqua (Validator: alle Prüfungen bestanden, hell + dunkel; hell Kontrast-Warnung → Tabelle vorhanden). Hell/Dunkel wird an der echten Kartenfarbe erkannt (Admin setzt `data-bs-theme` nicht zuverlässig).
- **Fix nebenbei:** `public/js/vendor/chart.umd.js` war durch `vendor/` in `saas-platform/.gitignore` nie im Repo → live 404, d. h. auch die Dashboard-Diagramme fehlten. Jetzt eingecheckt, `.gitignore` mit `!public/js/vendor/`.
