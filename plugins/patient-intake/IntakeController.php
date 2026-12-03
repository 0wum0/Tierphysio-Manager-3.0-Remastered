<?php

declare(strict_types=1);

namespace Plugins\PatientIntake;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\Database;
use App\Repositories\SettingsRepository;

class IntakeController extends Controller
{
    private IntakeRepository $repo;
    private IntakeMailService $mailer;
    private SettingsRepository $settingsRepository;
    private IntakeFormRepository $forms;
    private Database $dbConn;
    /** Anliegen-Pflichtfeld nur beim Standard-Bogen (andere Bögen definieren Pflichtfragen selbst). */
    private bool $reasonRequired = true;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        Database $db,
        SettingsRepository $settingsRepository
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->repo   = new IntakeRepository($db);
        $this->mailer = new IntakeMailService($settingsRepository);
        $this->settingsRepository = $settingsRepository;
        $this->dbConn = $db;
        $this->forms  = new IntakeFormRepository($db);
    }

    /* ─────────────────────────────────────────────────────────
       PUBLIC: Multi-Step Wizard (no auth)
    ───────────────────────────────────────────────────────── */

    /* Versionen der rechtlichen Texte — bei inhaltlicher Änderung erhöhen (Nachweis pro Anmeldung). */
    private const PRIVACY_VERSION  = '2026-12';
    private const CONTRACT_VERSION = '2026-12';

    /** Platzhalter für den Behandlungsvertrag (Praxisname, Absagefrist, Ausfallhonorar-Quote). */
    private function contractVars(): array
    {
        $hours   = max(1, (int)$this->settingsRepository->get('contract_cancellation_hours', '24'));
        $percent = (int)$this->settingsRepository->get('contract_no_show_percent', '50');
        $percent = max(0, min(100, $percent));
        return [
            'contract_company'  => (string)$this->settingsRepository->get('company_name', 'die Praxis'),
            'contract_hours'    => $hours,
            'contract_percent'  => $percent,
            'contract_version'  => self::CONTRACT_VERSION,
        ];
    }

    public function form(array $params = []): void
    {
        $slug = (string)($params['slug'] ?? '');

        /* Ohne Slug ist der Tenant mehrdeutig (app.therapano.de wird von
         * allen Praxen/Trainern geteilt). Wir zeigen eine Landing-Seite,
         * die erklärt dass der persönliche Praxis-Link benötigt wird. */
        if ($slug === '') {
            $this->renderPublic('@patient-intake/missing_slug.twig', [
                'page_title' => 'Anmeldung',
            ]);
            return;
        }

        if (!$this->applyTenantContextFromSlug($slug)) {
            $this->renderPublic('@patient-intake/invalid_slug.twig', [
                'page_title' => 'Anmeldelink ungültig',
            ]);
            return;
        }

        /* Einladungslink: /anmeldung/{slug}?invite={token} → gleicher voller Anmeldebogen, vorausgefüllt */
        $invite      = null;
        $inviteToken = trim((string)($_GET['invite'] ?? ''));
        if ($inviteToken !== '') {
            $row = $this->findOpenInvite($inviteToken);
            if (!$row || ($row['status'] ?? '') === 'abgelaufen' || (!empty($row['expires_at']) && strtotime((string)$row['expires_at']) < time())) {
                $this->renderPublic('@patient-invite/invalid.twig', ['page_title' => 'Link ungültig', 'invite' => $row ?: null]);
                return;
            }
            if (($row['status'] ?? '') === 'angenommen') {
                $this->renderPublic('@patient-invite/already_used.twig', ['page_title' => 'Bereits registriert']);
                return;
            }
            $invite = $row;
        }

        $this->ensureMigrations();
        $formDef = $this->resolveForm(trim((string)($_GET['bogen'] ?? '')));

        $this->renderPublic('@patient-intake/form.twig', array_merge([
            'page_title'     => 'Patientenanmeldung',
            'intake_slug'    => $slug,
            'invite'         => $invite,
            'invite_token'   => $invite ? $inviteToken : '',
            'form_key'       => $formDef['key'],
            'anamnese_title' => $formDef['title'],
            'anamnese_schema'=> $formDef['schema'],
        ], $this->contractVars()));
    }

    public function submit(array $params = []): void
    {
        $slug = (string)($params['slug'] ?? '');

        if ($slug === '' || !$this->applyTenantContextFromSlug($slug)) {
            header('Content-Type: application/json');
            http_response_code(404);
            echo json_encode(['ok' => false, 'errors' => ['Anmeldelink ungültig.']]);
            exit;
        }

        /* Basic honeypot spam protection */
        if (!empty($_POST['website'])) {
            $this->redirect('/anmeldung/' . rawurlencode($slug) . '/danke');
            return;
        }

        /* CSRF validation */
        $csrfToken = $_POST['_csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($csrfToken)) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['ok' => false, 'errors' => ['Ungültige Anfrage. Bitte Seite neu laden.']]);
            exit;
        }

        /* IP-based rate limiting: max 5 submissions per 10 minutes */
        $ip      = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $rateKey = 'intake_rate_' . md5($ip);
        $window  = 600;
        $limit   = 5;
        $now     = time();
        $history = $_SESSION[$rateKey] ?? [];
        $history = array_filter($history, fn(int $t) => $now - $t < $window);
        if (count($history) >= $limit) {
            header('Content-Type: application/json');
            http_response_code(429);
            echo json_encode(['ok' => false, 'errors' => ['Zu viele Anfragen. Bitte warten Sie einige Minuten.']]);
            exit;
        }
        $history[] = $now;
        $_SESSION[$rateKey] = array_values($history);

        /* DSGVO-Pflicht-Haken: ohne aktives Häkchen keine Anmeldung */
        if ((string)($_POST['consent'] ?? '') !== '1') {
            header('Content-Type: application/json');
            echo json_encode([
                'ok'     => false,
                'errors' => ['Bitte bestätigen Sie die Datenschutzerklärung, um die Anmeldung abzuschließen.'],
            ]);
            exit;
        }

        /* Behandlungsvertrag: ebenfalls Pflicht-Haken (separat vom Datenschutz) */
        if ((string)($_POST['contract_accepted'] ?? '') !== '1') {
            header('Content-Type: application/json');
            echo json_encode([
                'ok'     => false,
                'errors' => ['Bitte bestätigen Sie den Behandlungsvertrag, um die Anmeldung abzuschließen.'],
            ]);
            exit;
        }

        $this->ensureMigrations();
        $formDef = $this->resolveForm(trim((string)($_POST['form_key'] ?? '')));
        $answers = []; $answerErrors = []; $schemaReason = '';
        if ($formDef['schema'] !== null) {
            [$answers, $answerErrors, $schemaReason] = $this->collectAnswers($formDef['schema']);
        }
        $this->reasonRequired = ($formDef['schema'] === null);

        $ownerData = $this->buildOwnerData();
        $dogs      = $this->collectDogs();
        $errors    = array_merge($this->validateOwnerAndDogs($ownerData, $dogs), $answerErrors);

        if (!empty($errors)) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'errors' => $errors]);
            exit;
        }

        /* Pro Hund eine Submission-Zeile anlegen — Owner-Daten werden
         * auf jeder Zeile dupliziert, damit Admin-Inbox & Accept/Reject
         * pro Hund unverändert funktionieren. Reason & appointment_wish
         * gehören zur Anmeldung insgesamt und werden ebenfalls gespiegelt. */
        $reason          = $formDef['schema'] !== null
            ? ($schemaReason !== '' ? $schemaReason : $formDef['title'])
            : $this->sanitize($this->post('reason', ''));
        $appointmentWish = $this->sanitize($this->post('appointment_wish', ''));
        $notes           = $this->sanitize($this->post('notes', ''));
        $ip              = $_SERVER['REMOTE_ADDR'] ?? '';
        $now             = date('Y-m-d H:i:s');

        $ids = [];
        foreach ($dogs as $idx => $dog) {
            $photoFile = $this->handleDogPhotoUpload($idx);

            $row = array_merge($ownerData, [
                'patient_name'       => $dog['name'],
                'patient_species'    => $dog['species'] ?: 'Hund',
                'patient_breed'      => $dog['breed'],
                'patient_gender'     => $dog['gender'],
                'patient_birth_date' => $dog['birth_date'] ?: null,
                'patient_color'      => $dog['color'],
                'patient_chip'       => $dog['chip'],
                'patient_photo'      => $photoFile,
                'reason'             => $reason,
                'appointment_wish'   => $appointmentWish,
                'notes'              => $notes,
                'health_conditions'  => $this->sanitize($this->post('health_conditions', '')),
                'medication'         => $this->sanitize($this->post('medication', '')),
                'allergies'          => $this->sanitize($this->post('allergies', '')),
                'surgeries'          => $this->sanitize($this->post('surgeries', '')),
                'vet_name'           => $this->sanitize($this->post('vet_name', '')),
                'privacy_accepted_at'  => $now,
                'privacy_version'      => self::PRIVACY_VERSION,
                'contract_accepted_at' => $now,
                'contract_version'     => self::CONTRACT_VERSION,
                'status'             => 'neu',
                'ip_address'         => $ip,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
            if ($formDef['schema'] !== null) {
                $row['form_key']     = $formDef['key'];
                $row['form_title']   = mb_substr($formDef['title'], 0, 150);
                $row['answers_json'] = json_encode($answers, JSON_UNESCAPED_UNICODE);
            }

            $ids[] = $this->repo->create($row);
        }

        /* Fire-and-forget Notifications pro Anmeldung — für Mails reicht
         * die erste Zeile, da Owner identisch ist. Admin bekommt weiter
         * eine Mail pro Hund, damit die Badge-Zählung stimmt. */
        foreach ($ids as $id) {
            $submission = $this->repo->findById($id);
            if ($submission) {
                try { $this->mailer->sendNewSubmissionNotification($submission); } catch (\Throwable) {}
            }
        }
        $firstSubmission = $this->repo->findById($ids[0] ?? 0);
        if ($firstSubmission) {
            try { $this->mailer->sendOwnerConfirmation($firstSubmission); } catch (\Throwable) {}
        }

        /* Einladung einlösen: Link ist danach verbraucht. Die Anmeldung selbst liegt wie gewohnt
           unter „Eingangsmeldungen" zur Prüfung/Übernahme. */
        $inviteToken = trim((string)($_POST['invite_token'] ?? ''));
        if ($inviteToken !== '') {
            $inv = $this->findOpenInvite($inviteToken);
            if ($inv && ($inv['status'] ?? '') === 'offen') {
                try {
                    $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
                    $db->execute("UPDATE `{$db->prefix('patient_invite_tokens')}` SET status = 'angenommen', accepted_at = NOW() WHERE token = ? AND status = 'offen'", [$inviteToken]);
                } catch (\Throwable $e) {
                    error_log('[PatientIntake] invite redeem failed: ' . $e->getMessage());
                }
            }
        }

        header('Content-Type: application/json');
        echo json_encode([
            'ok'       => true,
            'ids'      => $ids,
            'count'    => count($ids),
            'redirect' => '/anmeldung/' . rawurlencode($slug) . '/danke',
        ]);
        exit;
    }

    public function thankYou(array $params = []): void
    {
        $slug = (string)($params['slug'] ?? '');
        if ($slug !== '') {
            $this->applyTenantContextFromSlug($slug);
        }

        $this->renderPublic('@patient-intake/thankyou.twig', [
            'page_title'  => 'Anmeldung erhalten',
            'intake_slug' => $slug,
        ]);
    }

    /* ─────────────────────────────────────────────────────────
       ADMIN: Eingangsmeldungen
    ───────────────────────────────────────────────────────── */

    public function inbox(array $params = []): void
    {
        $status = $this->get('status', '');
        $page   = max(1, (int)$this->get('page', 1));

        $result = $this->repo->getPaginated($page, 15, $status);

        $counts = [
            'neu'           => $this->repo->countByStatus('neu'),
            'in_bearbeitung'=> $this->repo->countByStatus('in_bearbeitung'),
            'uebernommen'   => $this->repo->countByStatus('uebernommen'),
            'abgelehnt'     => $this->repo->countByStatus('abgelehnt'),
        ];

        $tenantSlug = $this->currentTenantSlug();
        $appUrl     = rtrim((string)($_ENV['APP_URL'] ?? ''), '/');
        /* Absoluter Link, fertig zum Einbetten auf Praxis-Homepage oder Teilen per Mail. */
        $intakeLink = $tenantSlug !== ''
            ? ($appUrl !== '' ? $appUrl : '') . '/anmeldung/' . $tenantSlug
            : '';

        /* Tenant-Terminologie für Dialoge: Trainer → Halter/Hund, Praxis → Besitzer/Patient */
        $practiceType = (string)$this->settingsRepository->get('practice_type', 'therapeut');
        $isTrainer    = ($practiceType === 'trainer');

        $this->render('@patient-intake/inbox.twig', [
            'page_title'   => 'Eingangsmeldungen',
            'submissions'  => $result['items'],
            'pagination'   => $result,
            'counts'       => $counts,
            'active_status'=> $status,
            'tenant_slug'  => $tenantSlug,
            'intake_link'  => $intakeLink,
            'is_trainer'   => $isTrainer,
        ]);
    }

    public function show(array $params = []): void
    {
        $submission = $this->repo->findById((int)$params['id']);
        if (!$submission) {
            $this->abort(404);
        }

        /* Auto-mark as in_bearbeitung when opened */
        if ($submission['status'] === 'neu') {
            $this->repo->updateStatus((int)$params['id'], 'in_bearbeitung');
            $submission['status'] = 'in_bearbeitung';
        }

        $answers = json_decode((string)($submission['answers_json'] ?? ''), true);
        $this->render('@patient-intake/show.twig', [
            'page_title'  => 'Anmeldung: ' . $submission['patient_name'],
            'submission'  => $submission,
            'answers'     => is_array($answers) ? $answers : [],
        ]);
    }

    public function accept(array $params = []): void
    {
        /* CSRF validation */
        $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!$this->session->validateCsrfToken($token)) {
            $this->jsonError('CSRF-Token ungültig', 403);
            return;
        }

        /* AJAX: create owner + patient from submission */
        $submission = $this->repo->findById((int)$params['id']);
        if (!$submission) {
            $this->jsonError('Nicht gefunden', 404);
            return;
        }

        try {
            $app = \App\Core\Application::getInstance();
            $db  = $app->getContainer()->get(Database::class);
            $pdo = $db->getPdo();

            /* 1. Find or create owner — use PDO directly to avoid any wrapper issues */
            $stmt = $pdo->prepare("SELECT id FROM `{$db->prefix('owners')}` WHERE email = ? LIMIT 1");
            $stmt->execute([$submission['owner_email']]);
            $existingOwner = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($existingOwner) {
                $ownerId = (int)$existingOwner['id'];
            } else {
                /* 11 Spalten ↔ 11 Werte: 7 Platzhalter für die Besitzer-Daten
                 * + 4 Literale (gdpr_consent=1, gdpr_consent_at=NOW(),
                 *   created_at=NOW(), updated_at=NOW()).  Siehe identischen
                 * Fix in plugins/patient-invite/InviteController.php. */
                $ins = $pdo->prepare(
                    "INSERT INTO `{$db->prefix('owners')}` (first_name, last_name, email, phone, street, zip, city, gdpr_consent, gdpr_consent_at, created_at, updated_at)
                     VALUES (?,?,?,?,?,?,?,1,COALESCE(?, NOW()),NOW(),NOW())"
                );
                $ins->execute([
                    $submission['owner_first_name'],
                    $submission['owner_last_name'],
                    $submission['owner_email'],
                    $submission['owner_phone'],
                    $submission['owner_street'],
                    $submission['owner_zip'],
                    $submission['owner_city'],
                    $submission['privacy_accepted_at'] ?? null,
                ]);
                $ownerId = (int)$pdo->lastInsertId();
            }

            /* 2. Copy photo from intake storage to patients storage */
            $photoFilename = '';
            if (!empty($submission['patient_photo'])) {
                $src    = tenant_storage_path('intake/' . $submission['patient_photo']);
                $dstDir = tenant_storage_path('patients');
                if (!is_dir($dstDir)) {
                    mkdir($dstDir, 0755, true);
                }
                $dst = $dstDir . '/' . $submission['patient_photo'];
                if (file_exists($src)) {
                    copy($src, $dst);
                    $photoFilename = $submission['patient_photo'];
                }
            }

            /* 3. Create patient — use PDO directly */
            $ins2 = $pdo->prepare(
                "INSERT INTO `{$db->prefix('patients')}` (name, species, breed, gender, birth_date, color, chip_number, owner_id, photo, notes, status, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,'aktiv',NOW(),NOW())"
            );
            $anamneseParts = [];
            foreach ([
                'health_conditions' => 'Vorerkrankungen/Diagnosen',
                'medication'        => 'Medikamente',
                'allergies'         => 'Allergien/Unverträglichkeiten',
                'surgeries'         => 'Operationen/Unfälle',
                'vet_name'          => 'Haustierarzt',
            ] as $col => $label) {
                $v = trim((string)($submission[$col] ?? ''));
                if ($v !== '') { $anamneseParts[] = $label . ': ' . $v; }
            }
            $patientNotes = $anamneseParts ? "Anamnese (Anmeldeformular):\n" . implode("\n", $anamneseParts) : null;
            $answersList  = json_decode((string)($submission['answers_json'] ?? ''), true);
            if (is_array($answersList) && $answersList) {
                $txt = 'Anamnesebogen „' . ($submission['form_title'] ?: 'Anmeldeformular') . "“ (Anmeldeformular):";
                $lastSec = null;
                foreach ($answersList as $a) {
                    if (($a['section'] ?? '') !== $lastSec && ($a['section'] ?? '') !== '') { $txt .= "\n\n[" . $a['section'] . ']'; $lastSec = $a['section']; }
                    $txt .= "\n" . ($a['label'] ?? '') . ': ' . ($a['value'] ?? '');
                }
                $patientNotes = ($patientNotes ? $patientNotes . "\n\n" : '') . $txt;
            }
            $allowedGenders = ['männlich', 'weiblich', 'kastriert', 'sterilisiert', 'unbekannt'];
            $gender = in_array($submission['patient_gender'] ?? '', $allowedGenders, true)
                ? $submission['patient_gender']
                : 'unbekannt';

            $ins2->execute([
                $submission['patient_name'],
                $submission['patient_species'],
                $submission['patient_breed'],
                $gender,
                $submission['patient_birth_date'] ?: null,
                $submission['patient_color'],
                $submission['patient_chip'],
                $ownerId,
                $photoFilename,
                $patientNotes,
            ]);
            $patientId = (int)$pdo->lastInsertId();

            /* 3. Mark submission as accepted */
            $this->repo->updateStatus((int)$params['id'], 'uebernommen', [
                'accepted_patient_id' => $patientId,
                'accepted_owner_id'   => $ownerId,
            ]);

            header('Content-Type: application/json');
            echo json_encode([
                'ok'         => true,
                'patient_id' => $patientId,
                'owner_id'   => $ownerId,
            ]);
        } catch (\Throwable $e) {
            error_log('[PatientIntake] accept error: ' . $e->getMessage());
            header('Content-Type: application/json');
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Fehler beim Übernehmen. Bitte erneut versuchen.']);
        }
        exit;
    }

    public function reject(array $params = []): void
    {
        /* CSRF validation */
        $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!$this->session->validateCsrfToken($token)) {
            $this->jsonError('CSRF-Token ungültig', 403);
            return;
        }

        $submission = $this->repo->findById((int)$params['id']);
        if (!$submission) {
            $this->jsonError('Nicht gefunden', 404);
            return;
        }

        $this->repo->updateStatus((int)$params['id'], 'abgelehnt');

        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }

    public function updateStatus(array $params = []): void
    {
        /* CSRF validation */
        $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!$this->session->validateCsrfToken($token)) {
            $this->jsonError('CSRF-Token ungültig', 403);
            return;
        }

        $submission = $this->repo->findById((int)$params['id']);
        if (!$submission) {
            $this->jsonError('Nicht gefunden', 404);
            return;
        }

        $allowed = ['neu', 'in_bearbeitung', 'uebernommen', 'abgelehnt'];
        $status  = $_POST['status'] ?? '';

        if (!in_array($status, $allowed, true)) {
            header('Content-Type: application/json');
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'Ungültiger Status']);
            exit;
        }

        $this->repo->updateStatus((int)$params['id'], $status);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true]);
        exit;
    }

    /* ─────────────────────────────────────────────────────────
       ADMIN: Ausblenden (Soft-Delete aus der Eingangsmeldungs-Liste)
    ───────────────────────────────────────────────────────── */

    public function hide(array $params = []): void
    {
        /* CSRF validation */
        $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!$this->session->validateCsrfToken($token)) {
            $this->jsonError('CSRF-Token ungültig', 403);
            return;
        }

        $submission = $this->repo->findById((int)$params['id']);
        if (!$submission) {
            $this->jsonError('Nicht gefunden', 404);
            return;
        }

        $this->repo->hide((int)$params['id']);

        header('Content-Type: application/json');
        echo json_encode([
            'ok'      => true,
            'message' => 'Die Anmeldung wurde aus der Liste ausgeblendet. Tierhalter und Patient/Hund bleiben vollständig erhalten.',
        ]);
        exit;
    }

    /* ─────────────────────────────────────────────────────────
       API: Notification count for header bell
    ───────────────────────────────────────────────────────── */


    public function apiNotifications(array $params = []): void
    {
        try {
            $count  = $this->repo->countUnread();
            $latest = $this->repo->getLatestUnread(5);
            header('Content-Type: application/json');
            echo json_encode(['count' => $count, 'items' => $latest]);
        } catch (\Throwable) {
            header('Content-Type: application/json');
            echo json_encode(['count' => 0, 'items' => []]);
        }
        exit;
    }

    /* ─────────────────────────────────────────────────────────
       Helpers
    ───────────────────────────────────────────────────────── */

    /**
     * Extrahiert den öffentlichen Slug aus einem Tenant-Prefix.
     * Prefix `t_therapano_2eff77_` → Slug `2eff77` (letztes Hex-Segment vor Trailing-Underscore).
     * Nur Hex-Slugs werden akzeptiert, weil die SaaS-Provisionierung hex-Suffixes setzt —
     * das schützt vor Enumeration von Praxisnamen im URL.
     */
    public static function deriveSlugFromPrefix(string $prefix): string
    {
        $trim  = rtrim($prefix, '_');
        $parts = explode('_', $trim);
        $last  = (string)end($parts);
        return ctype_xdigit($last) ? strtolower($last) : '';
    }

    /**
     * Liefert den Intake-Slug des aktuellen Tenants (aus der laufenden DB-Verbindung).
     * Wird für den Admin-Inbox-Copy-Button verwendet.
     */
    public function currentTenantSlug(): string
    {
        try {
            $db     = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            return self::deriveSlugFromPrefix($db->getPrefix());
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Auflösung des Tenants anhand des öffentlichen Slugs:
     * 1) Slug-Format validieren (6–16 Hex-Zeichen → verhindert Injection)
     * 2) SaaS-DB durchsuchen nach `db_name`, dessen letztes Segment dem Slug entspricht
     * 3) Prefix normalisieren und auf der Tenant-DB-Verbindung setzen
     * 4) SettingsRepository neu laden, damit company_name/practice_type aus der
     *    korrekten Tenant-DB kommen (sonst bleibt das vom Bootstrap geladene aktiv)
     *
     * Returns false wenn der Slug ungültig ist oder kein aktiver Tenant existiert.
     */
    private function applyTenantContextFromSlug(string $slug): bool
    {
        $slug = strtolower(trim($slug));

        /* Strenge Validierung: 4–16 Hex-Zeichen. Schützt vor SQL-Injection & Path-Traversal. */
        if ($slug === '' || !preg_match('/^[0-9a-f]{4,16}$/', $slug)) {
            error_log('[PatientIntake] slug rejected (format): ' . substr($slug, 0, 20));
            return false;
        }

        $prefix = $this->resolvePrefixViaSaasDb($slug);
        if ($prefix === '') {
            /* Fallback: SaaS-DB nicht verfügbar oder Tenant nicht registriert.
             * Wir fragen INFORMATION_SCHEMA der aktuellen Verbindung nach einer
             * `t_*_users`-Tabelle, deren Prefix-Segment zum Slug passt. So
             * funktionieren tenant-spezifische Anmeldelinks auch wenn der
             * Tenant nicht über die SaaS-Platform provisioniert wurde. */
            $prefix = $this->resolvePrefixViaSchema($slug);
        }

        if ($prefix === '') {
            error_log('[PatientIntake] slug not resolved: ' . $slug);
            return false;
        }

        try {
            /* Tenant-DB-Verbindung auf den aufgelösten Prefix umstellen.
             * Die Database-Instanz ist singleton im Container — setPrefix()
             * wirkt damit für alle nachfolgenden Queries in diesem Request. */
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $db->setPrefix($prefix);

            /* SettingsRepository wurde im Bootstrap ggf. auf den falschen
             * Tenant geladen — einmal neu aus der jetzt korrekten Prefix-DB
             * lesen, damit renderPublic() company_name/practice_type passend
             * in das Twig-Template reicht. */
            $this->settingsRepository = new \App\Repositories\SettingsRepository($db);

            return true;
        } catch (\Throwable $e) {
            error_log('[PatientIntake] prefix apply failed: ' . $e->getMessage());
            return false;
        }
    }

    /** Primäre Auflösung über die SaaS-Platform-DB. Gibt '' zurück wenn nicht möglich. */
    private function resolvePrefixViaSaasDb(string $slug): string
    {
        try {
            $config = $this->config;
            $saasDb = (string)$config->get('saas_db.database', '');
            if ($saasDb === '') {
                return '';
            }

            $pdo = new \PDO(
                sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    $config->get('saas_db.host', 'localhost'),
                    (int)$config->get('saas_db.port', 3306),
                    $saasDb
                ),
                (string)$config->get('saas_db.username', ''),
                (string)$config->get('saas_db.password', ''),
                [
                    \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]
            );

            /* Nicht auf Status einschränken — auch ein "pending" Tenant soll
             * Anmeldungen empfangen können, damit der Praxis-Betreiber den
             * Link schon vor Aktivierung auf seiner Webseite einbinden kann. */
            $stmt = $pdo->prepare(
                "SELECT db_name FROM tenants
                  WHERE db_name IS NOT NULL AND db_name <> ''
                    AND LOWER(SUBSTRING_INDEX(db_name, '_', -1)) = ?
                  LIMIT 1"
            );
            $stmt->execute([$slug]);
            $row = $stmt->fetch();

            if ($row && !empty($row['db_name'])) {
                return $this->normalizeTenantPrefix((string)$row['db_name']);
            }
        } catch (\Throwable $e) {
            error_log('[PatientIntake] SaaS DB lookup failed: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Fallback-Auflösung: durchsuche INFORMATION_SCHEMA der aktuellen Tenant-DB
     * nach `t_*_users`-Tabellen und vergleiche das letzte Prefix-Segment mit
     * dem Slug. Funktioniert, weil alle Tenants in der gleichen physischen DB
     * liegen (Shared-DB-Multi-Tenancy mit Table-Prefix-Isolation).
     */
    private function resolvePrefixViaSchema(string $slug): string
    {
        try {
            $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $rows = $db->getPdo()->query(
                "SELECT table_name FROM information_schema.tables
                  WHERE table_schema = DATABASE()
                    AND table_name LIKE 't\\_%\\_users'"
            )->fetchAll(\PDO::FETCH_COLUMN);

            foreach ($rows as $table) {
                /* `t_therapano_2eff77_users` → prefix `t_therapano_2eff77_` */
                $trim = substr((string)$table, 0, -strlen('users'));
                $slugInTable = self::deriveSlugFromPrefix($trim);
                if ($slugInTable === $slug) {
                    return $trim;
                }
            }
        } catch (\Throwable $e) {
            error_log('[PatientIntake] schema lookup failed: ' . $e->getMessage());
        }

        return '';
    }

    /** Normalize tenant prefixes to canonical format: t_<slug>_ */
    private function normalizeTenantPrefix(string $raw): string
    {
        $p = trim($raw);
        if ($p === '') {
            return '';
        }
        if (str_ends_with($p, '_users')) {
            $p = substr($p, 0, -strlen('users'));
        }
        if (!str_starts_with($p, 't_')) {
            $p = 't_' . $p;
        }
        $p = preg_replace('/_+/', '_', $p) ?? $p;
        if (!str_ends_with($p, '_')) {
            $p .= '_';
        }
        return $p;
    }

    /** Führt ausstehende Plugin-Migrationen aus (öffentliche Seiten laufen ohne Login-Bootstrap). */
    private function ensureMigrations(): void
    {
        try {
            $container = \App\Core\Application::getInstance()->getContainer();
            $session   = $container->has(\App\Core\Session::class) ? $container->get(\App\Core\Session::class) : null;
            (new \App\Services\PluginMigrationService($this->dbConn, $session))->runPending('patient_intake', __DIR__ . '/migrations');
        } catch (\Throwable $e) {
            error_log('[PatientIntake] ensureMigrations: ' . $e->getMessage());
        }
    }

    /**
     * Welcher Anamnesebogen gilt? `$requested` = explizit gewählter Schlüssel (?bogen=… / form_key),
     * sonst die in der Praxis aktive Vorlage (Einstellung intake_active_form). Unbekannt → Standard.
     * @return array{key:string,title:string,description?:string,schema:?array}
     */
    private function resolveForm(string $requested = ''): array
    {
        $builtins = IntakeFormTemplates::builtins();
        $key = $requested !== '' ? $requested : (string)$this->settingsRepository->get('intake_active_form', 'standard');
        if (isset($builtins[$key])) { return ['key' => $key] + $builtins[$key]; }
        if (preg_match('/^c(\d+)$/', $key, $m)) {
            $row = $this->forms->find((int)$m[1]);
            $schema = $row ? json_decode((string)$row['schema_json'], true) : null;
            if ($row && is_array($schema) && !empty($schema['sections'])) {
                return ['key' => $key, 'title' => (string)$row['title'], 'description' => (string)$row['description'], 'schema' => $schema];
            }
        }
        return $requested !== '' ? $this->resolveForm('') : ['key' => 'standard'] + $builtins['standard'];
    }

    /**
     * Liest die Antworten eines Schema-Bogens aus $_POST['f'] (+ $_POST['f_other']) — nur erlaubte Werte.
     * @return array{0:array<int,array{section:string,label:string,value:string}>,1:string[],2:string}
     */
    private function collectAnswers(array $schema): array
    {
        $in    = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
        $other = is_array($_POST['f_other'] ?? null) ? $_POST['f_other'] : [];
        $clean = static fn(mixed $v, int $max): string => trim(mb_substr(strip_tags((string)$v), 0, $max));
        $answers = []; $errors = []; $reason = '';

        foreach ($schema['sections'] as $sec) {
            foreach (($sec['fields'] ?? []) as $f) {
                $key = (string)$f['key']; $type = (string)$f['type']; $raw = $in[$key] ?? null;
                $opts = (array)($f['options'] ?? []);
                $otherTxt = $clean($other[$key] ?? '', 300);
                $val = '';
                switch ($type) {
                    case 'checkbox':
                        $val = ((string)$raw === '1') ? 'Ja' : '';
                        break;
                    case 'checkboxes':
                        $picked = [];
                        foreach ((array)$raw as $o) { if (in_array((string)$o, $opts, true)) { $picked[] = (string)$o; } }
                        if (!empty($f['other']) && $otherTxt !== '') { $picked[] = 'Sonstiges: ' . $otherTxt; }
                        $val = implode(', ', $picked);
                        break;
                    case 'radio':
                    case 'select':
                        $o = is_array($raw) ? '' : (string)$raw;
                        if ($o !== '' && in_array($o, $opts, true)) { $val = $o; }
                        elseif ($o === '__other__' && !empty($f['other']) && $otherTxt !== '') { $val = 'Sonstiges: ' . $otherTxt; }
                        break;
                    case 'number':
                        $v = str_replace(',', '.', trim((string)(is_array($raw) ? '' : $raw)));
                        $val = ($v !== '' && is_numeric($v)) ? $v : '';
                        break;
                    case 'date':
                        $v = trim((string)(is_array($raw) ? '' : $raw));
                        $val = preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? date('d.m.Y', (int)strtotime($v)) : '';
                        break;
                    case 'textarea':
                        $val = $clean(is_array($raw) ? '' : $raw, 5000);
                        break;
                    default:
                        $val = $clean(is_array($raw) ? '' : $raw, 500);
                }
                if (!empty($f['required']) && $val === '') { $errors[] = 'Bitte ausfüllen: ' . $f['label']; }
                if ($val !== '') {
                    $answers[] = ['section' => (string)($sec['title'] ?? ''), 'label' => (string)$f['label'], 'value' => $val];
                    if (($f['maps_to'] ?? '') === 'reason') { $reason = $val; }
                }
            }
        }
        return [$answers, $errors, $reason];
    }

    /**
     * Praxis-Logo als data:-URI. Öffentliche Seiten (ohne Login) laden Bilder in einer eigenen Anfrage
     * ohne Praxis-Kontext (`/uploads/…` würde dort ins Leere laufen), daher wird das Logo direkt eingebettet.
     * Leer = kein Logo hochgeladen oder nicht lesbar → Template zeigt das Pfoten-Logo.
     */
    private function companyLogoDataUri(): string
    {
        try {
            $logo = basename((string)$this->settingsRepository->get('company_logo', ''));
            if ($logo === '') { return ''; }
            $path = tenant_storage_path('uploads/' . $logo);
            if (!is_file($path) || filesize($path) > 1_500_000) { return ''; }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) { return ''; }
            return 'data:' . $mime . ';base64,' . base64_encode((string)file_get_contents($path));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * GET /anmelde-qr — QR-Code (SVG) für den festen Anmeldelink der Praxis (/anmeldung/{slug}).
     * ?download=1 liefert ihn als Datei. Der Link bleibt immer gleich; er zeigt den jeweils aktiven Anamnesebogen.
     */
    public function qr(array $params = []): void
    {
        $slug = $this->currentTenantSlug();
        if ($slug === '') { http_response_code(404); echo 'Kein Anmeldelink verfügbar.'; exit; }
        $appUrl = rtrim((string)($_ENV['APP_URL'] ?? ''), '/');
        if ($appUrl === '') { $appUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'app.therapano.de'); }
        $url = $appUrl . '/anmeldung/' . $slug;

        require_once dirname(__DIR__, 2) . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
        $qr  = new \TCPDF2DBarcode($url, 'QRCODE,Q');
        $svg = $qr->getBarcodeSVGcode(8, 8, 'black');
        /* TCPDF liefert das SVG ohne viewBox → beim Skalieren (Vorschau, PNG-Export, Druck) würde es abgeschnitten */
        $svg = preg_replace('/<svg width="(\d+(?:\.\d+)?)" height="(\d+(?:\.\d+)?)"/', '<svg width="$1" height="$2" viewBox="0 0 $1 $2" shape-rendering="crispEdges"', (string)$svg, 1);

        header('Content-Type: image/svg+xml; charset=utf-8');
        header('Cache-Control: private, max-age=3600');
        if (!empty($_GET['download'])) { header('Content-Disposition: attachment; filename="anmelde-qr-code.svg"'); }
        echo $svg;
        exit;
    }

    /** Offene, gültige Einladung zu einem Token (Tenant-Kontext muss bereits gesetzt sein) oder null. */
    private function findOpenInvite(string $token): ?array
    {
        if (!preg_match('/^[A-Fa-f0-9]{16,64}$/', $token)) { return null; }
        try {
            $db  = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
            $row = $db->fetch("SELECT * FROM `{$db->prefix('patient_invite_tokens')}` WHERE token = ? LIMIT 1", [$token]);
            if (!$row) { return null; }
            return $row;
        } catch (\Throwable) {
            return null;
        }
    }

    private function renderPublic(string $template, array $data = []): void
    {
        /* Render without auth — ohne Login läuft der übliche Application-Bootstrap
         * (is_trainer, company_name, global_settings) nicht. Wir reichen die
         * minimal nötigen Twig-Variablen selbst durch, damit das Intake-Formular
         * tenant-typ-spezifisch (Hundeschule vs. Therapie) beschriftet werden kann. */
        $companyName  = (string)$this->settingsRepository->get('company_name', '');
        $practiceType = (string)$this->settingsRepository->get('practice_type', 'therapeut');

        $this->view->render($template, array_merge([
            'company_logo_data' => $this->companyLogoDataUri(),
            'csrf_token'   => $this->session->generateCsrfToken(),
            'tenant_name'  => $companyName,
            'company_name' => $companyName,
            'app_name'     => $companyName ?: 'Tierphysio Manager',
            'is_trainer'   => ($practiceType === 'trainer'),
            'practice_type'=> $practiceType,
        ], $data));
    }

    /* ─────────────────────────────────────────────────────────
       Multi-Hund-Helfer (neue Anmeldung)
    ───────────────────────────────────────────────────────── */

    /** Nur die Besitzer-Felder — werden pro Hund dupliziert. */
    private function buildOwnerData(): array
    {
        return [
            'owner_first_name' => $this->sanitize($this->post('owner_first_name', '')),
            'owner_last_name'  => $this->sanitize($this->post('owner_last_name', '')),
            'owner_email'      => filter_var($this->post('owner_email', ''), FILTER_SANITIZE_EMAIL),
            'owner_phone'      => $this->sanitize($this->post('owner_phone', '')),
            'owner_street'     => $this->sanitize($this->post('owner_street', '')),
            'owner_zip'        => $this->sanitize($this->post('owner_zip', '')),
            'owner_city'       => $this->sanitize($this->post('owner_city', '')),
        ];
    }

    /**
     * Liest alle übergebenen Hunde aus `$_POST['dogs']` (Array-Form),
     * fällt auf Legacy-Felder `patient_name`/`patient_species` zurück
     * wenn keine Array-Notation gesendet wurde. Filtert leere Karten.
     */
    private function collectDogs(): array
    {
        $raw = $_POST['dogs'] ?? null;

        /* Legacy-Fallback: altes Formular ohne dogs[]-Array */
        if (!is_array($raw) || $raw === []) {
            $legacyName = trim((string)$this->post('patient_name', ''));
            if ($legacyName === '') return [];
            return [[
                'name'       => $legacyName,
                'species'    => $this->sanitize($this->post('patient_species', 'Hund')),
                'breed'      => $this->sanitize($this->post('patient_breed', '')),
                'gender'     => $this->sanitize($this->post('patient_gender', '')),
                'birth_date' => $this->post('patient_birth_date') ?: null,
                'color'      => $this->sanitize($this->post('patient_color', '')),
                'chip'       => $this->sanitize($this->post('patient_chip', '')),
            ]];
        }

        $dogs = [];
        foreach ($raw as $idx => $d) {
            if (!is_array($d)) continue;
            $name = trim((string)($d['name'] ?? ''));
            if ($name === '') continue; /* leere Karten überspringen */
            $dogs[(int)$idx] = [
                'name'       => $this->sanitize($name),
                'species'    => $this->sanitize((string)($d['species']    ?? 'Hund')),
                'breed'      => $this->sanitize((string)($d['breed']      ?? '')),
                'gender'     => $this->sanitize((string)($d['gender']     ?? '')),
                'birth_date' => ($d['birth_date'] ?? '') ?: null,
                'color'      => $this->sanitize((string)($d['color']      ?? '')),
                'chip'       => $this->sanitize((string)($d['chip']       ?? '')),
            ];
        }
        return $dogs;
    }

    /**
     * Validiert Owner + mindestens einen Hund + Anliegen.
     * @return string[] Fehler-Strings (leer = alles ok)
     */
    private function validateOwnerAndDogs(array $owner, array $dogs): array
    {
        $errors = [];

        if (empty($owner['owner_first_name'])) $errors[] = 'Vorname des Besitzers ist erforderlich.';
        if (empty($owner['owner_last_name']))  $errors[] = 'Nachname des Besitzers ist erforderlich.';
        if (empty($owner['owner_email']) || !filter_var($owner['owner_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Gültige E-Mail-Adresse ist erforderlich.';
        }
        if (empty($owner['owner_phone'])) $errors[] = 'Telefonnummer ist erforderlich.';
        if (empty($owner['owner_street']) || empty($owner['owner_zip']) || empty($owner['owner_city'])) {
            $errors[] = 'Bitte vollständige Adresse angeben (Straße und Hausnummer, PLZ, Ort).';
        }

        if (count($dogs) === 0) {
            $errors[] = 'Bitte geben Sie mindestens einen Hund an.';
        }

        if ($this->reasonRequired && empty(trim((string)$this->post('reason', '')))) {
            $errors[] = 'Bitte beschreiben Sie Ihr Anliegen.';
        }

        return $errors;
    }

    /**
     * Verarbeitet ein Hund-Foto aus dem Multi-Upload-Array
     * `$_FILES['dog_photos']`, das pro Hund-Index einen Slot hat.
     * Liefert den generierten Dateinamen oder '' wenn kein Foto
     * hochgeladen wurde / Validation fehlschlug.
     */
    private function handleDogPhotoUpload(int $idx): string
    {
        if (empty($_FILES['dog_photos']['name'][$idx])) return '';
        if (($_FILES['dog_photos']['error'][$idx] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) return '';

        $size = (int)($_FILES['dog_photos']['size'][$idx] ?? 0);
        if ($size <= 0 || $size > 8 * 1024 * 1024) return '';

        $tmp = (string)$_FILES['dog_photos']['tmp_name'][$idx];
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($tmp) ?: '';

        $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (!in_array($mimeType, $allowed, true)) return '';

        $ext = match($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'gif',
        };

        $dir = tenant_storage_path('intake');
        if (!is_dir($dir)) { mkdir($dir, 0755, true); }

        $filename = 'intake_' . bin2hex(random_bytes(16)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . '/' . $filename)) return '';
        return $filename;
    }

    /* ─────────────────────────────────────────────────────────
       Legacy-Helfer (einzel-Hund) — bleiben für Abwärtskompat.
    ───────────────────────────────────────────────────────── */

    private function buildSubmissionData(): array
    {
        return [
            'owner_first_name'  => $this->sanitize($this->post('owner_first_name', '')),
            'owner_last_name'   => $this->sanitize($this->post('owner_last_name', '')),
            'owner_email'       => filter_var($this->post('owner_email', ''), FILTER_SANITIZE_EMAIL),
            'owner_phone'       => $this->sanitize($this->post('owner_phone', '')),
            'owner_street'      => $this->sanitize($this->post('owner_street', '')),
            'owner_zip'         => $this->sanitize($this->post('owner_zip', '')),
            'owner_city'        => $this->sanitize($this->post('owner_city', '')),
            'patient_name'      => $this->sanitize($this->post('patient_name', '')),
            'patient_species'   => $this->sanitize($this->post('patient_species', '')),
            'patient_breed'     => $this->sanitize($this->post('patient_breed', '')),
            'patient_gender'    => $this->sanitize($this->post('patient_gender', '')),
            'patient_birth_date'=> $this->post('patient_birth_date') ?: null,
            'patient_color'     => $this->sanitize($this->post('patient_color', '')),
            'patient_chip'      => $this->sanitize($this->post('patient_chip', '')),
            'reason'            => $this->sanitize($this->post('reason', '')),
            'appointment_wish'  => $this->sanitize($this->post('appointment_wish', '')),
            'notes'             => $this->sanitize($this->post('notes', '')),
            'status'            => 'neu',
        ];
    }

    private function validateSubmission(array $data): array
    {
        $errors = [];

        if (empty($data['owner_first_name'])) $errors[] = 'Vorname des Besitzers ist erforderlich.';
        if (empty($data['owner_last_name']))  $errors[] = 'Nachname des Besitzers ist erforderlich.';
        if (empty($data['owner_email']) || !filter_var($data['owner_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Gültige E-Mail-Adresse ist erforderlich.';
        }
        if (empty($data['owner_phone']))      $errors[] = 'Telefonnummer ist erforderlich.';
        if (empty($data['owner_street']) || empty($data['owner_zip']) || empty($data['owner_city'])) {
            $errors[] = 'Bitte vollständige Adresse angeben (Straße und Hausnummer, PLZ, Ort).';
        }
        if (empty($data['patient_name']))     $errors[] = 'Name des Tieres ist erforderlich.';
        if (empty($data['patient_species']))  $errors[] = 'Tierart ist erforderlich.';
        if (empty($data['reason']))           $errors[] = 'Bitte beschreiben Sie Ihr Anliegen.';

        return $errors;
    }

    private function handlePhotoUpload(): string
    {
        $allowed   = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $maxSize   = 8 * 1024 * 1024; /* 8 MB */
        $file      = $_FILES['patient_photo'];

        if ($file['size'] > $maxSize) {
            return '';
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);

        if (!in_array($mimeType, $allowed, true)) {
            return '';
        }

        $ext  = match($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'gif',
        };

        $dir = tenant_storage_path('intake');
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $filename = 'intake_' . bin2hex(random_bytes(16)) . '.' . $ext;
        $dest     = $dir . '/' . $filename;

        if (move_uploaded_file($file['tmp_name'], $dest)) {
            return $filename;
        }

        return '';
    }

    public function servePhoto(array $params = []): void
    {
        $file = basename($this->sanitize($params['file']));
        $path = tenant_storage_path('intake/' . $file);

        if (!file_exists($path) || !is_file($path)) {
            $this->abort(404);
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);

        if (!str_starts_with($mimeType, 'image/')) {
            $this->abort(403);
        }

        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=86400');
        readfile($path);
        exit;
    }

    private function jsonError(string $message, int $code = 400): void
    {
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => $message]);
        exit;
    }
}
