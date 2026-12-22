<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;

/**
 * Schreibt reaktive Schema-Reparaturen der Praxis-App ins zentrale Protokoll der SaaS-DB
 * (Tabelle schema_repair_log, gleiche Struktur wie Saas\Services\SchemaRepairLog).
 * Best effort: ein Fehler hier darf nie eine Anfrage abbrechen. Keine Patientendaten, keine Zugangsdaten.
 */
final class SchemaRepairLog
{
    public static function write(Config $config, string $prefix, string $action, string $status, array $extra = []): void
    {
        try {
            $saasDb = (string)$config->get('saas_db.database', '');
            if ($saasDb === '') {
                return;
            }
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    $config->get('saas_db.host', 'localhost'), (int)$config->get('saas_db.port', 3306), $saasDb),
                $config->get('saas_db.username'),
                $config->get('saas_db.password'),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => 2]
            );
            $pdo->exec("CREATE TABLE IF NOT EXISTS schema_repair_log (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $msg = (string)($extra['message'] ?? '');
            $msg = preg_replace("/(Duplicate entry|Incorrect \\w+ value:?)\\s+'[^']*'/i", '$1 \'…\'', $msg) ?? $msg;
            $pdo->prepare("INSERT INTO schema_repair_log (tenant_prefix, source, action, status, error_code, fixed_count, message, actor)
                           VALUES (?, 'app', ?, ?, ?, ?, ?, ?)")
                ->execute([
                    mb_substr($prefix, 0, 64), mb_substr($action, 0, 30), mb_substr($status, 0, 20),
                    isset($extra['code']) ? (int)$extra['code'] : null, (int)($extra['fixed'] ?? 0),
                    mb_substr(trim($msg), 0, 500), isset($extra['actor']) ? mb_substr((string)$extra['actor'], 0, 190) : null,
                ]);
        } catch (\Throwable $e) {
            error_log('[SchemaRepairLog] ' . $e->getMessage());
        }
    }
}
