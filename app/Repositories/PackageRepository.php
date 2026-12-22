<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;
use App\Core\Repository;

/**
 * Pakete / Mehrfachkarten für Hundeschulen.
 *
 * Die Paket-Logik kennt 3 Ebenen:
 *   1. dogschool_packages            – Katalog/Vorlage
 *   2. dogschool_package_balances    – Instanz pro Halter (Kontostand)
 *   3. dogschool_package_redemptions – Einlösungen pro Termin/Einschreibung
 */
class PackageRepository extends Repository
{
    protected string $table = 'dogschool_packages';

    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    /* ═══════════════════ Katalog ═══════════════════ */

    public function listActive(): array
    {
        return $this->db->safeFetchAll(
            "SELECT * FROM `{$this->t()}` WHERE is_active = 1 ORDER BY price_cents ASC"
        );
    }

    public function listAll(): array
    {
        return $this->db->safeFetchAll(
            "SELECT * FROM `{$this->t()}` ORDER BY is_active DESC, price_cents ASC"
        );
    }

    /* ═══════════════════ Balances ═══════════════════ */

    public function balancesForOwner(int $ownerId): array
    {
        return $this->db->safeFetchAll(
            "SELECT b.*, p.name AS package_name, p.type AS package_type, p.total_units,
                    (b.units_total - b.units_used) AS units_left,
                    pt.name AS patient_name
               FROM `{$this->t('dogschool_package_balances')}` b
               LEFT JOIN `{$this->t('dogschool_packages')}` p ON p.id = b.package_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = b.patient_id
              WHERE b.owner_id = ?
              ORDER BY b.status = 'active' DESC, b.purchased_at DESC",
            [$ownerId]
        );
    }

    public function listBalances(int $page = 1, int $perPage = 50, string $status = 'active'): array
    {
        $conditions = [];
        $params     = [];
        if ($status !== '' && $status !== 'all') {
            $conditions[] = 'b.status = ?';
            $params[]     = $status;
        }
        $where  = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $offset = max(0, ($page - 1) * $perPage);

        $total = (int)$this->db->safeFetchColumn(
            "SELECT COUNT(*) FROM `{$this->t('dogschool_package_balances')}` b {$where}",
            $params
        );
        $items = $this->db->safeFetchAll(
            "SELECT b.*, p.name AS package_name, p.type AS package_type,
                    (b.units_total - b.units_used) AS units_left,
                    o.first_name AS owner_first_name, o.last_name AS owner_last_name,
                    pt.name AS patient_name
               FROM `{$this->t('dogschool_package_balances')}` b
               LEFT JOIN `{$this->t('dogschool_packages')}` p ON p.id = b.package_id
               LEFT JOIN `{$this->t('owners')}`   o  ON o.id  = b.owner_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = b.patient_id
               {$where}
              ORDER BY b.purchased_at DESC
              LIMIT ? OFFSET ?",
            [...$params, $perPage, $offset]
        );

        return [
            'items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage,
            'last_page' => (int)ceil($total / max(1, $perPage)),
        ];
    }

    public function createBalance(int $packageId, int $ownerId, ?int $patientId, ?string $notes = null): string|false
    {
        $pkg = $this->findById($packageId);
        if (!$pkg) {
            return false;
        }
        $purchased = date('Y-m-d');
        $expires   = null;
        if (!empty($pkg['valid_days'])) {
            $expires = date('Y-m-d', strtotime("+{$pkg['valid_days']} days"));
        }

        return $this->db->insert(
            "INSERT INTO `{$this->t('dogschool_package_balances')}`
                (package_id, owner_id, patient_id, units_total, units_used, purchased_at, expires_at, status, notes)
             VALUES (?, ?, ?, ?, 0, ?, ?, 'active', ?)",
            [
                $packageId, $ownerId, $patientId, (int)$pkg['total_units'],
                $purchased, $expires, $notes,
            ]
        );
    }

