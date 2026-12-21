<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Repository;

class OwnerRepository extends Repository
{
    protected string $table = 'owners';

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function getPaginated(int $page, int $perPage, string $search = ''): array
    {
        $where  = '';
        $params = [];

        if (!empty($search)) {
            $where  = "WHERE first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR phone LIKE ?";
            $params = ["%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%"];
        }

        $o = $this->t('owners');
        $p = $this->t('patients');
        $total  = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM `{$o}` {$where}", $params);
        $offset = ($page - 1) * $perPage;

        $items = $this->db->fetchAll(
            "SELECT o.*, COUNT(p.id) AS animal_count
             FROM `{$o}` o
             LEFT JOIN `{$p}` p ON p.owner_id = o.id
             {$where}
             GROUP BY o.id
             ORDER BY o.last_name ASC, o.first_name ASC
             LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        return [
            'items'     => $items,
            'total'     => $total,
            'page'      => $page,
            'per_page'  => $perPage,
            'last_page' => (int)ceil($total / $perPage),
            'has_next'  => ($page * $perPage) < $total,
            'has_prev'  => $page > 1,
        ];
    }

    public function findPatients(int $ownerId): array
    {
        return $this->db->fetchAll(
            "SELECT p.* FROM `{$this->t('patients')}` p WHERE p.owner_id = ? ORDER BY p.name ASC",
            [$ownerId]
        );
    }

    public function findAll(string $orderBy = 'last_name', string $direction = 'ASC'): array
    {
        return $this->db->fetchAll(
            "SELECT * FROM `{$this->t('owners')}` ORDER BY `{$orderBy}` {$direction}, first_name {$direction}"
        );
    }

    /**
     * DSGVO-Einwilligung setzen/entfernen (z. B. Praxis legt Tierhalter vor Ort an).
     * Legt die Spalten bei Bedarf an (Tenants mit altem Basisschema).
     */
    public function setGdprConsent(int $id, bool $given): void
    {
        $table = $this->t();
        $this->db->ensureColumn($table, 'gdpr_consent', 'TINYINT(1) DEFAULT 0');
        $this->db->ensureColumn($table, 'gdpr_consent_at', 'DATETIME NULL');
        $this->db->ensureColumn($table, 'gdpr_consent_source', 'VARCHAR(40) NULL');
        $this->db->ensureColumn($table, 'gdpr_revoked_at', 'DATETIME NULL');
        if ($given) {
            /* Zeitpunkt der ersten Zustimmung behalten */
            $this->db->execute(
                "UPDATE `{$table}` SET gdpr_consent = 1, gdpr_consent_at = COALESCE(gdpr_consent_at, NOW()),
                        gdpr_consent_source = COALESCE(gdpr_consent_source, 'praxis'), gdpr_revoked_at = NULL
                  WHERE id = ?",
                [$id]
            );
        } else {
            /* Widerruf merken – die Selbstheilung (GdprConsentHeal) setzt ihn nie zurück */
            $this->db->execute(
                "UPDATE `{$table}` SET gdpr_consent = 0, gdpr_consent_at = NULL, gdpr_consent_source = NULL,
                        gdpr_revoked_at = NOW()
                  WHERE id = ?",
                [$id]
            );
        }
    }
}
