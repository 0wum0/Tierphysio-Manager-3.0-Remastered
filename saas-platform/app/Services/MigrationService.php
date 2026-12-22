<?php

declare(strict_types=1);

namespace Saas\Services;

use PDO;
use Saas\Core\Config;
use Saas\Core\Database;

class MigrationService
{
    private const GLOBAL_TABLES = [
        'tenants',
        'plans',
        'saas_admins',
        'saas_logs',
        'saas_feature_flags',
        'failed_jobs',
        'migrations_global',
        // System / MySQL schemas
        'information_schema',
        'performance_schema',
        'mysql',
        'sys'
    ];

    public function __construct(
        private Config   $config,
        private Database $db
    ) {}

    /**
     * Get the latest available migration version from the migrations folder.
     */
    public function getLatestVersion(): int
    {
        $migrationsDir = $this->config->getRootPath() . '/migrations';
        if (!is_dir($migrationsDir)) {
            return 0;
        }

        $maxVersion = 0;
        $files = scandir($migrationsDir);
        foreach ($files as $file) {
            if (preg_match('/^(\d{3})_/', $file, $matches)) {
                $version = (int)$matches[1];
                if ($version > $maxVersion) {
                    $maxVersion = $version;
                }
            }
        }
        return $maxVersion;
    }

