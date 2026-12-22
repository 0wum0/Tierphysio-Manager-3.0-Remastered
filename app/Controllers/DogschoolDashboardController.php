<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Repositories\CourseRepository;
use App\Repositories\PackageRepository;
use App\Services\DogschoolInvoiceService;
use App\Services\DogschoolSeedService;
use App\Services\FeatureGateService;

/**
 * Hundeschul-Startseite mit Tagesübersicht und Finanz-/Lead-KPIs.
 *
 * Zeigt:
 *   - Heutige Kurstermine, Nächste 7 Tage, Offene (unmarkierte) Sessions
 *   - Kurs-KPIs:     aktive Kurse, freie Plätze, volle Kurse, Warteliste
 *   - Rechnungs-KPIs: offen, überfällig, bezahlt Monat, bezahlt Jahr
 *     (gegated auf `dogschool_invoicing`)
 *   - Anfragen-/Lead-KPIs: neue Buchungsanfragen, aktive Leads
 *     (gegated auf `dogschool_online_booking` / `dogschool_leads`)
 *
 * Die KPI-Karten sind im Template klickbar und führen direkt auf den
 * jeweiligen Listen-Screen mit passendem Filter — keine Sackgassen.
 */
class DogschoolDashboardController extends Controller
{
    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        private readonly CourseRepository $courses,
        private readonly PackageRepository $packages,
        private readonly DogschoolSeedService $seed,
        private readonly DogschoolInvoiceService $dsInvoices,
        private readonly FeatureGateService $featureGate,
        private readonly Database $db,
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        /* Kein `requireFeature('dogschool_dashboard')` — das Dashboard IST die
         * Startseite jedes Trainer-Tenants. Wenn das Feature fehlt, wollen wir
         * keinen 403 zeigen (Nutzer wäre komplett ausgesperrt), sondern eine
         * minimale Variante mit den verfügbaren Sektionen. Jedes KPI-Segment
         * unten ist individuell gegated — fehlende Features werden im Template
         * per {% if features.xxx %} ausgeblendet. */

        /* Bei erstem Besuch des Hundeschul-Dashboards Standard-Inhalte
         * einspielen (Kursarten, Übungen-Katalog, Consent-Vorlagen,
         * Trainingsplan-Vorlagen). Idempotent — kostet nach erstem Run 0ms.
         * Self-Heal: bei Migration-/Seed-Fehler weiter mit leeren Daten,
         * damit das Dashboard nicht komplett scheitert. */
        try { $this->seed->seed(); } catch (\Throwable $e) {
            error_log('[DogschoolDashboard] seed failed: ' . $e->getMessage());
        }

        $today    = date('Y-m-d');
        $nextWeek = date('Y-m-d', strtotime('+7 days'));

        /* Alle Repo-Methoden sind bereits safeFetch-basiert → liefern 0/[]
         * bei fehlenden Tabellen. Doppelter try/catch-Wrap nur als Defense. */
        $stats = [
            'active_courses'   => 0,
            'free_spots_total' => 0,
            'waitlist_total'   => 0,
            'full_courses'     => 0,
        ];
        $todaySessions = $upcomingSessions = $openSessions = [];
        try {
            $stats = [
                'active_courses'    => $this->courses->countByStatus('active'),
                'free_spots_total'  => $this->courses->countFreeSpotsTotal(),
                'waitlist_total'    => $this->courses->countWaitlistTotal(),
                'full_courses'      => $this->courses->countByStatus('full'),
            ];
            $todaySessions    = $this->courses->sessionsBetween($today, $today);
            $upcomingSessions = $this->courses->sessionsBetween($today, $nextWeek);
            $openSessions     = $this->courses->openSessions(10);
        } catch (\Throwable $e) {
            error_log('[DogschoolDashboard] course stats failed: ' . $e->getMessage());
        }

        /* ── Kalendertermine (Ticket #37): Termine aus dem TheraPano-Kalender
         * erscheinen zusätzlich zu den Kurs-Terminen unter „Heute“ / „Nächste 7 Tage“. */
        $todayAppointments    = $this->calendarAppointments($today, $today);
        $upcomingAppointments = $this->calendarAppointments($today, $nextWeek);
        $agendaToday    = $this->buildAgenda($todaySessions, $todayAppointments);
        $agendaUpcoming = $this->buildAgenda($upcomingSessions, $upcomingAppointments);

