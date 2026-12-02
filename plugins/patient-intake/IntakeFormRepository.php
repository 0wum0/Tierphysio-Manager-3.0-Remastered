<?php

declare(strict_types=1);

namespace Plugins\PatientIntake;

use App\Core\Database;

/** Eigene Anamnesebogen-Vorlagen der Praxis (Tabelle intake_forms). Fehler → leere Ergebnisse (öffentliches Formular darf nie brechen). */
class IntakeFormRepository
{
    public function __construct(private readonly Database $db) {}

    private function t(): string { return $this->db->prefix('intake_forms'); }

    /** @return array<int,array<string,mixed>> */
    public function all(): array
    {
        try { return $this->db->fetchAll("SELECT * FROM `" . $this->t() . "` ORDER BY title ASC"); }
        catch (\Throwable) { return []; }
    }

    public function find(int $id): ?array
    {
        try {
            $r = $this->db->fetch("SELECT * FROM `" . $this->t() . "` WHERE id = ? LIMIT 1", [$id]);
            return $r ?: null;
        } catch (\Throwable) { return null; }
    }

    public function create(string $title, string $description, string $schemaJson): int
    {
        $this->db->execute("INSERT INTO `" . $this->t() . "` (title, description, schema_json) VALUES (?,?,?)", [$title, $description, $schemaJson]);
        return (int)$this->db->lastInsertId();
    }

    public function update(int $id, string $title, string $description, string $schemaJson): void
    {
        $this->db->execute("UPDATE `" . $this->t() . "` SET title = ?, description = ?, schema_json = ? WHERE id = ?", [$title, $description, $schemaJson, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute("DELETE FROM `" . $this->t() . "` WHERE id = ?", [$id]);
    }
}
