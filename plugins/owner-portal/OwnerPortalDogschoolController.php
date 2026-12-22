<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\SettingsRepository;

/**
 * OwnerPortalDogschoolController — Hundeschul-Bereich im Besitzerportal.
 *
 * Nur für Trainer-Tenants (practice_type = trainer); sonst 404.
 * Alle Daten werden strikt auf den eingeloggten Halter eingeschränkt
 * (owner_id aus der Portal-Session, Hunde über patients.owner_id).
 *
 * Routen (ServiceProvider::registerRoutes):
 *   GET  /portal/training                         → training
 *   POST /portal/training/aufgaben/{id}           → homeworkUpdate
 *   GET  /portal/einwilligungen                   → consents
 *   POST /portal/einwilligungen/{id}/unterschreiben → consentSign
 */
class OwnerPortalDogschoolController extends Controller
{
    private OwnerPortalRepository $repo;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly Database $db,
        private readonly SettingsRepository $settingsRepository,
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->repo = new OwnerPortalRepository($db);
    }

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    private function requireTrainerTenant(): void
    {
        if (!DogschoolPortalService::isTrainerType((string)$this->settingsRepository->get('practice_type', 'therapeut'))) {
            $this->abort(404);
            exit;
        }
    }

    /** @return array<string,mixed> */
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

    /** @param array<string,mixed> $user */
    private function portalBase(array $user): array
    {
        $unread = 0;
        try {
            $unread = (new MessagingRepository($this->db))->countUnreadForOwner((int)$user['owner_id']);
        } catch (\Throwable) {}
        return [
            'portal_user'         => $user,
            'portal_unread_count' => $unread,
            'csrf_token'          => $this->session->generateCsrfToken(),
            'show_homework_nav'   => ($this->settingsRepository->get('portal_show_homework', '1') === '1'),
            'is_trainer_tenant'   => true,
        ];
    }

    private function checkCsrf(): bool
    {
        return $this->session->validateCsrfToken((string)$this->post('_csrf_token', ''));
    }

    /* ═══════════════════ Training: Pläne + Hausaufgaben ═══════════════════ */

    /** GET /portal/training */
    public function training(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];

        $svc           = new DogschoolPortalService($this->db);
        $ds            = $svc->overview($ownerId);
        $planExercises = $svc->planExercises($ds['plans']);
        $homework      = $svc->homework($ownerId);

        $this->render('@owner-portal/owner_training.twig', array_merge($this->portalBase($user), [
            'page_title'     => 'Training',
            'active_nav'     => 'training',
            'ds'             => $ds,
            'plan_exercises' => $planExercises,
            'homework'       => $homework,
            'flash_success'  => $this->session->getFlash('success'),
            'flash_error'    => $this->session->getFlash('error'),
        ]));
    }

    /** POST /portal/training/aufgaben/{id} — als erledigt markieren / wieder öffnen, mit Rückmeldung */
    public function homeworkUpdate(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        if (!$this->checkCsrf()) {
            $this->session->flash('error', 'Sitzung abgelaufen – bitte erneut versuchen.');
            $this->redirect('/portal/training');
            return;
        }
        $action = (string)$this->post('action', 'done');
        $ok = (new DogschoolPortalService($this->db))->updateHomework(
            (int)($params['id'] ?? 0), (int)$user['owner_id'], $action, (string)$this->post('owner_feedback', '')
        );
        if (!$ok) {
            $this->abort(404);
            return;
        }
        $this->session->flash('success', $action === 'reopen' ? 'Aufgabe wieder geöffnet.' : 'Super – Aufgabe als erledigt markiert. 🐾');
        $this->redirect('/portal/training#aufgaben');
    }

    /* ═══════════════════ Einwilligungen ═══════════════════ */

    /** GET /portal/einwilligungen */
    public function consents(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        $rows = (new DogschoolPortalService($this->db))->consents((int)$user['owner_id']);
        $owner = $this->db->safeFetch(
            "SELECT first_name, last_name FROM `{$this->t('owners')}` WHERE id = ?",
            [(int)$user['owner_id']]
        ) ?: [];

        $this->render('@owner-portal/owner_consents.twig', array_merge($this->portalBase($user), [
            'page_title'    => 'Einwilligungen',
            'active_nav'    => 'einwilligungen',
            'consents'      => $rows,
            'owner_name'    => trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? '')),
            'flash_success' => $this->session->getFlash('success'),
            'flash_error'   => $this->session->getFlash('error'),
        ]));
    }

    /** POST /portal/einwilligungen/{id}/unterschreiben — digitale Zustimmung (Name + Bestätigung) */
    public function consentSign(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user    = $this->requireOwnerAuth();
        $ownerId = (int)$user['owner_id'];
        $id      = (int)($params['id'] ?? 0);

        if (!$this->checkCsrf()) {
            $this->session->flash('error', 'Sitzung abgelaufen – bitte erneut versuchen.');
            $this->redirect('/portal/einwilligungen');
            return;
        }
        /* Im Web-Portal ist die Unterschrift Pflicht (Feld im Formular) */
        if (trim((string)$this->post('signature_data', '')) === '') {
            $this->session->flash('error', 'Bitte unterschreibe im Feld mit Finger oder Maus.');
            $this->redirect('/portal/einwilligungen#c' . $id);
            return;
        }
        $res = (new DogschoolPortalService($this->db))->signConsent(
            $id, $ownerId,
            (string)$this->post('signature_name', ''),
            (string)$this->post('confirm', '') === '1',
            'Besitzerportal',
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            (string)$this->post('signature_data', '') ?: null
        );
        if ($res === 'not_found') {
            $this->abort(404);
            return;
        }
        match ($res) {
            'ok'      => $this->session->flash('success', 'Danke! Deine Einwilligung ist gespeichert.'),
            'bad_signature' => $this->session->flash('error', 'Die Unterschrift konnte nicht gelesen werden. Bitte noch einmal unterschreiben.'),
            'invalid' => $this->session->flash('error', 'Bitte gib deinen vollständigen Namen ein und bestätige, dass du den Text gelesen hast.'),
            default   => $this->session->flash('error', 'Die Einwilligung konnte nicht gespeichert werden. Bitte versuche es erneut.'),
        };
        $this->redirect('/portal/einwilligungen#c' . $id);
    }
}
