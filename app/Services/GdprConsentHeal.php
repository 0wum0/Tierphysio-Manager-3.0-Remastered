<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/**
 * Datenschutz-Einwilligung der Tierhalter – Selbstheilung und Nachtrag.
 *
 * Hintergrund (Ticket #62): Wer sich über die Online-Anmeldung oder einen
 * Einladungslink registriert hat, MUSSTE die Datenschutzerklärung anhaken.
 * Diese Zustimmung landete aber nicht immer beim Tierhalter-Datensatz
 * (z. B. wenn der Tierhalter per E-Mail schon existierte, oder bei Anmeldungen,
 * die von Hand übernommen wurden).
 *
 * heal(): trägt die Einwilligung NUR mit Nachweis nach – Datum = Zeitpunkt
 *   der Anmeldung (nicht heute). Quelle wird in gdpr_consent_source vermerkt.
 *   Nie überschrieben: bereits erfasste Einwilligungen und ausdrückliche
 *   Widerrufe (gdpr_revoked_at).
 *
 * confirmByPractice(): Sammel-Bestätigung durch die Praxis (Verantwortliche)
 *   für Tierhalter ohne Online-Anmeldung (Papier/vor Ort). Datum = Anlagedatum
 *   des Tierhalters, Quelle „praxis-bestaetigt“ – transparent gekennzeichnet.
 */
class GdprConsentHeal
{
    public const VERSION = 1;

    public function __construct(private readonly Database $db) {}

    /** Spalten anlegen (additiv). */
    public function ensureColumns(): string
    {
        $o = $this->db->prefix('owners');
        $this->db->ensureColumn($o, 'gdpr_consent', 'TINYINT(1) DEFAULT 0');
        $this->db->ensureColumn($o, 'gdpr_consent_at', 'DATETIME NULL');
        $this->db->ensureColumn($o, 'gdpr_consent_source', "VARCHAR(40) NULL");
        $this->db->ensureColumn($o, 'gdpr_revoked_at', 'DATETIME NULL');
        return $o;
    }

    /**
     * Nachweisbare Einwilligungen nachtragen.
     * @return int Anzahl nachgetragener Tierhalter
     */
    public function heal(): int
    {
        $o = $this->ensureColumns();
        /* Kandidaten: Tierhalter ohne Einwilligung und ohne Widerruf */
        $open = "(o.gdpr_consent IS NULL OR o.gdpr_consent = 0) AND o.gdpr_revoked_at IS NULL";
        $total = 0;

        /* 1) Online-Anmeldung (Pflicht-Haken Datenschutz) */
        $s = $this->db->prefix('patient_intake_submissions');
        if ($this->db->tableExists($s)) {
            $hasPriv = $this->db->columnExists($s, 'privacy_accepted_at');
            $hasAcc  = $this->db->columnExists($s, 'accepted_owner_id');
            $when    = $hasPriv ? 'COALESCE(s.privacy_accepted_at, s.created_at)' : 's.created_at';
            $match   = "(LOWER(TRIM(s.owner_email)) = LOWER(TRIM(o.email)) AND TRIM(o.email) <> '')";
            if ($hasAcc) {
                $match = "(s.accepted_owner_id = o.id OR {$match})";
            }
            $total += (int)$this->db->safeExecute(
                "UPDATE `{$o}` o
                 JOIN (SELECT o2.id oid, MIN({$this->swap($when)}) first_at
                         FROM `{$o}` o2 JOIN `{$s}` s ON {$this->swap($match, 'o2')}
                        GROUP BY o2.id) ev ON ev.oid = o.id
                    SET o.gdpr_consent = 1,
                        o.gdpr_consent_at = ev.first_at,
                        o.gdpr_consent_source = 'online-anmeldung'
                  WHERE {$open}"
            );
        }

        /* 2) Einladungslink (Formular mit Pflicht-Haken Datenschutz) */
        $t = $this->db->prefix('patient_invite_tokens');
        if ($this->db->tableExists($t)
            && $this->db->columnExists($t, 'accepted_owner_id')
            && $this->db->columnExists($t, 'accepted_at')) {
            $total += (int)$this->db->safeExecute(
                "UPDATE `{$o}` o
                 JOIN (SELECT accepted_owner_id oid, MIN(COALESCE(accepted_at, created_at)) first_at
                         FROM `{$t}` WHERE accepted_owner_id IS NOT NULL GROUP BY accepted_owner_id) ev
                   ON ev.oid = o.id
                    SET o.gdpr_consent = 1,
                        o.gdpr_consent_at = ev.first_at,
                        o.gdpr_consent_source = 'einladungslink'
                  WHERE {$open}"
            );
        }

        return $total;
    }

    /** Alias-Tausch s/o → Unterabfrage mit o2 (gleiche Bedingung, andere Tabelle). */
    private function swap(string $expr, string $alias = 'o2'): string
    {
        return str_replace('o.', $alias . '.', $expr);
    }

    /** Einmal je Tenant und VERSION ausführen (aus der Auto-Migration). */
    public function runOnce(): int
    {
        $set = $this->db->prefix('settings');
        $done = (int)($this->db->safeFetchColumn(
            "SELECT `value` FROM `{$set}` WHERE `key` = 'gdpr_heal_version'"
        ) ?: 0);
        if ($done >= self::VERSION) {
            return 0;
        }
        $n = $this->heal();
        $this->db->safeExecute(
            "INSERT INTO `{$set}` (`key`, `value`) VALUES ('gdpr_heal_version', ?)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            [(string)self::VERSION]
        );
        return $n;
    }

    /** Tierhalter ohne erfasste Einwilligung (für den Sammel-Nachtrag). */
    public function missing(): array
    {
        $o = $this->ensureColumns();
        return $this->db->safeFetchAll(
            "SELECT id, first_name, last_name, email, created_at, gdpr_revoked_at
               FROM `{$o}`
              WHERE (gdpr_consent IS NULL OR gdpr_consent = 0)
              ORDER BY last_name, first_name"
        );
    }

    /**
     * Praxis bestätigt: Einwilligung lag bei Aufnahme vor (Papier/vor Ort).
     * Datum = Anlagedatum des Tierhalters. Widerrufene werden nur übernommen,
     * wenn sie ausdrücklich mit ausgewählt wurden (ids).
     */
    public function confirmByPractice(array $ids): int
    {
        $o = $this->ensureColumns();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        if (!$ids) {
            return 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return (int)$this->db->safeExecute(
            "UPDATE `{$o}`
                SET gdpr_consent = 1,
                    gdpr_consent_at = COALESCE(created_at, NOW()),
                    gdpr_consent_source = 'praxis-bestaetigt',
                    gdpr_revoked_at = NULL
              WHERE id IN ({$in}) AND (gdpr_consent IS NULL OR gdpr_consent = 0)",
            $ids
        );
    }
}
