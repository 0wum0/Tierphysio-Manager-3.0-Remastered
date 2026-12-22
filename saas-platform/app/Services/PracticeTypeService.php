<?php

declare(strict_types=1);

namespace Saas\Services;

use Saas\Core\Database;

/**
 * Zentrale Praxisart (Betriebsart) eines Mandanten — Masterplan Phase 2.
 *
 * Quelle der Wahrheit ist `tenants.practice_type` (SaaS-DB). Die Praxis-App spiegelt den Wert in
 * `{prefix}settings.practice_type` (dort wird er von allen bestehenden Stellen gelesen) und übernimmt
 * Änderungen beim nächsten Feature-Sync. Die Praxis selbst kann den Wert NICHT mehr ändern.
 *
 * Sicherheitsregeln:
 *  - Nur additive Schemaänderungen (Spalte + Protokolltabelle), nie löschen.
 *  - Bestehende Mandanten behalten ihre Praxisart: Backfill übernimmt den Wert aus den Mandanten-Einstellungen,
 *    überschreibt nie einen bereits gesetzten zentralen Wert.
 *  - Ein Wechsel löscht keine Daten; fachfremde Daten werden nur ausgeblendet.
 */
final class PracticeTypeService
{
    /** Alle technisch bekannten Praxisarten. */
    public const TYPES = [
        'therapeut'       => 'Therapie (Physio, Osteo, Chiro …)',
        'trainer'         => 'Hundeschule / Hundetraining',
        'tierarzt'        => 'Tierarztpraxis / Tierklinik',
        'connect_partner' => 'Connect-Partner (kostenlos)',
    ];

    /** Praxisarten, die heute gebucht und vom Admin gesetzt werden dürfen.
     *  'tierarzt' und 'connect_partner' werden erst mit ihren Phasen freigegeben. */
    public const RELEASED = ['therapeut', 'trainer'];

    private static bool $schemaOk = false;

    public function __construct(private readonly Database $db) {}

    public static function label(?string $type): string
    {
        return self::TYPES[(string)$type] ?? self::TYPES['therapeut'];
    }

    /** Neue Praxisarten, die erst per Schalter (saas_settings) freigeschaltet werden. */
    public const RELEASE_KEYS = [
        'tierarzt'        => 'release_practice_tierarzt',
        'connect_partner' => 'release_practice_connect_partner',
    ];

    /**
     * Für Registrierung/Provisionierung: unbekannt oder (noch) nicht freigegeben → 'therapeut'.
     * $released: Ergebnis von releasedTypes(); ohne Angabe gelten nur therapeut/trainer.
     */
    public static function normalizeBookable(string $type, ?array $released = null): string
    {
        $type = strtolower(trim($type));
        return in_array($type, $released ?? self::RELEASED, true) ? $type : 'therapeut';
    }

    /** Kostenloser Partner-Tarif: keine Zahlung, keine Testphase, sofort dauerhaft aktiv. */
    public static function isFreePartnerPlan(array $plan): bool
    {
        return (string)($plan['practice_type'] ?? '') === 'connect_partner'
            && (float)($plan['price_month'] ?? 0) <= 0 && (float)($plan['price_year'] ?? 0) <= 0;
    }

    /** therapeut + trainer immer; tierarzt/connect_partner nur, wenn im SaaS-Admin freigeschaltet. */
    public function releasedTypes(): array
    {
        $out = self::RELEASED;
        foreach (self::RELEASE_KEYS as $type => $key) {
            if ($this->isReleased($type)) {
                $out[] = $type;
            }
        }
        return $out;
    }

