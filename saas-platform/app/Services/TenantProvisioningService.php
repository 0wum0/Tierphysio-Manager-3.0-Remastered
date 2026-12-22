<?php

declare(strict_types=1);

namespace Saas\Services;

use PDO;
use Saas\Core\Config;
use Saas\Core\Database;
use Saas\Repositories\TenantRepository;
use Saas\Repositories\SubscriptionRepository;
use Saas\Repositories\PlanRepository;
use Saas\Services\MigrationService;
use Saas\Services\MailService;
use Saas\Services\LicenseService;
use Ramsey\Uuid\Uuid;

class TenantProvisioningService
{
    public function __construct(
        private Database               $db,
        private TenantRepository       $tenantRepo,
        private SubscriptionRepository $subscriptionRepo,
        private PlanRepository         $planRepo,
        private LicenseService         $licenseService,
        private MailService            $mailService,
        private MigrationService       $migrationService,
        private Config                 $config
    ) {}

    /**
     * Full provisioning: create tenant record → prefixed tables → admin user → subscription → license token → welcome mail
     *
     * On shared hosting (Hostinger etc.) CREATE DATABASE is not permitted.
     * Instead we create all tenant tables in the *same* SaaS database using
     * a per-tenant table prefix:  t_<tid>_users,  t_<tid>_patients, …
     * The tenants.db_name column stores that prefix (not a database name).
     */
    public function provision(array $data): array
    {
        $plan = $this->planRepo->findBySlug($data['plan_slug'] ?? 'basic');
        if (!$plan) {
            throw new \RuntimeException('Ungültiger Abo-Plan');
        }

        // Pre-compute identifiers
        $uuid        = Uuid::uuid4()->toString();
        /* Sicherheitsregel (Masterplan Phase 2): niemals ein Präfix verwenden, das schon Tabellen
         * oder einen Mandanten hat — sonst würde das Aufräumen bei einem Fehler fremde Daten löschen. */
        $tid = '';
        $tablePrefix = '';
        for ($try = 0; $try < 8; $try++) {
            $tid         = $this->generateTid($data['practice_name']);
            $tablePrefix = substr('t_' . preg_replace('/[^a-z0-9]/', '_', $tid) . '_', 0, 48);
            if (!$this->prefixInUse($tablePrefix)) {
                break;
            }
            $tablePrefix = '';
        }
        if ($tablePrefix === '') {
            throw new \RuntimeException('Es konnte keine freie Mandantenkennung erzeugt werden. Bitte erneut versuchen.');
        }
        /* Praxisart: Tarif mit eigener Praxisart (Tierarzt/Connect-Partner) legt sie fest – nur wenn freigeschaltet. */
        $ptSvc    = new \Saas\Services\PracticeTypeService($this->db);
        $planType = (string)($plan['practice_type'] ?? '');
        if ($planType !== '' && !$ptSvc->isReleased($planType)) {
            throw new \RuntimeException('Dieser Tarif ist noch nicht freigeschaltet.');
        }
        $practiceTypeIn = $planType !== ''
            ? $planType
            : \Saas\Services\PracticeTypeService::normalizeBookable((string)($data['practice_type'] ?? ''));
        /* DDL (Spalte tenants.practice_type) VOR der Transaktion — DDL würde sie sonst implizit committen */
        try { (new \Saas\Services\PracticeTypeService($this->db))->ensureSchema(); } catch (\Throwable) {}
        $adminPassword = $data['admin_password'] ?? bin2hex(random_bytes(8));

        // Step 1: DDL — create prefixed tables BEFORE opening a transaction.
        // MySQL DDL causes an implicit commit which would break an open transaction.
        $this->createTenantTables($tablePrefix, $uuid);

        // Step 2: All DML inside a transaction (tenant record, admin user, subscription, license).
        try {
            return $this->db->transaction(function (Database $db) use ($data, $plan, $uuid, $tid, $tablePrefix, $adminPassword, $practiceTypeIn): array {

                $passwordHash = password_hash($adminPassword, PASSWORD_BCRYPT, ['cost' => 12]);
                $trialDays    = max(1, (int)($plan['trial_days'] ?? 14));
                $trialEndsAt  = date('Y-m-d H:i:s', strtotime("+{$trialDays} days"));
                $free         = \Saas\Services\PracticeTypeService::isFreePartnerPlan($plan);
                if ($free) { $trialEndsAt = null; }

                $tenantId = $this->tenantRepo->createWithAuth([
                    'uuid'          => $uuid,
                    'tid'           => $tid,
                    'practice_name' => $data['practice_name'],
                    'owner_name'    => $data['owner_name'],
                    'email'         => $data['email'],
                    'phone'         => $data['phone'] ?? null,
                    'address'       => $data['address'] ?? null,
                    'city'          => $data['city'] ?? null,
                    'zip'           => $data['zip'] ?? null,
                    'country'       => $data['country'] ?? 'DE',
                    'plan_id'       => (int)$plan['id'],
                    'status'        => $free ? 'active' : 'trial',
                    'password_hash' => $passwordHash,
                    'trial_ends_at' => $trialEndsAt,
                ]);

                $this->tenantRepo->setDbCreated($tenantId, $tablePrefix);

                // Create admin user in the prefixed tables
                $this->createTenantAdmin(
                    $tablePrefix,
                    $data['practice_name'],
                    $data['owner_name'],
                    $data['email'],
                    $adminPassword
                );
                // Save practice_type setting for this tenant
                $practiceType = $practiceTypeIn;
                $this->saveTenantSetting($tablePrefix, 'practice_type', $practiceType);
                /* Zentrale Quelle der Wahrheit (tenants.practice_type) — best effort, Spalte wird bei Bedarf ergänzt */
                try {
                    $db->execute("UPDATE tenants SET practice_type = ? WHERE id = ?", [$practiceType, $tenantId]);
                } catch (\Throwable $e) {
                    error_log('[TenantProvisioning] practice_type central: ' . $e->getMessage());
                }
                $this->tenantRepo->setAdminCreated($tenantId);
                $this->tenantRepo->setStatus($tenantId, $free ? 'active' : 'trial');

                // ── Storage-Ordner anlegen ─────────────────────────────────────────
                $this->createTenantStorageDir($tablePrefix);

                // Create subscription
                $billingCycle = $data['billing_cycle'] ?? 'monthly';
                $amount       = $billingCycle === 'yearly' ? $plan['price_year'] : $plan['price_month'];
                $startedAt    = date('Y-m-d H:i:s');
                $endsAt       = $trialEndsAt;

                $this->subscriptionRepo->create([
                    'tenant_id'       => $tenantId,
                    'plan_id'         => (int)$plan['id'],
                    'billing_cycle'   => $billingCycle,
                    'status'          => $free ? 'active' : 'trial',
                    'started_at'      => $startedAt,
                    'ends_at'         => $endsAt,
                    'next_billing'    => $endsAt,
                    'amount'          => $amount,
                    'currency'        => 'EUR',
                    'payment_method'  => $data['payment_method'] ?? null,
                    'external_id'     => $data['payment_external_id'] ?? null,
                    'trial_starts_at' => $free ? null : $startedAt,
                    'trial_ends_at'   => $trialEndsAt,
                    'billing_starts_at' => null,
                ]);

                // Issue license token
                $licenseToken = $this->licenseService->issueToken($tenantId);

                // Send welcome email (non-blocking)
                try {
                    $this->mailService->sendWelcome(
                        $data['email'],
                        $data['owner_name'],
                        $data['practice_name'],
                        $data['email'],
                        $adminPassword,
                        $licenseToken
                    );
                } catch (\Throwable $e) {
                    error_log('[TenantProvisioning] Welcome-Mail fehlgeschlagen für ' . $data['email'] . ': ' . $e->getMessage());
                }

                return [
                    'tenant_id'      => $tenantId,
                    'tenant_uuid'    => $uuid,
                    'tenant_tid'     => $tid,
                    'db_name'        => $tablePrefix,
                    'admin_email'    => $data['email'],
                    'admin_password' => $adminPassword,
                    'license_token'  => $licenseToken,
                    'plan'           => $plan['slug'],
                    'trial_ends_at'  => $trialEndsAt,
                ];
            });
        } catch (\Throwable $e) {
            // If the DML transaction fails, clean up the already-created DDL tables
            $this->dropTenantTables($tablePrefix);
            throw $e;
        }
    }

