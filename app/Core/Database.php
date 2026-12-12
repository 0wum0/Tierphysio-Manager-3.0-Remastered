<?php

declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

class Database
{
    private PDO $pdo;
    private Config $config;
    private string $tablePrefix = '';

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->connect();
    }

    public function setPrefix(string $prefix): void
    {
        $this->tablePrefix = $prefix;
    }

    public function getPrefix(): string
    {
        return $this->tablePrefix;
    }

    public function prefix(string $table): string
    {
        return $this->tablePrefix . $table;
    }

    /**
     * Returns the tenant-specific storage base path.
     * If a table prefix is set (e.g. "t_abc123_"), the storage is isolated under
     * STORAGE_PATH/tenants/{prefix_without_trailing_underscore}/
     * Falls back to plain STORAGE_PATH when no prefix is set (single-tenant / dev).
     */
    public function storagePath(string $subPath = ''): string
    {
        $base = defined('STORAGE_PATH') ? STORAGE_PATH : (dirname(__DIR__, 2) . '/storage');

        if ($this->tablePrefix !== '') {
            /* Strip trailing underscore: "t_abc123_" → "t_abc123" */
            $slug = rtrim($this->tablePrefix, '_');
            $base = $base . '/tenants/' . $slug;

            /* Auto-recreate the base tenant directory if it was deleted externally.
             * Individual sub-directories (patients/, uploads/, …) are created by
             * the respective upload handlers via mkdir($path, 0755, true).
             * This single @mkdir here ensures the root is always present so that
             * the recursive mkdir in upload handlers cannot fail due to a missing
             * parent directory on a tenant whose storage was wiped externally. */
            if (!is_dir($base)) {
                @mkdir($base, 0755, true);
            }
        }

        if ($subPath !== '') {
            return $base . '/' . ltrim($subPath, '/');
        }

        return $base;
    }

    private function connect(): void
    {
        $host     = $this->config->get('db.host');
        $port     = $this->config->get('db.port');
        $database = $this->config->get('db.database');
        $username = $this->config->get('db.username');
        $password = $this->config->get('db.password');

        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $options[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
        }
        if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci";
        }

        try {
            $this->pdo = new PDO($dsn, $username, $password, $options);
            if (!defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
                $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
            /* MySQL NOW() muss dieselbe Zeitzone wie PHP (Europe/Berlin, siehe
             * Application::run()) verwenden. Termin-Zeiten (start_at) werden als
             * naive Berlin-Wandzeit gespeichert; ohne diese Angleichung läuft
             * MySQLs NOW() auf vielen Hosting-Umgebungen in UTC/Server-Default,
             * wodurch jeder NOW()-Vergleich (Termin-Erinnerungen, "Termin in
             * Kürze"-Benachrichtigungen) um 1-2h driftet — abhängig von
             * Sommer-/Winterzeit. Sichtbares Symptom: bereits vergangene
             * Termine werden nach Login noch als "in Kürze" angezeigt. */
            $this->pdo->exec("SET time_zone = '" . self::mysqlTimezoneOffset() . "'");
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage());
        }
    }

    /**
     * Aktueller UTC-Offset von Europe/Berlin als '+02:00' / '+01:00', DST-sicher
     * berechnet. Named Timezones ('Europe/Berlin' direkt in SET time_zone) setzen
     * geladene MySQL-Zonentabellen voraus, die auf Shared-Hosting oft fehlen —
     * der numerische Offset funktioniert immer, ohne Server-Konfiguration.
     */
    private static function mysqlTimezoneOffset(): string
    {
        $tz     = new \DateTimeZone('Europe/Berlin');
        $offset = $tz->getOffset(new \DateTime('now', new \DateTimeZone('UTC')));
        $sign   = $offset >= 0 ? '+' : '-';
        $offset = abs($offset);
        return sprintf('%s%02d:%02d', $sign, intdiv($offset, 3600), intdiv($offset % 3600, 60));
    }

    public static function createFromCredentials(string $host, int $port, string $database, string $username, string $password): PDO
    {
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];
        if (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $options[PDO::MYSQL_ATTR_USE_BUFFERED_QUERY] = true;
        }

        // Connect directly to the existing database.
        // On shared hosting (Hostinger etc.) CREATE DATABASE is not permitted;
        // the database must already exist and be created via the hosting panel.
        $dsn = "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
        $pdo = new PDO($dsn, $username, $password, $options);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

        return $pdo;
    }

    /** Explizit vergebene ID der letzten selbstgeheilten INSERT-Anweisung (sonst null). */
    private ?int $healedInsertId = null;

    public function query(string $sql, array $params = []): PDOStatement
    {
        $this->healedInsertId = null;
        $stmt = $this->pdo->prepare($sql);
        try {
            $stmt->execute($params);
        } catch (\PDOException $e) {
            $healed = $this->healMissingAutoIncrement($sql, $params, $e);
            if ($healed === null) { throw $e; }
            return $healed;
        }
        return $stmt;
    }

    /**
     * SELF-HEAL: Tabelle ohne AUTO_INCREMENT auf `id` (z. B. nach einer Wiederherstellung
     * aus einem Dump). Erkennt „Duplicate entry '0' for key PRIMARY“ (1062) bzw.
     * „Field 'id' doesn't have a default value“ (1364) bei einem einzeiligen INSERT ohne id
     * und repariert sofort, damit die Aktion des Nutzers gleich klappt:
     *  - keine Zeile mit id=0 und keine offene Transaktion → AUTO_INCREMENT ergänzen
     *    (reine Strukturänderung, Daten bleiben unverändert) und INSERT wiederholen;
     *  - sonst → INSERT mit expliziter id = MAX(id)+1 wiederholen.
     * Bestehende Zeilen werden nie geändert oder gelöscht. Gibt null zurück, wenn der Fehler
     * nicht dieser Fall ist (dann wird die ursprüngliche Ausnahme geworfen).
     */
    private function healMissingAutoIncrement(string $sql, array $params, \PDOException $e): ?PDOStatement
    {
        $code = (int)($e->errorInfo[1] ?? 0);
        $msg  = $e->getMessage();
        $isZeroDup  = $code === 1062 && preg_match("/Duplicate entry '0' for key '([\\w]+\\.)?PRIMARY'/i", $msg);
        $isNoDefault = $code === 1364 && stripos($msg, "Field 'id'") !== false;
        if (!$isZeroDup && !$isNoDefault) { return null; }

        if (!preg_match('/^\\s*INSERT\\s+(IGNORE\\s+)?INTO\\s+`?([A-Za-z0-9_]+)`?\\s*\\(([^)]*)\\)\\s*VALUES\\s*\\((.*)\\)\\s*;?\\s*$/is', $sql, $m)) {
            return null;
        }
        [, $ignore, $table, $colList, $valList] = $m;
        $cols = array_map(fn($c) => strtolower(trim($c, " `\t\n\r")), explode(',', $colList));
        if (in_array('id', $cols, true) || preg_match('/\\)\\s*,\\s*\\(/', $valList)) { return null; }

        try {
            $col = $this->pdo->query('SHOW COLUMNS FROM `' . $table . "` WHERE Field = 'id'")->fetch(PDO::FETCH_ASSOC);
            if (!$col || stripos((string)($col['Extra'] ?? ''), 'auto_increment') !== false) { return null; }
            if (!preg_match('/int/i', (string)$col['Type'])) { return null; }

            $hasZero = (bool)$this->pdo->query('SELECT 1 FROM `' . $table . '` WHERE id = 0 LIMIT 1')->fetchColumn();
            if (!$hasZero && !$this->pdo->inTransaction()) {
                $altered = false;
                try {
                    $this->pdo->exec('ALTER TABLE `' . $table . '` MODIFY `id` ' . $col['Type'] . ' NOT NULL AUTO_INCREMENT');
                    $altered = true;
                    error_log('[DB-Self-Heal] AUTO_INCREMENT für ' . $table . ' ergänzt');
                } catch (\Throwable $alterError) {
                    // z. B. id wird von Fremdschlüsseln referenziert → explizite ID unten
                    error_log('[DB-Self-Heal] ALTER ' . $table . ' nicht möglich: ' . $alterError->getMessage());
                }
                if ($altered) {
                    $stmt = $this->pdo->prepare($sql);
                    $stmt->execute($params);
                    return $stmt;
                }
            }

            $next  = (int)$this->pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM `' . $table . '`')->fetchColumn();
            $named = $params !== [] && !array_is_list($params);
            $ph    = $named ? ':__heal_id' : '?';
            $sql2  = 'INSERT ' . ($ignore ? 'IGNORE ' : '') . 'INTO `' . $table . '` (`id`, ' . $colList . ') VALUES (' . $ph . ', ' . $valList . ')';
            $params2 = $named ? ([':__heal_id' => $next] + $params) : array_merge([$next], $params);
            $stmt = $this->pdo->prepare($sql2);
            $stmt->execute($params2);
            $this->healedInsertId = $next;
            error_log('[DB-Self-Heal] ' . $table . ' ohne AUTO_INCREMENT (Zeile id=0 vorhanden) – neue Zeile mit id ' . $next);
            return $stmt;
        } catch (\Throwable $healError) {
            error_log('[DB-Self-Heal] ' . $table . ' fehlgeschlagen: ' . $healError->getMessage());
            return null;
        }
    }

    public function fetch(string $sql, array $params = []): array|false
    {
        $stmt   = $this->query($sql, $params);
        $result = $stmt->fetch();
        $stmt->closeCursor();
        return $result;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt   = $this->query($sql, $params);
        $result = $stmt->fetchAll();
        $stmt->closeCursor();
        return $result;
    }

    public function fetchColumn(string $sql, array $params = []): mixed
    {
        $stmt   = $this->query($sql, $params);
        $result = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $result;
    }

    public function execute(string $sql, array $params = []): int
    {
        $stmt  = $this->query($sql, $params);
        $count = $stmt->rowCount();
        $stmt->closeCursor();
        return $count;
    }

    public function insert(string $sql, array $params = []): string
    {
        $stmt = $this->query($sql, $params);
        $id   = $this->healedInsertId !== null ? (string)$this->healedInsertId : $this->pdo->lastInsertId();
        $stmt->closeCursor();

        // Fallback: some MySQL/PDO configs on shared hosting return "0"
        // Use SELECT LAST_INSERT_ID() directly over the same connection
        if ($id === '0' || $id === '' || $id === false) {
            try {
                $s  = $this->pdo->query('SELECT LAST_INSERT_ID()');
                $id = (string)$s->fetchColumn();
                $s->closeCursor();
            } catch (\Throwable) {}
        }

        return (string)$id;
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
    }

    public function commit(): void
    {
        $this->pdo->commit();
    }

    public function rollback(): void
    {
        $this->pdo->rollBack();
    }

    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function tableExists(string $table): bool
    {
        try {
            $result = $this->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?",
                [$table]
            );
            return (int)$result > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    public function lastInsertId(): string
    {
        if ($this->healedInsertId !== null) { return (string)$this->healedInsertId; }
        return $this->pdo->lastInsertId();
    }

    /* ══════════════════════════════════════════════════════
       SELF-HEAL / SAFE METHODS
       Resilient Wrapper — werfen keine Exceptions, loggen via error_log.
       Verwenden für Hintergrund-/Nicht-kritische Reads.
    ══════════════════════════════════════════════════════ */

    public function safeFetch(string $sql, array $params = []): ?array
    {
        try {
            $res = $this->fetch($sql, $params);
            return $res === false ? null : $res;
        } catch (\Throwable $e) {
            error_log('[DB safeFetch] ' . $e->getMessage());
            return null;
        }
    }

    public function safeFetchAll(string $sql, array $params = []): array
    {
        try {
            return $this->fetchAll($sql, $params);
        } catch (\Throwable $e) {
            error_log('[DB safeFetchAll] ' . $e->getMessage());
            return [];
        }
    }

    public function safeFetchColumn(string $sql, array $params = []): mixed
    {
        try {
            return $this->fetchColumn($sql, $params);
        } catch (\Throwable $e) {
            error_log('[DB safeFetchColumn] ' . $e->getMessage());
            return null;
        }
    }

    public function safeExecute(string $sql, array $params = []): int|false
    {
        try {
            return $this->execute($sql, $params);
        } catch (\Throwable $e) {
            error_log('[DB safeExecute] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Prüft ob eine Spalte (ohne Prefix-Auflösung) in einer vollqualifizierten Tabelle existiert.
     * Parameter: schon aufgelöster Tabellenname (inkl. Prefix).
     */
    public function columnExists(string $fullTableName, string $column): bool
    {
        try {
            $res = $this->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?",
                [$fullTableName, $column]
            );
            return (int)$res > 0;
        } catch (\Throwable $e) {
            error_log('[DB columnExists] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fügt eine Spalte idempotent hinzu (Migration Self-Heal).
     * $columnDefinition muss gültige MySQL-Syntax sein, z.B. "TEXT NULL".
     */
    public function ensureColumn(string $fullTableName, string $column, string $columnDefinition): bool
    {
        if ($this->columnExists($fullTableName, $column)) {
            return true;
        }
        try {
            $this->execute("ALTER TABLE `{$fullTableName}` ADD COLUMN `{$column}` {$columnDefinition}");
            return true;
        } catch (\Throwable $e) {
            error_log('[DB ensureColumn] ' . $e->getMessage());
            return false;
        }
    }
}
