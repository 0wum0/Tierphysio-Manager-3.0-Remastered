<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Services\TourService;

/** Tourenplanung für Hausbesuche. Verschieben passiert nur nach Bestätigung im Browser über den Kalender-Endpunkt. */
class TourController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly TourService $tours
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        $date = self::validDate((string)($_GET['datum'] ?? '')) ?? date('Y-m-d');
        $this->render('tours/index.twig', [
            'page_title' => 'Tourenplanung',
            'date'       => $date,
            'practice'   => $this->tours->practiceAddress(),
        ]);
    }

    /** GET /api/touren?datum=YYYY-MM-DD&start=1&ohne=1,2 */
    public function plan(array $params = []): void
    {
        $date = self::validDate((string)($_GET['datum'] ?? '')) ?? date('Y-m-d');
        $fromPractice = ($_GET['start'] ?? '1') !== '0';
        $exclude = array_values(array_filter(array_map('intval', explode(',', (string)($_GET['ohne'] ?? '')))));
        @set_time_limit(90);
        try {
            $this->json(['ok' => true] + $this->tours->planDay($date, $fromPractice, $exclude));
        } catch (\Throwable $e) {
            error_log('[TourController] ' . $e->getMessage());
            $this->json(['ok' => false, 'error' => 'Tour konnte nicht berechnet werden.'], 500);
        }
    }

    public static function validDate(string $d): ?string
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
        [$y, $m, $day] = array_map('intval', explode('-', $d));
        return checkdate($m, $day, $y) ? $d : null;
    }
}
