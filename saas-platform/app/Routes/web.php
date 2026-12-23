<?php

declare(strict_types=1);

use Saas\Controllers\AuthController;
use Saas\Controllers\AdminApiController;
use Saas\Controllers\DashboardController;
use Saas\Controllers\TenantController;
use Saas\Controllers\PlansController;
use Saas\Controllers\LegalController;
use Saas\Controllers\LicenseApiController;
use Saas\Controllers\SaasInvoiceController;
use Saas\Controllers\SettingsController;
use Saas\Controllers\NotificationController;
use Saas\Controllers\UpdateController;
use Saas\Controllers\DataMigrationController;
use Saas\Controllers\FeedbackController;
use Saas\Controllers\PaymentSettingsController;
use Saas\Controllers\GoogleSettingsController;
use Saas\Controllers\AiSettingsController;
use Saas\Controllers\PraxisCronController;
use Saas\Controllers\RevenueController;
use Saas\Controllers\AnalyticsController;
use Saas\Controllers\RegistrationController;
use Saas\Controllers\FeaturesController;
use Saas\Controllers\TenantAuthController;
use Saas\Controllers\TenantAccountController;
use Saas\Controllers\PushIntegrationController;

// ── License API (called by Praxissoftware) ─────────────────────────────────
$router->post('/api/license/verify',  [LicenseApiController::class, 'verify']);
$router->get('/api/license/check',    [LicenseApiController::class, 'check']);
$router->post('/api/license/token',   [LicenseApiController::class, 'token']);

// ── Push Integration API (called by push-thera during pairing) ─────────────
$router->post('/api/push/connect',              [PushIntegrationController::class, 'connect']);
$router->get('/api/push/discovery',             [PushIntegrationController::class, 'discovery']);
$router->post('/api/push/register-integration', [PushIntegrationController::class, 'registerIntegration']);
$router->get('/api/push/status',                [PushIntegrationController::class, 'status']);

// ── Landing Page ────────────────────────────────────────────────────────────
$router->get('/', [TenantAuthController::class, 'landing']);

// ── Tenant Login / Logout ───────────────────────────────────────────────────
$router->get('/login',          [TenantAuthController::class, 'loginForm']);
$router->post('/login',         [TenantAuthController::class, 'login']);
$router->get('/logout',         [TenantAuthController::class, 'logout']);
$router->post('/api/check-tid', [TenantAuthController::class, 'checkTid']);

// ── Passwort vergessen / zurücksetzen ───────────────────────────────────────
$router->get('/forgot-password',  [TenantAuthController::class, 'forgotForm']);
$router->post('/forgot-password', [TenantAuthController::class, 'forgotSubmit']);
$router->get('/reset-password',   [TenantAuthController::class, 'resetForm']);
$router->post('/reset-password',  [TenantAuthController::class, 'resetSubmit']);

// ── Tenant Account (Portal) ─────────────────────────────────────────────────
$router->get('/account',                  [TenantAccountController::class, 'index']);
$router->post('/account/update',          [TenantAccountController::class, 'update']);
$router->post('/account/change-password', [TenantAccountController::class, 'changePassword']);
$router->post('/account/change-plan',     [TenantAccountController::class, 'changePlan']);

// ── SaaS Admin Auth ─────────────────────────────────────────────────────────
$router->get('/admin/login',  [AuthController::class, 'loginForm']);
$router->post('/admin/login', [AuthController::class, 'login']);
$router->get('/admin/logout', [AuthController::class, 'logout']);

// ── Admin Dashboard ────────────────────────────────────────────────────────
$router->get('/admin',        [DashboardController::class, 'index']);
$router->get('/admin/',       [DashboardController::class, 'index']);