    public function findBalance(int $balanceId): array|false
    {
        return $this->db->safeFetch(
            "SELECT * FROM `{$this->t('dogschool_package_balances')}` WHERE id = ? LIMIT 1",
            [$balanceId]
        );
    }

    /**
     * Löst 1 Einheit (oder n) von einem Balance ein.
     * Markiert Balance automatisch als used_up wenn erschöpft.
     */
    public function redeem(int $balanceId, int $units, ?int $enrollmentId, ?int $sessionId, ?int $userId, ?string $notes = null): bool
    {
        $b = $this->findBalance($balanceId);
        if (!$b || $b['status'] !== 'active') {
            return false;
        }
        $left = (int)$b['units_total'] - (int)$b['units_used'];
        if ($left < $units) {
            return false;
        }

        $this->db->safeExecute(
            "INSERT INTO `{$this->t('dogschool_package_redemptions')}`
                (balance_id, enrollment_id, session_id, units, redeemed_by_user_id, notes)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$balanceId, $enrollmentId, $sessionId, $units, $userId, $notes]
        );

        $newUsed   = (int)$b['units_used'] + $units;
        $newStatus = ($newUsed >= (int)$b['units_total']) ? 'used_up' : 'active';

        $this->db->safeExecute(
            "UPDATE `{$this->t('dogschool_package_balances')}`
                SET units_used = ?, status = ?
              WHERE id = ?",
            [$newUsed, $newStatus, $balanceId]
        );

