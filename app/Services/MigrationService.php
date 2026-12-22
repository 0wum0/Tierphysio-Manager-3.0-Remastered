<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

class MigrationService
{
    private const GLOBAL_TABLES = [
        'tenants',
        'plans',
        'saas_admins',
        'saas_logs',
        'failed_jobs',
        'migrations_global'
    ];

    public function __construct(
        private readonly Database $db
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    public function getCurrentVersion(): int
    {
        try {
            $result = $this->db->fetchColumn(
                "SELECT value FROM `{$this->t('settings')}` WHERE `key` = 'db_version'"
            );
            return $result !== false ? (int)$result : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function getLatestVersion(): int
    {
        $files = $this->getMigrationFiles();
        if (empty($files)) return 0;
        $last = end($files);
        preg_match('/^(\d+)/', basename($last), $m);
        return isset($m[1]) ? (int)$m[1] : 0;
    }

    public function forceSync(): array
    {
        /* SICHER (Masterplan Phase 2): früher Version auf 0 + ALLE Migrationen erneut, inkl. Daten-UPDATEs
         * (z. B. 045: Termin-Erinnerungen 60 min → 1 Tag). Jetzt: nur ausstehende Migrationen und danach
         * rein additive Ergänzung fehlender Tabellen/Spalten/Indizes. */
        $ran   = $this->runPending();
        $fixed = $this->repairSchema();
        if ($fixed > 0) {
            $ran[] = "Schema ergänzt: {$fixed} fehlende Objekte";
        }
        return $ran;
    }

    /** 'ok' | 'missing' (Kerntabellen fehlen) | 'unreachable' (DB-/Rechtefehler) */
    public function coreState(): string
    {
        $p = $this->db->getPrefix();
        if ($p === '') {
            return 'missing';
        }
        try {
            $n = (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)",
                [$p . 'users', $p . 'settings']
            );
            return $n === 2 ? 'ok' : 'missing';
        } catch (\Throwable) {
            return 'unreachable';
        }
    }

    public function getPendingMigrations(): array
    {
        $current = $this->getCurrentVersion();
        $pending = [];

        foreach ($this->getMigrationFiles() as $file) {
            preg_match('/^(\d+)/', basename($file), $m);
            $version = isset($m[1]) ? (int)$m[1] : 0;
            if ($version > $current) {
                $pending[] = [
                    'version' => $version,
                    'file'    => basename($file),
                    'path'    => $file,
                ];
            }
        }

        return $pending;
    }

    public function runPending(): array
    {
        $pending = $this->getPendingMigrations();
        $ran     = [];

        foreach ($pending as $migration) {
            $this->runMigration($migration['path']);
            $this->setVersion($migration['version']);
            $ran[] = $migration['file'];
        }

        return $ran;
    }

    private function runMigration(string $file): void
    {
        $sql = file_get_contents($file);
        $sql = $this->applyPrefixToSql($sql);

        $statements = $this->splitStatements($sql);

        foreach ($statements as $statement) {
            if (!empty($statement)) {
                try {
                    $this->db->execute($statement);
                } catch (\Throwable $e) {
                    /* Silently ignore structural-already-exists / missing-object errors
                     * so migrations are idempotent across tenants and re-runs.
                     * 1050 = Table already exists
                     * 1060 = Duplicate column name
                     * 1061 = Duplicate key name
                     * 1072 = Key column doesn't exist (ADD INDEX on absent column)
                     * 1091 = Can't DROP key; check that it exists
                     * 1146 = Table doesn't exist (ALTER on absent table)
                     * 1215 = Cannot add foreign key constraint
                     */
                    $errno = 0;
                    if ($e instanceof \PDOException && isset($e->errorInfo[1])) {
                        $errno = (int)$e->errorInfo[1];
                    }
                    if (!in_array($errno, [1050, 1060, 1061, 1062, 1072, 1091, 1146, 1215], true)) {
                        /* 1054 (Unknown column) in idempotenten INSERTs tolerieren:
                         * Altbestand-Tenants haben manchmal schlankere Schemas;
                         * Self-Healing-Migrationen (INSERT IGNORE ...) sollen
                         * nicht die ganze Migration zum Scheitern bringen. */
                        if ($errno === 1054 && preg_match('/^\s*INSERT\s+IGNORE\b/i', $statement)) {
                            error_log('[MigrationService] tolerating 1054 on INSERT IGNORE: ' . $e->getMessage());
                            continue;
                        }
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * Robuster SQL-Statement-Splitter.
     *
     * Ersetzt das bisherige explode-basierte Splitting, das Semikola in
     * Kommentaren und String-Literalen zerriss. Der Splitter versteht:
     *   - Line-Comments mit -- oder #
     *   - Block-Comments (SQL-Style)
     *   - Single-/Double-Quoted-Strings (inkl. Escape-Sequenzen)
     *   - Backtick-Identifier
     *
     * @return array<int, string>
     */
    private function splitStatements(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $len        = strlen($sql);
        $state      = 'normal';
        $i          = 0;

        while ($i < $len) {
            $ch   = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            switch ($state) {
                case 'normal':
                    /* Line-Comment -- … oder # … */
                    if (($ch === '-' && $next === '-') || $ch === '#') {
                        $state = 'lc';
                        $i += ($ch === '#') ? 1 : 2;
                        break;
                    }
                    /* Block-Comment Anfang (SQL-Style) */
                    if ($ch === '/' && $next === '*') {
                        $state = 'bc';
                        $i += 2;
                        break;
                    }
                    /* String-Literale: Semikola DARIN sind keine Statement-Grenzen */
                    if ($ch === "'" || $ch === '"') {
                        $state    = ($ch === "'") ? 'sq' : 'dq';
                        $buffer  .= $ch;
                        $i++;
                        break;
                    }
                    /* Backtick-Identifier — enthält eigentlich nie ';', aber sicher ist sicher */
                    if ($ch === '`') {
                        $state   = 'bt';
                        $buffer .= $ch;
                        $i++;
                        break;
                    }
                    /* Statement-Ende */
                    if ($ch === ';') {
                        $trimmed = trim($buffer);
                        if ($trimmed !== '') {
                            $statements[] = $trimmed;
                        }
                        $buffer = '';
                        $i++;
                        break;
                    }
                    $buffer .= $ch;
                    $i++;
                    break;

                case 'lc':
                    /* Line-Comment endet am nächsten \n */
                    if ($ch === "\n") {
                        $state   = 'normal';
                        $buffer .= ' '; // Whitespace erhalten, Tokens trennen
                    }
                    $i++;
                    break;

                case 'bc':
                    if ($ch === '*' && $next === '/') {
                        $state   = 'normal';
                        $buffer .= ' ';
                        $i += 2;
                        break;
                    }
                    $i++;
                    break;

                case 'sq':
                case 'dq':
                    $buffer .= $ch;
                    $quote   = ($state === 'sq') ? "'" : '"';
                    /* Backslash-Escape (MySQL-Default) */
                    if ($ch === '\\' && $next !== '') {
                        $buffer .= $next;
                        $i += 2;
                        break;
                    }
                    /* Verdoppeltes Anführungszeichen = Escape */
                    if ($ch === $quote && $next === $quote) {
                        $buffer .= $next;
                        $i += 2;
                        break;
                    }
                    if ($ch === $quote) {
                        $state = 'normal';
                    }
                    $i++;
                    break;

                case 'bt':
                    $buffer .= $ch;
                    if ($ch === '`') {
                        $state = 'normal';
                    }
                    $i++;
                    break;
            }
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }

    /**
     * Ersetzt in einem SQL-String Tabellennamen mit dem Tenant-Prefix.
     * Schützt globale Tabellen vor dem Prefixing.
     */
    private function applyPrefixToSql(string $sql): string
    {
        $prefix = $this->db->prefix('');
        if ($prefix === '') {
            return $sql;
        }

        /* 1. Constraint-Namen prefixen: CONSTRAINT `fk_xyz` → CONSTRAINT `{prefix}fk_xyz` */
        $sql = preg_replace_callback(
            '/\bCONSTRAINT\s+`([^`]+)`/i',
            fn($m) => 'CONSTRAINT `' . $prefix . $m[1] . '`',
            $sql
        );

        $addPrefix = function($name) use ($prefix) {
            // Check if it's a global table - if so, don't prefix
            if (in_array(strtolower($name), self::GLOBAL_TABLES)) {
                return $name;
            }
            return str_starts_with($name, $prefix) ? $name : $prefix . $name;
        };

        // 2. Prefix DDL/DML statements
        // CREATE TABLE / DROP TABLE
        $sql = preg_replace_callback('/\b(CREATE|DROP)\s+TABLE\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?`([^`]+)`/i', fn($m) => str_replace('`'.$m[2].'`', '`'.$addPrefix($m[2]).'`', $m[0]), $sql);
        
        // INSERT INTO / REPLACE INTO
        $sql = preg_replace_callback('/\b(INSERT|REPLACE)\s+(?:IGNORE\s+)?INTO\s+`([^`]+)`/i', fn($m) => str_replace('`'.$m[2].'`', '`'.$addPrefix($m[2]).'`', $m[0]), $sql);
        
        // UPDATE — MUSS `SET` nach der Tabelle haben, sonst greift es auch
        // in `ON DUPLICATE KEY UPDATE `value` = ...` und präfixt die Spalte
        // (Bug → SQLSTATE 42S22 „Unknown column t_xxx_value").
        $sql = preg_replace_callback(
            '/\bUPDATE\s+`([^`]+)`(\s+SET\b)/i',
            fn($m) => 'UPDATE `' . $addPrefix($m[1]) . '`' . $m[2],
            $sql
        );
        
        // DELETE FROM / TRUNCATE TABLE
        $sql = preg_replace_callback('/\bDELETE\s+FROM\s+`([^`]+)`/i', fn($m) => str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]), $sql);
        $sql = preg_replace_callback('/\bTRUNCATE\s+TABLE\s+`([^`]+)`/i', fn($m) => str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]), $sql);
        
        // ALTER TABLE
        $sql = preg_replace_callback('/\bALTER\s+TABLE\s+`([^`]+)`/i', fn($m) => str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]), $sql);
        
        // JOIN / FROM patterns
        $sql = preg_replace_callback('/\b(FROM|JOIN)\s+`([^`]+)`/i', function($m) use ($addPrefix) {
            return $m[1] . ' `' . $addPrefix($m[2]) . '`';
        }, $sql);

        // REFERENCES
        $sql = preg_replace_callback('/\bREFERENCES\s+`([^`]+)`/i', fn($m) => str_replace('`'.$m[1].'`', '`'.$addPrefix($m[1]).'`', $m[0]), $sql);

        return $sql;
    }

    /**
     * Reine Schema-Selbstheilung (nur ergänzend, verändert keine Daten).
     *
     * Geht ALLE Kern-Migrationen durch, unabhängig von db_version, und führt
     * nur aus:
     *   - CREATE TABLE (fehlende Tabellen anlegen)
     *   - ALTER TABLE … ADD … (fehlende Spalten/Indizes), Klausel für Klausel
     * Kein UPDATE/DELETE/INSERT/MODIFY/DROP → bestehende Daten bleiben unberührt.
     * Fehler einzelner Klauseln werden ignoriert (best effort).
     *
     * @return int Anzahl erfolgreich ausgeführter (also wirklich fehlender) Änderungen
     */
    public function repairSchema(): int
    {
        if ($this->db->getPrefix() === '') {
            return 0;
        }
        /* Keine leere Ersatzdatenbank: fehlen die Kerntabellen eines Mandanten, wird nichts angelegt. */
        if ($this->coreState() !== 'ok') {
            error_log('[MigrationService] repairSchema verweigert: Kerntabellen fehlen/nicht erreichbar für ' . $this->db->getPrefix());
            return 0;
        }
        $lock = 'tp_schema_' . substr(md5($this->db->getPrefix()), 0, 24);
        try {
            if ((int)$this->db->fetchColumn("SELECT GET_LOCK(?, 5)", [$lock]) !== 1) {
                return 0; // läuft bereits in einem anderen Prozess
            }
        } catch (\Throwable) {
            return 0;
        }
        try {
            return $this->repairSchemaLocked();
        } finally {
            try { $this->db->fetchColumn("SELECT RELEASE_LOCK(?)", [$lock]); } catch (\Throwable) {}
        }
    }

    private function repairSchemaLocked(): int
    {
        $before  = $this->schemaFingerprint();
        $applied = 0;
        /* Basis-Schema neuer Tenants (Stand 023) + alle Migrationen */
        $files = $this->getMigrationFiles();
        $base  = dirname(MIGRATIONS_PATH) . '/saas-platform/provisioning/tenant_schema.sql';
        if (is_file($base)) {
            array_unshift($files, $base);
        }
        foreach ($files as $file) {
            $sql = $this->applyPrefixToSql((string)file_get_contents($file));
            foreach ($this->splitStatements($sql) as $stmt) {
                $stmt = trim((string)$stmt);
                if ($stmt === '') {
                    continue;
                }
                /* Nur Tabellen dieses Tenants anfassen (keine globalen Tabellen) */
                if (preg_match('/^(?:CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE)\s+`?([\w]+)`?/i', $stmt, $tm)
                    && !str_starts_with($tm[1], $this->db->getPrefix())
                ) {
                    continue;
                }
                if (preg_match('/^CREATE\s+TABLE\b/i', $stmt)) {
                    if (!preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/i', $stmt)) {
                        $stmt = preg_replace('/^CREATE\s+TABLE\b/i', 'CREATE TABLE IF NOT EXISTS', $stmt);
                    }
                    $applied += $this->tryRepair($stmt);
                    /* Tabelle bestand schon: im CREATE definierte, aber fehlende Spalten ergänzen */
                    if ($cc = $this->columnClausesFromCreate($stmt)) {
                        foreach ($cc[1] as $clause) {
                            $applied += $this->tryRepair("ALTER TABLE {$cc[0]} {$clause}");
                        }
                    }
                    continue;
                }
                if (!preg_match('/^ALTER\s+TABLE\s+(`[^`]+`|\S+)\s+(.*)$/is', $stmt, $m)) {
                    continue;
                }
                $table = $m[1];
                foreach ($this->splitTopLevel($m[2]) as $clause) {
                    $clause = trim($clause);
                    if (!preg_match('/^ADD\b/i', $clause)) {
                        continue; // MODIFY/CHANGE/DROP/RENAME niemals automatisch
                    }
                    if (preg_match('/^ADD\s+(CONSTRAINT|FOREIGN\s+KEY)\b/i', $clause)) {
                        continue; // Fremdschlüssel nie nachträglich (ändern Lösch-Verhalten)
                    }
                    $one = "ALTER TABLE {$table} {$clause}";
                    $ok  = $this->tryRepair($one);
                    if ($ok === 0 && preg_match('/\s+(AFTER\s+`?[\w]+`?|FIRST)\s*$/i', $clause)) {
                        /* Bezugsspalte fehlt evtl. → ohne Positionsangabe erneut */
                        $ok = $this->tryRepair(preg_replace('/\s+(AFTER\s+`?[\w]+`?|FIRST)\s*$/i', '', $one));
                    }
                    $applied += $ok;
                }
            }
        }
        /* Tatsächlich ergänzte Objekte (IF NOT EXISTS meldet sonst "Erfolg") */
        $after = $this->schemaFingerprint();
        return ($before >= 0 && $after >= 0) ? max(0, $after - $before) : $applied;
    }

    /** Anzahl Tabellen + Spalten + Indizes dieses Tenants (-1 bei Fehler). */
    private function schemaFingerprint(): int
    {
        try {
            $like = str_replace('_', '\\_', $this->db->getPrefix()) . '%';
            $n = 0;
            foreach (['tables', 'columns', 'statistics'] as $view) {
                $n += (int)$this->db->fetchColumn(
                    "SELECT COUNT(*) FROM information_schema.{$view}
                     WHERE table_schema = DATABASE() AND table_name LIKE ?",
                    [$like]
                );
            }
            return $n;
        } catch (\Throwable) {
            return -1;
        }
    }

    /** 1 = ausgeführt (hat etwas ergänzt), 0 = existierte schon / Fehler. */
    private function tryRepair(string $sql): int
    {
        try {
            $this->db->execute($sql);
            return 1;
        } catch (\Throwable $e) {
            $errno = ($e instanceof \PDOException && isset($e->errorInfo[1])) ? (int)$e->errorInfo[1] : 0;
            if (!in_array($errno, [1050, 1060, 1061, 1062, 1068, 1072, 1091, 1146, 1215, 1005, 1826], true)) {
                error_log('[MigrationService] repairSchema: ' . $e->getMessage());
            }
            return 0;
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
        $parts = [];
        $buf   = '';
        $depth = 0;
        $quote = '';
        $len   = strlen($s);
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

    private function setVersion(int $version): void
    {
        $this->db->execute(
            "INSERT INTO `{$this->t('settings')}` (`key`, value) VALUES ('db_version', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)",
            [(string)$version]
        );
    }

    private function getMigrationFiles(): array
    {
        $files = glob(MIGRATIONS_PATH . '/*.sql');
        if (!$files) return [];
        sort($files);
        return $files;
    }
}
