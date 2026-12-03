<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\TreatmentTypeRepository;
use App\Services\AiService;
use App\Services\OwnerService;
use App\Services\PatientService;

/**
 * Diktat: Sprachaufnahme → korrigierter Text für die Patientenakte.
 * Die Aufnahme wird nur temporär verarbeitet und sofort wieder gelöscht.
 */
class DictationController extends Controller
{
    public const MAX_BYTES = 20 * 1024 * 1024; // ~ 20 Minuten Opus
    public const MIMES     = ['audio/webm', 'audio/ogg', 'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'audio/aac', 'audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'video/webm', 'video/mp4'];

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly AiService $aiService,
        private readonly PatientService $patientService,
        private readonly OwnerService $ownerService,
        private readonly TreatmentTypeRepository $treatmentTypeRepository,
        private readonly \App\Services\FeatureGateService $featureGate
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    /** POST /api/diktat (multipart: audio, patient_id?, polish=1) */
    public function transcribe(array $params = []): void
    {
        $token = (string)($_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!$this->session->validateCsrfToken($token)) {
            $this->json(['ok' => false, 'error' => 'Sitzung abgelaufen – bitte Seite neu laden.'], 403);
            return;
        }
        [$status, $payload] = $this->processUpload($_FILES['audio'] ?? null, (int)($_POST['patient_id'] ?? 0), ($_POST['polish'] ?? '1') !== '0');
        $this->json($payload, $status);
    }

    /**
     * Gemeinsame Verarbeitung für Web und App (POST /api/mobile/diktat).
     * @return array{0:int,1:array} HTTP-Status und Antwort
     */
    public function processUpload(mixed $f, int $patientId, bool $polish = true): array
    {
        /* Nur Ultra-Tarif (Feature ki_assistance, required_plan = ultra) */
        if (!$this->featureGate->isEnabled('ki_assistance')) {
            return [403, ['ok' => false, 'error' => 'Das Diktat ist im Ultra-Tarif enthalten.']];
        }
        if (!$this->aiService->isTranscriptionAvailable()) {
            return [503, ['ok' => false, 'error' => 'Spracherkennung ist nicht eingerichtet (KI-Schlüssel im SaaS-Admin fehlt).']];
        }
        if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
            return [400, ['ok' => false, 'error' => 'Keine Aufnahme empfangen.']];
        }
        if ((int)$f['size'] < 800) {
            return [400, ['ok' => false, 'error' => 'Die Aufnahme ist zu kurz.']];
        }
        if ((int)$f['size'] > self::MAX_BYTES) {
            return [413, ['ok' => false, 'error' => 'Die Aufnahme ist zu lang (max. ca. 20 Minuten).']];
        }
        $mime = self::normalizeMime((string)($f['type'] ?? ''), (string)$f['tmp_name']);
        if ($mime === null) {
            @unlink((string)$f['tmp_name']);
            return [415, ['ok' => false, 'error' => 'Audioformat wird nicht unterstützt.']];
        }

        $hints = $this->hintsForPatient($patientId);

        @set_time_limit(180);
        $raw = $this->aiService->transcribeAudio((string)$f['tmp_name'], $mime, $hints);
        @unlink((string)$f['tmp_name']);

        if ($raw === null) {
            return [502, ['ok' => false, 'error' => 'Die Spracherkennung ist gerade nicht erreichbar. Bitte noch einmal versuchen.']];
        }
        if (trim($raw) === '') {
            return [422, ['ok' => false, 'error' => 'Es wurde keine Sprache erkannt.']];
        }

        $text = $polish ? $this->aiService->polishTranscript($raw, $hints) : $raw;
        return [200, ['ok' => true, 'text' => $text, 'raw' => $raw, 'polished' => $polish && $text !== $raw]];
    }

    /** Erlaubt nur Audio; prüft zusätzlich die echte Dateisignatur. */
    public static function normalizeMime(string $clientMime, string $path): ?string
    {
        $base = strtolower(trim(explode(';', $clientMime)[0]));
        $real = '';
        if (is_file($path) && function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            $real = $fi ? strtolower((string)finfo_file($fi, $path)) : '';
        }
        foreach ([$real, $base] as $m) {
            if ($m !== '' && in_array($m, self::MIMES, true)) {
                return str_starts_with($m, 'video/') ? 'audio/' . substr($m, 6) : $m;
            }
        }
        // Manche Browser senden application/octet-stream – dann nur mit bekannter Audio-Signatur
        if (is_file($path)) {
            $head = (string)file_get_contents($path, false, null, 0, 12);
            if (str_starts_with($head, "\x1A\x45\xDF\xA3")) return 'audio/webm';
            if (str_starts_with($head, 'OggS'))            return 'audio/ogg';
            if (substr($head, 4, 4) === 'ftyp')            return 'audio/mp4';
            if (str_starts_with($head, 'RIFF'))            return 'audio/wav';
            if (str_starts_with($head, 'ID3') || (strlen($head) > 1 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0)) return 'audio/mpeg';
        }
        return null;
    }

    /** Namen und Behandlungsarten als Erkennungshilfe. */
    private function hintsForPatient(int $patientId): array
    {
        $hints = [];
        try {
            foreach ($this->treatmentTypeRepository->findActive() as $tt) {
                if (!empty($tt['name'])) $hints[] = (string)$tt['name'];
            }
        } catch (\Throwable) {}
        if ($patientId > 0) {
            try {
                $p = $this->patientService->findById($patientId);
                if ($p) {
                    foreach (['name', 'breed', 'vet_name'] as $k) {
                        if (!empty($p[$k])) $hints[] = (string)$p[$k];
                    }
                    if (!empty($p['owner_id'])) {
                        $o = $this->ownerService->findById((int)$p['owner_id']);
                        if ($o) $hints[] = trim(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? ''));
                    }
                }
            } catch (\Throwable) {}
        }
        return array_slice(array_values(array_unique(array_filter($hints))), 0, 40);
    }
}
