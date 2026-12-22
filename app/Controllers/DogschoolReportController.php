<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;

/**
 * Hundeschul-Reports.
 *
 * Aggregierte Auswertungen über Kurse, Teilnehmer, Anwesenheit und
 * Paket-Verkäufe. Rein lesend — nutzt nur SELECT-Queries.
 */
class DogschoolReportController extends Controller
{
    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        private readonly Database $db,
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        $this->requireFeature('dogschool_reports');

        $prefix = fn(string $t) => $this->db->prefix($t);

        /* Zeitraum: 3 / 6 / 12 Monate (Standard 12) */
        $months = (int)$this->get('monate', 12);
        if (!in_array($months, [3, 6, 12], true)) {
            $months = 12;
        }
        $from = date('Y-m-01', strtotime('-' . ($months - 1) . ' months'));
        $to   = date('Y-m-d');

        /* 1) Kurs-Auslastung (laufende + volle Kurse; vorher wegen "NULLS LAST" nie geladen) */
        $utilization = $this->db->safeFetchAll(
            "SELECT c.id, c.name, c.status, c.type, c.max_participants,
                    (SELECT COUNT(*) FROM `{$prefix('dogschool_enrollments')}` e
                      WHERE e.course_id = c.id AND e.status = 'active') AS enrolled,
                    (SELECT COUNT(*) FROM `{$prefix('dogschool_waitlist')}` w
                      WHERE w.course_id = c.id AND w.status IN ('waiting','offered')) AS waiting
               FROM `{$prefix('dogschool_courses')}` c
              WHERE c.status IN ('active','full')"
        );
        foreach ($utilization as &$u) {
            $u['pct'] = (int)$u['max_participants'] > 0
                ? (int)round(100 * (int)$u['enrolled'] / (int)$u['max_participants']) : 0;
        }
        unset($u);
        usort($utilization, fn($x, $y) => $y['pct'] <=> $x['pct']);
        $seatsTotal = array_sum(array_map(fn($u) => (int)$u['max_participants'], $utilization));
        $seatsUsed  = array_sum(array_map(fn($u) => min((int)$u['enrolled'], (int)$u['max_participants']), $utilization));

        /* 2) Anwesenheit je Kurs im Zeitraum (Später zählt als da) */
        $attendance = $this->db->safeFetchAll(
            "SELECT c.id, c.name,
                    SUM(a.status = 'present') AS present,
                    SUM(a.status = 'late')    AS late,
                    SUM(a.status = 'excused') AS excused,
                    SUM(a.status = 'absent')  AS absent,
                    COUNT(a.id) AS total
               FROM `{$prefix('dogschool_courses')}` c
               JOIN `{$prefix('dogschool_course_sessions')}` s ON s.course_id = c.id
               JOIN `{$prefix('dogschool_attendance')}` a     ON a.session_id = s.id
              WHERE s.session_date BETWEEN ? AND ?
              GROUP BY c.id, c.name",
            [$from, $to]
        );
        $attTotal = 0;
        $attHere  = 0;
        foreach ($attendance as &$a) {
            $here = (int)$a['present'] + (int)$a['late'];
            $a['pct_present'] = (int)$a['total'] > 0 ? (int)round(100 * $here / (int)$a['total']) : 0;
            $attTotal += (int)$a['total'];
            $attHere  += $here;
        }
        unset($a);
        usort($attendance, fn($x, $y) => $x['pct_present'] <=> $y['pct_present']);