// ── Tenant Management ──────────────────────────────────────────────────────
$router->get('/admin/tenants',                  [TenantController::class, 'index']);
$router->get('/admin/tenants/create',           [TenantController::class, 'createForm']);
$router->post('/admin/tenants/create',          [TenantController::class, 'create']);
$router->get('/admin/tenants/{id}',             [TenantController::class, 'show']);
$router->get('/admin/tenants/{id}/edit',        [TenantController::class, 'editForm']);
$router->post('/admin/tenants/{id}/edit',       [TenantController::class, 'edit']);
$router->post('/admin/tenants/{id}/suspend',    [TenantController::class, 'suspend']);
$router->post('/admin/tenants/{id}/activate',   [TenantController::class, 'activate']);
$router->post('/admin/tenants/{id}/reactivate', [TenantController::class, 'reactivate']);
$router->post('/admin/tenants/{id}/cancel',     [TenantController::class, 'cancel']);
$router->post('/admin/tenants/{id}/license',    [TenantController::class, 'issueLicense']);
$router->post('/admin/tenants/{id}/set-trial',        [TenantController::class, 'setTrial']);
$router->post('/admin/tenants/{id}/set-grandfathered', [TenantController::class, 'setGrandfatheredPrice']);
$router->post('/admin/tenants/{id}/set-founder',       [TenantController::class, 'setFounder']);
$router->post('/admin/tenants/{id}/delete',     [TenantController::class, 'delete']);
$router->post('/admin/tenants/{id}/repair',          [DataMigrationController::class, 'repairDatabase']);
$router->post('/admin/tenants/{id}/run-migrations',  [TenantController::class, 'runMigrations']);
$router->post('/admin/tenants/fix-storage',     [TenantController::class, 'fixStorage']);
$router->get('/admin/tenants/{id}/health-api',  [TenantController::class, 'healthApi']);
$router->get('/admin/tenants/{id}/activity',    [TenantController::class, 'activityLog']);
$router->post('/admin/tenants/{id}/features',   [TenantController::class, 'setFeature']);
$router->get('/admin/got',                          [\Saas\Controllers\GotCatalogController::class, 'index']);
$router->post('/admin/got/import',                  [\Saas\Controllers\GotCatalogController::class, 'import']);
$router->post('/admin/got/{id}/aktivieren',         [\Saas\Controllers\GotCatalogController::class, 'activate']);
$router->post('/admin/got/{id}/loeschen',           [\Saas\Controllers\GotCatalogController::class, 'deleteDraft']);
$router->get('/admin/datenbank',                     [\Saas\Controllers\SchemaStatusController::class, 'index']);
$router->post('/admin/datenbank/alle-migrieren',     [\Saas\Controllers\SchemaStatusController::class, 'migrateAll']);
$router->post('/admin/datenbank/{id}/migrieren',     [\Saas\Controllers\SchemaStatusController::class, 'migrate']);
$router->post('/admin/datenbank/{id}/reparieren',    [\Saas\Controllers\SchemaStatusController::class, 'repair']);
$router->get('/admin/tenants/{id}/practice-type/impact', [TenantController::class, 'practiceTypeImpact']);
$router->post('/admin/tenants/{id}/practice-type',       [TenantController::class, 'changePracticeType']);

// ── Feature-Gating (zentrale Steuerung aller Praxis-Funktionen) ────────────
$router->get ('/admin/features',                        [FeaturesController::class, 'index']);
$router->post('/admin/features/toggle-global',          [FeaturesController::class, 'toggleGlobal']);
$router->post('/admin/features/update-plan-matrix',     [FeaturesController::class, 'updatePlanMatrix']);
$router->post('/admin/features/tenant-override',        [FeaturesController::class, 'setTenantOverride']);

// ── Plans Management ───────────────────────────────────────────────────────
$router->get('/admin/plans',               [PlansController::class, 'index']);
$router->post('/admin/plans/freischaltung', [PlansController::class, 'release']);
$router->get('/admin/plans/create',        [PlansController::class, 'createForm']);
$router->post('/admin/plans/create',       [PlansController::class, 'store']);
$router->get('/admin/plans/{id}/edit',     [PlansController::class, 'edit']);
$router->post('/admin/plans/{id}/edit',    [PlansController::class, 'update']);
$router->post('/admin/plans/{id}/toggle',  [PlansController::class, 'toggleActive']);

// ── Legal Documents Management ─────────────────────────────────────────────
$router->get('/admin/legal',            [LegalController::class, 'index']);
$router->get('/admin/legal/{id}/edit',  [LegalController::class, 'edit']);
$router->post('/admin/legal/{id}/edit', [LegalController::class, 'update']);

