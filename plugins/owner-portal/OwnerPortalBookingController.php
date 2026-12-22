<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Application;
use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\CourseRepository;
use App\Repositories\PackageRepository;
use App\Repositories\SettingsRepository;
use App\Services\DogschoolInvoiceService;

/**
 * OwnerPortalBookingController
 *
 * Erweiterung des Kundenportals für Hundeschul-Tenants:
 * Kunden können sich Kurse ansehen, sich einschreiben und Pakete kaufen —
 * alles direkt aus dem Portal heraus, ohne den Admin kontaktieren zu müssen.
 *
 * Architektur:
 *   - Trainer-only Sichtbarkeit via isTrainerTenant() — bei Praxis-Tenants
 *     liefern alle Endpoints HTTP 404 (Feature existiert dort nicht)
 *   - Nutzt bestehende CourseRepository / PackageRepository / DogschoolInvoiceService
 *     für Persistenz — keine Code-Duplikation
 *   - Enroll + Kauf legen automatisch Rechnung an (Status `open`) via
 *     DogschoolInvoiceService. Bezahlung über normale Rechnungs-Flow
 *     (Überweisung / Bar beim nächsten Termin).
 *
 * Routen (in ServiceProvider::registerRoutes):
 *   GET  /portal/kurse                        → coursesIndex
 *   GET  /portal/kurse/{id}                   → courseDetail
 *   POST /portal/kurse/{id}/einschreiben      → courseEnroll
 *   GET  /portal/pakete                       → packagesIndex
 *   POST /portal/pakete/{id}/kaufen           → packagePurchase
 */
