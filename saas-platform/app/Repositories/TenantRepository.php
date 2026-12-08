<?php

declare(strict_types=1);

namespace Saas\Repositories;

use Saas\Core\Database;

class TenantRepository
{
    public function __construct(private Database $db) {}

    public function all(int $limit = 100, int $offset = 0): array
    {
        /* Self-Healing: erweiterter Query mit Subscription-Join.
         * Fällt auf einfachen Query zurück wenn Spalten aus Migration 001/003 fehlen. */
        try {
            return $this->db->fetchAll(
                "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug,
                        s.status AS sub_status, s.grandfathered_price, s.grandfathered_reason,
                        s.trial_ends_at AS sub_trial_ends_at, s.next_billing
                 FROM tenants t
                 LEFT JOIN plans p ON p.id = t.plan_id
                 LEFT JOIN subscriptions s ON s.tenant_id = t.id
                     AND s.id = (SELECT id FROM subscriptions WHERE tenant_id = t.id ORDER BY created_at DESC LIMIT 1)
                 ORDER BY t.created_at DESC
                 LIMIT ? OFFSET ?",
                [$limit, $offset]
            );
        } catch (\Throwable) {
            /* Fallback: einfacher Query ohne neue Spalten */
            return $this->db->fetchAll(
                "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug
                 FROM tenants t
                 LEFT JOIN plans p ON p.id = t.plan_id
                 ORDER BY t.created_at DESC
                 LIMIT ? OFFSET ?",
                [$limit, $offset]
            );
        }
    }

    public function countFounders(): int
    {
        try {
            return (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM tenants WHERE is_founder = 1"
            );
        } catch (\Throwable) {
            return 0; // Spalte noch nicht migriert
        }
    }

    public function setFounder(int $id, bool $isFounder, float $price = 39.0): void
    {
        try {
            $this->db->execute(
                "UPDATE tenants SET is_founder = ?, founder_since = ? WHERE id = ?",
                [$isFounder ? 1 : 0, $isFounder ? date('Y-m-d H:i:s') : null, $id]
            );
        } catch (\Throwable $e) {
            /* Spalten is_founder/founder_since fehlen — Migration 003 ausstehend */
            error_log('[TenantRepository] setFounder failed (migration pending?): ' . $e->getMessage());
            throw new \RuntimeException(
                'Founder-Status konnte nicht gesetzt werden. Bitte Migration 003 ausführen.',
                0, $e
            );
        }
    }

    public function count(): int
    {
        return (int)$this->db->fetchColumn("SELECT COUNT(*) FROM tenants");
    }

