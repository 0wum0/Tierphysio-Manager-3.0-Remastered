<?php

declare(strict_types=1);

namespace Plugins\PatientInvite;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\Database;
use App\Core\Application;
use App\Repositories\SettingsRepository;
use App\Services\MailService;

class InviteController extends Controller
{
    private InviteRepository  $repo;
    private InviteMailService $mailer;
    private SettingsRepository $settingsRepository;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        Database $db,
        SettingsRepository $settingsRepository,
        MailService $mailService
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->repo               = new InviteRepository($db);
        $this->settingsRepository = $settingsRepository;
        $this->mailer             = new InviteMailService($settingsRepository, $mailService);
    }

    /* ─────────────────────────────────────────────────────────
       ADMIN: Einladung erstellen & senden
    ───────────────────────────────────────────────────────── */

    public function index(array $params = []): void
    {
        $page   = max(1, (int)$this->get('page', 1));
        $result = $this->repo->getPaginated($page, 20);

        /* Tenant-Terminologie für den Ausblenden-Dialog:
         * Trainer → Halter/Hund, Praxis → Besitzer/Patient */
        $practiceType = (string)$this->settingsRepository->get('practice_type', 'therapeut');
        $isTrainer    = ($practiceType === 'trainer');

        $this->render('@patient-invite/index.twig', [
            'page_title'   => 'Einladungslinks',
            'submissions'  => $result['items'],
            'pagination'   => $result,
            'counts'       => [
                'offen'      => $this->repo->countByStatus('offen'),
                'angenommen' => $this->repo->countByStatus('angenommen'),
                'abgelaufen' => $this->repo->countByStatus('abgelaufen'),
            ],
            'is_trainer'   => $isTrainer,
        ]);
    }

    public function send(array $params = []): void
    {
        $email = trim($this->post('email', ''));
        $phone = trim($this->post('phone', ''));
        $note  = trim($this->post('note', ''));
        $via   = $this->post('via', 'email'); /* email | whatsapp | both */

        $wantsWhatsApp = in_array($via, ['whatsapp', 'both'], true);
        $wantsEmail    = in_array($via, ['email', 'both'], true);

        /* ─── Validate ──────────────────────────────────────────
         * E-Mail ist nur bei 'email' und 'both' Pflicht.
         * Telefonnummer ist bei 'whatsapp' NICHT Pflicht — der universelle
         * wa.me/?text=... Share-Link funktioniert auch ohne Nummer
         * (User wählt Empfänger in WhatsApp selbst). */
        $errors = [];
        if ($wantsEmail && (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            $errors[] = 'Gültige E-Mail-Adresse erforderlich.';
        }
        if (!$wantsEmail && !$wantsWhatsApp) {
            $errors[] = 'Ungültiger Versand-Kanal.';
        }

        if (!empty($errors)) {
            if ($this->isAjax()) {
                $this->json(['ok' => false, 'errors' => $errors], 422);
                return;
            }
            $this->session->flash('error', implode(' ', $errors));
            $this->redirect('/einladungen');
            return;
        }

        /* Generate token + persist invite (bestehende Logik, unverändert) */
        $token     = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', strtotime('+30 days'));
        $user      = $this->session->getUser();

        $inviteId = $this->repo->create([
            'token'      => $token,
            'email'      => $email,
            'phone'      => $phone,
            'note'       => $note,
            'status'     => 'offen',
            'sent_via'   => $via,
            'created_by' => $user['id'] ?? null,
            'expires_at' => $expiresAt,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $inviteUrl = $this->buildInviteUrl($token);

        /* E-Mail versenden, wenn gewählt */
        $mailWarning = null;
        if ($wantsEmail && !empty($email)) {
            $sent = $this->mailer->sendInviteEmail($email, $inviteUrl, $note);
            if (!$sent) {
                $mailWarning = 'Einladung erstellt, aber E-Mail konnte nicht gesendet werden. Link: ' . $inviteUrl;
            }
        }

        /* WhatsApp-URL bauen, wenn gewählt. Phone darf leer sein → universeller
         * wa.me-Share-Link. Der Einladungs-Datensatz existiert zu diesem
         * Zeitpunkt bereits in der DB — er erscheint also sofort unter
         * "Einladungen", unabhängig davon ob der User WhatsApp tatsächlich
         * öffnet oder den Vorgang abbricht. */
        $whatsappUrl = null;
        if ($wantsWhatsApp) {
            $appName     = (string)$this->settingsRepository->get('company_name', 'Tierphysio Manager');
            $whatsappUrl = $this->mailer->buildWhatsAppUrl($phone, $inviteUrl, $appName, $note);
        }

        /* AJAX: JSON mit whatsapp_url zurückgeben, damit das Frontend
         * WhatsApp direkt öffnen kann. Legacy-Form-Submit: Flash + Redirect. */
        if ($this->isAjax()) {
            $this->json([
                'ok'           => true,
                'id'           => $inviteId,
                'invite_url'   => $inviteUrl,
                'whatsapp_url' => $whatsappUrl,
                'warning'      => $mailWarning,
            ], 201);
            return;
        }

        if ($mailWarning !== null) {
            $this->session->flash('warning', $mailWarning);
        } else {
            $this->session->flash('success', 'Einladung wurde erfolgreich erstellt.');
        }
        $this->redirect('/einladungen');
    }

    /* Returns the WhatsApp URL as JSON for the UI to open.
     * Funktioniert auch, wenn keine Telefonnummer gesetzt ist — der
     * universelle wa.me/?text=...-Link öffnet WhatsApp und lässt den
     * Empfänger vom User manuell auswählen. */
    public function whatsappUrl(array $params = []): void
    {
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }

        $inviteUrl = $this->buildInviteUrl((string)$invite['token']);
        $appName   = (string)$this->settingsRepository->get('company_name', 'Tierphysio Manager');
        $phone     = (string)($invite['phone'] ?? '');
        $note      = (string)($invite['note']  ?? '');
        $waUrl     = $this->mailer->buildWhatsAppUrl($phone, $inviteUrl, $appName, $note);

        $this->json(['ok' => true, 'url' => $waUrl]);
    }

    public function copyLink(array $params = []): void
    {
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }
        $inviteUrl = $this->buildInviteUrl((string)$invite['token']);
        $this->json(['ok' => true, 'url' => $inviteUrl]);
    }

    public function update(array $params = []): void
    {
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }
        if ($invite['status'] !== 'offen') {
            $this->json(['ok' => false, 'error' => 'Nur offene Einladungen können bearbeitet werden.'], 422);
            return;
        }

        $phone = trim($this->post('phone', $invite['phone'] ?? ''));
        $note  = trim($this->post('note',  $invite['note']  ?? ''));

        $db  = Application::getInstance()->getContainer()->get(Database::class);
        $pdo = $db->getPdo();
        $pdo->prepare("UPDATE `{$db->prefix('patient_invite_tokens')}` SET phone = ?, note = ? WHERE id = ?")
            ->execute([$phone, $note, (int)$params['id']]);

        $this->json(['ok' => true]);
    }

    public function revoke(array $params = []): void
    {
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }

        $db  = Application::getInstance()->getContainer()->get(Database::class);
        $pdo = $db->getPdo();
        $stmt = $pdo->prepare("UPDATE `{$db->prefix('patient_invite_tokens')}` SET status = 'abgelaufen' WHERE id = ?");
        $stmt->execute([$params['id']]);

        $this->json(['ok' => true]);
    }

    /**
     * Soft-Delete: Eintrag aus der Einladungs-Liste ausblenden.
     * Übernommene Einladungen (angenommen, abgelaufen, abgelehnt) können so
     * aus der Inbox entfernt werden — der Tierhalter/Hund (bzw. Besitzer/Patient)
     * und die Einladung selbst bleiben in der DB erhalten.
     */
    public function hide(array $params = []): void
    {
        $this->validateCsrf();

        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }

        $this->repo->hide((int)$params['id']);

        $this->json([
            'ok'      => true,
            'message' => 'Die Einladung wurde aus der Liste ausgeblendet. Der Tierhalter und sein Hund (bzw. Besitzer und Patient) bleiben vollständig erhalten.',
        ]);
    }

    public function acceptAdmin(array $params = []): void
    {
        $this->validateCsrf();
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }
        if ($invite['status'] !== 'offen') {
            $this->json(['ok' => false, 'error' => 'Einladung ist nicht mehr offen'], 422);
            return;
        }

        $db  = Application::getInstance()->getContainer()->get(Database::class);
        $pdo = $db->getPdo();
        $pdo->prepare(
            "UPDATE `{$db->prefix('patient_invite_tokens')}` SET status = 'angenommen', accepted_at = NOW() WHERE id = ?"
        )->execute([$params['id']]);

        $this->json(['ok' => true]);
    }

    public function rejectAdmin(array $params = []): void
    {
        $this->validateCsrf();
        $invite = $this->repo->findById((int)$params['id']);
        if (!$invite) {
            $this->json(['ok' => false, 'error' => 'Nicht gefunden'], 404);
            return;
        }
        if ($invite['status'] !== 'offen') {
            $this->json(['ok' => false, 'error' => 'Einladung ist nicht mehr offen'], 422);
            return;
        }

        $db  = Application::getInstance()->getContainer()->get(Database::class);
        $pdo = $db->getPdo();
        $pdo->prepare(
            "UPDATE `{$db->prefix('patient_invite_tokens')}` SET status = 'abgelaufen' WHERE id = ?"
        )->execute([$params['id']]);

        $this->json(['ok' => true]);
    }

    /* ─────────────────────────────────────────────────────────
       PUBLIC: Magic Link Landing — Besitzer klickt den Link
    ───────────────────────────────────────────────────────── */

    public function landing(array $params = []): void
    {
        $token  = $params['token'] ?? '';
        $this->applyTenantContextForToken($token);
        $invite = $this->repo->findByToken($token);

        /* Abgelaufen / unbekannt / bereits benutzt: Anmeldung wird NIE blockiert.
           Ist die Praxis bekannt (tid oder gefundener Token), geht es auf den normalen
           Anmeldebogen weiter – dort steht ein freundlicher Hinweis. */
        $valid = $invite && $this->repo->isTokenValid($token) && ($invite['status'] ?? '') !== 'angenommen';
        if (!$valid) {
            $tidParam = trim((string)($_GET['tid'] ?? ''));
            $known    = $tidParam !== '' || $invite;
            if ($known) {
                try {
                    $dbX  = Application::getInstance()->getContainer()->get(Database::class);
                    $slugX = \Plugins\PatientIntake\IntakeController::deriveSlugFromPrefix($dbX->getPrefix());
                } catch (\Throwable) { $slugX = ''; }
                if ($slugX !== '') {
                    error_log('[Einladung] landing: Token nicht (mehr) gültig → normaler Anmeldebogen (token=' . substr($token, 0, 8) . '…, gefunden=' . ($invite ? 'ja:' . ($invite['status'] ?? '?') : 'nein') . ')');
                    $this->redirect('/anmeldung/' . rawurlencode($slugX) . '?invite=' . rawurlencode($token));
                    return;
                }
            }
            $this->renderPublic($invite && ($invite['status'] ?? '') === 'angenommen' ? '@patient-invite/already_used.twig' : '@patient-invite/invalid.twig', [
                'page_title' => 'Link ungültig',
                'invite'     => $invite,
            ]);
            return;
        }

        /* Einladung führt auf den VOLLEN Anmeldebogen der Praxis (inkl. Logo, Datenschutz, Behandlungsvertrag).
           Der Link bleibt gleich (/einladung/{token}); wir leiten auf /anmeldung/{slug}?invite={token} weiter.
           Nur wenn sich kein Praxis-Slug ableiten lässt, greift das alte Kurzformular als Notnagel. */
        try {
            $dbForSlug = Application::getInstance()->getContainer()->get(Database::class);
            $slug = \Plugins\PatientIntake\IntakeController::deriveSlugFromPrefix($dbForSlug->getPrefix());
            /* Ohne aktives Anmelde-Plugin existiert die Zielseite nicht → Kurzformular */
            $enabled = json_decode((string)@file_get_contents(dirname(__DIR__) . '/enabled.json'), true);
            if (is_array($enabled) && !in_array('patient-intake', $enabled, true) && !isset($enabled['patient-intake'])) { $slug = ''; }
        } catch (\Throwable) {
            $slug = '';
        }
        if ($slug !== '') {
            $this->redirect('/anmeldung/' . rawurlencode($slug) . '?invite=' . rawurlencode($token));
            return;
        }

        /* Notnagel: pre-filled Kurzformular */
        $this->renderPublic('@patient-invite/form.twig', [
            'page_title' => 'Anmeldung',
            'token'      => $token,
            'invite'     => $invite,
            'csrf_token' => $this->session->generateCsrfToken(),
        ]);
    }

    public function submit(array $params = []): void
    {
        /* Detect AJAX: X-Requested-With may be stripped by some Apache configs */
        $wantsJson = $this->isAjax()
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');

        $token  = $params['token'] ?? '';
        $this->applyTenantContextForToken($token);
        error_log('[PatientInvite] submit() called, token=' . substr($token, 0, 8) . '... wantsJson=' . ($wantsJson ? 'yes' : 'no') . ' method=' . ($_SERVER['REQUEST_METHOD'] ?? '?'));
        $invite = $this->repo->findByToken($token);

        if (!$invite || !$this->repo->isTokenValid($token)) {
            http_response_code(410);
            $this->renderPublic('@patient-invite/invalid.twig', [
                'page_title' => 'Link ungültig',
                'invite'     => $invite,
            ]);
            return;
        }

        /* Validate input */
        $data   = $this->buildFormData();
        $errors = $this->validateFormData($data);

        if (!empty($errors)) {
            if ($wantsJson) {
                $this->json(['ok' => false, 'errors' => $errors], 422);
                return;
            }
            $this->renderPublic('@patient-invite/form.twig', [
                'page_title' => 'Anmeldung',
                'token'      => $token,
                'invite'     => $invite,
                'errors'     => $errors,
                'old'        => $data,
                'csrf_token' => $this->session->generateCsrfToken(),
            ]);
            return;
        }

        /* Photo upload */
        $photoFilename = '';
        if (isset($_FILES['patient_photo']) && $_FILES['patient_photo']['error'] === UPLOAD_ERR_OK) {
            $photoFilename = $this->handlePhotoUpload();
        }

        try {
            $db  = Application::getInstance()->getContainer()->get(Database::class);
            $pdo = $db->getPdo();
            /* Spalten VOR der Transaktion sicherstellen (ALTER TABLE würde sie implizit beenden) */
            try { (new \App\Services\GdprConsentHeal($db))->ensureColumns(); } catch (\Throwable $e) { error_log('[gdpr] ensureColumns: ' . $e->getMessage()); }
            $pdo->beginTransaction();

            /* 1. Find or create owner */
            $stmt = $pdo->prepare("SELECT id FROM `{$db->prefix('owners')}` WHERE email = ? LIMIT 1");
            $stmt->execute([$data['owner_email']]);
            $existingOwner = $stmt->fetch(\PDO::FETCH_ASSOC);

            if ($existingOwner) {
                $ownerId = (int)$existingOwner['id'];
                /* Ticket #62: Zustimmung aus dem Formular auch beim bestehenden Tierhalter
                 * festhalten (nie bei ausdrücklichem Widerruf, nie Datum überschreiben). */
                try {
                    $pdo->prepare(
                        "UPDATE `{$db->prefix('owners')}` SET gdpr_consent = 1,
                                gdpr_consent_at = COALESCE(gdpr_consent_at, ?, NOW()),
                                gdpr_consent_source = COALESCE(gdpr_consent_source, 'einladungslink')
                          WHERE id = ? AND (gdpr_consent IS NULL OR gdpr_consent = 0) AND gdpr_revoked_at IS NULL"
                    )->execute([null, $ownerId]);
                } catch (\Throwable $e) {
                    error_log('[gdpr] bestehender Tierhalter: ' . $e->getMessage());
                }
            } else {
                /* 11 Spalten ↔ 11 Werte: 7 Platzhalter für die Besitzer-Daten
                 * + 4 Literale (gdpr_consent=1, gdpr_consent_at=NOW(),
                 *   created_at=NOW(), updated_at=NOW()).
                 * Früher stand hier ein überzähliges `?` vor dem Literal `1`,
                 * wodurch 12 Werte an 11 Spalten gegeben wurden → SQLSTATE 21S01. */
                $ins = $pdo->prepare(
                    "INSERT INTO `{$db->prefix('owners')}` (first_name, last_name, email, phone, street, zip, city, gdpr_consent, gdpr_consent_at, created_at, updated_at)
                     VALUES (?,?,?,?,?,?,?,1,NOW(),NOW(),NOW())"
                );
                $ins->execute([
                    $data['owner_first_name'],
                    $data['owner_last_name'],
                    $data['owner_email'],
                    $data['owner_phone'],
                    $data['owner_street'] ?? '',
                    $data['owner_zip']    ?? '',
                    $data['owner_city']   ?? '',
                ]);
                $ownerId = (int)$pdo->lastInsertId();
            }

            /* 2. Copy photo to patients storage */
            $patientPhoto = '';
            if (!empty($photoFilename)) {
                try {
                    $src    = tenant_storage_path('intake/' . $photoFilename);
                    $dstDir = tenant_storage_path('patients');
                    if (!is_dir($dstDir)) mkdir($dstDir, 0755, true);
                    $dst = $dstDir . '/' . $photoFilename;
                    if (file_exists($src)) {
                        copy($src, $dst);
                        $patientPhoto = $photoFilename;
                    }
                } catch (\Throwable) {
                    /* Photo copy failed — continue without photo */
                }
            }

            /* 3. Create patient — directly active */
            $ins2 = $pdo->prepare(
                "INSERT INTO `{$db->prefix('patients')}` (name, species, breed, gender, birth_date, color, chip_number, owner_id, photo, status, created_at, updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,'aktiv',NOW(),NOW())"
            );
            $allowedGenders = ['männlich', 'weiblich', 'kastriert', 'sterilisiert', 'unbekannt'];
            $gender = in_array($data['patient_gender'] ?? '', $allowedGenders, true)
                ? $data['patient_gender']
                : 'unbekannt';

            $ins2->execute([
                $data['patient_name'],
                $data['patient_species'],
                $data['patient_breed']     ?? '',
                $gender,
                $data['patient_birth_date'] ?: null,
                $data['patient_color']     ?? '',
                $data['patient_chip']      ?? '',
                $ownerId,
                $patientPhoto,
            ]);
            $patientId = (int)$pdo->lastInsertId();

            $pdo->commit();

            /* 4. Mark token as used — separate try so DB data is already saved */
            try {
                $this->repo->accept($token, $patientId, $ownerId);
            } catch (\Throwable $e2) {
                /* accept() failed (e.g. column missing) — try minimal status update */
                error_log('[PatientInvite] accept() failed: ' . $e2->getMessage());
                try {
                    $pdo->prepare("UPDATE `{$db->prefix('patient_invite_tokens')}` SET status = 'angenommen' WHERE token = ?")
                        ->execute([$token]);
                } catch (\Throwable) {}
            }

        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[PatientInvite] submit error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n" . $e->getTraceAsString());
            if ($wantsJson) {
                $this->json(['ok' => false, 'error' => $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'], 500);
                return;
            }
            $this->renderPublic('@patient-invite/form.twig', [
                'page_title' => 'Anmeldung',
                'token'      => $token,
                'invite'     => $invite,
                'errors'     => ['Ein Fehler ist aufgetreten. Bitte versuchen Sie es erneut.'],
                'old'        => $data,
                'csrf_token' => $this->session->generateCsrfToken(),
            ]);
            return;
        }

        if ($wantsJson) {
            $this->json(['ok' => true, 'redirect' => '/einladung/' . $token . '/danke']);
            return;
        }
        $this->redirect('/einladung/' . $token . '/danke');
    }

    public function testSubmit(array $params = []): void
    {
        $token  = $params['token'] ?? '';
        $this->applyTenantContextForToken($token);
        $invite = $this->repo->findByToken($token);
        $valid  = $this->repo->isTokenValid($token);

        $result = [
            'token_found'  => (bool)$invite,
            'token_valid'  => $valid,
            'token_status' => $invite['status'] ?? null,
            'token_expires'=> $invite['expires_at'] ?? null,
            'server_time'  => date('Y-m-d H:i:s'),
        ];

        if ($invite && $valid) {
            try {
                $db  = Application::getInstance()->getContainer()->get(Database::class);
                $pdo = $db->getPdo();
                $result['db_connected'] = true;

                /* Dry-run owner lookup */
                $stmt = $pdo->prepare("SELECT id FROM `{$db->prefix('owners')}` WHERE email = ? LIMIT 1");
                $stmt->execute(['__dryrun_test@example.com']);
                $result['owners_query_ok'] = true;

                /* Check patients table columns */
                $cols = array_column($pdo->query("SHOW COLUMNS FROM `{$db->prefix('patients')}`")->fetchAll(\PDO::FETCH_ASSOC), 'Field');
                $result['patients_columns'] = $cols;

            } catch (\Throwable $e) {
                $result['db_error'] = $e->getMessage();
            }
        }

        $this->json($result);
    }

    public function diagnose(array $params = []): void
    {
        $db  = Application::getInstance()->getContainer()->get(Database::class);
        $pdo = $db->getPdo();

        $cols = $pdo->query("SHOW COLUMNS FROM `{$db->prefix('patient_invite_tokens')}`")->fetchAll(\PDO::FETCH_ASSOC);
        $colNames = array_column($cols, 'Field');

        $recent = $pdo->query("SELECT id, token, status, accepted_patient_id, accepted_owner_id, expires_at, accepted_at FROM `{$db->prefix('patient_invite_tokens')}` ORDER BY id DESC LIMIT 5")->fetchAll(\PDO::FETCH_ASSOC);

        $this->json([
            'table_columns'     => $colNames,
            'has_accepted_cols' => in_array('accepted_patient_id', $colNames),
            'recent_tokens'     => $recent,
            'php_version'       => PHP_VERSION,
            'storage_writable'  => is_writable(STORAGE_PATH),
        ]);
    }

    public function thankYou(array $params = []): void
    {
        $token  = $params['token'] ?? '';
        $this->applyTenantContextForToken($token);
        $invite = $this->repo->findByToken($token);

        $this->renderPublic('@patient-invite/thankyou.twig', [
            'page_title' => 'Willkommen!',
            'invite'     => $invite,
        ]);
    }

    /* ─────────────────────────────────────────────────────────
       Helpers
    ───────────────────────────────────────────────────────── */

    private function renderPublic(string $template, array $data = []): void
    {
        /* Öffentliche Einladungsseiten laufen AUSSERHALB einer Login-Session,
         * deshalb sind die normalen Application-Bootstraps (features, is_trainer,
         * global_settings) nicht gesetzt. Hier reichen wir die minimal nötigen
         * Twig-Variablen selbst durch, damit das Template den Inviter anzeigen
         * und die Labels tenant-type-spezifisch umschalten kann. */
        $companyName  = (string)$this->settingsRepository->get('company_name', '');
        $practiceType = (string)$this->settingsRepository->get('practice_type', 'therapeut');

        $this->view->render($template, array_merge([
            'csrf_token'   => $this->session->generateCsrfToken(),
            'tenant_name'  => $companyName,
            'company_name' => $companyName,
            'is_trainer'   => ($practiceType === 'trainer'),
        ], $data));
    }

    private function buildFormData(): array
    {
        return [
            'owner_first_name'   => $this->sanitize($this->post('owner_first_name', '')),
            'owner_last_name'    => $this->sanitize($this->post('owner_last_name', '')),
            'owner_email'        => filter_var($this->post('owner_email', ''), FILTER_SANITIZE_EMAIL),
            'owner_phone'        => $this->sanitize($this->post('owner_phone', '')),
            'owner_street'       => $this->sanitize($this->post('owner_street', '')),
            'owner_zip'          => $this->sanitize($this->post('owner_zip', '')),
            'owner_city'         => $this->sanitize($this->post('owner_city', '')),
            'patient_name'       => $this->sanitize($this->post('patient_name', '')),
            'patient_species'    => $this->sanitize($this->post('patient_species', '')),
            'patient_breed'      => $this->sanitize($this->post('patient_breed', '')),
            'patient_gender'     => $this->sanitize($this->post('patient_gender', '')),
            'patient_birth_date' => $this->post('patient_birth_date') ?: null,
            'patient_color'      => $this->sanitize($this->post('patient_color', '')),
            'patient_chip'       => $this->sanitize($this->post('patient_chip', '')),
        ];
    }

    private function validateFormData(array $data): array
    {
        $errors = [];
        if (empty($data['owner_first_name'])) $errors[] = 'Vorname des Besitzers ist erforderlich.';
        if (empty($data['owner_last_name']))  $errors[] = 'Nachname des Besitzers ist erforderlich.';
        if (empty($data['owner_email']) || !filter_var($data['owner_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Gültige E-Mail-Adresse ist erforderlich.';
        }
        if (empty($data['owner_phone']))   $errors[] = 'Telefonnummer ist erforderlich.';
        if (empty($data['owner_street']) || empty($data['owner_zip']) || empty($data['owner_city'])) {
            $errors[] = 'Bitte vollständige Adresse angeben (Straße und Hausnummer, PLZ, Ort).';
        }
        if (empty($data['patient_name']))  $errors[] = 'Name des Tieres ist erforderlich.';
        if (empty($data['patient_species'])) $errors[] = 'Tierart ist erforderlich.';
        return $errors;
    }

    private function handlePhotoUpload(): string
    {
        $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $file    = $_FILES['patient_photo'];
        if ($file['size'] > 8 * 1024 * 1024) return '';

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if (!in_array($mimeType, $allowed, true)) return '';

        $ext = match($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'gif',
        };

        $dir = tenant_storage_path('intake');
        if (!is_dir($dir)) mkdir($dir, 0755, true);

        $filename = 'invite_' . uniqid() . '.' . $ext;
        if (move_uploaded_file($file['tmp_name'], $dir . '/' . $filename)) {
            return $filename;
        }
        return '';
    }

    private function buildInviteUrl(string $token): string
    {
        $appUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
        $tid    = $this->currentTenantTid();
        $query  = $tid !== '' ? ('?tid=' . rawurlencode($tid)) : '';
        return $appUrl . '/einladung/' . $token . $query;
    }

    private function currentTenantTid(): string
    {
        $db = Application::getInstance()->getContainer()->get(Database::class);
        $prefix = $db->getPrefix();
        if ($prefix === '' || !str_starts_with($prefix, 't_')) {
            return '';
        }
        return trim(substr($prefix, 2), '_');
    }

    private function applyTenantContextForToken(string $token): void
    {
        $db = Application::getInstance()->getContainer()->get(Database::class);
        $tid = trim((string)($_GET['tid'] ?? ''));

        if ($tid !== '') {
            $db->setPrefix('t_' . trim($tid, '_') . '_');
            return;
        }

        $prefix = $this->findTenantPrefixByInviteToken($token);
        if ($prefix !== '') {
            $db->setPrefix($prefix);
        }
    }

    private function findTenantPrefixByInviteToken(string $token): string
    {
        if ($token === '') {
            return '';
        }

        try {
            $db  = Application::getInstance()->getContainer()->get(Database::class);
            $pdo = $db->getPdo();

            $stmt = $pdo->prepare(
                "SELECT table_name FROM information_schema.tables
                  WHERE table_schema = DATABASE()
                    AND table_name LIKE 't\\_%\\_patient_invite_tokens'
                  ORDER BY table_name ASC"
            );
            $stmt->execute();
            $tables = $stmt->fetchAll(\PDO::FETCH_COLUMN);

            foreach ($tables as $table) {
                $s = $pdo->prepare("SELECT id FROM `{$table}` WHERE token = ? LIMIT 1");
                $s->execute([$token]);
                if ($s->fetch(\PDO::FETCH_ASSOC)) {
                    return substr((string)$table, 0, -strlen('patient_invite_tokens'));
                }
            }
        } catch (\Throwable) {}

        return '';
    }
}
