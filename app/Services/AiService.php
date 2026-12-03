<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Zentraler, providerunabhängiger KI-Textgenerierungs-Service.
 *
 * Unterstützt Groq (schnelles, kostengünstiges Hosting offener Modelle wie
 * Llama 3.3, Gemma 2, GPT-OSS — OpenAI-kompatible Chat-Completions-API) und
 * Google Gemini. Zugangsdaten werden vom SaaS-Admin verwaltet (siehe
 * Saas\Controllers\AiSettingsController) und als Config-Datei verteilt —
 * exakt das gleiche Muster wie bei der Google-Calendar-Integration
 * (siehe plugins/google-calendar-sync/GoogleApiService.php).
 *
 * Design-Prinzip: Diese Klasse darf NIEMALS eine Exception nach außen werfen.
 * Jede Methode gibt bei Fehlern/fehlender Konfiguration `null` zurück, damit
 * aufrufender Code (Controller) die Praxissoftware niemals wegen eines
 * KI-Ausfalls (Netzwerk, falscher Key, Rate-Limit) blockiert oder crasht.
 */
class AiService
{
    private const GROQ_API_URL            = 'https://api.groq.com/openai/v1/chat/completions';
    private const GEMINI_API_URL_TEMPLATE = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s';

    /** Kuratierte, in der SaaS-Admin-Auswahl angebotene Groq-Modelle. */
    public const GROQ_MODELS = [
        'llama-3.3-70b-versatile' => [
            'label'         => 'Llama 3.3 70B Versatile',
            'recommended'   => true,
            'description'   => 'Beste Balance aus Qualität und Geschwindigkeit. Ideal für alle Aufgaben.',
        ],
        'llama-3.1-8b-instant' => [
            'label'         => 'Llama 3.1 8B Instant',
            'recommended'   => false,
            'description'   => 'Sehr schnell und günstig — für einfache, kurze Aufgaben.',
        ],
        'openai/gpt-oss-120b' => [
            'label'         => 'GPT-OSS 120B',
            'recommended'   => false,
            'description'   => 'Großes Open-Weight-Modell für komplexere Aufgaben.',
        ],
        'openai/gpt-oss-20b' => [
            'label'         => 'GPT-OSS 20B',
            'recommended'   => false,
            'description'   => 'Kleineres Open-Weight-Modell, schnell und günstig.',
        ],
        'gemma2-9b-it' => [
            'label'         => 'Gemma 2 9B',
            'recommended'   => false,
            'description'   => 'Kompaktes Google-Modell, gut für einfache strukturierte Texte.',
        ],
        'deepseek-r1-distill-llama-70b' => [
            'label'         => 'DeepSeek R1 Distill Llama 70B',
            'recommended'   => false,
            'description'   => 'Reasoning-Modell — gründlicher bei komplexen Zusammenhängen, etwas langsamer.',
        ],
    ];

    private const DEFAULT_GROQ_MODEL   = 'llama-3.3-70b-versatile';
    private const DEFAULT_GEMINI_MODEL = 'gemini-2.0-flash';

    private string $groqApiKey = '';
    private string $geminiApiKey = '';
    private string $defaultProvider = 'gemini';
    private string $groqModel = self::DEFAULT_GROQ_MODEL;
    private string $geminiModel = self::DEFAULT_GEMINI_MODEL;
    private bool $configLoaded = false;

    public function __construct()
    {
        $this->loadConfig();
    }

    /**
     * Liest die zentral vom SaaS-Admin verteilte Config-Datei.
     * Fehlt die Datei (z. B. weil noch keine Keys hinterlegt wurden) bleibt
     * der Service einfach "nicht konfiguriert" — kein Fehler, kein Absturz.
     */
    private function loadConfig(): void
    {
        try {
            $configPath = dirname(__DIR__, 2) . '/saas-platform/storage/config/ai.php';
            if (!file_exists($configPath)) {
                return;
            }
            $config = require $configPath;
            if (!is_array($config)) {
                return;
            }
            $this->groqApiKey      = (string)($config['groq_api_key'] ?? '');
            $this->geminiApiKey    = (string)($config['gemini_api_key'] ?? '');
            $this->defaultProvider = in_array($config['default_provider'] ?? '', ['groq', 'gemini'], true)
                ? $config['default_provider']
                : 'gemini';
            $this->groqModel   = trim((string)($config['groq_model'] ?? '')) !== ''
                ? (string)$config['groq_model'] : self::DEFAULT_GROQ_MODEL;
            $this->geminiModel = trim((string)($config['gemini_model'] ?? '')) !== ''
                ? (string)$config['gemini_model'] : self::DEFAULT_GEMINI_MODEL;
            $this->configLoaded = true;
        } catch (\Throwable $e) {
            error_log('[AiService loadConfig] ' . $e->getMessage());
        }
    }

