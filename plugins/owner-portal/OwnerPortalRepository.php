<?php

declare(strict_types=1);

namespace Plugins\OwnerPortal;

use App\Core\Database;
use PDO;

class OwnerPortalRepository
{
    public function __construct(private readonly Database $db) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    /* ─── Portal Users ─── */

    public function findUserByEmail(string $email): ?array
    {
        $stmt = $this->db->query(
            "SELECT u.*, o.first_name, o.last_name, o.phone, o.street, o.zip, o.city
             FROM `{$this->t('owner_portal_users')}` u
             JOIN `{$this->t('owners')}` o ON o.id = u.owner_id
             WHERE u.email = ? LIMIT 1",
            [$email]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findUserById(int $id): ?array
    {
        $stmt = $this->db->query(
            "SELECT u.*, o.first_name, o.last_name, o.phone, o.street, o.zip, o.city
             FROM `{$this->t('owner_portal_users')}` u
             JOIN `{$this->t('owners')}` o ON o.id = u.owner_id
             WHERE u.id = ? LIMIT 1",
            [$id]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findUserByInviteToken(string $token): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `{$this->t('owner_portal_users')}` WHERE invite_token = ? LIMIT 1",
            [$token]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function findUserByOwnerId(int $ownerId): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `{$this->t('owner_portal_users')}` WHERE owner_id = ? LIMIT 1",
            [$ownerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function createUser(array $data): int
    {
        $this->db->execute(
            "INSERT INTO `{$this->t('owner_portal_users')}` (owner_id, email, password_hash, is_active, invite_token, invite_expires)
             VALUES (?, ?, ?, ?, ?, ?)",
            [
                $data['owner_id'],
                $data['email'],
                $data['password_hash'] ?? null,
                $data['is_active'] ?? 1,
                $data['invite_token'] ?? null,
                $data['invite_expires'] ?? null,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function updateUser(int $id, array $data): void
    {
        $sets   = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $values = array_values($data);
        $values[] = $id;
        $this->db->execute("UPDATE `{$this->t('owner_portal_users')}` SET {$sets} WHERE id = ?", $values);
    }

    public function updateLastLogin(int $id): void
    {
        $this->db->execute(
            "UPDATE `{$this->t('owner_portal_users')}` SET last_login = NOW() WHERE id = ?",
            [$id]
        );
    }

    public function getAllPortalUsers(): array
    {
        $stmt = $this->db->query(
            "SELECT u.*, o.first_name, o.last_name
             FROM `{$this->t('owner_portal_users')}` u
             JOIN `{$this->t('owners')}` o ON o.id = u.owner_id
             ORDER BY o.last_name ASC, o.first_name ASC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getAllOwners(): array
    {
        $stmt = $this->db->query(
            "SELECT id, first_name, last_name, email
             FROM `{$this->t('owners')}`
             ORDER BY last_name ASC, first_name ASC"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ─── Rate Limiting ─── */

    public function countRecentAttempts(string $email, string $ip, int $minutes = 15): int
    {
        $stmt = $this->db->query(
            "SELECT COUNT(*) FROM `{$this->t('owner_portal_login_attempts')}`
             WHERE (email = ? OR ip = ?) AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)",
            [$email, $ip, $minutes]
        );
        return (int)$stmt->fetchColumn();
    }

    /**
     * Sekunden bis zur Entsperrung (0 = nicht gesperrt). Gleitendes Fenster:
     * gesperrt, solange in den letzten $minutes Minuten mindestens $maxEmail
     * Fehlversuche für diese E-Mail (oder $maxIp für diese IP) vorliegen.
     * Entsperrt wird, sobald der älteste dieser Versuche aus dem Fenster fällt.
     */
    public function secondsUntilUnlocked(string $email, string $ip, int $minutes = 15, int $maxEmail = 5, int $maxIp = 20): int
    {
        $wait = 0;
        foreach ([['email', $email, $maxEmail], ['ip', $ip, $maxIp]] as [$col, $val, $max]) {
            $offset = max(0, (int)$max - 1);
            $stmt = $this->db->query(
                "SELECT TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD(attempted_at, INTERVAL ? MINUTE))
                   FROM `{$this->t('owner_portal_login_attempts')}`
                  WHERE `{$col}` = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL ? MINUTE)
                  ORDER BY attempted_at DESC
                  LIMIT 1 OFFSET {$offset}",
                [$minutes, $val, $minutes]
            );
            $secs = $stmt->fetchColumn();
            if ($secs !== false) {
                $wait = max($wait, (int)$secs);
            }
        }
        return max(0, $wait);
    }

    /** Nach erfolgreicher Anmeldung: Fehlversuche dieser E-Mail vergessen. */
    public function clearAttempts(string $email): void
    {
        $this->db->execute(
            "DELETE FROM `{$this->t('owner_portal_login_attempts')}` WHERE email = ?",
            [$email]
        );
    }

    public function logLoginAttempt(string $email, string $ip): void
    {
        $this->db->execute(
            "INSERT INTO `{$this->t('owner_portal_login_attempts')}` (email, ip) VALUES (?, ?)",
            [$email, $ip]
        );
    }

    public function cleanOldAttempts(): void
    {
        $this->db->execute(
            "DELETE FROM `{$this->t('owner_portal_login_attempts')}` WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
    }

    /* ─── Pets (patients belonging to owner) ─── */

    public function getPetsByOwnerId(int $ownerId): array
    {
        $stmt = $this->db->query(
            "SELECT p.*,
                    (SELECT MAX(t.entry_date) FROM `{$this->t('patient_timeline')}` t WHERE t.patient_id = p.id) AS last_treatment
             FROM `{$this->t('patients')}` p
             WHERE p.owner_id = ?
             ORDER BY p.name ASC",
            [$ownerId]
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getPetByIdAndOwner(int $patientId, int $ownerId): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `{$this->t('patients')}` WHERE id = ? AND owner_id = ? LIMIT 1",
            [$patientId, $ownerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function updatePet(int $patientId, array $data): void
    {
        $allowed = ['name', 'species', 'breed', 'birth_date', 'gender', 'color', 'chip_number', 'photo'];
        $sets    = [];
        $values  = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $sets[]  = "`$col` = ?";
                $values[] = $data[$col];
            }
        }
        if (empty($sets)) return;
        $values[] = $patientId;
        $this->db->execute('UPDATE `' . $this->t('patients') . '` SET ' . implode(', ', $sets) . ' WHERE id = ?', $values);
    }

    public function findOwnerPortalUserByOwnerId(int $ownerId): ?array
    {
        $stmt = $this->db->query(
            "SELECT u.*, o.first_name, o.last_name FROM `{$this->t('owner_portal_users')}` u JOIN `{$this->t('owners')}` o ON o.id = u.owner_id WHERE u.owner_id = ? LIMIT 1",
            [$ownerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getPetTimeline(int $patientId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT t.*, u.name AS user_name,
                        tt.name AS treatment_type_name, tt.color AS treatment_type_color
                 FROM `{$this->t('patient_timeline')}` t
                 LEFT JOIN `{$this->t('users')}` u ON u.id = t.user_id
                 LEFT JOIN `{$this->t('treatment_types')}` tt ON tt.id = t.treatment_type_id
                 WHERE t.patient_id = ?
                 ORDER BY t.entry_date DESC",
                [$patientId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            try {
                $stmt = $this->db->query(
                    "SELECT t.*, u.name AS user_name
                     FROM `{$this->t('patient_timeline')}` t
                     LEFT JOIN `{$this->t('users')}` u ON u.id = t.user_id
                     WHERE t.patient_id = ?
                     ORDER BY t.entry_date DESC",
                    [$patientId]
                );
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable) {
                return [];
            }
        }
    }

    /* ─── Invoices ─── */

    public function getInvoicesByOwnerId(int $ownerId): array
    {
        $stmt = $this->db->query(
            "SELECT i.*, p.name AS patient_name
             FROM `{$this->t('invoices')}` i
             LEFT JOIN `{$this->t('patients')}` p ON p.id = i.patient_id
             WHERE i.owner_id = ?
             ORDER BY i.issue_date DESC",
            [$ownerId]
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getInvoiceByIdAndOwner(int $invoiceId, int $ownerId): ?array
    {
        $stmt = $this->db->query(
            "SELECT i.*, p.name AS patient_name
             FROM `{$this->t('invoices')}` i
             LEFT JOIN `{$this->t('patients')}` p ON p.id = i.patient_id
             WHERE i.id = ? AND i.owner_id = ? LIMIT 1",
            [$invoiceId, $ownerId]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /* ─── Appointments ─── */

    public function getAppointmentsByOwnerId(int $ownerId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT a.*, p.name AS patient_name,
                        tt.name AS treatment_type_name, tt.color AS treatment_type_color
                 FROM `{$this->t('appointments')}` a
                 LEFT JOIN `{$this->t('patients')}` p ON p.id = a.patient_id
                 LEFT JOIN `{$this->t('treatment_types')}` tt ON tt.id = a.treatment_type_id
                 WHERE a.owner_id = ?
                 ORDER BY a.start_at DESC",
                [$ownerId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /* ─── Exercises ─── */

    public function getExercisesByPatient(int $patientId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT * FROM `{$this->t('pet_exercises')}` WHERE patient_id = ? AND is_active = 1 ORDER BY sort_order ASC, id ASC",
                [$patientId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    public function getExerciseById(int $id): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `{$this->t('pet_exercises')}` WHERE id = ? LIMIT 1",
            [$id]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function createExercise(array $data): int
    {
        $this->db->execute(
            "INSERT INTO `{$this->t('pet_exercises')}` (patient_id, title, description, video_url, image, sort_order, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)",
            [
                $data['patient_id'],
                $data['title'],
                $data['description'] ?? null,
                $data['video_url'] ?? null,
                $data['image'] ?? null,
                $data['sort_order'] ?? 0,
                $data['created_by'] ?? null,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function updateExercise(int $id, array $data): void
    {
        $sets   = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $values = array_values($data);
        $values[] = $id;
        $this->db->execute("UPDATE `{$this->t('pet_exercises')}` SET {$sets} WHERE id = ?", $values);
    }

    public function deleteExercise(int $id): void
    {
        $this->db->execute("DELETE FROM `{$this->t('pet_exercises')}` WHERE id = ?", [$id]);
    }

    public function getAllExercisesForPatients(array $patientIds): array
    {
        if (empty($patientIds)) return [];
        try {
            $placeholders = implode(',', array_fill(0, count($patientIds), '?'));
            $stmt = $this->db->query(
                "SELECT e.*, p.name AS patient_name
                 FROM `{$this->t('pet_exercises')}` e
                 JOIN `{$this->t('patients')}` p ON p.id = e.patient_id
                 WHERE e.patient_id IN ({$placeholders}) AND e.is_active = 1
                 ORDER BY p.name ASC, e.sort_order ASC",
                $patientIds
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /* ─── Homework Plans ─── */

    public function getHomeworkPlansByPatient(int $patientId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT hp.*, u.name AS created_by_name
                 FROM `{$this->t('portal_homework_plans')}` hp
                 LEFT JOIN `{$this->t('users')}` u ON u.id = hp.created_by
                 WHERE hp.patient_id = ?
                 ORDER BY hp.plan_date DESC, hp.id DESC",
                [$patientId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    public function getHomeworkPlanById(int $id): ?array
    {
        $stmt = $this->db->query(
            "SELECT hp.*, u.name AS created_by_name
             FROM `{$this->t('portal_homework_plans')}` hp
             LEFT JOIN `{$this->t('users')}` u ON u.id = hp.created_by
             WHERE hp.id = ? LIMIT 1",
            [$id]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function getHomeworkPlansByOwner(int $ownerId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT hp.*, p.name AS patient_name
                 FROM `{$this->t('portal_homework_plans')}` hp
                 JOIN `{$this->t('patients')}` p ON p.id = hp.patient_id
                 WHERE hp.owner_id = ? AND hp.status = 'active'
                 ORDER BY hp.plan_date DESC",
                [$ownerId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    public function createHomeworkPlan(array $data): int
    {
        $this->db->execute(
            "INSERT INTO `{$this->t('portal_homework_plans')}`
             (patient_id, owner_id, plan_date, physio_principles, short_term_goals,
              long_term_goals, therapy_means, general_notes, next_appointment, therapist_name,
              status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [
                $data['patient_id'],
                $data['owner_id'],
                $data['plan_date'],
                $data['physio_principles'] ?? null,
                $data['short_term_goals'] ?? null,
                $data['long_term_goals'] ?? null,
                $data['therapy_means'] ?? null,
                $data['general_notes'] ?? null,
                $data['next_appointment'] ?? null,
                $data['therapist_name'] ?? null,
                $data['status'] ?? 'active',
                $data['created_by'] ?? null,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function updateHomeworkPlan(int $id, array $data): void
    {
        $sets   = implode(', ', array_map(fn($k) => "`{$k}` = ?", array_keys($data)));
        $values = array_values($data);
        $values[] = $id;
        $this->db->execute("UPDATE `{$this->t('portal_homework_plans')}` SET {$sets} WHERE id = ?", $values);
    }

    public function deleteHomeworkPlan(int $id): void
    {
        $this->db->execute("DELETE FROM `{$this->t('portal_homework_plans')}` WHERE id = ?", [$id]);
    }

    /* ─── Homework Plan Tasks ─── */

    public function getTasksByPlan(int $planId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT * FROM `{$this->t('portal_homework_plan_tasks')}` WHERE plan_id = ? ORDER BY sort_order ASC, id ASC",
                [$planId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    public function saveTasksForPlan(int $planId, array $tasks): void
    {
        $this->db->execute("DELETE FROM `{$this->t('portal_homework_plan_tasks')}` WHERE plan_id = ?", [$planId]);
        foreach ($tasks as $i => $task) {
            if (empty(trim($task['title'] ?? ''))) continue;
            $this->db->execute(
                "INSERT INTO `{$this->t('portal_homework_plan_tasks')}`
                 (plan_id, template_id, title, description, frequency, duration, therapist_notes, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $planId,
                    $task['template_id'] ?? null,
                    trim($task['title']),
                    $task['description'] ?? null,
                    $task['frequency'] ?? null,
                    $task['duration'] ?? null,
                    $task['therapist_notes'] ?? null,
                    $i,
                ]
            );
        }
    }

    /**
     * Findet eine aktive Vorlage mit exakt gleichem Titel (case-insensitiv),
     * um beim automatischen Anlegen keine Duplikate zu erzeugen.
     */
    public function findTemplateByTitle(string $title): ?array
    {
        $stmt = $this->db->query(
            "SELECT * FROM `{$this->t('homework_templates')}` WHERE LOWER(title) = LOWER(?) AND is_active = 1 LIMIT 1",
            [$title]
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Legt aus einer frei getippten Plan-Aufgabe eine wiederverwendbare
     * Vorlage an. Häufigkeit/Dauer sind im Plan-Formular Freitext, die
     * homework_templates-Tabelle verlangt aber ENUM-Werte — daher
     * Best-Effort-Mapping mit sinnvollen Fallbacks.
     */
    public function createTemplateFromTask(array $task): int
    {
        $frequencyText = (string)($task['frequency'] ?? '');
        $frequency = 'as_needed';
        if (preg_match('/wöchentlich|woche\b/i', $frequencyText)) {
            $frequency = 'weekly';
        } elseif (preg_match('/3\s*x|dreimal/i', $frequencyText)) {
            $frequency = 'three_times_daily';
        } elseif (preg_match('/2\s*x|zweimal/i', $frequencyText)) {
            $frequency = 'twice_daily';
        } elseif (preg_match('/täglich|tgl\b/i', $frequencyText)) {
            $frequency = 'daily';
        } elseif (preg_match('/bedarf/i', $frequencyText)) {
            $frequency = 'as_needed';
        }

        $durationText  = (string)($task['duration'] ?? '');
        $durationValue = 1;
        if (preg_match('/(\d+)/', $durationText, $m)) {
            $durationValue = max(1, (int)$m[1]);
        }
        $durationUnit = 'minutes';
        if (preg_match('/stunde/i', $durationText)) {
            $durationUnit = 'hours';
        } elseif (preg_match('/tag/i', $durationText)) {
            $durationUnit = 'days';
        } elseif (preg_match('/woche/i', $durationText)) {
            $durationUnit = 'weeks';
        }

        $description = trim((string)($task['description'] ?? ''));
        if ($description === '') {
            $description = (string)($task['title'] ?? '');
        }

        $this->db->execute(
            "INSERT INTO `{$this->t('homework_templates')}`
             (title, description, category, category_emoji, frequency, duration_value, duration_unit, therapist_notes, is_active)
             VALUES (?, ?, 'sonstiges', '📝', ?, ?, ?, ?, 1)",
            [
                (string)($task['title'] ?? ''),
                $description,
                $frequency,
                $durationValue,
                $durationUnit,
                $task['therapist_notes'] ?? null,
            ]
        );
        return (int)$this->db->lastInsertId();
    }

    public function getAllHomeworkTemplates(): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT * FROM `{$this->t('homework_templates')}` WHERE is_active = 1 ORDER BY category ASC, title ASC"
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /* ─── Homework Checklist ─── */

    public function getChecksForPlan(int $planId, int $ownerId): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT task_id, checked FROM `{$this->t('portal_homework_task_checks')}` WHERE plan_id = ? AND owner_id = ?",
                [$planId, $ownerId]
            );
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map  = [];
            foreach ($rows as $r) { $map[(int)$r['task_id']] = (bool)$r['checked']; }
            return $map;
        } catch (\Throwable) {
            return [];
        }
    }

    public function setTaskCheck(int $taskId, int $planId, int $ownerId, bool $checked): void
    {
        $checkedAt = $checked ? date('Y-m-d H:i:s') : null;
        $this->withTable('005_homework_checklist.sql', fn() => $this->db->execute(
            "INSERT INTO `{$this->t('portal_homework_task_checks')}` (task_id, plan_id, owner_id, checked, checked_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE checked = VALUES(checked), checked_at = VALUES(checked_at), updated_at = NOW()",
            [$taskId, $planId, $ownerId, $checked ? 1 : 0, $checkedAt]
        ));
    }

    /**
     * Führt $fn aus; fehlt die Tabelle (MySQL 1146), wird sie aus der genannten
     * Plugin-Migration angelegt und $fn einmal wiederholt.
     * Hintergrund: Migration 005 schlug bis 04.12.2026 bei allen Tenants außer dem
     * ersten fehl (DB-weit doppelter Constraint-Name) – und die Migrationen laufen
     * nur bei Praxis-Logins, nicht bei App-Aufrufen.
     */
    private function withTable(string $migration, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\PDOException $e) {
            $missing = (int)($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), "doesn't exist");
            if (!$missing) throw $e;
            $sql = (string)file_get_contents(__DIR__ . '/migrations/' . $migration);
            $this->db->getPdo()->exec(str_replace('{PREFIX}', $this->db->getPrefix(), $sql));
            return $fn();
        }
    }

    /* ─── Check Notifications (for admin + Flutter polling) ─── */

    public function createCheckNotification(array $data): void
    {
        try {
            $this->withTable('006_check_notifications.sql', fn() => $this->db->execute(
                "INSERT INTO `{$this->t('portal_check_notifications')}`
                 (owner_id, patient_id, task_id, exercise_id, plan_id, task_title, owner_name, pet_name, type, checked)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [
                    $data['owner_id'],
                    $data['patient_id'],
                    $data['task_id']     ?? null,
                    $data['exercise_id'] ?? null,
                    $data['plan_id']     ?? null,
                    $data['task_title'],
                    $data['owner_name'],
                    $data['pet_name'],
                    $data['type'] ?? 'homework',
                    $data['checked'] ? 1 : 0,
                ]
            ));
        } catch (\Throwable) {}
    }

    /** Returns count of unread check-notifications (for badge) */
    public function countUnreadCheckNotifications(): int
    {
        try {
            $stmt = $this->db->query(
                "SELECT COUNT(*) FROM `{$this->t('portal_check_notifications')}` WHERE read_at IS NULL"
            );
            return (int)$stmt->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Returns recent check-notifications for admin panel */
    public function getCheckNotifications(int $limit = 50): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT n.*,
                        o.first_name, o.last_name
                 FROM `{$this->t('portal_check_notifications')}` n
                 LEFT JOIN `{$this->t('owners')}` o ON o.id = n.owner_id
                 ORDER BY n.created_at DESC
                 LIMIT " . $limit
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Returns notifications for a specific patient (for Patienten-Akte tab) */
    public function getCheckNotificationsForPatient(int $patientId, int $limit = 100): array
    {
        try {
            $stmt = $this->db->query(
                "SELECT n.*,
                        o.first_name, o.last_name
                 FROM `{$this->t('portal_check_notifications')}` n
                 LEFT JOIN `{$this->t('owners')}` o ON o.id = n.owner_id
                 WHERE n.patient_id = ?
                 ORDER BY n.created_at DESC
                 LIMIT " . $limit,
                [$patientId]
            );
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }
    }

    /** Mark all check-notifications as read */
    public function markCheckNotificationsRead(): void
    {
        try {
            $this->db->execute(
                "UPDATE `{$this->t('portal_check_notifications')}` SET read_at = NOW() WHERE read_at IS NULL"
            );
        } catch (\Throwable) {}
    }

    /** Get count of new check-notifications since timestamp (for Flutter polling) */
    public function countNewCheckNotificationsSince(string $since): int
    {
        try {
            $stmt = $this->db->query(
                "SELECT COUNT(*) FROM `{$this->t('portal_check_notifications')}` WHERE created_at > ?",
                [$since]
            );
            return (int)$stmt->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function getOwnerWithPetByOwnerId(int $ownerId): ?array
    {
        try {
            $stmt = $this->db->query(
                "SELECT o.first_name, o.last_name FROM `{$this->t('owners')}` o WHERE o.id = ? LIMIT 1",
                [$ownerId]
            );
            return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function getPatientNameById(int $patientId): string
    {
        try {
            $stmt = $this->db->query(
                "SELECT name FROM `{$this->t('patients')}` WHERE id = ? LIMIT 1",
                [$patientId]
            );
            return (string)($stmt->fetchColumn() ?: '');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Letzte Aktivitäten des Besitzers: abgehakte Aufgaben + gesendete Smart-Erinnerungen.
     * Für das "Letzte Aktivität" Widget im Owner Dashboard.
     */
    public function getRecentActivityForOwner(int $ownerId, int $limit = 5): array
    {
        try {
            return $this->db->fetchAll(
                "SELECT
                    'check' AS activity_type,
                    task_title AS title,
                    pet_name,
                    created_at
                 FROM `{$this->t('portal_check_notifications')}`
                 WHERE owner_id = ?
                 ORDER BY created_at DESC
                 LIMIT ?",
                [$ownerId, $limit]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Zusammenfassung der Smart-Reminder-Logs für den Besitzer.
     */
    public function getSmartReminderSummaryForOwner(int $ownerId): array
    {
        try {
            $t = $this->t('portal_smart_reminders');
            return $this->db->fetchAll(
                "SELECT type, COUNT(*) AS count, MAX(sent_at) AS last_sent
                 FROM `{$t}`
                 WHERE owner_id = ? AND status = 'sent'
                 GROUP BY type",
                [$ownerId]
            );
        } catch (\Throwable) {
            return [];
        }
    }
}
