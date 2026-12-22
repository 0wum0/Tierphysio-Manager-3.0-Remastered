<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Services\PatientService;
use App\Services\OwnerService;
use App\Services\InvoiceService;
use App\Services\PdfService;
use App\Services\MailService;
use App\Services\PushNotificationService;
use App\Repositories\TreatmentTypeRepository;
use App\Repositories\SettingsRepository;
use App\Repositories\HomeworkRepository;
use App\Core\Database;
use App\Core\PerformanceLogger;
use App\Services\TimelineMediaService;
use App\Services\AiService;

class PatientController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly PatientService $patientService,
        private readonly OwnerService $ownerService,
        private readonly TreatmentTypeRepository $treatmentTypeRepository,
        private readonly InvoiceService $invoiceService,
        private readonly SettingsRepository $settingsRepository,
        private readonly PdfService $pdfService,
        private readonly MailService $mailService,
        private readonly HomeworkRepository $homeworkRepository,
        private readonly Database $db,
        private readonly TimelineMediaService $timelineMedia,
        private readonly AiService $aiService,
        private readonly PushNotificationService $push
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    public function index(array $params = []): void
    {
        $search  = $this->get('search', '');
        $filter  = $this->get('filter', '');
        $page    = (int)$this->get('page', 1);
        $result  = $this->patientService->getPaginated($page, 12, $search, $filter);

        $treatmentTypes = [];
        try { $treatmentTypes = $this->treatmentTypeRepository->findActive(); } catch (\Throwable) {}
        $settings = $this->settingsRepository->all();
        $owners   = $this->ownerService->findAll();

        $patientIds      = array_column($result['items'], 'id');
        $invoiceStatsMap = $this->invoiceService->getInvoiceStatsForPatients($patientIds);

        /* Hundeschule: aktive Kurse / Pläne / Einheiten je Hund (nur Trainer) */
        $dogBadges = [];
        if (($settings['practice_type'] ?? 'therapeut') === 'trainer') {
            try {
                $dogBadges = (new \App\Services\DogProfileService($this->db))->listBadges($patientIds);
            } catch (\Throwable) {
                $dogBadges = [];
            }
        }

        $this->render('patients/index.twig', [
            'dog_badges'        => $dogBadges,
            'page_title'        => $this->translator->trans('nav.patients'),
            'patients'          => $result['items'],
            'pagination'        => $result,
            'search'            => $search,
            'filter'            => $filter,
            'owners'            => $owners,
            'treatment_types'   => $treatmentTypes,
            'next_number'       => $this->invoiceService->generateInvoiceNumber(),
            'kleinunternehmer'  => ($settings['kleinunternehmer'] ?? '0') === '1',
            'default_tax_rate'  => $settings['default_tax_rate'] ?? '19',
            'invoice_stats_map' => $invoiceStatsMap,
        ]);
    }

    public function show(array $params = []): void
    {
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $owner    = $this->ownerService->findById((int)$patient['owner_id']);
        $timeline = $this->timelineMedia->normalizeTimeline($this->patientService->getTimeline((int)$params['id']));
        $owners   = $this->ownerService->findAll();

        $treatmentTypes = [];
        try { $treatmentTypes = $this->treatmentTypeRepository->findActive(); } catch (\Throwable) {}

        $settings = $this->settingsRepository->all();

        $invoiceStats = $this->invoiceService->getInvoiceStatsByPatientId((int)$params['id']);

        /* Fire patientHeaderActions hook — collect HTML buttons from plugins */
        $headerActions = '';
        try {
            $pm = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\PluginManager::class);
            $context = ['patient' => $patient, 'owner' => $owner];
            foreach ($pm->getHookCallbacks('patientHeaderActions') as $cb) {
                $html = $cb($context);
                if (is_string($html) && $html !== '') {
                    $headerActions .= $html;
                }
            }
        } catch (\Throwable) {}

        /* ── Portal check-notifications for this patient ── */
        $portalCheckNotifications = [];
        try {
            $db         = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $portalRepo = new \Plugins\OwnerPortal\OwnerPortalRepository($db);
            $portalCheckNotifications = $portalRepo->getCheckNotificationsForPatient((int)$params['id']);
        } catch (\Throwable) {}

        /* ── Next appointment for this patient ── */
        $nextAppointment = null;
        try {
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $nextAppointment = $db->fetch(
                "SELECT a.id, a.title, a.start_at, a.end_at, a.status, a.notes,
                        tt.name AS treatment_type_name, tt.color AS treatment_color,
                        CONCAT(o.first_name, ' ', o.last_name) AS owner_name
                 FROM `{$db->prefix('appointments')}` a
                 LEFT JOIN `{$db->prefix('treatment_types')}` tt ON tt.id = a.treatment_type_id
                 LEFT JOIN `{$db->prefix('owners')}` o ON o.id = a.owner_id
                 WHERE a.patient_id = ? AND a.start_at >= NOW() AND a.status NOT IN ('cancelled','noshow')
                 ORDER BY a.start_at ASC
                 LIMIT 1",
                [(int)$params['id']]
            ) ?: null;
        } catch (\Throwable) {}

        /* ── TherapyCare Pro data for patient detail tabs ── */
        $tcpProgress   = null;
        $tcpNatural    = null;
        $tcpReports    = null;
        $tcpFeedback   = null;
        $tcpCategories = null;
        $tcpVisibility = null;
        $tcpNaturalTypes = null;
        try {
            if (class_exists('\Plugins\TherapyCarePro\TherapyCareRepository')) {
                $db         = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
                $tcpRepo    = new \Plugins\TherapyCarePro\TherapyCareRepository($db);
                $patId      = (int)$params['id'];
                $tcpProgress   = $tcpRepo->getLatestProgressForPatient($patId);
                $tcpCategories = $tcpRepo->getActiveProgressCategories();
                $tcpNatural    = $tcpRepo->getNaturalEntriesForPatient($patId);
                $tcpNaturalTypes = $tcpRepo->getNaturalTherapyTypesByCategory();
                $tcpReports    = $tcpRepo->getTherapyReportsForPatient($patId);
                $tcpFeedback   = $tcpRepo->getFeedbackForPatient($patId, 30);
                $tcpVisibility = $tcpRepo->getPortalVisibility($patId);
            }
        } catch (\Throwable) {}

        /* Hundeschule: Kurse, Pläne, Pakete, Einwilligungen des Hundes (nur Trainer) */
        $dogProfile = null;
        if (($settings['practice_type'] ?? 'therapeut') === 'trainer') {
            try {
                $dogProfile = (new \App\Services\DogProfileService($this->db))->forDog((int)$params['id']);
            } catch (\Throwable) {
                $dogProfile = null;
            }
        }

        $this->render('patients/show.twig', [
            'page_title'               => $patient['name'],
            'dog_profile'              => $dogProfile,
            'patient'                  => $patient,
            'owner'                    => $owner,
            'timeline'                 => $timeline,
            'owners'                   => $owners,
            'treatment_types'          => $treatmentTypes,
            'next_number'              => $this->invoiceService->generateInvoiceNumber(),
            'kleinunternehmer'         => ($settings['kleinunternehmer'] ?? '0') === '1',
            'default_tax_rate'         => $settings['default_tax_rate'] ?? '19',
            'invoice_stats'            => $invoiceStats,
            'plugin_header_actions'    => $headerActions,
            'portal_check_notifications' => $portalCheckNotifications,
            'next_appointment'         => $nextAppointment,
            'tcp_progress'             => $tcpProgress,
            'tcp_categories'           => $tcpCategories,
            'tcp_natural'              => $tcpNatural,
            'tcp_natural_types'        => $tcpNaturalTypes,
            'tcp_reports'              => $tcpReports,
            'tcp_feedback'             => $tcpFeedback,
            'tcp_visibility'           => $tcpVisibility,
        ]);
    }

    /**
     * Hundeschul-Reiter im Akten-Modal (nur Trainer): HTML-Baustein mit Kursen,
     * Plänen, Paketen, Einwilligungen. Dient auch als Rücksprungziel der
     * Schnellaktionen im Modal (zeigt dann die Flash-Meldung oben an).
     */
    public function dogschoolPanel(array $params = []): void
    {
        $id = (int)($params['id'] ?? 0);
        $patient = $this->patientService->findById($id);
        if (!$patient || ($this->settingsRepository->get('practice_type', 'therapeut')) !== 'trainer') {
            http_response_code(404);
            echo '';
            exit;
        }
        $profile = (new \App\Services\DogProfileService($this->db))->forDog($id);
        header('Cache-Control: no-store');
        $this->render('dogschool/dogs/_panel.twig', [
            'patient'     => $patient,
            'dog_profile' => $profile,
            'ds_in_modal' => true,
        ]);
    }

    public function showJson(array $params = []): void
    {
        $patient  = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $owner          = $this->ownerService->findById((int)$patient['owner_id']);
        $timeline       = $this->timelineMedia->normalizeTimeline($this->patientService->getTimeline((int)$params['id']));
        $treatmentTypes = [];
        try { $treatmentTypes = $this->treatmentTypeRepository->findActive(); } catch (\Throwable) {}

        $invoiceStats = $this->invoiceService->getInvoiceStatsByPatientId((int)$params['id']);

        $appointments = [];
        try {
            $pid = (int)$params['id'];
            $stmt = $this->db->query(
                "SELECT a.id, a.title, a.start_at, a.end_at, a.status, a.color, a.all_day,
                        tt.name AS treatment_type_name
                 FROM `{$this->t('appointments')}` a
                 LEFT JOIN `{$this->t('treatment_types')}` tt ON tt.id = a.treatment_type_id
                 WHERE a.patient_id = ? AND a.start_at >= NOW()
                   AND a.status NOT IN ('cancelled','noshow')
                 ORDER BY a.start_at ASC
                 LIMIT 5",
                [$pid]
            );
            $appointments = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            if (empty($appointments)) {
                $stmt2 = $this->db->query(
                    "SELECT a.id, a.title, a.start_at, a.end_at, a.status, a.color, a.all_day,
                            tt.name AS treatment_type_name
                     FROM `{$this->t('appointments')}` a
                     LEFT JOIN `{$this->t('treatment_types')}` tt ON tt.id = a.treatment_type_id
                     WHERE a.patient_id = ?
                     ORDER BY a.start_at DESC
                     LIMIT 5",
                    [$pid]
                );
                $appointments = $stmt2->fetchAll(\PDO::FETCH_ASSOC);
            }
        } catch (\Throwable) {}

        header('Content-Type: application/json');
        echo json_encode([
            'patient'         => $patient,
            'owner'           => $owner,
            'timeline'        => $timeline,
            'treatment_types' => $treatmentTypes,
            'invoice_stats'   => $invoiceStats,
            'appointments'    => $appointments,
        ]);
        exit;
    }

    public function store(array $params = []): void
    {
        PerformanceLogger::startRequest('patient.store');
        $this->validateCsrf();
        PerformanceLogger::mark('csrf_ok');

        $data = [
            'name'          => $this->sanitize($this->post('name', '')),
            'species'       => $this->sanitize($this->post('species', '')),
            'breed'         => $this->sanitize($this->post('breed', '')),
            'birth_date'    => $this->post('birth_date', null),
            'gender'        => $this->sanitize($this->post('gender', '')),
            'color'         => $this->sanitize($this->post('color', '')),
            'chip_number'   => $this->sanitize($this->post('chip_number', '')),
            'vet_name'      => $this->sanitize($this->post('vet_name', '')),
            'vet_phone'     => $this->sanitize($this->post('vet_phone', '')),
            'vet_address'   => $this->post('vet_address', ''),
            'owner_id'      => (int)$this->post('owner_id', 0),
            'notes'         => $this->post('notes', ''),
            'status'        => $this->sanitize($this->post('status', 'aktiv')),
            'deceased_date' => $this->post('deceased_date', null) ?: null,
        ];

        if (empty($data['name']) || empty($data['owner_id'])) {
            $this->session->flash('error', $this->translator->trans('patients.fill_required'));
            PerformanceLogger::finish('validation_failed');
            $this->redirect('/patienten');
            return;
        }
        PerformanceLogger::mark('validation_ok');

        PerformanceLogger::startTimer('db_save');
        $id = $this->patientService->create($data);
        PerformanceLogger::stopTimer('db_save');

        // Push-Notification: Therapeuten über neuen Patienten informieren
        try {
            $tenantId = $this->push->currentTenantId(); // crc32(prefix) — Session kennt kein 'tenant_id'
            if ($tenantId > 0) {
                $this->push->notifyAllTherapists(
                    $tenantId, 'new_patient',
                    'Ein neuer Patient wurde angelegt: ' . $data['name'],
                    ['screen' => 'patient_detail', 'patient_id' => (int)$id],
                    'patient', (int)$id
                );
            }
        } catch (\Throwable) {}

        $this->session->flash('success', $this->translator->trans('patients.created'));
        PerformanceLogger::finish();
        $this->redirect("/patienten/{$id}");
    }

    public function update(array $params = []): void
    {
        PerformanceLogger::startRequest('patient.update');
        $this->validateCsrf();
        PerformanceLogger::mark('csrf_ok');

        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            PerformanceLogger::finish('not_found');
            $this->abort(404);
        }

        $weightRaw = $this->post('weight', '');
        $data = [
            'name'              => $this->sanitize($this->post('name', '')),
            'species'           => $this->sanitize($this->post('species', '')),
            'breed'             => $this->sanitize($this->post('breed', '')),
            'birth_date'        => $this->post('birth_date', null) ?: null,
            'gender'            => $this->sanitize($this->post('gender', '')),
            'color'             => $this->sanitize($this->post('color', '')),
            'chip_number'       => $this->sanitize($this->post('chip_number', '')),
            'weight'            => $weightRaw !== '' ? (float)$weightRaw : null,
            'passport_number'   => $this->sanitize($this->post('passport_number', '')),
            'insurance_type'    => $this->sanitize($this->post('insurance_type', '')),
            'insurance_company' => $this->sanitize($this->post('insurance_company', '')),
            'insurance_policy'  => $this->sanitize($this->post('insurance_policy', '')),
            'vet_name'          => $this->sanitize($this->post('vet_name', '')),
            'vet_phone'         => $this->sanitize($this->post('vet_phone', '')),
            'vet_address'       => $this->post('vet_address', ''),
            'owner_id'          => (int)$this->post('owner_id', 0),
            'notes'             => $this->post('notes', ''),
            'status'            => $this->sanitize($this->post('status', 'aktiv')),
            'deceased_date'     => $this->post('deceased_date', null) ?: null,
        ];

        /* Felder, die ein Formular gar nicht mitschickt, NICHT leeren, sondern den gespeicherten Wert behalten.
         * (Das Patienten-Modal hatte z. B. kein Gewicht/Impfpass/Versicherung → Speichern hat diese Werte gelöscht.) */
        foreach (['weight', 'passport_number', 'insurance_type', 'insurance_company', 'insurance_policy',
                  'vet_name', 'vet_phone', 'vet_address', 'deceased_date', 'notes', 'birth_date', 'chip_number', 'color'] as $keepField) {
            if (!array_key_exists($keepField, $_POST) && array_key_exists($keepField, $patient)) {
                $data[$keepField] = $patient[$keepField];
            }
        }

        /* ── Photo upload (optional, included in edit modal form) ── */
        if (isset($_FILES['photo']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $destination = tenant_storage_path('patients/' . (int)$params['id']);
            if (!is_dir($destination)) {
                @mkdir($destination, 0755, true);
            }
            $photoFilename = $this->uploadFile('photo', $destination, [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            ]);
            if ($photoFilename !== false) {
                $data['photo'] = $photoFilename;
            } else {
                try {
                    $f = $_FILES['photo'];
                    $maxSize = $this->config->get('storage.max_size', 10485760);
                    if ($f['size'] > $maxSize) {
                        $mb = round($f['size'] / 1048576, 1);
                        error_log("[PatientUpdate] Photo rejected (too large {$mb} MB) for patient #{$params['id']}");
                    } else {
                        $finfo = new \finfo(FILEINFO_MIME_TYPE);
                        $mime  = $finfo->file($f['tmp_name']);
                        error_log("[PatientUpdate] Photo rejected (MIME {$mime}) for patient #{$params['id']}");
                    }
                } catch (\Throwable) {}
            }
        }

        PerformanceLogger::startTimer('db_save');
        $this->patientService->update((int)$params['id'], $data);
        PerformanceLogger::stopTimer('db_save');

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            PerformanceLogger::finish();
            $this->json(['ok' => true, 'patient' => $this->patientService->findById((int)$params['id'])]);
            return;
        }

        $this->session->flash('success', $this->translator->trans('patients.updated'));
        PerformanceLogger::finish();
        $this->redirect('/patienten/' . (int)$params['id']);
    }

    public function delete(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $this->patientService->delete((int)$params['id']);
        $this->session->flash('success', $this->translator->trans('patients.deleted'));
        $this->redirect('/patienten');
    }

    public function uploadPhoto(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $wantsJson = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

        /* ── Pre-flight: detect PHP upload errors before touching the filesystem ── */
        $fileError = $_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($fileError !== UPLOAD_ERR_OK) {
            $phpErrors = [
                UPLOAD_ERR_INI_SIZE   => 'Datei überschreitet upload_max_filesize (PHP-Konfiguration).',
                UPLOAD_ERR_FORM_SIZE  => 'Datei überschreitet MAX_FILE_SIZE des Formulars.',
                UPLOAD_ERR_PARTIAL    => 'Datei wurde nur teilweise übertragen.',
                UPLOAD_ERR_NO_FILE    => 'Keine Datei ausgewählt.',
                UPLOAD_ERR_NO_TMP_DIR => 'Temporäres Verzeichnis fehlt (Serverkonfiguration).',
                UPLOAD_ERR_CANT_WRITE => 'Datei konnte nicht auf den Server geschrieben werden.',
                UPLOAD_ERR_EXTENSION  => 'Upload durch PHP-Extension abgebrochen.',
            ];
            $msg = $phpErrors[$fileError] ?? "PHP Upload-Fehler Code {$fileError}.";
            error_log("[PhotoUpload] Patient #{$params['id']}: PHP upload error {$fileError} – {$msg}");
            if ($wantsJson) {
                $this->json(['ok' => false, 'error' => 'upload_php_error', 'message' => $msg], 400);
                return;
            }
            $this->session->flash('error', "Foto-Upload fehlgeschlagen: {$msg}");
            $this->redirect("/patienten/{$params['id']}");
            return;
        }

        /* ── Ensure storage directory exists and is writable ── */
        $destination = tenant_storage_path('patients/' . $params['id']);
        if (!is_dir($destination)) {
            $created = @mkdir($destination, 0755, true);
            if (!$created && !is_dir($destination)) {
                $msg = "Storage-Verzeichnis konnte nicht erstellt werden: {$destination}";
                error_log("[PhotoUpload] Patient #{$params['id']}: {$msg}");
                if ($wantsJson) {
                    $this->json(['ok' => false, 'error' => 'storage_dir_error', 'message' => $msg], 500);
                    return;
                }
                $this->session->flash('error', "Foto-Upload fehlgeschlagen: Speicherordner konnte nicht angelegt werden. Bitte Administrator kontaktieren.");
                $this->redirect("/patienten/{$params['id']}");
                return;
            }
        }
        if (!is_writable($destination)) {
            $msg = "Storage-Verzeichnis nicht beschreibbar: {$destination}";
            error_log("[PhotoUpload] Patient #{$params['id']}: {$msg}");
            if ($wantsJson) {
                $this->json(['ok' => false, 'error' => 'storage_not_writable', 'message' => $msg], 500);
                return;
            }
            $this->session->flash('error', "Foto-Upload fehlgeschlagen: Speicherordner ist nicht beschreibbar. Bitte Dateisystem-Berechtigungen prüfen.");
            $this->redirect("/patienten/{$params['id']}");
            return;
        }

        $filename = $this->uploadFile('photo', $destination, [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp'
        ]);

        if ($filename === false) {
            /* Diagnose: find out WHY uploadFile() rejected the file */
            $diagMsg = $this->translator->trans('patients.photo_upload_failed');
            try {
                $file    = $_FILES['photo'];
                $maxSize = $this->config->get('storage.max_size', 10485760);
                if ($file['size'] > $maxSize) {
                    $maxMb   = round($maxSize / 1048576, 1);
                    $fileMb  = round($file['size'] / 1048576, 1);
                    $diagMsg = "Foto zu groß ({$fileMb} MB). Maximale Größe: {$maxMb} MB.";
                } else {
                    $finfo    = new \finfo(FILEINFO_MIME_TYPE);
                    $mimeType = $finfo->file($file['tmp_name']);
                    $allowed  = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
                    if (!in_array($mimeType, $allowed, true)) {
                        $diagMsg = "Dateityp nicht erlaubt: {$mimeType}. Erlaubt: JPEG, PNG, GIF, WEBP.";
                    }
                }
            } catch (\Throwable) {}
            error_log("[PhotoUpload] Patient #{$params['id']}: uploadFile() false. Destination: {$destination}. Reason: {$diagMsg}");
            if ($wantsJson) {
                $this->json(['ok' => false, 'error' => 'photo_upload_failed', 'message' => $diagMsg], 400);
                return;
            }
            $this->session->flash('error', $diagMsg);
            $this->redirect("/patienten/{$params['id']}");
            return;
        }

        $this->patientService->update((int)$params['id'], ['photo' => $filename]);

        if ($wantsJson) {
            $this->json(['ok' => true, 'photo' => $filename]);
            return;
        }

        $this->session->flash('success', $this->translator->trans('patients.photo_updated'));
        $this->redirect("/patienten/{$params['id']}");
    }

    public function addTimelineEntry(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $data = [
            'patient_id'  => (int)$params['id'],
            'type'        => $this->sanitize($this->post('type', 'note')),
            'title'       => $this->sanitize($this->post('title', '')),
            'content'     => $this->post('content', ''),
            'status_badge'=> $this->sanitize($this->post('status_badge', '')),
            'entry_date'  => $this->post('entry_date') ?: date('Y-m-d H:i:s'),
            'user_id'     => (int)$this->session->get('user_id'),
        ];

        $allowedMimes = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'application/pdf', 'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
            'video/x-msvideo', 'video/x-matroska', 'video/x-m4v',
        ];
        // attachment[] — multiple files (show.twig uses name="attachment[]")
        $rawFiles = $_FILES['attachment'] ?? [];
        if (!empty($rawFiles['name'])) {
            $destination = tenant_storage_path('patients/' . $params['id'] . '/timeline');
            if (!is_dir($destination)) {
                mkdir($destination, 0755, true);
            }
            // Normalize both single (name is string) and multiple (name is array)
            $names    = is_array($rawFiles['name'])     ? $rawFiles['name']     : [$rawFiles['name']];
            $tmpNames = is_array($rawFiles['tmp_name']) ? $rawFiles['tmp_name'] : [$rawFiles['tmp_name']];
            $errors   = is_array($rawFiles['error'])    ? $rawFiles['error']    : [$rawFiles['error']];
            $savedFilenames = [];
            foreach ($names as $idx => $origName) {
                if (empty($origName) || ($errors[$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                // Re-inject as single file into $_FILES for uploadFile()
                $_FILES['_tmp_attach'] = [
                    'name'     => $origName,
                    'tmp_name' => $tmpNames[$idx],
                    'error'    => $errors[$idx],
                    'size'     => $rawFiles['size'][$idx] ?? 0,
                    'type'     => $rawFiles['type'][$idx] ?? '',
                ];
                $saved = $this->uploadFile('_tmp_attach', $destination, $allowedMimes);
                if ($saved) {
                    $savedFilenames[] = $saved;
                }
            }
            if (count($savedFilenames) === 1) {
                $data['attachment'] = $savedFilenames[0];
            } elseif (count($savedFilenames) > 1) {
                $data['attachment'] = json_encode($savedFilenames, JSON_UNESCAPED_UNICODE);
            }
        }

        PerformanceLogger::startRequest('patient.addTimeline');
        PerformanceLogger::startTimer('db_save');
        $this->patientService->addTimelineEntry($data);
        PerformanceLogger::stopTimer('db_save');

        $this->session->flash('success', $this->translator->trans('patients.timeline_added'));
        PerformanceLogger::finish();

        /* ── Portal-Mail nach dem Redirect — blockiert NICHT das Speichern ── */
        if (($data['type'] === 'treatment') && !empty($patient['owner_id'])) {
            $ownerId   = (int)$patient['owner_id'];
            $patientId = (int)$params['id'];
            $patName   = $patient['name'] ?? 'Ihr Tier';
            $title     = $data['title'] ?: 'Behandlung';
            $entryDate = $data['entry_date'];
            register_shutdown_function(function () use ($ownerId, $patientId, $patName, $title, $entryDate) {
                try {
                    $app        = \App\Core\Application::getInstance();
                    $db         = $app->getContainer()->get(\App\Core\Database::class);
                    $ownerSvc   = $app->getContainer()->get(\App\Services\OwnerService::class);
                    $owner      = $ownerSvc->findById($ownerId);
                    $portalUser = (new \Plugins\OwnerPortal\OwnerPortalRepository($db))
                        ->findUserByOwnerId($ownerId);
                    if ($owner && $portalUser && !empty($owner['email'])) {
                        $settings = $app->getContainer()->get(\App\Repositories\SettingsRepository::class);
                        $mailer   = $app->getContainer()->get(\App\Services\MailService::class);
                        $svc = new \Plugins\OwnerPortal\OwnerPortalMailService($settings, $mailer);
                        $svc->sendNewTreatment(
                            $owner['email'],
                            trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? '')),
                            $patName,
                            $title,
                            date('d.m.Y', strtotime($entryDate)),
                            $patientId
                        );
                    }
                } catch (\Throwable) { /* optional portal mail */ }
            });
        }

        $this->redirect("/patienten/{$params['id']}");
    }

    public function addTimelineEntryJson(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $ttId = $this->post('treatment_type_id', '');
        $data = [
            'patient_id'        => (int)$params['id'],
            'type'              => $this->sanitize($this->post('type', 'note')),
            'treatment_type_id' => $ttId !== '' ? (int)$ttId : null,
            'title'             => $this->sanitize($this->post('title', '')),
            'content'           => $this->post('content', ''),
            'status_badge'      => $this->sanitize($this->post('status_badge', '')),
            'entry_date'        => $this->post('entry_date') ?: date('Y-m-d H:i:s'),
            'user_id'           => (int)$this->session->get('user_id'),
        ];

        // Bereits hochgeladene Dateinamen (vom uploadAttachment-Endpoint) — ein oder mehrere
        $preUploadedMulti = $_POST['uploaded_filenames'] ?? [];
        if (!is_array($preUploadedMulti)) {
            $preUploadedMulti = [$preUploadedMulti];
        }
        // Fallback: altes Einzelfeld
        $preUploadedSingle = $this->post('uploaded_filename', '');
        if ($preUploadedSingle !== '' && empty($preUploadedMulti)) {
            $preUploadedMulti = [$preUploadedSingle];
        }
        $validFilenames = [];
        foreach ($preUploadedMulti as $raw) {
            $safe = basename((string)$raw);
            if ($safe === '') {
                continue;
            }
            $path = tenant_storage_path('patients/' . (int)$params['id'] . '/timeline/' . $safe);
            if (file_exists($path)) {
                $validFilenames[] = $safe;
            }
        }
        if (count($validFilenames) === 1) {
            $data['attachment'] = $validFilenames[0];
        } elseif (count($validFilenames) > 1) {
            $data['attachment'] = json_encode($validFilenames, JSON_UNESCAPED_UNICODE);
        } elseif (!empty($_FILES['attachment']['name'])) {
            // Fallback: direkter Upload (kein Pre-Upload erfolgt) — attachment[]
            // ist ein Multi-File-Feld, $_FILES['attachment']['error'] daher ein Array.
            $destination = tenant_storage_path('patients/' . $params['id'] . '/timeline');
            if (!is_dir($destination)) {
                mkdir($destination, 0755, true);
            }
            $allowedMimes = [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                'application/pdf', 'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
                'video/x-msvideo', 'video/x-matroska', 'video/x-m4v',
            ];
            $rawFiles = $_FILES['attachment'];
            $names    = is_array($rawFiles['name'])     ? $rawFiles['name']     : [$rawFiles['name']];
            $tmpNames = is_array($rawFiles['tmp_name']) ? $rawFiles['tmp_name'] : [$rawFiles['tmp_name']];
            $errors   = is_array($rawFiles['error'])    ? $rawFiles['error']    : [$rawFiles['error']];
            $savedFilenames = [];
            foreach ($names as $idx => $origName) {
                if (empty($origName) || ($errors[$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    continue;
                }
                $_FILES['_tmp_attach'] = [
                    'name'     => $origName,
                    'tmp_name' => $tmpNames[$idx],
                    'error'    => $errors[$idx],
                    'size'     => $rawFiles['size'][$idx] ?? 0,
                    'type'     => $rawFiles['type'][$idx] ?? '',
                ];
                $saved = $this->uploadFile('_tmp_attach', $destination, $allowedMimes);
                if ($saved) {
                    $savedFilenames[] = $saved;
                }
            }
            if (count($savedFilenames) === 1) {
                $data['attachment'] = $savedFilenames[0];
            } elseif (count($savedFilenames) > 1) {
                $data['attachment'] = json_encode($savedFilenames, JSON_UNESCAPED_UNICODE);
            }
        }

        $this->patientService->addTimelineEntry($data);

        /* Push an den Besitzer: neues Dokument/Foto im Portal verfügbar */
        if (!empty($data['attachment']) && !empty($patient['owner_id'])) {
            try {
                $tenantId    = $this->push->currentTenantId();
                $ownerUserId = $this->push->resolveOwnerUserId($tenantId, (int)$patient['owner_id']);
                if ($ownerUserId) {
                    $this->push->notifyOwner(
                        $tenantId, $ownerUserId, 'document_available',
                        sprintf('Neues Dokument für %s verfügbar.', $patient['name'] ?? 'Ihr Tier'),
                        ['screen' => 'patient_detail', 'patient_id' => (int)$params['id']],
                        'timeline', (int)$params['id']
                    );
                }
            } catch (\Throwable) {}
        }

        $timeline = $this->timelineMedia->normalizeTimeline($this->patientService->getTimeline((int)$params['id'], 100));

        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'timeline' => $timeline]);
        exit;
    }
    public function uploadAttachment(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }

        // Kein Timeout für große Uploads
        set_time_limit(0);
        ini_set('memory_limit', '256M');

        if (empty($_FILES['attachment']['name']) || $_FILES['attachment']['error'] !== UPLOAD_ERR_OK) {
            $errCode = $_FILES['attachment']['error'] ?? -1;
            $errMsg  = match ($errCode) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Datei zu groß. Bitte php.ini upload_max_filesize prüfen.',
                UPLOAD_ERR_PARTIAL  => 'Upload wurde unterbrochen.',
                UPLOAD_ERR_NO_FILE  => 'Keine Datei ausgewählt.',
                default             => 'Upload-Fehler (Code ' . $errCode . ').',
            };
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => $errMsg]);
            exit;
        }

        $destination = tenant_storage_path('patients/' . (int)$params['id'] . '/timeline');
        if (!is_dir($destination)) {
            mkdir($destination, 0755, true);
        }

        $finfo      = new \finfo(FILEINFO_MIME_TYPE);
        $uploadMime = $finfo->file($_FILES['attachment']['tmp_name']);

        $allowedMimes = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp',
            'application/pdf', 'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'video/mp4', 'video/webm', 'video/ogg', 'video/quicktime',
            'video/x-msvideo', 'video/x-matroska', 'video/x-m4v', 'video/mpeg',
        ];

        if (!in_array($uploadMime, $allowedMimes, true)) {
            http_response_code(415);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Dateityp nicht erlaubt: ' . $uploadMime]);
            exit;
        }

        $mimeExtMap = [
            'image/jpeg'      => 'jpg',  'image/png'  => 'png',
            'image/gif'       => 'gif',  'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'video/mp4'       => 'mp4',  'video/webm'  => 'webm',
            'video/ogg'       => 'ogv',  'video/quicktime' => 'mov',
            'video/x-msvideo' => 'avi',  'video/x-matroska' => 'mkv',
            'video/x-m4v'     => 'm4v',  'video/mpeg'  => 'mpeg',
        ];
        $ext      = $mimeExtMap[$uploadMime] ?? 'bin';
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $fullPath = $destination . '/' . $filename;

        if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $fullPath)) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Datei konnte nicht gespeichert werden.']);
            exit;
        }

        /* ── Media-Optimierung (write-then-optimize) ────────────────────────
         * Große Gangbild-Videos (typ. 30–200 MB) werden hier via ffmpeg auf
         * H.264/720p CRF 28 transkodiert → 60–90 % Speicherersparnis bei
         * praxistauglicher Qualität. Bei jedem Fehler bleibt das Original —
         * die Timeline bekommt in jedem Fall einen gültigen Dateinamen.
         * ACHTUNG: Dateiname kann sich ändern (z.B. .mov → .mp4). Der Client
         * erhält den finalen Namen via JSON und speichert ihn so in der Timeline. */
        $finalMime = $uploadMime;
        try {
            $optimizer = new \App\Services\MediaOptimizerService();
            $optResult = $optimizer->optimize($fullPath, $uploadMime);
            if ($optResult['optimized']) {
                $filename  = $optResult['filename'];
                $finalMime = $optResult['mime'];
            }
        } catch (\Throwable $e) {
            error_log('[uploadAttachment optimize] Patient #' . (int)$params['id'] . ': ' . $e->getMessage());
        }

        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'filename' => $filename, 'mime' => $finalMime]);
        exit;
    }

    public function deleteTimelineEntry(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$params['id'];
        $entry = $this->patientService->getTimelineEntry((int)$params['entryId']);
        if (!$entry || (int)($entry['patient_id'] ?? 0) !== $patientId) {
            $this->session->flash('error', 'Eintrag nicht gefunden.');
            $this->redirect("/patienten/{$patientId}");
            return;
        }

        $this->patientService->deleteTimelineEntry((int)$params['entryId']);
        $this->session->flash('success', $this->translator->trans('patients.timeline_deleted'));
        $this->redirect("/patienten/{$patientId}");
    }

    /**
     * GET /api/patienten/{id}/portal-checks — vom Besitzer im Portal
     * abgehakte Hausaufgaben/Übungen für die Patienten-Akte (globales Modal).
     */
    public function portalChecksJson(array $params = []): void
    {
        header('Content-Type: application/json');
        $patientId = (int)($params['id'] ?? 0);
        $patient   = $this->patientService->findById($patientId);
        if (!$patient) {
            http_response_code(404);
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $items = [];
        try {
            $db         = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $portalRepo = new \Plugins\OwnerPortal\OwnerPortalRepository($db);
            $notifications = $portalRepo->getCheckNotificationsForPatient($patientId);
            foreach ($notifications as $n) {
                if (empty($n['checked'])) {
                    continue;
                }
                $items[] = [
                    'task_title' => $n['task_title']  ?? '',
                    'owner_name' => trim(($n['first_name'] ?? '') . ' ' . ($n['last_name'] ?? '')),
                    'type'       => $n['type']        ?? 'homework',
                    'created_at' => $n['created_at']  ?? null,
                ];
            }
        } catch (\Throwable) { /* Owner-Portal-Plugin evtl. inaktiv — leere Liste genügt */ }

        echo json_encode(['items' => $items]);
        exit;
    }

    public function getTimelineEntryJson(array $params = []): void
    {
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) { http_response_code(404); header('Content-Type: application/json'); echo json_encode(['error' => 'not found']); exit; }
        $entry = $this->patientService->getTimelineEntry((int)$params['entryId']);
        if (!$entry || (int)($entry['patient_id'] ?? 0) !== (int)$params['id']) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'entry' => $entry]);
        exit;
    }

    public function updateTimelineEntryJson(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) { http_response_code(404); header('Content-Type: application/json'); echo json_encode(['error' => 'not found']); exit; }
        $entry = $this->patientService->getTimelineEntry((int)$params['entryId']);
        if (!$entry || (int)($entry['patient_id'] ?? 0) !== (int)$params['id']) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $ttId = $this->post('treatment_type_id', '');
        $data = [
            'type'              => $this->sanitize($this->post('type', 'note')),
            'treatment_type_id' => $ttId !== '' ? (int)$ttId : null,
            'title'             => $this->sanitize($this->post('title', '')),
            'content'           => $this->post('content', ''),
            'status_badge'      => $this->sanitize($this->post('status_badge', '')),
            'entry_date'        => $this->post('entry_date') ?: date('Y-m-d H:i:s'),
            'updated_by'        => (int)$this->session->get('user_id') ?: null,
        ];

        $this->patientService->updateTimelineEntry((int)$params['entryId'], $data);
        $timeline = $this->timelineMedia->normalizeTimeline($this->patientService->getTimeline((int)$params['id'], 100));

        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'timeline' => $timeline]);
        exit;
    }
    
    public function deleteTimelineEntryJson(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) { http_response_code(404); header('Content-Type: application/json'); echo json_encode(['error' => 'not found']); exit; }
        $entry = $this->patientService->getTimelineEntry((int)$params['entryId']);
        if (!$entry || (int)($entry['patient_id'] ?? 0) !== (int)$params['id']) {
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not found']);
            exit;
        }

        $this->patientService->deleteTimelineEntry((int)$params['entryId']);
        $timeline = $this->timelineMedia->normalizeTimeline($this->patientService->getTimeline((int)$params['id'], 100));

        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'timeline' => $timeline]);
        exit;
    }

    /**
     * Generiert eine kurze KI-Zusammenfassung der letzten Timeline-Einträge
     * (Behandlungen/Notizen). Additiv & ausfallsicher — siehe AiService.
     */
    public function timelineAiInsight(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireFeature('ki_assistance');

        $patientId = (int)$params['id'];
        $patient   = $this->patientService->findById($patientId);
        if (!$patient) {
            $this->json(['ok' => false, 'error' => 'not_found'], 404);
            return;
        }

        if (!$this->aiService->isConfigured()) {
            $this->json(['ok' => false, 'error' => 'ai_not_configured']);
            return;
        }

        $timeline = $this->patientService->getTimeline($patientId, 20);
        $relevant = array_values(array_filter(
            $timeline,
            static fn(array $e) => in_array($e['type'] ?? '', ['treatment', 'note'], true)
        ));

        if (empty($relevant)) {
            $this->json(['ok' => false, 'error' => 'no_data']);
            return;
        }

        $lines = [];
        foreach ($relevant as $e) {
            $lines[] = sprintf(
                '%s | %s: %s',
                substr((string)($e['entry_date'] ?? ''), 0, 10),
                (string)($e['type'] ?? 'Eintrag'),
                trim((string)($e['title'] ?? '') . ' ' . strip_tags((string)($e['content'] ?? '')))
            );
        }

        $systemPrompt = 'Du bist eine fachliche Assistenz für Tierphysiotherapeuten/Tiertrainer. '
            . 'Fasse die letzten Timeline-Einträge eines Patienten in 1-2 kurzen, sachlichen Sätzen '
            . 'auf Deutsch zusammen (roter Faden, erkennbare Entwicklung). Nutze NUR die gegebenen '
            . 'Fakten, erfinde nichts. Keine Diagnose, keine Behandlungsempfehlung.';

        $userPrompt = sprintf(
            "Patient: %s\n\nLetzte Einträge (Datum | Typ: Inhalt):\n%s",
            (string)($patient['name'] ?? 'Patient'),
            implode("\n", $lines)
        );

        $insight = $this->aiService->generateText($systemPrompt, $userPrompt);

        if ($insight === null) {
            $this->json(['ok' => false, 'error' => 'ai_unavailable']);
            return;
        }

        $this->json(['ok' => true, 'insight' => $insight]);
    }

    public function wizard(array $params = []): void
    {
        $this->render('patients/wizard.twig', [
            'page_title' => 'Neuer Patient',
        ]);
    }

    public function globalSearch(array $params = []): void
    {
        $q       = trim($this->get('q', ''));
        $results = [];

        if (strlen($q) >= 2) {
            $qLower = strtolower($q);

            // Patients
            $patients = $this->patientService->getPaginated(1, 50, $q)['items'] ?? [];
            foreach (array_slice($patients, 0, 6) as $p) {
                $owner = $this->ownerService->findById((int)$p['owner_id']);
                $results[] = [
                    'type'       => 'patient',
                    'id'         => (int)$p['id'],
                    'name'       => $p['name'],
                    'sub'        => trim(($p['species'] ?? '') . ($p['breed'] ? ' · ' . $p['breed'] : ''))
                                    . ($owner ? ' — ' . $owner['first_name'] . ' ' . $owner['last_name'] : ''),
                    'status'     => $p['status'] ?? '',
                    'photo'      => $p['photo'] ?? null,
                ];
            }

            // Owners
            $owners = $this->ownerService->findAll();
            $ownerCount = 0;
            foreach ($owners as $o) {
                if ($ownerCount >= 4) break;
                $haystack = strtolower(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '') . ' ' . ($o['email'] ?? '') . ' ' . ($o['phone'] ?? ''));
                if (!str_contains($haystack, $qLower)) continue;
                $animals = $this->patientService->findByOwner((int)$o['id']);
                $results[] = [
                    'type'     => 'owner',
                    'id'       => (int)$o['id'],
                    'name'     => $o['first_name'] . ' ' . $o['last_name'],
                    'sub'      => $o['email'] ?? ($o['phone'] ?? ''),
                    'animals'  => array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name']], $animals),
                ];
                $ownerCount++;
            }
        }

        header('Content-Type: application/json');
        echo json_encode($results);
        exit;
    }

    public function ownerSearch(array $params = []): void
    {
        $q      = trim($this->get('q', ''));
        $owners = [];

        $allOwners = $this->ownerService->findAll();
        $needle    = strtolower($q);

        foreach ($allOwners as $o) {
            $matchesSearch = $needle === ''
                ? true
                : str_contains(strtolower(($o['first_name'] ?? '') . ' ' . ($o['last_name'] ?? '') . ' ' . ($o['email'] ?? '')), $needle);

            if (!$matchesSearch && strlen($needle) >= 2) {
                continue;
            }
            if (!$matchesSearch && $needle !== '') {
                continue;
            }

            $animals = $this->patientService->findByOwner((int)$o['id']);
            $o['animal_count'] = count($animals);
            $o['animals']      = array_map(fn($a) => [
                'id'      => $a['id'],
                'name'    => $a['name'],
                'species' => $a['species'] ?? '',
            ], $animals);
            $owners[] = $o;

            if ($needle === '' && count($owners) >= 25) {
                break;
            }
            if ($needle !== '' && strlen($needle) >= 2 && count($owners) >= 8) {
                break;
            }
        }

        header('Content-Type: application/json');
        echo json_encode($owners);
        exit;
    }

    public function wizardStore(array $params = []): void
    {
        $this->validateCsrf();

        $ownerMode = $this->post('owner_mode', 'existing'); // 'existing' | 'new'
        $ownerId   = 0;

        if ($ownerMode === 'new') {
            $ownerData = [
                'first_name' => $this->sanitize($this->post('owner_first_name', '')),
                'last_name'  => $this->sanitize($this->post('owner_last_name', '')),
                'email'      => $this->sanitize($this->post('owner_email', '')),
                'phone'      => $this->sanitize($this->post('owner_phone', '')),
                'birth_date' => $this->post('owner_birth_date', null) ?: null,
                'street'     => $this->sanitize($this->post('owner_street', '')),
                'zip'        => $this->sanitize($this->post('owner_zip', '')),
                'city'       => $this->sanitize($this->post('owner_city', '')),
                'notes'      => $this->post('owner_notes', ''),
            ];
            if (empty($ownerData['first_name']) || empty($ownerData['last_name'])) {
                $this->session->flash('error', 'Bitte Vor- und Nachname des Tierhalters angeben.');
                $this->redirect('/patienten/neu');
                return;
            }
            $ownerId = (int)$this->ownerService->create($ownerData);
            /* Datenschutz-Einwilligung vor Ort (Checkbox im Anlege-Formular) */
            if ($ownerId > 0 && $this->post('owner_gdpr_consent') === '1') {
                try {
                    $this->ownerService->setGdprConsent($ownerId, true);
                } catch (\Throwable $e) {
                    error_log('[PatientController] gdpr consent: ' . $e->getMessage());
                }
            }
        } else {
            $ownerId = (int)$this->post('owner_id', 0);
        }

        if (!$ownerId) {
            $this->session->flash('error', 'Bitte einen Tierhalter auswählen oder neu anlegen.');
            $this->redirect('/patienten/neu');
            return;
        }

        $weightRaw = $this->post('weight', '');
        $patientData = [
            'name'              => $this->sanitize($this->post('name', '')),
            'species'           => $this->sanitize($this->post('species', '')),
            'breed'             => $this->sanitize($this->post('breed', '')),
            'birth_date'        => $this->post('birth_date', null) ?: null,
            'gender'            => $this->sanitize($this->post('gender', '')),
            'color'             => $this->sanitize($this->post('color', '')),
            'chip_number'       => $this->sanitize($this->post('chip_number', '')),
            'weight'            => $weightRaw !== '' ? (float)$weightRaw : null,
            'passport_number'   => $this->sanitize($this->post('passport_number', '')),
            'insurance_type'    => $this->sanitize($this->post('insurance_type', '')),
            'insurance_company' => $this->sanitize($this->post('insurance_company', '')),
            'insurance_policy'  => $this->sanitize($this->post('insurance_policy', '')),
            'notes'             => $this->post('notes', ''),
            'status'            => 'aktiv',
            'owner_id'          => $ownerId,
        ];

        if (empty($patientData['name'])) {
            $this->session->flash('error', 'Bitte einen Namen für den Patienten angeben.');
            $this->redirect('/patienten/neu');
            return;
        }

        $patientId = (int)$this->patientService->create($patientData);

        // Foto-Upload nach Patient-Erstellung
        if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $destination = tenant_storage_path('patients/' . $patientId);
            if (!is_dir($destination)) {
                @mkdir($destination, 0755, true);
            }
            $filename = $this->uploadFile('photo', $destination, [
                'image/jpeg', 'image/png', 'image/gif', 'image/webp'
            ]);
            if ($filename !== false) {
                $this->patientService->update($patientId, ['photo' => $filename]);
            }
        }

        $this->session->flash('success', 'Patient "' . $patientData['name'] . '" wurde erfolgreich angelegt.');
        $this->redirect("/patienten/{$patientId}");
    }

    public function downloadPatientPdf(array $params = []): void
    {
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $owner    = $this->ownerService->findById((int)$patient['owner_id']);
        $timeline = array_filter(
            $this->patientService->getTimeline((int)$params['id']),
            fn($e) => ($e['type'] ?? '') !== 'payment'
        );

        $pdfBytes = $this->pdfService->generatePatientPdf($patient, $owner, array_values($timeline));

        $filename = 'Patientenakte_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $patient['name'] ?? 'Patient') . '_' . date('Y-m-d') . '.pdf';

        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: private, max-age=0');
        echo $pdfBytes;
        exit;
    }

    public function uploadDocument(array $params = []): void
    {
        $this->validateCsrf();
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $destination = tenant_storage_path('patients/' . $params['id'] . '/docs');
        $filename = $this->uploadFile('document', $destination);

        if ($filename === false) {
            $this->session->flash('error', $this->translator->trans('patients.upload_failed'));
        } else {
            $this->session->flash('success', $this->translator->trans('patients.uploaded'));
        }
        $this->redirect("/patienten/{$params['id']}");
    }

    public function downloadDocument(array $params = []): void
    {
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $file = basename($this->sanitize($params['file']));
        $pid  = (int)$params['id'];

        /* Primary location: docs/ (where uploadDocument() saves files).
           Legacy fallback: timeline/ (older uploads stored there). */
        $candidates = [
            tenant_storage_path('patients/' . $pid . '/docs/' . $file),
            tenant_storage_path('patients/' . $pid . '/timeline/' . $file),
            tenant_storage_path('patients/' . $pid . '/' . $file),
        ];

        $path = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate) && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if ($path === null) {
            /* For image requests serve a friendly paw placeholder instead of a broken icon. */
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'], true)) {
                $this->servePawPlaceholder();
            }
            error_log('[PatientController] Missing document: patients/' . $pid . '/docs/' . $file);
            $this->abort(404);
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);

        $isInline = str_starts_with($mimeType, 'image/')
            || str_starts_with($mimeType, 'video/')
            || $mimeType === 'application/pdf';

        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: ' . ($isInline ? 'inline' : 'attachment') . '; filename="' . $file . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    public function servePhoto(array $params = []): void
    {
        $file = basename($this->sanitize($params['file']));

        /* Check multiple locations: per-patient folder, flat patients dir, intake dir */
        $candidates = [
            tenant_storage_path('patients/' . (int)$params['id'] . '/' . $file),
            tenant_storage_path('patients/' . $file),
            tenant_storage_path('intake/' . $file),
        ];

        /* Check intake dir first for invite_ and intake_ prefixed files */
        if (str_starts_with($file, 'invite_') || str_starts_with($file, 'intake_')) {
            array_unshift($candidates, tenant_storage_path('intake/' . $file));
        }

        $path = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate) && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if ($path === null) {
            error_log('[PatientController] Missing photo: patients/' . (int)$params['id'] . '/' . $file);
            $this->servePawPlaceholder();
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);

        if (!str_starts_with($mimeType, 'image/')) {
            $this->abort(403);
        }

        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($path));
        /* private + no-transform: Patientenfotos dürfen nicht im (öffentlichen) Hostinger-CDN landen
           und nicht von dessen Bildoptimierung umgewandelt werden (sonst 422 „Invalid source image"). */
        header('Cache-Control: private, max-age=86400, no-transform');
        readfile($path);
        exit;
    }

    private function servePawPlaceholder(): never
    {
        $svg = PUBLIC_PATH . '/assets/img/placeholder-paw.svg';
        http_response_code(200);
        header('Content-Type: image/svg+xml');
        header('Cache-Control: private, max-age=300, no-transform');
        header('X-TheraPano-Media-Fallback: missing-file');
        if (file_exists($svg)) {
            header('Content-Length: ' . filesize($svg));
            readfile($svg);
        } else {
            $inline = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200"><rect width="200" height="200" rx="12" fill="#1e293b"/><ellipse cx="100" cy="118" rx="32" ry="26" fill="#334155"/><ellipse cx="68" cy="88" rx="14" ry="16" fill="#334155"/><ellipse cx="92" cy="76" rx="13" ry="15" fill="#334155"/><ellipse cx="116" cy="76" rx="13" ry="15" fill="#334155"/><ellipse cx="140" cy="88" rx="14" ry="16" fill="#334155"/><ellipse cx="100" cy="118" rx="32" ry="26" fill="none" stroke="#a78bfa" stroke-width="1.5" opacity="0.4"/><text x="100" y="162" text-anchor="middle" font-family="system-ui,sans-serif" font-size="11" fill="#64748b">Kein Bild</text></svg>';
            header('Content-Length: ' . strlen($inline));
            echo $inline;
        }
        exit;
    }

    public function downloadHomeworkPdf(array $params = []): void
    {
        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $owner    = $patient['owner_id'] ? $this->ownerService->findById((int)$patient['owner_id']) : null;
        $tasks    = $this->homeworkRepository->findPatientHomework((int)$params['id']);
        $meta     = $this->homeworkRepository->getPatientPlanMeta((int)$params['id']) ?? [];

        $plan = [
            'plan_date'          => date('Y-m-d'),
            'physio_principles'  => $meta['physiotherapeutische_grundsaetze'] ?? '',
            'short_term_goals'   => $meta['kurzfristige_ziele'] ?? '',
            'long_term_goals'    => $meta['langfristige_ziele'] ?? '',
            'therapy_means'      => $meta['therapiemittel'] ?? '',
            'general_notes'      => $meta['beachte_hinweise'] ?? '',
            'next_appointment'   => !empty($meta['wiedervorstellung_date'])
                ? date('d.m.Y', strtotime($meta['wiedervorstellung_date']))
                : '',
            'therapist_name'     => $meta['therapist_name'] ?? ($this->settingsRepository->get('company_name', '') ?: ''),
        ];

        $pdfBytes = $this->pdfService->generateHomeworkPdf($plan, $tasks, $owner, $patient);
        $filename = 'Hausaufgaben_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $patient['name'] ?? 'Patient') . '_' . date('Y-m-d') . '.pdf';

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: private, max-age=0');
        echo $pdfBytes;
        exit;
    }

    public function sendHomeworkEmail(array $params = []): void
    {
        $this->validateCsrf();

        $patient = $this->patientService->findById((int)$params['id']);
        if (!$patient) {
            $this->abort(404);
        }

        $owner = $patient['owner_id'] ? $this->ownerService->findById((int)$patient['owner_id']) : null;
        if (!$owner || empty($owner['email'])) {
            if ($this->isAjax()) { $this->json(['ok' => false, 'error' => 'Keine E-Mail-Adresse beim Tierhalter hinterlegt.'], 422); return; }
            $this->session->flash('error', 'Kein E-Mail-Adresse beim Tierhalter hinterlegt.');
            $this->redirect("/patienten/{$params['id']}?tab=hausaufgaben");
            return;
        }

        $tasks = $this->homeworkRepository->findPatientHomework((int)$params['id']);
        $meta  = $this->homeworkRepository->getPatientPlanMeta((int)$params['id']) ?? [];

        $plan = [
            'plan_date'          => date('Y-m-d'),
            'physio_principles'  => $meta['physiotherapeutische_grundsaetze'] ?? '',
            'short_term_goals'   => $meta['kurzfristige_ziele'] ?? '',
            'long_term_goals'    => $meta['langfristige_ziele'] ?? '',
            'therapy_means'      => $meta['therapiemittel'] ?? '',
            'general_notes'      => $meta['beachte_hinweise'] ?? '',
            'next_appointment'   => !empty($meta['wiedervorstellung_date'])
                ? date('d.m.Y', strtotime($meta['wiedervorstellung_date']))
                : '',
            'therapist_name'     => $meta['therapist_name'] ?? ($this->settingsRepository->get('company_name', '') ?: ''),
        ];

        $pdfBytes = $this->pdfService->generateHomeworkPdf($plan, $tasks, $owner, $patient);
        $sent     = $this->mailService->sendHomework($patient, $owner, $pdfBytes);

        if ($this->isAjax()) {
            $err = $sent ? '' : $this->mailService->getLastError();
            $this->json($sent
                ? ['ok' => true, 'message' => 'Hausaufgaben an ' . $owner['email'] . ' gesendet.']
                : ['ok' => false, 'error' => 'E-Mail konnte nicht gesendet werden.' . ($err ? ': ' . $err : '')]);
            return;
        }

        if ($sent) {
            $this->session->flash('success', 'Hausaufgaben erfolgreich per E-Mail gesendet.');
        } else {
            $err = $this->mailService->getLastError();
            $this->session->flash('error', 'E-Mail konnte nicht gesendet werden.' . ($err ? ': ' . $err : ''));
        }

        $this->redirect("/patienten/{$params['id']}?tab=hausaufgaben");
    }
}
