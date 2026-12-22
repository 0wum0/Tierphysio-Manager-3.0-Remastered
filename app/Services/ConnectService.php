<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;

/**
 * TheraPano Connect (Masterplan Phase 4).
 *
 * Praxisübergreifender Austausch von Befunden (PDF) zwischen zwei verbundenen Praxen,
 * nur nach fallbezogener Freigabe durch den Tierhalter. Zentrale Tabellen liegen in der
 * SaaS-Datenbank (`connect_*`, ohne Mandanten-Präfix); Mandantendaten werden nie direkt
 * gelesen – geteilt wird nur eine Kopie (Tiername, Art, Haltername, Dateien).
 *
 * Grundregeln (in jeder Methode erzwungen, nicht nur in der Oberfläche):
 *  - Zugriff nur für die beiden Praxen eines Falls, nur bei aktiver Verbindung.
 *  - Dokumente und Tierdaten erst nach Freigabe des Halters; nach Widerruf/Abschluss gesperrt.
 *  - Jede Aktion wird protokolliert (connect_audit), ohne Dateiinhalte.
 */
final class ConnectService
{
    public const CONSENT_VERSION = 'connect-consent-v1';
    public const MAX_FILE_BYTES  = 20 * 1024 * 1024;
    private const INVITE_DAYS    = 14;
    private const CONSENT_DAYS   = 30;

