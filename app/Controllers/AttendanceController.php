<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Repositories\CourseRepository;

/**
 * AttendanceController
 *
 * Öffnet die Anwesenheits-Matrix einer Session und persistiert Markierungen.
 * Die Liste der offenen Sessions dient als Einstieg für tägliches Doku-Häkeln.
 */
class AttendanceController extends Controller
{
    private CourseRepository $courses;

    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        CourseRepository $courses,
        private readonly \App\Core\Database $db,
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->courses = $courses;
    }

    public function index(array $params = []): void
    {
        $this->requireFeature('dogschool_attendance');

        $today          = date('Y-m-d');
        $nextWeek       = date('Y-m-d', strtotime('+7 days'));
        $openSessions   = $this->courses->openSessions(50);
        $upcoming       = $this->courses->sessionsBetween($today, $nextWeek);

        /* Premium: zuletzt erfasste Termine mit Quote + Gesamtquote 30 Tage */
        $p = fn(string $t) => $this->db->prefix($t);
        $recent = $this->db->safeFetchAll(
            "SELECT s.id, s.session_date, s.start_time, s.session_number, c.id AS course_id, c.name AS course_name,
                    SUM(a.status IN ('present','late','left_early')) AS present, COUNT(a.id) AS marked
               FROM `{$p('dogschool_course_sessions')}` s
               JOIN `{$p('dogschool_attendance')}` a ON a.session_id = s.id
               LEFT JOIN `{$p('dogschool_courses')}` c ON c.id = s.course_id
              GROUP BY s.id ORDER BY s.session_date DESC, s.start_time DESC LIMIT 12"
        );
        $quota30 = $this->db->safeFetch(
            "SELECT SUM(a.status IN ('present','late','left_early')) AS present, COUNT(*) AS marked
               FROM `{$p('dogschool_attendance')}` a
               JOIN `{$p('dogschool_course_sessions')}` s ON s.id = a.session_id
              WHERE s.session_date >= CURDATE() - INTERVAL 30 DAY"
        ) ?? [];

        $this->render('dogschool/attendance/index.twig', [
            'page_title'    => 'Anwesenheit',
            'active_nav'    => 'attendance',
            'open_sessions' => $openSessions,
            'upcoming'      => $upcoming,
            'recent'        => $recent,
            'quota30'       => $quota30,
        ]);
    }

    public function sessionMatrix(array $params = []): void
    {
        $this->requireFeature('dogschool_attendance');

        $sessionId = (int)($params['session_id'] ?? 0);
        $session   = $this->courses->findSession($sessionId);
        if (!$session) {
            $this->flash('error', 'Termin nicht gefunden.');
            $this->redirect('/anwesenheit');
            return;
        }

        $rows = $this->courses->attendanceForSession($sessionId);

        /* Vorheriger / nächster Termin desselben Kurses (Blättern) */
        $siblings = $this->courses->sessionsForCourse((int)$session['course_id']);
        $prev = $next = null;
        foreach ($siblings as $i => $sib) {
            if ((int)$sib['id'] === $sessionId) {
                $prev = $siblings[$i - 1] ?? null;
                $next = $siblings[$i + 1] ?? null;
                break;
            }
        }

        $this->render('dogschool/attendance/session.twig', [
            'page_title' => 'Anwesenheit: ' . ($session['course_name'] ?? ''),
            'active_nav' => 'attendance',
            'session'    => $session,
            'rows'       => $rows,
            'prev'       => $prev,
            'next'       => $next,
            'session_total' => count($siblings),
            'statuses'   => [
                'present'    => 'Anwesend',
                'absent'     => 'Abwesend',
                'excused'    => 'Entschuldigt',
                'late'       => 'Verspätet',
                'left_early' => 'Früher gegangen',
                'no_show'    => 'Nicht erschienen',
            ],
        ]);
    }

    public function saveMatrix(array $params = []): void
    {
        $this->requireFeature('dogschool_attendance');
        $this->validateCsrf();

        $sessionId = (int)($params['session_id'] ?? 0);
        $session   = $this->courses->findSession($sessionId);
        if (!$session) {
            $this->flash('error', 'Termin nicht gefunden.');
            $this->redirect('/anwesenheit');
            return;
        }

        $attendances = $_POST['attendance'] ?? [];
        $notesMap    = $_POST['notes']      ?? [];
        $userId      = (int)($this->session->getUser()['id'] ?? 0) ?: null;

        if (is_array($attendances)) {
            foreach ($attendances as $enrollmentId => $status) {
                $eid    = (int)$enrollmentId;
                $stat   = (string)$status;
                $note   = (string)($notesMap[$eid] ?? '') ?: null;
                if ($eid > 0 && $stat !== '') {
                    $this->courses->saveAttendance($sessionId, $eid, $stat, $note, $userId);
                }
            }
        }

        /* Thema + Trainingsnotiz des Termins (Premium) */
        $sesData = [];
        if (array_key_exists('session_topic', $_POST)) { $sesData['topic'] = trim((string)$_POST['session_topic']) ?: null; }
        if (array_key_exists('session_notes', $_POST)) { $sesData['notes'] = trim((string)$_POST['session_notes']) ?: null; }
        if ($sesData) {
            try { $this->courses->updateSession($sessionId, $sesData); } catch (\Throwable $e) { error_log('[Attendance] session notes: ' . $e->getMessage()); }
        }

        /* Session als "gehalten" markieren, wenn sie heute/vergangen ist */
        if (($session['status'] ?? '') === 'planned'
            && ($session['session_date'] ?? '9999-12-31') <= date('Y-m-d')) {
            $this->courses->updateSession($sessionId, ['status' => 'held']);
        }

        $this->flash('success', 'Anwesenheit gespeichert.');
        $this->redirect('/anwesenheit/session/' . $sessionId);
    }
}