    /** True, wenn mindestens ein Provider mit API-Key hinterlegt ist. */
    public function isConfigured(): bool
    {
        return $this->groqApiKey !== '' || $this->geminiApiKey !== '';
    }

    public function isProviderConfigured(string $provider): bool
    {
        return match ($provider) {
            'groq'   => $this->groqApiKey !== '',
            'gemini' => $this->geminiApiKey !== '',
            default  => false,
        };
    }

    public function getDefaultProvider(): string
    {
        return $this->defaultProvider;
    }

    /**
     * Generiert Text aus System- und User-Prompt.
     *
     * Nutzt den konfigurierten Standard-Provider; ist dieser nicht
     * eingerichtet, wird automatisch auf den jeweils anderen Provider
     * ausgewichen (sofern konfiguriert). Gibt `null` zurück, wenn kein
     * Provider verfügbar ist oder der Aufruf fehlschlägt — wirft nie.
     */
    public function generateText(string $systemPrompt, string $userPrompt, ?string $provider = null, float $temperature = 0.4): ?string
    {
        $provider = $provider ?? $this->defaultProvider;

        if (!$this->isProviderConfigured($provider)) {
            $fallback = $provider === 'groq' ? 'gemini' : 'groq';
            if (!$this->isProviderConfigured($fallback)) {
                return null;
            }
            $provider = $fallback;
        }

        try {
            $result = match ($provider) {
                'groq'   => $this->callGroq($systemPrompt, $userPrompt, $temperature),
                'gemini' => $this->callGemini($systemPrompt, $userPrompt, $temperature),
                default  => null,
            };
        } catch (\Throwable $e) {
            error_log('[AiService generateText] ' . $e->getMessage());
            return null;
        }

        return $result !== null ? trim($result) : null;
    }