        /* 3) Umsatz je Monat (Rechnungen, brutto, ohne Entwürfe/Stornos) – Kurs / Paket / Sonstige */
        $monthly = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $k = date('Y-m', strtotime(date('Y-m-01') . " -{$i} months"));
            $monthly[$k] = ['month' => $k, 'course' => 0.0, 'package' => 0.0, 'other' => 0.0, 'enrollments' => 0];
        }
        $rows = $this->db->safeFetchAll(
            "SELECT DATE_FORMAT(i.issue_date, '%Y-%m') AS m,
                    CASE WHEN i.notes LIKE 'Automatisch aus Kurs-Einschreibung%' THEN 'course'
                         WHEN i.notes LIKE 'Automatisch aus Paket-Verkauf%'      THEN 'package'
                         ELSE 'other' END AS src,
                    SUM(p.quantity * p.unit_price * (1 + p.tax_rate / 100)) AS gross
               FROM `{$prefix('invoices')}` i
               JOIN `{$prefix('invoice_positions')}` p ON p.invoice_id = i.id
              WHERE i.issue_date BETWEEN ? AND ? AND i.status IN ('paid','open','overdue')
              GROUP BY m, src",
            [$from, $to]
        );
        foreach ($rows as $r) {
            if (isset($monthly[$r['m']])) {
                $monthly[$r['m']][$r['src']] += (float)$r['gross'];
            }
        }
        foreach ($this->db->safeFetchAll(
            "SELECT DATE_FORMAT(enrolled_at, '%Y-%m') AS m, COUNT(*) AS n
               FROM `{$prefix('dogschool_enrollments')}`
              WHERE enrolled_at >= ? GROUP BY m",
            [$from]
        ) as $r) {
            if (isset($monthly[$r['m']])) {
                $monthly[$r['m']]['enrollments'] = (int)$r['n'];
            }
        }
        $revenue = ['course' => 0.0, 'package' => 0.0, 'other' => 0.0];
        foreach ($monthly as $mm) {
            foreach ($revenue as $k => $_) {
                $revenue[$k] += $mm[$k];
            }
        }

        /* 4) Beliebteste Kursarten (Teilnahmen im Zeitraum) */
        $topTypes = $this->db->safeFetchAll(
            "SELECT c.type, COUNT(*) AS n
               FROM `{$prefix('dogschool_enrollments')}` e
               JOIN `{$prefix('dogschool_courses')}` c ON c.id = e.course_id
              WHERE e.enrolled_at >= ? AND e.status <> 'cancelled'
              GROUP BY c.type ORDER BY n DESC LIMIT 6",
            [$from]
        );
        $typeNames = [];
        foreach ($this->db->safeFetchAll(
            "SELECT slug, name, color FROM `{$prefix('dogschool_course_categories')}`"
        ) as $c) {
            $typeNames[$c['slug']] = ['name' => $c['name'], 'color' => $c['color']];
        }

        /* 5) Interessenten im Zeitraum + Herkunft */
        $leadTotal = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$prefix('dogschool_leads')}` WHERE created_at >= ?", [$from]
        );
        $leadConverted = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$prefix('dogschool_leads')}` WHERE created_at >= ? AND status = 'converted'", [$from]
        );
        $leadSources = $this->db->safeFetchAll(
            "SELECT COALESCE(NULLIF(source, ''), 'sonstige') AS source, COUNT(*) AS n,
                    SUM(status = 'converted') AS converted
               FROM `{$prefix('dogschool_leads')}` WHERE created_at >= ?
              GROUP BY COALESCE(NULLIF(source, ''), 'sonstige') ORDER BY n DESC LIMIT 6",
            [$from]
        );
        $conversionPct = $leadTotal > 0 ? round($leadConverted * 100 / $leadTotal, 1) : 0;

        $newEnrollments = array_sum(array_column($monthly, 'enrollments'));

        $this->render('dogschool/reports/index.twig', [
            'page_title'       => 'Auswertungen',
            'active_nav'       => 'reports',
            'months'           => $months,
            'from'             => $from,
            'utilization'      => $utilization,
            'seats_total'      => $seatsTotal,
            'seats_used'       => $seatsUsed,
            'attendance'       => $attendance,
            'attendance_pct'   => $attTotal > 0 ? (int)round(100 * $attHere / $attTotal) : null,
            'monthly'          => array_values($monthly),
            'revenue'          => $revenue,
            'revenue_total'    => array_sum($revenue),
            'new_enrollments'  => $newEnrollments,
            'top_types'        => $topTypes,
            'type_names'       => $typeNames,
            'lead_total'       => $leadTotal,
            'lead_converted'   => $leadConverted,
            'lead_sources'     => $leadSources,
            'conversion_pct'   => $conversionPct,
            /* Altwerte (Cent, gesamt) bleiben für Kompatibilität erhalten */
            'revenue_courses'  => (int)round($revenue['course'] * 100),
            'revenue_packages' => (int)round($revenue['package'] * 100),
        ]);
    }
}