// ── SaaS Rechnungsverwaltung ────────────────────────────────────────────────
$router->get('/admin/invoices',                         [SaasInvoiceController::class, 'index']);
$router->get('/admin/invoices/create',                  [SaasInvoiceController::class, 'create']);
$router->post('/admin/invoices',                        [SaasInvoiceController::class, 'store']);
$router->get('/admin/invoices/tax-export',              [SaasInvoiceController::class, 'taxExport']);
$router->get('/admin/invoices/datev-export',            [SaasInvoiceController::class, 'datevExport']);
$router->post('/admin/invoices/reconcile',              [SaasInvoiceController::class, 'reconcile']);
$router->post('/admin/invoices/run-dunning',            [SaasInvoiceController::class, 'runDunningCron']);
$router->get('/admin/invoices/{id}',                    [SaasInvoiceController::class, 'show']);
$router->get('/admin/invoices/{id}/edit',               [SaasInvoiceController::class, 'edit']);
$router->post('/admin/invoices/{id}/edit',              [SaasInvoiceController::class, 'update']);
$router->post('/admin/invoices/{id}/delete',            [SaasInvoiceController::class, 'delete']);
$router->post('/admin/invoices/{id}/status',            [SaasInvoiceController::class, 'updateStatus']);
$router->post('/admin/invoices/{id}/send-email',        [SaasInvoiceController::class, 'sendEmail']);
$router->post('/admin/invoices/{id}/finalize',          [SaasInvoiceController::class, 'finalize']);
$router->get('/admin/invoices/{id}/pdf',                [SaasInvoiceController::class, 'downloadPdf']);
$router->get('/admin/invoices/{id}/credit-note',        [SaasInvoiceController::class, 'creditNote']);
$router->post('/admin/invoices/{id}/credit-note',       [SaasInvoiceController::class, 'creditNoteStore']);
$router->get('/admin/invoices/{id}/dunning',            [SaasInvoiceController::class, 'dunning']);
$router->post('/admin/invoices/{id}/dunning',           [SaasInvoiceController::class, 'dunningStore']);

// ── Einstellungen ──────────────────────────────────────────────────────────
$router->get('/admin/settings',            [SettingsController::class, 'index']);
$router->post('/admin/settings',           [SettingsController::class, 'update']);
$router->post('/admin/settings/test-mail', [SettingsController::class, 'testMail']);

// ── Benachrichtigungen ─────────────────────────────────────────────────────
$router->get('/admin/notifications',                          [NotificationController::class, 'index']);
$router->get('/admin/notifications/api/unread',               [NotificationController::class, 'apiUnread']);
$router->get('/admin/notifications/activity-log',             [NotificationController::class, 'activityLog']);
$router->post('/admin/notifications/mark-all-read',           [NotificationController::class, 'markAllRead']);
$router->post('/admin/notifications/delete-read',             [NotificationController::class, 'deleteRead']);
$router->post('/admin/notifications/{id}/read',               [NotificationController::class, 'markRead']);
$router->post('/admin/notifications/{id}/delete',             [NotificationController::class, 'delete']);

// ── Audit Log ─────────────────────────────────────────────────────────────
$router->get('/admin/audit-log', [NotificationController::class, 'auditLog']);

// ── Revenue Dashboard ──────────────────────────────────────────────────────
$router->get('/admin/revenue',     [RevenueController::class, 'index']);
$router->get('/admin/revenue/api', [RevenueController::class, 'api']);

// ── Plattform-Analyse (Nutzung + Kunden-Umsatz) ──────────────────────────────
$router->get('/admin/online',           [AnalyticsController::class, 'online']);
$router->get('/admin/analytics',        [AnalyticsController::class, 'usage']);
$router->get('/admin/analytics/umsatz', [AnalyticsController::class, 'revenue']);

$router->get('/admin/updates',                         [UpdateController::class, 'index']);
$router->get('/admin/updates/check',                   [UpdateController::class, 'checkUpdate']);
$router->get('/admin/updates/changelog',               [UpdateController::class, 'changelog']);
$router->get('/admin/updates/system-info',             [UpdateController::class, 'systemInfo']);
$router->post('/admin/updates/apply',                  [UpdateController::class, 'applyUpdate']);
$router->post('/admin/updates/run-db-migrations',      [UpdateController::class, 'runPlatformMigrations']);
$router->get('/admin/updates/db-migration-status',     [UpdateController::class, 'migrationStatus']);



// ── Daten-Import / Migration ─────────────────────────────────────────────
$router->get('/admin/migration',                          [DataMigrationController::class, 'index']);
$router->get('/admin/repair-all-tenants/{secret}',       [DataMigrationController::class, 'repairAllTenantsEmergency']);
$router->get('/admin/migration/migrate-all',             [DataMigrationController::class, 'migrateAllTenants']);
$router->get('/admin/migration/migrate-single',          [DataMigrationController::class, 'migrateSingle']);
$router->get('/admin/migration/check-all-versions',      [DataMigrationController::class, 'checkAllVersions']);

