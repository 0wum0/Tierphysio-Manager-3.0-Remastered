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