    private function callGroq(string $systemPrompt, string $userPrompt, float $temperature = 0.4): ?string
    {
        $payload = [
            'model'       => $this->groqModel,
            'messages'    => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => $temperature,
        ];

        $ch = curl_init(self::GROQ_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $this->groqApiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT    => 30,
        ]);
        $raw    = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            error_log('[AiService callGroq] cURL: ' . $err);
            return null;
        }
        if ($status < 200 || $status >= 300) {
            error_log('[AiService callGroq] HTTP ' . $status . ': ' . substr((string)$raw, 0, 500));
            return null;
        }

        $data = json_decode((string)$raw, true);
        $text = $data['choices'][0]['message']['content'] ?? null;
        return is_string($text) ? $text : null;
    }

    private function callGemini(string $systemPrompt, string $userPrompt, float $temperature = 0.4): ?string
    {
        $url = sprintf(self::GEMINI_API_URL_TEMPLATE, $this->geminiModel, $this->geminiApiKey);

        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $systemPrompt]],
            ],
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $userPrompt]]],
            ],
            'generationConfig' => ['temperature' => $temperature],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 30,
        ]);
        $raw    = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            error_log('[AiService callGemini] cURL: ' . $err);
            return null;
        }
        if ($status < 200 || $status >= 300) {
            error_log('[AiService callGemini] HTTP ' . $status . ': ' . substr((string)$raw, 0, 500));
            return null;
        }

        $data = json_decode((string)$raw, true);
        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
        return is_string($text) ? $text : null;
    }

    /* ══════════════════════════════════════════════════════════════════
     *  DIKTAT: Sprache → Text
     *  Stufe 1: Spracherkennung (Groq Whisper large-v3, Fallback Gemini)
     *  Stufe 2: Korrektur (Rechtschreibung, Zeichensetzung, Fachbegriffe)
     * ══════════════════════════════════════════════════════════════════ */

    private const GROQ_TRANSCRIBE_URL = 'https://api.groq.com/openai/v1/audio/transcriptions';
    public const  TRANSCRIBE_MODEL    = 'whisper-large-v3';

    /** Fachbegriffe Tierphysiotherapie/-heilkunde – helfen der Erkennung und der Korrektur. */
    public const DICTATION_GLOSSARY = [
        'Tierphysiotherapie', 'Befund', 'Anamnese', 'Palpation', 'Druckdolenz', 'Lahmheit', 'Lahmheitsgrad',
        'Vorhand', 'Hinterhand', 'vorne links', 'hinten rechts', 'HWS', 'BWS', 'LWS', 'ISG', 'Iliosakralgelenk',
        'Hüftdysplasie', 'HD', 'Ellbogendysplasie', 'ED', 'Patellaluxation', 'Kreuzbandriss', 'TPLO', 'FHO',
        'Spondylose', 'Spondylarthrose', 'Arthrose', 'Cauda equina', 'Bandscheibenvorfall', 'Diskopathie',
        'Myogelose', 'Triggerpunkt', 'Faszien', 'Muskelatrophie', 'Muskeltonus', 'Hypertonus', 'Kontraktur',
        'M. iliopsoas', 'M. longissimus', 'M. biceps femoris', 'M. trapezius', 'M. brachiocephalicus',
        'Bindegewebsmassage', 'BGM', 'Akupunktur', 'Laserakupunktur', 'Lasertherapie', 'Elektrotherapie',
        'TENS', 'Unterwasserlaufband', 'UWL', 'Manuelle Therapie', 'Lymphdrainage', 'Dorn-Therapie',
        'Kinesiotape', 'Cavaletti', 'Propriozeption', 'Koordination', 'passives Bewegen', 'Dehnung',
        'Wärmetherapie', 'Kältetherapie', 'Magnetfeldtherapie', 'Stoßwelle', 'Blutbild', 'Röntgen', 'CT', 'MRT',
        'Tierarzt', 'Tierärztin', 'Galgo Español', 'Chihuahua', 'Labrador', 'Schäferhund',
    ];

    public function isTranscriptionAvailable(): bool
    {
        return $this->groqApiKey !== '' || $this->geminiApiKey !== '';
    }

    /**
     * Schreibt eine Audiodatei wörtlich ab. $hints = zusätzliche Wörter
     * (Patientenname, Halter, Behandlungsarten). Gibt null bei Fehler zurück.
     */
    public function transcribeAudio(string $filePath, string $mime, array $hints = []): ?string
    {
        if (!is_file($filePath)) {
            return null;
        }
        $terms  = array_values(array_unique(array_filter(array_map('trim', array_merge($hints, self::DICTATION_GLOSSARY)))));
        // Whisper-Prompt: kurzer, korrekt geschriebener deutscher Kontext (max. ~224 Tokens)
        $prompt = 'Diktat einer Tierphysiotherapeutin für die Patientenakte. Fachbegriffe: ' . implode(', ', $terms) . '.';
        $prompt = mb_substr($prompt, 0, 850);

        try {
            if ($this->groqApiKey !== '') {
                $text = $this->transcribeGroq($filePath, $mime, $prompt);
                if ($text !== null) {
                    return $text;
                }
            }
            if ($this->geminiApiKey !== '') {
                return $this->transcribeGemini($filePath, $mime, $terms);
            }
        } catch (\Throwable $e) {
            error_log('[AiService transcribeAudio] ' . $e->getMessage());
        }
        return null;
    }

    private function transcribeGroq(string $filePath, string $mime, string $prompt): ?string
    {
        $ext = match (true) {
            str_contains($mime, 'webm') => 'webm',
            str_contains($mime, 'ogg')  => 'ogg',
            str_contains($mime, 'mp4'), str_contains($mime, 'm4a'), str_contains($mime, 'aac') => 'm4a',
            str_contains($mime, 'mpeg'), str_contains($mime, 'mp3') => 'mp3',
            str_contains($mime, 'wav')  => 'wav',
            default => 'webm',
        };
        $ch = curl_init(self::GROQ_TRANSCRIBE_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $this->groqApiKey],
            CURLOPT_POSTFIELDS     => [
                'file'            => new \CURLFile($filePath, $mime, 'diktat.' . $ext),
                'model'           => self::TRANSCRIBE_MODEL,
                'language'        => 'de',
                'response_format' => 'json',
                'temperature'     => '0',
                'prompt'          => $prompt,
            ],
            CURLOPT_TIMEOUT        => 120,
        ]);
        $raw    = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            error_log('[AiService transcribeGroq] cURL: ' . $err);
            return null;
        }
        if ($status < 200 || $status >= 300) {
            error_log('[AiService transcribeGroq] HTTP ' . $status . ': ' . substr((string)$raw, 0, 500));
            return null;
        }
        $data = json_decode((string)$raw, true);
        $text = $data['text'] ?? null;
        return is_string($text) ? trim($text) : null;
    }

    private function transcribeGemini(string $filePath, string $mime, array $terms): ?string
    {
        $bytes = file_get_contents($filePath);
        if ($bytes === false || strlen($bytes) > 18 * 1024 * 1024) {
            return null;
        }
        $url = sprintf(self::GEMINI_API_URL_TEMPLATE, $this->geminiModel, $this->geminiApiKey);
        $payload = [
            'contents' => [[
                'role'  => 'user',
                'parts' => [
                    ['text' => 'Schreibe diese deutsche Sprachaufnahme wortwörtlich ab. Gib NUR den gesprochenen Text aus, ohne Kommentar. '
                             . 'Mögliche Fachbegriffe: ' . implode(', ', array_slice($terms, 0, 120)) . '.'],
                    ['inline_data' => ['mime_type' => preg_replace('/;.*$/', '', $mime) ?: 'audio/webm', 'data' => base64_encode($bytes)]],
                ],
            ]],
            'generationConfig' => ['temperature' => 0],
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_TIMEOUT        => 120,
        ]);
        $raw    = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            error_log('[AiService transcribeGemini] HTTP ' . $status . ': ' . substr((string)$raw, 0, 500));
            return null;
        }
        $data = json_decode((string)$raw, true);
        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
        return is_string($text) ? trim($text) : null;
    }

    /**
     * Stufe 2: korrigiert die Rohtranskription (Rechtschreibung, Grammatik,
     * Zeichensetzung, falsch erkannte Fachbegriffe, gesprochene Befehle wie
     * „Punkt“, „Komma“, „neuer Absatz“). Erfindet nichts. Fällt bei Problemen
     * auf den Rohtext zurück.
     */
    public function polishTranscript(string $raw, array $hints = []): string
    {
        $raw = trim($raw);
        if ($raw === '' || !$this->isConfigured()) {
            return $raw;
        }
        $terms = array_values(array_unique(array_filter(array_map('trim', array_merge($hints, self::DICTATION_GLOSSARY)))));
        $system = 'Du bist Korrektor für diktierte Einträge in der Patientenakte einer Tierphysiotherapie-Praxis. '
            . 'Du bekommst eine automatische Spracherkennung. Aufgabe: '
            . '1) Rechtschreibung, Grammatik, Groß-/Kleinschreibung und Zeichensetzung korrigieren (neue deutsche Rechtschreibung). '
            . '2) Falsch erkannte Wörter durch den gemeinten Fachbegriff ersetzen, wenn es eindeutig ist (Liste unten). '
            . '3) Gesprochene Befehle umsetzen: „Punkt“ → ., „Komma“ → ,, „Doppelpunkt“ → :, „Fragezeichen“ → ?, „neue Zeile“/„neuer Absatz“ → Zeilenumbruch, „Spiegelstrich“ → Aufzählung mit „- “. '
            . '4) Füllwörter wie „äh“, „ähm“ und Wortwiederholungen durch Versprecher entfernen. '
            . 'Strikt verboten: Inhalte hinzufügen, weglassen, umformulieren, zusammenfassen, Diagnosen ergänzen oder Zahlen/Seiten/Körperstellen ändern. '
            . 'Behalte die Wortwahl und Reihenfolge der Sprecherin bei. '
            . 'Gib AUSSCHLIESSLICH den korrigierten Text aus – keine Anführungszeichen, keine Erklärung. '
            . 'Fachbegriffe und Namen: ' . implode(', ', $terms) . '.';
        $out = $this->generateText($system, $raw, 'groq', 0.1);
        if ($out === null) {
            return $raw;
        }
        $out = trim($out, " \t\n\r\0\x0B\"„“");
        // Sicherheitsnetz: weicht die Länge stark ab, hat das Modell vermutlich umformuliert
        $ratio = mb_strlen($out) / max(1, mb_strlen($raw));
        if ($out === '' || $ratio < 0.6 || $ratio > 1.5) {
            return $raw;
        }
        return $out;
    }
}
