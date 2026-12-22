<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Database;
use App\Repositories\CourseRepository;
use App\Services\DogschoolInvoiceService;
use App\Services\PushNotificationService;

/**
 * Kursbuchung durch Halter – gemeinsam genutzt vom Web-Portal
 * (OwnerPortalBookingController) und der Halter-App (OwnerPortalMobileController).
 *
 * Gibt nur öffentliche Kursangaben heraus (keine Notizen, Trainer-IDs, Steuersätze).
 */
class DogschoolBookingService
{
    /** Spalten, die Halter sehen dürfen */
    private const PUBLIC_COLS = 'c.id, c.name, c.type, c.description, c.level, c.location, c.start_date, c.end_date,
                                 c.weekday, c.start_time, c.duration_minutes, c.max_participants, c.price_cents,
                                 c.num_sessions, c.status';

    public function __construct(
        private readonly Database $db,
        private readonly CourseRepository $courses,
        private readonly ?DogschoolInvoiceService $invoices = null,
        private readonly ?PushNotificationService $push = null,
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    /** Buchbare Kurse inkl. freie Plätze, Termine und was der Halter schon gebucht hat. */
    public function catalog(int $ownerId): array
    {
        $rows = $this->db->safeFetchAll(
            "SELECT " . self::PUBLIC_COLS . ",
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_enrollments')}` e
                      WHERE e.course_id = c.id AND e.status = 'active') AS enrolled_count,
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_course_sessions')}` s
                      WHERE s.course_id = c.id AND (s.status IS NULL OR s.status <> 'cancelled')) AS sessions_planned,
                    (SELECT MIN(s.session_date) FROM `{$this->t('dogschool_course_sessions')}` s
                      WHERE s.course_id = c.id AND s.session_date >= CURDATE()
                        AND (s.status IS NULL OR s.status <> 'cancelled')) AS next_date
               FROM `{$this->t('dogschool_courses')}` c
              WHERE c.status IN ('active', 'full')
                AND (c.end_date IS NULL OR c.end_date >= CURDATE())
              ORDER BY c.start_date IS NULL, c.start_date ASC, c.name ASC"
        );
        $mine = $this->ownerBookings($ownerId);
        foreach ($rows as &$c) {
            $c = $this->decorate($c, $mine);
        }
        unset($c);
        return $rows;
    }

    /** Ein Kurs mit Terminen und Buchungsstatus je Hund des Halters. */
    public function detail(int $courseId, int $ownerId): ?array
    {
        $c = $this->db->safeFetch(
            "SELECT " . self::PUBLIC_COLS . ",
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_enrollments')}` e
                      WHERE e.course_id = c.id AND e.status = 'active') AS enrolled_count
               FROM `{$this->t('dogschool_courses')}` c
              WHERE c.id = ? AND c.status NOT IN ('draft')",
            [$courseId]
        );
        if (!$c) {
            return null;
        }
        $c = $this->decorate($c, $this->ownerBookings($ownerId));
        $c['sessions'] = $this->db->safeFetchAll(
            "SELECT session_number, session_date, start_time, duration_minutes, topic, status
               FROM `{$this->t('dogschool_course_sessions')}`
              WHERE course_id = ?
              ORDER BY session_date ASC, start_time ASC, session_number ASC",
            [$courseId]
        );
        $c['dogs'] = [];
        foreach ($this->pets($ownerId) as $p) {
            $pid = (int)$p['id'];
            $c['dogs'][] = [
                'id'     => $pid,
                'name'   => $p['name'],
                'status' => in_array($pid, $c['enrolled_dog_ids'], true) ? 'enrolled'
                          : (in_array($pid, $c['waitlist_dog_ids'], true) ? 'waitlist' : 'free'),
            ];
        }
        return $c;
    }

    /** Lebende Hunde/Tiere des Halters. */
    public function pets(int $ownerId): array
    {
        return $this->db->safeFetchAll(
            "SELECT id, name FROM `{$this->t('patients')}`
              WHERE owner_id = ? AND (status IS NULL OR status NOT IN ('verstorben','deceased','archived'))
              ORDER BY name",
            [$ownerId]
        );
    }

    /**
     * Hund einschreiben (oder bei vollem Kurs auf die Warteliste).
     * @return array{result:string, enrollment_id?:int, patient?:array, course?:array}
     *   result: invalid | not_owner | not_bookable | already | already_waiting | waitlist | waitlist_error | enrolled | error
     */
    public function enroll(int $courseId, int $ownerId, int $patientId): array
    {
        if ($courseId <= 0 || $patientId <= 0) {
            return ['result' => 'invalid'];
        }
        $patient = $this->db->safeFetch(
            "SELECT id, owner_id, name FROM `{$this->t('patients')}` WHERE id = ? AND owner_id = ? LIMIT 1",
            [$patientId, $ownerId]
        );
        if (!$patient) {
            return ['result' => 'not_owner'];
        }
        $course = $this->courses->findWithStats($courseId);
        if (!$course || !in_array($course['status'], ['active', 'full'], true)
            || (!empty($course['end_date']) && $course['end_date'] < date('Y-m-d'))) {
            return ['result' => 'not_bookable'];
        }
        $already = $this->db->safeFetchColumn(
            "SELECT id FROM `{$this->t('dogschool_enrollments')}`
              WHERE course_id = ? AND patient_id = ? AND status = 'active' LIMIT 1",
            [$courseId, $patientId]
        );
        if ($already) {
            return ['result' => 'already', 'course' => $course];
        }

        $maxPart = (int)$course['max_participants'];
        if ($maxPart > 0 && (int)$course['enrolled_count'] >= $maxPart) {
            $waiting = $this->db->safeFetchColumn(
                "SELECT id FROM `{$this->t('dogschool_waitlist')}`
                  WHERE course_id = ? AND patient_id = ? AND status IN ('waiting','offered') LIMIT 1",
                [$courseId, $patientId]
            );
            if ($waiting) {
                return ['result' => 'already_waiting', 'course' => $course];
            }
            try {
                $this->courses->addToWaitlist($courseId, [
                    'patient_id' => $patientId,
                    'owner_id'   => $ownerId,
                    'status'     => 'waiting',
                ]);
                return ['result' => 'waitlist', 'course' => $course];
            } catch (\Throwable $e) {
                error_log('[PortalBooking] waitlist failed: ' . $e->getMessage());
                return ['result' => 'waitlist_error'];
            }
        }

        $enrollmentId = (int)$this->courses->enroll($courseId, $patientId, $ownerId);
        if ($enrollmentId <= 0) {
            return ['result' => 'error'];
        }
        try {
            $this->courses->recalculateStatus($courseId);
        } catch (\Throwable) {}

        /* Rechnung automatisch erzeugen (nicht fatal – Hundeschule kann sie nachträglich erstellen) */
        if ($this->invoices) {
            try {
                $this->invoices->createForEnrollment($enrollmentId);
            } catch (\Throwable $e) {
                error_log('[PortalBooking] auto-invoice failed: ' . $e->getMessage());
            }
        }
        /* Push an alle Trainer */
        if ($this->push) {
            try {
                $this->push->notifyAllTherapists(
                    0,
                    'new_training',
                    sprintf('%s wurde in "%s" eingeschrieben.', $patient['name'] ?? 'Ein Hund', $course['name'] ?? 'Kurs'),
                    ['screen' => 'patient', 'patient_id' => $patientId],
                    'course',
                    $courseId
                );
            } catch (\Throwable) {}
        }
        return ['result' => 'enrolled', 'enrollment_id' => $enrollmentId, 'patient' => $patient, 'course' => $course];
    }

    /** @return array{enrolled: array<int,int[]>, waiting: array<int,int[]>} */
    private function ownerBookings(int $ownerId): array
    {
        $out = ['enrolled' => [], 'waiting' => []];
        foreach ($this->db->safeFetchAll(
            "SELECT e.course_id, e.patient_id FROM `{$this->t('dogschool_enrollments')}` e
               JOIN `{$this->t('patients')}` p ON p.id = e.patient_id AND p.owner_id = ?
              WHERE e.status = 'active'",
            [$ownerId]
        ) as $r) {
            $out['enrolled'][(int)$r['course_id']][] = (int)$r['patient_id'];
        }
        foreach ($this->db->safeFetchAll(
            "SELECT w.course_id, w.patient_id FROM `{$this->t('dogschool_waitlist')}` w
               JOIN `{$this->t('patients')}` p ON p.id = w.patient_id AND p.owner_id = ?
              WHERE w.status IN ('waiting','offered')",
            [$ownerId]
        ) as $r) {
            $out['waiting'][(int)$r['course_id']][] = (int)$r['patient_id'];
        }
        return $out;
    }

    private function decorate(array $c, array $mine): array
    {
        $id  = (int)$c['id'];
        $max = (int)$c['max_participants'];
        $cnt = (int)$c['enrolled_count'];
        $c['id']               = $id;
        $c['enrolled_count']   = $cnt;
        $c['max_participants'] = $max;
        $c['price_cents']      = (int)$c['price_cents'];
        $c['num_sessions']     = (int)$c['num_sessions'];
        $c['free_spots']       = $max > 0 ? max(0, $max - $cnt) : null;
        $c['is_full']          = $max > 0 && $cnt >= $max;
        $c['enrolled_dog_ids'] = $mine['enrolled'][$id] ?? [];
        $c['waitlist_dog_ids'] = $mine['waiting'][$id] ?? [];
        return $c;
    }
}
