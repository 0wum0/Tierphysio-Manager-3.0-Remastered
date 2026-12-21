# Datenschutz-Einwilligung fehlte bei Tierhaltern (Ticket #62)

**Gemeldet:** 21.12.2026, Pilotpraxis. Bei vielen Tierhaltern stand „keine Einwilligung erfasst“, obwohl sie sich online angemeldet hatten (Pflicht-Haken Datenschutz).

## Ursache
- Es wurden keine Einwilligungen gelöscht. Kein Code setzt `gdpr_consent` zurück, außer bei einem ausdrücklichen Widerruf.
- Die Zustimmung aus Online-Anmeldung bzw. Einladungslink wurde bisher nur gespeichert, wenn dabei ein **neuer** Tierhalter angelegt wurde.
- Ein schon vorhandener Tierhalter (gleiche E-Mail) blieb ohne Einwilligung. Das gilt auch für von Hand übernommene Anmeldungen.
- Seit dem Datenschutz-Hinweis in Tierakte und Halterseite (10eb727) wird das sichtbar.

## Lösung
- `App\Services\GdprConsentHeal`:
  - **heal()** trägt die Einwilligung nur mit Nachweis nach:
    - Online-Anmeldung: `patient_intake_submissions` über E-Mail oder `accepted_owner_id`. Datum = `privacy_accepted_at`, sonst `created_at` der ersten Anmeldung.
    - Einladungslink: `patient_invite_tokens.accepted_owner_id`, Datum = `accepted_at`.
  - Bestehende Einwilligungen und Widerrufe (`gdpr_revoked_at`) bleiben unangetastet.
  - Die Quelle steht in `gdpr_consent_source` (`online-anmeldung`, `einladungslink`, `praxis-bestaetigt`, `praxis`).
  - **runOnce()** läuft einmal je Tenant in der Auto-Migration (Setting `gdpr_heal_version`, Marker `:r2`).
- Die Übernahme einer Anmeldung bzw. Einladung setzt die Einwilligung jetzt auch beim **bestehenden** Tierhalter (COALESCE, nie bei Widerruf).
  - Beim Einladungslink werden die Spalten **vor** der Transaktion angelegt, weil ALTER TABLE sonst implizit committet.
- Ein Widerruf merkt sich jetzt `gdpr_revoked_at`. Widerrufe vor dem 21.12.2026 haben diesen Marker nicht.
- `/tierhalter/datenschutz` (nur Admin):
  - Liste der Tierhalter ohne Einwilligung.
  - Sammel-Bestätigung durch die Praxis mit Pflicht-Haken als Verantwortliche. Datum = Anlagedatum des Tierhalters, Quelle `praxis-bestaetigt`. Widerrufene werden bei „alle auswählen“ nicht mit angehakt.
  - Es wird nichts an Tierhalter verschickt.
- Die Halterseite zeigt die Quelle an, z. B. „zugestimmt am 01.03.2025 (über die Online-Anmeldung)“.

## Grundsatz
Keine Einwilligung wird ohne Nachweis automatisch gesetzt. Bei Tierhaltern ohne Online-Anmeldung entscheidet die Praxis und bestätigt das sichtbar.

## Getestet (lokal)
- Anmeldung (E-Mail in anderer Schreibweise) → erstes Anmeldedatum.
- Einladung → Annahmedatum.
- Bestehende Einwilligung → unverändert.
- Widerruf → bleibt.
- Ohne Nachweis → in der Liste.
- Sammel-Bestätigung → Anlagedatum.
- Übernahme einer Anmeldung bei vorhandenem Tierhalter → Einwilligung mit Anmeldedatum.
- CI 10/10.

Live wurde nur geprüft, ob die Seiten antworten. Die Zahlen der Pilotpraxis sind von hier aus nicht einsehbar.
