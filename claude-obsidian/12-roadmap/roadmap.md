# Roadmap

## Beschreibung
Geplante Themenblöcke nach Architekturdomänen.

## Zweck
Orientierung, welche Features live sind vs. geplant.

## Relevante Dateien im Repo
- `templates/dogschool/*`
- `plugins/therapy-care-pro/*`
- `plugins/owner-portal/*`

## Datenfluss
Produktidee → Entscheidung → Implementierung → Brain-Update.

## Wichtige Regeln
- Roadmap-Einträge als `planned`, `in_progress`, `released`, `paused` markieren.

## Risiken
- Unklare Roadmap führt zu inkonsistenten Agent-Implementierungen.

## Priorisierte Roadmap

**Zuletzt aktualisiert:** 2026-12-03  
**Quelle:** [[00-start/open-items]] + Feature-Detailseiten.

| Prioritaet | Thema | Status | Referenz |
|---|---|---|---|
| P0 | Hundeschulen-Dashboard: Paket-Verkauf-Modal AJAX/JSON-Fix | released 2026-05-12 | [[10-bugs/known-bugs]] |
| P1 | Dashboard-Paketverkauf: Paketkatalog dynamisch befuellen | released 2026-05-12 | [[07-features/hundeschulen-support]] |
| P1 | Befund-Show: NRS als Read-only-Skala anzeigen | released 2026-05-12 | [[07-features/3d-befundmodell-schmerzskala]] |
| P1 | Befund-PDF: Anatomy-Zeichnungen/Marker exportieren | released 2026-05-12 | [[07-features/3d-befundmodell-schmerzskala]] |
| P1 | Google Kalender: Patient/Owner-Matching in Admin-UI sichtbar machen | released 2026-05-12 | [[07-features/google-calendar-sync]] |
| P1 | Chat-Medien: Video-Preview und Bild-Resize | released 2026-05-12 | [[07-features/whatsapp-style-chat]] |
| P2 | Google Kalender: Recurring Events und Timezone-Verhalten klaeren | verified/released 2026-05-12 | [[07-features/google-calendar-sync]] |
| P2 | Veterinary Anatomy Engine: Layer-Engine/Assets planen | blocked/planned | [[07-features/veterinary-anatomy-engine]] |
| P2 | Feature-Dokus: Soll-/Ist- und E2E-Flows konkretisieren | open | [[07-features/README]] |
| P2 | Finanz-Autopilot: Cron-Erinnerung an Mitarbeiter bei unbearbeiteten überfälligen Rechnungen (Mahnwesen selbst ist bereits vollstaendig, siehe Korrektur Teil 4) | open, optionale Ergaenzung | [[07-features/finanz-autopilot]] |
| P1 | Zahlung im Portal: Online-Zahlfunktion fuer Tierbesitzer im Owner-Portal bauen (aktuell nur Rechnungsliste) | open, aus Vollaudit 2026-07-01 | [[07-features/zahlung-im-portal]] |
| P1 | Video-Feedback: Annotations-/Kommentar-Modul ergaenzen oder Feature-Namen korrigieren | open, aus Vollaudit 2026-07-01 | [[07-features/video-feedback]] |
| P0 | TherapyCare AI / TrainingCare AI: echte KI-Funktionalitaet (Grok/Gemini) gebaut | **released 2026-07-01** | [[07-features/ai-integration]] |
| P2 | KI-Integration: Rate-Limiting/Kostenkontrolle, Caching, Audit-Log pro Tenant ergaenzen | open | [[07-features/ai-integration]] |
| P2 | KI-Integration auf weitere Bereiche ausweiten (z.B. Marketing-Automation-Texte, Feedback-Kategorisierung) | open | [[07-features/ai-integration]] |
| P2 | Marketing Automation: Kampagnen-/Automations-Backend bauen (aktuell nur Reporting-Dashboard) | open, aus Vollaudit 2026-07-01 | [[07-features/marketing-automation]] |
| P2 | Gamification: Punkte/Streaks/Achievements bauen oder Feature auf "Fortschritts-Badges" umbenennen | open, aus Vollaudit 2026-07-01 | [[07-features/gamification]] |
| P0 | Veterinary Anatomy Engine: Status-Korrektur "blocked" → "implemented", Marketing/Vertrieb informieren | released 2026-07-01 (Doku-Fix) | [[07-features/veterinary-anatomy-engine]] |
| P2 | Portal-Checkliste: Backend-Controller identifizieren und Funktionsumfang dokumentieren | open, aus Vollaudit 2026-07-01 | [[07-features/portal-checkliste]] |
| P2 | Weiterer Vollaudit-Sweep: restliche `plugins/*` und `app/Controllers/*` systematisch gegen 07-features abgleichen (bisher nur Stichprobe der auffaelligsten Luecken) | open | [[07-features/README]] |