class OwnerPortalBookingController extends Controller
{
    private OwnerPortalRepository $repo;

    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly Database $db,
        private readonly CourseRepository $courses,
        private readonly PackageRepository $packages,
        private readonly SettingsRepository $settingsRepository,
        private readonly DogschoolInvoiceService $dogschoolInvoices,
        private readonly \App\Services\PushNotificationService $push,
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->repo = new OwnerPortalRepository($db);
    }

    /* ═══════════════════ Auth + Guards ═══════════════════ */

    /**
     * Gibt den eingeloggten Portal-User zurück oder leitet auf Login um.
     * @return array<string,mixed>
     */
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

    /**
     * Prüft ob der aktuelle Tenant eine Hundeschule ist. Nur dann macht
     * Kurs-/Paket-Buchung im Portal Sinn — Praxen nutzen stattdessen das
     * klassische Termin-System.
     */
    private function requireTrainerTenant(): void
    {
        $type = strtolower((string)$this->settingsRepository->get('practice_type', 'therapeut'));
        if ($type !== 'trainer') {
            $this->abort(404);
            exit;
        }
    }

    /**
     * Gemeinsame Twig-Variablen für alle Portal-Seiten dieses Controllers.
     * Gleiches Schema wie OwnerPortalController — duplizieren hier, um nicht
     * per public-API-Methode auf den anderen Controller zugreifen zu müssen.
     *
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    private function portalBase(array $user): array
    {
        $ownerId = (int)$user['owner_id'];
        $unread  = 0;
        try {
            $msgRepo = new MessagingRepository($this->db);
            $unread  = $msgRepo->countUnreadForOwner($ownerId);
        } catch (\Throwable) {}

        return [
            'portal_user'         => $user,
            'portal_unread_count' => $unread,
            'csrf_token'          => $this->session->generateCsrfToken(),
            'show_homework_nav'   => ($this->settingsRepository->get('portal_show_homework', '1') === '1'),
            'is_trainer_tenant'   => true,
        ];
    }

    /* ═══════════════════ Kurse ═══════════════════ */

    /** GET /portal/kurse — Katalog aller buchbaren Kurse. */
    public function coursesIndex(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();

        /* Öffentliche Katalog-Sicht: nur aktive Kurse, die mindestens einen
         * freien Platz haben ODER noch nicht gestartet sind. Volle Kurse
         * werden angezeigt aber mit "Warteliste"-Hinweis markiert. */
        $courses = $this->db->safeFetchAll(
            "SELECT c.*,
                    (SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_enrollments')}` e
                      WHERE e.course_id = c.id AND e.status = 'active') AS enrolled_count
               FROM `{$this->db->prefix('dogschool_courses')}` c
              WHERE c.status IN ('active', 'full')
                AND (c.end_date IS NULL OR c.end_date >= CURDATE())
              ORDER BY c.start_date ASC, c.name ASC"
        );

        /* Schon eingeschrieben? Für UX-Marker. */
        $enrolledCourseIds = array_map(
            fn($r) => (int)$r['course_id'],
            $this->db->safeFetchAll(
                "SELECT DISTINCT course_id FROM `{$this->db->prefix('dogschool_enrollments')}`
                  WHERE owner_id = ? AND status = 'active'",
                [(int)$user['owner_id']]
            )
        );

        /* Eigene Kurse (inkl. Anwesenheit / nächster Termin) für „Meine Kurse“ */
        $myCourses = [];
        try {
            $myCourses = (new \App\Services\DogProfileService($this->db))->forOwner((int)$user['owner_id'])['courses'] ?? [];
        } catch (\Throwable) {
            $myCourses = [];
        }

        $this->render('@owner-portal/owner_courses.twig', array_merge(
            $this->portalBase($user),
            [
                'page_title'          => 'Kurse',
                'active_nav'          => 'kurse',
                'courses'             => $courses,
                'enrolled_course_ids' => $enrolledCourseIds,
                'my_courses'          => $myCourses,
            ]
        ));
    }

    /** GET /portal/kurse/{id} — Kurs-Detail mit Einschreibe-Formular. */
    public function courseDetail(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();

        $course = (new DogschoolBookingService($this->db, $this->courses))
            ->detail((int)($params['id'] ?? 0), (int)$user['owner_id']);
        if (!$course) {
            $this->abort(404);
            return;
        }

        $this->render('@owner-portal/owner_course_detail.twig', array_merge(
            $this->portalBase($user),
            [
                'page_title' => $course['name'] ?? 'Kurs',
                'active_nav' => 'kurse',
                'course'     => $course,
            ]
        ));
    }

    /** POST /portal/kurse/{id}/einschreiben — einen Hund in den Kurs einschreiben. */
    public function courseEnroll(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        $this->validateCsrf();

        $courseId  = (int)($params['id'] ?? 0);
        $patientId = (int)$this->post('patient_id', 0);

        $res = (new DogschoolBookingService($this->db, $this->courses, $this->dogschoolInvoices, $this->push))
            ->enroll($courseId, (int)$user['owner_id'], $patientId);

        [$type, $msg, $target] = match ($res['result']) {
            'invalid'         => ['error', 'Bitte wähle einen Hund für die Einschreibung aus.', '/portal/kurse/' . $courseId],
            'not_owner'       => ['error', 'Dieser Hund gehört nicht zu deinem Konto.', '/portal/kurse/' . $courseId],
            'not_bookable'    => ['error', 'Dieser Kurs ist aktuell nicht buchbar.', '/portal/kurse'],
            'already'         => ['info', 'Dieser Hund ist bereits in diesem Kurs eingeschrieben.', '/portal/kurse/' . $courseId],
            'already_waiting' => ['info', 'Dieser Hund steht bereits auf der Warteliste.', '/portal/kurse/' . $courseId],
            'waitlist'        => ['success', 'Du stehst jetzt auf der Warteliste — wir melden uns, sobald ein Platz frei wird.', '/portal/kurse/' . $courseId],
            'waitlist_error'  => ['error', 'Warteliste konnte nicht aktualisiert werden.', '/portal/kurse/' . $courseId],
            'enrolled'        => ['success', 'Einschreibung erfolgreich! Die Rechnung findest du unter "Rechnungen" — bitte begleiche sie innerhalb von 14 Tagen.', '/portal/kurse/' . $courseId],
            default           => ['error', 'Einschreibung fehlgeschlagen — bitte kontaktiere die Hundeschule.', '/portal/kurse/' . $courseId],
        };
        $this->session->flash($type, $msg);
        $this->redirect($target);
    }

    /* ═══════════════════ Pakete ═══════════════════ */

    /** GET /portal/pakete — Karten & Pakete: eigene Karten + Katalog. */
    public function packagesIndex(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();

        $data = (new DogschoolBookingService($this->db, $this->courses))->packages((int)$user['owner_id']);

        $this->render('@owner-portal/owner_packages.twig', array_merge(
            $this->portalBase($user),
            [
                'page_title' => 'Karten & Pakete',
                'active_nav' => 'pakete',
                'packages'   => $data['packages'],
                'balances'   => $data['balances'],
                'dogs'       => $data['dogs'],
            ]
        ));
    }

    /** POST /portal/pakete/{id}/kaufen — Paket kaufen (Karte + Rechnung). */
    public function packagePurchase(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        $this->validateCsrf();

        $res = (new DogschoolBookingService($this->db, $this->courses, $this->dogschoolInvoices, $this->push))
            ->buyPackage((int)($params['id'] ?? 0), (int)$user['owner_id'], (int)$this->post('patient_id', 0) ?: null, 'Kundenportal');

        match ($res['result']) {
            'ok'        => $this->session->flash('success', 'Paket erfolgreich gebucht! Die Rechnung findest du unter "Rechnungen".'),
            'not_found' => $this->session->flash('error', 'Dieses Paket ist aktuell nicht verfügbar.'),
            'not_owner' => $this->session->flash('error', 'Dieser Hund gehört nicht zu deinem Konto.'),
            default     => $this->session->flash('error', 'Paketkauf fehlgeschlagen — bitte kontaktiere die Hundeschule.'),
        };
        $this->redirect('/portal/pakete');
    }

    /** POST /portal/warteliste/{id}/verlassen — sich selbst von der Warteliste nehmen. */
    public function waitlistLeave(array $params = []): void
    {
        $this->requireTrainerTenant();
        $user = $this->requireOwnerAuth();
        $this->validateCsrf();

        $ok = (new DogschoolBookingService($this->db, $this->courses))
            ->leaveWaitlist((int)($params['id'] ?? 0), (int)$user['owner_id'], 'Kundenportal');
        $this->session->flash($ok ? 'success' : 'error', $ok
            ? 'Erledigt – du stehst nicht mehr auf der Warteliste.'
            : 'Dieser Wartelisten-Eintrag wurde nicht gefunden.');

        $back = (string)$this->post('return_to', '/portal/dashboard');
        $this->redirect(preg_match('#^/portal/[a-z0-9/_-]*$#i', $back) ? $back : '/portal/dashboard');
    }
}
