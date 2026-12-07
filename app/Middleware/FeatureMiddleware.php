<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\FeatureGateService;

/**
 * Route-Level Feature-Gate.
 *
 * Wird vom Router bei Middleware-Einträgen der Form "feature:patients" instanziiert.
 * Blockiert die Route wenn das Feature nicht aktiv ist — hart, bevor der Controller
 * überhaupt erreicht wird.
 *
 * Verwendung in Routes:
 *   $router->get('/patienten', [PatientController::class, 'index'], ['auth', 'feature:patients']);
 */
class FeatureMiddleware
{
    public function __construct(
        private readonly FeatureGateService $gate,
    ) {}

    private string $featureKey = '';

    public function setFeatureKey(string $key): void
    {
        $this->featureKey = $key;
    }

    public function handle(callable $next): void
    {
        if ($this->featureKey === '') {
            /* Kein Key → durchlassen (defensiver Default) */
            $next();
            return;
        }

        /* Internal cron requests (X-Internal-Cron: true) are token-secured.
         * Never block them with a session-dependent feature check. */
        if (($_SERVER['HTTP_X_INTERNAL_CRON'] ?? '') === 'true') {
            $next();
            return;
        }

        /* Hundeschulen: Kursrechnungen (dogschool_invoicing) werden über die
         * gemeinsame Detailseite /rechnungen/{id} angezeigt, storniert, als
         * PDF geladen usw. Ohne das Praxis-Feature "invoices" im Tarif wäre
         * das sonst gesperrt (Storno nicht möglich). Nur Einzelrechnungs-
         * Routen, nur für Trainer-Tenants mit dogschool_invoicing. */
        if ($this->featureKey === 'invoices'
            && $this->isSingleInvoiceRoute()
            && !$this->gate->isEnabled('invoices')
            && $this->gate->isEnabled('dogschool_invoicing')
        ) {
            $next();
            return;
        }

        /* Delegiert an den zentralen Gate-Service — stoppt bei Bedarf mit 403/Redirect */
        $this->gate->requireFeature($this->featureKey);
        $next();
    }

    /** /rechnungen/{id} und deren Unterseiten (stornieren, pdf, storno-pdf, status …). */
    private function isSingleInvoiceRoute(): bool
    {
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return (bool)preg_match('#^/rechnungen/\d+(/[a-z\-]+)?/?$#', $path);
    }
}