    public function isReleased(string $type): bool
    {
        if (in_array($type, self::RELEASED, true)) {
            return true;
        }
        if (!isset(self::RELEASE_KEYS[$type])) {
            return false;
        }
        try {
            return (string)$this->db->fetchColumn("SELECT `value` FROM saas_settings WHERE `key` = ?", [self::RELEASE_KEYS[$type]]) === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** Schalter setzen (nur SaaS-Admin); Aufrufer protokolliert im Audit-Log. */
    public function setReleased(string $type, bool $on): void
    {
        if (!isset(self::RELEASE_KEYS[$type])) {
            throw new \InvalidArgumentException('Unbekannte Praxisart.');
        }
        $this->db->execute(
            "INSERT INTO saas_settings (`key`, `value`, `updated_at`) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()",
            [self::RELEASE_KEYS[$type], $on ? '1' : '0']
        );
    }

    /**
     * Darf ein Tarif für eine Praxisart gebucht werden?
     * Tarife ohne practice_type (alle bisherigen) gelten für therapeut + trainer.
     * Tarife mit practice_type nur für genau diese Praxisart und nur, wenn sie freigeschaltet ist.
     */
    public function planAllowedFor(array $plan, string $type): bool
    {
        $pt = (string)($plan['practice_type'] ?? '');
        if ($pt === '') {
            return in_array($type, self::RELEASED, true);
        }
        return $pt === $type && $this->isReleased($type);
    }

    /** Öffentlich buchbare Tarife: aktiv + (regulär oder Praxisart freigeschaltet). */
    public function bookablePlans(array $plans): array
    {
        return array_values(array_filter($plans, function ($p) {
            $pt = (string)($p['practice_type'] ?? '');
            return $pt === '' || $this->isReleased($pt);
        }));
    }

    /** Additiv und idempotent: Spalte tenants.practice_type + Protokolltabelle. Kein DDL in Transaktionen aufrufen! */
    public function ensureSchema(): void
    {
        if (self::$schemaOk) {
            return;
        }
        $col = $this->db->fetch("SHOW COLUMNS FROM tenants LIKE 'practice_type'");
        if (!$col) {
            try {
                $this->db->exec("ALTER TABLE tenants ADD COLUMN practice_type VARCHAR(30) NULL DEFAULT NULL");
            } catch (\PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1060) { throw $e; } // 1060 = schon da (parallel)
            }
            try { $this->db->exec("ALTER TABLE tenants ADD INDEX idx_tenants_practice_type (practice_type)"); } catch (\PDOException) {}
        }
        $this->db->exec(
            "CREATE TABLE IF NOT EXISTS practice_type_changes (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                tenant_id INT UNSIGNED NOT NULL,
                old_type VARCHAR(30) NULL,
                new_type VARCHAR(30) NOT NULL,
                source VARCHAR(20) NOT NULL DEFAULT 'admin',
                actor VARCHAR(190) NULL,
                reason VARCHAR(500) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_ptc_tenant (tenant_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$schemaOk = true;
    }

    /** Liefert die zentrale Praxisart; ist sie leer, wird sie einmalig aus der Mandanten-Einstellung übernommen. */
    public function get(int $tenantId): string
    {
        $this->ensureSchema();
        $t = $this->db->fetch("SELECT id, db_name, practice_type FROM tenants WHERE id = ?", [$tenantId]);
        if (!$t) {
            return 'therapeut';
        }
        if (!empty($t['practice_type']) && isset(self::TYPES[$t['practice_type']])) {
            return (string)$t['practice_type'];
        }
        return $this->backfillOne($t) ?? 'therapeut';
    }

    /**
     * Übernimmt bei allen Mandanten ohne zentralen Wert die bisherige Einstellung.
     * @return array{filled:int, skipped:int, errors:int}
     */
    public function backfillAll(): array
    {
        $this->ensureSchema();
        $res = ['filled' => 0, 'skipped' => 0, 'errors' => 0];
        foreach ($this->db->fetchAll("SELECT id, db_name, practice_type FROM tenants WHERE practice_type IS NULL OR practice_type = ''") as $t) {
            $r = $this->backfillOne($t);
            $r === null ? $res['skipped']++ : $res['filled']++;
        }
        return $res;
    }

    /** @return string|null gesetzter Wert, null wenn kein Mandanten-Schema lesbar */
    private function backfillOne(array $t): ?string
    {
        $prefix = $this->prefixOf((string)($t['db_name'] ?? ''));
        if ($prefix === '') {
            return null;
        }
        try {
            $val = $this->db->fetchColumn("SELECT `value` FROM `{$prefix}settings` WHERE `key` = 'practice_type'");
        } catch (\Throwable) {
            return null; // Mandanten-Tabelle fehlt/nicht lesbar → nichts erfinden
        }
        $type = strtolower(trim((string)($val ?: 'therapeut')));
        if (!isset(self::TYPES[$type])) {
            $type = 'therapeut';
        }
        /* Nur setzen, wenn weiterhin leer (kein Überschreiben bei parallelem Admin-Wechsel) */
        $n = $this->db->execute(
            "UPDATE tenants SET practice_type = ? WHERE id = ? AND (practice_type IS NULL OR practice_type = '')",
            [$type, (int)$t['id']]
        );
        if ($n > 0) {
            $this->log((int)$t['id'], null, $type, 'backfill', 'system', 'Übernahme der bisherigen Einstellung');
        }
        return $type;
    }

    /**
     * Auswirkungen eines Wechsels — wird dem Admin vor dem Bestätigen gezeigt.
     * Zählt nur Datensätze (keine Inhalte).
     * @return list<string>
     */
    public function impact(int $tenantId, string $newType): array
    {
        $cur = $this->get($tenantId);
        if ($newType === $cur) {
            return ['Keine Änderung.'];
        }
        $t = $this->db->fetch("SELECT db_name FROM tenants WHERE id = ?", [$tenantId]);
        $prefix = $this->prefixOf((string)($t['db_name'] ?? ''));
        $out = [
            'Oberfläche, Menü, Begriffe und Funktionen wechseln von „' . self::label($cur) . '“ zu „' . self::label($newType) . '“.',
            'Es werden KEINE Daten gelöscht. Fachfremde Daten werden nur ausgeblendet und sind bei einem Rückwechsel wieder sichtbar.',
        ];
        try {
            $pt = (string)($this->db->fetchColumn(
                "SELECT p.practice_type FROM tenants t LEFT JOIN plans p ON p.id = t.plan_id WHERE t.id = ?", [$tenantId]
            ) ?: '');
            $fits = $pt === '' ? in_array($newType, self::RELEASED, true) : $pt === $newType;
            if (!$fits) {
                $out[] = 'Achtung: Der aktuelle Tarif passt nicht zur neuen Praxisart. Bitte danach unter „Bearbeiten“ einen passenden Tarif zuweisen.';
            }
        } catch (\Throwable) {}
        if ($prefix !== '' && $cur === 'trainer') {
            $cnt = 0;
            foreach (['dogschool_courses', 'dogschool_enrollments', 'dogschool_packages', 'dogschool_homework'] as $tbl) {
                try { $cnt += (int)$this->db->fetchColumn("SELECT COUNT(*) FROM `{$prefix}{$tbl}`"); } catch (\Throwable) {}
            }
            if ($cnt > 0) {
                $out[] = "{$cnt} Hundeschul-Datensätze (Kurse, Anmeldungen, Pakete, Hausaufgaben) werden ausgeblendet.";
            }
        }
        if ($prefix !== '') {
            try {
                $p = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM `{$prefix}patients`");
                $out[] = "{$p} Tierakten bleiben unverändert erhalten.";
            } catch (\Throwable) {}
        }
        $out[] = 'Die Praxis-App übernimmt die Änderung innerhalb weniger Sekunden; angemeldete Nutzer sehen sie beim nächsten Seitenaufruf.';
        return $out;
    }

    /**
     * Admin-Wechsel mit Protokoll. Wirft \InvalidArgumentException bei ungültiger/nicht freigegebener Praxisart.
     * @return array{old:string,new:string,changed:bool}
     */
    public function change(int $tenantId, string $newType, string $actor, string $reason): array
    {
        $newType = strtolower(trim($newType));
        if (!in_array($newType, $this->releasedTypes(), true)) {
            throw new \InvalidArgumentException('Diese Praxisart ist (noch) nicht freigegeben.');
        }
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Bitte einen Grund für die Änderung angeben.');
        }
        $old = $this->get($tenantId);
        if ($old === $newType) {
            return ['old' => $old, 'new' => $newType, 'changed' => false];
        }
        $t = $this->db->fetch("SELECT db_name FROM tenants WHERE id = ?", [$tenantId]);
        $prefix = $this->prefixOf((string)($t['db_name'] ?? ''));

        $this->db->execute("UPDATE tenants SET practice_type = ? WHERE id = ?", [$newType, $tenantId]);
        if ($prefix !== '') {
            $this->db->execute(
                "INSERT INTO `{$prefix}settings` (`key`, `value`) VALUES ('practice_type', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                [$newType]
            );
            /* Feature-Cache der Praxis verwerfen → sofortiger Neu-Sync */
            try { $this->db->execute("DELETE FROM `{$prefix}settings` WHERE `key` = '_features_cache'"); } catch (\Throwable) {}
        }
        $this->log($tenantId, $old, $newType, 'admin', $actor, mb_substr($reason, 0, 500));
        return ['old' => $old, 'new' => $newType, 'changed' => true];
    }

    /** @return list<array<string,mixed>> */
    public function history(int $tenantId, int $limit = 20): array
    {
        $this->ensureSchema();
        return $this->db->fetchAll(
            "SELECT old_type, new_type, source, actor, reason, created_at FROM practice_type_changes
              WHERE tenant_id = ? ORDER BY id DESC LIMIT " . max(1, min(100, $limit)),
            [$tenantId]
        );
    }

    /** @return array<string,int> Anzahl Mandanten je Praxisart */
    public function counts(): array
    {
        $this->ensureSchema();
        $out = [];
        foreach ($this->db->fetchAll("SELECT COALESCE(practice_type, '') AS t, COUNT(*) AS n FROM tenants GROUP BY t") as $r) {
            $out[$r['t'] === '' ? 'unbekannt' : $r['t']] = (int)$r['n'];
        }
        return $out;
    }

    private function log(int $tenantId, ?string $old, string $new, string $source, string $actor, string $reason): void
    {
        try {
            $this->db->execute(
                "INSERT INTO practice_type_changes (tenant_id, old_type, new_type, source, actor, reason) VALUES (?, ?, ?, ?, ?, ?)",
                [$tenantId, $old, $new, $source, mb_substr($actor, 0, 190), $reason]
            );
        } catch (\Throwable $e) {
            error_log('[PracticeTypeService] log: ' . $e->getMessage());
        }
    }

    private function prefixOf(string $dbName): string
    {
        if ($dbName === '') {
            return '';
        }
        $p = rtrim($dbName, '_') . '_';
        return preg_match('/^[A-Za-z0-9_]+$/', $p) ? $p : '';
    }
}
