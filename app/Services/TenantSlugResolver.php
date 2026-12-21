<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Application;
use App\Core\Config;
use App\Core\Database;

/**
 * Öffentliche Seiten ohne Login (app.therapano.de ist für alle Praxen gleich, keine Subdomains):
 * Die Praxis/Hundeschule wird über ihre Kennung in der URL bestimmt (Hex-Teil des DB-Präfixes,
 * gleiche Kennung wie im Anmeldelink /anmeldung/{kennung}).
 *
 * Gleiche Auflösung wie plugins/patient-intake (IntakeController::applyTenantContextFromSlug):
 *  1) SaaS-DB: tenants.db_name, letztes Segment = Kennung
 *  2) Fallback: t_*_users-Tabelle in der Tenant-DB
 * Danach wird der Präfix der (Singleton-)DB-Verbindung NUR für diesen Request umgestellt.
 */
final class TenantSlugResolver
{
    public static function isValidSlug(string $slug): bool
    {
        return (bool)preg_match('/^[0-9a-f]{4,16}$/', $slug);
    }

    /** Kennung prüfen, auflösen und die DB-Verbindung auf diese Praxis umstellen. */
    public static function apply(string $slug): bool
    {
        $slug = strtolower(trim($slug));
        if (!self::isValidSlug($slug)) {
            return false;
        }
        $container = Application::getInstance()->getContainer();
        $db        = $container->get(Database::class);

        $prefix = self::viaSaasDb($slug, $container->get(Config::class));
        if ($prefix === '') {
            $prefix = self::viaSchema($slug, $db);
        }
        if ($prefix === '') {
            return false;
        }
        try {
            $db->setPrefix($prefix);
            return true;
        } catch (\Throwable $e) {
            error_log('[TenantSlug] setPrefix: ' . $e->getMessage());
            return false;
        }
    }

    private static function viaSaasDb(string $slug, Config $config): string
    {
        try {
            $saasDb = (string)$config->get('saas_db.database', '');
            if ($saasDb === '') {
                return '';
            }
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    $config->get('saas_db.host', 'localhost'), (int)$config->get('saas_db.port', 3306), $saasDb),
                (string)$config->get('saas_db.username', ''),
                (string)$config->get('saas_db.password', ''),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
            );
            $stmt = $pdo->prepare(
                "SELECT db_name FROM tenants
                  WHERE db_name IS NOT NULL AND db_name <> ''
                    AND LOWER(SUBSTRING_INDEX(db_name, '_', -1)) = ?
                  LIMIT 1"
            );
            $stmt->execute([$slug]);
            $row = $stmt->fetch();
            return ($row && !empty($row['db_name'])) ? self::normalize((string)$row['db_name']) : '';
        } catch (\Throwable $e) {
            error_log('[TenantSlug] SaaS lookup: ' . $e->getMessage());
            return '';
        }
    }

    private static function viaSchema(string $slug, Database $db): string
    {
        try {
            $rows = $db->getPdo()->query(
                "SELECT table_name FROM information_schema.tables
                  WHERE table_schema = DATABASE() AND table_name LIKE 't\\_%\\_users'"
            )->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($rows as $table) {
                $prefix = substr((string)$table, 0, -strlen('users'));
                if (PrivacyLink::slugFromPrefix($prefix) === $slug) {
                    return $prefix;
                }
            }
        } catch (\Throwable $e) {
            error_log('[TenantSlug] schema lookup: ' . $e->getMessage());
        }
        return '';
    }

    private static function normalize(string $raw): string
    {
        $p = trim($raw);
        if (str_ends_with($p, '_users')) {
            $p = substr($p, 0, -strlen('users'));
        }
        if (!str_starts_with($p, 't_')) {
            $p = 't_' . $p;
        }
        $p = preg_replace('/_+/', '_', $p) ?? $p;
        return str_ends_with($p, '_') ? $p : $p . '_';
    }
}