## Roadmap Dezember 2026 (Entscheidung Florian, 03.12.2026)

Quelle: Live-Tests 03.12., Wettbewerbsvergleich [[13-marketing/vergleich-therapano-vs-theratap]], Rückmeldungen einer Pilotpraxis.

### In Arbeit (beauftragt)
| Prio | Thema | Status | Notiz |
|---|---|---|---|
| P0 | Automatisches Einspielen (GitHub → Hostinger) + automatische Tests + Live-Prüfung nach Deploy | done (Secrets fehlen noch) | Anlass: Live-Stand hing tagelang beim 02.12. Siehe [[ci-auto-deploy]] |
| P1 | Befund-Upload im Anamnesebogen (Röntgen/Befunde durch Tierhalter) | released 2026-12-03 | Wunsch einer Pilotpraxis, [[07-features/patient-intake]] |
| P1 | Rechnungsentwurf aus Terminen („alles seit der letzten Rechnung" mit einem Klick) | done (03.12.) | [[rechnung-aus-terminen]] |
| P1 | Diktat per Sprache → KI füllt Befund/Notiz | done (03.12., Akteneintrag + Bearbeiten) | [[diktat]] – nächster Schritt: Berichte/Befund-Felder |
| P1 | Tourenplanung Hausbesuche (Karte + optimierte Route) | done (03.12.) | [[tourenplanung]] |
| P1 | Online-Zahlung im Besitzerportal (Zahllink PayPal/Stripe der Praxis + Zahlungs-QR auf Rechnung) | done (03.12., Portal + Mobile-API) | [[online-zahlung-portal]] – offen: QR auch aufs Rechnungs-PDF |
| P1 | Android-App 2.0 – Neubau mit neuem Design, Diktat, Touren, Akte | done (03.12., Gerätetest offen) | [[android-app-v2]] |
| P1 | Portal-App 2.0 – Neubau „Wärme & Wiedererkennung“ (alle Portal-Funktionen) | done (04.12., Gerätetest offen) | [[portal-app-v2]] |
| P1 | Portal-Selbstverwaltung: eigene Daten, Einwilligungen, Tier bearbeiten/Foto, „verstorben“ melden (Web + App 2.0.2) | done (04.12., Gerätetest offen) | [[portal-selbstverwaltung]] |
| P1 | Support-Chat in der Praxis-App (Android/iOS) auf Stand Web-Messenger + Mobile-API | done (08.12., App 2.0.3, Gerätetest offen) | [[feedback-system]] |
| P1 | iOS-Apps (Praxis + Portal) für TestFlight/App Store vorbereiten | in progress (08.12.: Projekt + Workflow fertig, Apple-Secrets/App-Einträge offen) | [[ios-apps]] |

### Geplant (noch nicht beauftragt)
| Prio | Thema | Status | Warum |
|---|---|---|---|
| P0 | Zuverlässiger E-Mail-Versanddienst (EU-Anbieter, z. B. Brevo/Postmark/Mailjet) mit Zustellnachweis | planned | Free-Hostinger-Postfach lehnte am 03.12. einmal ab („data not accepted"); Support-/Erinnerungs-Mails hängen daran |
| P0 | Datensicherung pro Praxis (täglich) + geprobte Wiederherstellung | planned | Datenverlust nach DB-Rücksprung Oktober 2026 |
| P1 | Zwei-Faktor-Anmeldung (TOTP) für Praxis-Nutzer und SaaS-Admin | planned | nicht vorhanden (Code geprüft 03.12.) |
| P1 | Terminerinnerung per SMS/WhatsApp an Tierhalter | planned | weniger Ausfälle; bisher nur E-Mail, kein SMS-Code vorhanden |
| P2 | Online-Buchung als einbettbares Website-Widget + Selbst-Absage durch Kunden | planned | TheraTap ausgereifter |
| P2 | Stempel-/Zehnerkarten für alle Behandlungsarten (automatisch bei Terminabschluss) | planned | bisher nur Hundeschul-Pakete |
| P2 | Praxis-Auswertungen: Auslastung, Stammkunden, Einzugsgebiet-Karte, Heatmap | planned | |
| P2 | Mehrere Therapeuten: eigener Kalender je Therapeut + Team-Vergleich | planned | |
| P3 | E-Rechnung (XRechnung) | planned | nur nötig bei Rechnungen an Firmen/Behörden, nicht an private Tierhalter |

## TODOs
- Nach jedem Fix Status in dieser Tabelle und in [[00-start/open-items]] synchronisieren.

## Verlinkungen
- [[07-features/README]]
- [[11-decisions/decision-log]]
- [[00-start/open-items]]
