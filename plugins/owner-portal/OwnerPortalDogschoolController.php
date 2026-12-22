<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\ConsentRepository;
use App\Repositories\SettingsRepository;
use App\Services\DogProfileService;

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
        $type = strtolower((string)$this->settingsRepository->get('practice_type', 'therapeut'));
        if ($type !== 'trainer') {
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

        $ds = (new DogProfileService($this->db))->forOwner($ownerId);

        /* Übungen je zugewiesenem Plan (nur Pläne der eigenen Hunde) */
        $planExercises = [];
        foreach ($ds['plans'] as $p) {
            $rows = $this->db->safeFetchAll(
                "SELECT pe.week_number, pe.session_number, pe.target_repetitions, pe.target_duration_minutes, pe.notes,
                        ex.id AS exercise_id, ex.name, ex.description, ex.instructions, ex.video_url, ex.difficulty,
                        (SELECT MAX(pg.mastery_level) FROM `{$this->t('dogschool_training_progress')}` pg
                          WHERE pg.assignment_id = ? AND pg.exercise_id = ex.id) AS mastery
                   FROM `{$this->t('dogschool_plan_exercises')}` pe
                   JOIN `{$this->t('dogschool_exercises')}` ex ON ex.id = pe.exercise_id
                  WHERE pe.plan_id = ?
                  ORDER BY pe.week_number, pe.session_number, pe.sort_order, pe.id",
                [(int)$p['id'], (int)$p['plan_id']]
            );
            $weeks = [];
            $seen  = [];
            foreach ($rows as $r) {
                $key = (int)$r['week_number'] . '-' . (int)$r['exercise_id'];
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $r['video_url'] = self::safeUrl($r['video_url'] ?? null);
                $weeks[(int)$r['week_number']][] = $r;
            }
            ksort($weeks);
            $planExercises[(int)$p['id']] = $weeks;
        }

        /* Hausaufgaben: offene + die letzten erledigten */
        $homework = $this->db->safeFetchAll(
            "SELECT h.id, h.title, h.description, h.due_date, h.status, h.owner_feedback, h.completed_at,
                    pt.name AS patient_name, ex.name AS exercise_name, ex.instructions, ex.video_url
               FROM `{$this->t('dogschool_homework')}` h
               JOIN `{$this->t('patients')}` pt ON pt.id = h.patient_id AND pt.owner_id = ?
          LEFT JOIN `{$this->t('dogschool_exercises')}` ex ON ex.id = h.exercise_id
              WHERE h.status = 'open' OR h.completed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
              ORDER BY h.status = 'open' DESC, h.due_date IS NULL, h.due_date, h.completed_at DESC
              LIMIT 60",
            [$ownerId]
        );
        foreach ($homework as &$h) {
            $h['video_url'] = self::safeUrl($h['video_url'] ?? null);
            $h['late'] = $h['status'] === 'open' && $h['due_date'] && strtotime((string)$h['due_date']) < strtotime('today');
        }
        unset($h);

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
        $id      = (int)($params['id'] ?? 0);
        $ownerId = (int)$user['owner_id'];
        $own = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$this->t('dogschool_homework')}` h
               JOIN `{$this->t('patients')}` pt ON pt.id = h.patient_id
              WHERE h.id = ? AND pt.owner_id = ?",
            [$id, $ownerId]
        );
        if ($own !== 1) {
            $this->abort(404);
            return;
        }
        $action   = (string)$this->post('action', 'done');
        $feedback = trim(mb_substr(strip_tags((string)$this->post('owner_feedback', '')), 0, 1000));

        if ($action === 'reopen') {
            $this->db->safeExecute(
                "UPDATE `{$this->t('dogschool_homework')}` SET status = 'open', completed_at = NULL, updated_at = NOW() WHERE id = ?",
                [$id]
            );
            $this->session->flash('success', 'Aufgabe wieder geöffnet.');
        } else {
            $this->db->safeExecute(
                "UPDATE `{$this->t('dogschool_homework')}`
                    SET status = 'done', completed_at = NOW(), owner_feedback = ?, updated_at = NOW()
                  WHERE id = ?",
                [$feedback !== '' ? $feedback : null, $id]
            );
            $this->session->flash('success', 'Super – Aufgabe als erledigt markiert. 🐾');
        }
        $this->redirect('/portal/training#aufgaben');
    }

    /* ═══════════════════ Einwilligungen ═══════════════════ */

    /** @return array<int,array<string,mixed>> */
    private function consentRows(int $ownerId): array
    {
        return $this->db->safeFetchAll(
            "SELECT c.id, c.name, c.content, c.version, c.type, c.is_required,
                    (SELECT s.status FROM `{$this->t('dogschool_consent_signatures')}` s
                      WHERE s.consent_id = c.id AND s.owner_id = ?
                      ORDER BY s.status = 'signed' DESC, s.id DESC LIMIT 1) AS sig_status,
                    (SELECT s.signed_at FROM `{$this->t('dogschool_consent_signatures')}` s
                      WHERE s.consent_id = c.id AND s.owner_id = ? AND s.status = 'signed'
                      ORDER BY s.signed_at DESC LIMIT 1) AS signed_at
               FROM `{$this->t('dogschool_consents')}` c
              WHERE c.is_active = 1
              ORDER BY c.is_required DESC, c.name",
            [$ownerId, $ownerId]
        );
    }

    /** GET /portal/einwilligungen */
    public function consents(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        $rows = $this->consentRows((int)$user['owner_id']);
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
        $name    = trim(mb_substr(strip_tags((string)$this->post('signature_name', '')), 0, 200));
        $confirm = (string)$this->post('confirm', '') === '1';
        if ($name === '' || !$confirm) {
            $this->session->flash('error', 'Bitte gib deinen vollständigen Namen ein und bestätige, dass du den Text gelesen hast.');
            $this->redirect('/portal/einwilligungen#c' . $id);
            return;
        }

        $consent = $this->db->safeFetch(
            "SELECT id FROM `{$this->t('dogschool_consents')}` WHERE id = ? AND is_active = 1",
            [$id]
        );
        if (!$consent) {
            $this->abort(404);
            return;
        }

        $repo = new ConsentRepository($this->db);
        /* Offene Anfrage der Hundeschule für diesen Halter verwenden, sonst neue anlegen */
        $pendingId = (int)($this->db->safeFetchColumn(
            "SELECT id FROM `{$this->t('dogschool_consent_signatures')}`
              WHERE consent_id = ? AND owner_id = ? AND status = 'pending'
              ORDER BY patient_id IS NULL DESC, id DESC LIMIT 1",
            [$id, $ownerId]
        ) ?: 0);
        if ($pendingId === 0) {
            $pendingId = (int)$repo->createSignature($id, $ownerId, null);
        }
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
        $ok = $pendingId > 0 ? $repo->sign($pendingId, $name, null, $ip, $ua) : 0;

        if ($ok > 0) {
            try {
                $this->db->safeExecute(
                    "UPDATE `{$this->t('dogschool_consent_signatures')}` SET notes = CONCAT(COALESCE(notes,''), ?) WHERE id = ?",
                    ['Digital im Besitzerportal bestätigt.', $pendingId]
                );
            } catch (\Throwable) {}
            $this->session->flash('success', 'Danke! Deine Einwilligung ist gespeichert.');
        } else {
            $this->session->flash('error', 'Die Einwilligung konnte nicht gespeichert werden. Bitte versuche es erneut.');
        }
        $this->redirect('/portal/einwilligungen#c' . $id);
    }

    /** Nur http(s)-Links durchlassen (Videos aus dem Übungskatalog). */
    private static function safeUrl(?string $url): ?string
    {
        $url = trim((string)$url);
        return preg_match('#^https?://#i', $url) ? $url : null;
    }
}