// ── Payment Settings (Admin) ────────────────────────────────────────────────
$router->get('/admin/payment-settings',              [PaymentSettingsController::class, 'index']);
$router->post('/admin/payment-settings/update',      [PaymentSettingsController::class, 'update']);
$router->get('/admin/payment-settings/test/stripe',  [PaymentSettingsController::class, 'testStripe']);
$router->get('/admin/payment-settings/test/paypal',  [PaymentSettingsController::class, 'testPayPal']);
$router->post('/admin/payment-settings/cron/run',    [PaymentSettingsController::class, 'runCron']);

// ── Google API Einstellungen (Admin) ────────────────────────────────────────────────
$router->get('/admin/google-settings',               [GoogleSettingsController::class, 'index']);
$router->post('/admin/google-settings/update',       [GoogleSettingsController::class, 'update']);
$router->get('/admin/google-settings/test',          [GoogleSettingsController::class, 'testConnection']);

// ── KI-Einstellungen / Groq+Gemini (Admin) ──────────────────────────────────────────
$router->get('/admin/ai-settings',                   [AiSettingsController::class, 'index']);
$router->post('/admin/ai-settings/update',           [AiSettingsController::class, 'update']);
$router->get('/admin/ai-settings/test-groq',         [AiSettingsController::class, 'testGroq']);
$router->get('/admin/ai-settings/test-gemini',       [AiSettingsController::class, 'testGemini']);

// ── Praxis Cronjobs (Admin) ───────────────────────────────────────────────────────────────
$router->get('/admin/praxis-cron',                   [PraxisCronController::class, 'index']);
$router->post('/admin/praxis-cron/update-token',     [PraxisCronController::class, 'updateToken']);
$router->get('/admin/praxis-cron/get-token',         [PraxisCronController::class, 'getToken']);
$router->get('/admin/praxis-cron/run-now',           [PraxisCronController::class, 'runNow']);
$router->get('/admin/cron-monitoring',               [PraxisCronController::class, 'monitoring']);

// ── Datenbank-Version API ─────────────────────────────────────────────────────────────
$router->get('/admin/migration/tenant-version',     [DataMigrationController::class, 'getTenantVersion']);
$router->get('/admin/migration/reset-version',    [DataMigrationController::class, 'resetTenantVersion']);

// ── Google Plugin: Einmal-Migration alle Tenants ───────────────────────────────────
$router->post('/admin/migration/google-plugin', [DataMigrationController::class, 'migrateGooglePlugin']);

// ── Payment Webhooks + Callbacks ────────────────────────────────────────────
$router->post('/webhooks/stripe', function (array $params): void {
    $app     = \Saas\Core\Application::getInstance();
    $payment = $app->getContainer()->get(\Saas\Services\PaymentService::class);
    $payload = file_get_contents('php://input') ?: '';
    $sig     = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $ok      = $payment->handleStripeWebhook($payload, $sig);
    http_response_code($ok ? 200 : 400);
    echo json_encode(['ok' => $ok]);
});

$router->get('/register/payment-success', function (array $params): void {
    $app     = \Saas\Core\Application::getInstance();
    $c       = $app->getContainer();
    $payment = $c->get(\Saas\Services\PaymentService::class);
    $view    = $c->get(\Saas\Core\View::class);

    // Stripe session_id
    $sessionId    = $_GET['session_id'] ?? null;
    $tenantId     = (int)($_GET['tenant_id'] ?? 0);
    $ppSubId      = $_GET['subscription_id'] ?? null;

    if ($sessionId) {
        $tenantId = $payment->handleStripeCheckoutSuccess($sessionId);
    } elseif ($ppSubId && $tenantId) {
        $payment->handlePayPalReturn($tenantId, $ppSubId);
    }

    $view->render('register/payment_success.twig', ['page_title' => 'Zahlung erfolgreich']);
});

