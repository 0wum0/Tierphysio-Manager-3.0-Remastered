<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Config;
use Saas\Core\Controller;
use Saas\Core\Database;
use Saas\Core\View;
use Saas\Core\Session;
use Saas\Repositories\TenantRepository;
use Saas\Repositories\SubscriptionRepository;
use Saas\Repositories\PlanRepository;
use Saas\Repositories\LicenseRepository;
use Saas\Services\TenantProvisioningService;
use Saas\Services\LicenseService;
use Saas\Services\TenantHealthService;
use Saas\Services\TenantActivityService;
use Saas\Services\FeatureFlagService;
use Saas\Services\SubscriptionService;
use Saas\Services\MigrationService;
use Saas\Services\TenantFeatureCacheInvalidator;
use Saas\Services\PushAdminNotificationService;
use Saas\Services\SaasInvoiceBillingService;
use Saas\Repositories\ActivityLogRepository;

class TenantController extends Controller
{
    private ActivityLogRepository $auditLog;

    public function __construct(
        View                          $view,
        Session                       $session,
        private Config                $config,
        private Database              $db,
        private TenantRepository       $tenantRepo,
        private SubscriptionRepository $subRepo,
        private PlanRepository         $planRepo,
        private LicenseRepository      $licenseRepo,
        private TenantProvisioningService $provisioningService,
        private LicenseService         $licenseService,
        private SubscriptionService    $subscriptionService,
        private TenantFeatureCacheInvalidator $cacheInvalidator,
        private PushAdminNotificationService $pushAdmin,
        private SaasInvoiceBillingService $billingService,
    ) {
        parent::__construct($view, $session);
        $this->auditLog = new ActivityLogRepository($this->db);
    }

    /** Zentrale Praxisart + Änderungsprotokoll für die Detailseite (Masterplan Phase 2). */
    private function practiceInfo(int $tenantId): array
    {
        try {
            $svc = new \Saas\Services\PracticeTypeService($this->db);
            $cur = $svc->get($tenantId);
            return [
                'type'     => $cur,
                'label'    => \Saas\Services\PracticeTypeService::label($cur),
                'types'    => \Saas\Services\PracticeTypeService::TYPES,
                'released' => $svc->releasedTypes(),
                'history'  => $svc->history($tenantId),
            ];
        } catch (\Throwable $e) {
            error_log('[TenantController] practiceInfo: ' . $e->getMessage());
            return ['type' => null, 'label' => 'unbekannt', 'types' => [], 'released' => [], 'history' => [], 'error' => true];
        }
    }

