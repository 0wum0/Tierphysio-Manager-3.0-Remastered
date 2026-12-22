<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\Database;
use App\Repositories\SettingsRepository;
use App\Services\PdfService;
use App\Services\PushNotificationService;

/**
 * Mobile API data endpoints for the Flutter owner-portal app.
 * All routes are authenticated via Bearer token (mobile_token in owner_portal_users).
 * No CSRF required — token-based auth only.
 */
class OwnerPortalMobileController extends Controller
{
    private OwnerPortalRepository $repo;
    private OwnerAuthController   $auth;
    private Database              $db;
    private PdfService            $pdfService;
    private PushNotificationService $push;

    public function __construct(
        View       $view,
        Session    $session,
        Config     $config,
        Translator $translator,
        Database   $db,
        PdfService $pdfService,
        PushNotificationService $push
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->db         = $db;
        $this->pdfService = $pdfService;
        $this->repo       = new OwnerPortalRepository($db);
        $this->push       = $push;
        $this->auth       = new OwnerAuthController($view, $session, $config, $translator, $db, $push);
    }

    /* ──────────────────────────────────────────
     *  Auth helper
     * ────────────────────────────────────────── */

    /** Returns [user, tenantPrefix] or exits with 401 JSON */
    private function guard(): array
    {
        $result = $this->auth->requireMobileAuth();
        if ($result === null) { exit; }
        /* Präfix ausdrücklich auf die Instanz dieses Controllers setzen – Repository-
         * Zugriffe ($this->repo) nutzen $this->db->prefix(). */
        $this->db->setPrefix((string)$result[1]);
        \App\Services\UsageTracker::actor('owner', (int)($result[0]['id'] ?? 0));
        return $result;
    }

    private function self(): OwnerSelfService
    {
        return new OwnerSelfService($this->db, $this->push);
    }