        /* ── Finanz-KPIs (Rechnungen) ──
         * Invoice-Tabelle existiert in jedem Tenant → KPIs immer laden,
         * auch wenn dogschool_invoicing-Feature nicht aktiv ist (Basic-Plan-
         * Tenants bekommen so trotzdem ihren Umsatz zu sehen). Fehler → null. */
        $invoiceStats = null;
        try {
            $invoiceStats = $this->dsInvoices->getStats();
        } catch (\Throwable $e) {
            error_log('[DogschoolDashboard] invoice stats failed: ' . $e->getMessage());
        }

        /* ── Anfragen / Leads ──
         * Counts per safeFetchColumn, fallback 0 wenn Tabelle noch nicht
         * migriert ist (erste Installation ohne 050-Migration). */
        $newBookingRequests = 0;
        if ($this->featureGate->isEnabled('dogschool_online_booking')) {
            $newBookingRequests = (int)$this->db->safeFetchColumn(
                "SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_booking_requests')}`
                  WHERE status = 'pending'"
            );
        }

        $activeLeads = 0;
        if ($this->featureGate->isEnabled('dogschool_leads')) {
            $activeLeads = (int)$this->db->safeFetchColumn(
                "SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_leads')}`
                  WHERE status IN ('new', 'contacted')"
            );
        }

        /* Features-Map explizit an Template durchreichen, damit Sektionen
         * im Template per {% if features.dogschool_xxx %} gegated werden
         * können (Dashboard rendert immer, nur Teile verstecken sich). */
        $features = [
            'dogschool_courses'        => $this->featureGate->isEnabled('dogschool_courses'),
            'dogschool_invoicing'      => $this->featureGate->isEnabled('dogschool_invoicing'),
            'dogschool_leads'          => $this->featureGate->isEnabled('dogschool_leads'),
            'dogschool_online_booking' => $this->featureGate->isEnabled('dogschool_online_booking'),
            'dogschool_packages'       => $this->featureGate->isEnabled('dogschool_packages'),
            'dogschool_waitlist'       => $this->featureGate->isEnabled('dogschool_waitlist'),
            'dogschool_attendance'     => $this->featureGate->isEnabled('dogschool_attendance'),
        ];
        /* Vollständige Map beibehalten (Seitenleiste nutzt `features` ebenfalls). */
        $features = array_merge($this->featureGate->all(), $features);

        $packageCatalog = [];
        if ($features['dogschool_packages']) {
            try {
                $packageCatalog = $this->packages->listActive();
            } catch (\Throwable $e) {
                error_log('[DogschoolDashboard] package catalog failed: ' . $e->getMessage());
            }
        }

        /* ── Premium-Dashboard: Zusatzdaten (alle fehlertolerant) ── */
        $insights = $this->premiumInsights($features, $agendaUpcoming, $today);

