<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;

/**
 * Tierarzt-Fachmodule (Masterplan Phase 5) – nur Praxisart „tierarzt“, jedes Modul hinter eigenem Flag:
 *   tierarzt_records (Akte/Konsultationen), tierarzt_vaccinations, tierarzt_surgery, tierarzt_lab,
 *   tierarzt_medications (nur nach fachlich-rechtlicher Prüfung produktiv), tierarzt_got_billing.
 *
 * Tabellen je Mandant (Präfix), nur CREATE TABLE IF NOT EXISTS, keine Fremdschlüssel-Kaskaden.
 * Medizinische Einträge werden nicht gelöscht oder überschrieben (Dokumentationspflicht);
 * Korrekturen erfolgen als neuer Eintrag. GOT-Positionen speichern Nummer/Text/Satz als Kopie.
 * Der GOT-Katalog selbst liegt zentral in der Plattform-DB und wird dort nur aus der amtlichen Quelle importiert.
 */
class VetService
{
    public const NOTDIENST_FEE = 50.00;   // § 4 Abs. 1 Satz 2 GOT
    public const MODES = ['regular' => 'Regulär (§ 2: 1- bis 3-fach)', 'notdienst' => 'Notdienst (§ 4: 2- bis 4-fach)', 'vereinbarung' => 'Abweichende Vereinbarung (§ 5, Textform vorab)'];

    private static array $ensured = [];
    private ?\PDO $saas = null;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {}

    /* ───────────────────────── Schema (Self-Heal, additiv) ───────────────────────── */

