<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Hundeschul-Überblick für das Hundeprofil (/patienten/{id}) und das Halterprofil.
 *
 * Liest nur — sammelt Kurse inkl. Anwesenheit, Warteliste, Trainingspläne,
 * Hausaufgaben, Pakete und Einwilligungen eines Hundes bzw. Halters.
 * Jede Abfrage ist einzeln abgesichert: fehlt eine Tabelle (Feature nie genutzt),
 * bleibt der Block einfach leer.
 */
class DogProfileService
{
    public function __construct(private readonly Database $db) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    private function all(string $sql, array $params = []): array
    {
        try {
            return $this->db->safeFetchAll($sql, $params);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Überblick für einen Hund inkl. Auswahllisten für die Schnellaktionen. */
    public function forDog(int $patientId): array
    {
        $d = $this->build('patient_id', $patientId);
        $d['options'] = $this->options();
        return $d;
    }

    /** Buchbare Kurse/Events, aktive Trainingspläne und Pakete. */
    public function options(): array
    {
        return [
            'courses' => $this->all(
                "SELECT c.id, c.name, c.type, c.start_date, c.max_participants,
                        (SELECT COUNT(*) FROM `{$this->t('dogschool_enrollments')}` e WHERE e.course_id = c.id AND e.status = 'active') AS enrolled
                   FROM `{$this->t('dogschool_courses')}` c
                  WHERE c.status IN ('active','full')
                    AND (c.end_date IS NULL OR c.end_date >= CURDATE())
                  ORDER BY c.start_date IS NULL, c.start_date, c.name
                  LIMIT 100"
            ),
            'plans' => $this->all(
                "SELECT id, name, duration_weeks FROM `{$this->t('dogschool_training_plans')}`
                  WHERE is_active = 1 ORDER BY name LIMIT 200"
            ),
            'packages' => $this->all(
                "SELECT id, name, total_units, price_cents FROM `{$this->t('dogschool_packages')}`
                  WHERE is_active = 1 ORDER BY name LIMIT 100"
            ),
        ];
    }

    /** Überblick für alle Hunde eines Halters. */
    public function forOwner(int $ownerId): array
    {
        return $this->build('owner_id', $ownerId);
    }

    private function build(string $col, int $id): array
    {
        $col = $col === 'owner_id' ? 'owner_id' : 'patient_id';

        /* Kurse & Events inkl. Anwesenheit und nächstem Termin */
        $courses = $this->all(
            "SELECT e.id, e.course_id, e.status, e.enrolled_at, e.invoice_id, e.patient_id,
                    COALESCE(e.price_cents, c.price_cents) AS price_cents,
                    c.name AS course_name, c.type AS course_type, c.status AS course_status,
                    c.start_date, c.end_date, c.start_time, c.location,
                    pt.name AS patient_name,
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_attendance')}` a WHERE a.enrollment_id = e.id) AS marked,
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_attendance')}` a WHERE a.enrollment_id = e.id AND a.status IN ('present','late','left_early')) AS attended,
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_course_sessions')}` s WHERE s.course_id = e.course_id AND s.status <> 'cancelled') AS sessions_total,
                    (SELECT MIN(CONCAT(s.session_date, ' ', COALESCE(s.start_time, '00:00:00'))) FROM `{$this->t('dogschool_course_sessions')}` s
                      WHERE s.course_id = e.course_id AND s.status = 'planned' AND s.session_date >= CURDATE()) AS next_session
               FROM `{$this->t('dogschool_enrollments')}` e
               JOIN `{$this->t('dogschool_courses')}` c ON c.id = e.course_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = e.patient_id
              WHERE e.{$col} = ?
              ORDER BY e.status = 'active' DESC, c.start_date DESC, e.id DESC
              LIMIT 50",
            [$id]
        );

        $marked = 0;
        $attended = 0;
        $next = null;
        foreach ($courses as &$c) {
            $c['rate'] = (int)$c['marked'] > 0 ? (int)round(100 * (int)$c['attended'] / (int)$c['marked']) : null;
            if ($c['status'] === 'active') {
                $marked   += (int)$c['marked'];
                $attended += (int)$c['attended'];
                if ($c['next_session'] && ($next === null || $c['next_session'] < $next['at'])) {
                    $next = ['at' => $c['next_session'], 'course' => $c['course_name'], 'course_id' => (int)$c['course_id'], 'location' => $c['location'], 'patient' => $c['patient_name']];
                }
            }
        }
        unset($c);

        $waitlist = $this->all(
            "SELECT w.id, w.course_id, w.position, w.status, w.created_at, c.name AS course_name, pt.name AS patient_name
               FROM `{$this->t('dogschool_waitlist')}` w
               JOIN `{$this->t('dogschool_courses')}` c ON c.id = w.course_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = w.patient_id
              WHERE w.{$col} = ? AND w.status IN ('waiting','offered')
              ORDER BY w.created_at",
            [$id]
        );

        $plans = $this->all(
            "SELECT a.id, a.plan_id, a.status, a.start_date, a.target_end_date, a.completed_at,
                    p.name AS plan_name, p.duration_weeks, pt.name AS patient_name,
                    (SELECT COUNT(DISTINCT pe.exercise_id) FROM `{$this->t('dogschool_plan_exercises')}` pe WHERE pe.plan_id = a.plan_id) AS total_exercises,
                    (SELECT COUNT(DISTINCT pg.exercise_id) FROM `{$this->t('dogschool_training_progress')}` pg
                      WHERE pg.assignment_id = a.id AND pg.mastery_level >= 3) AS mastered,
                    (SELECT MAX(pg.recorded_at) FROM `{$this->t('dogschool_training_progress')}` pg WHERE pg.assignment_id = a.id) AS last_progress_at,
                    (SELECT COUNT(*) FROM `{$this->t('dogschool_homework')}` h WHERE h.assignment_id = a.id AND h.status = 'open') AS homework_open
               FROM `{$this->t('dogschool_plan_assignments')}` a
               LEFT JOIN `{$this->t('dogschool_training_plans')}` p ON p.id = a.plan_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = a.patient_id
              WHERE a.{$col} = ?
              ORDER BY a.status = 'active' DESC, a.start_date DESC
              LIMIT 20",
            [$id]
        );
        foreach ($plans as &$p) {
            $p['pct'] = (int)$p['total_exercises'] > 0 ? (int)round(100 * (int)$p['mastered'] / (int)$p['total_exercises']) : 0;
        }
        unset($p);

        $homework = $this->all(
            "SELECT h.id, h.assignment_id, h.title, h.due_date, h.status, h.owner_feedback, pt.name AS patient_name
               FROM `{$this->t('dogschool_homework')}` h
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = h.patient_id
              WHERE h.patient_id " . ($col === 'patient_id' ? '= ?' : "IN (SELECT id FROM `{$this->t('patients')}` WHERE owner_id = ?)") . "
                AND h.status = 'open'
              ORDER BY h.due_date IS NULL, h.due_date
              LIMIT 10",
            [$id]
        );

        /* Pakete: beim Hund auch die Karten des Halters ohne Hund-Zuordnung (gelten für alle seine Hunde) */
        $pkgWhere = $col === 'patient_id'
            ? "(b.patient_id = ? OR (b.patient_id IS NULL AND b.owner_id = (SELECT owner_id FROM `{$this->t('patients')}` WHERE id = ?)))"
            : 'b.owner_id = ?';
        $packages = $this->all(
            "SELECT b.id, b.package_id, b.units_total, b.units_used, b.purchased_at, b.expires_at, b.status, b.invoice_id,
                    pk.name AS package_name, pt.name AS patient_name
               FROM `{$this->t('dogschool_package_balances')}` b
               LEFT JOIN `{$this->t('dogschool_packages')}` pk ON pk.id = b.package_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = b.patient_id
              WHERE {$pkgWhere}
              ORDER BY b.status = 'active' DESC, b.purchased_at DESC
              LIMIT 20",
            $col === 'patient_id' ? [$id, $id] : [$id]
        );
        $unitsLeft = 0;
        foreach ($packages as &$b) {
            $b['left'] = max(0, (int)$b['units_total'] - (int)$b['units_used']);
            $b['expiring'] = $b['status'] === 'active' && $b['expires_at'] && strtotime((string)$b['expires_at']) < strtotime('+30 days');
            if ($b['status'] === 'active') {
                $unitsLeft += $b['left'];
            }
        }
        unset($b);

        /* Einwilligungen: Pflicht-Dokumente gegen die Unterschriften des Halters */
        $ownerId = $col === 'owner_id' ? $id : (int)($this->db->safeFetchColumn(
            "SELECT owner_id FROM `{$this->t('patients')}` WHERE id = ?", [$id]
        ) ?: 0);
        $consents = [];
        if ($ownerId > 0) {
            $consents = $this->all(
                "SELECT c.id, c.name, c.is_required,
                        (SELECT s.status FROM `{$this->t('dogschool_consent_signatures')}` s
                          WHERE s.consent_id = c.id AND s.owner_id = ?
                            AND (s.patient_id IS NULL" . ($col === 'patient_id' ? ' OR s.patient_id = ?' : ' OR 1=1') . ")
                          ORDER BY s.status = 'signed' DESC, s.id DESC LIMIT 1) AS sig_status
                   FROM `{$this->t('dogschool_consents')}` c
                  WHERE c.is_active = 1
                  ORDER BY c.is_required DESC, c.name",
                $col === 'patient_id' ? [$ownerId, $id] : [$ownerId]
            );
        }
        $consentsMissing = 0;
        foreach ($consents as $cs) {
            if ((int)$cs['is_required'] === 1 && $cs['sig_status'] !== 'signed') {
                $consentsMissing++;
            }
        }

        $active = array_filter($courses, fn($c) => $c['status'] === 'active');
        $unbilled = array_filter($courses, fn($c) => !$c['invoice_id'] && (int)$c['price_cents'] > 0 && in_array($c['status'], ['active', 'completed'], true));

        return [
            'courses'   => $courses,
            'waitlist'  => $waitlist,
            'plans'     => $plans,
            'homework'  => $homework,
            'packages'  => $packages,
            'consents'  => $consents,
            'next'      => $next,
            'stats'     => [
                'courses_active'   => count($active),
                'courses_total'    => count($courses),
                'attendance_rate'  => $marked > 0 ? (int)round(100 * $attended / $marked) : null,
                'attended'         => $attended,
                'marked'           => $marked,
                'plans_active'     => count(array_filter($plans, fn($p) => $p['status'] === 'active')),
                'homework_open'    => count($homework),
                'units_left'       => $unitsLeft,
                'consents_missing' => $consentsMissing,
                'unbilled'         => count($unbilled),
            ],
            'is_empty'  => !$courses && !$waitlist && !$plans && !$packages,
        ];
    }

    /**
     * Kompakte Kennzahlen je Hund für die Hundeliste (eine Abfrage pro Kennzahl, gruppiert).
     * @param int[] $patientIds
     * @return array<int, array{courses:int, plans:int, units:int, next:?string}>
     */
    public function listBadges(array $patientIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $patientIds)));
        if (!$ids) {
            return [];
        }
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        foreach ($ids as $i) {
            $out[$i] = ['courses' => 0, 'course_names' => [], 'plans' => 0, 'units' => 0];
        }
        foreach ($this->all(
            "SELECT e.patient_id, c.name FROM `{$this->t('dogschool_enrollments')}` e
               JOIN `{$this->t('dogschool_courses')}` c ON c.id = e.course_id
              WHERE e.status = 'active' AND e.patient_id IN ($in)", $ids) as $r) {
            $out[(int)$r['patient_id']]['courses']++;
            $out[(int)$r['patient_id']]['course_names'][] = $r['name'];
        }
        foreach ($this->all(
            "SELECT patient_id, COUNT(*) n FROM `{$this->t('dogschool_plan_assignments')}`
              WHERE status = 'active' AND patient_id IN ($in) GROUP BY patient_id", $ids) as $r) {
            $out[(int)$r['patient_id']]['plans'] = (int)$r['n'];
        }
        foreach ($this->all(
            "SELECT patient_id, SUM(GREATEST(units_total - units_used, 0)) n FROM `{$this->t('dogschool_package_balances')}`
              WHERE status = 'active' AND patient_id IN ($in) GROUP BY patient_id", $ids) as $r) {
            $out[(int)$r['patient_id']]['units'] = (int)$r['n'];
        }
        return $out;
    }
}