        $this->render('dogschool/dashboard/index.twig', [
            'insights'            => $insights,
            'page_title'          => 'Hundeschul-Übersicht',
            'active_nav'          => 'dashboard',
            'stats'               => $stats,
            'today_sessions'      => $todaySessions,
            'agenda_today'        => $agendaToday,
            'agenda_upcoming'     => $agendaUpcoming,
            'upcoming_sessions'   => $upcomingSessions,
            'open_sessions'       => $openSessions,
            'invoice_stats'       => $invoiceStats,
            'new_booking_requests'=> $newBookingRequests,
            'active_leads'        => $activeLeads,
            'features'            => $features,
            'package_catalog'     => $packageCatalog,
            'dog_options'         => !empty($features['dogschool_packages']) ? $this->packages->dogOptions() : [],
        ]);
    }

    /** Termine aus dem Kalender (ohne abgesagte und ohne aus Google importierte). */
    private function calendarAppointments(string $from, string $to): array
    {
        $a = $this->db->prefix('appointments');
        if (!$this->db->tableExists($a)) {
            return [];
        }
        $sel = "SELECT a.id, a.title, a.start_at, a.end_at, a.all_day, a.status,
                       p.name AS patient_name, CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name
                  FROM `{$a}` a
                  LEFT JOIN `{$this->db->prefix('patients')}` p ON p.id = a.patient_id
                  LEFT JOIN `{$this->db->prefix('owners')}` o ON o.id = COALESCE(a.owner_id, p.owner_id)
                 WHERE DATE(a.start_at) BETWEEN ? AND ?
                   AND a.status NOT IN ('cancelled','noshow')";
        $rows = $this->db->safeFetchAll($sel . " AND COALESCE(a.google_event_id, '') = '' ORDER BY a.start_at", [$from, $to]);
        if (!$rows && !$this->db->columnExists($a, 'google_event_id')) {
            $rows = $this->db->safeFetchAll($sel . ' ORDER BY a.start_at', [$from, $to]);
        }
        return $rows;
    }

    /** Kurs-Termine und Kalendertermine zu einer zeitlich sortierten Liste zusammenführen. */
    private function buildAgenda(array $sessions, array $appointments): array
    {
        $items = [];
        foreach ($sessions as $s) {
            $items[] = [
                'kind'  => 'course',
                'date'  => (string)($s['session_date'] ?? ''),
                'time'  => substr((string)($s['start_time'] ?? ''), 0, 5),
                'title' => (string)($s['course_name'] ?? ''),
                'sub'   => trim(implode(' · ', array_filter([(string)($s['topic'] ?? ''), (string)($s['location'] ?? '')]))),
                'link'  => '/kurse/' . (int)($s['course_id'] ?? 0),
                'count' => ($s['enrolled_count'] ?? 0) . '/' . ($s['max_participants'] ?? 0),
                'session_id' => (int)($s['id'] ?? 0),
            ];
        }
        foreach ($appointments as $a) {
            $start = strtotime((string)$a['start_at']);
            $items[] = [
                'kind'  => 'appointment',
                'date'  => date('Y-m-d', $start),
                'time'  => !empty($a['all_day']) ? 'ganztags' : date('H:i', $start),
                'title' => (string)($a['title'] ?: 'Termin'),
                'sub'   => trim(implode(' · ', array_filter([(string)($a['patient_name'] ?? ''), trim((string)($a['owner_name'] ?? ''))]))),
                'link'  => '/kalender',
                'count' => '',
                'session_id' => 0,
            ];
        }
        usort($items, fn($x, $y) => strcmp($x['date'] . ($x['time'] === 'ganztags' ? '00:00' : $x['time']),
                                           $y['date'] . ($y['time'] === 'ganztags' ? '00:00' : $y['time'])));
        return $items;
    }

    /**
     * Zusatzdaten für das Premium-Dashboard. Jede Abfrage ist über safeFetch*
     * abgesichert: fehlt eine Tabelle/Spalte, bleibt der Bereich einfach leer.
     */
    private function premiumInsights(array $features, array $agendaUpcoming, string $today): array
    {
        $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];

        /* Wochenleiste: heute + 6 Tage, Termine je Tag */
        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $d = date('Y-m-d', strtotime($today . " +{$i} days"));
            $week[$d] = ['date' => $d, 'wd' => $wd[(int)date('w', strtotime($d))],
                         'day' => date('d', strtotime($d)), 'count' => 0, 'today' => $i === 0];
        }
        foreach ($agendaUpcoming as $it) {
            if (isset($week[$it['date']])) {
                $week[$it['date']]['count']++;
            }
        }
        $maxDay = max(1, ...array_column($week, 'count'));

        $p = fn(string $t) => $this->db->prefix($t);

        /* Hunde */
        $dogsTotal = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$p('patients')}` WHERE COALESCE(status,'') NOT IN ('verstorben','deceased','archiviert','archived')"
        );
        $dogsNewMonth = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$p('patients')}` WHERE created_at >= ?", [date('Y-m-01')]
        );

        /* Geburtstage der Hunde in den nächsten 14 Tagen */
        $birthdays = $this->db->safeFetchAll(
            "SELECT id, name, birth_date,
                    TIMESTAMPDIFF(YEAR, birth_date, CURDATE() + INTERVAL 14 DAY) AS age_next,
                    DATEDIFF(
                      DATE_ADD(birth_date, INTERVAL (YEAR(CURDATE()) - YEAR(birth_date)
                        + IF(DATE_FORMAT(birth_date,'%m%d') < DATE_FORMAT(CURDATE(),'%m%d'), 1, 0)) YEAR),
                      CURDATE()) AS days_until
               FROM `{$p('patients')}`
              WHERE birth_date IS NOT NULL AND birth_date > '1990-01-01'
                AND COALESCE(status,'') NOT IN ('verstorben','deceased')
              HAVING days_until BETWEEN 0 AND 14
              ORDER BY days_until ASC LIMIT 6"
        );
        foreach ($birthdays as &$b) {
            $b['age'] = (int)date('Y', strtotime($today . ' +' . (int)$b['days_until'] . ' days')) - (int)substr((string)$b['birth_date'], 0, 4);
        }
        unset($b);

        /* Kursauslastung aktiver Kurse */
        $courseFill = [];
        if ($features['dogschool_courses'] ?? false) {
            $courseFill = $this->db->safeFetchAll(
                "SELECT c.id, c.name, c.max_participants, c.weekday, c.start_time,
                        (SELECT COUNT(*) FROM `{$p('dogschool_enrollments')}` e
                          WHERE e.course_id = c.id AND e.status = 'active') AS enrolled
                   FROM `{$p('dogschool_courses')}` c
                  WHERE c.status IN ('active','full')
                  ORDER BY enrolled DESC, c.name ASC LIMIT 6"
            );
            foreach ($courseFill as &$c) {
                $max = max(1, (int)$c['max_participants']);
                $c['pct'] = min(100, (int)round(((int)$c['enrolled']) * 100 / $max));
            }
            unset($c);
        }

        /* Mehrfachkarten, die bald aufgebraucht sind oder ablaufen */
        $packageAlerts = [];
        if ($features['dogschool_packages'] ?? false) {
            $packageAlerts = $this->db->safeFetchAll(
                "SELECT b.id, b.units_total, b.units_used, b.expires_at,
                        (b.units_total - b.units_used) AS units_left,
                        pk.name AS package_name, pt.name AS dog_name,
                        CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name
                   FROM `{$p('dogschool_package_balances')}` b
                   LEFT JOIN `{$p('dogschool_packages')}` pk ON pk.id = b.package_id
                   LEFT JOIN `{$p('patients')}` pt ON pt.id = b.patient_id
                   LEFT JOIN `{$p('owners')}` o ON o.id = b.owner_id
                  WHERE b.status = 'active'
                    AND ((b.units_total - b.units_used) <= 1
                         OR (b.expires_at IS NOT NULL AND b.expires_at <= CURDATE() + INTERVAL 14 DAY))
                  ORDER BY (b.units_total - b.units_used) ASC, b.expires_at ASC LIMIT 6"
            );
        }

        /* Umsatz Vormonat für Trend */
        $lastMonthRevenue = (float)$this->db->safeFetchColumn(
            "SELECT COALESCE(SUM(total_gross),0) FROM `{$p('invoices')}`
              WHERE status = 'paid' AND cancelled_at IS NULL
                AND DATE(COALESCE(paid_at, issue_date)) >= ? AND DATE(COALESCE(paid_at, issue_date)) < ?",
            [date('Y-m-01', strtotime('first day of last month')), date('Y-m-01')]
        );

        $hour = (int)date('G');
        $greeting = $hour < 11 ? 'Guten Morgen' : ($hour < 18 ? 'Hallo' : 'Guten Abend');
        $months = ['Januar','Februar','März','April','Mai','Juni','Juli','August','September','Oktober','November','Dezember'];
        $days   = ['Sonntag','Montag','Dienstag','Mittwoch','Donnerstag','Freitag','Samstag'];

        return [
            'greeting'        => $greeting,
            'date_long'       => $days[(int)date('w')] . ', ' . date('j') . '. ' . $months[(int)date('n') - 1] . ' ' . date('Y'),
            'week'            => array_values($week),
            'week_max'        => $maxDay,
            'dogs_total'      => $dogsTotal,
            'dogs_new_month'  => $dogsNewMonth,
            'birthdays'       => $birthdays,
            'course_fill'     => $courseFill,
            'package_alerts'  => $packageAlerts,
            'last_month_revenue' => $lastMonthRevenue,
        ];
    }
}