    public function ensure(): void
    {
        $p = $this->db->prefix('');
        if (isset(self::$ensured[$p])) {
            return;
        }
        $t = fn(string $n) => $this->db->prefix($n);
        $sql = [
            "CREATE TABLE IF NOT EXISTS `{$t('vet_records')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `patient_id` INT UNSIGNED NOT NULL,
                `visit_at` DATETIME NOT NULL,
                `reason` VARCHAR(500) NOT NULL DEFAULT '',
                `anamnesis` TEXT NULL, `findings` TEXT NULL, `diagnosis` TEXT NULL, `therapy` TEXT NULL, `notes` TEXT NULL,
                `emergency` TINYINT(1) NOT NULL DEFAULT 0,
                `emergency_fee_waived` TINYINT(1) NOT NULL DEFAULT 0,
                `emergency_waive_reason` VARCHAR(500) NULL,
                `corrects_id` INT UNSIGNED NULL,
                `invoice_id` INT UNSIGNED NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vr_patient` (`patient_id`, `visit_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_vaccinations')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `patient_id` INT UNSIGNED NOT NULL,
                `vaccinated_on` DATE NOT NULL,
                `vaccine` VARCHAR(190) NOT NULL,
                `manufacturer` VARCHAR(190) NULL,
                `batch_no` VARCHAR(80) NULL,
                `diseases` VARCHAR(255) NULL,
                `next_due` DATE NULL,
                `notes` TEXT NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vv_patient` (`patient_id`), KEY `idx_vv_due` (`next_due`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_surgeries')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `patient_id` INT UNSIGNED NOT NULL,
                `surgery_on` DATE NOT NULL,
                `procedure_name` VARCHAR(255) NOT NULL,
                `surgeon` VARCHAR(190) NULL, `anesthetist` VARCHAR(190) NULL,
                `asa_class` VARCHAR(10) NULL,
                `premedication` TEXT NULL, `induction` TEXT NULL, `maintenance` TEXT NULL,
                `start_time` TIME NULL, `end_time` TIME NULL,
                `monitoring` TEXT NULL, `complications` TEXT NULL, `notes` TEXT NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vs_patient` (`patient_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_lab_results')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `patient_id` INT UNSIGNED NOT NULL,
                `result_on` DATE NOT NULL,
                `kind` VARCHAR(20) NOT NULL DEFAULT 'labor',
                `title` VARCHAR(255) NOT NULL,
                `values_json` MEDIUMTEXT NULL,
                `findings` TEXT NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vl_patient` (`patient_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_drugs')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `name` VARCHAR(190) NOT NULL,
                `active_ingredient` VARCHAR(190) NULL,
                `form` VARCHAR(80) NULL,
                `unit` VARCHAR(20) NOT NULL DEFAULT 'Stk',
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_drug_batches')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `drug_id` INT UNSIGNED NOT NULL,
                `batch_no` VARCHAR(80) NOT NULL,
                `expires_on` DATE NULL,
                `qty_received` DECIMAL(10,2) NOT NULL DEFAULT 0,
                `qty_left` DECIMAL(10,2) NOT NULL DEFAULT 0,
                `received_on` DATE NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vb_drug` (`drug_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_drug_usages')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `patient_id` INT UNSIGNED NOT NULL,
                `batch_id` INT UNSIGNED NOT NULL,
                `used_at` DATETIME NOT NULL,
                `kind` VARCHAR(20) NOT NULL DEFAULT 'anwendung',
                `qty` DECIMAL(10,2) NOT NULL,
                `dosage` VARCHAR(255) NULL,
                `withdrawal` VARCHAR(255) NULL,
                `notes` TEXT NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vu_patient` (`patient_id`), KEY `idx_vu_batch` (`batch_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `{$t('vet_got_positions')}` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `record_id` INT UNSIGNED NOT NULL,
                `version_id` INT UNSIGNED NOT NULL,
                `got_number` INT UNSIGNED NOT NULL,
                `description` TEXT NOT NULL,
                `base_amount` DECIMAL(10,2) NOT NULL,
                `factor` DECIMAL(4,2) NOT NULL,
                `quantity` DECIMAL(8,2) NOT NULL DEFAULT 1,
                `amount` DECIMAL(10,2) NOT NULL,
                `mode` VARCHAR(20) NOT NULL DEFAULT 'regular',
                `reason` VARCHAR(500) NULL,
                `user_id` INT UNSIGNED NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY `idx_vg_record` (`record_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($sql as $q) {
            $this->db->execute($q);
        }
        self::$ensured[$p] = true;
    }

    /* ───────────────────────── Patienten ───────────────────────── */

    public function patient(int $id): array|false
    {
        return $this->db->fetch(
            "SELECT p.id, p.name, p.species, p.breed, p.birth_date, p.gender, p.owner_id,
                    o.first_name AS owner_first, o.last_name AS owner_last
             FROM `{$this->db->prefix('patients')}` p
             LEFT JOIN `{$this->db->prefix('owners')}` o ON o.id = p.owner_id
             WHERE p.id = ?", [$id]);
    }

    public function searchPatients(string $q, int $limit = 50): array
    {
        $q = trim($q);
        $params = [];
        $where = "WHERE COALESCE(p.status,'active') <> 'deleted'";
        if ($q !== '') {
            $where .= " AND (p.name LIKE ? OR o.last_name LIKE ? OR o.first_name LIKE ?)";
            $params = ['%' . $q . '%', '%' . $q . '%', '%' . $q . '%'];
        }
        return $this->db->fetchAll(
            "SELECT p.id, p.name, p.species, o.first_name AS owner_first, o.last_name AS owner_last
             FROM `{$this->db->prefix('patients')}` p
             LEFT JOIN `{$this->db->prefix('owners')}` o ON o.id = p.owner_id
             {$where} ORDER BY p.name LIMIT " . max(1, min(200, $limit)), $params);
    }

    /* ───────────────────────── Akte ───────────────────────── */

    public function records(int $patientId): array
    {
        $this->ensure();
        return $this->db->fetchAll("SELECT r.*, u.name AS user_name FROM `{$this->db->prefix('vet_records')}` r
                                    LEFT JOIN `{$this->db->prefix('users')}` u ON u.id = r.user_id
                                    WHERE r.patient_id = ? ORDER BY r.visit_at DESC, r.id DESC", [$patientId]);
    }

    public function record(int $id): array|false
    {
        $this->ensure();
        return $this->db->fetch("SELECT * FROM `{$this->db->prefix('vet_records')}` WHERE id = ?", [$id]);
    }

    public function addRecord(int $patientId, array $d, int $userId): int
    {
        $this->ensure();
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_records')}` (patient_id, visit_at, reason, anamnesis, findings, diagnosis, therapy, notes, emergency, corrects_id, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$patientId, $d['visit_at'], $d['reason'], $d['anamnesis'], $d['findings'], $d['diagnosis'], $d['therapy'], $d['notes'],
             $d['emergency'] ? 1 : 0, $d['corrects_id'] ?: null, $userId]);
    }

    /* ───────────────────────── Impfungen ───────────────────────── */

    public function vaccinations(int $patientId): array
    {
        $this->ensure();
        return $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_vaccinations')}` WHERE patient_id = ? ORDER BY vaccinated_on DESC, id DESC", [$patientId]);
    }

    public function addVaccination(int $patientId, array $d, int $userId): int
    {
        $this->ensure();
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_vaccinations')}` (patient_id, vaccinated_on, vaccine, manufacturer, batch_no, diseases, next_due, notes, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$patientId, $d['vaccinated_on'], $d['vaccine'], $d['manufacturer'], $d['batch_no'], $d['diseases'], $d['next_due'] ?: null, $d['notes'], $userId]);
    }

    /** Fällige Impfungen (überfällig + nächste $days Tage), je Tier und Impfstoff nur die jüngste Impfung. */
    public function dueVaccinations(int $days = 30): array
    {
        $this->ensure();
        $v = $this->db->prefix('vet_vaccinations');
        return $this->db->fetchAll(
            "SELECT v.*, p.name AS patient_name, p.species, o.first_name AS owner_first, o.last_name AS owner_last
             FROM `{$v}` v
             JOIN `{$this->db->prefix('patients')}` p ON p.id = v.patient_id
             LEFT JOIN `{$this->db->prefix('owners')}` o ON o.id = p.owner_id
             WHERE v.next_due IS NOT NULL AND v.next_due <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
               AND NOT EXISTS (SELECT 1 FROM `{$v}` v2 WHERE v2.patient_id = v.patient_id AND v2.vaccine = v.vaccine AND v2.vaccinated_on > v.vaccinated_on)
             ORDER BY v.next_due ASC LIMIT 200", [$days]);
    }

    /* ───────────────────────── OP / Narkose ───────────────────────── */

    public function surgeries(int $patientId): array
    {
        $this->ensure();
        return $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_surgeries')}` WHERE patient_id = ? ORDER BY surgery_on DESC, id DESC", [$patientId]);
    }

    public function addSurgery(int $patientId, array $d, int $userId): int
    {
        $this->ensure();
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_surgeries')}` (patient_id, surgery_on, procedure_name, surgeon, anesthetist, asa_class, premedication, induction, maintenance, start_time, end_time, monitoring, complications, notes, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$patientId, $d['surgery_on'], $d['procedure_name'], $d['surgeon'], $d['anesthetist'], $d['asa_class'], $d['premedication'], $d['induction'],
             $d['maintenance'], $d['start_time'] ?: null, $d['end_time'] ?: null, $d['monitoring'], $d['complications'], $d['notes'], $userId]);
    }

    /* ───────────────────────── Labor / Bildgebung ───────────────────────── */

    public function labResults(int $patientId): array
    {
        $this->ensure();
        $rows = $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_lab_results')}` WHERE patient_id = ? ORDER BY result_on DESC, id DESC", [$patientId]);
        foreach ($rows as &$r) {
            $r['values'] = json_decode((string)$r['values_json'], true) ?: [];
        }
        return $rows;
    }

    public function addLabResult(int $patientId, array $d, array $values, int $userId): int
    {
        $this->ensure();
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_lab_results')}` (patient_id, result_on, kind, title, values_json, findings, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)",
            [$patientId, $d['result_on'], $d['kind'], $d['title'], $values ? json_encode($values, JSON_UNESCAPED_UNICODE) : null, $d['findings'], $userId]);
    }

    /* ───────────────────────── Arzneimittel & Chargen ───────────────────────── */

    public function drugs(): array
    {
        $this->ensure();
        $drugs = $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_drugs')}` WHERE active = 1 ORDER BY name");
        $batches = $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_drug_batches')}` ORDER BY expires_on IS NULL, expires_on, id");
        $by = [];
        foreach ($batches as $b) { $by[(int)$b['drug_id']][] = $b; }
        foreach ($drugs as &$d) {
            $d['batches'] = $by[(int)$d['id']] ?? [];
            $d['stock'] = array_sum(array_map(fn($b) => (float)$b['qty_left'], $d['batches']));
        }
        return $drugs;
    }

    public function addDrug(array $d): int
    {
        $this->ensure();
        return (int)$this->db->insert("INSERT INTO `{$this->db->prefix('vet_drugs')}` (name, active_ingredient, form, unit) VALUES (?, ?, ?, ?)",
            [$d['name'], $d['active_ingredient'], $d['form'], $d['unit'] ?: 'Stk']);
    }

    public function addBatch(int $drugId, array $d): int
    {
        $this->ensure();
        if (!$this->db->fetchColumn("SELECT id FROM `{$this->db->prefix('vet_drugs')}` WHERE id = ?", [$drugId])) {
            throw new \RuntimeException('Arzneimittel nicht gefunden.');
        }
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_drug_batches')}` (drug_id, batch_no, expires_on, qty_received, qty_left, received_on) VALUES (?, ?, ?, ?, ?, ?)",
            [$drugId, $d['batch_no'], $d['expires_on'] ?: null, $d['qty'], $d['qty'], $d['received_on'] ?: date('Y-m-d')]);
    }

    /** Anwendung/Abgabe dokumentieren und Bestand der Charge mindern (atomar; kein Minusbestand, keine abgelaufene Charge). */
    public function addUsage(int $patientId, array $d, int $userId): int
    {
        $this->ensure();
        $b = $this->db->prefix('vet_drug_batches');
        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        try {
            $batch = $this->db->fetch("SELECT * FROM `{$b}` WHERE id = ? FOR UPDATE", [(int)$d['batch_id']]);
            if (!$batch) { throw new \RuntimeException('Charge nicht gefunden.'); }
            if ($batch['expires_on'] && $batch['expires_on'] < date('Y-m-d')) { throw new \RuntimeException('Diese Charge ist abgelaufen (' . date('d.m.Y', strtotime($batch['expires_on'])) . ').'); }
            if ((float)$d['qty'] <= 0) { throw new \RuntimeException('Menge muss größer als 0 sein.'); }
            if ((float)$batch['qty_left'] + 0.0001 < (float)$d['qty']) { throw new \RuntimeException('Bestand der Charge reicht nicht (' . rtrim(rtrim(number_format((float)$batch['qty_left'], 2, ',', ''), '0'), ',') . ' übrig).'); }
            $this->db->execute("UPDATE `{$b}` SET qty_left = qty_left - ? WHERE id = ?", [(float)$d['qty'], (int)$batch['id']]);
            $id = (int)$this->db->insert(
                "INSERT INTO `{$this->db->prefix('vet_drug_usages')}` (patient_id, batch_id, used_at, kind, qty, dosage, withdrawal, notes, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$patientId, (int)$batch['id'], $d['used_at'], $d['kind'], (float)$d['qty'], $d['dosage'], $d['withdrawal'], $d['notes'], $userId]);
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
    }

    public function usages(int $patientId): array
    {
        $this->ensure();
        return $this->db->fetchAll(
            "SELECT u.*, b.batch_no, b.expires_on, d.name AS drug_name, d.unit
             FROM `{$this->db->prefix('vet_drug_usages')}` u
             JOIN `{$this->db->prefix('vet_drug_batches')}` b ON b.id = u.batch_id
             JOIN `{$this->db->prefix('vet_drugs')}` d ON d.id = b.drug_id
             WHERE u.patient_id = ? ORDER BY u.used_at DESC, u.id DESC", [$patientId]);
    }

    public function batchesForUse(): array
    {
        $this->ensure();
        return $this->db->fetchAll(
            "SELECT b.id, b.batch_no, b.expires_on, b.qty_left, d.name, d.unit
             FROM `{$this->db->prefix('vet_drug_batches')}` b JOIN `{$this->db->prefix('vet_drugs')}` d ON d.id = b.drug_id
             WHERE d.active = 1 AND b.qty_left > 0 AND (b.expires_on IS NULL OR b.expires_on >= CURDATE())
             ORDER BY d.name, b.expires_on");
    }

    /* ───────────────────────── GOT (zentraler Katalog, nur lesend) ───────────────────────── */

    private function saas(): \PDO
    {
        if ($this->saas) { return $this->saas; }
        $name = (string)$this->config->get('saas_db.database', '');
        if ($name === '') { throw new \RuntimeException('GOT-Katalog nicht erreichbar (keine Plattform-Datenbank konfiguriert).'); }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config->get('saas_db.host', 'localhost'), (int)$this->config->get('saas_db.port', 3306), $name);
        $this->saas = new \PDO($dsn, $this->config->get('saas_db.username'), $this->config->get('saas_db.password'), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_TIMEOUT => 3,
        ]);
        return $this->saas;
    }

    /** Aktive GOT-Version oder null (dann ist die GOT-Abrechnung gesperrt). */
    public function gotVersion(): ?array
    {
        try {
            $v = $this->saas()->query("SELECT id, title, fundstelle, stand, source_builddate, activated_at FROM got_versions WHERE status = 'active' ORDER BY id DESC LIMIT 1")->fetch();
            return $v ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function gotSearch(string $q, int $limit = 25): array
    {
        $v = $this->gotVersion();
        if (!$v) { return []; }
        $q = trim($q);
        if ($q === '') { return []; }
        if (ctype_digit($q)) {
            $st = $this->saas()->prepare("SELECT number, part, section, description, base_amount FROM got_items WHERE version_id = ? AND number = ?");
            $st->execute([$v['id'], (int)$q]);
        } else {
            $st = $this->saas()->prepare("SELECT number, part, section, description, base_amount FROM got_items WHERE version_id = ? AND description LIKE ? ORDER BY number LIMIT " . max(1, min(50, $limit)));
            $st->execute([$v['id'], '%' . $q . '%']);
        }
        return $st->fetchAll();
    }

    public function gotItem(int $versionId, int $number): ?array
    {
        $st = $this->saas()->prepare("SELECT number, description, base_amount FROM got_items WHERE version_id = ? AND number = ?");
        $st->execute([$versionId, $number]);
        return $st->fetch() ?: null;
    }

    /**
     * Prüft den Faktor nach §§ 2, 4, 5 GOT. Gibt eine Fehlermeldung zurück oder null.
     *  - regulär: 1,0 bis 3,0 (§ 2 Abs. 1)
     *  - Notdienst: 2,0 bis 4,0 (§ 4 Abs. 1)
     *  - Vereinbarung: Über-/Unterschreitung nur mit vorab in Textform getroffener Vereinbarung (§ 5 Abs. 1) – Begründung Pflicht
     */
    public static function factorError(string $mode, float $factor, string $reason, bool $agreementConfirmed): ?string
    {
        if ($factor <= 0 || $factor > 10) { return 'Ungültiger Faktor.'; }
        return match ($mode) {
            'regular'      => ($factor < 1.0 || $factor > 3.0) ? 'Regulär ist nur das Einfache bis Dreifache zulässig (§ 2 Abs. 1 GOT). Für Abweichungen „Vereinbarung (§ 5)“ wählen.' : null,
            'notdienst'    => ($factor < 2.0 || $factor > 4.0) ? 'Im Notdienst gilt das Zweifache bis Vierfache (§ 4 Abs. 1 GOT).' : null,
            'vereinbarung' => (!$agreementConfirmed || trim($reason) === '') ? 'Abweichende Sätze nur mit vorab in Textform getroffener Vereinbarung und Begründung (§ 5 Abs. 1 GOT).' : null,
            default        => 'Unbekannte Abrechnungsart.',
        };
    }

    public function gotPositions(int $recordId): array
    {
        $this->ensure();
        return $this->db->fetchAll("SELECT * FROM `{$this->db->prefix('vet_got_positions')}` WHERE record_id = ? ORDER BY id", [$recordId]);
    }

    public function addGotPosition(array $record, int $number, float $factor, float $qty, string $mode, string $reason, bool $agreement, int $userId): int
    {
        $this->ensure();
        if (!empty($record['invoice_id'])) { throw new \RuntimeException('Für diese Konsultation wurde bereits eine Rechnung erstellt.'); }
        $v = $this->gotVersion();
        if (!$v) { throw new \RuntimeException('Kein aktiver GOT-Katalog – bitte den Plattform-Betreiber kontaktieren.'); }
        if ($mode === 'notdienst' && empty($record['emergency'])) { throw new \RuntimeException('Notdienst-Sätze nur bei einer als Notdienst erfassten Konsultation (§ 4 GOT).'); }
        if ($err = self::factorError($mode, $factor, $reason, $agreement)) { throw new \RuntimeException($err); }
        if ($qty <= 0 || $qty > 1000) { throw new \RuntimeException('Ungültige Anzahl.'); }
        $item = $this->gotItem((int)$v['id'], $number);
        if (!$item) { throw new \RuntimeException('GOT-Nummer ' . $number . ' gibt es im aktiven Katalog nicht.'); }
        $amount = round((float)$item['base_amount'] * $factor * $qty, 2);
        return (int)$this->db->insert(
            "INSERT INTO `{$this->db->prefix('vet_got_positions')}` (record_id, version_id, got_number, description, base_amount, factor, quantity, amount, mode, reason, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [(int)$record['id'], (int)$v['id'], $number, $item['description'], (float)$item['base_amount'], $factor, $qty, $amount, $mode, $reason !== '' ? mb_substr($reason, 0, 500) : null, $userId]);
    }

    public function deleteGotPosition(array $record, int $posId): bool
    {
        if (!empty($record['invoice_id'])) { return false; }
        return $this->db->execute("DELETE FROM `{$this->db->prefix('vet_got_positions')}` WHERE id = ? AND record_id = ?", [$posId, (int)$record['id']]) > 0;
    }

    public function setEmergencyFee(int $recordId, bool $waived, string $reason): void
    {
        $this->db->execute("UPDATE `{$this->db->prefix('vet_records')}` SET emergency_fee_waived = ?, emergency_waive_reason = ? WHERE id = ? AND invoice_id IS NULL",
            [$waived ? 1 : 0, $waived ? mb_substr($reason, 0, 500) : null, $recordId]);
    }

    /**
     * Baut die Rechnungspositionen nach § 7 Abs. 4 GOT. Prüft Pflichtangaben (Tierart, Diagnose/Grund).
     * Notdienstgebühr (§ 4 Abs. 1 Satz 2) einmal je Konsultation, sofern nicht begründet erlassen (§ 4 Abs. 3).
     */
    public function invoicePositions(array $record, array $patient, float $taxRate): array
    {
        if (trim((string)$patient['species']) === '') { throw new \RuntimeException('Für die Rechnung fehlt die Tierart (§ 7 Abs. 4 Nr. 2 GOT) – bitte beim Tier eintragen.'); }
        if (trim((string)$record['diagnosis']) === '' && trim((string)$record['reason']) === '') { throw new \RuntimeException('Für die Rechnung fehlt Diagnose oder Grund der Konsultation (§ 7 Abs. 4 Nr. 3 GOT).'); }
        $positions = [];
        foreach ($this->gotPositions((int)$record['id']) as $p) {
            $f = rtrim(rtrim(number_format((float)$p['factor'], 2, ',', ''), '0'), ',');
            $desc = 'GOT Nr. ' . $p['got_number'] . ' – ' . $p['description'] . ' (' . $f . '-fach' . ($p['mode'] === 'notdienst' ? ', Notdienst' : ($p['mode'] === 'vereinbarung' ? ', Vereinbarung § 5' : '')) . ')';
            $positions[] = [
                'description' => mb_substr($desc, 0, 500),
                'quantity'    => (float)$p['quantity'],
                'unit_price'  => round((float)$p['base_amount'] * (float)$p['factor'], 2),
                'tax_rate'    => $taxRate,
                'total'       => (float)$p['amount'],
            ];
        }
        if (!$positions) { throw new \RuntimeException('Keine GOT-Positionen erfasst.'); }
        if (!empty($record['emergency']) && empty($record['emergency_fee_waived'])) {
            $positions[] = ['description' => 'Notdienstgebühr (§ 4 Abs. 1 Satz 2 GOT)', 'quantity' => 1.0, 'unit_price' => self::NOTDIENST_FEE, 'tax_rate' => $taxRate, 'total' => self::NOTDIENST_FEE];
        }
        return $positions;
    }

    public function markInvoiced(int $recordId, int $invoiceId): void
    {
        $this->db->execute("UPDATE `{$this->db->prefix('vet_records')}` SET invoice_id = ? WHERE id = ? AND invoice_id IS NULL", [$invoiceId, $recordId]);
    }

    /* ───────────────────────── Übersicht ───────────────────────── */

    public function recentRecords(int $limit = 15): array
    {
        $this->ensure();
        return $this->db->fetchAll(
            "SELECT r.id, r.patient_id, r.visit_at, r.reason, r.diagnosis, r.emergency, r.invoice_id, p.name AS patient_name, p.species
             FROM `{$this->db->prefix('vet_records')}` r JOIN `{$this->db->prefix('patients')}` p ON p.id = r.patient_id
             ORDER BY r.visit_at DESC, r.id DESC LIMIT " . max(1, min(100, $limit)));
    }

    public function expiringBatches(int $days = 60): array
    {
        $this->ensure();
        return $this->db->fetchAll(
            "SELECT b.*, d.name, d.unit FROM `{$this->db->prefix('vet_drug_batches')}` b JOIN `{$this->db->prefix('vet_drugs')}` d ON d.id = b.drug_id
             WHERE b.qty_left > 0 AND b.expires_on IS NOT NULL AND b.expires_on <= DATE_ADD(CURDATE(), INTERVAL ? DAY) ORDER BY b.expires_on", [$days]);
    }
}
