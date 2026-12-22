<?php

declare(strict_types=1);

namespace Saas\Services;

use Saas\Core\Database;

/**
 * Zentrales Protokoll aller Schema-Reparaturen und Migrationsläufe (Masterplan Phase 2).
 *
 * Gleiche Tabelle wird von der Praxis-App (reaktive Selbstheilung) beschrieben, siehe
 * App\Services\SchemaRepairLog. Es werden nur technische Angaben gespeichert (Präfix,
 * Fehlercode, Anzahl ergänzter Objekte, gekürzte Fehlermeldung ohne Werte) — keine Patientendaten,
 * keine Zugangsdaten.
 */
final class SchemaRepairLog
{
    public const DDL = "CREATE TABLE IF NOT EXISTS schema_repair_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_prefix VARCHAR(64) NOT NULL,
        source VARCHAR(20) NOT NULL,
        action VARCHAR(30) NOT NULL,
        status VARCHAR(20) NOT NULL,
        error_code INT NULL,
        fixed_count INT NOT NULL DEFAULT 0,
        version_from INT NULL,
        version_to INT NULL,
        message VARCHAR(500) NULL,
        actor VARCHAR(190) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_srl_prefix (tenant_prefix, id),
        KEY idx_srl_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    private static bool $ready = false;

    public function __construct(private readonly Database $db) {}

    public function write(string $prefix, string $source, string $action, string $status, array $extra = []): void
    {
        try {
            if (!self::$ready) {
                $this->db->exec(self::DDL);
                self::$ready = true;
            }
            $this->db->execute(
                "INSERT INTO schema_repair_log (tenant_prefix, source, action, status, error_code, fixed_count, version_from, version_to, message, actor)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    mb_substr($prefix, 0, 64), mb_substr($source, 0, 20), mb_substr($action, 0, 30), mb_substr($status, 0, 20),
                    isset($extra['code']) ? (int)$extra['code'] : null,
                    (int)($extra['fixed'] ?? 0),
                    isset($extra['from']) ? (int)$extra['from'] : null,
                    isset($extra['to']) ? (int)$extra['to'] : null,
                    self::clean((string)($extra['message'] ?? '')),
                    isset($extra['actor']) ? mb_substr((string)$extra['actor'], 0, 190) : null,
                ]
            );
        } catch (\Throwable $e) {
            error_log('[SchemaRepairLog] ' . $e->getMessage());
        }
    }

    /** @return array<string, array<string,mixed>> letzter Eintrag je Präfix */
    public function lastByPrefix(): array
    {
        try {
            $this->db->exec(self::DDL);
            $rows = $this->db->fetchAll(
                "SELECT l.* FROM schema_repair_log l
                   JOIN (SELECT tenant_prefix, MAX(id) AS mid FROM schema_repair_log GROUP BY tenant_prefix) m ON m.mid = l.id"
            );
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) { $out[$r['tenant_prefix']] = $r; }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 50): array
    {
        try {
            $this->db->exec(self::DDL);
            return $this->db->fetchAll("SELECT * FROM schema_repair_log ORDER BY id DESC LIMIT " . max(1, min(500, $limit)));
        } catch (\Throwable) {
            return [];
        }
    }

    /** Entfernt Werte in Anführungszeichen hinter "for key"/"value" u. ä. und kürzt. */
    public static function clean(string $msg): string
    {
        $msg = preg_replace("/(Duplicate entry|Incorrect \\w+ value:?)\\s+'[^']*'/i", '$1 \'…\'', $msg) ?? $msg;
        $msg = preg_replace('/(password|passwort|pwd)\\S*/i', '***', $msg) ?? $msg;
        return mb_substr(trim($msg), 0, 500);
    }
}