    /**
     * Provision only the SaaS meta-data (tenant row, subscription, license).
     * Does NOT call createTenantTables() — use this when the schema will be
     * provided by an external SQL import (DataMigrationController).
     */
    public function provisionTenantOnly(array $data): array
    {
        $plan = null;
        if (!empty($data['plan_slug'])) {
            $plan = $this->planRepo->findBySlug($data['plan_slug']);
        }
        if (!$plan) {
            $plans = $this->planRepo->allActive();
            $plan  = $plans[0] ?? null;
        }
        if (!$plan) {
            throw new \RuntimeException('Kein aktiver Abo-Plan gefunden.');
        }

        $uuid          = Uuid::uuid4()->toString();
        $tid           = $this->generateTid($data['practice_name']);
        $tablePrefix   = substr('t_' . preg_replace('/[^a-z0-9]/', '_', $tid) . '_', 0, 48);
        $adminPassword = $data['admin_password'] ?? bin2hex(random_bytes(8));
        $passwordHash  = password_hash($adminPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        $trialDays     = max(1, (int)($plan['trial_days'] ?? 14));
        $trialEndsAt   = date('Y-m-d H:i:s', strtotime("+{$trialDays} days"));
        $free          = \Saas\Services\PracticeTypeService::isFreePartnerPlan($plan);
        if ($free) { $trialEndsAt = null; }

        return $this->db->transaction(function (Database $db) use (
            $data, $plan, $uuid, $tid, $tablePrefix, $passwordHash, $adminPassword, $trialEndsAt, $free
        ): array {
            $tenantId = $this->tenantRepo->createWithAuth([
                'uuid'          => $uuid,
                'tid'           => $tid,
                'practice_name' => $data['practice_name'],
                'owner_name'    => $data['owner_name'] ?? $data['practice_name'],
                'email'         => $data['email'],
                'phone'         => $data['phone'] ?? null,
                'address'       => $data['address'] ?? null,
                'city'          => $data['city'] ?? null,
                'zip'           => $data['zip'] ?? null,
                'country'       => $data['country'] ?? 'DE',
                'plan_id'       => (int)$plan['id'],
                'status'        => $free ? 'active' : 'trial',
                'password_hash' => $passwordHash,
                'trial_ends_at' => $trialEndsAt,
            ]);

            // Prefix in tenants.db_name speichern (db_created=0 — Tabellen noch nicht da)
            $this->tenantRepo->setDbCreated($tenantId, $tablePrefix);

            // Subscription anlegen
            $billingCycle = $data['billing_cycle'] ?? 'monthly';
            $amount       = $billingCycle === 'yearly' ? $plan['price_year'] : $plan['price_month'];
            $startedAt    = date('Y-m-d H:i:s');
            $endsAt       = $trialEndsAt;

            $this->subscriptionRepo->create([
                'tenant_id'         => $tenantId,
                'plan_id'           => (int)$plan['id'],
                'billing_cycle'     => $billingCycle,
                'status'            => $free ? 'active' : 'trial',
                'started_at'        => $startedAt,
                'ends_at'           => $endsAt,
                'next_billing'      => $endsAt,
                'amount'            => $amount,
                'currency'          => 'EUR',
                'payment_method'    => $data['payment_method'] ?? null,
                'external_id'       => null,
                'trial_starts_at'   => $free ? null : $startedAt,
                'trial_ends_at'     => $trialEndsAt,
                'billing_starts_at' => null,
            ]);

            $licenseToken = $this->licenseService->issueToken($tenantId);
            $this->tenantRepo->setStatus($tenantId, $free ? 'active' : 'trial');

            return [
                'tenant_id'      => $tenantId,
                'tenant_uuid'    => $uuid,
                'tenant_tid'     => $tid,
                'db_name'        => $tablePrefix,
                'admin_email'    => $data['email'],
                'admin_password' => $adminPassword,
                'license_token'  => $licenseToken,
                'plan'           => $plan['slug'],
                'trial_ends_at'  => $trialEndsAt,
            ];
        });
    }

    /**
     * Generate a short, URL-safe tenant identifier from the practice name.
     */
    /** True, wenn für das Präfix schon ein Mandant oder irgendeine Tabelle existiert. */
    private function prefixInUse(string $prefix): bool
    {
        $slim = rtrim($prefix, '_');
        if ((int)$this->db->fetchColumn("SELECT COUNT(*) FROM tenants WHERE db_name = ? OR db_name = ?", [$prefix, $slim]) > 0) {
            return true;
        }
        $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%';
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?",
            [$like]
        ) > 0;
    }

