<?php

declare(strict_types=1);

namespace Saas\Core;

/**
 * Token-Anmeldung für die native Admin-App (Android).
 *
 * Die App sendet `Authorization: Bearer <token>` (oder `X-Admin-Token`). Ein gültiger Token füllt für DIESE Anfrage
 * die Admin-Sitzungswerte in $_SESSION (nur im Speicher, es wird keine PHP-Sitzung gestartet/gespeichert). Dadurch
 * funktionieren alle bestehenden Admin-Controller (requireAuth/requireRole) unverändert; CSRF entfällt, weil kein
 * Cookie im Spiel ist (`$_SESSION['_api']`).
 */
final class ApiAuth
{
    public static function token(): ?string
    {
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (is_string($h) && preg_match('/^Bearer\s+([A-Fa-f0-9]{64})$/', trim($h), $m)) {
            return strtolower($m[1]);
        }
        $x = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
        if (is_string($x) && preg_match('/^[A-Fa-f0-9]{64}$/', trim($x))) {
            return strtolower(trim($x));
        }
        return null;
    }

    public static function isApiRequest(): bool
    {
        return self::token() !== null;
    }

    public static function ensureTable(Database $db): void
    {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS `admin_api_tokens` (
                `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `admin_id`     INT UNSIGNED NOT NULL,
                `token_hash`   CHAR(64) NOT NULL,
                `device`       VARCHAR(120) DEFAULT NULL,
                `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_used_at` DATETIME DEFAULT NULL,
                `expires_at`   DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_token_hash` (`token_hash`),
                KEY `idx_admin` (`admin_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /** Neuen Token für einen Admin ausstellen (gibt den Klartext-Token einmalig zurück). */
    public static function issue(Database $db, int $adminId, string $device): string
    {
        self::ensureTable($db);
        $token = bin2hex(random_bytes(32));
        $db->execute(
            "INSERT INTO admin_api_tokens (admin_id, token_hash, device, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 90 DAY))",
            [$adminId, hash('sha256', $token), mb_substr($device, 0, 120)]
        );
        // Abgelaufene Tokens aufräumen
        $db->execute("DELETE FROM admin_api_tokens WHERE expires_at < NOW()");
        return $token;
    }

    public static function revoke(Database $db, string $token): void
    {
        try {
            $db->execute("DELETE FROM admin_api_tokens WHERE token_hash = ?", [hash('sha256', $token)]);
        } catch (\Throwable) {
        }
    }

    /** Wird nach dem Aufbau der Datenbank aufgerufen: authentifiziert die Anfrage per Token, falls vorhanden. */
    public static function bootstrap(Database $db): void
    {
        $token = self::token();
        if ($token === null) {
            return;
        }
        try {
            self::ensureTable($db);
            $row = $db->fetch(
                "SELECT a.id, a.name, a.email, a.role, a.is_active, t.id AS token_id, t.last_used_at
                 FROM admin_api_tokens t
                 JOIN saas_admins a ON a.id = t.admin_id
                 WHERE t.token_hash = ? AND t.expires_at > NOW()
                 LIMIT 1",
                [hash('sha256', $token)]
            );
            if (!$row || !(int)$row['is_active']) {
                return;
            }
            $_SESSION['saas_user_id'] = (int)$row['id'];
            $_SESSION['saas_user']    = (string)$row['name'];
            $_SESSION['saas_email']   = (string)$row['email'];
            $_SESSION['saas_role']    = (string)$row['role'];
            $_SESSION['_api']         = true;
            $_SESSION['_api_token']   = $token;
            if (empty($row['last_used_at']) || strtotime((string)$row['last_used_at']) < time() - 300) {
                $db->execute("UPDATE admin_api_tokens SET last_used_at = NOW() WHERE id = ?", [(int)$row['token_id']]);
            }
        } catch (\Throwable $e) {
            error_log('[ApiAuth] ' . $e->getMessage());
        }
    }
}