    private ?\PDO $pdo = null;
    private static bool $schemaOk = false;
    private ?array $self = null;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config
    ) {}

    /* ───────────────────────── Infrastruktur ───────────────────────── */

    public function pdo(): \PDO
    {
        if ($this->pdo) {
            return $this->pdo;
        }
        $name = (string)$this->config->get('saas_db.database', '');
        if ($name === '') {
            throw new \RuntimeException('Connect ist nicht verfügbar (keine Plattform-Datenbank konfiguriert).');
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config->get('saas_db.host', 'localhost'), (int)$this->config->get('saas_db.port', 3306), $name);
        $this->pdo = new \PDO($dsn, $this->config->get('saas_db.username'), $this->config->get('saas_db.password'), [
            \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT            => 3,
        ]);
        $this->ensureSchema();
        return $this->pdo;
    }

    /** Gleiche Definition wie saas-platform/saas-migrations/010_connect.sql – additiv, idempotent. */
    public static function schemaSql(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS `connect_invites` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `tenant_id` INT UNSIGNED NOT NULL,
                `code_hash` CHAR(64) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `used_at` DATETIME NULL,
                `used_by_tenant` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_connect_invite_code` (`code_hash`),
                KEY `idx_connect_invite_tenant` (`tenant_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `connect_links` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `tenant_low` INT UNSIGNED NOT NULL,
                `tenant_high` INT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL DEFAULT 'active',
                `created_by_tenant` INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `ended_at` DATETIME NULL,
                `ended_by_tenant` INT UNSIGNED NULL,
                UNIQUE KEY `uq_connect_link_pair` (`tenant_low`, `tenant_high`),
                KEY `idx_connect_link_high` (`tenant_high`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `connect_cases` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `uuid` CHAR(32) NOT NULL,
                `link_id` INT UNSIGNED NOT NULL,
                `origin_tenant` INT UNSIGNED NOT NULL,
                `partner_tenant` INT UNSIGNED NOT NULL,
                `origin_patient_id` INT UNSIGNED NULL,
                `animal_name` VARCHAR(190) NOT NULL,
                `animal_species` VARCHAR(100) NULL,
                `owner_name` VARCHAR(190) NULL,
                `owner_email` VARCHAR(190) NULL,
                `purpose` VARCHAR(500) NULL,
                `status` VARCHAR(20) NOT NULL DEFAULT 'awaiting_consent',
                `created_by_user` VARCHAR(190) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `closed_at` DATETIME NULL,
                UNIQUE KEY `uq_connect_case_uuid` (`uuid`),
                KEY `idx_connect_case_origin` (`origin_tenant`),
                KEY `idx_connect_case_partner` (`partner_tenant`),
                KEY `idx_connect_case_link` (`link_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `connect_consents` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `case_id` INT UNSIGNED NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
                `consent_version` VARCHAR(40) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `granted_at` DATETIME NULL,
                `revoked_at` DATETIME NULL,
                `ip_hash` CHAR(64) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_connect_consent_token` (`token_hash`),
                KEY `idx_connect_consent_case` (`case_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `connect_documents` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `case_id` INT UNSIGNED NOT NULL,
                `from_tenant` INT UNSIGNED NOT NULL,
                `title` VARCHAR(190) NOT NULL,
                `filename` VARCHAR(190) NOT NULL,
                `mime` VARCHAR(100) NOT NULL,
                `size` INT UNSIGNED NOT NULL,
                `sha256` CHAR(64) NOT NULL,
                `storage_key` CHAR(40) NOT NULL,
                `created_by_user` VARCHAR(190) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `seen_by_partner_at` DATETIME NULL,
                UNIQUE KEY `uq_connect_doc_key` (`storage_key`),
                KEY `idx_connect_doc_case` (`case_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `connect_audit` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `tenant_id` INT UNSIGNED NULL,
                `link_id` INT UNSIGNED NULL,
                `case_id` INT UNSIGNED NULL,
                `actor` VARCHAR(190) NOT NULL,
                `action` VARCHAR(60) NOT NULL,
                `detail` VARCHAR(500) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_connect_audit_case` (`case_id`),
                KEY `idx_connect_audit_tenant` (`tenant_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    private function ensureSchema(): void
    {
        if (self::$schemaOk) {
            return;
        }
        foreach (self::schemaSql() as $sql) {
            $this->pdo->exec($sql);
        }
        self::$schemaOk = true;
    }

    /** Eigene Praxis (SaaS-Mandant) anhand des Tabellen-Präfixes. */
    public function self(): array
    {
        if ($this->self !== null) {
            return $this->self;
        }
        $prefix = $this->db->getPrefix();
        if ($prefix === '') {
            throw new \RuntimeException('Praxis nicht ermittelbar.');
        }
        $st = $this->pdo()->prepare("SELECT id, practice_name, email FROM tenants WHERE db_name = ? OR db_name = ? LIMIT 1");
        $st->execute([$prefix, rtrim($prefix, '_')]);
        $row = $st->fetch();
        if (!$row) {
            throw new \RuntimeException('Praxis nicht in der Plattform gefunden.');
        }
        return $this->self = ['id' => (int)$row['id'], 'name' => (string)$row['practice_name'], 'email' => (string)$row['email']];
    }

    public function audit(?int $tenantId, ?int $linkId, ?int $caseId, string $actor, string $action, string $detail = ''): void
    {
        try {
            $this->pdo()->prepare("INSERT INTO connect_audit (tenant_id, link_id, case_id, actor, action, detail) VALUES (?,?,?,?,?,?)")
                ->execute([$tenantId, $linkId, $caseId, mb_substr($actor, 0, 190), $action, mb_substr($detail, 0, 500)]);
        } catch (\Throwable $e) {
            error_log('[Connect] audit: ' . $e->getMessage());
        }
    }

    private function q(string $sql, array $p = []): \PDOStatement
    {
        $st = $this->pdo()->prepare($sql);
        $st->execute($p);
        return $st;
    }

    /* ───────────────────────── Verbindungen ───────────────────────── */

    /** Neuer Einladungscode (einmalig, 14 Tage). Gibt den Klartext-Code genau einmal zurück. */
    public function createInvite(string $actor): string
    {
        $me = $this->self();
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $raw = '';
        for ($i = 0; $i < 10; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $code = substr($raw, 0, 5) . '-' . substr($raw, 5);
        $this->q("INSERT INTO connect_invites (tenant_id, code_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL " . self::INVITE_DAYS . " DAY))",
            [$me['id'], self::hashCode($code)]);
        $this->audit($me['id'], null, null, $actor, 'invite.create');
        return $code;
    }

    public static function hashCode(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }

    /** Code einer anderen Praxis einlösen → aktive Verbindung. */
    public function acceptInvite(string $code, string $actor): array
    {
        $me = $this->self();
        $row = $this->q("SELECT * FROM connect_invites WHERE code_hash = ? LIMIT 1", [self::hashCode($code)])->fetch();
        if (!$row || $row['used_at'] !== null || strtotime((string)$row['expires_at']) < time()) {
            $this->audit($me['id'], null, null, $actor, 'invite.reject', 'ungültig/abgelaufen');
            throw new \RuntimeException('Der Code ist ungültig, abgelaufen oder wurde bereits verwendet.');
        }
        $other = (int)$row['tenant_id'];
        if ($other === $me['id']) {
            throw new \RuntimeException('Das ist der Code Ihrer eigenen Praxis.');
        }
        $lo = min($other, $me['id']);
        $hi = max($other, $me['id']);
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $upd = $pdo->prepare("UPDATE connect_invites SET used_at = NOW(), used_by_tenant = ? WHERE id = ? AND used_at IS NULL");
            $upd->execute([$me['id'], $row['id']]);
            if ($upd->rowCount() !== 1) {
                throw new \RuntimeException('Der Code wurde gerade bereits verwendet.');
            }
            $pdo->prepare("INSERT INTO connect_links (tenant_low, tenant_high, status, created_by_tenant)
                           VALUES (?, ?, 'active', ?)
                           ON DUPLICATE KEY UPDATE status = 'active', ended_at = NULL, ended_by_tenant = NULL")
                ->execute([$lo, $hi, $me['id']]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $link = $this->q("SELECT * FROM connect_links WHERE tenant_low = ? AND tenant_high = ?", [$lo, $hi])->fetch();
        $this->audit($me['id'], (int)$link['id'], null, $actor, 'link.create', 'mit Praxis #' . $other);
        return $link;
    }

    /** Verbindungen der eigenen Praxis inkl. Name der anderen Praxis. */
    public function links(): array
    {
        $me = $this->self()['id'];
        $rows = $this->q(
            "SELECT l.*, t.practice_name AS other_name, t.id AS other_id, t.practice_type AS other_type
               FROM connect_links l
               JOIN tenants t ON t.id = IF(l.tenant_low = ?, l.tenant_high, l.tenant_low)
              WHERE (l.tenant_low = ? OR l.tenant_high = ?)
              ORDER BY l.status = 'active' DESC, t.practice_name",
            [$me, $me, $me]
        )->fetchAll();
        return $rows;
    }

    public function activeLinkWith(int $otherTenant): ?array
    {
        $me = $this->self()['id'];
        $row = $this->q("SELECT * FROM connect_links WHERE tenant_low = ? AND tenant_high = ? AND status = 'active'",
            [min($me, $otherTenant), max($me, $otherTenant)])->fetch();
        return $row ?: null;
    }

    public function endLink(int $linkId, string $actor): void
    {
        $me = $this->self()['id'];
        $st = $this->q("UPDATE connect_links SET status = 'ended', ended_at = NOW(), ended_by_tenant = ?
                         WHERE id = ? AND status = 'active' AND (tenant_low = ? OR tenant_high = ?)",
            [$me, $linkId, $me, $me]);
        if ($st->rowCount() !== 1) {
            throw new \RuntimeException('Verbindung nicht gefunden.');
        }
        $this->audit($me, $linkId, null, $actor, 'link.end');
    }

    /* ───────────────────────── Fälle + Freigabe ───────────────────────── */

    /**
     * Neuen Fall anlegen (eigener Patient → verbundene Praxis). Gibt [case, token] zurück;
     * der Freigabe-Link für den Halter enthält den Klartext-Token, gespeichert wird nur der Hash.
     */
    public function createCase(int $partnerTenant, array $patient, array $owner, string $purpose, string $actor): array
    {
        $me = $this->self()['id'];
        $link = $this->activeLinkWith($partnerTenant);
        if (!$link) {
            throw new \RuntimeException('Mit dieser Praxis besteht keine aktive Verbindung.');
        }
        $animal = trim((string)($patient['name'] ?? ''));
        if ($animal === '') {
            throw new \RuntimeException('Tier fehlt.');
        }
        $ownerName = trim(trim((string)($owner['first_name'] ?? '')) . ' ' . trim((string)($owner['last_name'] ?? '')));
        $uuid = bin2hex(random_bytes(16));
        $this->q("INSERT INTO connect_cases (uuid, link_id, origin_tenant, partner_tenant, origin_patient_id, animal_name, animal_species,
                                             owner_name, owner_email, purpose, status, created_by_user)
                  VALUES (?,?,?,?,?,?,?,?,?,?, 'awaiting_consent', ?)",
            [$uuid, $link['id'], $me, $partnerTenant, (int)($patient['id'] ?? 0) ?: null, mb_substr($animal, 0, 190),
             mb_substr((string)($patient['species'] ?? ''), 0, 100) ?: null, mb_substr($ownerName, 0, 190) ?: null,
             mb_substr(trim((string)($owner['email'] ?? '')), 0, 190) ?: null, mb_substr(trim($purpose), 0, 500) ?: null, mb_substr($actor, 0, 190)]);
        $caseId = (int)$this->pdo()->lastInsertId();
        $token = $this->newConsentToken($caseId);
        $this->audit($me, (int)$link['id'], $caseId, $actor, 'case.create');
        return [$this->q("SELECT * FROM connect_cases WHERE id = ?", [$caseId])->fetch(), $token];
    }

    /** Neuer Freigabe-Link (z. B. abgelaufen). Ältere offene Links werden ungültig. */
    public function newConsentToken(int $caseId): string
    {
        $this->q("UPDATE connect_consents SET status = 'superseded' WHERE case_id = ? AND status = 'pending'", [$caseId]);
        $token = bin2hex(random_bytes(24));
        $this->q("INSERT INTO connect_consents (case_id, token_hash, status, consent_version, expires_at)
                  VALUES (?, ?, 'pending', ?, DATE_ADD(NOW(), INTERVAL " . self::CONSENT_DAYS . " DAY))",
            [$caseId, hash('sha256', $token), self::CONSENT_VERSION]);
        return $token;
    }

    public function reissueConsent(int $caseId, string $actor): string
    {
        $case = $this->caseForTenant($caseId);
        if ((int)$case['origin_tenant'] !== $this->self()['id'] || $case['status'] !== 'awaiting_consent') {
            throw new \RuntimeException('Ein neuer Freigabe-Link ist nur für offene eigene Fälle möglich.');
        }
        $t = $this->newConsentToken($caseId);
        $this->audit($this->self()['id'], (int)$case['link_id'], $caseId, $actor, 'consent.reissue');
        return $t;
    }

    /** Fall laden – nur für beteiligte Praxen, sonst Exception (kein Hinweis, ob es ihn gibt). */
    public function caseForTenant(int $caseId): array
    {
        $me = $this->self()['id'];
        $c = $this->q("SELECT c.*, l.status AS link_status FROM connect_cases c JOIN connect_links l ON l.id = c.link_id
                        WHERE c.id = ? AND (c.origin_tenant = ? OR c.partner_tenant = ?)", [$caseId, $me, $me])->fetch();
        if (!$c) {
            throw new \RuntimeException('Fall nicht gefunden.');
        }
        return $c;
    }

    /** true, wenn Austausch erlaubt ist: Verbindung aktiv + Halter hat freigegeben + Fall offen. */
    public static function exchangeOpen(array $case): bool
    {
        return ($case['link_status'] ?? '') === 'active' && ($case['status'] ?? '') === 'active';
    }

    /**
     * Fälle der eigenen Praxis. Für die Partnerpraxis sind Tier-/Halterangaben bis zur Freigabe
     * und nach Widerruf geschwärzt.
     */
    public function cases(): array
    {
        $me = $this->self()['id'];
        $rows = $this->q(
            "SELECT c.*, l.status AS link_status,
                    o.practice_name AS origin_name, p.practice_name AS partner_name,
                    (SELECT COUNT(*) FROM connect_documents d WHERE d.case_id = c.id) AS doc_count,
                    (SELECT COUNT(*) FROM connect_documents d WHERE d.case_id = c.id AND d.from_tenant <> ? AND d.seen_by_partner_at IS NULL) AS new_count
               FROM connect_cases c
               JOIN connect_links l ON l.id = c.link_id
               JOIN tenants o ON o.id = c.origin_tenant
               JOIN tenants p ON p.id = c.partner_tenant
              WHERE c.origin_tenant = ? OR c.partner_tenant = ?
              ORDER BY c.created_at DESC",
            [$me, $me, $me]
        )->fetchAll();
        return array_map(fn($c) => $this->present($c), $rows);
    }

    /** Sicht einer Praxis auf einen Fall (Schwärzung für die Partnerpraxis). */
    public function present(array $c): array
    {
        $me = $this->self()['id'];
        $c['is_origin'] = (int)$c['origin_tenant'] === $me;
        $c['other_name'] = $c['is_origin'] ? ($c['partner_name'] ?? '') : ($c['origin_name'] ?? '');
        $c['exchange_open'] = self::exchangeOpen($c);
        if (!$c['is_origin'] && !$c['exchange_open']) {
            $c['animal_name'] = '— (Freigabe ' . ($c['status'] === 'awaiting_consent' ? 'ausstehend' : 'nicht vorhanden') . ')';
            $c['animal_species'] = null;
            $c['owner_name'] = null;
            $c['purpose'] = $c['status'] === 'awaiting_consent' ? $c['purpose'] : null;
        }
        unset($c['owner_email']);
        if (!$c['is_origin']) {
            unset($c['origin_patient_id']);
        }
        return $c;
    }

    public function caseView(int $caseId): array
    {
        $c = $this->caseForTenant($caseId);
        $names = $this->q("SELECT id, practice_name FROM tenants WHERE id IN (?, ?)", [$c['origin_tenant'], $c['partner_tenant']])->fetchAll();
        foreach ($names as $n) {
            if ((int)$n['id'] === (int)$c['origin_tenant']) { $c['origin_name'] = $n['practice_name']; }
            if ((int)$n['id'] === (int)$c['partner_tenant']) { $c['partner_name'] = $n['practice_name']; }
        }
        $consent = $this->q("SELECT status, granted_at, revoked_at, expires_at, consent_version FROM connect_consents
                              WHERE case_id = ? ORDER BY id DESC LIMIT 1", [$caseId])->fetch() ?: null;
        $view = $this->present($c);
        $view['consent'] = $consent;
        return $view;
    }

    public function closeCase(int $caseId, string $actor): void
    {
        $c = $this->caseForTenant($caseId);
        if (in_array($c['status'], ['closed', 'revoked'], true)) {
            return;
        }
        $this->q("UPDATE connect_cases SET status = 'closed', closed_at = NOW() WHERE id = ?", [$caseId]);
        $this->q("UPDATE connect_consents SET status = 'superseded' WHERE case_id = ? AND status = 'pending'", [$caseId]);
        $this->audit($this->self()['id'], (int)$c['link_id'], $caseId, $actor, 'case.close');
    }

    /* ───────────────────────── Halter (öffentlich, per Token) ───────────────────────── */

    /** Freigabe-Seite: Fall zum Token (ohne Praxis-Anmeldung). */
    public function consentByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $row = $this->q(
            "SELECT k.id AS consent_id, k.status AS consent_status, k.expires_at, k.granted_at, k.revoked_at, k.consent_version,
                    c.id AS case_id, c.link_id, c.status AS case_status, c.animal_name, c.animal_species, c.owner_name, c.purpose,
                    o.practice_name AS origin_name, p.practice_name AS partner_name, l.status AS link_status
               FROM connect_consents k
               JOIN connect_cases c ON c.id = k.case_id
               JOIN connect_links l ON l.id = c.link_id
               JOIN tenants o ON o.id = c.origin_tenant
               JOIN tenants p ON p.id = c.partner_tenant
              WHERE k.token_hash = ?",
            [hash('sha256', $token)]
        )->fetch();
        return $row ?: null;
    }

    public function ownerDecision(string $token, string $decision, string $ip): array
    {
        $r = $this->consentByToken($token);
        if (!$r) {
            throw new \RuntimeException('Dieser Link ist ungültig.');
        }
        $ipHash = hash('sha256', $ip . '|connect');
        if ($decision === 'grant') {
            if ($r['consent_status'] !== 'pending' || strtotime((string)$r['expires_at']) < time()
                || $r['case_status'] !== 'awaiting_consent' || $r['link_status'] !== 'active') {
                throw new \RuntimeException('Diese Anfrage kann nicht mehr freigegeben werden. Bitte wenden Sie sich an Ihre Praxis.');
            }
            $this->q("UPDATE connect_consents SET status = 'granted', granted_at = NOW(), ip_hash = ? WHERE id = ? AND status = 'pending'",
                [$ipHash, $r['consent_id']]);
            $this->q("UPDATE connect_cases SET status = 'active' WHERE id = ? AND status = 'awaiting_consent'", [$r['case_id']]);
            $this->audit(null, (int)$r['link_id'], (int)$r['case_id'], 'Tierhalter', 'consent.grant', $r['consent_version']);
        } elseif ($decision === 'decline') {
            if ($r['consent_status'] !== 'pending') {
                throw new \RuntimeException('Diese Anfrage ist nicht mehr offen.');
            }
            $this->q("UPDATE connect_consents SET status = 'declined', revoked_at = NOW(), ip_hash = ? WHERE id = ?", [$ipHash, $r['consent_id']]);
            $this->q("UPDATE connect_cases SET status = 'revoked', closed_at = NOW() WHERE id = ? AND status = 'awaiting_consent'", [$r['case_id']]);
            $this->audit(null, (int)$r['link_id'], (int)$r['case_id'], 'Tierhalter', 'consent.decline');
        } elseif ($decision === 'revoke') {
            if ($r['consent_status'] !== 'granted') {
                throw new \RuntimeException('Es besteht keine aktive Freigabe.');
            }
            $this->q("UPDATE connect_consents SET status = 'revoked', revoked_at = NOW(), ip_hash = ? WHERE id = ?", [$ipHash, $r['consent_id']]);
            $this->q("UPDATE connect_cases SET status = 'revoked', closed_at = NOW() WHERE id = ? AND status = 'active'", [$r['case_id']]);
            $this->audit(null, (int)$r['link_id'], (int)$r['case_id'], 'Tierhalter', 'consent.revoke');
        } else {
            throw new \RuntimeException('Unbekannte Aktion.');
        }
        return $this->consentByToken($token) ?? [];
    }

    /* ───────────────────────── Dokumente ───────────────────────── */

    private function storageDir(): string
    {
        $base = defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 2) . '/storage';
        $dir = $base . '/connect';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        return $dir;
    }

    /** Nur PDF (Befunde). Prüft Größe, Endung und Dateisignatur. */
    public function upload(int $caseId, array $file, string $title, string $actor): int
    {
        $c = $this->caseForTenant($caseId);
        if (!self::exchangeOpen($c)) {
            $this->audit($this->self()['id'], (int)$c['link_id'], $caseId, $actor, 'doc.denied', 'upload, Status ' . $c['status']);
            throw new \RuntimeException('Austausch nicht möglich: Die Freigabe des Halters fehlt, wurde widerrufen oder der Fall ist abgeschlossen.');
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            throw new \RuntimeException('Bitte eine PDF-Datei auswählen.');
        }
        $size = (int)$file['size'];
        if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
            throw new \RuntimeException('Die Datei ist zu groß (max. 20 MB).');
        }
        $head = (string)file_get_contents((string)$file['tmp_name'], false, null, 0, 5);
        if ($head !== '%PDF-') {
            throw new \RuntimeException('Es sind nur PDF-Dateien erlaubt.');
        }
        $name = preg_replace('/[^A-Za-z0-9ÄÖÜäöüß._ -]/u', '_', basename((string)$file['name'])) ?: 'befund.pdf';
        if (!str_ends_with(strtolower($name), '.pdf')) {
            $name .= '.pdf';
        }
        $key = bin2hex(random_bytes(20));
        $dest = $this->storageDir() . '/' . $key . '.pdf';
        if (!move_uploaded_file((string)$file['tmp_name'], $dest)) {
            throw new \RuntimeException('Die Datei konnte nicht gespeichert werden.');
        }
        @chmod($dest, 0640);
        $title = trim($title) !== '' ? trim($title) : pathinfo($name, PATHINFO_FILENAME);
        $this->q("INSERT INTO connect_documents (case_id, from_tenant, title, filename, mime, size, sha256, storage_key, created_by_user)
                  VALUES (?,?,?,?,?,?,?,?,?)",
            [$caseId, $this->self()['id'], mb_substr($title, 0, 190), mb_substr($name, 0, 190), 'application/pdf', $size,
             hash_file('sha256', $dest), $key, mb_substr($actor, 0, 190)]);
        $id = (int)$this->pdo()->lastInsertId();
        $this->audit($this->self()['id'], (int)$c['link_id'], $caseId, $actor, 'doc.upload', '#' . $id);
        return $id;
    }

    public function documents(int $caseId): array
    {
        $c = $this->caseForTenant($caseId);
        if (!self::exchangeOpen($c)) {
            return [];
        }
        $me = $this->self()['id'];
        $rows = $this->q("SELECT id, from_tenant, title, filename, size, created_by_user, created_at, seen_by_partner_at
                            FROM connect_documents WHERE case_id = ? ORDER BY created_at DESC, id DESC", [$caseId])->fetchAll();
        foreach ($rows as &$r) {
            $r['own'] = (int)$r['from_tenant'] === $me;
        }
        return $rows;
    }

    /** Liefert [Pfad, Dateiname] – nur bei offenem Austausch. */
    public function download(int $caseId, int $docId, string $actor): array
    {
        $c = $this->caseForTenant($caseId);
        $me = $this->self()['id'];
        if (!self::exchangeOpen($c)) {
            $this->audit($me, (int)$c['link_id'], $caseId, $actor, 'doc.denied', 'download #' . $docId . ', Status ' . $c['status']);
            throw new \RuntimeException('Kein Zugriff: Die Freigabe des Halters fehlt oder wurde widerrufen.');
        }
        $d = $this->q("SELECT * FROM connect_documents WHERE id = ? AND case_id = ?", [$docId, $caseId])->fetch();
        if (!$d) {
            throw new \RuntimeException('Dokument nicht gefunden.');
        }
        $path = $this->storageDir() . '/' . $d['storage_key'] . '.pdf';
        if (!is_file($path) || !hash_equals((string)$d['sha256'], (string)hash_file('sha256', $path))) {
            throw new \RuntimeException('Die Datei ist nicht mehr vorhanden oder beschädigt.');
        }
        if ((int)$d['from_tenant'] !== $me && $d['seen_by_partner_at'] === null) {
            $this->q("UPDATE connect_documents SET seen_by_partner_at = NOW() WHERE id = ?", [$docId]);
        }
        $this->audit($me, (int)$c['link_id'], $caseId, $actor, 'doc.download', '#' . $docId);
        return [$path, (string)$d['filename']];
    }

    public function auditForCase(int $caseId): array
    {
        $this->caseForTenant($caseId);
        return $this->q("SELECT actor, action, detail, created_at FROM connect_audit WHERE case_id = ? ORDER BY id DESC LIMIT 100", [$caseId])->fetchAll();
    }
}