    private function body(): array
    {
        $b = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($b) || !$b) $b = $_POST;
        return is_array($b) ? $b : [];
    }

    /**
     * Häkchen eines Plans als {task_id: bool}. Fehlt die Tabelle, wird sie angelegt
     * (siehe known-bugs 04.12.2026); andere Fehler landen in $plan['checks_error'].
     */
    private function checksFor(string $prefix, int $planId, int $ownerId, array &$plan): object
    {
        $read = function () use ($prefix, $planId, $ownerId): array {
            $s = $this->db->getPdo()->prepare(
                "SELECT task_id, checked FROM `{$prefix}portal_homework_task_checks` WHERE plan_id = ? AND owner_id = ?"
            );
            $s->execute([$planId, $ownerId]);
            $map = [];
            foreach ($s->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                $map[(string)(int)$r['task_id']] = (int)$r['checked'] === 1;
            }
            return $map;
        };
        try {
            return (object)$read();
        } catch (\PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1146) {
                try {
                    $sql = (string)file_get_contents(__DIR__ . '/migrations/005_homework_checklist.sql');
                    $this->db->getPdo()->exec(str_replace('{PREFIX}', $prefix, $sql));
                    return (object)$read();
                } catch (\Throwable $e2) { $e = $e2; }
            }
            error_log('[OwnerPortal] checksFor: ' . $e->getMessage());
            $plan['checks_error'] = $e->getMessage();
            return (object)[];
        }
    }

    private function settings(): SettingsRepository
    {
        return new SettingsRepository($this->db);
    }

    private function appUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = rtrim((string)($_SERVER['HTTP_HOST'] ?? 'app.therapano.de'), '/');
        return "{$scheme}://{$host}";
    }

    /** Serve a file from tenant storage, verifying ownership. */
    private function serveTenantFile(int $petId, int $ownerId, string $prefix, array $candidates, bool $imagesOnly = false): void
    {
        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare("SELECT id FROM `{$prefix}patients` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$petId, $ownerId]);
            if (!$stmt->fetch()) { $this->json(['error' => 'Forbidden'], 403); exit; }
        } catch (\Throwable) { $this->json(['error' => 'Fehler'], 500); exit; }

        $path = null;
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && file_exists($candidate) && is_file($candidate)) {
                $path = $candidate; break;
            }
        }
        if ($path === null) { $this->json(['error' => 'Nicht gefunden'], 404); exit; }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($path);
        if ($imagesOnly && !str_starts_with($mimeType, 'image/')) { $this->json(['error' => 'Forbidden'], 403); exit; }

        $isInline = str_starts_with($mimeType, 'image/') || str_starts_with($mimeType, 'video/') || $mimeType === 'application/pdf';
        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: ' . ($isInline ? 'inline' : 'attachment') . '; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/dashboard
     * ────────────────────────────────────────── */
    public function dashboard(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        $petCount     = 0;
        $openInvoices = 0;
        $upcomingApts = 0;
        $unreadMsgs   = 0;

        try {
            $pdo = $this->db->getPdo();

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}patients` WHERE owner_id = ?");
            $stmt->execute([$ownerId]);
            $petCount = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}invoices` WHERE owner_id = ? AND status NOT IN ('paid','bezahlt','cancelled','storniert')");
            $stmt->execute([$ownerId]);
            $openInvoices = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}appointments` WHERE owner_id = ? AND start_at > NOW() AND status NOT IN ('cancelled','noshow','no_show')");
            $stmt->execute([$ownerId]);
            $upcomingApts = (int)$stmt->fetchColumn();
        } catch (\Throwable) {}

        try {
            $msgRepo  = new MessagingRepository($this->db);
            $unreadMsgs = $msgRepo->countUnreadForOwner($ownerId);
        } catch (\Throwable) {}

        $practiceType  = $this->settings()->get('practice_type', 'therapeut');
        $practiceName  = $this->settings()->get('company_name', 'TheraPano');

        $this->json([
            'owner_name'           => trim($user['first_name'] . ' ' . $user['last_name']),
            'practice_name'        => $practiceName,
            'practice_type'        => $practiceType,
            'is_trainer'           => in_array($practiceType, ['trainer', 'dogschool'], true),
            'pet_count'            => $petCount,
            'open_invoices'        => $openInvoices,
            'upcoming_appointments'=> $upcomingApts,
            'unread_messages'      => $unreadMsgs,
        ]);
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/tiere
     * ────────────────────────────────────────── */
    public function pets(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        /* ?alle=1 liefert zusätzlich verstorbene Tiere (App ab 2.0.2). Ohne
         * Parameter bleibt die Antwort wie bisher (nur lebende Tiere). */
        $withDeceased = !empty($_GET['alle']);

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT p.id, p.name, p.species, p.breed, p.gender,
                        p.birth_date, p.weight, p.color, p.chip_number,
                        p.photo AS photo_url, p.status, p.deceased_date
                   FROM `{$prefix}patients` p
                  WHERE p.owner_id = ?" . ($withDeceased ? '' : " AND p.deceased_date IS NULL") . "
                  ORDER BY (p.deceased_date IS NOT NULL) ASC, p.name ASC"
            );
            $stmt->execute([$ownerId]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $appUrl = $this->appUrl();
            foreach ($rows as &$row) {
                if (!empty($row['photo_url'])) {
                    $row['photo_url'] = "{$appUrl}/api/portal/mobile/tiere/{$row['id']}/foto/"
                        . rawurlencode(basename((string)$row['photo_url']));
                } else {
                    $row['photo_url'] = null;
                }
            }
            unset($row);
            $this->json($rows);
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler beim Laden'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/tiere/{id}
     * ────────────────────────────────────────── */
    public function petDetail(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}patients` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$id, $ownerId]);
            $pet = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$pet) { $this->json(['error' => 'Nicht gefunden'], 404); return; }
        } catch (\Throwable) { $this->json(['error' => 'Fehler'], 500); return; }

        $appUrl = $this->appUrl();

        // Build photo URL (photo column stores filename)
        if (!empty($pet['photo'])) {
            $pet['photo_url'] = "{$appUrl}/api/portal/mobile/tiere/{$id}/foto/" . rawurlencode(basename((string)$pet['photo']));
        } else {
            $pet['photo_url'] = null;
        }

        // Timeline with media
        $timeline = [];
        try {
            $mediaService = new \App\Services\TimelineMediaService();
            $rawTimeline  = $this->repo->getPetTimeline($id);
            foreach ($rawTimeline as $entry) {
                $media = $mediaService->normalizeAttachmentToMedia($entry['attachment'] ?? null, $id);
                $media = array_values(array_map(function($m) use ($id, $appUrl) {
                    $m['url']           = "{$appUrl}/api/portal/mobile/tiere/{$id}/media/" . rawurlencode($m['filename']);
                    $m['thumbnail_url'] = $m['kind'] === 'image' ? $m['url'] : null;
                    return $m;
                }, $media));
                unset($entry['attachment']);
                $entry['media'] = $media;
                $timeline[]     = $entry;
            }
        } catch (\Throwable) {}

        // Exercises (pet_exercises table)
        $exercises = $this->repo->getExercisesByPatient($id);

        // Homework plans with tasks
        $homeworkPlans = [];
        try {
            $plans = $this->repo->getHomeworkPlansByPatient($id);
            foreach ($plans as $plan) {
                $planId          = (int)$plan['id'];
                $plan['tasks']   = $this->repo->getTasksByPlan($planId);
                $plan['checks']  = (object)$this->repo->getChecksForPlan($planId, $ownerId);
                $homeworkPlans[] = $plan;
            }
        } catch (\Throwable) {}

        // Befundbögen for this pet (only for therapeut-type practices)
        $befunde = [];
        $practiceTypeForPet = $this->settings()->get('practice_type', 'therapeut');
        if (!in_array($practiceTypeForPet, ['trainer', 'dogschool', 'hundeschule'], true)) try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT id, datum, status FROM `{$prefix}befundboegen`
                  WHERE patient_id = ? AND status != 'entwurf'
                  ORDER BY datum DESC"
            );
            $stmt->execute([$id]);
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $b) {
                $b['title']   = 'Befundbogen ' . $b['datum'];
                $b['pdf_url'] = "{$appUrl}/api/portal/mobile/befunde/{$b['id']}/pdf";
                $befunde[]    = $b;
            }
        } catch (\Throwable) {}

        $this->json(array_merge($pet, [
            'timeline'       => $timeline,
            'exercises'      => $exercises,
            'homework_plans' => $homeworkPlans,
            'befunde'        => $befunde,
        ]));
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/tiere/{id}/foto/{file}
     *  Serves the pet's profile photo via Bearer token auth
     * ────────────────────────────────────────── */
    public function petPhotoMobile(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);
        $file    = basename($params['file'] ?? '');
        if (!$file) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

        $this->serveTenantFile($petId, $ownerId, $prefix, [
            tenant_storage_path('patients/' . $petId . '/' . $file),
            tenant_storage_path('patients/' . $file),
        ], imagesOnly: true);
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/tiere/{id}/media/{file}
     *  Serves timeline attachments (photos, documents) via Bearer token auth
     * ────────────────────────────────────────── */
    public function petMedia(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $petId   = (int)($params['id'] ?? 0);
        $file    = basename($params['file'] ?? '');
        if (!$file) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

        $this->serveTenantFile($petId, $ownerId, $prefix, [
            tenant_storage_path('patients/' . $petId . '/timeline/' . $file),
            tenant_storage_path('patients/' . $petId . '/docs/' . $file),
            tenant_storage_path('patients/' . $petId . '/' . $file),
        ]);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/hausaufgaben/{plan_id}/aufgabe/{task_id}/abhaken
     * ────────────────────────────────────────── */
    public function homeworkTaskToggle(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $planId  = (int)($params['plan_id'] ?? 0);
        $taskId  = (int)($params['task_id'] ?? 0);

        $body    = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $checked = (bool)($body['checked'] ?? true);

        try {
            // Verify this plan belongs to this owner
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare("SELECT id FROM `{$prefix}portal_homework_plans` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$planId, $ownerId]);
            if (!$stmt->fetch()) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

            // Aufgabe muss zu diesem Plan gehören
            $tStmt = $pdo->prepare("SELECT id FROM `{$prefix}portal_homework_plan_tasks` WHERE id = ? AND plan_id = ? LIMIT 1");
            $tStmt->execute([$taskId, $planId]);
            if (!$tStmt->fetch()) { $this->json(['error' => 'Aufgabe nicht gefunden'], 404); return; }

            $this->repo->setTaskCheck($taskId, $planId, $ownerId, $checked);

            // Log check notification
            try {
                $plan = $this->repo->getHomeworkPlanById($planId);
                $taskStmt = $pdo->prepare("SELECT title FROM `{$prefix}portal_homework_plan_tasks` WHERE id = ? LIMIT 1");
                $taskStmt->execute([$taskId]);
                $taskTitle = (string)($taskStmt->fetchColumn() ?: 'Aufgabe');
                $petName   = $plan ? $this->repo->getPatientNameById((int)($plan['patient_id'] ?? 0)) : '';
                $ownerName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));

                $this->repo->createCheckNotification([
                    'owner_id'   => $ownerId,
                    'patient_id' => (int)($plan['patient_id'] ?? 0),
                    'task_id'    => $taskId,
                    'plan_id'    => $planId,
                    'task_title' => $taskTitle,
                    'owner_name' => $ownerName,
                    'pet_name'   => $petName,
                    'type'       => 'homework',
                    'checked'    => $checked,
                ]);
            } catch (\Throwable) {}

            $this->json(['ok' => true, 'checked' => $checked]);
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/termine
     * ────────────────────────────────────────── */
    public function appointments(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT a.id, a.title, a.start_at, a.end_at,
                        a.status, a.notes, p.name AS patient_name
                   FROM `{$prefix}appointments` a
                   LEFT JOIN `{$prefix}patients` p ON p.id = a.patient_id
                  WHERE a.owner_id = ?
                  ORDER BY a.start_at DESC
                  LIMIT 50"
            );
            $stmt->execute([$ownerId]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $now = time();
            foreach ($rows as &$row) {
                $diff = 0;
                try { $diff = (new \DateTime($row['start_at'] ?? ''))->getTimestamp() - $now; }
                catch (\Throwable) {}
                $row['can_cancel'] = $diff > 86400
                    && !in_array($row['status'] ?? '', ['cancelled','storniert','completed','abgeschlossen'], true);
            }
            unset($row);

            $this->json($rows);
        } catch (\Throwable) {
            $this->json(['error' => 'Fehler'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/termine/{id}/stornieren
     * ────────────────────────────────────────── */
    public function appointmentCancel(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare("SELECT id, start_at, status FROM `{$prefix}appointments` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$id, $ownerId]);
            $appt = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$appt) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

            if (in_array($appt['status'] ?? '', ['cancelled','storniert'], true)) {
                $this->json(['error' => 'Termin ist bereits storniert.'], 409); return;
            }

            try { $diff = (new \DateTime($appt['start_at']))->getTimestamp() - time(); }
            catch (\Throwable) { $this->json(['error' => 'Ungültiges Datum'], 400); return; }

            if ($diff <= 86400) {
                $this->json(['error' => 'Eine Stornierung ist nur bis 24 Stunden vor dem Termin möglich.'], 422); return;
            }

            $pdo->prepare("UPDATE `{$prefix}appointments` SET status = 'cancelled' WHERE id = ? AND owner_id = ?")->execute([$id, $ownerId]);
            $this->json(['ok' => true]);
        } catch (\Throwable) {
            $this->json(['error' => 'Fehler'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/rechnungen
     * ────────────────────────────────────────── */
    public function invoices(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT i.id, i.invoice_number, i.issue_date AS date,
                        i.total_gross AS total_eur, i.status
                   FROM `{$prefix}invoices` i
                  WHERE i.owner_id = ?
                  ORDER BY i.issue_date DESC
                  LIMIT 50"
            );
            $stmt->execute([$ownerId]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $this->json($rows);
        } catch (\Throwable) {
            $this->json(['error' => 'Fehler'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/rechnungen/{id}/pdf
     *  Streams the invoice PDF directly (Bearer or ?token= auth).
     * ────────────────────────────────────────── */
    public function invoicePdf(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $pdo = $this->db->getPdo();

            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}invoices` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$id, $ownerId]);
            $invoice = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$invoice) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}invoice_positions` WHERE invoice_id = ? ORDER BY sort_order ASC");
            $stmt->execute([$id]);
            $positions = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}owners` WHERE id = ? LIMIT 1");
            $stmt->execute([$ownerId]);
            $owner = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;

            $patient = null;
            if (!empty($invoice['patient_id'])) {
                $stmt = $pdo->prepare("SELECT * FROM `{$prefix}patients` WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$invoice['patient_id']]);
                $patient = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
            }
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500); return;
        }

        $pdf      = $this->pdfService->generateInvoicePdf($invoice, $positions, $owner, $patient);
        $filename = 'Rechnung-' . htmlspecialchars((string)($invoice['invoice_number'] ?? $id), ENT_QUOTES) . '.pdf';

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, no-store');
        echo $pdf;
        exit;
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/rechnungen/{id}/zahlen
     *  Returns bank payment details for an open invoice.
     * ────────────────────────────────────────── */
    public function invoicePaymentInfo(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT id, invoice_number, total_gross, status FROM `{$prefix}invoices`
                  WHERE id = ? AND owner_id = ? LIMIT 1"
            );
            $stmt->execute([$id, $ownerId]);
            $invoice = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$invoice) { $this->json(['error' => 'Nicht gefunden'], 404); return; }
        } catch (\Throwable) { $this->json(['error' => 'Fehler'], 500); return; }

        $s         = $this->settings();
        $iban      = preg_replace('/\s+/', '', (string)$s->get('bank_iban', ''));
        $bic       = (string)$s->get('bank_bic', '');
        $recipient = (string)$s->get('company_name', '');
        $amount    = round((float)($invoice['total_gross'] ?? 0), 2);
        $reference = 'Rechnung ' . ($invoice['invoice_number'] ?? '');

        /* Online-Zahlung (zusätzliche Felder – bestehende bleiben unverändert) */
        $online = ['enabled' => false, 'pay_url' => null, 'paypal_url' => null, 'card' => false, 'girocode' => null];
        try {
            $pay = \App\Core\Application::getInstance()->getContainer()->get(\App\Services\OnlinePaymentService::class);
            $cfg = $pay->config();
            $payable = in_array((string)($invoice['status'] ?? ''), ['open', 'overdue'], true) && $amount > 0;
            if ($payable && $pay->anyEnabled()) {
                $online['enabled']    = true;
                $online['pay_url']    = 'https://portal.therapano.de/portal/rechnungen/' . (int)$invoice['id'] . '/bezahlen';
                $online['card']       = (bool)$cfg['stripe'];
                $online['paypal_url'] = $cfg['paypal'] ? $pay::paypalUrl($cfg['paypal'], $amount) : null;
                $online['girocode']   = $cfg['transfer'] ? $pay::epcPayload($cfg['recipient'], $cfg['iban'], $cfg['bic'], $amount, $reference) : null;
            }
        } catch (\Throwable) {}

        $this->json([
            'iban'      => $iban,
            'bic'       => $bic,
            'recipient' => $recipient,
            'amount'    => $amount,
            'reference' => $reference,
            'status'    => $invoice['status'] ?? '',
            'online'    => $online,
        ]);
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/befunde
     * ────────────────────────────────────────── */
    public function befunde(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        // Only therapeut-type practices have Befundbögen
        $practiceType = $this->settings()->get('practice_type', 'therapeut');
        if (in_array($practiceType, ['trainer', 'dogschool', 'hundeschule'], true)) {
            $this->json([]); return;
        }

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT b.id,
                        CONCAT('Befundbogen ', b.datum) AS title,
                        b.datum AS date,
                        b.created_at,
                        p.name AS patient_name
                   FROM `{$prefix}befundboegen` b
                   LEFT JOIN `{$prefix}patients` p ON p.id = b.patient_id
                  WHERE p.owner_id = ?
                  ORDER BY b.created_at DESC
                  LIMIT 50"
            );
            $stmt->execute([$ownerId]);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            $this->json($rows);
        } catch (\Throwable) {
            $this->json(['error' => 'Fehler'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/befunde/{id}/pdf
     * ────────────────────────────────────────── */
    public function befundPdf(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT b.id FROM `{$prefix}befundboegen` b
                   JOIN `{$prefix}patients` p ON p.id = b.patient_id
                  WHERE b.id = ? AND p.owner_id = ? LIMIT 1"
            );
            $stmt->execute([$id, $ownerId]);
            if (!$stmt->fetch()) { $this->json(['error' => 'Nicht gefunden'], 404); return; }
        } catch (\Throwable) { $this->json(['error' => 'Fehler'], 500); return; }

        $baseUrl = rtrim((string)$_SERVER['HTTP_HOST'], '/');
        $scheme  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $this->json(['url' => "{$scheme}://{$baseUrl}/befundboegen/{$id}/pdf"]);
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/hausaufgaben
     * ────────────────────────────────────────── */
    public function homework(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        try {
            $pdo  = $this->db->getPdo();
            $stmt = $pdo->prepare(
                "SELECT hp.id,
                        CONCAT('Übungsplan ', hp.plan_date) AS title,
                        hp.general_notes AS description,
                        hp.plan_date, hp.created_at,
                        p.name AS patient_name
                   FROM `{$prefix}portal_homework_plans` hp
                   LEFT JOIN `{$prefix}patients` p ON p.id = hp.patient_id
                  WHERE hp.owner_id = ? AND hp.status = 'active'
                  ORDER BY hp.created_at DESC
                  LIMIT 30"
            );
            $stmt->execute([$ownerId]);
            $plans = $stmt->fetchAll(\PDO::FETCH_ASSOC);

            foreach ($plans as &$plan) {
                $planId = (int)$plan['id'];
                try {
                    $s = $pdo->prepare(
                        "SELECT id, title AS name, title, description, frequency, duration
                           FROM `{$prefix}portal_homework_plan_tasks`
                          WHERE plan_id = ?
                          ORDER BY sort_order ASC"
                    );
                    $s->execute([$planId]);
                    $tasks = $s->fetchAll(\PDO::FETCH_ASSOC);
                    $plan['exercises'] = $tasks; // legacy compat
                    $plan['tasks']     = $tasks;
                } catch (\Throwable) {
                    $plan['exercises'] = [];
                    $plan['tasks']     = [];
                }
                // Häkchen des Besitzers – mit demselben Präfix wie Pläne/Aufgaben oben
                // (früher über das Repository; ein Fehler kam dort still als [] zurück).
                $plan['checks'] = $this->checksFor($prefix, $planId, $ownerId, $plan);
            }

            $this->json($plans);
        } catch (\Throwable) {
            $this->json(['error' => 'Fehler'], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/hausaufgaben/{id}/pdf
     *  Streams the homework plan PDF directly (Bearer or ?token= auth).
     * ────────────────────────────────────────── */
    public function homeworkPdf(array $params = []): void
    {
        [$user, $prefix] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $planId  = (int)($params['id'] ?? 0);

        try {
            $pdo  = $this->db->getPdo();

            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}portal_homework_plans` WHERE id = ? AND owner_id = ? LIMIT 1");
            $stmt->execute([$planId, $ownerId]);
            $plan = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$plan) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

            $tasks = $this->repo->getTasksByPlan($planId);

            $stmt = $pdo->prepare("SELECT * FROM `{$prefix}owners` WHERE id = ? LIMIT 1");
            $stmt->execute([$ownerId]);
            $owner = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;

            $patient = null;
            if (!empty($plan['patient_id'])) {
                $stmt = $pdo->prepare("SELECT * FROM `{$prefix}patients` WHERE id = ? LIMIT 1");
                $stmt->execute([(int)$plan['patient_id']]);
                $patient = $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
            }
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500); return;
        }

        $pdfContent = $this->pdfService->generateHomeworkPdf($plan, $tasks, $owner, $patient);
        $petName    = (string)($patient['name'] ?? 'Plan');
        $planDate   = date('Y-m-d', strtotime((string)($plan['plan_date'] ?? 'now')));
        $filename   = 'Hausaufgaben-' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $petName) . '-' . $planDate . '.pdf';

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdfContent));
        header('Cache-Control: private, no-store');
        echo $pdfContent;
        exit;
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/nachrichten/ungelesen
     * ────────────────────────────────────────── */
    public function unread(array $params = []): void
    {
        [$user] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        try {
            $msgRepo = new MessagingRepository($this->db);
            $this->json(['count' => $msgRepo->countUnreadForOwner($ownerId)]);
        } catch (\Throwable) {
            $this->json(['count' => 0]);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/nachrichten
     * ────────────────────────────────────────── */
    public function threads(array $params = []): void
    {
        [$user] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        try {
            $msgRepo = new MessagingRepository($this->db);
            $threads = $msgRepo->getThreadsByOwner($ownerId);
            $this->json($threads);
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/nachrichten/{id}
     * ────────────────────────────────────────── */
    public function threadShow(array $params = []): void
    {
        [$user] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        try {
            $msgRepo = new MessagingRepository($this->db);
            $thread  = $msgRepo->getThreadById($id);
            if (!$thread || (int)$thread['owner_id'] !== $ownerId) {
                $this->json(['error' => 'Nicht gefunden'], 404); return;
            }
            $messages = $msgRepo->getMessages($id);
            $msgRepo->markThreadReadByOwner($id);
            $this->json(array_merge($thread, ['messages' => $messages]));
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/nachrichten/{id}/antworten
     * ────────────────────────────────────────── */
    public function threadReply(array $params = []): void
    {
        [$user] = $this->guard();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        $body    = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $message = trim((string)($body['message'] ?? $body['body'] ?? ''));

        if ($message === '') { $this->json(['error' => 'Nachricht darf nicht leer sein'], 400); return; }

        try {
            $msgRepo = new MessagingRepository($this->db);
            $thread  = $msgRepo->getThreadById($id);
            if (!$thread || (int)$thread['owner_id'] !== $ownerId) {
                $this->json(['error' => 'Thread nicht gefunden'], 404); return;
            }
            $msgRepo->addMessage($id, 'owner', $ownerId, $message);
            $msgRepo->touchThread($id);
            $this->json(['ok' => true]);
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/nachrichten/neu
     * ────────────────────────────────────────── */
    public function threadNew(array $params = []): void
    {
        [$user] = $this->guard();
        $ownerId = (int)$user['owner_id'];

        $body    = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $subject = trim((string)($body['subject'] ?? $body['betreff'] ?? ''));
        $message = trim((string)($body['message'] ?? $body['body'] ?? ''));

        if ($subject === '' || $message === '') {
            $this->json(['error' => 'Betreff und Nachricht erforderlich'], 400); return;
        }

        try {
            $msgRepo  = new MessagingRepository($this->db);
            $threadId = $msgRepo->createThread($ownerId, $subject, 'owner');
            $msgRepo->addMessage($threadId, 'owner', $ownerId, $message);
            $this->json(['ok' => true, 'thread_id' => $threadId]);
        } catch (\Throwable $e) {
            $this->json(['error' => 'Fehler: ' . $e->getMessage()], 500);
        }
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/profil
     * ────────────────────────────────────────── */
    public function profile(array $params = []): void
    {
        [$user, $prefix] = $this->guard();

        $settings     = $this->settings();
        $practiceType = $settings->get('practice_type', 'therapeut');

        $this->json([
            'id'           => (int)$user['id'],
            'owner_id'     => (int)$user['owner_id'],
            'email'        => $user['email'],
            'name'         => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')),
            'first_name'   => $user['first_name'] ?? '',
            'last_name'    => $user['last_name']  ?? '',
            'phone'        => $user['phone']       ?? '',
            'practice_type'=> $practiceType,
            /* Ab App 2.0.2: vollständige Kontaktdaten zum Bearbeiten */
            'contact'      => $this->self()->ownerData((int)$user['owner_id']),
            'is_trainer'   => in_array($practiceType, ['trainer', 'dogschool'], true),
        ]);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/profil
     *  Body: first_name, last_name, phone, birth_date, street, zip, city
     * ────────────────────────────────────────── */
    public function profileSave(array $params = []): void
    {
        [$user] = $this->guard();
        try {
            $res = $this->self()->updateOwner((int)$user['owner_id'], $this->body());
        } catch (\Throwable $e) {
            error_log('[OwnerPortal] profileSave: ' . $e->getMessage());
            $this->json(['error' => 'Speichern fehlgeschlagen.'], 500); return;
        }
        if (!$res['ok']) { $this->json(['error' => $res['error']], 422); return; }
        $this->json(['ok' => true, 'changed' => $res['changed'], 'contact' => $this->self()->ownerData((int)$user['owner_id'])]);
    }

    /* ──────────────────────────────────────────
     *  Hundeschule (nur Trainer-Tenants, sonst 404)
     *  GET  /api/portal/mobile/hundeschule
     *  POST /api/portal/mobile/hundeschule/aufgaben/{id}           {action: done|reopen, feedback}
     *  GET  /api/portal/mobile/hundeschule/einwilligungen
     *  POST /api/portal/mobile/hundeschule/einwilligungen/{id}     {name, confirm: true}
     * ────────────────────────────────────────── */
    private function dogschoolGuard(): array
    {
        $r = $this->guard();
        if (!DogschoolPortalService::isTrainerType((string)$this->settings()->get('practice_type', 'therapeut'))) {
            $this->json(['error' => 'Nicht verfügbar'], 404);
        }
        return $r;
    }

    public function dogschool(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $ownerId = (int)$user['owner_id'];
        try {
            $svc = new DogschoolPortalService($this->db);
            $ds  = $svc->overview($ownerId);
            $ex  = $svc->planExercises($ds['plans'] ?? []);
            foreach ($ds['plans'] as &$p) {
                $weeks = [];
                foreach ($ex[(int)$p['id']] ?? [] as $w => $list) {
                    $weeks[] = ['week' => (int)$w, 'exercises' => array_values($list)];
                }
                $p['weeks'] = $weeks;
            }
            unset($p);
            $ds['homework_all'] = $svc->homework($ownerId);
            /* interne Trainer-Kennzahl nicht an Halter geben */
            unset($ds['stats']['unbilled']);
            foreach ($ds['courses'] as &$c) { unset($c['invoice_id'], $c['price_cents']); }
            unset($c);
            $this->json($ds);
        } catch (\Throwable $e) {
            error_log('[OwnerPortal] mobile dogschool: ' . $e->getMessage());
            $this->json(['error' => 'Daten konnten nicht geladen werden'], 500);
        }
    }

    public function dogschoolHomework(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $b = $this->body();
        $action = ($b['action'] ?? 'done') === 'reopen' ? 'reopen' : 'done';
        $ok = (new DogschoolPortalService($this->db))->updateHomework(
            (int)($params['id'] ?? 0), (int)$user['owner_id'], $action, (string)($b['feedback'] ?? '')
        );
        if (!$ok) {
            $this->json(['error' => 'Aufgabe nicht gefunden'], 404);
        }
        $this->json(['ok' => true, 'status' => $action === 'reopen' ? 'open' : 'done']);
    }

    private function booking(bool $withSideEffects = false): DogschoolBookingService
    {
        $c = \App\Core\Application::getInstance()->getContainer();
        $invoices = null;
        if ($withSideEffects) {
            try { $invoices = $c->get(\App\Services\DogschoolInvoiceService::class); } catch (\Throwable) {}
        }
        return new DogschoolBookingService(
            $this->db,
            new \App\Repositories\CourseRepository($this->db),
            $invoices,
            $withSideEffects ? $this->push : null
        );
    }

    /** GET /api/portal/mobile/hundeschule/kurse — buchbare Kurse */
    public function dogschoolCourses(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $this->json(['items' => $this->booking()->catalog((int)$user['owner_id'])]);
    }

    /** GET /api/portal/mobile/hundeschule/kurse/{id} — Kurs mit Terminen + Status je Hund */
    public function dogschoolCourse(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $c = $this->booking()->detail((int)($params['id'] ?? 0), (int)$user['owner_id']);
        if (!$c) {
            $this->json(['error' => 'Kurs nicht gefunden'], 404);
        }
        $this->json($c);
    }

    /** POST /api/portal/mobile/hundeschule/kurse/{id}/buchen — {patient_id} */
    public function dogschoolCourseBook(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $b   = $this->body();
        $res = $this->booking(true)->enroll((int)($params['id'] ?? 0), (int)$user['owner_id'], (int)($b['patient_id'] ?? 0));
        [$status, $msg] = match ($res['result']) {
            'enrolled'        => [200, 'Angemeldet! Die Rechnung finden Sie unter „Rechnungen“.'],
            'waitlist'        => [200, 'Sie stehen jetzt auf der Warteliste. Wir melden uns, sobald ein Platz frei wird.'],
            'already'         => [409, 'Dieser Hund ist bereits in diesem Kurs angemeldet.'],
            'already_waiting' => [409, 'Dieser Hund steht bereits auf der Warteliste.'],
            'invalid'         => [422, 'Bitte einen Hund auswählen.'],
            'not_owner'       => [404, 'Hund nicht gefunden.'],
            'not_bookable'    => [409, 'Dieser Kurs ist gerade nicht buchbar.'],
            default           => [500, 'Die Anmeldung hat nicht geklappt. Bitte melden Sie sich bei der Hundeschule.'],
        };
        $this->json(
            $status === 200 ? ['ok' => true, 'result' => $res['result'], 'message' => $msg] : ['error' => $msg, 'result' => $res['result']],
            $status
        );
    }

    /** GET /api/portal/mobile/hundeschule/pakete — Katalog + eigene Karten + Hunde */
    public function dogschoolPackages(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $this->json($this->booking()->packages((int)$user['owner_id']));
    }

    /** POST /api/portal/mobile/hundeschule/pakete/{id}/kaufen — {patient_id?} */
    public function dogschoolPackageBuy(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $b   = $this->body();
        $pid = (int)($b['patient_id'] ?? 0);
        $res = $this->booking(true)->buyPackage((int)($params['id'] ?? 0), (int)$user['owner_id'], $pid > 0 ? $pid : null, 'Halter-App');
        match ($res['result']) {
            'ok'        => $this->json(['ok' => true, 'balance_id' => $res['balance_id'], 'message' => 'Gekauft! Die Rechnung finden Sie unter „Rechnungen“.']),
            'not_found' => $this->json(['error' => 'Dieses Paket ist gerade nicht verfügbar.'], 404),
            'not_owner' => $this->json(['error' => 'Hund nicht gefunden.'], 404),
            default     => $this->json(['error' => 'Der Kauf hat nicht geklappt. Bitte melden Sie sich bei der Hundeschule.'], 500),
        };
    }

    /** POST /api/portal/mobile/hundeschule/warteliste/{id}/verlassen */
    public function dogschoolWaitlistLeave(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $ok = $this->booking()->leaveWaitlist((int)($params['id'] ?? 0), (int)$user['owner_id'], 'Halter-App');
        $ok ? $this->json(['ok' => true]) : $this->json(['error' => 'Eintrag nicht gefunden.'], 404);
    }

    public function dogschoolConsents(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $owner = $this->db->safeFetch(
            "SELECT first_name, last_name FROM `{$this->db->prefix('owners')}` WHERE id = ?",
            [(int)$user['owner_id']]
        ) ?: [];
        $this->json([
            'items'      => array_map(function (array $c): array {
                /* Bild nicht mitschicken – nur ob vorhanden */
                $c['has_signature'] = $c['signature_data'] !== null;
                unset($c['signature_data']);
                return $c;
            }, (new DogschoolPortalService($this->db))->consents((int)$user['owner_id'])),
            'owner_name' => trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? '')),
        ]);
    }

    public function dogschoolConsentSign(array $params = []): void
    {
        [$user] = $this->dogschoolGuard();
        $b = $this->body();
        $res = (new DogschoolPortalService($this->db))->signConsent(
            (int)($params['id'] ?? 0),
            (int)$user['owner_id'],
            (string)($b['name'] ?? ''),
            filter_var($b['confirm'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'Halter-App',
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            isset($b['signature']) && is_string($b['signature']) ? $b['signature'] : null
        );
        match ($res) {
            'ok'        => $this->json(['ok' => true]),
            'not_found' => $this->json(['error' => 'Einwilligung nicht gefunden'], 404),
            'invalid'   => $this->json(['error' => 'Bitte Namen eingeben und bestätigen.'], 422),
            'bad_signature' => $this->json(['error' => 'Unterschrift ungültig.'], 422),
            default     => $this->json(['error' => 'Konnte nicht gespeichert werden'], 500),
        };
    }

    /* ──────────────────────────────────────────
     *  GET /api/portal/mobile/einwilligungen
     * ────────────────────────────────────────── */
    public function consents(array $params = []): void
    {
        [$user] = $this->guard();
        $this->json(['items' => $this->self()->consents((int)$user['owner_id'])]);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/tiere/{id}
     *  Body: name, species, breed, birth_date, gender, color, chip_number, weight
     * ────────────────────────────────────────── */
    public function petSave(array $params = []): void
    {
        [$user] = $this->guard();
        $petId = (int)($params['id'] ?? 0);
        $pet   = $this->repo->getPetByIdAndOwner($petId, (int)$user['owner_id']);
        if (!$pet) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

        $res = $this->self()->validatePet($this->body());
        if (isset($res['error'])) { $this->json(['error' => $res['error']], 422); return; }
        try {
            $this->self()->updatePet($petId, $res['data']);
        } catch (\Throwable $e) {
            error_log('[OwnerPortal] petSave: ' . $e->getMessage());
            $this->json(['error' => 'Speichern fehlgeschlagen.'], 500); return;
        }
        $this->json(['ok' => true]);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/tiere/{id}/foto  (multipart, Feld "photo")
     * ────────────────────────────────────────── */
    public function petPhotoUpload(array $params = []): void
    {
        [$user] = $this->guard();
        $petId = (int)($params['id'] ?? 0);
        $pet   = $this->repo->getPetByIdAndOwner($petId, (int)$user['owner_id']);
        if (!$pet) { $this->json(['error' => 'Nicht gefunden'], 404); return; }
        if (empty($_FILES['photo'])) { $this->json(['error' => 'Kein Foto übermittelt.'], 400); return; }

        $res = $this->self()->storePetPhoto($petId, $_FILES['photo'], (int)$this->config->get('storage.max_size', 10485760));
        if (!$res['ok']) { $this->json(['error' => $res['error']], 422); return; }
        $this->json([
            'ok'        => true,
            'photo_url' => $this->appUrl() . "/api/portal/mobile/tiere/{$petId}/foto/" . rawurlencode($res['filename']),
        ]);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/tiere/{id}/verstorben
     *  Body: date (YYYY-MM-DD, optional = heute), note (optional)
     * ────────────────────────────────────────── */
    public function petDeceased(array $params = []): void
    {
        [$user] = $this->guard();
        $petId = (int)($params['id'] ?? 0);
        $pet   = $this->repo->getPetByIdAndOwner($petId, (int)$user['owner_id']);
        if (!$pet) { $this->json(['error' => 'Nicht gefunden'], 404); return; }

        $b = $this->body();
        try {
            $res = $this->self()->markDeceased($user, $pet, trim((string)($b['date'] ?? '')), (string)($b['note'] ?? ''));
        } catch (\Throwable $e) {
            error_log('[OwnerPortal] petDeceased: ' . $e->getMessage());
            $this->json(['error' => 'Speichern fehlgeschlagen.'], 500); return;
        }
        if (!$res['ok']) { $this->json(['error' => $res['error']], 422); return; }
        $this->json($res);
    }

    /* ──────────────────────────────────────────
     *  POST /api/portal/mobile/profil/passwort
     * ────────────────────────────────────────── */
    public function changePassword(array $params = []): void
    {
        [$user] = $this->guard();

        $body    = json_decode(file_get_contents('php://input') ?: '{}', true) ?? [];
        $current = (string)($body['current_password'] ?? '');
        $new     = (string)($body['password'] ?? $body['new_password'] ?? '');
        $confirm = (string)($body['confirm_password'] ?? $body['password_confirmation'] ?? '');

        if (strlen($new) < 8) { $this->json(['error' => 'Passwort muss mindestens 8 Zeichen lang sein.'], 400); return; }
        if ($new !== $confirm) { $this->json(['error' => 'Passwörter stimmen nicht überein.'], 400); return; }

        try {
            $pdo   = $this->db->getPdo();
            $table = $this->db->prefix('owner_portal_users');
            $stmt  = $pdo->prepare("SELECT password_hash FROM `{$table}` WHERE id = ? LIMIT 1");
            $stmt->execute([(int)$user['id']]);
            $row   = $stmt->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable) { $row = null; }

        if (!$row || !password_verify($current, (string)($row['password_hash'] ?? ''))) {
            $this->json(['error' => 'Aktuelles Passwort ist falsch.'], 403); return;
        }

        try {
            $pdo   = $this->db->getPdo();
            $table = $this->db->prefix('owner_portal_users');
            $stmt  = $pdo->prepare("UPDATE `{$table}` SET password_hash = ? WHERE id = ?");
            $stmt->execute([password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]), (int)$user['id']]);
        } catch (\Throwable) {
            $this->json(['error' => 'Datenbankfehler.'], 500); return;
        }

        $this->json(['success' => true]);
    }
}