    private function generateTid(string $practiceName): string
    {
        $base = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $practiceName));
        $base = trim(substr($base, 0, 20), '-');
        $suffix = substr(bin2hex(random_bytes(3)), 0, 6);
        return $base . '-' . $suffix;
    }

    /**
     * Create prefixed tenant tables inside the shared SaaS database.
     * No CREATE DATABASE required — works on Hostinger shared hosting.
     */
    private function createTenantTables(string $prefix, string $tenantUuid): void
    {
        $schemaPath = $this->config->getRootPath() . '/provisioning/tenant_schema.sql';
        if (!file_exists($schemaPath)) {
            throw new \RuntimeException('tenant_schema.sql not found at: ' . $schemaPath);
        }
        $sql = (string)file_get_contents($schemaPath);

        $sql = $this->applyPrefixToSchema($sql, $prefix);

        $pdo = $this->db->getPdo();

        // Split on semicolons that are NOT inside quoted strings or comments.
        // Simple but effective: strip full-line comments first, then split.
        $lines   = explode("\n", $sql);
        $cleaned = [];
        foreach ($lines as $line) {
            $trimmed = ltrim($line);
            if (str_starts_with($trimmed, '--')) {
                continue;
            }
            $cleaned[] = $line;
        }
        $cleanSql = implode("\n", $cleaned);

        $statements = array_filter(
            array_map('trim', explode(';', $cleanSql)),
            fn($s) => $s !== ''
        );

        foreach ($statements as $stmt) {
            try {
                $pdo->exec($stmt);
            } catch (\PDOException $e) {
                // 42S01 = table already exists — safe to skip for idempotent re-runs
                if ($e->getCode() !== '42S01') {
                    throw new \RuntimeException(
                        'Schema error on statement [' . substr($stmt, 0, 120) . ']: ' . $e->getMessage(),
                        0,
                        $e
                    );
                }
            }
        }

        // Write tenant identity into prefixed settings table
        $pdo->prepare("INSERT IGNORE INTO `{$prefix}settings` (`key`, `value`) VALUES ('tenant_uuid', ?)")
            ->execute([$tenantUuid]);

        // ── Plugin-Migrations ausführen ────────────────────────────────────
        // Führe alle Plugin-Migrations aus damit neue Tenants sofort
        // vollständig sind ohne dass sie die App aufrufen müssen.
        $this->runPluginMigrations($prefix);

        // ── Zentrale SaaS-Migrations ausführen ──────────────────────────────
        // Dies führt alle SQLs unter /migrations aus (v001 bis aktuell)
        $this->migrationService->migrateTenant($prefix);
    }

    /**
     * Run all plugin migration SQL files for a newly provisioned tenant.
     * This ensures plugin tables exist immediately after provisioning
     * without requiring the tenant to visit the app first.
     */
    private function runPluginMigrations(string $prefix): void
    {
        $pluginsDir = $this->config->getRootPath() . '/../app/plugins';
        // Fallback: check relative to the saas-platform root
        if (!is_dir($pluginsDir)) {
            $pluginsDir = dirname($this->config->getRootPath()) . '/plugins';
        }
        if (!is_dir($pluginsDir)) {
            // Plugins directory not found — skip silently
            return;
        }

        $pdo = $this->db->getPdo();

        // Find all plugin migration directories
        $pluginDirs = glob($pluginsDir . '/*/migrations', GLOB_ONLYDIR) ?: [];

        foreach ($pluginDirs as $migrationDir) {
            $files = glob($migrationDir . '/*.sql') ?: [];
            sort($files);

            foreach ($files as $file) {
                // Platzhalter zuerst ersetzen (sonst entstehen Tabellen wie "t_xxx_{PREFIX}owner_portal_messages")
                $sql = str_replace(['{{prefix}}', '{{ prefix }}', '{{PREFIX}}', '{{ PREFIX }}', '{PREFIX}', '{prefix}'], $prefix,
                    (string)file_get_contents($file));

                $addPrefix = function($name) use ($prefix) {
                    // Skip global tables
                    if (in_array(strtolower($name), ['tenants', 'plans', 'saas_admins', 'saas_logs', 'failed_jobs', 'migrations_global'])) {
                        return $name;
                    }
                    return str_starts_with($name, $prefix) ? $name : $prefix . $name;
                };

                // Apply robust prefixing
                $sql = preg_replace_callback(
                    '/\bCONSTRAINT\s+`([^`]+)`/i',
                    fn($m) => 'CONSTRAINT `' . $prefix . $m[1] . '`',
                    $sql
                );

                $patterns = [
                    '/\b(?:CREATE|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`([^`]+)`/i',
                    '/\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`([^`]+)`/i',
                    '/(?<!\w)UPDATE\s+`([^`]+)`/i',
                    '/\bDELETE\s+FROM\s+`([^`]+)`/i',
                    '/\bTRUNCATE\s+TABLE\s+`([^`]+)`/i',
                    '/\bALTER\s+TABLE\s+`([^`]+)`/i',
                    '/\b(?:FROM|JOIN)\s+`([^`]+)`/i',
                    '/\bREFERENCES\s+`([^`]+)`/i'
                ];

                foreach ($patterns as $pattern) {
                    $sql = preg_replace_callback($pattern, function($m) use ($addPrefix) {
                        return str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]);
                    }, $sql);
                }

                // Split and execute statements
                $statements = array_filter(
                    array_map('trim', explode(';', $sql)),
                    fn($s) => $s !== '' && !str_starts_with(ltrim($s), '--')
                );

                foreach ($statements as $stmt) {
                    if (empty($stmt)) continue;
                    try {
                        $pdo->exec($stmt);
                    } catch (\PDOException $e) {
                        $code = (int)($e->errorInfo[1] ?? 0);
                        if (!in_array($code, [1050, 1060, 1061, 1062], true) && $e->getCode() !== '42S01') {
                            // Non-fatal for plugin migrations
                        }
                    }
                }
            }
        }
    }

    /**
     * Create the tenant's storage directory structure under the main app's storage path.
     * Called during provisioning so uploads work immediately after account creation.
     */
    private function createTenantStorageDir(string $tablePrefix): void
    {
        $slug = rtrim($tablePrefix, '_');

        $practicePath = rtrim($this->config->get('practice.path', ''), '/');
        $storageRoot  = $practicePath !== ''
            ? $practicePath . '/storage/tenants'
            : dirname($this->config->getRootPath()) . '/storage/tenants';

        $tenantDir = $storageRoot . '/' . $slug;

        foreach ([$storageRoot, $tenantDir] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
        }

        foreach (['patients', 'uploads', 'vet-reports', 'intake'] as $sub) {
            $subDir = $tenantDir . '/' . $sub;
            if (!is_dir($subDir)) {
                @mkdir($subDir, 0755, true);
            }
        }
    }

    /**
     * Rewrite a schema SQL string to use the given table prefix.
     * Prefixes both table names AND constraint names to avoid errno 121
     * (duplicate foreign key name) when multiple tenants share one database.
     */
    private function applyPrefixToSchema(string $sql, string $prefix): string
    {
        $addPrefix = function($name) use ($prefix) {
            if (in_array(strtolower($name), ['tenants', 'plans', 'saas_admins', 'saas_logs', 'failed_jobs', 'migrations_global'])) {
                return $name;
            }
            return str_starts_with($name, $prefix) ? $name : $prefix . $name;
        };

        // Prefix Constraints
        $sql = preg_replace_callback(
            '/\bCONSTRAINT\s+`([^`]+)`/i',
            fn($m) => 'CONSTRAINT `' . $prefix . $m[1] . '`',
            $sql
        );

        // Prefix Tables
        $patterns = [
            '/\b(?:CREATE|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`([^`]+)`/i',
            '/\b(?:INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`([^`]+)`/i',
            '/(?<!\w)UPDATE\s+`([^`]+)`/i',
            '/\bDELETE\s+FROM\s+`([^`]+)`/i',
            '/\bTRUNCATE\s+TABLE\s+`([^`]+)`/i',
            '/\bALTER\s+TABLE\s+`([^`]+)`/i',
            '/\b(?:FROM|JOIN)\s+`([^`]+)`/i',
            '/\bREFERENCES\s+`([^`]+)`/i'
        ];

        foreach ($patterns as $pattern) {
            $sql = preg_replace_callback($pattern, function($m) use ($addPrefix) {
                return str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]);
            }, $sql);
        }

        return $sql;
    }

    /**
     * Create the initial admin user in the tenant's prefixed tables.
     */
    private function createTenantAdmin(
        string $prefix,
        string $practiceName,
        string $ownerName,
        string $email,
        string $password
    ): void {
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        $pdo  = $this->db->getPdo();

        $stmt = $pdo->prepare(
            "INSERT INTO `{$prefix}users` (name, email, password, role, active, created_at)
             VALUES (?, ?, ?, 'admin', 1, NOW())"
        );
        $stmt->execute([$ownerName, $email, $hash]);

        $pdo->prepare("INSERT INTO `{$prefix}settings` (`key`, `value`) VALUES ('company_name', ?) ON DUPLICATE KEY UPDATE `value` = ?")
            ->execute([$practiceName, $practiceName]);
    }

    private function saveTenantSetting(string $prefix, string $key, string $value): void
    {
        $this->db->getPdo()
            ->prepare("INSERT INTO `{$prefix}settings` (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
            ->execute([$key, $value]);
    }

    /**
     * Drop all prefixed tenant tables (cleanup on failed provisioning).
     */
    private function dropTenantTables(string $prefix): void
    {
        $tables = [
            'google_calendar_imported_events',
            'google_calendar_sync_log',
            'google_calendar_sync_map',
            'google_calendar_connections',
            'befundbogen_felder','befundboegen',
            'invoice_reminders','invoice_dunnings','invoice_positions','invoice_items','invoices',
            'mobile_api_tokens','cron_job_log',
            'appointment_waitlist','appointments',
            'patient_timeline','treatment_types',
            'patients','owners',
            'waitlist','user_preferences','users','migrations','settings',
        ];
        $pdo = $this->db->getPdo();
        foreach ($tables as $table) {
            try {
                $pdo->exec("DROP TABLE IF EXISTS `{$prefix}{$table}`");
            } catch (\Throwable) {}
        }
        /* Rest (Basisschema, Plugin-Tabellen) ebenfalls entfernen. Sicher, weil provision() nur Präfixe nutzt,
         * die vorher nachweislich frei waren (prefixInUse) – hier liegen also nur eben erst angelegte Tabellen. */
        if (!preg_match('/^t_[a-z0-9_]+_$/', $prefix)) {
            return;
        }
        try {
            $like = str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%';
            $stmt = $pdo->prepare("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE ?");
            $stmt->execute([$like]);
            $rest = $stmt->fetchAll(\PDO::FETCH_COLUMN);
            if ($rest) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
                foreach ($rest as $tbl) {
                    try { $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string)$tbl) . '`'); } catch (\Throwable) {}
                }
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            }
        } catch (\Throwable $e) {
            error_log('[TenantProvisioning] Aufräumen ' . $prefix . ': ' . $e->getMessage());
        }
    }

    /**
     * Deprovision: revoke license, optionally drop DB.
     */
    public function suspend(int $tenantId): void
    {
        $this->tenantRepo->setStatus($tenantId, 'suspended');
        $this->licenseService->revokeAllTokens($tenantId);
    }

    public function reactivate(int $tenantId): void
    {
        $this->tenantRepo->setStatus($tenantId, 'active');
        $this->licenseService->issueToken($tenantId);
    }

    public function cancel(int $tenantId): void
    {
        $this->tenantRepo->setStatus($tenantId, 'cancelled');
        $this->licenseService->revokeAllTokens($tenantId);
    }
}