    /**
     * Get the current database version of a specific tenant.
     */
    public function getTenantVersion(string $prefix): int
    {
        $pdo = $this->db->getPdo();
        $migTbl = $prefix . 'migrations';

        try {
            $stCheck = $pdo->query("SHOW TABLES LIKE '{$migTbl}'");
            $check   = $stCheck->fetchColumn();
            $stCheck->closeCursor();

            if (!$check) {
                return 0;
            }

            $stVer   = $pdo->query("SELECT MAX(version) FROM `{$migTbl}`");
            $version = (int)($stVer->fetchColumn() ?? 0);
            $stVer->closeCursor();

            return $version;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Führt alle ausstehenden Migrations für einen Tenant aus.
     */
    public function migrateTenant(string $prefix): array
    {
        $this->db->getPdo()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);

        /* Masterplan Phase 2 – Schutzregeln:
         *  - Fehlen die Kerntabellen eines bestehenden Mandanten oder ist die DB nicht erreichbar,
         *    wird NICHTS neu angelegt (keine leere Ersatzdatenbank).
         *  - Sperre gegen parallele Läufe für denselben Mandanten. */
        $state = $this->tenantCoreState($prefix);
        if ($state !== 'ok') {
            $msg = $state === 'missing'
                ? 'Kerntabellen dieses Mandanten fehlen – es wird bewusst nichts neu angelegt (keine leere Ersatzdatenbank). Bitte Backup prüfen.'
                : 'Datenbank nicht erreichbar oder keine Berechtigung – kein Schemafehler, keine Änderung.';
            $this->repairLog()->write($prefix, 'saas', 'migrate', 'refused', ['message' => $msg]);
            return ['success' => false, 'from' => 0, 'to' => 0, 'ran_count' => 0, 'report' => [], 'message' => $msg, 'refused' => $state];
        }
        if (!$this->acquireLock($prefix)) {
            $msg = 'Für diesen Mandanten läuft bereits eine Migration/Reparatur. Bitte später erneut versuchen.';
            return ['success' => false, 'from' => 0, 'to' => 0, 'ran_count' => 0, 'report' => [], 'message' => $msg, 'refused' => 'locked'];
        }
        try {
            $res = $this->migrateTenantLocked($prefix);
        } finally {
            $this->releaseLock($prefix);
        }
        $err = '';
        foreach ($res['report'] as $rep) {
            if (!empty($rep['errors'][0]['msg'])) { $err = (string)$rep['errors'][0]['msg']; }
        }
        if ($res['ran_count'] > 0 || !$res['success']) {
            $this->repairLog()->write($prefix, 'saas', 'migrate', $res['success'] ? 'ok' : 'error', [
                'from' => $res['from'], 'to' => $res['to'], 'fixed' => $res['ran_count'], 'message' => $err,
            ]);
        }
        return $res;
    }

    private function migrateTenantLocked(string $prefix): array
    {
        $this->ensureTenantBaseSchema($prefix);
        $this->ensureMigrationsTable($prefix);
        $currentVersion = $this->getTenantVersion($prefix);
        $latestVersion  = $this->getLatestVersion();

        $results = [
            'success'   => true,
            'from'      => $currentVersion,
            'to'        => $currentVersion,
            'ran_count' => 0,
            'report'    => []
        ];

        if ($currentVersion >= $latestVersion) {
            return $results;
        }

        $migrationsDir = $this->config->getRootPath() . '/migrations';
        $files = scandir($migrationsDir);
        sort($files);

        foreach ($files as $file) {
            if (preg_match('/^(\d{3})_/', $file, $matches)) {
                $version = (int)$matches[1];
                if ($version > $currentVersion) {
                    $res = $this->executeMigration($migrationsDir . '/' . $file, $prefix);
                    $results['report'][] = $res['report'];
                    
                    if (!$res['success']) {
                        $results['success'] = false;
                        break;
                    }
                    
                    $results['ran_count']++;
                    $results['to'] = $version;
                }
            }
        }

        return $results;
    }

    /**
     * Erzwingt eine Neusynchronisation für einen Tenant.
     */
    public function forceSyncTenant(string $prefix): array
    {
        /* SICHER (Masterplan Phase 2): früher wurde hier die Migrationstabelle geleert und ALLE
         * Migrationen erneut ausgeführt – inkl. Daten-UPDATEs (z. B. 045 setzte Termin-Erinnerungen
         * von 60 Minuten auf 1 Tag). Jetzt: nur ausstehende Migrationen + rein additive Ergänzung
         * fehlender Tabellen/Spalten/Indizes. Bereits gelaufene Daten-Statements werden nie wiederholt. */
        $res = $this->migrateTenant($prefix);
        if (!empty($res['refused'])) {
            return $res;
        }
        $fixed = 0;
        if ($this->acquireLock($prefix)) {
            try {
                $fixed = $this->additiveRepair($prefix);
            } finally {
                $this->releaseLock($prefix);
            }
        }
        $this->repairLog()->write($prefix, 'saas', 'safe_repair', $res['success'] ? 'ok' : 'error', [
            'from' => $res['from'], 'to' => $res['to'], 'fixed' => $fixed,
            'message' => $res['success'] ? '' : (string)($res['message'] ?? ''),
        ]);
        $res['repaired']  = $fixed;
        $res['message'] ??= '';
        $res['report'][]  = ['version' => 'repair', 'applied' => array_fill(0, $fixed, 'ergänzt'), 'skipped' => [], 'errors' => []];
        return $res;
    }

    /**
     * 'ok' = Kerntabellen vorhanden, 'missing' = Mandantentabellen fehlen, 'unreachable' = DB-/Rechtefehler.
     * Verbindungs- und Berechtigungsfehler werden NICHT als Schemafehler behandelt.
     */
    public function tenantCoreState(string $prefix): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+_$/', $prefix)) {
            return 'missing';
        }
        try {
            $n = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)",
                [$prefix . 'users', $prefix . 'settings']
            );
            return $n === 2 ? 'ok' : 'missing';
        } catch (\Throwable) {
            return 'unreachable';
        }
    }

    /**
     * Ergänzt nur fehlende Tabellen (CREATE TABLE IF NOT EXISTS) sowie fehlende Spalten/Indizes
     * (einzelne ADD-Klauseln) aus Basisschema + allen Migrationen. Niemals DROP/MODIFY/CHANGE/
     * Fremdschlüssel/Daten-Statements. Nur Tabellen mit dem Präfix des Mandanten.
     * @return int Anzahl tatsächlich ergänzter Objekte
     */
    public function additiveRepair(string $prefix): int
    {
        if ($this->tenantCoreState($prefix) !== 'ok') {
            return 0;
        }
        $pdo = $this->db->getPdo();
        $before = $this->schemaFingerprint($prefix);
        /* Quellen: Basis-Schema zuerst, dann die Migrationen der Praxis-App (/migrations im Projektstamm,
         * dieselbe Quelle wie die Selbstheilung der App), zusätzlich die Mandanten-Migrationen der Plattform.
         * Plattform-Tabellen (saas_*) und fremde Tabellen filtert isOwnTenantTable() heraus. */
        $migs = [];
        foreach ([dirname($this->config->getRootPath()) . '/migrations', $this->config->getRootPath() . '/migrations'] as $dir) {
            if (!is_dir($dir)) { continue; }
            foreach (scandir($dir) ?: [] as $f) {
                if (preg_match('/^\d{3}_.*\.sql$/', $f)) { $migs[] = $dir . '/' . $f; }
            }
        }
        usort($migs, fn($a, $b) => strcmp(basename($a), basename($b)));
        $files = [];
        $base  = $this->config->getRootPath() . '/provisioning/tenant_schema.sql';
        if (is_file($base)) { $files[] = $base; }
        $files = array_merge($files, $migs);
        foreach ($files as $file) {
            $raw = str_replace(['{{prefix}}', '{{ prefix }}', '{{PREFIX}}', '{{ PREFIX }}', '{PREFIX}', '{prefix}'], $prefix, (string)file_get_contents($file));
            $sql = $this->prefixTableNames(self::stripSqlComments($raw), $prefix);
            foreach ($this->splitStatements($sql) as $stmt) {
                $stmt = trim((string)$stmt);
                if ($stmt === '') { continue; }
                if (preg_match('/^(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE)\s+`?([^`\s(]+)`?/i', $stmt, $tm)
                    && !self::isOwnTenantTable($tm[1], $prefix)) {
                    continue; // fremde/globale/Plattform-Tabellen oder kaputte Namen nie anfassen
                }
                if (preg_match('/^CREATE\s+TABLE\b/i', $stmt)) {
                    if (!preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/i', $stmt)) {
                        $stmt = (string)preg_replace('/^CREATE\s+TABLE\b/i', 'CREATE TABLE IF NOT EXISTS', $stmt);
                    }
                    $this->tryAdditive($pdo, $stmt);
                    /* Tabelle bestand schon: im CREATE definierte, aber fehlende Spalten ergänzen */
                    if ($cc = $this->columnClausesFromCreate($stmt)) {
                        foreach ($cc[1] as $clause) {
                            $this->tryAdditive($pdo, "ALTER TABLE {$cc[0]} {$clause}");
                        }
                    }
                    continue;
                }
                if (!preg_match('/^ALTER\s+TABLE\s+(`[^`]+`|\S+)\s+(.*)$/is', $stmt, $m)) {
                    continue; // UPDATE/INSERT/DELETE/DROP/… niemals bei der Reparatur
                }
                foreach ($this->splitTopLevel($m[2]) as $clause) {
                    $clause = trim($clause);
                    if (!preg_match('/^ADD\b/i', $clause) || preg_match('/^ADD\s+(CONSTRAINT|FOREIGN\s+KEY)\b/i', $clause)) {
                        continue;
                    }
                    $one = "ALTER TABLE {$m[1]} {$clause}";
                    if (!$this->tryAdditive($pdo, $one) && preg_match('/\s+(AFTER\s+`?[\w]+`?|FIRST)\s*$/i', $clause)) {
                        $this->tryAdditive($pdo, (string)preg_replace('/\s+(AFTER\s+`?[\w]+`?|FIRST)\s*$/i', '', $one));
                    }
                }
            }
        }
        $after = $this->schemaFingerprint($prefix);
        return ($before >= 0 && $after >= 0) ? max(0, $after - $before) : 0;
    }

    /** Nur echte Tabellen dieses Mandanten: Präfix + [a-z0-9_], keine Plattform-Tabellen (saas_*). */
    public static function isOwnTenantTable(string $table, string $prefix): bool
    {
        if (!str_starts_with($table, $prefix)) {
            return false;
        }
        $rest = substr($table, strlen($prefix));
        return $rest !== '' && preg_match('/^[a-z0-9_]+$/i', $rest) === 1 && !str_starts_with(strtolower($rest), 'saas_');
    }

    /**
     * Entfernt SQL-Kommentare (Zeilenkommentare mit -- oder Raute, Blockkommentare) außerhalb von Zeichenketten/Bezeichnern.
     * Notwendig, weil prefixTableNames() Zeilenkommentare mit dem /s-Modifikator bis zum Dateiende maskiert.
     */
    public static function stripSqlComments(string $sql): string
    {
        $out = ''; $len = strlen($sql); $q = '';
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($q !== '') {
                $out .= $c;
                if ($c === '\\' && $q !== '`' && $i + 1 < $len) { $out .= $sql[++$i]; continue; }
                if ($c === $q) {
                    if ($i + 1 < $len && $sql[$i + 1] === $q) { $out .= $sql[++$i]; continue; } // '' bzw. "" Escape
                    $q = '';
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') { $q = $c; $out .= $c; continue; }
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-' && in_array($sql[$i + 2] ?? ' ', [' ', "\t", "\n", "\r", ''], true)) {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                $out .= "\n";
                continue;
            }
            if ($c === '#') {
                while ($i < $len && $sql[$i] !== "\n") { $i++; }
                $out .= "\n";
                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                $out .= ' ';
                continue;
            }
            $out .= $c;
        }
        return $out;
    }

    private function tryAdditive(\PDO $pdo, string $sql): bool
    {
        try {
            $st = $pdo->query($sql);
            if ($st instanceof \PDOStatement) { $st->closeCursor(); }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function schemaFingerprint(string $prefix): int
    {
        try {
            $like = str_replace('_', '\\_', $prefix) . '%';
            $n = 0;
            foreach (['TABLES', 'COLUMNS', 'STATISTICS'] as $view) {
                $n += (int)$this->db->fetchColumn(
                    "SELECT COUNT(*) FROM information_schema.{$view} WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?", [$like]
                );
            }
            return $n;
        } catch (\Throwable) {
            return -1;
        }
    }

    /** Trennt an Kommas auf oberster Ebene (nicht in Klammern/Strings). */
    /**
     * Spalten-Definitionen eines CREATE TABLE als "ADD COLUMN IF NOT EXISTS …"-Klauseln.
     * Ausgelassen: Schlüssel/Indizes/Constraints, AUTO_INCREMENT- und PRIMARY-KEY-Spalten.
     * So werden Spalten, die nur im ursprünglichen CREATE TABLE stehen, bei bestehender Tabelle ergänzt.
     * @return array{0:string,1:string[]}|null [Tabelle, Klauseln]
     */
    private function columnClausesFromCreate(string $stmt): ?array
    {
        if (!preg_match('/^CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+(`[^`]+`|[\w]+)\s*\(/i', $stmt, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]);
        $depth = 1; $q = ''; $end = -1; $len = strlen($stmt);
        for ($i = $start; $i < $len; $i++) {
            $c = $stmt[$i];
            if ($q !== '') { if ($c === $q) { $q = ''; } continue; }
            if ($c === "'" || $c === '"' || $c === '`') { $q = $c; continue; }
            if ($c === '(') { $depth++; }
            if ($c === ')') { $depth--; if ($depth === 0) { $end = $i; break; } }
        }
        if ($end < 0) {
            return null;
        }
        $out = [];
        foreach ($this->splitTopLevel(substr($stmt, $start, $end - $start)) as $def) {
            $def = trim($def);
            if ($def === '' || !preg_match('/^`?([A-Za-z_][\w]*)`?\s+\w/', $def, $cm)) {
                continue;
            }
            if (preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|FULLTEXT|SPATIAL|CHECK|PERIOD)\b/i', $def)
                || preg_match('/\bAUTO_INCREMENT\b|\bPRIMARY\s+KEY\b|\bREFERENCES\b|\bUNIQUE\b/i', $def)) {
                continue;
            }
            $out[] = 'ADD COLUMN IF NOT EXISTS ' . $def;
        }
        return [$m[1][0], $out];
    }

    private function splitTopLevel(string $s): array
    {
        $parts = []; $buf = ''; $depth = 0; $quote = ''; $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($quote !== '') {
                $buf .= $c;
                if ($c === '\\' && $i + 1 < $len) { $buf .= $s[++$i]; continue; }
                if ($c === $quote) { $quote = ''; }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') { $quote = $c; $buf .= $c; continue; }
            if ($c === '(') { $depth++; }
            if ($c === ')') { $depth--; }
            if ($c === ',' && $depth === 0) { $parts[] = $buf; $buf = ''; continue; }
            $buf .= $c;
        }
        if (trim($buf) !== '') { $parts[] = $buf; }
        return $parts;
    }

    /** MySQL-Sperre je Mandant (gilt über alle PHP-Prozesse hinweg). */
    private function acquireLock(string $prefix): bool
    {
        try {
            return (int)$this->db->fetchColumn("SELECT GET_LOCK(?, 5)", ['tp_schema_' . substr(md5($prefix), 0, 24)]) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private function releaseLock(string $prefix): void
    {
        try { $this->db->fetchColumn("SELECT RELEASE_LOCK(?)", ['tp_schema_' . substr(md5($prefix), 0, 24)]); } catch (\Throwable) {}
    }

    private ?SchemaRepairLog $repairLogInst = null;

    private function repairLog(): SchemaRepairLog
    {
        return $this->repairLogInst ??= new SchemaRepairLog($this->db);
    }

    /**
     * Ensure the canonical tenant base schema exists before running incremental migrations.
     *
     * This self-heals tenants where core tables were accidentally removed and prevents
     * ALTER TABLE migrations from failing with 1146 / 42S02 (table not found).
     */
    private function ensureTenantBaseSchema(string $prefix): void
    {
        $schemaPath = $this->config->getRootPath() . '/provisioning/tenant_schema.sql';
        if (!is_file($schemaPath)) {
            return;
        }

        $sql = (string)file_get_contents($schemaPath);
        if ($sql === '') {
            return;
        }

        $pdo        = $this->db->getPdo();
        /* Kommentare vorher entfernen: prefixTableNames() maskiert "--"-Kommentare mit /s bis zum Dateiende,
         * dadurch blieben alle folgenden Tabellennamen ohne Präfix (→ globale Tabellen). */
        $prefixed   = $this->prefixTableNames(self::stripSqlComments($sql), $prefix);
        $statements = $this->splitStatements($prefixed);

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || $stmt === ';') {
                continue;
            }

            // Never run destructive statements in schema bootstrap on existing tenants.
            if (!$this->isSafeBootstrapStatement($stmt)) {
                continue;
            }
            // Nur Tabellen dieses Mandanten anlegen/ändern – niemals globale Tabellen ohne Präfix.
            if (preg_match('/^(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|INSERT\s+IGNORE\s+INTO)\s+`?([\w]+)`?/i', $stmt, $tm)
                && !str_starts_with($tm[1], $prefix)) {
                continue;
            }

            try {
                // Same rationale as executeMigration(): use query()+closeCursor()
                // so any accidental result set is consumed and the cursor released.
                $sth = $pdo->query($stmt);
                if ($sth instanceof \PDOStatement) {
                    $sth->closeCursor();
                    $sth = null;
                }
            } catch (\PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);

                // Ignore idempotent / already-existing failures while bootstrapping.
                if (in_array($code, [1050, 1060, 1061, 1062, 1068, 1091, 1054, 1146], true) || in_array($e->getCode(), ['42S01', '42S02'], true)) {
                    continue;
                }

                // Keep bootstrap non-fatal: migrations below can still heal incrementally.
                continue;
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }


    /**
     * Safety gate for base-schema bootstrap on existing tenants.
     *
     * We intentionally allow only additive statements to avoid any data loss
     * when repair is executed for productive practices.
     */
    private function isSafeBootstrapStatement(string $stmt): bool
    {
        $s = strtoupper(ltrim($stmt));

        if (str_starts_with($s, 'DROP ') || str_starts_with($s, 'TRUNCATE ') || str_starts_with($s, 'DELETE ')) {
            return false;
        }

        return str_starts_with($s, 'SET ')
            || str_starts_with($s, 'CREATE TABLE')
            || str_starts_with($s, 'ALTER TABLE')
            || str_starts_with($s, 'CREATE INDEX')
            || str_starts_with($s, 'CREATE UNIQUE INDEX')
            || str_starts_with($s, 'INSERT IGNORE INTO');
    }

    /**
     * Führt eine einzelne Migrationsdatei für einen Tenant aus.
     */
    public function executeMigration(string $file, string $prefix): array
    {
        if (!file_exists($file)) {
            return ['success' => false, 'error' => "Datei nicht gefunden: {$file}"];
        }

        $version = (int)basename($file);
        $sql     = (string)file_get_contents($file);
        $pdo     = $this->db->getPdo();
        $migTbl  = $prefix . 'migrations';

        $prefixedSql = $this->prefixTableNames($sql, $prefix);
        $statements  = $this->splitStatements($prefixedSql);

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        
        $report = [
            'version' => $version,
            'applied' => [],
            'skipped' => [],
            'errors'  => []
        ];

        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || $stmt === ';') continue;
            
            try {
                // Use query()+closeCursor() instead of exec() to safely handle
                // statements that may return a result set (e.g. EXECUTE stmt with
                // a SELECT fallback inside idempotent migrations like 032_gdpr_consent).
                // exec() leaves the server-side cursor open on SELECT, which causes
                // the next query on the same connection to fail with SQLSTATE 2014.
                $sth = $pdo->query($stmt);
                if ($sth instanceof \PDOStatement) {
                    $sth->closeCursor();
                    $sth = null;
                }
                $report['applied'][] = mb_substr($stmt, 0, 100) . '...';
            } catch (\PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                $msg  = $e->getMessage();
                
                if (in_array($code, [1050, 1060, 1061, 1062, 1068, 1091, 1054, 1146], true) || in_array($e->getCode(), ['42S01', '42S02'], true)) {
                    $report['skipped'][] = [
                        'code' => $code,
                        'msg'  => $msg,
                        'stmt' => mb_substr($stmt, 0, 100) . '...'
                    ];
                } else {
                    $report['errors'][] = [
                        'code' => $code,
                        'msg'  => $msg,
                        'stmt' => $stmt
                    ];
                    break;
                }
            }
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        if (empty($report['errors'])) {
            $stIns = $pdo->prepare("INSERT IGNORE INTO `{$migTbl}` (version, applied_at) VALUES (?, NOW())");
            $stIns->execute([$version]);
            $stIns->closeCursor();
            return ['success' => true, 'report' => $report];
        }

        return ['success' => false, 'report' => $report];
    }

    /**
     * Robuste Tabellen-Präfix-Logik.
     * Maskiert Strings und Kommentare, um Syntax-Fehler zu vermeiden.
     */
    private function prefixTableNames(string $sql, string $prefix): string
    {
        // Alle in Migrationen vorkommenden Platzhalter-Schreibweisen (doppelte Klammern zuerst ersetzen)
        $sql = str_replace(['{{prefix}}', '{{ prefix }}', '{{PREFIX}}', '{{ PREFIX }}', '{PREFIX}', '{prefix}'], $prefix, $sql);

        $placeholders = [];
        $idx = 0;

        /* Zeilenkommentare nur bis zum Zeilenende maskieren. Früher "--.*" mit /s → maskierte bis zum
         * DATEIENDE, alle folgenden Tabellennamen blieben ohne Präfix und Migrationen liefen gegen globale
         * Tabellen (z. B. ALTER/MODIFY auf der globalen `feedback`-Tabelle). */
        $maskPattern = "/('(?:''|\\\\.|[^'])*'|\"(?:\"\"|\\\\.|[^\"])*\"|\/\*.*?\*\/|--[^\\n]*|#[^\\n]*)/s";
        
        $sql = preg_replace_callback($maskPattern, function($m) use (&$placeholders, &$idx) {
            $key = "___SQL_MASK_" . ($idx++) . "___";
            $placeholders[$key] = $m[0];
            return $key;
        }, $sql);

        $reserved = [
            'current_timestamp', 'now', 'null', 'true', 'false', 'primary', 'key',
            'index', 'unique', 'constraint', 'references', 'cascade', 'restrict',
            'default', 'datetime', 'timestamp', 'varchar', 'text', 'enum', 'decimal',
            'unsigned', 'charset', 'collate', 'engine', 'innodb', 'comment', 'on',
            'update', 'delete', 'set', 'names', 'foreign', 'checks', 'exists', 'if', 'not',
            'stmt', 'database', 'information_schema', 'performance_schema', 'mysql', 'sys', 'tables', 'columns'
        ];

        $addPrefix = function($name) use ($prefix, $reserved) {
            $cleanName = trim($name, '`"\' ');
            $lowerName = strtolower($cleanName);
            
            if (str_starts_with($cleanName, '@')) return $name;
            if (in_array($lowerName, $reserved)) return $name;
            if (in_array($lowerName, self::GLOBAL_TABLES)) return $name;
            if (str_starts_with($lowerName, 'saas_')) return $name; // Plattform-Tabellen sind immer global
            if (str_contains($cleanName, '.')) return $name;
            if (str_starts_with($lowerName, strtolower($prefix))) return $name;
            
            return $prefix . $cleanName;
        };

        // DDL: CREATE, DROP, ALTER TABLE
        $sql = preg_replace_callback('/\b(CREATE|DROP|ALTER)\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?([`"]?)([^`"\s\(\),;\.]+)\2/i', function($m) use ($addPrefix) {
            return str_replace($m[3], $addPrefix($m[3]), $m[0]);
        }, $sql);

        // DML: INSERT, UPDATE, DELETE, TRUNCATE
        $sql = preg_replace_callback('/\b(INSERT|REPLACE|UPDATE|DELETE\s+FROM|TRUNCATE\s+TABLE)\s+(?:IGNORE\s+)?(?:INTO\s+)?([`"]?)([^`"\s\(\),;\.]+)\2/i', function($m) use ($addPrefix) {
            return str_replace($m[3], $addPrefix($m[3]), $m[0]);
        }, $sql);

        // FROM, JOIN, REFERENCES
        $sql = preg_replace_callback('/\b(FROM|JOIN|REFERENCES)\s+([`"]?)([^`"\s\(\),;\.]+)\2/i', function($m) use ($addPrefix) {
            return str_replace($m[3], $addPrefix($m[3]), $m[0]);
        }, $sql);

        // Constraints und Keys
        $sql = preg_replace_callback('/\b(CONSTRAINT|INDEX|KEY)\s+([`"]?)([^`"\s\(\),;\.]+)\2/i', function($m) use ($prefix, $reserved) {
            $name = $m[3];
            if (in_array(strtolower($name), $reserved)) return $m[0];
            if (str_starts_with(strtolower($name), strtolower($prefix))) return $m[0];
            return str_replace($name, $prefix . $name, $m[0]);
        }, $sql);

        if (!empty($placeholders)) {
            $sql = strtr($sql, $placeholders);
        }

        return $sql;
    }

    private function ensureMigrationsTable(string $prefix): void
    {
        $pdo = $this->db->getPdo();
        $migTbl = $prefix . 'migrations';

        $pdo->exec("CREATE TABLE IF NOT EXISTS `{$migTbl}` (
            `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `version`    INT NOT NULL UNIQUE,
            `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private function splitStatements(string $sql): array
    {
        $statements = [];
        $current    = '';
        $inString   = false;
        $inBacktick = false;
        $stringChar = '';
        $len        = strlen($sql);
 
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($inBacktick) { $current .= $c; if ($c === '`') $inBacktick = false; continue; }
            if ($inString) { 
                $current .= $c; 
                if ($c === '\\' && $i + 1 < $len) { $current .= $sql[++$i]; } 
                elseif ($c === $stringChar) $inString = false; 
                continue; 
            }
            if ($c === '`') { $inBacktick = true; $current .= $c; }
            elseif ($c === "'" || $c === '"') { $inString = true; $stringChar = $c; $current .= $c; }
            elseif ($c === '-' && $i + 1 < $len && $sql[$i+1] === '-') { 
                while ($i < $len && $sql[$i] !== "\n") $i++;
                continue;
            }
            elseif ($c === '#') { 
                while ($i < $len && $sql[$i] !== "\n") $i++;
                continue;
            }
            elseif ($c === ';') { 
                $stmt = trim($current); 
                if ($stmt !== '') $statements[] = $stmt; 
                $current = ''; 
            }
            else { $current .= $c; }
        }
        $stmt = trim($current); 
        if ($stmt !== '') $statements[] = $stmt;
        return $statements;
    }
}
