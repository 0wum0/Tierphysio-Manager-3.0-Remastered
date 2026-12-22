<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Core\PluginManager;
use App\Services\DashboardService;
use App\Services\FeatureGateService;

class DashboardController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly DashboardService $dashboardService,
        private readonly PluginManager $pluginManager,
        private readonly FeatureGateService $featureGate
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        /* Trainer-Tenants haben eine eigene, auf Kurse/Sessions zugeschnittene
         * Startseite. Die Praxis-KPIs (Termine aus `appointments`, Invoice-
         * Summen aus `invoices`) sind für eine Hundeschule inhaltlich leer und
         * irreführend. Deshalb direkt auf das Hundeschul-Dashboard umleiten. */
        if ($this->featureGate->isTrainerTenant()) {
            $this->redirect('/hundeschule');
            return;
        }
        /* Kostenloser Connect-Partner (z. B. Tierarzt ohne Abo): Startseite ist Connect. */
        if ($this->featureGate->practiceType() === 'connect_partner' && $this->featureGate->isEnabled('connect')) {
            $this->redirect('/connect');
            return;
        }

        $stats   = $this->dashboardService->getStats();
        $user    = $this->session->getUser();
        $widgets = $this->pluginManager->getDashboardWidgets(['user' => $user]);

        $user           = $this->session->getUser();
        $savedLayout    = $user ? $this->dashboardService->loadLayout((int)$user['id']) : null;

        $birthdays           = $this->dashboardService->getUpcomingBirthdays(14);
        $appointments        = $this->dashboardService->getUpcomingAppointments(8);
        $todayAppointments   = $this->dashboardService->getTodayAppointments();
        $nextAppointments    = $this->dashboardService->getNextUpcomingAppointments(3);
        $patientTrend   = $this->dashboardService->getPatientTrendData();
        try {
            $chartWeekly  = $this->dashboardService->getChartDataByStatus('weekly');
            $chartMonthly = $this->dashboardService->getChartDataByStatus('monthly');
        } catch (\Throwable) {
            $chartWeekly  = ['labels' => [], 'paid' => [], 'open' => [], 'overdue' => [], 'draft' => []];
            $chartMonthly = ['labels' => [], 'paid' => [], 'open' => [], 'overdue' => [], 'draft' => []];
        }

        $patientsBySpecies      = $this->dashboardService->getPatientsBySpecies();
        $appointmentsByType     = $this->dashboardService->getAppointmentsByType();
        $revenueByPayment       = $this->dashboardService->getRevenueByPaymentMethod();
        $appointmentsByWeekday  = $this->dashboardService->getAppointmentsByWeekday();
        $topOwners              = $this->dashboardService->getTopOwnersByRevenue();
        $revenueForecast        = $this->dashboardService->getRevenueForecast();
        $invoiceInflow          = $this->dashboardService->getInvoiceInflow();

        $this->render('dashboard/index.twig', [
            'page_title'            => $this->translator->trans('nav.dashboard'),
            'stats'                 => $stats,
            'plugin_widgets'        => $widgets,
            'saved_layout'          => $savedLayout,
            'upcoming_birthdays'    => $birthdays,
            'upcoming_appointments' => $appointments,
            'today_appointments'    => $todayAppointments,
            'next_appointments'     => $nextAppointments,
            'patient_trend'         => $patientTrend,
            'chart_weekly'          => $chartWeekly,
            'chart_monthly'         => $chartMonthly,
            'patients_by_species'   => $patientsBySpecies,
            'appointments_by_type'  => $appointmentsByType,
            'revenue_by_payment'    => $revenueByPayment,
            'appointments_weekday'  => $appointmentsByWeekday,
            'top_owners'            => $topOwners,
            'revenue_forecast'      => $revenueForecast,
            'invoice_inflow'        => $invoiceInflow,
        ]);
    }

    public function chartData(array $params = []): void
    {
        $type = $this->get('type', 'weekly');
        $data = $this->dashboardService->getChartData($type);
        $this->json($data);
    }

    public function saveLayout(array $params = []): void
    {
        $user = $this->session->getUser();
        if (!$user) { $this->json(['ok' => false], 401); return; }

        $body    = (string)file_get_contents('php://input');
        $payload = json_decode($body, true);

        if (!is_array($payload) || !array_key_exists('layout', $payload)) {
            $this->json(['ok' => false, 'error' => 'invalid payload'], 400);
            return;
        }

        if ($payload['layout'] === null) {
            $this->dashboardService->deleteLayout((int)$user['id']);
        } elseif (is_array($payload['layout'])) {
            $this->dashboardService->saveLayout((int)$user['id'], $payload['layout']);
        }
        $this->json(['ok' => true]);
    }

    public function loadLayout(array $params = []): void
    {
        $user = $this->session->getUser();
        if (!$user) { $this->json(['layout' => null], 401); return; }

        $layout = $this->dashboardService->loadLayout((int)$user['id']);
        $this->json(['layout' => $layout]);
    }
}
