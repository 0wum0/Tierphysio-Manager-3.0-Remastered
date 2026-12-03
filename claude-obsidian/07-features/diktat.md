# Diktat (Sprache → korrigierter Text)

Stand: 2026-12-03 · Roadmap P1.

## Bedienung
Patienten-Modal → „Neuer Akteneintrag“ (und „Eintrag bearbeiten“): Knopf **🎙 Diktieren** neben „Inhalt“.
Klick → Aufnahme (roter, pulsierender Knopf mit Zeit) → Klick auf „⏹ Stopp“ → „Wird geschrieben…“ → Text wird an der Cursor-Position in den Editor eingefügt. Hinweis „bitte kurz gegenlesen“. Max. 15 Minuten pro Aufnahme.
Sprachbefehle: „Punkt“, „Komma“, „Doppelpunkt“, „Fragezeichen“, „neue Zeile“/„neuer Absatz“, „Spiegelstrich“.

## Qualität (zweistufig)
1. **Spracherkennung**: Groq `whisper-large-v3`, `language=de`, `temperature=0`, Prompt mit Fachbegriff-Wörterbuch (`AiService::DICTATION_GLOSSARY`) + Patientenname, Rasse, Tierarzt, Halter, Behandlungsarten der Praxis. Fallback: Gemini (Audio inline).
2. **Korrektur**: LLM (Groq, Temperatur 0.1) korrigiert Rechtschreibung, Zeichensetzung, Groß-/Kleinschreibung, falsch erkannte Fachbegriffe, setzt Sprachbefehle um, entfernt „äh“. Darf nichts hinzufügen/umformulieren. **Sicherheitsnetz**: Längenverhältnis < 0,6 oder > 1,5 → Rohtext wird verwendet. API liefert `text` und `raw`.

## Technik
- `public/assets/js/tp-dictation.js` – `TPDictation.attach(btn,{insert,getPatientId,statusEl})`, `insertIntoQuill()`. MediaRecorder (webm/opus, Safari mp4), Mono, Rauschunterdrückung. Wird vom Modal nachgeladen (Layout-unabhängig).
- `app/Controllers/DictationController.php` – `POST /api/diktat` (auth, CSRF), max. 20 MB, MIME + Datei-Signatur geprüft (nur Audio), Datei wird nach der Erkennung sofort gelöscht (nichts gespeichert).
- `app/Services/AiService.php` – `transcribeAudio()`, `polishTranscript()`, `isTranscriptionAvailable()`; `generateText()` hat jetzt optional `$temperature`.
- **Nur Ultra**: Feature `ki_assistance` (required_plan ultra) – Knöpfe nur bei `features.ki_assistance`, Endpunkt antwortet sonst 403. Schlüssel kommt aus `saas-platform/storage/config/ai.php` (SaaS-Admin → KI-Integration). Für Whisper ist ein **Groq**-Schlüssel nötig.
- Tests: `tests/ci/run_tests.php` „Diktat: …“.

## Datenschutz
Audio geht an Groq (USA) bzw. Google zur Verarbeitung (wie die übrigen KI-Funktionen). In AVV/Datenschutzerklärung erwähnen.

## TODO
- [ ] Diktat auch in Berichten (cvrQuill), Befund-Notizen, Hausaufgaben.
- [ ] Optionaler Schalter „Rohtext anzeigen“.
