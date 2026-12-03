<?php

declare(strict_types=1);

namespace Plugins\TherapyCarePro;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\Database;
use App\Repositories\SettingsRepository;
use App\Services\MailService;
use App\Services\AiService;

class TherapyCareController extends Controller
{
    private TherapyCareRepository $repo;
    private SettingsRepository $settingsRepo;
    private AiService $aiService;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        Database $db,
        SettingsRepository $settingsRepo,
        AiService $aiService
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->repo         = new TherapyCareRepository($db);
        $this->settingsRepo = $settingsRepo;
        $this->aiService    = $aiService;
    }

    /**
     * Schutz für Hundeschul-/Hundetrainer-Tenants.
     *
     * TherapyCare Pro ist ein Tierphysio-Therapie-Modul
     * (Naturheilkunde-Typen, Therapieberichte, Schmerz-Feedback, ...).
     * Inhalt und Terminologie sind nicht auf eine Hundeschule übertragbar.
     * Trainer-Tenants verwenden stattdessen das eigene
     * `dogschool_training_plans`-Modul unter /trainingsplaene.
     *
     * Aufruf am Anfang von Admin-/Settings-Handlern, die per Direkt-URL
     * erreichbar wären (Sidebar ist bereits via `practice_only` versteckt).
     * Patient-bezogene Handler (Fortschritt, Timeline) bleiben erreichbar,
     * weil sie vom Patient-Modal aufgerufen werden und dort über
     * is_trainer im Template gegated sind.
     */
    protected function denyIfTrainer(): void
    {
        if (($this->settingsRepo->get('practice_type', 'therapeut')) === 'trainer') {
            $this->flash('info', 'TherapyCare Pro ist im Hundetrainer-Modus nicht verfügbar. Nutzen Sie stattdessen die Trainingspläne.');
            $this->redirect('/trainingsplaene');
            // $this->redirect() ruft exit — Safety-Return:
            return;
        }
    }

    /* ══════════════════════════════════════════════════════════
       DASHBOARD WIDGET DATA
    ══════════════════════════════════════════════════════════ */

    /* ══════════════════════════════════════════════════════════
       MODULE 1 — PROGRESS TRACKING (Practice-side)
    ══════════════════════════════════════════════════════════ */

    public function progressIndex(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $dateFrom = $this->get('date_from', date('Y-m-d', strtotime('-90 days')));
        $dateTo   = $this->get('date_to',   date('Y-m-d'));

        $categories = $this->repo->getActiveProgressCategories();
        $entries    = $this->repo->getProgressEntriesForPatient($patientId, $dateFrom, $dateTo);
        $latest     = $this->repo->getLatestProgressForPatient($patientId);

        $chartData = $this->buildChartData($categories, $entries);

        /* Medien-Galerie: alle Anhänge des Patienten + pro-Eintrag-Map.
         * Das Template zeigt eine kompakte Vorschau ganz oben + erlaubt
         * Upload zu jedem einzelnen Eintrag. */
        $allMedia = $this->repo->getMediaForPatient($patientId, 60);
        $mediaByEntry = [];
        foreach ($allMedia as $m) {
            $eid = (int)$m['progress_entry_id'];
            $mediaByEntry[$eid][] = $m;
        }

        $this->render('@therapy-care-pro/progress_index.twig', [
            'page_title'    => 'Therapiefortschritt — ' . $patient['name'],
            'patient'       => $patient,
            'categories'    => $categories,
            'entries'       => $entries,
            'latest'        => $latest,
            'chart_data'    => $chartData,
            'date_from'     => $dateFrom,
            'date_to'       => $dateTo,
            'csrf_token'    => $this->session->generateCsrfToken(),
            'success'       => $this->session->getFlash('success'),
            'error'         => $this->session->getFlash('error'),
            /* Neu: Medien für Story/Galerie. media_url_base nutzt die
             * authentifizierte Praxis-Serve-Route. */
            'media_all'      => $allMedia,
            'media_by_entry' => $mediaByEntry,
            'media_url_base' => '/patienten/' . $patientId . '/fortschritt/media',
            'story_url'      => '/patienten/' . $patientId . '/fortschritt/story',
        ]);
    }

    public function progressStore(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];

        $entries = $_POST['entries'] ?? [];
        $date    = $this->post('entry_date', date('Y-m-d'));
        $userId  = (int)($this->session->get('user_id') ?? 0);

        $saved = 0;
        foreach ($entries as $categoryId => $score) {
            if ($score === '' || $score === null) continue;
            $this->repo->createProgressEntry([
                'patient_id'     => $patientId,
                'category_id'    => (int)$categoryId,
                'appointment_id' => $this->post('appointment_id') ?: null,
                'score'          => (int)$score,
                'notes'          => $this->post('notes_' . $categoryId, ''),
                'recorded_by'    => $userId,
                'entry_date'     => $date,
            ]);
            $saved++;
        }

        if ($saved > 0) {
            // patient_timeline.type is core enum (note/treatment/photo/document/other/payment)
            // → store as non-breaking core type and tag semantic event via tcp_timeline_meta.
            $this->addTimelineEntry($patientId, $userId, 'treatment',
                'Fortschritt dokumentiert (' . $saved . ' Kategorien)', '', 'progress');
        }

        if ($this->isAjax()) {
            $this->json(['ok' => true, 'saved' => $saved]);
            return;
        }

        $this->session->flash('success', $saved . ' Fortschrittswerte gespeichert.');
        $this->redirect("/patienten/{$patientId}/fortschritt");
    }

    public function progressDeleteEntry(array $params = []): void
    {
        $this->validateCsrf();
        $this->repo->deleteProgressEntry((int)$params['entry_id']);
        $this->session->flash('success', 'Eintrag gelöscht.');
        $this->redirect("/patienten/{$params['id']}/fortschritt");
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 1.b — PROGRESS MEDIA (Vorher/Nachher Upload)
    ══════════════════════════════════════════════════════════ */

    /** Erlaubte MIME-Prefixe + maximale Größe für Progress-Uploads. */
    private const MEDIA_ALLOWED_PREFIXES = ['image/', 'video/', 'audio/'];
    private const MEDIA_MAX_BYTES        = 25 * 1024 * 1024; /* 25 MB */

    /**
     * POST /patienten/{id}/fortschritt/{entry_id}/media
     *
     * Lädt 1..n Dateien zu einem Fortschrittseintrag hoch. Validiert
     * Mime-Typ + Größe, speichert unter tenant-scoped storage und legt
     * je File einen Datensatz in tcp_progress_media an.
     */
    public function progressMediaUpload(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $entryId   = (int)$params['entry_id'];
        $userId    = (int)($this->session->get('user_id') ?? 0);

        /* Patienten-Zugehörigkeit prüfen — verhindert dass Eintrag-IDs
         * aus fremden Tenants per direkter URL angesteuert werden (DI
         * setzt zwar bereits den Prefix, aber wir validieren defensiv). */
        $patient = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) {
            $this->abort(404);
            return;
        }

        $files = $_FILES['media'] ?? null;
        if (!$files || empty($files['name'])) {
            $this->session->flash('error', 'Keine Datei ausgewählt.');
            $this->redirect("/patienten/{$patientId}/fortschritt");
            return;
        }

        $phaseLabel = $this->sanitize($this->post('phase_label', 'verlauf'));
        if (!in_array($phaseLabel, ['vorher', 'nachher', 'verlauf'], true)) {
            $phaseLabel = 'verlauf';
        }
        $caption = trim((string)$this->post('caption', ''));

        /* PHP delivers either single-file (string fields) or multi-file (array).
         * Normalisieren auf array-Form für einheitliche Iteration. */
        $names = (array)$files['name'];
        $isMulti = is_array($files['name']);

        $db        = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
        $targetDir = $db->storagePath('progress_media/' . $entryId);
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
        }

        $saved = 0;
        $errors = [];

        for ($i = 0; $i < count($names); $i++) {
            $name = $isMulti ? $files['name'][$i]     : $files['name'];
            $tmp  = $isMulti ? $files['tmp_name'][$i] : $files['tmp_name'];
            $err  = $isMulti ? $files['error'][$i]    : $files['error'];
            $size = (int)($isMulti ? $files['size'][$i] : $files['size']);

            if ($err !== UPLOAD_ERR_OK) {
                $errors[] = "{$name}: Upload-Fehler ({$err})";
                continue;
            }
            if ($size <= 0 || $size > self::MEDIA_MAX_BYTES) {
                $errors[] = "{$name}: Datei zu groß (max " . (self::MEDIA_MAX_BYTES / 1048576) . " MB)";
                continue;
            }

            /* Mime per finfo (clientseitiger mime ist unzuverlässig) */
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime  = (string)$finfo->file($tmp);
            $allowed = false;
            foreach (self::MEDIA_ALLOWED_PREFIXES as $p) {
                if (str_starts_with($mime, $p)) { $allowed = true; break; }
            }
            if (!$allowed) {
                $errors[] = "{$name}: Dateityp {$mime} nicht erlaubt";
                continue;
            }

            /* Sicherer Dateiname: nur Endung übernehmen, Rest = uniqid. */
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
            $safeName = uniqid('m', true) . '.' . $ext;
            $absPath  = $targetDir . DIRECTORY_SEPARATOR . $safeName;

            if (!@move_uploaded_file($tmp, $absPath)) {
                $errors[] = "{$name}: Speichern fehlgeschlagen";
                continue;
            }
            @chmod($absPath, 0644);

            $mediaType = match (true) {
                str_starts_with($mime, 'video/') => 'video',
                str_starts_with($mime, 'audio/') => 'audio',
                str_starts_with($mime, 'image/') => 'image',
                default                          => 'other',
            };

            $this->repo->createProgressMedia([
                'progress_entry_id' => $entryId,
                'patient_id'        => $patientId,
                'file_path'         => 'progress_media/' . $entryId . '/' . $safeName,
                'mime_type'         => $mime,
                'file_size'         => $size,
                'original_name'     => $name,
                'media_type'        => $mediaType,
                'phase_label'       => $phaseLabel,
                'caption'           => $caption,
                'sort_order'        => $saved,
                'uploaded_by'       => $userId ?: null,
                'uploaded_via'      => 'practice',
            ]);
            $saved++;
        }

        if ($saved > 0) {
            $this->session->flash('success', $saved . ' Datei' . ($saved === 1 ? '' : 'en') . ' hochgeladen.');
        }
        if ($errors) {
            $this->session->flash('error', implode(' · ', array_slice($errors, 0, 3)));
        }

        $this->redirect("/patienten/{$patientId}/fortschritt");
    }

    /** POST /patienten/{id}/fortschritt/media/{media_id}/loeschen */
    public function progressMediaDelete(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $mediaId   = (int)$params['media_id'];

        $media = $this->repo->findProgressMedia($mediaId);
        if (!$media || (int)$media['patient_id'] !== $patientId) {
            $this->session->flash('error', 'Datei nicht gefunden.');
            $this->redirect("/patienten/{$patientId}/fortschritt");
            return;
        }

        /* Datei vom Disk entfernen — DB-Eintrag entfernt fk-CASCADE-frei
         * weil progress_media keine Kindelemente hat. */
        $db   = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
        $path = $db->storagePath($media['file_path']);
        if (is_file($path)) {
            @unlink($path);
        }
        $this->repo->deleteProgressMedia($mediaId);

        $this->session->flash('success', 'Datei gelöscht.');
        $this->redirect("/patienten/{$patientId}/fortschritt");
    }

    /**
     * GET /patienten/{id}/fortschritt/media/{media_id}
     *
     * Liefert die Datei mit Original-MIME-Type aus. Authentifiziert über
     * den 'auth'-Middleware der Route — verhindert direkte Storage-Pfad-
     * Zugriffe. Patient-Match wird zusätzlich geprüft.
     */
    public function progressMediaServe(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $mediaId   = (int)$params['media_id'];

        $media = $this->repo->findProgressMedia($mediaId);
        if (!$media || (int)$media['patient_id'] !== $patientId) {
            $this->abort(404);
            return;
        }

        $db   = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
        $path = $db->storagePath($media['file_path']);
        if (!is_file($path)) {
            $this->abort(404);
            return;
        }

        header('Content-Type: ' . $media['mime_type']);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        header('Content-Disposition: inline; filename="' .
            preg_replace('/[^a-zA-Z0-9._-]/', '_', $media['original_name'] ?: 'media') . '"');
        readfile($path);
        exit;
    }

    /**
     * GET /patienten/{id}/fortschritt/story
     *
     * Therapie-Story: chronologische Bildstrecke + Vorher/Nachher-Vergleich
     * pro Kategorie. Reine Darstellungs-View — Daten kommen aus
     * tcp_progress_media + tcp_progress_entries.
     */
    public function progressStory(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) {
            $this->abort(404);
            return;
        }

        $media         = $this->repo->getMediaForPatient($patientId);
        $beforeAfter   = $this->repo->getBeforeAfterPairs($patientId);
        $latestEntries = $this->repo->getLatestProgressForPatient($patientId);

        /* Tenant-Typ ans Template — Trainer sehen "Verlaufsdokumentation"
         * statt "Therapie-Story", aber gleiche Daten. */
        $isTrainer = ($this->settingsRepo->get('practice_type', 'therapeut') === 'trainer');

        $this->render('@therapy-care-pro/progress_story.twig', [
            'page_title'   => ($isTrainer ? 'Trainings-Verlauf — ' : 'Therapie-Story — ') . $patient['name'],
            'patient'      => $patient,
            'media'        => $media,
            'before_after' => $beforeAfter,
            'latest'       => $latestEntries,
            'is_trainer'   => $isTrainer,
            /* Praxis-Story wird im Admin-Bereich gerendert — Routen für
             * Datei-Auslieferung sind die /patienten/{id}/fortschritt/media-
             * Endpoints (auth-pflichtig). */
            'media_url_base' => '/patienten/' . $patientId . '/fortschritt/media',
            'csrf_token'     => $this->session->generateCsrfToken(),
        ]);
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 2 — EXERCISE FEEDBACK (Practice-side view)
    ══════════════════════════════════════════════════════════ */

    public function feedbackIndex(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $days     = (int)$this->get('days', 30);
        $feedback = $this->repo->getFeedbackForPatient($patientId, $days);
        $summary  = $this->repo->getFeedbackSummaryForPatient($patientId);
        $homework = $this->repo->getHomeworkForPatient($patientId);

        $this->render('@therapy-care-pro/feedback_index.twig', [
            'page_title' => 'Übungs-Feedback — ' . $patient['name'],
            'patient'    => $patient,
            'feedback'   => $feedback,
            'summary'    => $summary,
            'homework'   => $homework,
            'days'       => $days,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
        ]);
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 3 — REMINDERS (Admin/settings management)
    ══════════════════════════════════════════════════════════ */

    public function remindersAdmin(array $params = []): void
    {
        $this->denyIfTrainer();
        $this->requireAdmin();
        $templates = $this->repo->getAllReminderTemplates();
        $logs      = $this->repo->getReminderLogs(50);

        $this->render('@therapy-care-pro/admin_reminders.twig', [
            'page_title' => 'TherapyCare Pro — Erinnerungen',
            'templates'  => $templates,
            'logs'       => $logs,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]);
    }

    public function reminderTemplateStore(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $data = [
            'type'          => $this->post('type', 'appointment'),
            'name'          => $this->sanitize($this->post('name', '')),
            'subject'       => $this->sanitize($this->post('subject', '')),
            'body'          => $this->post('body', ''),
            'trigger_hours' => (int)$this->post('trigger_hours', 24),
            'is_active'     => (int)(bool)$this->post('is_active'),
        ];

        if (empty($data['name']) || empty($data['subject'])) {
            $this->session->flash('error', 'Name und Betreff sind Pflichtfelder.');
            $this->redirect('/tcp/admin/erinnerungen');
            return;
        }

        $this->repo->createReminderTemplate($data);
        $this->session->flash('success', 'Erinnerungsvorlage erstellt.');
        $this->redirect('/tcp/admin/erinnerungen');
    }

    public function reminderTemplateUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $data = [
            'type'          => $this->post('type', 'appointment'),
            'name'          => $this->sanitize($this->post('name', '')),
            'subject'       => $this->sanitize($this->post('subject', '')),
            'body'          => $this->post('body', ''),
            'trigger_hours' => (int)$this->post('trigger_hours', 24),
            'is_active'     => (int)(bool)$this->post('is_active'),
        ];

        $this->repo->updateReminderTemplate((int)$params['id'], $data);
        $this->session->flash('success', 'Vorlage aktualisiert.');
        $this->redirect('/tcp/admin/erinnerungen');
    }

    public function reminderTemplateDelete(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();
        $this->repo->deleteReminderTemplate((int)$params['id']);
        $this->session->flash('success', 'Vorlage gelöscht.');
        $this->redirect('/tcp/admin/erinnerungen');
    }

    public function reminderQueue(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $queued   = $this->repo->getQueuedRemindersForPatient($patientId);
        $templates = $this->repo->getActiveReminderTemplates();

        $this->render('@therapy-care-pro/reminder_queue.twig', [
            'page_title' => 'Erinnerungen — ' . $patient['name'],
            'patient'    => $patient,
            'queued'     => $queued,
            'templates'  => $templates,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
        ]);
    }

    public function reminderQueueStore(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $templateId = (int)$this->post('template_id', 0);
        $sendAt     = $this->post('send_at', date('Y-m-d H:i:s'));

        $subject = $this->sanitize($this->post('subject', ''));
        $body    = $this->post('body', '');

        if ($templateId) {
            $tpl = $this->repo->findReminderTemplateById($templateId);
            if ($tpl) {
                $subject = $this->applyPlaceholders($tpl['subject'], $patient);
                $body    = $this->applyPlaceholders($tpl['body'],    $patient);
            }
        }

        $this->repo->createReminderQueueEntry([
            'template_id'    => $templateId ?: null,
            'type'           => $this->post('type', 'custom'),
            'patient_id'     => $patientId,
            'owner_id'       => (int)$patient['owner_id'],
            'appointment_id' => null,
            'subject'        => $subject,
            'body'           => $body,
            'send_at'        => $sendAt,
        ]);

        $this->session->flash('success', 'Erinnerung eingeplant.');
        $this->redirect("/patienten/{$patientId}/erinnerungen");
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 4 — THERAPY REPORTS
    ══════════════════════════════════════════════════════════ */

    public function reportIndex(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $reports    = $this->repo->getTherapyReportsForPatient($patientId);
        $categories = $this->repo->getActiveProgressCategories();

        $this->render('@therapy-care-pro/report_index.twig', [
            'page_title' => 'Therapieberichte — ' . $patient['name'],
            'patient'    => $patient,
            'reports'    => $reports,
            'categories' => $categories,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]);
    }

    public function reportCreate(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $categories = $this->repo->getActiveProgressCategories();
        $homework   = $this->repo->getHomeworkForPatient($patientId);
        $natural    = $this->repo->getNaturalEntriesForPatient($patientId);

        $this->render('@therapy-care-pro/report_create.twig', [
            'page_title' => 'Therapiebericht erstellen — ' . $patient['name'],
            'patient'    => $patient,
            'categories' => $categories,
            'homework'   => $homework,
            'natural'    => $natural,
            'csrf_token' => $this->session->generateCsrfToken(),
        ]);
    }

    public function reportStore(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $userId = (int)($this->session->get('user_id') ?? 0);

        $data = [
            'patient_id'              => $patientId,
            'created_by'              => $userId,
            'title'                   => $this->sanitize($this->post('title', 'Therapiebericht')),
            'diagnosis'               => $this->post('diagnosis', ''),
            'therapies_used'          => $this->post('therapies_used', ''),
            'recommendations'         => $this->post('recommendations', ''),
            'followup_recommendation' => $this->post('followup_recommendation', ''),
            'include_progress'        => (int)(bool)$this->post('include_progress'),
            'include_homework'        => (int)(bool)$this->post('include_homework'),
            'include_natural'         => (int)(bool)$this->post('include_natural'),
            'include_timeline'        => (int)(bool)$this->post('include_timeline'),
        ];

        $reportId = $this->repo->createTherapyReport($data);

        $report = $this->repo->findTherapyReportById($reportId);
        $service = new TherapyCareReportService($this->settingsRepo);

        $timeline    = $this->repo->getEnrichedTimeline($patientId);
        $latest      = $data['include_progress'] ? $this->repo->getLatestProgressForPatient($patientId) : [];
        $homework    = $data['include_homework']  ? $this->repo->getHomeworkForPatient($patientId) : [];
        $natural     = $data['include_natural']   ? $this->repo->getNaturalEntriesForPatient($patientId) : [];

        $ownerRow = null;
        try {
            $ownerDb  = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $ownerRow = $ownerDb->fetch('SELECT * FROM `' . $ownerDb->prefix('owners') . '` WHERE id=? LIMIT 1', [(int)$patient['owner_id']]);
            $ownerRow = $ownerRow ?: null;
        } catch (\Throwable) {}

        $pdf = $service->generate($report, $patient, $ownerRow, $latest, $homework, $natural,
            $data['include_timeline'] ? $timeline : []);

        $filename = 'therapiebericht-' . $patientId . '-' . date('Ymd-His') . '.pdf';
        $storageDir = tenant_storage_path('patients/' . $patientId);
        if (!is_dir($storageDir)) { @mkdir($storageDir, 0755, true); }
        file_put_contents($storageDir . '/' . $filename, $pdf);

        $this->repo->updateTherapyReportFilename($reportId, $filename);

        $this->addTimelineEntry($patientId, $userId, 'document',
            'Therapiebericht erstellt: ' . $data['title'], '', 'therapy_report', $reportId);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    public function reportDownload(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $reportId  = (int)$params['report_id'];
        $report    = $this->repo->findTherapyReportById($reportId);

        if (!$report || $report['patient_id'] !== $patientId) { $this->abort(404); }
        if (!$report['filename']) { $this->abort(404); }

        $file = tenant_storage_path('patients/' . $patientId . '/' . $report['filename']);
        if (!file_exists($file)) {
            $this->session->flash('error', 'Datei nicht gefunden. Bitte erneut generieren.');
            $this->redirect("/patienten/{$patientId}/berichte");
            return;
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $report['filename'] . '"');
        header('Content-Length: ' . filesize($file));
        readfile($file);
        exit;
    }

    public function reportSend(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $reportId  = (int)$params['report_id'];
        $report    = $this->repo->findTherapyReportById($reportId);
        $patient   = $this->repo->getPatientWithOwner($patientId);

        if (!$report || !$patient) { $this->abort(404); }

        $emailTo = $this->sanitize($this->post('email_to', $patient['owner_email'] ?? ''));
        if (!$emailTo) {
            $this->session->flash('error', 'Keine E-Mail-Adresse angegeben.');
            $this->redirect("/patienten/{$patientId}/berichte");
            return;
        }

        $file = tenant_storage_path('patients/' . $patientId . '/' . ($report['filename'] ?? ''));
        if (!file_exists($file)) {
            $this->session->flash('error', 'PDF nicht gefunden.');
            $this->redirect("/patienten/{$patientId}/berichte");
            return;
        }

        $pdfContent = file_get_contents($file);
        $settings   = $this->settingsRepo->all();
        $mailer     = \App\Core\Application::getInstance()->getContainer()->get(\App\Services\MailService::class);

        $ok = $mailer->sendRaw(
            $emailTo,
            $emailTo,
            'Therapiebericht: ' . $patient['name'],
            $this->settingsRepo->get('company_name', '') . "\n\nAnbei finden Sie den Therapiebericht für " . $patient['name'] . ".",
            [['content' => $pdfContent, 'name' => $report['filename'], 'mime' => 'application/pdf']]
        );

        if ($ok) {
            $this->repo->markTherapyReportSent($reportId, $emailTo);
            $this->session->flash('success', 'Bericht an ' . $emailTo . ' gesendet.');
        } else {
            $this->session->flash('error', 'Fehler beim Senden. ' . $mailer->getLastError());
        }

        $this->redirect("/patienten/{$patientId}/berichte");
    }

    public function reportDelete(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $reportId  = (int)$params['report_id'];
        $report    = $this->repo->findTherapyReportById($reportId);

        if ($report && $report['patient_id'] === $patientId) {
            if ($report['filename']) {
                $file = tenant_storage_path('patients/' . $patientId . '/' . $report['filename']);
                if (file_exists($file)) { @unlink($file); }
            }
            $this->repo->deleteTherapyReport($reportId);
            $this->session->flash('success', 'Bericht gelöscht.');
        }
        $this->redirect("/patienten/{$patientId}/berichte");
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 5 — EXERCISE LIBRARY
    ══════════════════════════════════════════════════════════ */

    public function exerciseLibraryIndex(array $params = []): void
    {
        $this->denyIfTrainer();
        $category   = $this->get('category', '');
        $search     = $this->get('search', '');
        $exercises  = $this->repo->getExerciseLibrary($category ?: null, $search ?: null);
        $categories = $this->repo->getExerciseCategories();

        $this->render('@therapy-care-pro/exercise_library.twig', [
            'page_title' => 'TherapyCare Pro — Übungsbibliothek',
            'exercises'  => $exercises,
            'categories' => $categories,
            'category'   => $category,
            'search'     => $search,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]);
    }

    public function exerciseLibraryCreate(array $params = []): void
    {
        $this->render('@therapy-care-pro/exercise_library_form.twig', [
            'page_title' => 'Neue Übung erstellen',
            'exercise'   => null,
            'csrf_token' => $this->session->generateCsrfToken(),
        ]);
    }

    public function exerciseLibraryStore(array $params = []): void
    {
        $this->validateCsrf();
        $userId = (int)($this->session->get('user_id') ?? 0);

        $data = [
            'title'           => $this->sanitize($this->post('title', '')),
            'category'        => $this->sanitize($this->post('category', 'sonstiges')),
            'description'     => $this->post('description', ''),
            'instructions'    => $this->post('instructions', ''),
            'contraindications' => $this->post('contraindications', ''),
            'frequency'       => $this->sanitize($this->post('frequency', '')),
            'duration'        => $this->sanitize($this->post('duration', '')),
            'species_tags'    => $this->sanitize($this->post('species_tags', '')),
            'therapy_tags'    => $this->sanitize($this->post('therapy_tags', '')),
            'is_active'       => 1,
            'created_by'      => $userId,
        ];

        if (empty($data['title'])) {
            $this->session->flash('error', 'Titel ist ein Pflichtfeld.');
            $this->redirect('/tcp/bibliothek/neu');
            return;
        }

        $id = $this->repo->createExercise($data);
        $this->session->flash('success', 'Übung erstellt.');
        $this->redirect('/tcp/bibliothek');
    }

    public function exerciseLibraryEdit(array $params = []): void
    {
        $exercise = $this->repo->findExerciseById((int)$params['id']);
        if (!$exercise) { $this->abort(404); }

        $this->render('@therapy-care-pro/exercise_library_form.twig', [
            'page_title' => 'Übung bearbeiten',
            'exercise'   => $exercise,
            'csrf_token' => $this->session->generateCsrfToken(),
        ]);
    }

    public function exerciseLibraryUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $exercise = $this->repo->findExerciseById((int)$params['id']);
        if (!$exercise) { $this->abort(404); }

        $data = [
            'title'           => $this->sanitize($this->post('title', '')),
            'category'        => $this->sanitize($this->post('category', 'sonstiges')),
            'description'     => $this->post('description', ''),
            'instructions'    => $this->post('instructions', ''),
            'contraindications' => $this->post('contraindications', ''),
            'frequency'       => $this->sanitize($this->post('frequency', '')),
            'duration'        => $this->sanitize($this->post('duration', '')),
            'species_tags'    => $this->sanitize($this->post('species_tags', '')),
            'therapy_tags'    => $this->sanitize($this->post('therapy_tags', '')),
            'is_active'       => (int)(bool)$this->post('is_active', '1'),
        ];

        $this->repo->updateExercise((int)$params['id'], $data);
        $this->session->flash('success', 'Übung aktualisiert.');
        $this->redirect('/tcp/bibliothek');
    }

    public function exerciseLibraryDelete(array $params = []): void
    {
        $this->validateCsrf();
        $this->repo->deleteExercise((int)$params['id']);
        $this->session->flash('success', 'Übung gelöscht.');
        $this->redirect('/tcp/bibliothek');
    }

    public function exerciseLibraryDuplicate(array $params = []): void
    {
        $this->validateCsrf();
        $exercise = $this->repo->findExerciseById((int)$params['id']);
        if (!$exercise) { $this->abort(404); }

        $userId = (int)($this->session->get('user_id') ?? 0);

        $newData = $exercise;
        unset($newData['id'], $newData['created_at'], $newData['updated_at'], $newData['created_by_name']);
        $newData['title']      = $exercise['title'] . ' (Kopie)';
        $newData['created_by'] = $userId ?: null;

        $newId = $this->repo->createExercise($newData);
        $this->session->flash('success', 'Übung dupliziert.');
        $this->redirect('/tcp/bibliothek/' . $newId . '/bearbeiten');
    }

    /* ── API: return exercise library as JSON for homework picker ── */
    public function apiExerciseLibrary(array $params = []): void
    {
        $category = $this->get('category', '');
        $search   = $this->get('search', '');

        $exercises = $this->repo->getExerciseLibrary(
            $category ?: null,
            $search   ?: null
        );

        /* Strip heavy fields not needed in the picker */
        $light = array_map(static function (array $e): array {
            return [
                'id'           => $e['id'],
                'title'        => $e['title'],
                'category'     => $e['category'],
                'description'  => $e['description'],
                'instructions' => $e['instructions'] ?? '',
                'frequency'    => $e['frequency'] ?? '',
                'duration'     => $e['duration'] ?? '',
                'species_tags' => $e['species_tags'] ?? '',
                'therapy_tags' => $e['therapy_tags'] ?? '',
                'contraindications' => $e['contraindications'] ?? '',
            ];
        }, $exercises);

        $this->json(['ok' => true, 'exercises' => $light]);
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 6 — NATURAL THERAPY
    ══════════════════════════════════════════════════════════ */

    public function naturalIndex(array $params = []): void
    {
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $entries = $this->repo->getNaturalEntriesForPatient($patientId);
        $types   = $this->repo->getNaturalTherapyTypesByCategory();

        $this->render('@therapy-care-pro/natural_index.twig', [
            'page_title' => 'Naturheilkunde — ' . $patient['name'],
            'patient'    => $patient,
            'entries'    => $entries,
            'types'      => $types,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]);
    }

    public function naturalStore(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $userId = (int)($this->session->get('user_id') ?? 0);
        $typeId = $this->post('type_id', '') ?: null;

        $data = [
            'patient_id'     => $patientId,
            'type_id'        => $typeId,
            'therapy_type'   => $this->sanitize($this->post('therapy_type', '')),
            'agent'          => $this->sanitize($this->post('agent', '')),
            'dosage'         => $this->sanitize($this->post('dosage', '')),
            'frequency'      => $this->sanitize($this->post('frequency', '')),
            'duration'       => $this->sanitize($this->post('duration', '')),
            'notes'          => $this->post('notes', ''),
            'show_in_portal' => (int)(bool)$this->post('show_in_portal'),
            'recorded_by'    => $userId,
            'entry_date'     => $this->post('entry_date', date('Y-m-d')),
        ];

        if (empty($data['therapy_type'])) {
            if ($this->isAjax()) { $this->json(['ok' => false, 'error' => 'Therapieform ist ein Pflichtfeld.'], 422); return; }
            $this->session->flash('error', 'Therapieform ist ein Pflichtfeld.');
            $this->redirect("/patienten/{$patientId}/naturheilkunde");
            return;
        }

        $entryId = $this->repo->createNaturalEntry($data);

        $this->addTimelineEntry($patientId, $userId, 'treatment',
            'Naturheilkundliche Maßnahme: ' . $data['therapy_type'],
            $data['notes'] ?? '',
            'natural_therapy', $entryId);

        if ($this->isAjax()) { $this->json(['ok' => true, 'id' => (int)$entryId]); return; }
        $this->session->flash('success', 'Naturheilkundliche Maßnahme gespeichert.');
        $this->redirect("/patienten/{$patientId}/naturheilkunde");
    }

    public function naturalUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];

        $data = [
            'therapy_type'   => $this->sanitize($this->post('therapy_type', '')),
            'agent'          => $this->sanitize($this->post('agent', '')),
            'dosage'         => $this->sanitize($this->post('dosage', '')),
            'frequency'      => $this->sanitize($this->post('frequency', '')),
            'duration'       => $this->sanitize($this->post('duration', '')),
            'notes'          => $this->post('notes', ''),
            'show_in_portal' => (int)(bool)$this->post('show_in_portal'),
            'entry_date'     => $this->post('entry_date', date('Y-m-d')),
        ];

        if ($data['therapy_type'] === '' && $this->isAjax()) { $this->json(['ok' => false, 'error' => 'Therapieform ist ein Pflichtfeld.'], 422); return; }
        $this->repo->updateNaturalEntry((int)$params['entry_id'], $data);
        if ($this->isAjax()) { $this->json(['ok' => true]); return; }
        $this->session->flash('success', 'Eintrag aktualisiert.');
        $this->redirect("/patienten/{$patientId}/naturheilkunde");
    }

    public function naturalDelete(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $this->repo->deleteNaturalEntry((int)$params['entry_id']);
        if ($this->isAjax()) { $this->json(['ok' => true]); return; }
        $this->session->flash('success', 'Eintrag gelöscht.');
        $this->redirect("/patienten/{$patientId}/naturheilkunde");
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 7 — ENHANCED TIMELINE
    ══════════════════════════════════════════════════════════ */

    public function timelineIndex(array $params = []): void
    {
        $patientId  = (int)$params['id'];
        $patient    = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) { $this->abort(404); }

        $typeFilter = $this->get('type', '');
        $dateFrom   = $this->get('date_from', '');
        $dateTo     = $this->get('date_to', '');

        $timeline = $this->repo->getEnrichedTimeline($patientId);

        if ($typeFilter) {
            $timeline = array_filter($timeline, function ($e) use ($typeFilter) {
                return ($e['tcp_event_type'] ?? $e['type']) === $typeFilter
                    || $e['type'] === $typeFilter;
            });
            $timeline = array_values($timeline);
        }
        if ($dateFrom) {
            $timeline = array_filter($timeline, fn($e) => $e['entry_date'] >= $dateFrom);
            $timeline = array_values($timeline);
        }
        if ($dateTo) {
            $timeline = array_filter($timeline, fn($e) => substr($e['entry_date'], 0, 10) <= $dateTo);
            $timeline = array_values($timeline);
        }

        $this->render('@therapy-care-pro/timeline_index.twig', [
            'page_title'  => 'Erweiterte Timeline — ' . $patient['name'],
            'patient'     => $patient,
            'timeline'    => $timeline,
            'type_filter' => $typeFilter,
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'csrf_token'  => $this->session->generateCsrfToken(),
        ]);
    }

    /* ══════════════════════════════════════════════════════════
       MODULE 8 — PORTAL VISIBILITY SETTINGS
    ══════════════════════════════════════════════════════════ */

    public function portalVisibilityUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];

        $this->repo->savePortalVisibility($patientId, [
            'show_progress' => (int)(bool)$this->post('show_progress'),
            'show_natural'  => (int)(bool)$this->post('show_natural'),
            'show_reports'  => (int)(bool)$this->post('show_reports'),
        ]);

        if ($this->isAjax()) {
            $this->json(['ok' => true]);
            return;
        }
        $this->session->flash('success', 'Portal-Freigaben aktualisiert.');
        $this->redirect("/patienten/{$params['id']}");
    }

    /* ══════════════════════════════════════════════════════════
       ADMIN SETTINGS PAGE
    ══════════════════════════════════════════════════════════ */

    public function adminSettings(array $params = []): void
    {
        $this->denyIfTrainer();
        $this->requireAdmin();

        $progressCategories    = $this->repo->getAllProgressCategories();
        $naturalTherapyTypes   = $this->repo->getAllNaturalTherapyTypes();
        $reminderTemplates     = $this->repo->getAllReminderTemplates();
        $stats                 = $this->repo->getProgressDashboardStats();
        $settings              = $this->settingsRepo->all();

        $this->render('@therapy-care-pro/admin_settings.twig', [
            'page_title'         => 'TherapyCare Pro — Einstellungen',
            'progress_categories'  => $progressCategories,
            'natural_therapy_types'=> $naturalTherapyTypes,
            'reminder_templates'   => $reminderTemplates,
            'stats'                => $stats,
            'settings'             => $settings,
            'csrf_token'           => $this->session->generateCsrfToken(),
            'success'              => $this->session->getFlash('success'),
            'error'                => $this->session->getFlash('error'),
        ]);
    }

    public function adminProgressCategoryStore(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $data = [
            'name'           => $this->sanitize($this->post('name', '')),
            'description'    => $this->post('description', ''),
            'scale_min'      => (int)$this->post('scale_min', 1),
            'scale_max'      => (int)$this->post('scale_max', 10),
            'scale_label_min'=> $this->sanitize($this->post('scale_label_min', '')),
            'scale_label_max'=> $this->sanitize($this->post('scale_label_max', '')),
            'color'          => $this->sanitize($this->post('color', '#4f7cff')),
            'sort_order'     => (int)$this->post('sort_order', 0),
            'is_active'      => 1,
        ];

        if (empty($data['name'])) {
            $this->session->flash('error', 'Name ist ein Pflichtfeld.');
        } else {
            $this->repo->createProgressCategory($data);
            $this->session->flash('success', 'Kategorie erstellt.');
        }
        $this->redirect('/tcp/admin/einstellungen#fortschritt');
    }

    public function adminProgressCategoryUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $data = [
            'name'           => $this->sanitize($this->post('name', '')),
            'description'    => $this->post('description', ''),
            'scale_min'      => (int)$this->post('scale_min', 1),
            'scale_max'      => (int)$this->post('scale_max', 10),
            'scale_label_min'=> $this->sanitize($this->post('scale_label_min', '')),
            'scale_label_max'=> $this->sanitize($this->post('scale_label_max', '')),
            'color'          => $this->sanitize($this->post('color', '#4f7cff')),
            'sort_order'     => (int)$this->post('sort_order', 0),
            'is_active'      => (int)(bool)$this->post('is_active', '1'),
        ];

        $this->repo->updateProgressCategory((int)$params['id'], $data);
        $this->session->flash('success', 'Kategorie aktualisiert.');
        $this->redirect('/tcp/admin/einstellungen#fortschritt');
    }

    public function adminProgressCategoryDelete(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();
        $this->repo->deleteProgressCategory((int)$params['id']);
        $this->session->flash('success', 'Kategorie gelöscht.');
        $this->redirect('/tcp/admin/einstellungen#fortschritt');
    }

    public function adminNaturalTypeStore(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $this->repo->createNaturalTherapyType([
            'name'       => $this->sanitize($this->post('name', '')),
            'category'   => $this->sanitize($this->post('category', 'Sonstiges')),
            'description'=> $this->post('description', ''),
            'sort_order' => (int)$this->post('sort_order', 0),
            'is_active'  => 1,
        ]);
        $this->session->flash('success', 'Therapietyp erstellt.');
        $this->redirect('/tcp/admin/einstellungen#naturheilkunde');
    }

    public function adminNaturalTypeUpdate(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $this->repo->updateNaturalTherapyType((int)$params['id'], [
            'name'       => $this->sanitize($this->post('name', '')),
            'category'   => $this->sanitize($this->post('category', 'Sonstiges')),
            'description'=> $this->post('description', ''),
            'sort_order' => (int)$this->post('sort_order', 0),
            'is_active'  => (int)(bool)$this->post('is_active', '1'),
        ]);
        $this->session->flash('success', 'Therapietyp aktualisiert.');
        $this->redirect('/tcp/admin/einstellungen#naturheilkunde');
    }

    public function adminNaturalTypeDelete(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();
        $this->repo->deleteNaturalTherapyType((int)$params['id']);
        $this->session->flash('success', 'Therapietyp gelöscht.');
        $this->redirect('/tcp/admin/einstellungen#naturheilkunde');
    }

    /* ══════════════════════════════════════════════════════════
       CRON ENDPOINT — process reminder queue
    ══════════════════════════════════════════════════════════ */

    public function cronReminders(array $params = []): void
    {
        /* Tenant-Prefix setzen, BEVOR jeder DB-Zugriff stattfindet.
         * Der Dispatcher übergibt ?tid= in der URL — ohne das würden alle
         * Queries gegen die globale (leere) Tabelle laufen. */
        $tid = (string)($_GET['tid'] ?? '');
        if ($tid !== '') {
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $normalized = preg_replace('/[^a-z0-9_]/', '_', strtolower($tid));
            $db->setPrefix('t_' . $normalized . '_');
        }

        $start         = hrtime(true);
        $settings      = $this->settingsRepo->all();
        $expectedToken = $settings['tcp_cron_token'] ?? '';
        $isInternal    = ($_SERVER['HTTP_X_INTERNAL_CRON'] ?? '') === 'true';

        try {
            if (!$isInternal && $expectedToken !== '') {
                $provided = $_GET['token'] ?? '';
                $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
                if (str_starts_with($authHeader, 'Bearer ')) {
                    $provided = substr($authHeader, 7);
                }
                if (!hash_equals($expectedToken, $provided)) {
                    http_response_code(401);
                    $this->tcpDbLog('tcp_reminders', 'error', 'Ungültiger Token.', $start);
                    header('Content-Type: application/json');
                    echo json_encode(['error' => 'Ungültiger Token.']);
                    exit;
                }
            }

            $queue = $this->repo->getPendingReminderQueue();

            $db      = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $mailer  = \App\Core\Application::getInstance()->getContainer()->get(\App\Services\MailService::class);

            $sent = 0; $failed = 0;
            foreach ($queue as $item) {
                try {
                    $ok = $mailer->sendRaw(
                        $item['owner_email'],
                        $item['owner_first_name'] . ' ' . $item['owner_last_name'],
                        $item['subject'],
                        $this->wrapReminderBody($item['body'])
                    );
                    if ($ok) {
                        $this->repo->markReminderSent($item['id']);
                        $this->repo->logReminder([
                            'queue_id'  => $item['id'],
                            'type'      => $item['type'],
                            'recipient' => $item['owner_email'],
                            'subject'   => $item['subject'],
                            'status'    => 'sent',
                        ]);
                        $sent++;
                    } else {
                        throw new \RuntimeException($mailer->getLastError());
                    }
                } catch (\Throwable $e) {
                    $this->repo->markReminderFailed($item['id'], $e->getMessage());
                    $this->repo->logReminder([
                        'queue_id'  => $item['id'],
                        'type'      => $item['type'],
                        'recipient' => $item['owner_email'],
                        'subject'   => $item['subject'],
                        'status'    => 'failed',
                        'error'     => $e->getMessage(),
                    ]);
                    $failed++;
                }
            }

            $msg = "sent={$sent}, failed={$failed}, total=" . count($queue);
            $this->tcpDbLog('tcp_reminders', $failed > 0 && $sent === 0 ? 'error' : 'success', $msg, $start);

            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'sent' => $sent, 'failed' => $failed, 'total' => count($queue)]);

        } catch (\Throwable $e) {
            $this->tcpDbLog('tcp_reminders', 'error', $e->getMessage(), $start);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    private function tcpDbLog(string $jobKey, string $status, string $message, int $startHrtime): void
    {
        $ms = (int)((hrtime(true) - $startHrtime) / 1_000_000);
        try {
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $db->query(
                'INSERT INTO `' . $db->prefix('cron_job_log') . '` (job_key, status, message, duration_ms, triggered_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())',
                [$jobKey, $status, mb_substr($message, 0, 2000), $ms, 'cron']
            );
        } catch (\Throwable) {}
    }

    /* ══════════════════════════════════════════════════════════
       API ENDPOINTS
    ══════════════════════════════════════════════════════════ */

    public function apiProgressData(array $params = []): void
    {
        $patientId = (int)$params['id'];
        try {
            $payload = $this->withSchemaHeal(function () use ($patientId): array {
                $entries = $this->repo->getProgressEntriesForPatient($patientId);
                $latest  = $this->repo->getLatestProgressForPatient($patientId);
                $cats    = $this->repo->getActiveProgressCategories();
                return ['entries' => $entries, 'latest' => $latest, 'chart' => $this->buildChartData($cats, $entries)];
            });
            $this->json($payload);
        } catch (\Throwable $e) {
            error_log('[TherapyCare Pro apiProgressData] ' . $e->getMessage());
            $this->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    public function apiModalData(array $params = []): void
    {
        $patientId = (int)$params['id'];
        try {
            $payload = $this->withSchemaHeal(fn(): array => $this->buildModalData($patientId));
            $this->json($payload);
        } catch (\Throwable $e) {
            error_log('[TherapyCare Pro apiModalData] ' . $e->getMessage());
            $this->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Führt $fn aus; scheitert es (z. B. fehlende tcp_*-Tabellen im Tenant), werden die Tabellen
     * nachgezogen und genau ein weiterer Versuch gestartet. Bleibt der Fehler, wird er mit
     * Diagnose (fehlende Tabellen) weitergereicht.
     */
    private function withSchemaHeal(callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $first) {
            $db     = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
            $schema = new TcpSchemaService($db);
            $res    = $schema->ensure(true);
            error_log('[TherapyCare Pro] Heal nach Fehler "' . $first->getMessage() . '": fehlend=' . implode(',', $res['missing']));
            try {
                $out = $fn();
                $out['healed'] = true;
                return $out;
            } catch (\Throwable $second) {
                $detail = $second->getMessage();
                if ($res['missing']) {
                    $detail .= ' | fehlende Tabellen: ' . implode(', ', $res['missing']);
                }
                if ($res['errors']) {
                    $detail .= ' | Schema-Fehler: ' . implode(' ; ', array_slice($res['errors'], 0, 2));
                }
                throw new \RuntimeException($detail, 0, $second);
            }
        }
    }

    /** Payload für das Patienten-Modal. Optionale Bereiche fallen einzeln aus, ohne alles zu blockieren. */
    private function buildModalData(int $patientId): array
    {
        $cats    = $this->repo->getActiveProgressCategories();
        $entries = $this->repo->getProgressEntriesForPatient($patientId);
        $latest  = $this->repo->getLatestProgressForPatient($patientId);
        $chart   = $this->buildChartData($cats, $entries);

        $warnings = [];
        $optional = function (string $label, callable $fn, mixed $fallback) use (&$warnings): mixed {
            try {
                return $fn();
            } catch (\Throwable $e) {
                $warnings[] = $label . ': ' . $e->getMessage();
                error_log('[TherapyCare Pro modal-data] ' . $label . ': ' . $e->getMessage());
                return $fallback;
            }
        };

        $natural = $optional('Naturheilkunde', fn() => $this->repo->getNaturalEntriesForPatient($patientId), []);
        $reports = $optional('Berichte', fn() => $this->repo->getTherapyReportsForPatient($patientId), []);
        $natTypes = $optional('Naturheilkunde-Typen', fn() => $this->repo->getAllNaturalTherapyTypes(), []);
        $vis     = $optional('Portal-Sichtbarkeit', fn() => $this->repo->getPortalVisibility($patientId),
                             ['patient_id' => $patientId, 'show_progress' => 1, 'show_natural' => 0, 'show_reports' => 0]);
        /* Medien für Patienten-Modal-Akte (Sprint A, L1.1): Galerie + Upload-Form ohne weitere Roundtrips. */
        $media   = $optional('Medien', fn() => $this->repo->getMediaForPatient($patientId, 60), []);
        $isTrainer = ($this->settingsRepo->get('practice_type', 'therapeut') === 'trainer');

        return [
            'ok'         => true,
            'categories' => $cats,
            'latest'     => $latest,
            'chart'      => $chart,
            'natural'    => $natural,
            'natural_types' => array_map(static fn($t) => ['id' => (int)$t['id'], 'name' => (string)$t['name'], 'category' => (string)($t['category'] ?? '')], $natTypes),
            'reports'    => $reports,
            'visibility' => $vis,
            'entries_brief' => array_map(static fn($e) => [
                'id'             => (int)$e['id'],
                'entry_date'     => $e['entry_date'],
                'category_name'  => $e['category_name']  ?? '',
                'category_color' => $e['category_color'] ?? '#4f7cff',
                'score'          => (int)($e['score']     ?? 0),
                'scale_max'      => (int)($e['scale_max'] ?? 10),
            ], $entries),
            'media'        => $media,
            'story_url'    => '/patienten/' . $patientId . '/fortschritt/story',
            'media_url_base' => '/patienten/' . $patientId . '/fortschritt/media',
            'is_trainer'   => $isTrainer,
            'csrf_token'   => $this->session->generateCsrfToken(),
            'warnings'     => $warnings,
        ];
    }

    public function apiPortalVisibility(array $params = []): void
    {
        $patientId  = (int)$params['id'];
        $visibility = $this->repo->getPortalVisibility($patientId);
        $this->json($visibility);
    }

    /**
     * Generiert eine KI-Kurzzusammenfassung des Therapiefortschritts.
     *
     * Additiv & ausfallsicher: Ist das Feature deaktiviert, kein Provider
     * konfiguriert oder der KI-Aufruf schlägt fehl, wird ein sauberes
     * `ok:false` mit Grund zurückgegeben — nie ein Fatal Error, nie ein
     * Einfluss auf die bestehende Fortschritts-Anzeige.
     */
    public function aiProgressSummary(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireFeature('ki_assistance');

        $patientId = (int)$params['id'];
        $patient   = $this->repo->getPatientWithOwner($patientId);
        if (!$patient) {
            $this->json(['ok' => false, 'error' => 'not_found'], 404);
            return;
        }

        if (!$this->aiService->isConfigured()) {
            $this->json(['ok' => false, 'error' => 'ai_not_configured']);
            return;
        }

        $entries = $this->repo->getProgressEntriesForPatient($patientId);
        $latest  = $this->repo->getLatestProgressForPatient($patientId);

        if (empty($entries)) {
            $this->json(['ok' => false, 'error' => 'no_data']);
            return;
        }

        // Nur die letzten 40 Einträge in den Prompt geben — genug für einen
        // aussagekräftigen Verlauf, ohne unnötig große Prompts zu erzeugen.
        $recent = array_slice($entries, -40);
        $lines  = [];
        foreach ($recent as $e) {
            $lines[] = sprintf(
                '%s | %s: %d/%d%s',
                substr((string)($e['entry_date'] ?? ''), 0, 10),
                (string)($e['category_name'] ?? 'Kategorie'),
                (int)($e['score'] ?? 0),
                (int)($e['scale_max'] ?? 10),
                !empty($e['notes']) ? ' — ' . $e['notes'] : ''
            );
        }

        $systemPrompt = 'Du bist eine fachliche Assistenz für Tierphysiotherapeuten. '
            . 'Fasse Verlaufsdaten aus einem Therapiefortschritts-Tracking in 2-3 kurzen, '
            . 'sachlichen Sätzen auf Deutsch zusammen. Nenne erkennbare Trends (Verbesserung/'
            . 'Verschlechterung/stabil) je Kategorie. Erfinde keine Werte, nutze nur die '
            . 'gegebenen Daten. Kein Diagnosevorschlag, keine Behandlungsempfehlung — nur '
            . 'eine neutrale Verlaufszusammenfassung.';

        $userPrompt = sprintf(
            "Patient: %s (%s)\n\nVerlaufseinträge (Datum | Kategorie: Wert/Max — Notiz):\n%s",
            (string)($patient['name'] ?? 'Patient'),
            (string)($patient['species'] ?? 'Tier'),
            implode("\n", $lines)
        );

        $summary = $this->aiService->generateText($systemPrompt, $userPrompt);

        if ($summary === null) {
            $this->json(['ok' => false, 'error' => 'ai_unavailable']);
            return;
        }

        $this->json(['ok' => true, 'summary' => $summary]);
    }

    /* ══════════════════════════════════════════════════════════
       PRIVATE HELPERS
    ══════════════════════════════════════════════════════════ */

    private function buildChartData(array $categories, array $entries): array
    {
        $datasets = [];
        $labels   = [];
        $byDate   = [];

        foreach ($entries as $e) {
            $date = substr($e['entry_date'], 0, 10);
            if (!in_array($date, $labels, true)) { $labels[] = $date; }
            $byDate[$e['category_id']][$date] = $e['score'];
        }

        sort($labels);

        foreach ($categories as $cat) {
            $points = [];
            foreach ($labels as $date) {
                $points[] = $byDate[$cat['id']][$date] ?? null;
            }
            $datasets[] = [
                'label'           => $cat['name'],
                'data'            => $points,
                'borderColor'     => $cat['color'],
                'backgroundColor' => $cat['color'] . '33',
                'tension'         => 0.4,
                'spanGaps'        => true,
            ];
        }

        return ['labels' => $labels, 'datasets' => $datasets];
    }

    private function applyPlaceholders(string $text, array $patient): string
    {
        $settings = $this->settingsRepo->all();
        $map = [
            '{{patient_name}}'     => $patient['name'] ?? '',
            '{{owner_name}}'       => ($patient['owner_first_name'] ?? '') . ' ' . ($patient['owner_last_name'] ?? ''),
            '{{company_name}}'     => $settings['company_name'] ?? '',
            '{{appointment_date}}' => date('d.m.Y'),
            '{{appointment_time}}' => date('H:i'),
        ];
        return str_replace(array_keys($map), array_values($map), $text);
    }

    private function wrapReminderBody(string $text): string
    {
        $company = htmlspecialchars($this->settingsRepo->get('company_name', 'Tierphysio Manager'));
        $content = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
        return "<!DOCTYPE html><html><head><meta charset='UTF-8'></head>"
             . "<body style='font-family:sans-serif;background:#0f0f1a;color:rgba(255,255,255,.82);padding:32px;'>"
             . "<div style='max-width:560px;margin:0 auto;background:rgba(255,255,255,.06);border-radius:12px;padding:28px;'>"
             . "<p style='margin:0 0 16px;'>{$content}</p>"
             . "<hr style='border-color:rgba(255,255,255,.1);margin:20px 0;'>"
             . "<p style='font-size:.78rem;color:rgba(255,255,255,.35);margin:0;'>{$company}</p>"
             . "</div></body></html>";
    }

    private function addTimelineEntry(
        int $patientId,
        int $userId,
        string $type,
        string $title,
        string $content,
        string $tcpEventType,
        ?int $refId = null
    ): void {
        try {
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $db->execute(
                'INSERT INTO `' . $db->prefix('patient_timeline') . '` (patient_id, user_id, type, title, content, entry_date)
                 VALUES (?, ?, ?, ?, ?, CURDATE())',
                [$patientId, $userId ?: null, $type, $title, $content]
            );
            $timelineId = (int)$db->lastInsertId();
            if ($timelineId) {
                $this->repo->setTimelineMeta($timelineId, $tcpEventType, $refId,
                    $refId ? 'tcp_' . $tcpEventType : null);
            }
        } catch (\Throwable) {}
    }
}