    /** GET /admin/tenants/{id}/practice-type/impact?type= — Auswirkungen anzeigen (JSON) */
    public function practiceTypeImpact(array $params = []): void
    {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $type = (string)($_GET['type'] ?? '');
        header('Content-Type: application/json; charset=utf-8');
        try {
            $svc = new \Saas\Services\PracticeTypeService($this->db);
            echo json_encode(['ok' => true, 'current' => $svc->get($id), 'impact' => $svc->impact($id, $type)]);
        } catch (\Throwable $e) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Auswirkungen konnten nicht ermittelt werden.']);
        }
    }

    /** POST /admin/tenants/{id}/practice-type — Praxisart ändern (nur SaaS-Admin, mit Grund + Protokoll) */
    public function changePracticeType(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $id = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        if (!$tenant) {
            $this->notFound();
            return;
        }
        if (($_POST['confirm'] ?? '') !== '1') {
            $this->session->flash('error', 'Bitte die Auswirkungen bestätigen.');
            $this->redirect('/admin/tenants/' . $id . '#tech');
            return;
        }
        try {
            $svc = new \Saas\Services\PracticeTypeService($this->db);
            $r = $svc->change($id, (string)($_POST['practice_type'] ?? ''), $this->adminActor(), (string)($_POST['reason'] ?? ''));
            if ($r['changed']) {
                try { $this->cacheInvalidator->invalidateForTenant($id); } catch (\Throwable) {}
                $this->auditLog->log('tenant.practice_type', $this->adminActor(), 'tenant', $id,
                    ($tenant['practice_name'] ?? '') . ': ' . $r['old'] . ' → ' . $r['new']);
                $this->session->flash('success', 'Praxisart geändert: ' . \Saas\Services\PracticeTypeService::label($r['old'])
                    . ' → ' . \Saas\Services\PracticeTypeService::label($r['new']) . '. Es wurden keine Daten gelöscht.');
            } else {
                $this->session->flash('info', 'Die Praxisart war bereits so eingestellt.');
            }
        } catch (\InvalidArgumentException $e) {
            $this->session->flash('error', $e->getMessage());
        } catch (\Throwable $e) {
            error_log('[TenantController] changePracticeType: ' . $e->getMessage());
            $this->session->flash('error', 'Die Praxisart konnte nicht geändert werden.');
        }
        $this->redirect('/admin/tenants/' . $id);
    }

    private function adminActor(): string
    {
        return (string)($this->session->get('saas_user') ?? 'admin');
    }

    public function index(array $params = []): void
    {
        $this->requireAuth();

        $search  = trim((string)$this->get('q', ''));
        $status  = trim((string)$this->get('status', ''));
        $sort    = (string)$this->get('sort', 'new');
        $flag    = (string)$this->get('flag', '');
        if (!in_array($sort, ['new', 'oldest', 'name', 'trial', 'login', 'idle'], true)) { $sort = 'new'; }
        if (!in_array($flag, ['', 'trial_soon', 'trial_over', 'idle', 'never', 'founder', 'no_db'], true)) { $flag = ''; }
        $page    = max(1, (int)$this->get('page', 1));
        $perPage = 25;

        /* CSV-Export der aktuellen Auswahl (gleiche Filter, ohne Paginierung) */
        if ($this->get('export') === 'csv') {
            $this->exportCsv($this->tenantRepo->listFiltered($search, $status, 5000, 0, $sort, $flag));
            return;
        }

        $total = $this->tenantRepo->countFiltered($search, $status, $flag);
        $pages = max(1, (int)ceil($total / $perPage));
        $page  = min($page, $pages);
        $tenants = $this->tenantRepo->listFiltered($search, $status, $perPage, ($page - 1) * $perPage, $sort, $flag);

        $this->render('admin/tenants/index.twig', [
            'tenants'      => $tenants,
            'total'        => $total,
            'page'         => $page,
            'per_page'     => $perPage,
            'pages'        => $pages,
            'search'       => $search,
            'status'       => $status,
            'sort'         => $sort,
            'flag'         => $flag,
            'counts'       => $this->tenantRepo->getStats(),
            'flag_counts'  => $this->tenantRepo->flagCounts(),
            'kpi'          => $this->tenantKpis(),
            'tickets'      => $this->openTicketsByTenant(array_map(static fn($t) => (int)$t['id'], $tenants)),
            'has_login'    => $this->tenantRepo->hasColumn('last_login_at'),
            'page_title'   => 'Praxen verwalten',
        ]);
    }

    /** Kennzahlen für den Kopf der Praxis-Übersicht. Jede Zahl fällt bei Fehlern auf 0 zurück. */
    private function tenantKpis(): array
    {
        $safe = function (callable $fn, $fallback = 0) {
            try { return $fn(); } catch (\Throwable) { return $fallback; }
        };
        $rev = new \Saas\Repositories\RevenueRepository($this->db);
        return [
            'mrr'        => (float)$safe(fn() => $rev->mrr(), 0.0),
            'trial_soon' => (int)$safe(fn() => $this->tenantRepo->countTrialExpiringSoon(7)),
            'new_month'  => (int)$safe(fn() => $this->tenantRepo->countNewThisMonth()),
            'churn'      => (int)$safe(fn() => $this->tenantRepo->countChurnThisMonth()),
            'open_tickets' => (int)$safe(fn() => $this->db->fetchColumn(
                "SELECT COUNT(*) FROM feedback WHERE status IN ('open','in_progress') AND type <> 'broadcast'"
            )),
        ];
    }

    /** Offene Support-Anfragen je Praxis-ID. */
    private function openTicketsByTenant(array $ids): array
    {
        $ids = array_values(array_filter($ids));
        if (!$ids) { return []; }
        try {
            $rows = $this->db->fetchAll(
                "SELECT tenant_id, COUNT(*) AS n FROM feedback
                 WHERE status IN ('open','in_progress') AND type <> 'broadcast'
                   AND tenant_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                 GROUP BY tenant_id",
                $ids
            );
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) { $out[(int)$r['tenant_id']] = (int)$r['n']; }
        return $out;
    }

    private function exportCsv(array $rows): void
    {
        $this->auditLog->log('tenant.export_csv', $this->adminActor(), 'tenants', null, count($rows) . ' Zeilen');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="praxen-' . date('Y-m-d') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['ID', 'Praxis', 'Inhaber', 'E-Mail', 'Telefon', 'PLZ', 'Ort', 'Land', 'Plan', 'Status',
            'Abo-Status', 'Sonderpreis', 'Testphase bis', 'Nächste Abrechnung', 'Letzter Login', 'Founder', 'Erstellt'], ';');
        foreach ($rows as $t) {
            fputcsv($out, [
                $t['id'] ?? '', $t['practice_name'] ?? '', $t['owner_name'] ?? '', $t['email'] ?? '', $t['phone'] ?? '',
                $t['zip'] ?? '', $t['city'] ?? '', $t['country'] ?? '', $t['plan_name'] ?? '', $t['status'] ?? '',
                $t['sub_status'] ?? '', $t['grandfathered_price'] ?? '', $t['trial_ends_at'] ?? '', $t['next_billing'] ?? '',
                $t['last_login_at'] ?? '', !empty($t['is_founder']) ? 'ja' : '', $t['created_at'] ?? '',
            ], ';');
        }
        fclose($out);
        exit;
    }

    public function show(array $params = []): void
    {
        $this->requireAuth();

        $tenant = $this->tenantRepo->find((int)($params['id'] ?? 0));
        if (!$tenant) {
            $this->notFound();
        }

        $subscription = $this->subRepo->findByTenant((int)$tenant['id']);
        $allSubs      = $this->subRepo->allByTenant((int)$tenant['id']);
        $licenses     = $this->licenseRepo->getActiveForTenant((int)$tenant['id']);
        $plans        = $this->planRepo->allActive();
        $subEvents    = $this->subscriptionService->getEventsForTenant((int)$tenant['id'], 20);

        // Feature flags (loaded inline so the page shows them immediately)
        $flags = [];
        $prefix = (string)($tenant['db_name'] ?? '');
        if ($prefix !== '') {
            $planFeatures = $this->parsePlanFeatures((string)($tenant['plan_features'] ?? ''));
            $flags = (new FeatureFlagService($this->db, $prefix, $planFeatures))->getAll();
        }

        $this->render('admin/tenants/show.twig', [
            'tenant'       => $tenant,
            'subscription' => $subscription,
            'all_subs'     => $allSubs,
            'licenses'     => $licenses,
            'plans'        => $plans,
            'flags'        => $flags,
            'sub_events'   => $subEvents,
            'support'      => $this->tenantSupport((int)$tenant['id']),
            'practice'     => $this->practiceInfo((int)$tenant['id']),
            'usage'        => $prefix !== '' ? $this->tenantUsage($prefix) : [],
            'page_title'   => $tenant['practice_name'],
        ]);
    }

    /** Letzte Support-Anfragen dieser Praxis (für die Detailansicht). */
    private function tenantSupport(int $tenantId): array
    {
        try {
            $rows = $this->db->fetchAll(
                "SELECT id, subject, type, status, priority, user_name, created_at, unread_replies, is_read
                 FROM feedback WHERE tenant_id = ? AND type <> 'broadcast'
                 ORDER BY created_at DESC LIMIT 8",
                [$tenantId]
            );
            $open = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM feedback WHERE tenant_id = ? AND status IN ('open','in_progress') AND type <> 'broadcast'",
                [$tenantId]
            );
            $all = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM feedback WHERE tenant_id = ? AND type <> 'broadcast'",
                [$tenantId]
            );
            return ['rows' => $rows, 'open' => $open, 'total' => $all];
        } catch (\Throwable) {
            return ['rows' => [], 'open' => 0, 'total' => 0];
        }
    }

    /**
     * Nutzungszahlen aus den Praxis-Tabellen (nur Anzahl, keine Inhalte).
     * Tabellen, die es im Präfix nicht gibt, werden übersprungen.
     */
    private function tenantUsage(string $prefix): array
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $prefix)) { return []; }
        $map = [
            'patients'      => ['Patienten', 'bi-heart'],
            'owners'        => ['Besitzer', 'bi-people'],
            'appointments'  => ['Termine', 'bi-calendar-event'],
            'invoices'      => ['Rechnungen', 'bi-receipt'],
            'users'         => ['Benutzer', 'bi-person-badge'],
        ];
        $out = [];
        foreach ($map as $table => [$label, $icon]) {
            $full = $prefix . $table;
            if (!$this->db->tableExists($full)) { continue; }
            try {
                $out[] = [
                    'key'   => $table,
                    'label' => $label,
                    'icon'  => $icon,
                    'count' => (int)$this->db->fetchColumn("SELECT COUNT(*) FROM `{$full}`"),
                ];
            } catch (\Throwable) {
                /* Tabelle nicht lesbar — überspringen */
            }
        }
        return $out;
    }

    public function createForm(array $params = []): void
    {
        $this->requireAuth();

        $plans = $this->planRepo->allActive();
        $this->render('admin/tenants/create.twig', [
            'plans'      => $plans,
            'page_title' => 'Neue Praxis erstellen',
        ]);
    }

    public function create(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $data = [
            'practice_name'       => trim($this->post('practice_name', '')),
            'owner_name'          => trim($this->post('owner_name', '')),
            'email'               => strtolower(trim($this->post('email', ''))),
            'phone'               => trim($this->post('phone', '')),
            'address'             => trim($this->post('address', '')),
            'city'                => trim($this->post('city', '')),
            'zip'                 => trim($this->post('zip', '')),
            'country'             => $this->post('country', 'DE'),
            'plan_slug'           => $this->post('plan_slug', 'basic'),
            'billing_cycle'       => $this->post('billing_cycle', 'monthly'),
            'admin_password'      => $this->post('admin_password', ''),
            'payment_method'      => $this->post('payment_method', 'manual'),
        ];

        $errors = $this->validateTenantData($data);
        if ($errors) {
            $this->session->flash('error', implode('<br>', $errors));
            $this->redirect('/admin/tenants/create');
        }

        // Auto-generate password if not provided
        if (empty($data['admin_password'])) {
            $data['admin_password'] = $this->generatePassword();
        }

        try {
            $result = $this->provisioningService->provision($data);

            // Push-Notification: SaaS-Admins über neue Praxis informieren
            try {
                $this->pushAdmin->notifyAdmins(
                    'saas_new_practice',
                    "Neue Praxis registriert: {$data['practice_name']} ({$data['email']})",
                    ['screen' => 'tenant_detail', 'tenant_id' => $result['tenant_id']],
                    'normal'
                );
            } catch (\Throwable) {}

            $this->session->flash('success',
                "Praxis '{$data['practice_name']}' erfolgreich erstellt! " .
                "Admin-Passwort: {$result['admin_password']} (wurde per E-Mail gesendet)"
            );
            $this->redirect('/admin/tenants/' . $result['tenant_id']);
        } catch (\Throwable $e) {
            $this->session->flash('error', 'Fehler beim Erstellen: ' . $e->getMessage());
            $this->redirect('/admin/tenants/create');
        }
    }

    public function editForm(array $params = []): void
    {
        $this->requireAuth();

        $tenant = $this->tenantRepo->find((int)($params['id'] ?? 0));
        if (!$tenant) {
            $this->notFound();
        }

        $plans = $this->planRepo->allActive();
        $this->render('admin/tenants/edit.twig', [
            'tenant'     => $tenant,
            'plans'      => $plans,
            'page_title' => 'Praxis bearbeiten: ' . $tenant['practice_name'],
        ]);
    }

    public function edit(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        if (!$tenant) {
            $this->notFound();
        }

        $planSlug = $this->post('plan_slug', '');
        $plan     = $this->planRepo->findBySlug($planSlug);

        $newPlanId = $plan ? (int)$plan['id'] : (int)$tenant['plan_id'];
        $planChanged = $newPlanId !== (int)$tenant['plan_id'];

        /* Tarif und Praxisart müssen zusammenpassen (Tierarzt-/Partner-Tarife nur für diese Praxisart,
         * reguläre Tarife nur für Therapie/Hundeschule). Die Praxisart selbst ändert man im Reiter Technik. */
        if ($planChanged && $plan) {
            try {
                $tenantType = (new \Saas\Services\PracticeTypeService($this->db))->get($id);
                $planType   = (string)($plan['practice_type'] ?? '');
                $ok = $planType === ''
                    ? in_array($tenantType, \Saas\Services\PracticeTypeService::RELEASED, true)
                    : $planType === $tenantType;
                if (!$ok) {
                    $this->session->flash('error', sprintf(
                        'Der Tarif „%s“ passt nicht zur Praxisart „%s“. Bitte zuerst die Praxisart (Reiter Technik) ändern oder einen passenden Tarif wählen. Es wurde nichts gespeichert.',
                        $plan['name'], \Saas\Services\PracticeTypeService::label($tenantType)
                    ));
                    $this->redirect('/admin/tenants/' . $id . '/edit');
                    return;
                }
            } catch (\Throwable $e) {
                error_log('[TenantController] plan/practice check: ' . $e->getMessage());
            }
        }

        $this->tenantRepo->update($id, [
            'practice_name' => trim($this->post('practice_name', $tenant['practice_name'])),
            'owner_name'    => trim($this->post('owner_name', $tenant['owner_name'])),
            'phone'         => trim($this->post('phone', '')),
            'address'       => trim($this->post('address', '')),
            'city'          => trim($this->post('city', '')),
            'zip'           => trim($this->post('zip', '')),
            'country'       => $this->post('country', 'DE'),
            'plan_id'       => $newPlanId,
            'notes'         => trim($this->post('notes', '')),
        ]);

        /* KRITISCH: Wenn der Plan geändert wurde, MUSS die aktive
         * Subscription-Zeile ebenfalls auf den neuen Plan gezogen werden
         * (der FeatureGate liest via subRepo->findByTenant nur die aktuelle
         * Subscription — bliebe die bei einem alten plan_id stecken, wäre das
         * Downgrade unwirksam). Der zentrale assignPlan() erledigt Update +
         * Event-Log + Cache-Invalidation in einem Schritt. */
        if ($planChanged && $plan) {
            try {
                /* Admin darf Limits überschreiten (bypassCapacityCheck = true).
                 * Warnung in der UI falls Plan schon am Limit ist. */
                $this->subscriptionService->assignPlan(
                    tenantId:             $id,
                    planId:               (int)$plan['id'],
                    bypassCapacityCheck:  true,
                );
                if ($this->planRepo->isAtCapacity((int)$plan['id'])) {
                    $this->session->flash('warning', "Plan \"{$plan['name']}\" hat das Kunden-Limit erreicht. Dieser Tenant wurde trotzdem zugewiesen (Admin-Override).");
                }
            } catch (\Throwable $e) {
                error_log('[TenantController::update] assignPlan failed: ' . $e->getMessage());
                /* Fallback: wenigstens den Cache platt machen, damit der
                 * Sync beim nächsten Praxis-Request den neuen plan_id sieht. */
                $this->cacheInvalidator->invalidateForTenant($id);
            }
        }

        $this->session->flash('success', 'Praxis-Daten aktualisiert.');
        $this->redirect('/admin/tenants/' . $id);
    }

    public function suspend(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        $this->provisioningService->suspend($id);
        $this->auditLog->log('tenant.suspend', $this->adminActor(), 'tenant', $id, ($tenant['practice_name'] ?? ''));
        $this->session->flash('success', 'Praxis gesperrt.');
        $this->redirect('/admin/tenants/' . $id);
    }

    public function activate(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        $this->tenantRepo->setStatus($id, 'active');
        $this->auditLog->log('tenant.activate', $this->adminActor(), 'tenant', $id, ($tenant['practice_name'] ?? ''));
        $this->session->flash('success', 'Praxis aktiviert.');
        $this->redirect('/admin/tenants/' . $id);
    }

    public function reactivate(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        $this->provisioningService->reactivate($id);
        $this->auditLog->log('tenant.reactivate', $this->adminActor(), 'tenant', $id, ($tenant['practice_name'] ?? ''));
        $this->session->flash('success', 'Praxis reaktiviert.');
        $this->redirect('/admin/tenants/' . $id);
    }

    public function setTrial(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id    = (int)($params['id'] ?? 0);
        $days  = (int)$this->post('trial_days', 14);
        $type  = $this->post('trial_type', 'days');
        $actor = $this->session->get('saas_user') ?? 'admin';

        if ($type === 'lifetime') {
            $this->tenantRepo->update($id, [
                'trial_ends_at' => '2099-12-31 23:59:59',
                'status'        => 'active',
            ]);
            $sub = $this->subRepo->findByTenant($id);
            if ($sub) {
                $this->subRepo->update((int)$sub['id'], [
                    'billing_cycle' => 'lifetime',
                    'ends_at'       => '2099-12-31 23:59:59',
                    'next_billing'  => null,
                    'trial_ends_at' => '2099-12-31 23:59:59',
                    'status'        => 'active',
                ]);
            }
            $this->subscriptionService->logEvent($id, 'lifetime_granted', [
                'type' => 'lifetime', 'ends_at' => '2099-12-31 23:59:59',
            ], $actor);

            /* 0€-Rechnung für das Finanzamt — wird aus allen Umsatzberechnungen
             * ausgeschlossen (total_gross = 0, invoice_type_label = 'Lifetime-Lizenz'). */
            try {
                $tenant   = $this->tenantRepo->find($id);
                $planName = $tenant['plan_name'] ?? 'TheraPano';
                $this->billingService->createLifetimeInvoice($tenant, $planName);
            } catch (\Throwable $e) {
                error_log('[TenantController] Lifetime-Rechnung konnte nicht erstellt werden: ' . $e->getMessage());
            }

            $this->session->flash('success', 'Lifetime-Lizenz vergeben.');
        } else {
            $days   = max(1, min(3650, $days));
            $endsAt = date('Y-m-d H:i:s', strtotime("+{$days} days"));
            $this->tenantRepo->update($id, [
                'trial_ends_at' => $endsAt,
                'status'        => 'trial',
            ]);
            $sub = $this->subRepo->findByTenant($id);
            if ($sub) {
                $this->subRepo->update((int)$sub['id'], [
                    'ends_at'       => $endsAt,
                    'next_billing'  => $endsAt,
                    'trial_ends_at' => $endsAt,
                    'status'        => 'trial',
                ]);
            }
            $this->subscriptionService->logEvent($id, 'trial_started', [
                'type' => 'days', 'trial_days' => $days, 'ends_at' => $endsAt,
            ], $actor);
            $this->session->flash('success', "Kostenlose Nutzung für {$days} Tage vergeben (bis " . date('d.m.Y', strtotime("+{$days} days")) . ").");
        }

        $this->redirect('/admin/tenants/' . $id);
    }

    public function setGrandfatheredPrice(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        if (!$tenant) {
            $this->notFound();
        }

        $price  = (float)str_replace(',', '.', trim($this->post('grandfathered_price', '0')));
        $reason = trim($this->post('grandfathered_reason', 'early-adopter'));
        $note   = trim($this->post('pricing_note', ''));
        $actor  = $this->session->get('saas_user') ?? 'admin';

        if ($price <= 0) {
            try {
                $this->subscriptionService->removeGrandfatheredPrice($id, $actor);
                $this->auditLog->log('subscription.grandfathered_remove', $actor, 'tenant', $id, ($tenant['practice_name'] ?? ''));
                $this->session->flash('success', 'Sonderpreis entfernt. Standardpreis wird wieder angewendet.');
            } catch (\Throwable $e) {
                $this->session->flash('error', 'Fehler: ' . $e->getMessage());
            }
        } else {
            try {
                $this->subscriptionService->setGrandfatheredPrice(
                    $id, $price, $reason, $note ?: null, $actor
                );
                $this->auditLog->log(
                    'subscription.grandfathered_set',
                    $actor, 'tenant', $id,
                    sprintf('%s — %.2f€/Monat (%s)', $tenant['practice_name'] ?? '', $price, $reason)
                );
                $this->session->flash('success', sprintf(
                    "Sonderpreis von %.2f \u{20AC} f\u{FC}r '%s' gesetzt (%s).",
                    $price, $tenant['practice_name'], $reason
                ));
            } catch (\Throwable $e) {
                $this->session->flash('error', 'Fehler: ' . $e->getMessage());
            }
        }

        $this->redirect('/admin/tenants/' . $id);
    }

    public function setFounder(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        if (!$tenant) { $this->notFound(); }

        $enable = $this->post('enable', '0') === '1';
        $actor  = $this->adminActor();

        /* Max-Founder-Limit prüfen */
        if ($enable) {
            $maxFounders = 20;
            try {
                $maxSetting = $this->db->fetchColumn("SELECT value FROM saas_settings WHERE `key` = 'max_founders'");
                if ($maxSetting !== false) { $maxFounders = (int)$maxSetting; }
            } catch (\Throwable) {}

            $currentFounders = $this->tenantRepo->countFounders();
            if ($maxFounders > 0 && $currentFounders >= $maxFounders && !($tenant['is_founder'] ?? false)) {
                $this->session->flash('error', "Maximale Anzahl Founders ({$maxFounders}) bereits erreicht.");
                $this->redirect('/admin/tenants/' . $id);
                return;
            }
        }

        /* Founder-Status setzen */
        $this->tenantRepo->setFounder($id, $enable);

        /* Grandfathered-Preis setzen / entfernen */
        $foundersPrice = 39.0;
        try {
            $priceSetting = $this->db->fetchColumn("SELECT value FROM saas_settings WHERE `key` = 'founders_price'");
            if ($priceSetting !== false) { $foundersPrice = (float)str_replace(',', '.', (string)$priceSetting); }
        } catch (\Throwable) {}

        try {
            if ($enable) {
                $this->subscriptionService->setGrandfatheredPrice(
                    $id, $foundersPrice, 'founders-discount',
                    'Early-Tester Sonderpreis', $actor
                );
            } else {
                $this->subscriptionService->removeGrandfatheredPrice($id, $actor);
            }
        } catch (\Throwable $e) {
            /* Non-critical — subscription may not exist yet */
        }

        $action  = $enable ? 'tenant.founder_set' : 'tenant.founder_remove';
        $detail  = $enable
            ? sprintf('%s — Founder-Preis: %.2f€/Monat', $tenant['practice_name'] ?? '', $foundersPrice)
            : ($tenant['practice_name'] ?? '');
        $this->auditLog->log($action, $actor, 'tenant', $id, $detail);

        $msg = $enable
            ? sprintf("Founder-Status gesetzt. Sonderpreis: %.2f€/Monat.", $foundersPrice)
            : 'Founder-Status entfernt.';
        $this->session->flash('success', $msg);
        $this->redirect('/admin/tenants/' . $id);
    }

    public function cancel(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        $this->provisioningService->cancel($id);
        $this->auditLog->log('subscription.cancel', $this->adminActor(), 'tenant', $id, ($tenant['practice_name'] ?? ''));
        $this->session->flash('success', 'Abo gekündigt.');
        $this->redirect('/admin/tenants/' . $id);
    }

    public function issueLicense(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id = (int)($params['id'] ?? 0);
        try {
            $token = $this->licenseService->issueToken($id);
            $this->session->flash('success', 'Neuer Lizenz-Token ausgestellt.');
        } catch (\Throwable $e) {
            $this->session->flash('error', 'Fehler: ' . $e->getMessage());
        }
        $this->redirect('/admin/tenants/' . $id);
    }

    public function delete(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $tenant = $this->tenantRepo->find($id);
        if (!$tenant) {
            $this->notFound();
        }

        /* ── Storage-Schutz ──────────────────────────────────────────────────
         * Der Daten-Ordner des Mandanten wird NIEMALS vom PHP-Code gelöscht.
         * Stattdessen wird eine Marker-Datei erstellt, die anzeigt, dass der
         * Mandant gelöscht wurde. So können Hosting-Cleanup-Tools erkennen,
         * dass dieser Ordner intentional archiviert wird und nicht gelöscht
         * werden darf.  Die App erstellt den Basis-Ordner bei Bedarf automatisch
         * neu (Database::storagePath).                                       */
        $prefix = rtrim((string)($tenant['db_name'] ?? ''), '_');
        if ($prefix !== '') {
            $practicePath = rtrim($this->config->get('practice.path', ''), '/');
            $storageRoot  = $practicePath !== ''
                ? $practicePath . '/storage/tenants'
                : dirname($this->config->getRootPath()) . '/storage/tenants';
            $tenantDir = $storageRoot . '/' . $prefix;
            if (is_dir($tenantDir)) {
                @file_put_contents(
                    $tenantDir . '/_MANDANT_GELOESCHT_' . date('Y-m-d') . '.txt',
                    "Praxis: {$tenant['practice_name']}\n" .
                    "Mandant-ID: {$id}\n" .
                    "Geloescht am: " . date('Y-m-d H:i:s') . "\n" .
                    "Dieser Ordner ist ein Archiv. Bitte NICHT ohne Absprache loeschen.\n"
                );
            }
        }

        $this->licenseService->revokeAllTokens($id);
        $this->tenantRepo->delete($id);

        $this->session->flash('success', "Praxis '{$tenant['practice_name']}' wurde gelöscht. Storage-Daten wurden archiviert und nicht gelöscht.");
        $this->redirect('/admin/tenants');
    }

    public function fixStorage(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();

        $tenants  = $this->tenantRepo->all();
        $created  = [];
        $skipped  = [];

        $practicePath = rtrim($this->config->get('practice.path', ''), '/');
        $storageRoot  = $practicePath !== ''
            ? $practicePath . '/storage/tenants'
            : dirname($this->config->getRootPath()) . '/storage/tenants';

        if (!is_dir($storageRoot)) {
            @mkdir($storageRoot, 0755, true);
        }

        foreach ($tenants as $tenant) {
            $prefix = rtrim((string)($tenant['db_name'] ?? ''), '_');
            if ($prefix === '') {
                continue;
            }
            $tenantDir = $storageRoot . '/' . $prefix;
            if (is_dir($tenantDir)) {
                $skipped[] = $tenant['practice_name'];
                continue;
            }
            @mkdir($tenantDir, 0755, true);
            foreach (['patients', 'uploads', 'vet-reports', 'intake'] as $sub) {
                @mkdir($tenantDir . '/' . $sub, 0755, true);
            }
            $created[] = $tenant['practice_name'] . ' (' . $prefix . ')';
        }

        $msg = count($created) > 0
            ? 'Storage-Ordner erstellt für: ' . implode(', ', $created) . '. '
            : 'Keine neuen Ordner benötigt. ';
        $msg .= count($skipped) > 0 ? 'Bereits vorhanden: ' . implode(', ', $skipped) . '.' : '';

        $this->session->flash('success', $msg);
        $this->redirect('/admin/tenants');
    }

    /* ── Migrations nachholen ──────────────────────────────────── */

    public function runMigrations(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $this->db->getPdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

        $tenant = $this->tenantRepo->find((int)($params['id'] ?? 0));
        if (!$tenant) {
            $this->json(['error' => 'Nicht gefunden'], 404);
            return;
        }

        $prefix = (string)($tenant['db_name'] ?? '');
        if ($prefix === '') {
            $this->session->flash('error', 'Kein Datenbank-Präfix für diesen Tenant konfiguriert.');
            $this->redirect('/admin/tenants/' . ($params['id'] ?? 0));
            return;
        }

        try {
            $migService = new MigrationService($this->config, $this->db);
            $result     = $migService->migrateTenant($prefix);

            if ($result['ran_count'] === 0) {
                $this->session->flash('success', 'Alle Migrationen bereits auf dem aktuellen Stand (Version ' . $result['to'] . ').');
            } else {
                $this->session->flash('success', sprintf(
                    '%d Migration(en) nachgezogen (v%d → v%d).',
                    $result['ran_count'],
                    $result['from'],
                    $result['to']
                ));
            }
        } catch (\Throwable $e) {
            $this->session->flash('error', 'Migrations-Fehler: ' . $e->getMessage());
        }

        $this->redirect('/admin/tenants/' . ($params['id'] ?? 0));
    }

    /* ── Health Check ──────────────────────────────────────────── */

    public function healthApi(array $params = []): void
    {
        $this->requireAuth();

        $tenant = $this->tenantRepo->find((int)($params['id'] ?? 0));
        if (!$tenant) {
            $this->json(['error' => 'Nicht gefunden'], 404);
            return;
        }

        $prefix = (string)($tenant['db_name'] ?? '');
        if ($prefix === '') {
            $this->json([
                'status' => 'warning',
                'issues' => ['Kein Datenbank-Präfix konfiguriert'],
                'checks' => [],
                'tid'    => (string)($tenant['tid'] ?? ''),
            ]);
            return;
        }

        $result = (new TenantHealthService($this->db))
            ->check($prefix, (string)($tenant['tid'] ?? ''));
        $this->json($result);
    }

    /* ── Tenant Activity Log ───────────────────────────────────── */

    public function activityLog(array $params = []): void
    {
        $this->requireAuth();

        $tenant = $this->tenantRepo->find((int)($params['id'] ?? 0));
        if (!$tenant) {
            $this->notFound();
        }

        $prefix = (string)($tenant['db_name'] ?? '');
        $logs   = [];
        if ($prefix !== '') {
            $logs = (new TenantActivityService($this->db, $prefix))->getRecent(100);
        }

        $this->render('admin/tenants/activity_log.twig', [
            'tenant'     => $tenant,
            'logs'       => $logs,
            'page_title' => 'Aktivitätslog – ' . $tenant['practice_name'],
        ]);
    }

    /* ── Feature Flags ─────────────────────────────────────────── */

    public function setFeature(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $tenantId = (int)($params['id'] ?? 0);
        $tenant   = $this->tenantRepo->find($tenantId);
        if (!$tenant) {
            $this->json(['error' => 'Nicht gefunden'], 404);
            return;
        }

        $feature = trim((string)$this->post('feature', ''));
        $mode    = (string)$this->post('mode', '');
        if ($mode === '') {
            /* Legacy-Form: "enabled" = "0"/"1". "1" → on, "0" → off, nicht gesetzt → reset */
            $raw  = $this->post('enabled', null);
            $mode = $raw === null ? 'reset' : ($raw === '1' ? 'on' : 'off');
        }

        if ($feature === '' || !in_array($mode, ['on', 'off', 'reset'], true)) {
            if ($this->isAjax()) {
                $this->json(['error' => 'Ungültige Parameter'], 400);
                return;
            }
            $this->session->flash('error', 'Ungültige Feature-Parameter.');
            $this->redirect('/admin/tenants/' . $tenantId);
            return;
        }

        /* WICHTIG: Feature-Toggle schreibt in `tenants.features_override` —
         * NICHT in {prefix}settings. Die Praxis-App (FeatureGateService::syncFromSaas)
         * liest ausschließlich `tenants.features_override` + `plans.features`
         * + `saas_feature_flags.global_enabled`. Ein Write ins Tenant-settings
         * wäre wirkungslos. */
        try {
            $row = $this->db->fetch("SELECT features_override FROM tenants WHERE id = ?", [$tenantId]);
            $map = [];
            if ($row && !empty($row['features_override'])) {
                $decoded = json_decode((string)$row['features_override'], true);
                if (is_array($decoded)) {
                    $map = $decoded;
                }
            }

            match ($mode) {
                'on'    => $map[$feature] = true,
                'off'   => $map[$feature] = false,
                'reset' => $map = array_diff_key($map, [$feature => null]),
            };

            $this->db->execute(
                "UPDATE tenants SET features_override = ? WHERE id = ?",
                [empty($map) ? null : json_encode($map), $tenantId]
            );

            /* Per-Tenant-Override geändert — Feature-Cache muss sofort raus,
             * sonst greift die neue Regel erst nach CACHE_TTL. */
            $this->cacheInvalidator->invalidateForTenant($tenantId);
        } catch (\Throwable $e) {
            error_log('[TenantController::setFeature] ' . $e->getMessage());
            if ($this->isAjax()) {
                $this->json(['error' => 'Fehler beim Speichern'], 500);
                return;
            }
            $this->session->flash('error', 'Fehler beim Speichern: ' . $e->getMessage());
            $this->redirect('/admin/tenants/' . $tenantId);
            return;
        }

        if ($this->isAjax()) {
            $this->json(['ok' => true, 'feature' => $feature, 'mode' => $mode]);
            return;
        }
        $this->session->flash('success', "Feature-Override „{$feature}" . '" gesetzt: ' . $mode);
        $this->redirect('/admin/tenants/' . $tenantId);
    }

    private function validateTenantData(array $data): array
    {
        $errors = [];
        if (empty($data['practice_name'])) $errors[] = 'Praxisname ist erforderlich.';
        if (empty($data['owner_name']))    $errors[] = 'Name des Therapeuten ist erforderlich.';
        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Gültige E-Mail-Adresse erforderlich.';
        } elseif ($this->tenantRepo->findByEmail($data['email'])) {
            $errors[] = 'Diese E-Mail-Adresse ist bereits registriert.';
        }
        return $errors;
    }

    private function isAjax(): bool
    {
        return strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
            || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    /**
     * Convert plan_features JSON (["calendar_enabled","google_sync_enabled"]) to
     * the bool-map format FeatureFlagService expects.
     *
     * @return array<string, bool>
     */
    private function parsePlanFeatures(string $json): array
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $map = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $map[$item] = true;
            } elseif (is_array($item)) {
                // Support {"feature": true/false} format too
                foreach ($item as $k => $v) {
                    $map[(string)$k] = (bool)$v;
                }
            }
        }
        return $map;
    }

    private function generatePassword(): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$';
        $pass  = '';
        for ($i = 0; $i < 12; $i++) {
            $pass .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $pass;
    }
}
