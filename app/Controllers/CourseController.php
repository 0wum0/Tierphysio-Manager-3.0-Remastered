<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Repositories\CourseRepository;
use App\Repositories\OwnerRepository;
use App\Repositories\PatientRepository;
use App\Services\FeatureGateService;
use App\Services\MailService;

/**
 * CourseController — Hundeschul-Kurs-Verwaltung
 *
 * Abgesichert über FeatureRouteMap → FeatureMiddleware auf `dogschool_courses`,
 * `dogschool_waitlist`, `dogschool_group_training`. Zusätzliche Defense-in-Depth
 * per requireFeature() im Controller.
 *
 * Multi-Tenant: alle Queries über CourseRepository (tenant-prefixed).
 */
class CourseController extends Controller
{
    private CourseRepository $courses;
    private PatientRepository $patients;
    private OwnerRepository $owners;
    private MailService $mailService;
    private Database $db;

    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        CourseRepository $courses,
        PatientRepository $patients,
        OwnerRepository $owners,
        MailService $mailService,
        Database $db,
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->courses     = $courses;
        $this->patients    = $patients;
        $this->owners      = $owners;
        $this->mailService = $mailService;
        $this->db          = $db;
    }

    /* ═════════════════════════ Liste ═════════════════════════ */

    public function index(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');

        $page    = max(1, (int)$this->get('page', 1));
        $perPage = 20;
        $status  = (string)$this->get('status', '');
        $search  = trim((string)$this->get('q', ''));

        $pagination = $this->courses->listPaginated($page, $perPage, $status, $search);

        $this->render('dogschool/courses/index.twig', [
            'page_title'   => 'Kurse',
            'active_nav'   => 'courses',
            'pagination'   => $pagination,
            'filter_status'=> $status,
            'filter_q'     => $search,
            'status_list'  => [
                ''          => 'Alle',
                'active'    => 'Aktiv',
                'full'      => 'Voll',
                'draft'     => 'Entwurf',
                'paused'    => 'Pausiert',
                'completed' => 'Abgeschlossen',
                'cancelled' => 'Abgesagt',
            ],
            'type_list'    => $this->courseTypes(),
            'status_counts'=> $this->courses->countsByStatus(),
        ]);
    }

    /* ═════════════════════════ Detail ═════════════════════════ */

    public function show(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');

        $id     = (int)($params['id'] ?? 0);
        $course = $this->courses->findWithStats($id);
        if (!$course) {
            $this->flash('error', 'Kurs nicht gefunden.');
            $this->redirect('/kurse');
            return;
        }

        $sessions    = $this->courses->sessionsForCourse($id);
        $enrollments = $this->courses->enrollmentsForCourse($id);
        $waitlist    = $this->courses->waitlistForCourse($id);

        /* Direktlink zur öffentlichen Buchungsanfrage mit vorgewähltem Kurs */
        try {
            $bookingUrl = (string)preg_replace('#/datenschutz(/|$)#', '/buchung$1', \App\Services\PrivacyLink::currentUrl());
        } catch (\Throwable) {
            $bookingUrl = '';
        }
        $this->render('dogschool/courses/show.twig', [
            'page_title'   => $course['name'] ?? 'Kurs',
            'booking_url'  => $bookingUrl !== '' ? $bookingUrl . '?kurs=' . (int)$course['id'] : '',
            'active_nav'   => 'courses',
            'course'       => $course,
            'sessions'     => $sessions,
            'enrollments'  => $enrollments,
            'waitlist'     => $waitlist,
            'type_list'    => $this->courseTypes(),
            'free_spots'   => max(0, (int)$course['max_participants'] - (int)$course['enrolled_count']),
            'features'     => $this->dogschoolFeatures(),
            'dog_options'  => $this->courses->dogOptions(),
            'attendance_quota' => $this->courses->attendanceQuotaForCourse($id),
            'status_list'  => [
                'active' => 'Aktiv', 'full' => 'Voll', 'draft' => 'Entwurf', 'paused' => 'Pausiert',
                'completed' => 'Abgeschlossen', 'cancelled' => 'Abgesagt',
            ],
        ]);
    }

    /* ═════════════════════════ Kurstermine verwalten (Premium) ═════════════════════════ */

    private function validDate(string $d): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
    }

    public function sessionAdd(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $course   = $this->courses->findById($courseId);
        $date     = (string)$this->post('session_date', '');
        if (!$course || !$this->validDate($date)) {
            $this->flash('error', 'Bitte ein gültiges Datum angeben.');
            $this->redirect("/kurse/{$courseId}");
            return;
        }
        $time = (string)$this->post('start_time', '') ?: (string)($course['start_time'] ?? '');
        $next = (int)$this->db->safeFetchColumn(
            "SELECT COALESCE(MAX(session_number),0)+1 FROM `{$this->db->prefix('dogschool_course_sessions')}` WHERE course_id = ?",
            [$courseId]
        );
        $this->courses->createSession([
            'course_id'        => $courseId,
            'session_number'   => max(1, $next),
            'session_date'     => $date,
            'start_time'       => $time !== '' ? $time : null,
            'duration_minutes' => (int)($course['duration_minutes'] ?? 60) ?: 60,
            'topic'            => trim((string)$this->post('topic', '')) ?: null,
            'status'           => 'planned',
        ]);
        $this->flash('success', 'Termin hinzugefügt.');
        $this->redirect("/kurse/{$courseId}#termine");
    }

    public function sessionUpdate(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $sid      = (int)($params['session_id'] ?? 0);
        $session  = $this->courses->findSession($sid);
        if (!$session || (int)$session['course_id'] !== $courseId) {
            $this->flash('error', 'Termin nicht gefunden.');
            $this->redirect("/kurse/{$courseId}");
            return;
        }
        $data = [];
        $date = (string)$this->post('session_date', '');
        if ($date !== '' && $this->validDate($date)) { $data['session_date'] = $date; }
        $time = (string)$this->post('start_time', '');
        if (preg_match('/^\d{2}:\d{2}/', $time)) { $data['start_time'] = $time; }
        if ($this->post('topic', null) !== null) { $data['topic'] = trim((string)$this->post('topic', '')) ?: null; }
        $status = (string)$this->post('status', '');
        if (in_array($status, ['planned', 'held', 'cancelled'], true)) { $data['status'] = $status; }
        if ($data) {
            $this->courses->updateSession($sid, $data);
        }
        $this->flash('success', ($data['status'] ?? '') === 'cancelled' ? 'Termin abgesagt.' : 'Termin gespeichert.');
        $this->redirect("/kurse/{$courseId}#termine");
    }

    public function sessionDelete(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $sid      = (int)($params['session_id'] ?? 0);
        $session  = $this->courses->findSession($sid);
        if ($session && (int)$session['course_id'] === $courseId) {
            $this->db->safeExecute("DELETE FROM `{$this->db->prefix('dogschool_attendance')}` WHERE session_id = ?", [$sid]);
            $this->courses->deleteSession($sid);
            $this->flash('success', 'Termin gelöscht.');
        }
        $this->redirect("/kurse/{$courseId}#termine");
    }

    public function sessionsGenerate(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $n = $this->courses->generateSessions($courseId);
        $this->flash($n > 0 ? 'success' : 'warning', $n > 0
            ? "{$n} Termine erzeugt."
            : 'Keine Termine erzeugt – bitte Startdatum und Anzahl Einheiten im Kurs eintragen (oder es gibt bereits Termine).');
        $this->redirect("/kurse/{$courseId}#termine");
    }

    /** Wartelisten-Eintrag (bestehender Hund) direkt in den Kurs übernehmen. */
    public function waitlistPromote(array $params = []): void
    {
        $this->requireFeature('dogschool_waitlist');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $waitId   = (int)($params['wait_id'] ?? 0);
        $w = $this->db->safeFetch(
            "SELECT * FROM `{$this->db->prefix('dogschool_waitlist')}` WHERE id = ? AND course_id = ?",
            [$waitId, $courseId]
        );
        if (!$w || empty($w['patient_id'])) {
            $this->flash('error', 'Nur Einträge mit Hund aus dem Bestand können direkt nachrücken. Lege den Interessenten zuerst als Hund an.');
            $this->redirect($this->waitlistBack($courseId));
            return;
        }
        $ownerId = (int)($w['owner_id'] ?? 0);
        if ($ownerId === 0) {
            $p = $this->patients->findById((int)$w['patient_id']);
            $ownerId = (int)($p['owner_id'] ?? 0);
        }
        if ($ownerId === 0) {
            $this->flash('error', 'Zu diesem Hund ist kein Halter hinterlegt.');
            $this->redirect($this->waitlistBack($courseId));
            return;
        }
        $ok = $this->courses->enroll($courseId, (int)$w['patient_id'], $ownerId, []);
        $this->courses->updateWaitlistStatus($waitId, 'accepted');
        $this->courses->recalculateStatus($courseId);
        $this->flash($ok === false ? 'warning' : 'success', $ok === false ? 'Hund war bereits eingeschrieben – Warteliste aktualisiert.' : 'Hund ist nachgerückt und eingeschrieben.');
        $this->redirect($this->waitlistBack($courseId));
    }

    /* ═════════════════════════ Formular ═════════════════════════ */

    public function create(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');

        /* Vorbelegung aus Kursart (/kurse/neu?kursart=ID) oder Typ (?typ=event) */
        $types   = $this->courseTypes();
        $preType = (string)$this->get('typ', '');
        $preset  = [];
        $catId   = (int)$this->get('kursart', 0);
        if ($catId > 0) {
            $cat = $this->db->safeFetch(
                "SELECT * FROM `{$this->db->prefix('dogschool_course_categories')}` WHERE id = ? LIMIT 1",
                [$catId]
            );
            if ($cat) {
                $preType = (string)$cat['slug'];
                $preset  = [
                    'description'      => (string)($cat['description'] ?? ''),
                    'duration_minutes' => (int)$cat['default_duration_min'],
                    'max_participants' => (int)$cat['default_max_participants'],
                    'price_cents'      => (int)$cat['default_price_cents'],
                ];
                if (!isset($types[$preType])) {
                    $preType = 'group';
                }
            }
        }
        if (!isset($types[$preType])) {
            $preType = 'group';
        }

        $this->render('dogschool/courses/form.twig', [
            'page_title' => 'Neuer Kurs',
            'active_nav' => 'courses',
            'course'     => $preset + [
                'id'               => 0,
                'name'             => '',
                'type'             => $preType,
                'description'      => '',
                'location'         => '',
                'start_date'       => '',
                'weekday'          => '',
                'start_time'       => '18:00',
                'duration_minutes' => 60,
                'max_participants' => 8,
                'price_cents'      => 0,
                'num_sessions'     => 8,
                'status'           => 'draft',
                'notes'            => '',
            ],
            'type_list' => $this->courseTypes(),
            'is_new'    => true,
        ]);
    }

    public function edit(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');

        $id = (int)($params['id'] ?? 0);
        $c  = $this->courses->findById($id);
        if (!$c) {
            $this->flash('error', 'Kurs nicht gefunden.');
            $this->redirect('/kurse');
            return;
        }

        $this->render('dogschool/courses/form.twig', [
            'page_title' => 'Kurs bearbeiten',
            'active_nav' => 'courses',
            'course'     => $c,
            'type_list'  => $this->courseTypes(),
            'is_new'     => false,
        ]);
    }

    public function store(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $data = $this->collectCourseData();
        if ($data['name'] === '') {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Kursname darf nicht leer sein.'], 422);
            }
            $this->flash('error', 'Kursname darf nicht leer sein.');
            $this->redirect('/kurse/neu');
            return;
        }
        $id = (int)$this->courses->create($data);

        /* Sessions automatisch generieren wenn möglich */
        if (!empty($data['start_date']) && (int)$data['num_sessions'] > 0) {
            $this->courses->generateSessions($id);
        }

        if ($this->isAjax()) {
            $this->json(['success' => true, 'id' => $id, 'redirect' => "/kurse/{$id}"]);
        }
        $this->flash('success', 'Kurs angelegt.');
        $this->redirect("/kurse/{$id}");
    }

    public function update(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $id = (int)($params['id'] ?? 0);
        $c  = $this->courses->findById($id);
        if (!$c) {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Kurs nicht gefunden.'], 404);
            }
            $this->flash('error', 'Kurs nicht gefunden.');
            $this->redirect('/kurse');
            return;
        }

        $data = $this->collectCourseData();
        $this->courses->update($id, $data);
        $this->courses->recalculateStatus($id);

        if ($this->isAjax()) {
            $this->json(['success' => true, 'id' => $id, 'redirect' => "/kurse/{$id}"]);
        }
        $this->flash('success', 'Kurs aktualisiert.');
        $this->redirect("/kurse/{$id}");
    }

    public function delete(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $id = (int)($params['id'] ?? 0);
        $this->courses->delete($id);
        $this->flash('success', 'Kurs gelöscht.');
        $this->redirect('/kurse');
    }

    /* ═════════════════════════ Enrollments ═════════════════════════ */

    public function enroll(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $courseId = (int)($params['id'] ?? 0);
        $course   = $this->courses->findWithStats($courseId);
        if (!$course) {
            $this->flash('error', 'Kurs nicht gefunden.');
            $this->redirect('/kurse');
            return;
        }

        $patientId = (int)$this->post('patient_id', 0);
        $ownerId   = (int)$this->post('owner_id', 0);
        $notes     = trim((string)$this->post('notes', ''));

        /* Owner aus Patient ableiten, falls nicht explizit übergeben */
        if ($ownerId === 0 && $patientId > 0) {
            $p = $this->patients->findById($patientId);
            if ($p && !empty($p['owner_id'])) {
                $ownerId = (int)$p['owner_id'];
            }
        }

        if ($patientId === 0 || $ownerId === 0) {
            $this->flash('error', 'Hund oder Halter fehlt.');
            $this->redirect($this->returnTo("/kurse/{$courseId}"));
            return;
        }

        /* Kurs voll → automatisch auf Warteliste */
        if ((int)$course['enrolled_count'] >= (int)$course['max_participants']) {
            $this->courses->addToWaitlist($courseId, [
                'patient_id' => $patientId,
                'owner_id'   => $ownerId,
                'notes'      => $notes,
            ]);
            $this->flash('warning', 'Kurs ist voll — auf Warteliste gesetzt.');
            $this->redirect($this->returnTo("/kurse/{$courseId}"));
            return;
        }

        $extra = $notes !== '' ? ['notes' => $notes] : [];
        $ok = $this->courses->enroll($courseId, $patientId, $ownerId, $extra);
        if ($ok === false) {
            $this->flash('warning', 'Hund ist bereits für diesen Kurs eingeschrieben.');
        } else {
            $this->flash('success', 'Hund eingeschrieben.');

            /* ── Sofort-Bestätigungsmail (tenant-type-aware).
             * Owner-E-Mail + Patient-Name + Kurs-Metadaten zusammenstellen. */
            try {
                $patient = $this->patients->findById($patientId) ?: [];
                $owner   = $this->owners->findById($ownerId) ?: [];
                if (!empty($owner['email'])) {
                    $this->mailService->sendCourseEnrollmentConfirmation([
                        'owner_email'      => $owner['email'],
                        'owner_first_name' => $owner['first_name']  ?? '',
                        'owner_last_name'  => $owner['last_name']   ?? '',
                        'patient_name'     => $patient['name']      ?? '',
                        'course_name'      => $course['name']       ?? '',
                        'start_date'       => $course['start_date'] ?? null,
                        'start_time'       => $course['start_time'] ?? null,
                        'location'         => $course['location']   ?? '',
                    ]);
                }
            } catch (\Throwable $e) {
                error_log('[CourseController enroll mail] ' . $e->getMessage());
            }
        }
        $this->redirect($this->returnTo("/kurse/{$courseId}"));
    }

    /* ══════════════════════════════════════════════════════════
       24-Stunden-Erinnerung (Cron-Endpoint)
       Ruft für alle aktiven Einschreibungen, deren Kurs in den
       nächsten 24-48 Stunden startet, die tenant-aware
       sendCourseReminder() auf. Idempotent über eine
       dynamisch hinzugefügte Spalte `reminder_sent_at` auf
       `dogschool_enrollments`.

       Sicherheit: Nur per Token (settings.course_reminder_token)
       aufrufbar — analog zum bestehenden Kalender-Cron.
    ══════════════════════════════════════════════════════════ */
    public function cronSendReminders(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        /* Token-Check aus settings (wird per SaaS-Provisioning gesetzt).
         * Token darf leer sein → Cron ist dann deaktiviert (Sicher-by-Default). */
        $expected = (string)($this->settingsService()->get('course_reminder_token') ?? '');
        $provided = (string)$this->get('token', '');
        if ($expected === '' || !hash_equals($expected, $provided)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'invalid token']);
            return;
        }

        /* Self-heal: Spalte reminder_sent_at bei Bedarf anlegen */
        $table = $this->db->prefix('dogschool_enrollments');
        $this->db->ensureColumn($table, 'reminder_sent_at', 'DATETIME NULL DEFAULT NULL');

        /* Enrollments mit Kursstart in den nächsten 24–48 Stunden holen,
         * die noch keine Erinnerung bekommen haben (NULL oder älter als
         * 23 Stunden — Doppel-Versand ausgeschlossen, auch wenn Cron
         * mehrfach pro Stunde läuft). */
        $rows = $this->db->safeFetchAll(
            "SELECT e.id, e.reminder_sent_at,
                    c.name AS course_name, c.start_date, c.start_time, c.location,
                    p.name AS patient_name,
                    o.email      AS owner_email,
                    o.first_name AS owner_first_name,
                    o.last_name  AS owner_last_name
               FROM `{$table}` e
               LEFT JOIN `{$this->db->prefix('dogschool_courses')}` c ON c.id = e.course_id
               LEFT JOIN `{$this->db->prefix('patients')}`          p ON p.id = e.patient_id
               LEFT JOIN `{$this->db->prefix('owners')}`            o ON o.id = e.owner_id
              WHERE e.status = 'active'
                AND c.start_date IS NOT NULL
                AND TIMESTAMP(c.start_date, COALESCE(c.start_time,'00:00:00'))
                    BETWEEN DATE_ADD(NOW(), INTERVAL 23 HOUR)
                        AND DATE_ADD(NOW(), INTERVAL 25 HOUR)
                AND (e.reminder_sent_at IS NULL
                     OR e.reminder_sent_at < DATE_SUB(NOW(), INTERVAL 23 HOUR))"
        );

        $sent    = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            if (empty($row['owner_email'])) { $skipped++; continue; }
            $ok = $this->mailService->sendCourseReminder($row);
            if ($ok) {
                $this->db->safeExecute(
                    "UPDATE `{$table}` SET reminder_sent_at = NOW() WHERE id = ?",
                    [(int)$row['id']]
                );
                $sent++;
            } else {
                $skipped++;
            }
        }

        echo json_encode(['ok' => true, 'sent' => $sent, 'skipped' => $skipped, 'candidates' => count($rows)]);
    }

    private function settingsService(): \App\Services\SettingsService
    {
        return \App\Core\Application::getInstance()->getContainer()->get(\App\Services\SettingsService::class);
    }

    public function unenroll(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $courseId     = (int)($params['id'] ?? 0);
        $enrollmentId = (int)($params['enrollment_id'] ?? 0);
        $this->courses->deleteEnrollment($enrollmentId);

        $this->flash('success', 'Einschreibung entfernt.');
        $this->redirect("/kurse/{$courseId}");
    }

    public function setEnrollmentStatus(array $params = []): void
    {
        $this->requireFeature('dogschool_courses');
        $this->validateCsrf();

        $courseId     = (int)($params['id'] ?? 0);
        $enrollmentId = (int)($params['enrollment_id'] ?? 0);
        $status       = (string)$this->post('status', 'active');

        $this->courses->updateEnrollmentStatus($enrollmentId, $status);
        $this->flash('success', 'Teilnehmer-Status aktualisiert.');
        $this->redirect("/kurse/{$courseId}");
    }

    /* ═════════════════════════ Waitlist ═════════════════════════ */

    public function waitlistAdd(array $params = []): void
    {
        $this->requireFeature('dogschool_waitlist');
        $this->validateCsrf();

        $courseId = (int)($params['id'] ?? 0);
        $this->courses->addToWaitlist($courseId, [
            'patient_id' => ((int)$this->post('patient_id', 0)) ?: null,
            'owner_id'   => ((int)$this->post('owner_id', 0)) ?: null,
            'lead_name'  => trim((string)$this->post('lead_name', '')) ?: null,
            'lead_email' => trim((string)$this->post('lead_email', '')) ?: null,
            'lead_phone' => trim((string)$this->post('lead_phone', '')) ?: null,
            'notes'      => trim((string)$this->post('notes', '')) ?: null,
        ]);
        $this->flash('success', 'Auf Warteliste gesetzt.');
        $this->redirect("/kurse/{$courseId}");
    }

    public function waitlistRemove(array $params = []): void
    {
        $this->requireFeature('dogschool_waitlist');
        $this->validateCsrf();

        $courseId = (int)($params['id'] ?? 0);
        $waitId   = (int)($params['wait_id'] ?? 0);
        $this->courses->removeFromWaitlist($waitId);

        $this->flash('success', 'Von Warteliste entfernt.');
        $this->redirect($this->waitlistBack($courseId));
    }

    /** Status eines Wartelisten-Eintrags ändern (z. B. „Platz angeboten“). */
    public function waitlistStatus(array $params = []): void
    {
        $this->requireFeature('dogschool_waitlist');
        $this->validateCsrf();
        $courseId = (int)($params['id'] ?? 0);
        $waitId   = (int)($params['wait_id'] ?? 0);
        $status   = (string)$this->post('status', '');
        $exists   = $this->db->safeFetchColumn(
            "SELECT id FROM `{$this->db->prefix('dogschool_waitlist')}` WHERE id = ? AND course_id = ?",
            [$waitId, $courseId]
        );
        if ($exists && $this->courses->updateWaitlistStatus($waitId, $status, $status === 'offered' ? date('Y-m-d H:i:s') : null) >= 0) {
            $this->flash('success', 'Warteliste aktualisiert.');
        }
        $this->redirect($this->waitlistBack($courseId));
    }

    /** Rücksprung: Gesamt-Warteliste oder Kursseite. */
    private function waitlistBack(int $courseId): string
    {
        return ((string)$this->post('return_to', '')) === '/warteliste' ? '/warteliste' : "/kurse/{$courseId}";
    }

    /* ═════════════════════════ Gesamtübersicht Warteliste ═════════════════════════ */

    public function waitlistIndex(array $params = []): void
    {
        $this->requireFeature('dogschool_waitlist');

        /* Alle wartenden Einträge aller Kurse aggregiert */
        $pagination = $this->courses->listPaginated(1, 100, '', '');
        $entries    = [];
        foreach ($pagination['items'] as $c) {
            foreach ($this->courses->waitlistForCourse((int)$c['id']) as $w) {
                $w['course_name'] = $c['name'];
                $w['course_id']   = $c['id'];
                $w['course_max']      = (int)($c['max_participants'] ?? 0);
                $w['course_enrolled'] = (int)($c['enrolled_count'] ?? 0);
                $w['course_status']   = (string)($c['status'] ?? '');
                $w['course_next']     = $c['next_session'] ?? null;
                $entries[] = $w;
            }
        }

        $this->render('dogschool/waitlist/index.twig', [
            'page_title' => 'Warteliste',
            'active_nav' => 'waitlist',
            'entries'    => $entries,
            'show_all'   => (string)$this->get('alle', '') !== '',
        ]);
    }

    /* ═════════════════════════ Helpers ═════════════════════════ */

    private function collectCourseData(): array
    {
        $weekday = $this->post('weekday', '');
        return [
            'name'             => trim((string)$this->post('name', '')),
            'type'             => (string)$this->post('type', 'group'),
            'description'      => trim((string)$this->post('description', '')),
            'level'            => trim((string)$this->post('level', '')) ?: null,
            'trainer_user_id'  => ((int)$this->post('trainer_user_id', 0)) ?: null,
            'location'         => trim((string)$this->post('location', '')),
            'start_date'       => (string)$this->post('start_date', '') ?: null,
            'end_date'         => (string)$this->post('end_date', '')   ?: null,
            'weekday'          => ($weekday === '' || $weekday === null) ? null : (int)$weekday,
            'start_time'       => (string)$this->post('start_time', '') ?: null,
            'duration_minutes' => max(1, (int)$this->post('duration_minutes', 60)),
            'max_participants' => max(1, (int)$this->post('max_participants', 8)),
            'price_cents'      => max(0, (int)round(((float)$this->post('price_eur', 0)) * 100)),
            'num_sessions'     => max(1, (int)$this->post('num_sessions', 1)),
            'status'           => (string)$this->post('status', 'draft'),
            'notes'            => trim((string)$this->post('notes', '')) ?: null,
        ];
    }

    /**
     * Kurstypen-Katalog. Wird später durch konfigurierbare Leistungen
     * (Phase 5/6) ergänzt/ersetzt.
     */
    private function courseTypes(): array
    {
        return [
            'group'              => 'Gruppentraining',
            'welpen'             => 'Welpenkurs',
            'junghunde'          => 'Junghundekurs',
            'alltag'             => 'Alltagstraining',
            'rueckruf'           => 'Rückruftraining',
            'leinenfuehrigkeit'  => 'Leinenführigkeit',
            'begegnung'          => 'Begegnungstraining',
            'social_walk'        => 'Social Walk',
            'problem'            => 'Problemhundetraining',
            'agility'            => 'Agility / Fun-Sport',
            'beschaeftigung'     => 'Beschäftigung / Tricks',
            'workshop'           => 'Workshop',
            'seminar'            => 'Seminar / Vortrag',
            'event'              => 'Event',
        ];
    }

    private function dogschoolFeatures(): array
    {
        $gate = \App\Core\Application::getInstance()->getContainer()->get(FeatureGateService::class);

        return array_merge($gate->all(), [
            'dogschool_invoicing'  => $gate->isEnabled('dogschool_invoicing'),
            'dogschool_waitlist'   => $gate->isEnabled('dogschool_waitlist'),
            'dogschool_attendance' => $gate->isEnabled('dogschool_attendance'),
        ]);
    }

    /**
     * Kurs- und Event-Termine als zusätzliche, schreibgeschützte Quelle für den
     * Kalender (nur Hundeschule). Die bestehende Kalender-API bleibt unverändert.
     * GET ?start=…&end=… (FullCalendar-Format)
     */
    public function calendarFeed(array $params = []): void
    {
        $start = substr((string)($_GET['start'] ?? date('Y-m-01')), 0, 10);
        $end   = substr((string)($_GET['end'] ?? date('Y-m-t')), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) $start = date('Y-m-01');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end))   $end   = date('Y-m-t');

        $rows = [];
        try {
            $rows = $this->db->fetchAll(
                "SELECT s.id, s.course_id, s.session_number, s.session_date, s.start_time, s.duration_minutes AS s_dur,
                        s.topic, s.status, c.name, c.type, c.location, c.start_time AS c_time, c.duration_minutes AS c_dur,
                        c.max_participants, cat.color AS cat_color,
                        (SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_enrollments')}` e
                          WHERE e.course_id = c.id AND e.status = 'active') AS enrolled
                   FROM `{$this->db->prefix('dogschool_course_sessions')}` s
                   JOIN `{$this->db->prefix('dogschool_courses')}` c ON c.id = s.course_id
              LEFT JOIN `{$this->db->prefix('dogschool_course_categories')}` cat ON cat.slug = c.type
                  WHERE s.session_date >= ? AND s.session_date < ? AND s.status <> 'cancelled'
                    AND c.status NOT IN ('cancelled','draft')
               ORDER BY s.session_date, s.start_time",
                [$start, $end]
            );
        } catch (\Throwable) {
            $rows = [];
        }

        $events = [];
        foreach ($rows as $r) {
            $time  = $r['start_time'] ?: ($r['c_time'] ?: null);
            $dur   = (int)($r['s_dur'] ?: ($r['c_dur'] ?: 60));
            $isEvt = ($r['type'] ?? '') === 'event';
            $color = (is_string($r['cat_color'] ?? null) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $r['cat_color']))
                ? $r['cat_color'] : ($isEvt ? '#d97706' : '#7c3aed');
            $startAt = $r['session_date'] . ($time ? 'T' . substr($time, 0, 8) : '');
            $endAt   = $time ? date('Y-m-d\TH:i:s', strtotime($r['session_date'] . ' ' . $time) + $dur * 60) : null;
            $max     = (int)($r['max_participants'] ?? 0);
            $events[] = [
                'id'              => 'ds_' . (int)$r['id'],
                'title'           => '🐾 ' . $r['name'] . ($isEvt ? '' : ' · ' . (int)$r['session_number'] . '.')
                                     . ' (' . (int)$r['enrolled'] . ($max > 0 ? '/' . $max : '') . ')',
                'start'           => $startAt,
                'end'             => $endAt,
                'allDay'          => $time === null,
                'color'           => $color,
                'borderColor'     => $color,
                'textColor'       => '#ffffff',
                'editable'        => false,
                'classNames'      => ['ds-cal-course', $r['status'] === 'held' ? 'is-held' : 'is-planned'],
                'extendedProps'   => [
                    'source'     => 'dogschool',
                    'course_id'  => (int)$r['course_id'],
                    'session_id' => (int)$r['id'],
                    'topic'      => $r['topic'],
                    'location'   => $r['location'],
                    'held'       => $r['status'] === 'held',
                ],
            ];
        }

        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($events, JSON_UNESCAPED_UNICODE);
        exit;
    }
}
