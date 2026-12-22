<?php

declare(strict_types=1);

namespace Saas\Repositories;

use Saas\Core\Database;

class PlanRepository
{
    public function __construct(private Database $db) {}

    public function all(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM plans ORDER BY sort_order ASC"
        );
    }

    public function allActive(): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order ASC"
        );
    }

    public function find(int $id): array|false
    {
        return $this->db->fetch("SELECT * FROM plans WHERE id = ?", [$id]);
    }

    public function findBySlug(string $slug): array|false
    {
        return $this->db->fetch("SELECT * FROM plans WHERE slug = ?", [$slug]);
    }

    public function update(int $id, array $data): void
    {
        $sets   = [];
        $params = [];
        foreach ($data as $key => $value) {
            $sets[]       = "`{$key}` = :{$key}";
            $params[$key] = $value;
        }
        $params['id'] = $id;
        $this->db->execute("UPDATE plans SET " . implode(', ', $sets) . " WHERE id = :id", $params);
    }

    public function getFeatures(int $planId): array
    {
        $plan = $this->find($planId);
        if (!$plan) return [];
        $features = json_decode($plan['features'] ?? '[]', true);
        return is_array($features) ? $features : [];
    }

    /**
     * Return only public plans (is_public = 1, is_active = 1) for registration.
     */
    public function allPublic(): array
    {
        try {
            return $this->db->fetchAll(
                "SELECT * FROM plans WHERE is_active = 1 AND is_public = 1 ORDER BY sort_order ASC"
            );
        } catch (\Throwable) {
            return $this->db->fetchAll(
                "SELECT * FROM plans WHERE is_active = 1 ORDER BY sort_order ASC"
            );
        }
    }

    /**
     * Create a new plan record. Returns the new plan ID.
     * Self-healing: only inserts columns that actually exist in the DB.
     */
    public function create(array $data): int
    {
        $data = array_merge([
            'trial_days'             => 14,
            'is_public'              => 1,
            'currency'               => 'EUR',
            'stripe_price_id'        => null,
            'stripe_price_id_yearly' => null,
            'is_active'              => 1,
            'sort_order'             => $this->nextSortOrder(),
            'description'            => null,
        ], $data);

        $existing = $this->getExistingColumns();

        $allCols = [
            'slug', 'name', 'description', 'price_month', 'price_year', 'max_users',
            'max_subscribers',
            'features', 'is_active', 'sort_order',
            'is_public', 'trial_days', 'currency', 'stripe_price_id', 'stripe_price_id_yearly',
            'practice_type', 'enforce_user_limit',
        ];

        $cols   = array_filter($allCols, fn($c) => in_array($c, $existing, true));
        $params = array_intersect_key($data, array_flip($cols));

        $colList    = implode(', ', $cols);
        $namedList  = implode(', ', array_map(fn($c) => ':' . $c, $cols));

        return (int)$this->db->insert(
            "INSERT INTO plans ({$colList}) VALUES ({$namedList})",
            $params
        );
    }

    /** @return list<string> */
    public function getExistingColumnsPublic(): array
    {
        return $this->getExistingColumns();
    }

    /** @return list<string> */
    private function getExistingColumns(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        try {
            $rows  = $this->db->fetchAll("SHOW COLUMNS FROM plans");
            $cache = array_column($rows, 'Field');
        } catch (\Throwable) {
            $cache = ['slug','name','description','price_month','price_year','max_users','features','is_active','sort_order'];
        }
        return $cache;
    }

    /**
     * Count tenants currently actively subscribed to a plan.
     * Counts: active, trialing, trial, past_due.
     * Excludes: cancelled, expired, suspended.
     */
    public function countActiveSubscribers(int $planId): int
    {
        try {
            return (int)$this->db->fetchColumn(
                "SELECT COUNT(*) FROM subscriptions
                 WHERE plan_id = ? AND status IN ('active','trialing','trial','past_due')",
                [$planId]
            );
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Returns true when the plan has reached its subscriber limit.
     * 99999999 is treated as unlimited.
     */
    public function isAtCapacity(int $planId): bool
    {
        $plan = $this->find($planId);
        if (!$plan) {
            return false;
        }
        $limit = (int)($plan['max_subscribers'] ?? 99999999);
        if ($limit >= 99999999) {
            return false;
        }
        return $this->countActiveSubscribers($planId) >= $limit;
    }

    /**
     * Toggle the is_active flag for a plan.
     */
    public function toggleActive(int $id): void
    {
        $this->db->execute(
            "UPDATE plans SET is_active = NOT is_active WHERE id = ?",
            [$id]
        );
    }

    /**
     * Return the next available sort_order value.
     */
    private function nextSortOrder(): int
    {
        $max = $this->db->fetchColumn("SELECT COALESCE(MAX(sort_order), 0) FROM plans");
        return (int)$max + 10;
    }
}
