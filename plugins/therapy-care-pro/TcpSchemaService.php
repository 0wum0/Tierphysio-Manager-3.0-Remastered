<?php

declare(strict_types=1);

namespace Plugins\TherapyCarePro;

use App\Core\Database;

/**
 * Stellt sicher, dass alle tcp_*-Tabellen des AKTUELLEN Tenants existieren.
 *
 * - Läuft nur mit gesetztem Tenant-Prefix (sonst würden ungeprefixte, geteilte Tabellen entstehen).
 * - Prüft exakte Tabellennamen (kein LIKE — `_` ist dort ein Platzhalter-Zeichen).
 * - Scheitert ein CREATE TABLE an einem Fremdschlüssel (1215/1005/150), wird es ohne FK-Klauseln wiederholt:
 *   Die Funktion ist wichtiger als die referentielle Absicherung auf DB-Ebene.
 */
class TcpSchemaService
{
    public const EXPECTED_TABLES = [
        'tcp_progress_categories',
        'tcp_progress_entries',
        'tcp_progress_media',
        'tcp_exercise_feedback',
        'tcp_reminder_templates',
        'tcp_reminder_queue',
        'tcp_reminder_logs',
        'tcp_therapy_reports',
        'tcp_exercise_library',
        'tcp_natural_therapy_types',
        'tcp_natural_therapy_entries',
        'tcp_timeline_meta',
        'tcp_portal_visibility',
    ];

    public function __construct(private readonly Database $db) {}

    /** @return string[] fehlende Tabellennamen (ohne Prefix) */
    public function missingTables(): array
    {
        $prefix = $this->db->getPrefix();
        if ($prefix === '') {
            return [];
        }
        $names = array_map(static fn(string $t): string => $prefix . $t, self::EXPECTED_TABLES);
        $in    = implode(',', array_fill(0, count($names), '?'));
        $rows  = $this->db->fetchAll(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)",
            $names
        );
        $have = [];
        foreach ($rows as $r) {
            $have[strtolower((string)($r['TABLE_NAME'] ?? $r['table_name'] ?? ''))] = true;
        }
        $missing = [];
        foreach (self::EXPECTED_TABLES as $t) {
            if (!isset($have[strtolower($prefix . $t)])) {
                $missing[] = $t;
            }
        }
        return $missing;
    }

    /**
     * Legt fehlende Tabellen an.
     * @return array{missing:string[], errors:string[]} Rest-Zustand NACH dem Versuch
     */
    public function ensure(bool $force = false): array
    {
        $errors = [];
        $prefix = $this->db->getPrefix();
        if ($prefix === '') {
            return ['missing' => [], 'errors' => []];
        }

        try {
            $missing = $this->missingTables();
        } catch (\Throwable $e) {
            $errors[] = 'Schema-Prüfung: ' . $e->getMessage();
            $missing  = self::EXPECTED_TABLES;
        }
        if (!$missing) {
            return ['missing' => [], 'errors' => []];
        }

        /* Fehlgeschlagene Reparatur nicht bei jedem Seitenaufruf neu versuchen (Controller erzwingt per $force). */
        $stamp = sys_get_temp_dir() . '/tcp_schema_fail_' . md5($prefix);
        if (!$force && is_file($stamp) && (time() - (int)filemtime($stamp)) < 600) {
            return ['missing' => $missing, 'errors' => ['Reparatur zuletzt fehlgeschlagen, nächster Versuch automatisch in Kürze']];
        }
        error_log('[TherapyCare Pro schema] fehlend (' . $prefix . '): ' . implode(', ', $missing));

        $files = glob(__DIR__ . '/migrations/*.sql') ?: [];
        sort($files);
        $pdo = $this->db->getPdo();

        foreach ($files as $file) {
            $sql = str_replace('{{PREFIX}}', $prefix, (string)file_get_contents($file));
            foreach ($this->splitSql($sql) as $stmt) {
                try {
                    $pdo->exec($stmt);
                } catch (\Throwable $e) {
                    $msg = $e->getMessage();
                    if (stripos($msg, 'already exists') !== false) {
                        continue;
                    }
                    $isFk = (bool)preg_match('/\b(1215|1005|1452|150)\b|foreign key/i', $msg);
                    if ($isFk && stripos($stmt, 'CREATE TABLE') === 0) {
                        $stripped = $this->stripForeignKeys($stmt);
                        try {
                            $pdo->exec($stripped);
                            error_log('[TherapyCare Pro schema] ohne FK angelegt: ' . substr($stmt, 0, 80));
                            continue;
                        } catch (\Throwable $e2) {
                            $msg = $e2->getMessage();
                        }
                    }
                    $errors[] = $msg . ' — ' . substr($stmt, 0, 90);
                    error_log('[TherapyCare Pro schema] ' . $msg . ' — SQL: ' . substr($stmt, 0, 200));
                }
            }
        }

        try {
            $missing = $this->missingTables();
        } catch (\Throwable) {
            // unverändert lassen
        }
        if ($missing) {
            @touch($stamp);
        } elseif (is_file($stamp)) {
            @unlink($stamp);
        }
        return ['missing' => $missing, 'errors' => $errors];
    }

    /** Entfernt `CONSTRAINT ... FOREIGN KEY (...) REFERENCES ... [ON DELETE/UPDATE ...]`-Klauseln aus einem CREATE TABLE. */
    private function stripForeignKeys(string $createSql): string
    {
        $out = preg_replace(
            '/,\s*CONSTRAINT\s+`[^`]+`\s+FOREIGN\s+KEY\s*\([^)]*\)\s+REFERENCES\s+`[^`]+`\s*\([^)]*\)(?:\s+ON\s+(?:DELETE|UPDATE)\s+(?:CASCADE|SET\s+NULL|RESTRICT|NO\s+ACTION))*/i',
            '',
            $createSql
        );
        return $out ?? $createSql;
    }

    /** Teilt SQL in Statements (versteht Kommentare und Strings). */
    private function splitSql(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                continue;
            }
            if ($ch === "'") {
                $current .= $ch;
                $i++;
                while ($i < $len) {
                    $q = $sql[$i];
                    $current .= $q;
                    $i++;
                    if ($q === '\\') {
                        if ($i < $len) { $current .= $sql[$i]; $i++; }
                        continue;
                    }
                    if ($q === "'") {
                        if (($sql[$i] ?? '') === "'") { $current .= $sql[$i]; $i++; continue; }
                        break;
                    }
                }
                continue;
            }
            if ($ch === ';') {
                $s = trim($current);
                if ($s !== '') { $statements[] = $s; }
                $current = '';
                $i++;
                continue;
            }
            $current .= $ch;
            $i++;
        }
        $s = trim($current);
        if ($s !== '') { $statements[] = $s; }
        return $statements;
    }
}
