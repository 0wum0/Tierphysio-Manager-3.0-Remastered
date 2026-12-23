<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\View;
use Saas\Core\Session;
use Saas\Services\PlatformAnalyticsService;

/**
 * Plattform-Auswertungen: Nutzung (welche Bereiche/Kanäle/Zeiten) und Kunden-Umsatz.
 * Siehe claude-obsidian/06-saas/plattform-analyse.md
 */
class AnalyticsController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        private readonly PlatformAnalyticsService $analytics
    ) {
        parent::__construct($view, $session);
    }

    /** GET /admin/analytics */
    public function usage(array $params = []): void
    {
        $this->requireAuth();
        $days = (int)($_GET['tage'] ?? 30);
        $days = in_array($days, [7, 30, 90, 365], true) ? $days : 30;

        $this->render('admin/analytics/usage.twig', [
            'page_title' => 'Nutzung & Verhalten',
            'active_nav' => 'analytics',
            'u'          => $this->analytics->usage($days),
            'areas_meta' => PlatformAnalyticsService::AREAS,
            'channels'   => PlatformAnalyticsService::CHANNELS,
            'weekdays'   => ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'],
        ]);
    }

    /** GET /admin/online — wann war welche Praxis/Hundeschule online */
    public function online(array $params = []): void
    {
        $this->requireAuth();
        $id = (int)($_GET['kunde'] ?? 0);
        $this->render('admin/analytics/online.twig', [
            'page_title' => 'Wer war online',
            'active_nav' => 'online',
            'o'          => $this->analytics->online($id > 0 ? $id : null),
        ]);
    }

    /** GET /admin/analytics/umsatz */
    public function revenue(array $params = []): void
    {
        $this->requireAuth();
        $this->render('admin/analytics/revenue.twig', [
            'page_title' => 'Kunden-Umsatz',
            'active_nav' => 'analytics_revenue',
            'r'          => $this->analytics->revenue(),
            'month_names'=> ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'],
        ]);
    }
}