// ── Feedback ────────────────────────────────────────────────────────────────
$router->get('/admin/feedback',                    [FeedbackController::class, 'index']);
$router->get('/admin/feedback/statistik',          [FeedbackController::class, 'stats']);
$router->get('/admin/feedback/broadcast',          [FeedbackController::class, 'broadcast']);
$router->post('/admin/feedback/broadcast',         [FeedbackController::class, 'broadcast']);
$router->get('/admin/feedback/neu',                [FeedbackController::class, 'compose']);
$router->post('/admin/feedback/neu',               [FeedbackController::class, 'compose']);
$router->get('/admin/feedback/{id}',               [FeedbackController::class, 'show']);
$router->get('/admin/feedback/{id}/anhang',        [FeedbackController::class, 'attachment']);
$router->post('/admin/feedback/{id}/reply',        [FeedbackController::class, 'reply']);
$router->post('/admin/feedback/{id}/status',       [FeedbackController::class, 'updateStatus']);
$router->post('/admin/feedback/{id}/delete',       [FeedbackController::class, 'delete']);
$router->post('/admin/feedback/mark-all-read',     [FeedbackController::class, 'markAllRead']);
// ── Native Admin-App (Token-Anmeldung, JSON) ────────────────────────────
$router->post('/api/admin/v1/login',            [AdminApiController::class, 'login']);
$router->post('/api/admin/v1/logout',           [AdminApiController::class, 'logout']);
$router->get('/api/admin/v1/web-session',       [AdminApiController::class, 'webSession']);
$router->get('/api/admin/v1/me',                [AdminApiController::class, 'me']);
$router->get('/api/admin/v1/dashboard',         [AdminApiController::class, 'dashboard']);
$router->get('/api/admin/v1/tenants',           [AdminApiController::class, 'tenants']);
$router->get('/api/admin/v1/tenants/{id}',      [AdminApiController::class, 'tenant']);
$router->get('/api/admin/v1/invoices',          [AdminApiController::class, 'invoices']);
$router->get('/api/admin/v1/invoices/{id}',     [AdminApiController::class, 'invoice']);
$router->get('/api/admin/v1/plans',             [AdminApiController::class, 'plans']);
$router->get('/api/admin/v1/activity',          [AdminApiController::class, 'activity']);
$router->get('/api/admin/feedback/unread-count',   [FeedbackController::class, 'apiUnreadCount']);
$router->get('/api/admin/support/threads',             [FeedbackController::class, 'apiThreads']);
$router->get('/api/admin/support/threads/{id}',        [FeedbackController::class, 'apiThread']);
$router->post('/api/admin/support/threads/{id}/reply', [FeedbackController::class, 'apiReply']);
$router->post('/api/admin/support/threads/{id}/status', [FeedbackController::class, 'apiStatus']);
$router->get('/admin/feedback-file/{id}',               [FeedbackController::class, 'replyFile']);

// ── Public Feedback API (called by TierPhysio App) ──────────────────────────
$router->post('/api/feedback',                     [FeedbackController::class, 'apiSubmit']);

// ── Public Registration ─────────────────────────────────────────────────────
$router->get('/register',           [RegistrationController::class, 'index']);
$router->get('/register/{plan}',    [RegistrationController::class, 'form']);
$router->post('/register/{plan}',   [RegistrationController::class, 'submit']);

// ── Root redirect ──────────────────────────────────────────────────────────
$router->get('/admin/dashboard', function (array $params): void {
    header('Location: /admin');
    exit;
});

// ── Pending Migrations (run once after deploy, then remove) ─────────────────
$router->get('/admin/migrate', function (array $params): void {
    $app      = \Saas\Core\Application::getInstance();
    $c        = $app->getContainer();
    $session  = $c->get(\Saas\Core\Session::class);
    if (!$session->has('saas_user_id')) {
        header('Location: /admin/login'); exit;
    }
    $rootPath = $app->getRootPath();
    $db       = $c->get(\Saas\Core\Database::class);
    $pdo      = $db->getPdo();

    $files   = glob($rootPath . '/migrations/*.sql') ?: [];
    sort($files);
    $results = [];
    foreach ($files as $file) {
        $name = basename($file);
        $sql  = file_get_contents($file);
        $stmts = array_filter(array_map('trim', explode(';', $sql)));
        $errors = [];
        foreach ($stmts as $stmt) {
            if ($stmt === '') continue;
            try { $pdo->exec($stmt); }
            catch (\Throwable $e) { $errors[] = $e->getMessage(); }
        }
        $results[$name] = empty($errors) ? 'OK' : $errors;
    }

    header('Content-Type: text/plain; charset=utf-8');
    foreach ($results as $file => $result) {
        if ($result === 'OK') {
            echo "[OK]   {$file}\n";
        } else {
            echo "[WARN] {$file}\n";
            foreach ($result as $err) {
                echo "       → {$err}\n";
            }
        }
    }
    echo "\nFertig. Diese Route kann jetzt aus web.php entfernt werden.\n";
    exit;
});