    public function countByStatus(string $status): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tenants WHERE status = ?", [$status]
        );
    }

    public function find(int $id): array|false
    {
        return $this->db->fetch(
            "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug,
                    p.features AS plan_features, p.max_users
             FROM tenants t
             LEFT JOIN plans p ON p.id = t.plan_id
             WHERE t.id = ?",
            [$id]
        );
    }

    public function findByUuid(string $uuid): array|false
    {
        return $this->db->fetch(
            "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug,
                    p.features AS plan_features, p.max_users
             FROM tenants t
             LEFT JOIN plans p ON p.id = t.plan_id
             WHERE t.uuid = ?",
            [$uuid]
        );
    }

    public function findByEmail(string $email): array|false
    {
        return $this->db->fetch(
            "SELECT * FROM tenants WHERE email = ?", [$email]
        );
    }

    public function findByTid(string $tid): array|false
    {
        return $this->db->fetch(
            "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug,
                    p.features AS plan_features, p.max_users
             FROM tenants t
             LEFT JOIN plans p ON p.id = t.plan_id
             WHERE t.tid = ?",
            [$tid]
        );
    }

    public function findByEmailForAuth(string $email): array|false
    {
        return $this->db->fetch(
            "SELECT * FROM tenants WHERE email = ? AND status IN ('active','trial')",
            [$email]
        );
    }

    public function updateLastLogin(int $id): void
    {
        $this->db->execute(
            "UPDATE tenants SET last_login_at = NOW() WHERE id = ?",
            [$id]
        );
    }

    public function setPasswordResetToken(int $id, string $token, string $expiresAt): void
    {
        $this->db->execute(
            "UPDATE tenants SET reset_token = ?, reset_token_expires_at = ? WHERE id = ?",
            [$token, $expiresAt, $id]
        );
    }

    public function findByResetToken(string $token): array|false
    {
        return $this->db->fetch(
            "SELECT * FROM tenants WHERE reset_token = ? AND reset_token_expires_at > NOW()",
            [$token]
        );
    }

    public function clearResetToken(int $id, string $newPasswordHash): void
    {
        $this->db->execute(
            "UPDATE tenants SET password_hash = ?, reset_token = NULL, reset_token_expires_at = NULL WHERE id = ?",
            [$newPasswordHash, $id]
        );
        // Passwort auch in den App-Tabellen des Tenants synchronisieren,
        // damit app.therapano.de und therapano.de dieselben Zugangsdaten nutzen.
        $tenant = $this->find($id);
        if ($tenant && !empty($tenant['db_name'])) {
            $this->syncAppUserPassword($tenant['db_name'], $tenant['email'], $newPasswordHash);
        }
    }

    /**
     * Synchronisiert das Passwort in die prefixed App-Tabelle des Tenants.
     * Wird nach Portal-Passwortänderungen aufgerufen damit app.therapano.de
     * und therapano.de dieselben Zugangsdaten haben.
     */
    public function syncAppUserPassword(string $tablePrefix, string $email, string $passwordHash): void
    {
        try {
            $this->db->execute(
                "UPDATE `{$tablePrefix}users` SET `password` = ? WHERE `email` = ?",
                [$passwordHash, $email]
            );
        } catch (\Throwable $e) {
            error_log('[TenantRepository] syncAppUserPassword fehlgeschlagen für prefix=' . $tablePrefix . ': ' . $e->getMessage());
        }
    }

    public function create(array $data): int
    {
        return (int)$this->db->insert(
            "INSERT INTO tenants (uuid, practice_name, owner_name, email, phone, address, city, zip, country, plan_id, status, trial_ends_at)
             VALUES (:uuid, :practice_name, :owner_name, :email, :phone, :address, :city, :zip, :country, :plan_id, :status, :trial_ends_at)",
            $data
        );
    }

    public function createWithAuth(array $data): int
    {
        return (int)$this->db->insert(
            "INSERT INTO tenants (uuid, tid, practice_name, owner_name, email, phone, address, city, zip, country, plan_id, status, password_hash, trial_ends_at)
             VALUES (:uuid, :tid, :practice_name, :owner_name, :email, :phone, :address, :city, :zip, :country, :plan_id, :status, :password_hash, :trial_ends_at)",
            $data
        );
    }

    public function update(int $id, array $data): void
    {
        $sets   = [];
        $params = [];
        foreach ($data as $key => $value) {
            $sets[]        = "`{$key}` = :{$key}";
            $params[$key]  = $value;
        }
        $params['id'] = $id;
        $this->db->execute("UPDATE tenants SET " . implode(', ', $sets) . " WHERE id = :id", $params);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->execute("UPDATE tenants SET status = ? WHERE id = ?", [$status, $id]);
    }

    public function setDbCreated(int $id, string $dbName): void
    {
        $this->db->execute(
            "UPDATE tenants SET db_name = ?, db_created = 1 WHERE id = ?",
            [$dbName, $id]
        );
    }

    public function setAdminCreated(int $id): void
    {
        $this->db->execute("UPDATE tenants SET admin_created = 1 WHERE id = ?", [$id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute("DELETE FROM tenants WHERE id = ?", [$id]);
    }

    /** Gefilterte Liste (Suche + Status) mit denselben Joins wie all() — für die Praxen-Übersicht. */
    /** Spalten der tenants-Tabelle (gecacht) — einige kommen erst per Migration dazu. */
    private ?array $tenantCols = null;

    public function hasColumn(string $col): bool
    {
        if ($this->tenantCols === null) {
            try {
                $this->tenantCols = array_map(
                    static fn($r) => (string)($r['Field'] ?? ''),
                    $this->db->fetchAll('SHOW COLUMNS FROM tenants')
                );
            } catch (\Throwable) {
                $this->tenantCols = [];
            }
        }
        return in_array($col, $this->tenantCols, true);
    }

    /** Erlaubte Sortierungen für die Admin-Übersicht. */
    private function orderSql(string $sort): string
    {
        return match ($sort) {
            'oldest' => 't.created_at ASC',
            'name'   => 't.practice_name ASC',
            'trial'  => '(t.trial_ends_at IS NULL) ASC, t.trial_ends_at ASC',
            'login'  => $this->hasColumn('last_login_at') ? '(t.last_login_at IS NULL) ASC, t.last_login_at DESC' : 't.created_at DESC',
            'idle'   => $this->hasColumn('last_login_at') ? '(t.last_login_at IS NOT NULL) ASC, t.last_login_at ASC' : 't.created_at DESC',
            default  => 't.created_at DESC',
        };
    }

    public function listFiltered(string $search, string $status, int $limit, int $offset, string $sort = 'new', string $flag = ''): array
    {
        [$where, $args] = $this->filterSql($search, $status, $flag);
        $order = $this->orderSql($sort);
        try {
            return $this->db->fetchAll(
                "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug, p.price_month AS plan_price_month,
                        s.status AS sub_status, s.grandfathered_price, s.grandfathered_reason,
                        s.trial_ends_at AS sub_trial_ends_at, s.next_billing, s.billing_cycle
                 FROM tenants t
                 LEFT JOIN plans p ON p.id = t.plan_id
                 LEFT JOIN subscriptions s ON s.tenant_id = t.id
                     AND s.id = (SELECT id FROM subscriptions WHERE tenant_id = t.id ORDER BY created_at DESC LIMIT 1)
                 {$where}
                 ORDER BY {$order}
                 LIMIT ? OFFSET ?",
                array_merge($args, [$limit, $offset])
            );
        } catch (\Throwable) {
            return $this->db->fetchAll(
                "SELECT t.*, p.name AS plan_name, p.slug AS plan_slug
                 FROM tenants t LEFT JOIN plans p ON p.id = t.plan_id
                 {$where}
                 ORDER BY {$order}
                 LIMIT ? OFFSET ?",
                array_merge($args, [$limit, $offset])
            );
        }
    }

    public function countFiltered(string $search, string $status, string $flag = ''): int
    {
        [$where, $args] = $this->filterSql($search, $status, $flag);
        return (int)$this->db->fetchColumn("SELECT COUNT(*) FROM tenants t {$where}", $args);
    }

    /** Anzahl je Schnellfilter (für die Filter-Chips). */
    public function flagCounts(): array
    {
        $out = [];
        foreach (['trial_soon', 'trial_over', 'idle', 'never', 'founder', 'no_db'] as $f) {
            try {
                $out[$f] = $this->countFiltered('', '', $f);
            } catch (\Throwable) {
                $out[$f] = 0;
            }
        }
        return $out;
    }

    /** @return array{0:string,1:array} */
    private function filterSql(string $search, string $status, string $flag = ''): array
    {
        $cond = []; $args = [];
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $cond[] = '(t.practice_name LIKE ? OR t.owner_name LIKE ? OR t.email LIKE ? OR t.city LIKE ?)';
            array_push($args, $like, $like, $like, $like);
        }
        if ($status !== '' && in_array($status, ['active', 'trial', 'pending', 'paused', 'cancelled', 'suspended'], true)) {
            $cond[] = 't.status = ?';
            $args[] = $status;
        }
        $hasLogin = $this->hasColumn('last_login_at');
        switch ($flag) {
            case 'trial_soon':
                $cond[] = "t.trial_ends_at IS NOT NULL AND t.trial_ends_at < '2099-01-01' AND t.trial_ends_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY)";
                break;
            case 'trial_over':
                $cond[] = "t.trial_ends_at IS NOT NULL AND t.trial_ends_at < NOW() AND t.status NOT IN ('cancelled','suspended')";
                break;
            case 'idle':
                $cond[] = $hasLogin
                    ? "t.last_login_at IS NOT NULL AND t.last_login_at < DATE_SUB(NOW(), INTERVAL 30 DAY) AND t.status NOT IN ('cancelled','suspended')"
                    : '1=0';
                break;
            case 'never':
                $cond[] = $hasLogin ? "t.last_login_at IS NULL AND t.status NOT IN ('cancelled','suspended')" : '1=0';
                break;
            case 'founder':
                $cond[] = $this->hasColumn('is_founder') ? 't.is_founder = 1' : '1=0';
                break;
            case 'no_db':
                $cond[] = "(t.db_created = 0 OR t.db_created IS NULL OR t.db_name IS NULL OR t.db_name = '')";
                break;
        }
        return [$cond ? 'WHERE ' . implode(' AND ', $cond) : '', $args];
    }

    public function search(string $term): array
    {
        $like = "%{$term}%";
        return $this->db->fetchAll(
            "SELECT t.*, p.name AS plan_name
             FROM tenants t
             LEFT JOIN plans p ON p.id = t.plan_id
             WHERE t.practice_name LIKE ? OR t.owner_name LIKE ? OR t.email LIKE ?
             ORDER BY t.created_at DESC
             LIMIT 50",
            [$like, $like, $like]
        );
    }

    public function getStats(): array
    {
        return [
            'total'     => $this->count(),
            'active'    => $this->countByStatus('active'),
            'trial'     => $this->countByStatus('trial'),
            'pending'   => $this->countByStatus('pending'),
            'paused'    => $this->countByStatus('paused'),
            'cancelled' => $this->countByStatus('cancelled'),
            'suspended' => $this->countByStatus('suspended'),
        ];
    }

    public function countTrialExpiringSoon(int $days): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tenants
             WHERE status = 'trial'
               AND trial_ends_at IS NOT NULL
               AND trial_ends_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL ? DAY)",
            [$days]
        );
    }

    public function countNewThisMonth(): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tenants
             WHERE YEAR(created_at) = YEAR(NOW()) AND MONTH(created_at) = MONTH(NOW())"
        );
    }

    public function countChurnThisMonth(): int
    {
        return (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM tenants
             WHERE status = 'cancelled'
               AND YEAR(updated_at) = YEAR(NOW()) AND MONTH(updated_at) = MONTH(NOW())"
        );
    }
}
