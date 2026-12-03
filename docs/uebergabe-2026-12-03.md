# Übergabe für eine neue Sitzung (Stand 03.12.2026)

Dies ist der Gedächtnis-Ersatz für den langen Chat. Zuerst lesen: `CLAUDE.md`, dann diese Datei, dann
`claude-obsidian/10-bugs/2026-12-02-mobile-karten-und-halter-layout.md` (Nachträge 1–13 mit allen technischen Details).

## Arbeitsweise / Regeln des Inhabers (Florian)
- Immer direkt auf `main` committen und pushen (kein Feature-Branch). Nach Änderungen `claude-obsidian` aktualisieren.
- Ehrlich berichten, was getestet wurde und was nicht. Auth-/Tenant-/Domain-Logik nur auf ausdrücklichen Auftrag ändern.
- Eileen (Mitgründerin, Praxis „Tierphysio Wenzel") will: Schritt für Schritt, erst Fehler beheben, nicht viele Dinge gleichzeitig ändern,
  keine Eingriffe in ihre Daten/Umsätze ohne Rücksprache. Kommunikation über WhatsApp/Telefon (Florian). Einfache Sprache.
- Es gibt KEINEN Push-Server (push-thera) mehr. Echtzeit = Polling; im Hintergrund nur E-Mail.

## Wichtigste technische Erkenntnisse
- **Live-Layout der Praxis-App = `storage/themes/smart-tierphysio/layout.twig`** (nicht `templates/layouts/base.twig`!). UI-Änderungen dort machen.
- Öffentliche Seiten laden Bilder ohne Praxis-Kontext (`/uploads/…` geht nicht) → Logo per `data:`-URI einbetten.
- Features (Mahnwesen `dunning` ab Tarif „ultra", Erinnerungen `reminders` ab „pro") werden pro Praxis im SaaS-Admin unter Features freigeschaltet.
- Test-Harness: Twig-Layout mit Platzhalter-Funktionen rendern + `python3 -m http.server` auf Ordner mit Symlinks auf `public/assets`, `public/themes`; Playwright für Browser-Tests; QR mit OpenCV prüfen.

## Was seit 01.12. erledigt ist (alles auf `main`)
- Android-App SaaS-Admin v2.0.1 (nativ, Compose) + Token-API `/api/admin/v1`; Reparatur-Route nur noch für Admins. APK: `releases/TheraPano-Admin-v2.0.1.apk`.
- Praxis-App: Handy-Layout Halter-Seite, antippbare Karten, Header-Dropdowns über dem Inhalt, Seitenübergänge entfernt, Rechnungsseite ohne Neulade-Schleife.
- Support: Gesendet-Bestätigung + Verlauf (✓/✓✓), schnelleres Aktualisieren, Zustellbericht (E-Mail/Push) in der SaaS-Bubble, Praxis-Zuordnung über DB-Prefix (statt nur E-Mail+Status), mehrere Anhänge, Fotos werden verkleinert.
- Mahnwesen: Menüpunkt (nur bei Feature), bezahlte Rechnungen ausgeblendet/gesperrt, Alert-Fenster ehrlich (echte Serverantwort, richtige Tage), Zustellung gegen Fehler 500 abgesichert.
- Anmeldung: Adresse Pflicht, Einladung = voller Anmeldebogen (+Logo), Anamnesebögen (Standard, ausführlich nach Eileens Vorlage, eigener Baukasten, Auswahl pro Praxis), QR-Code + fester Link.
- Google-Kalender: nur noch Einweg (TheraPano → Google), Knopf zum Entfernen alter Importe.
- Nachricht an Eileen: `docs/nachricht-an-eileen.md`; Mahnwesen-Anleitung: `docs/anleitung-mahnwesen.md`.

## Offen / Wartet auf Rückmeldung
1. **Support-Zustellung:** Florian antwortet Eileen einmal im SaaS-Admin und schickt die Zeile „Zustellbericht" (E-Mail gesendet/NICHT gesendet + Grund). Danach gezielt weitermachen (Mail-Einstellungen? Spam?).
2. **Fehler 500 bei „Erinnerung erstellen"**: Ursache unbekannt; jetzt zeigt die Meldung den Grund (auch Log `[Mahnwesen] …`). Foto der Meldung abwarten.
3. **„Suki"** (zweiter Patient bei Halterin Beckmann) fehlt in der Tierliste. Im Code wird nichts gelöscht; vermutlich anderem/doppeltem Halter zugeordnet. Prüfung nur in der Praxis-DB (Suche /patienten „Suki", Halter-Duplikate).
4. **Testrechnung 0031 „Florian Engelhardt · Chanel"** (30 €) liegt im echten Konto der Praxis und zählt im Umsatz → mit Eileen klären, sauber stornieren/entfernen (nicht stillschweigend löschen).
5. Mahnwesen-Menü erscheint nur, wenn Florian `reminders`/`dunning` für die Praxis freischaltet (SaaS-Admin → Features).
6. Google-Kalender: Eileen/Florian muss einmal „Importierte Google-Einträge entfernen" drücken.
7. Telefontermin Donnerstag mit Eileen (Einführung, Bildschirm teilen) – Florian organisiert.
8. Anamnesebogen: Datei-Upload (Röntgen/Befunde) **jetzt enthalten** (PDF/Fotos, max. 5×15 MB, Übernahme in den Verlauf; live getestet). Datenschutz-/DSGVO-Text der Praxis juristisch prüfen lassen (Einstellungen → Datenschutz).
9. Optional: Web-Push ohne Push-Server (VAPID, eigener Abo-Speicher) – nur falls E-Mail nicht reicht.
10. Hostinger-Connector ist verbunden und funktioniert. **Auto-Deploy von GitHub greift nicht** (Live-Stand hing beim 02.12.) → nach jedem Push manuell deployen (`hosting_git_deploy-website-repository`, Details: Bug-Datei Nachtrag 14). Optional: Webhook aus hPanel → Git in GitHub → Settings → Webhooks eintragen.
11. Fehler 500 beim Anlegen von Erinnerung/Mahnung: behoben (Fremdschlüssel `created_by`, Nachtrag 14) und **live getestet** in der Demo-Praxis (Login `info@therapano.de`, Passwort hat Florian – nicht in Dateien speichern). Mailversand: einmal „data not accepted" (vorübergehend), danach erfolgreich; Fehlermeldungen zeigen jetzt die Server-Antwort (Nachtrag 16).
12. Patientenfotos: nicht mehr öffentlich im Hostinger-CDN (Nachtrag 15).
13. PDF-Schriftzug-Bilder: jetzt pro Praxis getrennt (`uploads/pdf-<art>-….png` im Praxis-Ordner); bestehende Werte bleiben beim gemeinsamen Standard (Wenzel unverändert). Erledigt + live getestet.
14. **Automatisches Einspielen (CI):** `.github/workflows/deploy.yml` → bei jedem Push auf main: PHP-Syntax, Twig-Prüfung, `tests/ci/run_tests.php`, dann Hostinger-Webhook (JSON-POST!) und `tests/ci/smoke_live.sh` (wartet bis `/healthz.php` den neuen Commit zeigt, prüft Seiten + Demo-Login). **Florian muss einmal 3 Secrets in GitHub eintragen** (Settings → Secrets and variables → Actions): `HOSTINGER_DEPLOY_WEBHOOK` (Deploy-Adresse aus hPanel → Git), `DEMO_USER`, `DEMO_PASS`. Die Webhook-Adresse NIE ins Repo schreiben (öffentlich). Details: `claude-obsidian/07-features/ci-auto-deploy.md`.
15. **Patienten-Modal = einzige Akte** (Florian): Abgleich mit alter Akte gemacht. Behoben: Speichern im Modal löschte Gewicht/Impfpass/Versicherung/Verstorben am (Datenverlust!), Naturheilkunde/Therapiebericht/Einzel-Hausaufgaben + Therapieplan-PDF/E-Mail fehlten im Modal, Hausaufgaben anlegen/löschen gaben Fehler 500. Details: `claude-obsidian/10-bugs/2026-12-03-patienten-modal-paritaet.md`.