        return true;
    }

    public function expireOutdated(): int
    {
        return (int)$this->db->safeExecute(
            "UPDATE `{$this->t('dogschool_package_balances')}`
                SET status = 'expired'
              WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at < CURDATE()"
        );
    }

    public function redemptionsForBalance(int $balanceId): array
    {
        return $this->db->safeFetchAll(
            "SELECT r.*, s.session_date, s.start_time, c.name AS course_name
               FROM `{$this->t('dogschool_package_redemptions')}` r
               LEFT JOIN `{$this->t('dogschool_course_sessions')}` s ON s.id = r.session_id
               LEFT JOIN `{$this->t('dogschool_enrollments')}` e     ON e.id = r.enrollment_id
               LEFT JOIN `{$this->t('dogschool_courses')}` c         ON c.id = e.course_id
              WHERE r.balance_id = ?
              ORDER BY r.redeemed_at DESC",
            [$balanceId]
        );
    }

    /** Kennzahlen für die Paket-Übersicht. */
    public function stats(): array
    {
        $b = $this->t('dogschool_package_balances');
        $p = $this->t('dogschool_packages');
        $row = $this->db->safeFetch(
            "SELECT SUM(b.status = 'active') AS active,
                    COALESCE(SUM(CASE WHEN b.status = 'active' THEN b.units_total - b.units_used END), 0) AS units_open,
                    SUM(b.status = 'active' AND b.expires_at IS NOT NULL AND b.expires_at <= CURDATE() + INTERVAL 30 DAY) AS expiring,
                    SUM(b.status = 'active' AND (b.units_total - b.units_used) <= 2) AS low,
                    SUM(b.purchased_at >= CURDATE() - INTERVAL 30 DAY) AS sold_30,
                    COALESCE(SUM(CASE WHEN b.purchased_at >= CURDATE() - INTERVAL 30 DAY THEN p.price_cents END), 0) AS revenue_30
               FROM `{$b}` b LEFT JOIN `{$p}` p ON p.id = b.package_id"
        ) ?: [];
        $counts = [];
        foreach ($this->db->safeFetchAll("SELECT status, COUNT(*) AS n FROM `{$b}` GROUP BY status") as $r) {
            $counts[$r['status']] = (int)$r['n'];
        }
        $sold = [];
        foreach ($this->db->safeFetchAll("SELECT package_id, COUNT(*) AS n FROM `{$b}` GROUP BY package_id") as $r) {
            $sold[(int)$r['package_id']] = (int)$r['n'];
        }
        return [
            'active' => (int)($row['active'] ?? 0), 'units_open' => (int)($row['units_open'] ?? 0),
            'expiring' => (int)($row['expiring'] ?? 0), 'low' => (int)($row['low'] ?? 0),
            'sold_30' => (int)($row['sold_30'] ?? 0), 'revenue_30' => (int)($row['revenue_30'] ?? 0),
            'counts' => $counts, 'sold_by_package' => $sold,
        ];
    }

    /** Hunde mit Halter für die Suchauswahl (aktive, nicht verstorbene). */
    public function dogOptions(): array
    {
        return $this->db->safeFetchAll(
            "SELECT p.id, p.name, p.breed, p.owner_id,
                    TRIM(CONCAT(COALESCE(o.first_name,''), ' ', COALESCE(o.last_name,''))) AS owner_name
               FROM `{$this->t('patients')}` p
               LEFT JOIN `{$this->t('owners')}` o ON o.id = p.owner_id
              WHERE p.owner_id IS NOT NULL
                AND COALESCE(p.status, '') NOT IN ('verstorben','deceased','archiviert','archived')
              ORDER BY p.name ASC
              LIMIT 2000"
        );
    }

    public function findPatientOwner(int $patientId): int
    {
        return (int)$this->db->safeFetchColumn(
            "SELECT owner_id FROM `{$this->t('patients')}` WHERE id = ? LIMIT 1",
            [$patientId]
        );
    }

    /** Kontostand inkl. Paket-, Halter- und Hundedaten für die Detailseite. */
    public function findBalanceDetailed(int $balanceId): array|false
    {
        return $this->db->safeFetch(
            "SELECT b.*, p.name AS package_name, p.type AS package_type, p.price_cents,
                    o.first_name AS owner_first_name, o.last_name AS owner_last_name, o.email AS owner_email, o.phone AS owner_phone,
                    pt.name AS patient_name, pt.breed AS patient_breed
               FROM `{$this->t('dogschool_package_balances')}` b
               LEFT JOIN `{$this->t('dogschool_packages')}` p ON p.id = b.package_id
               LEFT JOIN `{$this->t('owners')}`   o  ON o.id  = b.owner_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = b.patient_id
              WHERE b.id = ? LIMIT 1",
            [$balanceId]
        );
    }

    /**
     * Kurstermine (letzte 3 Wochen bis nächste Woche), an denen die Hunde dieses Halters
     * eingeschrieben sind – zum Zuordnen einer Einlösung ohne IDs tippen zu müssen.
     */
    public function sessionChoicesForOwner(int $ownerId, ?int $patientId = null): array
    {
        $params = [$ownerId];
        $dog    = '';
        if ($patientId) {
            $dog      = ' AND e.patient_id = ?';
            $params[] = $patientId;
        }
        return $this->db->safeFetchAll(
            "SELECT e.id AS enrollment_id, s.id AS session_id, s.session_date, s.start_time, s.session_number,
                    c.name AS course_name, pt.name AS patient_name
               FROM `{$this->t('dogschool_enrollments')}` e
               JOIN `{$this->t('dogschool_course_sessions')}` s ON s.course_id = e.course_id
               JOIN `{$this->t('dogschool_courses')}` c ON c.id = e.course_id
               LEFT JOIN `{$this->t('patients')}` pt ON pt.id = e.patient_id
              WHERE e.owner_id = ? {$dog}
                AND e.status IN ('active','completed')
                AND s.status != 'cancelled'
                AND s.session_date BETWEEN CURDATE() - INTERVAL 21 DAY AND CURDATE() + INTERVAL 7 DAY
              ORDER BY ABS(DATEDIFF(s.session_date, CURDATE())), s.session_date DESC
              LIMIT 30",
            $params
        );
    }
}
