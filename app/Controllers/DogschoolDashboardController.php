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

        $packageCatalog = [];
        if ($features['dogschool_packages']) {
            try {
                $packageCatalog = $this->packages->listActive();
            } catch (\Throwable $e) {
                error_log('[DogschoolDashboard] package catalog failed: ' . $e->getMessage());
            }
        }

        $this->render('dogschool/dashboard/index.twig', [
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
}
