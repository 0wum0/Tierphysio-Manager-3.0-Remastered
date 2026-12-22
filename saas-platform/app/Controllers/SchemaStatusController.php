<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\Database;
use Saas\Core\Session;
use Saas\Core\View;
use Saas\Repositories\ActivityLogRepository;
use Saas\Services\MigrationService;
use Saas\Services\PracticeTypeService;
use Saas\Services\SaasPlatformMigrationService;
use Saas\Services\SchemaRepairLog;

/**
 * Datenbank-Status aller Mandanten (Masterplan Phase 2, Self-Healing):
 * Schema-Version, ausstehende Migrationen, Zustand der Kerntabellen, letzte Reparaturen.
 * Nur technische Angaben — keine Patientendaten. Reparaturen sind ausschließlich additiv.
 */
class SchemaStatusController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        private readonly Database $db,
        private readonly MigrationService $migrations,
        private readonly SaasPlatformMigrationService $saasMigrations
    ) {
        parent::__construct($view, $session);
    }

    /** GET /admin/datenbank */
    public function index(array $params = []): void
    {
        $this->requireAuth();
        $this->db->getPdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

        $log    = new SchemaRepairLog($this->db);
        $last   = $log->lastByPrefix();
        $latest = $this->migrations->getLatestVersion();
        $pt     = new PracticeTypeService($this->db);
        try { $pt->backfillAll(); } catch (\Throwable) {}

        $rows = [];
        $sum  = ['total' => 0, 'ok' => 0, 'pending' => 0, 'missing' => 0, 'no_db' => 0, 'errors' => 0];
        foreach ($this->db->fetchAll(
            "SELECT id, practice_name, status, db_name, practice_type FROM tenants ORDER BY practice_name ASC"
        ) as $t) {
            $sum['total']++;
            $prefix = !empty($t['db_name']) ? rtrim((string)$t['db_name'], '_') . '_' : '';
            $row = [
                'id' => (int)$t['id'], 'name' => (string)$t['practice_name'], 'status' => (string)$t['status'],
                'prefix' => $prefix, 'type' => (string)($t['practice_type'] ?? ''),
                'state' => 'no_db', 'version' => null, 'pending' => 0, 'last' => $prefix !== '' ? ($last[$prefix] ?? null) : null,
            ];
            if ($prefix === '') {
                $sum['no_db']++;
            } else {
                $row['state'] = $this->migrations->tenantCoreState($prefix);
                if ($row['state'] === 'ok') {
                    try {
                        $row['version'] = $this->migrations->getTenantVersion($prefix);
                        $row['pending'] = max(0, $latest - (int)$row['version']);
                    } catch (\Throwable) {
                        $row['state'] = 'unreachable';
                    }
                }
                if ($row['state'] !== 'ok') {
                    $sum['missing']++;
                } elseif ($row['pending'] > 0) {
                    $sum['pending']++;
                } else {
                    $sum['ok']++;
                }
                if ($row['last'] && in_array($row['last']['status'], ['error', 'refused'], true)) {
                    $sum['errors']++;
                }
            }
            $rows[] = $row;
        }

        $this->render('admin/schema/index.twig', [
            'page_title'  => 'Datenbank-Status',
            'active_nav'  => 'schema',
            'rows'        => $rows,
            'sum'         => $sum,
            'latest'      => $latest,
            'platform'    => $this->saasMigrations->status(),
            'recent'      => $log->recent(40),
            'types'       => PracticeTypeService::TYPES,
        ]);
    }

    /** POST /admin/datenbank/{id}/migrieren — ausstehende Migrationen eines Mandanten */
    public function migrate(array $params = []): void
    {
        $this->runFor((int)($params['id'] ?? 0), false);
    }

    /** POST /admin/datenbank/{id}/reparieren — sichere, additive Reparatur */
    public function repair(array $params = []): void
    {
        $this->runFor((int)($params['id'] ?? 0), true);
    }

    /** POST /admin/datenbank/alle-migrieren — ausstehende Migrationen bei allen erreichbaren Mandanten */
    public function migrateAll(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();
        @set_time_limit(300);
        $this->db->getPdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $ok = 0; $fail = 0; $skip = 0;
        $latest = $this->migrations->getLatestVersion();
        foreach ($this->db->fetchAll("SELECT id, db_name FROM tenants WHERE db_name IS NOT NULL AND db_name <> ''") as $t) {
            $prefix = rtrim((string)$t['db_name'], '_') . '_';
            if ($this->migrations->tenantCoreState($prefix) !== 'ok' || $this->migrations->getTenantVersion($prefix) >= $latest) {
                $skip++;
                continue;
            }
            $r = $this->migrations->migrateTenant($prefix);
            $r['success'] ? $ok++ : $fail++;
        }
        (new ActivityLogRepository($this->db))->log('schema.migrate_all', $this->actor(), 'tenants', null, "ok={$ok} fehler={$fail} übersprungen={$skip}");
        $this->session->flash($fail ? 'error' : 'success', "Migrationen: {$ok} Mandanten aktualisiert, {$fail} mit Fehler, {$skip} übersprungen (aktuell oder nicht erreichbar).");
        $this->redirect('/admin/datenbank');
    }

    private function runFor(int $id, bool $repair): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();
        $this->db->getPdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $t = $this->db->fetch("SELECT id, practice_name, db_name FROM tenants WHERE id = ?", [$id]);
        if (!$t || empty($t['db_name'])) {
            $this->session->flash('error', 'Mandant ohne Datenbank-Präfix.');
            $this->redirect('/admin/datenbank');
            return;
        }
        $prefix = rtrim((string)$t['db_name'], '_') . '_';
        $r = $repair ? $this->migrations->forceSyncTenant($prefix) : $this->migrations->migrateTenant($prefix);
        (new ActivityLogRepository($this->db))->log($repair ? 'schema.safe_repair' : 'schema.migrate', $this->actor(), 'tenant', $id,
            ($t['practice_name'] ?? '') . ': ' . ($r['success'] ? 'ok' : 'fehler'));
        if (!empty($r['refused'])) {
            $this->session->flash('error', (string)$r['message']);
        } elseif ($r['success']) {
            $this->session->flash('success', sprintf('%s: Version %d → %d, %d Migration(en)%s.',
                $t['practice_name'], $r['from'], $r['to'], $r['ran_count'],
                $repair ? ', ' . (int)($r['repaired'] ?? 0) . ' fehlende Strukturen ergänzt' : ''));
        } else {
            $this->session->flash('error', sprintf('%s: Eine ausstehende Migration ist fehlgeschlagen (%s).%s Details im Protokoll unten.',
                $t['practice_name'], mb_substr((string)($r['message'] ?? 'unbekannt'), 0, 180),
                $repair ? ' Fehlende Strukturen ergänzt: ' . (int)($r['repaired'] ?? 0) . '.' : ''));
        }
        $this->redirect('/admin/datenbank');
    }

    private function actor(): string
    {
        return (string)($this->session->get('saas_user') ?? 'admin');
    }
}
