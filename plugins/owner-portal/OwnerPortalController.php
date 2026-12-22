<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\Database;
use App\Services\PdfService;
use App\Services\TimelineMediaService;
use App\Repositories\SettingsRepository;

class OwnerPortalController extends Controller
{
    private OwnerPortalRepository $repo;
    private MessagingRepository    $msgRepo;
    private PdfService $pdfService;
    private TimelineMediaService $mediaService;
    private SettingsRepository $settingsRepository;
    private Database $db;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        Database $db,
        PdfService $pdfService,
        SettingsRepository $settingsRepository,
        private readonly \App\Services\PushNotificationService $push
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->db                 = $db;
        $this->repo               = new OwnerPortalRepository($db);
        $this->msgRepo            = new MessagingRepository($db);
        $this->pdfService         = $pdfService;
        $this->mediaService       = new TimelineMediaService();
        $this->settingsRepository = $settingsRepository;
    }

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    private function portalUnread(int $ownerId): int
    {
        try { return $this->msgRepo->countUnreadForOwner($ownerId); } catch (\Throwable) { return 0; }
    }

    private function isHomeworkEnabled(): bool
    {
        return true;
    }

    /** Common template variables injected into every portal render call */
    private function portalBase(array $user): array
    {
        $ownerId = (int)$user['owner_id'];
        return [
            'portal_user'         => $user,
            'portal_unread_count' => $this->portalUnread($ownerId),
            'csrf_token'          => $this->session->generateCsrfToken(),
            'show_homework_nav'   => $this->isHomeworkEnabled(),
            /* Trainer-Tenant-Flag: aktiviert Kurse/Pakete-Navigation im Portal.
             * Lazily aus settings.practice_type gelesen — Fallback 'therapeut'. */
            'is_trainer_tenant'   => $this->isTrainerTenant(),
        ];
    }

    /**
     * True wenn der aktuelle Tenant eine Hundeschule ist. Cache wäre hier
     * overkill — wird nur einmal pro Request aus settings gezogen.
     */
    private function isTrainerTenant(): bool
    {
        try {
            $val = $this->db->safeFetchColumn(
                "SELECT `value` FROM `{$this->db->prefix('settings')}` WHERE `key` = ?",
                ['practice_type']
            );
            return strtolower(trim((string)($val ?? 'therapeut'))) === 'trainer';
        } catch (\Throwable) {
            return false;
        }
    }

    /* ── Auth guard helper ── */
    private function requireOwnerAuth(): array
    {
        $userId = $this->session->get('owner_portal_user_id');
        if (!$userId) {
            $this->redirect('/portal/login');
            exit;
        }
        $user = $this->repo->findUserById((int)$userId);
        if (!$user || !$user['is_active']) {
            $this->session->remove('owner_portal_user_id');
            $this->session->remove('owner_portal_owner_id');
            $this->redirect('/portal/login');
            exit;
        }
        return $user;
    }

    /* ── GET /portal/dashboard ── */
    public function dashboard(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];

        $pets         = $this->repo->getPetsByOwnerId($ownerId);
        $invoices     = $this->repo->getInvoicesByOwnerId($ownerId);
        $appointments = $this->repo->getAppointmentsByOwnerId($ownerId);

        $upcomingAppointments = array_filter($appointments, fn($a) => strtotime($a['start_at']) >= time());
        $openInvoices         = array_filter($invoices, fn($i) => in_array($i['status'], ['open', 'overdue'], true));

        $allExercises = [];
        if (!empty($pets)) {
            $petIds       = array_column($pets, 'id');
            $allExercises = $this->repo->getAllExercisesForPatients($petIds);
        }

        $homeworkPlans = $this->isHomeworkEnabled()
            ? $this->repo->getHomeworkPlansByOwner($ownerId)
            : [];

        /* ── TherapyCare Pro: collect TCP data across all pets ── */
        $tcpDashboard  = null;
        $progressChart = null;     /* Line chart: progress history (last 90 days) */
        try {
            if (!empty($pets) && class_exists('\Plugins\TherapyCarePro\TherapyCareRepository')) {
                $db      = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
                $tcpRepo = new \Plugins\TherapyCarePro\TherapyCareRepository($db);
                $tcpPets = [];

                $chartPets      = [];                                                    /* per-pet chart datasets */
                $dateFrom       = date('Y-m-d', strtotime('-90 days'));
                $dateTo         = date('Y-m-d');

                foreach ($pets as $pet) {
                    $petId      = (int)$pet['id'];
                    $visibility = $tcpRepo->getPortalVisibility($petId);
                    $hasAny     = $visibility['show_progress'] || $visibility['show_natural'] || $visibility['show_reports'];
                    if ($hasAny) {
                        $tcpPets[] = [
                            'pet'        => $pet,
                            'visibility' => $visibility,
                            'latest'     => $visibility['show_progress'] ? $tcpRepo->getLatestProgressForPatient($petId) : [],
                        ];
                    }

                    /* Build progress-history chart dataset if this pet has progress visible */
                    if (!empty($visibility['show_progress'])) {
                        $categories = $tcpRepo->getActiveProgressCategories();
                        $entries    = $tcpRepo->getProgressEntriesForPatient($petId, $dateFrom, $dateTo);
                        if (!empty($entries)) {
                            $chartPets[] = [
                                'pet_id'   => $petId,
                                'pet_name' => $pet['name'] ?? '',
                                'chart'    => $this->buildProgressChartData($categories, $entries),
                            ];
                        }
                    }
                }
                if (!empty($tcpPets))   { $tcpDashboard  = $tcpPets; }
                if (!empty($chartPets)) { $progressChart = $chartPets; }
            }
        } catch (\Throwable) {}

        /* ── Homework completion statistics (per plan) ── */
        $homeworkStats = null;
        try {
            if (!empty($homeworkPlans)) {
                $stats = [];
                foreach ($homeworkPlans as $plan) {
                    $pid    = (int)$plan['id'];
                    $tasks  = $this->repo->getTasksByPlan($pid);
                    $checks = $this->repo->getChecksForPlan($pid, $ownerId);

                    $total   = count($tasks);
                    if ($total === 0) { continue; }
                    $checked = 0;
                    foreach ($tasks as $task) {
                        if (!empty($checks[(int)$task['id']])) { $checked++; }
                    }
                    $pct = $total > 0 ? (int)round(($checked / $total) * 100) : 0;

                    $stats[] = [
                        'plan_id'      => $pid,
                        'plan_date'    => $plan['plan_date'] ?? '',
                        'patient_name' => $plan['patient_name'] ?? '',
                        'patient_id'   => (int)($plan['patient_id'] ?? 0),
                        'total'        => $total,
                        'checked'      => $checked,
                        'pct'          => $pct,
                    ];
                }
                if (!empty($stats)) { $homeworkStats = $stats; }
            }
        } catch (\Throwable) {}

        /* ── Letzte Aktivitäten des Besitzers ── */
        $recentActivity = [];
        try {
            $recentActivity = $this->repo->getRecentActivityForOwner($ownerId, 5);
        } catch (\Throwable) {}

        /* Hundeschule: Kurse, Training, Karten, Einwilligungen des Halters (nur Trainer-Tenants) */
        $ds = null;
        if ($this->isTrainerTenant()) {
            try {
                $ds = (new \App\Services\DogProfileService($this->db))->forOwner($ownerId);
            } catch (\Throwable) {
                $ds = null;
            }
        }

        $this->render('@owner-portal/owner_dashboard.twig', array_merge($this->portalBase($user), [
            'ds'                    => $ds,
            'page_title'            => $ds !== null ? 'Mein Hundeportal' : 'Mein Tierportal',
            'pets'                  => $pets,
            'upcoming_appointments' => array_values($upcomingAppointments),
            'open_invoices'         => array_values($openInvoices),
            'exercises'             => $allExercises,
            'homework_plans'        => $homeworkPlans,
            'show_homework'         => $this->isHomeworkEnabled(),
            'tcp_dashboard'         => $tcpDashboard,
            'progress_chart'        => $progressChart,
            'homework_stats'        => $homeworkStats,
            'recent_activity'       => $recentActivity,
        ]));
    }

    /**
     * Build Chart.js-ready line-chart dataset for a pet's progress entries.
     * Mirrors the structure used inside the TherapyCare Pro plugin so the
     * owner dashboard chart stays visually consistent with the detail page.
     */
    private function buildProgressChartData(array $categories, array $entries): array
    {
        $labels = [];
        $byDate = [];

        foreach ($entries as $e) {
            $date = substr((string)$e['entry_date'], 0, 10);
            if (!in_array($date, $labels, true)) { $labels[] = $date; }
            $byDate[(int)$e['category_id']][$date] = (int)$e['score'];
        }
        sort($labels);

        $datasets = [];
        foreach ($categories as $cat) {
            $catId = (int)$cat['id'];
            if (!isset($byDate[$catId])) { continue; }
            $points = [];
            foreach ($labels as $date) {
                $points[] = $byDate[$catId][$date] ?? null;
            }
            $datasets[] = [
                'label'           => $cat['name'],
                'data'            => $points,
                'borderColor'     => $cat['color'],
                'backgroundColor' => $cat['color'] . '33',
                'tension'         => 0.4,
                'spanGaps'        => true,
                'borderWidth'     => 2,
                'pointRadius'     => 3,
            ];
        }

        return ['labels' => $labels, 'datasets' => $datasets];
    }

    /* ── GET /portal/tiere ── */
    public function petList(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $pets    = $this->repo->getPetsByOwnerId($ownerId);

        $this->render('@owner-portal/owner_pet_list.twig', array_merge($this->portalBase($user), [
            'page_title' => 'Meine Tiere',
            'pets'       => $pets,
        ]));
    }

    /* ── GET /portal/tiere/{id} ── */
    public function petDetail(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) {
            $this->abort(404);
            return;
        }

        $timeline  = $this->repo->getPetTimeline($petId);
        $exercises = $this->repo->getExercisesByPatient($petId);

        $treatments = array_filter($timeline, fn($e) => $e['type'] === 'treatment');
        $notes      = array_filter($timeline, fn($e) => $e['type'] === 'note');
        $photos     = array_filter($timeline, fn($e) => $e['type'] === 'photo');
        $documents  = array_filter($timeline, fn($e) => $e['type'] === 'document');

        /* Timeline-Einträge mit MEHREREN Anhängen speichern `attachment` als
         * JSON-Array-String (siehe PatientController::addTimelineEntry), nicht
         * als einzelnen Dateinamen. Ohne diese Normalisierung landete der
         * JSON-String unverändert im Anhang-Link → petAttachment() bekam einen
         * unbrauchbaren "Dateinamen" wie ["a.jpg","b.pdf"] → 404. `files` liefert
         * pro Eintrag eine saubere Liste einzelner Dateinamen (deckt auch den
         * Legacy-Einzeldatei-String ab). */
        $photos    = array_map(fn($e) => $e + ['files' => $this->mediaService->normalizeAttachmentToMedia($e['attachment'] ?? null, $petId)], $photos);
        $documents = array_map(fn($e) => $e + ['files' => $this->mediaService->normalizeAttachmentToMedia($e['attachment'] ?? null, $petId)], $documents);

        /* ── TherapyCare Pro data (loaded only if plugin is active) ── */
        $tcpProgress = null;
        $tcpNatural  = null;
        $tcpReports  = null;
        $tcpFeedback = null;
        try {
            if (class_exists('\Plugins\TherapyCarePro\TherapyCareRepository')) {
                $db         = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
                $tcpRepo    = new \Plugins\TherapyCarePro\TherapyCareRepository($db);
                $visibility = $tcpRepo->getPortalVisibility($petId);

                if (!empty($visibility['show_progress'])) {
                    $tcpProgress = $tcpRepo->getLatestProgressForPatient($petId);
                }
                if (!empty($visibility['show_natural'])) {
                    $tcpNatural = $tcpRepo->getPublicNaturalEntriesForPatient($petId);
                }
                if (!empty($visibility['show_reports'])) {
                    $reports    = $tcpRepo->getTherapyReportsForPatient($petId);
                    $tcpReports = array_values(array_filter($reports, fn($r) => !empty($r['filename'])));
                }
                $tcpFeedback = $tcpRepo->getFeedbackForPatient($petId, 30);
            }
        } catch (\Throwable) {}

        /* ── Homework plans for this pet ── */
        $homeworkPlans = $this->repo->getHomeworkPlansByPatient($petId);
        $tasksByPlan   = [];
        $checksByPlan  = [];
        foreach ($homeworkPlans as $p) {
            $pid               = (int)$p['id'];
            $tasksByPlan[$pid]  = $this->repo->getTasksByPlan($pid);
            $checksByPlan[$pid] = $this->repo->getChecksForPlan($pid, $ownerId);
        }

        /* ── Befundbögen for this pet (non-draft) ──
         * Tiertherapeutische Inhalte — bei Trainer-/Hundeschul-Tenants gar nicht
         * laden, damit der Befundbögen-Tab im Portal nicht erscheint. */
        $befunde = [];
        if (!$this->isTrainerTenant()) {
            try {
                $db = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
                $stmt = $db->query(
                    "SELECT b.*, u.name AS ersteller_name
                     FROM `{$this->t('befundboegen')}` b
                     LEFT JOIN `{$this->t('users')}` u ON u.id = b.created_by
                     WHERE b.patient_id = ? AND b.status != 'entwurf'
                     ORDER BY b.datum DESC",
                    [$petId]
                );
                $befunde = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable) {}
        }

        /* Hundeschule: Kurse, Training, Karten dieses Hundes (nur Trainer-Tenants);
           therapeutische Inhalte (Naturheilkunde, Therapieberichte) dort ausblenden */
        $dsDog = null;
        if ($this->isTrainerTenant()) {
            $tcpNatural = null;
            $tcpReports = null;
            try {
                $dsDog = (new \App\Services\DogProfileService($this->db))->forDog($petId);
            } catch (\Throwable) {
                $dsDog = null;
            }
        }

        $this->render('@owner-portal/owner_pet_detail.twig', array_merge($this->portalBase($user), [
            'ds_dog'         => $dsDog,
            'page_title'     => $pet['name'],
            'pet'            => $pet,
            'flash_success'  => $this->session->getFlash('success'),
            'treatments'     => array_values($treatments),
            'notes'          => array_values($notes),
            'photos'         => array_values($photos),
            'documents'      => array_values($documents),
            'exercises'      => $exercises,
            'show_homework'  => $this->isHomeworkEnabled(),
            'homework_plans' => $homeworkPlans,
            'tasks_by_plan'  => $tasksByPlan,
            'checks_by_plan' => $checksByPlan,
            'befunde'        => $befunde,
            'tcp_progress'   => $tcpProgress,
            'tcp_natural'    => $tcpNatural,
            'tcp_reports'    => $tcpReports,
            'tcp_feedback'   => $tcpFeedback,
        ]));
    }

    /* ── GET /portal/rechnungen ── */
    public function invoices(array $params = []): void
    {
        $user     = $this->requireOwnerAuth();
        $ownerId  = (int)$user['owner_id'];
        $invoices = $this->repo->getInvoicesByOwnerId($ownerId);

        $pay = $this->payments();
        $this->render('@owner-portal/owner_invoices.twig', array_merge($this->portalBase($user), [
            'page_title'   => 'Meine Rechnungen',
            'invoices'     => $invoices,
            'pay_enabled'  => $pay ? $pay->anyEnabled() : false,
        ]));
    }

    /* ══ Online-Zahlung ══════════════════════════════════════════════════ */

    private function payments(): ?\App\Services\OnlinePaymentService
    {
        try {
            return \App\Core\Application::getInstance()->getContainer()->get(\App\Services\OnlinePaymentService::class);
        } catch (\Throwable $e) {
            error_log('[Portal payments] ' . $e->getMessage());
            return null;
        }
    }

    /** Basis-URL für Rücksprünge – nur bekannte Domains (kein Host-Header-Vertrauen). */
    private function portalBaseUrl(): string
    {
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        return in_array($host, ['portal.therapano.de', 'app.therapano.de'], true) ? 'https://' . $host : 'https://portal.therapano.de';
    }

    /* ── GET /portal/rechnungen/{id}/bezahlen ── */
    public function invoicePay(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $invoice = $this->repo->getInvoiceByIdAndOwner((int)($params['id'] ?? 0), (int)$user['owner_id']);
        if (!$invoice) { $this->abort(404); return; }
        $pay = $this->payments();
        if (!$pay) { $this->abort(500); return; }

        $cfg     = $pay->config();
        $amount  = round((float)$invoice['total_gross'], 2);
        $ref     = 'Rechnung ' . $invoice['invoice_number'];
        $qr      = $cfg['transfer'] ? $pay::qrSvg($pay::epcPayload($cfg['recipient'], $cfg['iban'], $cfg['bic'], $amount, $ref)) : '';

        $this->render('@owner-portal/owner_invoice_pay.twig', array_merge($this->portalBase($user), [
            'page_title' => 'Rechnung bezahlen',
            'invoice'    => $invoice,
            'payable'    => $pay::isPayable($invoice),
            'cfg'        => $cfg,
            'amount'     => $amount,
            'reference'  => $ref,
            'qr_svg'     => $qr,
            'paypal_url' => $cfg['paypal'] ? $pay::paypalUrl($cfg['paypal'], $amount) : null,
            'iban_fmt'   => trim(chunk_split($cfg['iban'], 4, ' ')),
            'result'     => (string)($_GET['ergebnis'] ?? ''),
        ]));
    }

    /* ── POST /portal/rechnungen/{id}/bezahlen/karte ── */
    public function invoicePayStripe(array $params = []): void
    {
        $user = $this->requireOwnerAuth();
        $this->validateCsrf();
        $id      = (int)($params['id'] ?? 0);
        $invoice = $this->repo->getInvoiceByIdAndOwner($id, (int)$user['owner_id']);
        $pay     = $this->payments();
        if (!$invoice || !$pay) { $this->abort(404); return; }

        $base = $this->portalBaseUrl();
        $url  = $pay->createStripeCheckout(
            $invoice,
            (string)($user['email'] ?? ''),
            $base . '/portal/rechnungen/' . $id . '/bezahlt?session_id={CHECKOUT_SESSION_ID}',
            $base . '/portal/rechnungen/' . $id . '/bezahlen?ergebnis=abgebrochen'
        );
        if (!$url) {
            $this->redirect('/portal/rechnungen/' . $id . '/bezahlen?ergebnis=fehler');
            return;
        }
        header('Location: ' . $url, true, 303);
        exit;
    }

    /* ── GET /portal/rechnungen/{id}/bezahlt?session_id= ── */
    public function invoicePaid(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $id      = (int)($params['id'] ?? 0);
        $invoice = $this->repo->getInvoiceByIdAndOwner($id, (int)$user['owner_id']);
        $pay     = $this->payments();
        if (!$invoice || !$pay) { $this->abort(404); return; }
        $state = $pay->verifyStripeSession((string)($_GET['session_id'] ?? ''), $id);
        $this->redirect('/portal/rechnungen/' . $id . '/bezahlen?ergebnis=' . ($state === 'paid' ? 'bezahlt' : 'pruefung'));
    }

    /* ── GET /portal/rechnungen/{id}/pdf ── */
    public function invoicePdf(array $params = []): void
    {
        $user      = $this->requireOwnerAuth();
        $ownerId   = (int)$user['owner_id'];
        $invoiceId = (int)($params['id'] ?? 0);

        $invoice = $this->repo->getInvoiceByIdAndOwner($invoiceId, $ownerId);
        if (!$invoice) {
            $this->abort(403);
            return;
        }

        /* Generate PDF directly — do NOT redirect to the admin route */
        $db        = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
        $posStmt   = $db->query("SELECT * FROM `{$this->t('invoice_positions')}` WHERE invoice_id = ? ORDER BY sort_order ASC", [$invoiceId]);
        $positions = $posStmt->fetchAll(\PDO::FETCH_ASSOC);

        $ownerStmt = $db->query("SELECT * FROM `{$this->t('owners')}` WHERE id = ? LIMIT 1", [$ownerId]);
        $owner     = $ownerStmt->fetch(\PDO::FETCH_ASSOC) ?: null;

        $patient = null;
        if (!empty($invoice['patient_id'])) {
            $patStmt = $db->query("SELECT * FROM `{$this->t('patients')}` WHERE id = ? LIMIT 1", [(int)$invoice['patient_id']]);
            $patient = $patStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        }

        $pdf = $this->pdfService->generateInvoicePdf($invoice, $positions, $owner, $patient);

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="Rechnung-' . htmlspecialchars($invoice['invoice_number'], ENT_QUOTES, 'UTF-8') . '.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf;
        exit;
    }

    /* ── GET /portal/termine ── */
    public function appointments(array $params = []): void
    {
        $user         = $this->requireOwnerAuth();
        $ownerId      = (int)$user['owner_id'];
        $appointments = $this->repo->getAppointmentsByOwnerId($ownerId);

        $upcoming = array_values(array_filter($appointments, fn($a) => strtotime($a['start_at']) >= time()));
        $past     = array_values(array_filter($appointments, fn($a) => strtotime($a['start_at']) < time()));

        $this->render('@owner-portal/owner_appointments.twig', array_merge($this->portalBase($user), [
            'page_title' => 'Meine Termine',
            'upcoming'   => $upcoming,
            'past'       => $past,
        ]));
    }

    /* ── GET /portal/tiere/{id}/foto/{file} ── */
    public function petPhoto(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        /* Security: verify this pet belongs to this owner */
        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) { $this->abort(403); return; }

        $file = basename($params['file'] ?? '');
        if (!$file) { $this->abort(404); return; }

        $candidates = [
            tenant_storage_path('patients/' . $petId . '/' . $file),
            tenant_storage_path('patients/' . $file),
        ];

        $path = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate) && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if ($path === null) { $this->abort(404); return; }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);
        if (!str_starts_with($mimeType, 'image/')) { $this->abort(403); return; }

        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400, no-transform'); // nie öffentlich im CDN zwischenspeichern
        readfile($path);
        exit;
    }

    /* ── GET /portal/tiere/{id}/anhang/{file} ──
     * Liefert Timeline-Anhänge (Dokumente + Fotos) aus, die per
     * PatientController::uploadAttachment() unter patients/{id}/timeline/
     * gespeichert wurden. owner_pet_detail.twig verlinkte diese bisher direkt
     * auf /uploads/{filename} — ein öffentlicher Webroot-Pfad, unter dem die
     * Dateien nie lagen (sie liegen im tenant-isolierten Storage) → immer 404.
     * Diese Route serviert sie analog zu petPhoto(): Portal-Auth + Ownership-
     * Check, dann kandidatenbasierte Pfadauflösung im Tenant-Storage. */
    public function petAttachment(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        /* Security: verify this pet belongs to this owner */
        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) { $this->abort(403); return; }

        $file = basename($params['file'] ?? '');
        if (!$file) { $this->abort(404); return; }

        /* Primary location: timeline/ (uploadAttachment()). Legacy fallbacks
         * spiegeln PatientController::downloadDocument(). */
        $candidates = [
            tenant_storage_path('patients/' . $petId . '/timeline/' . $file),
            tenant_storage_path('patients/' . $petId . '/docs/' . $file),
            tenant_storage_path('patients/' . $petId . '/' . $file),
        ];

        $path = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate) && is_file($candidate)) {
                $path = $candidate;
                break;
            }
        }

        if ($path === null) { $this->abort(404); return; }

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

    /* ── GET /portal/tiere/{id}/bearbeiten ── */
    public function petEdit(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) { $this->abort(404); return; }

        $this->render('@owner-portal/owner_pet_edit.twig', array_merge($this->portalBase($user), [
            'page_title' => $pet['name'] . ' bearbeiten',
            'pet'        => $pet,
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]));
    }

    /* ── POST /portal/tiere/{id}/bearbeiten ── */
    public function petEditSave(array $params = []): void
    {
        $this->validateCsrf();
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) { $this->abort(404); return; }

        $in = [];
        foreach (OwnerSelfService::PET_FIELDS as $f) {
            $in[$f] = (string)$this->post($f, '');
        }
        $self = new OwnerSelfService($this->db, $this->push);
        $res  = $self->validatePet($in);
        if (isset($res['error'])) {
            $this->session->flash('error', $res['error']);
            $this->redirect('/portal/tiere/' . $petId . '/bearbeiten');
            return;
        }

        $self->updatePet($petId, $res['data']);

        /* Photo upload */
        if (!empty($_FILES['photo']['name'])) {
            $up = $self->storePetPhoto($petId, $_FILES['photo'], (int)$this->config->get('storage.max_size', 10485760));
            if (!$up['ok']) {
                $this->session->flash('error', 'Daten gespeichert, aber: ' . $up['error']);
                $this->redirect('/portal/tiere/' . $petId . '/bearbeiten');
                return;
            }
        }

        $this->session->flash('success', 'Änderungen gespeichert.');
        $this->redirect('/portal/tiere/' . $petId);
    }

    /* ── POST /portal/tiere/{id}/verstorben ── */
    public function petDeceased(array $params = []): void
    {
        $this->validateCsrf();
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) { $this->abort(404); return; }

        $res = (new OwnerSelfService($this->db, $this->push))->markDeceased(
            $user, $pet, trim((string)$this->post('deceased_date', '')), (string)$this->post('note', '')
        );
        if (!$res['ok']) {
            $this->session->flash('error', $res['error']);
            $this->redirect('/portal/tiere/' . $petId . '/bearbeiten');
            return;
        }
        $this->session->flash('success', 'Es tut uns sehr leid. Ihre Praxis wurde informiert.');
        $this->redirect('/portal/tiere/' . $petId);
    }

    /* ── GET /portal/profil ── */
    public function profile(array $params = []): void
    {
        $user = $this->requireOwnerAuth();
        $self = new OwnerSelfService($this->db, $this->push);
        $this->render('@owner-portal/owner_profile.twig', array_merge($this->portalBase($user), [
            'page_title' => 'Mein Profil',
            'contact'    => $self->ownerData((int)$user['owner_id']),
            'login_email'=> $user['email'] ?? '',
            'consents'   => $self->consents((int)$user['owner_id']),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]));
    }

    /* ── POST /portal/profil ── */
    public function profileSave(array $params = []): void
    {
        $this->validateCsrf();
        $user = $this->requireOwnerAuth();
        $in   = [];
        foreach (OwnerSelfService::OWNER_FIELDS as $f) {
            $in[$f] = (string)$this->post($f, '');
        }
        $res = (new OwnerSelfService($this->db, $this->push))->updateOwner((int)$user['owner_id'], $in);
        if ($res['ok']) {
            $this->session->flash('success', $res['changed'] ? 'Ihre Daten wurden gespeichert. Die Praxis sieht die Änderung sofort.' : 'Es gab keine Änderungen.');
        } else {
            $this->session->flash('error', $res['error']);
        }
        $this->redirect('/portal/profil');
    }

    /* ── GET /portal/tiere/{id}/uebungen ── */
    public function exercises(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) {
            $this->abort(404);
            return;
        }

        $exercises = $this->repo->getExercisesByPatient($petId);

        $this->render('@owner-portal/owner_exercises.twig', array_merge($this->portalBase($user), [
            'page_title' => 'Übungen – ' . $pet['name'],
            'pet'        => $pet,
            'exercises'  => $exercises,
        ]));
    }

    /* ── GET /portal/tiere/{id}/hausaufgaben/{plan_id}/pdf ── */
    public function homeworkPdf(array $params = []): void
    {
        if (!$this->isHomeworkEnabled()) { $this->abort(403); return; }
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);
        $planId  = (int)($params['plan_id'] ?? 0);

        $pet  = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        $plan = $this->repo->getHomeworkPlanById($planId);

        if (!$pet || !$plan || (int)$plan['owner_id'] !== $ownerId) {
            $this->abort(403);
            return;
        }

        $tasks   = $this->repo->getTasksByPlan($planId);
        $db      = \App\Core\Application::getInstance()->getContainer()->get(Database::class);
        $ownerStmt = $db->query("SELECT * FROM `{$this->t('owners')}` WHERE id = ? LIMIT 1", [$ownerId]);
        $owner   = $ownerStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
        $patient = $pet;

        $pdfContent = $this->pdfService->generateHomeworkPdf($plan, $tasks, $owner, $patient);
        $filename   = 'Hausaufgaben-' . ($pet['name'] ?? 'Plan') . '-' . date('Y-m-d', strtotime($plan['plan_date'])) . '.pdf';

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfContent));
        echo $pdfContent;
        exit;
    }

    /* ── GET /portal/hausaufgaben ── */
    public function homeworkOverview(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        if (!$this->isHomeworkEnabled()) { $this->abort(403); return; }
        $ownerId = (int)$user['owner_id'];

        $plans = $this->repo->getHomeworkPlansByOwner($ownerId);

        $tasksByPlan  = [];
        $checksByPlan = [];
        foreach ($plans as $p) {
            $pid                  = (int)$p['id'];
            $tasksByPlan[$pid]    = $this->repo->getTasksByPlan($pid);
            $checksByPlan[$pid]   = $this->repo->getChecksForPlan($pid, $ownerId);
        }

        $this->render('@owner-portal/owner_homework_overview.twig', array_merge($this->portalBase($user), [
            'page_title'     => 'Meine Hausaufgaben',
            'active_nav'     => 'hausaufgaben',
            'plans'          => $plans,
            'tasks_by_plan'  => $tasksByPlan,
            'checks_by_plan' => $checksByPlan,
        ]));
    }

    /* ── GET /portal/tiere/{id}/hausaufgaben ── */
    public function homework(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        if (!$this->isHomeworkEnabled()) { $this->abort(403); return; }
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);

        $pet = $this->repo->getPetByIdAndOwner($petId, $ownerId);
        if (!$pet) {
            $this->abort(404);
            return;
        }

        $plans = $this->repo->getHomeworkPlansByPatient($petId);

        $tasksByPlan  = [];
        $checksByPlan = [];
        foreach ($plans as $p) {
            $pid                  = (int)$p['id'];
            $tasksByPlan[$pid]    = $this->repo->getTasksByPlan($pid);
            $checksByPlan[$pid]   = $this->repo->getChecksForPlan($pid, $ownerId);
        }

        $this->render('@owner-portal/owner_homework.twig', array_merge($this->portalBase($user), [
            'page_title'     => 'Hausaufgaben – ' . $pet['name'],
            'pet'            => $pet,
            'plans'          => $plans,
            'tasks_by_plan'  => $tasksByPlan,
            'checks_by_plan' => $checksByPlan,
        ]));
    }

    /* ── POST /api/portal/hausaufgaben/{plan_id}/aufgabe/{task_id}/abhaken ── */
    public function homeworkTaskToggle(array $params = []): void
    {
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $planId  = (int)($params['plan_id'] ?? 0);
        $taskId  = (int)($params['task_id'] ?? 0);

        $body    = json_decode(file_get_contents('php://input'), true) ?? [];
        $checked = (bool)($body['checked'] ?? false);

        /* Security: plan must belong to this owner */
        $plan = $this->repo->getHomeworkPlanById($planId);
        if (!$plan || (int)$plan['owner_id'] !== $ownerId) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Kein Zugriff']);
            exit;
        }

        $this->repo->setTaskCheck($taskId, $planId, $ownerId, $checked);

        /* ── Write notification only when checking (not unchecking) ── */
        if ($checked) {
            /* Fetch task title */
            $tasks     = $this->repo->getTasksByPlan($planId);
            $taskTitle = '';
            foreach ($tasks as $t) {
                if ((int)$t['id'] === $taskId) { $taskTitle = $t['title']; break; }
            }

            /* Owner name */
            $ownerRow  = $this->repo->getOwnerWithPetByOwnerId($ownerId);
            $ownerName = $ownerRow
                ? trim(($ownerRow['first_name'] ?? '') . ' ' . ($ownerRow['last_name'] ?? ''))
                : 'Besitzer';

            /* Pet name */
            $patientId = (int)$plan['patient_id'];
            $petName   = $this->repo->getPatientNameById($patientId);

            $this->repo->createCheckNotification([
                'owner_id'   => $ownerId,
                'patient_id' => $patientId,
                'task_id'    => $taskId,
                'plan_id'    => $planId,
                'task_title' => $taskTitle ?: 'Aufgabe',
                'owner_name' => $ownerName,
                'pet_name'   => $petName,
                'type'       => 'homework',
                'checked'    => true,
            ]);

            /* Push an alle Therapeuten/Trainer: Besitzer hat Aufgabe abgehakt */
            try {
                $this->push->notifyAllTherapists(
                    0,
                    'homework_completed',
                    sprintf(
                        '%s hat "%s" für %s erledigt',
                        $ownerName,
                        $taskTitle ?: 'eine Aufgabe',
                        $petName ?: 'das Tier'
                    ),
                    ['screen' => 'patient', 'patient_id' => $patientId],
                    'homework',
                    $planId
                );
            } catch (\Throwable) {}
        }

        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'checked' => $checked]);
        exit;
    }
}
