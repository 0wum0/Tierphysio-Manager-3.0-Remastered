<?php

declare(strict_types=1);

namespace Saas\Services;

use Saas\Core\Database;

/**
 * GOT-Katalog (Gebührenordnung für Tierärztinnen und Tierärzte, GOT 2022) – Masterplan Phase 5.
 *
 * Grundsätze (verbindliche Inhaber-Entscheidung):
 *  - Inhalt ausschließlich aus der amtlichen Quelle gesetze-im-internet.de (XML-Ausgabe, BMJ/juris).
 *    Es wird nichts erfunden, ergänzt oder „korrigiert“ – Positionen und Beträge stammen 1:1 aus der Quelle.
 *  - Jeder Import ist eine eigene, unveränderliche Version (Prüfsumme, Stand, Build-Datum, Prüfbericht).
 *  - Nur eine Version ist aktiv; Aktivieren nur durch Superadmin. Abgerechnete Positionen in den Praxen
 *    speichern Nummer/Text/Betrag als Kopie – spätere Versionen ändern alte Rechnungen nie.
 *  - Validierung: lückenlose laufende Nummern 1..N, Beträge im amtlichen Format, Inhaltsübersicht stimmt
 *    mit den Abschnitten überein, jede Tabellenzeile ist eindeutig zugeordnet. Bei einem Fehler wird nichts gespeichert.
 */
class GotCatalogService
{
    /** Einzige zugelassene Download-Quelle (amtlich). */
    public const SOURCE_URL = 'https://www.gesetze-im-internet.de/got_2022/xml.zip';
    public const SOURCE_PAGE = 'https://www.gesetze-im-internet.de/got_2022/';
    private const MAX_ZIP_BYTES = 5 * 1024 * 1024;

    public function __construct(private readonly Database $db) {}

    /** Gleiche Definition wie saas-migrations/011_got_catalog.sql – additiv, idempotent. */
    public static function schemaSql(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS `got_versions` (
                `id`              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `title`           VARCHAR(190) NOT NULL,
                `source_url`      VARCHAR(255) NOT NULL,
                `source_sha256`   CHAR(64)     NOT NULL,
                `source_builddate` VARCHAR(20) NULL,
                `ausfertigung`    DATE         NULL,
                `stand`           VARCHAR(255) NULL,
                `fundstelle`      VARCHAR(120) NULL,
                `item_count`      INT UNSIGNED NOT NULL DEFAULT 0,
                `amount_sum`      DECIMAL(12,2) NOT NULL DEFAULT 0,
                `status`          ENUM('draft','active','retired') NOT NULL DEFAULT 'draft',
                `report`          MEDIUMTEXT   NULL,
                `imported_by`     VARCHAR(190) NULL,
                `imported_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `activated_by`    VARCHAR(190) NULL,
                `activated_at`    DATETIME     NULL,
                UNIQUE KEY `uq_got_sha` (`source_sha256`),
                KEY `idx_got_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `got_items` (
                `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `version_id`  INT UNSIGNED NOT NULL,
                `number`      INT UNSIGNED NOT NULL,
                `part`        VARCHAR(20)  NOT NULL DEFAULT '',
                `section`     VARCHAR(255) NOT NULL DEFAULT '',
                `description` TEXT         NOT NULL,
                `base_amount` DECIMAL(10,2) NOT NULL,
                UNIQUE KEY `uq_got_item` (`version_id`, `number`),
                KEY `idx_got_item_version` (`version_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `got_notes` (
                `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `version_id`   INT UNSIGNED NOT NULL,
                `after_number` INT UNSIGNED NOT NULL DEFAULT 0,
                `section`      VARCHAR(255) NOT NULL DEFAULT '',
                `text`         TEXT         NOT NULL,
                KEY `idx_got_note_version` (`version_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaSql() as $sql) {
            $this->db->execute($sql);
        }
    }

    public function versions(): array
    {
        $this->ensureSchema();
        return $this->db->fetchAll("SELECT id, title, source_url, source_sha256, source_builddate, ausfertigung, stand, fundstelle,
                                           item_count, amount_sum, status, imported_by, imported_at, activated_by, activated_at
                                    FROM got_versions ORDER BY id DESC");
    }

    public function version(int $id): array|false
    {
        $this->ensureSchema();
        return $this->db->fetch("SELECT * FROM got_versions WHERE id = ?", [$id]);
    }

    public function items(int $versionId, string $q = '', int $limit = 60): array
    {
        $params = [$versionId];
        $where  = '';
        $q = trim($q);
        if ($q !== '') {
            if (ctype_digit($q)) {
                $where = ' AND number = ?';
                $params[] = (int)$q;
            } else {
                $where = ' AND description LIKE ?';
                $params[] = '%' . $q . '%';
            }
        }
        return $this->db->fetchAll("SELECT number, part, section, description, base_amount FROM got_items
                                    WHERE version_id = ?{$where} ORDER BY number LIMIT " . max(1, min(2000, $limit)), $params);
    }

    /** Lädt die ZIP-Datei ausschließlich von der amtlichen Adresse. */
    public function download(): string
    {
        $body = false; $code = 0; $err = '';
        for ($try = 1; $try <= 3 && $code !== 200; $try++) {
            $ch = curl_init(self::SOURCE_URL);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT      => 'TheraPano GOT-Import',
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            if ($code !== 200 && $try < 3) { sleep(2); }
        }
        if (!is_string($body) || $code !== 200) {
            throw new \RuntimeException('Download von gesetze-im-internet.de fehlgeschlagen (HTTP ' . $code . ($err ? ', ' . $err : '') . '). Alternativ die Datei xml.zip dort herunterladen und hier hochladen.');
        }
        if (strlen($body) > self::MAX_ZIP_BYTES) {
            throw new \RuntimeException('Die Datei ist unerwartet groß – Import abgebrochen.');
        }
        return $body;
    }

    /**
     * Prüft die ZIP-Datei vollständig. Gibt ['ok'=>bool,'errors'=>[],'meta'=>[],'items'=>[],'notes'=>[],'checks'=>[]] zurück.
     * Speichert nichts.
     */
    public function parseZip(string $zipBytes): array
    {
        $res = ['ok' => false, 'errors' => [], 'warnings' => [], 'checks' => [], 'meta' => [], 'items' => [], 'notes' => []];
        $err = function (string $m) use (&$res) { $res['errors'][] = $m; };
        $chk = function (bool $ok, string $m) use (&$res) { $res['checks'][] = ['ok' => $ok, 'text' => $m]; if (!$ok) { $res['errors'][] = $m; } };
        /* Hinweis: Unstimmigkeit, die in der amtlichen Quelle selbst steht – wird nicht „repariert“, muss beim Aktivieren bestätigt werden */
        $warn = function (bool $ok, string $m) use (&$res) { $res['checks'][] = ['ok' => $ok, 'warn' => !$ok, 'text' => $m]; if (!$ok) { $res['warnings'][] = $m; } };

        if (strlen($zipBytes) < 100 || strlen($zipBytes) > self::MAX_ZIP_BYTES || !str_starts_with($zipBytes, "PK")) {
            $err('Keine gültige ZIP-Datei.');
            return $res;
        }
        if (!class_exists(\ZipArchive::class)) {
            $err('PHP-Erweiterung zip fehlt auf dem Server.');
            return $res;
        }
        $res['meta']['sha256'] = hash('sha256', $zipBytes);
        $tmp = tempnam(sys_get_temp_dir(), 'got');
        file_put_contents($tmp, $zipBytes);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            $err('ZIP-Datei lässt sich nicht öffnen.');
            return $res;
        }
        $xmlNames = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = (string)$zip->getNameIndex($i);
            if (str_ends_with(strtolower($n), '.xml')) { $xmlNames[] = $n; }
        }
        $chk(count($xmlNames) === 1, 'Genau eine XML-Datei im Archiv (' . count($xmlNames) . ')');
        $xml = count($xmlNames) === 1 ? (string)$zip->getFromName($xmlNames[0]) : '';
        $zip->close();
        @unlink($tmp);
        if ($res['errors']) { return $res; }

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        /* Keine externen Entitäten/DTD laden (XXE-Schutz) */
        $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $chk($loaded, 'XML lesbar');
        if (!$loaded) { return $res; }
        $xp = new \DOMXPath($doc);

        $root = $doc->documentElement;
        $res['meta']['builddate'] = $root ? $root->getAttribute('builddate') : '';
        $amtabk = trim((string)$xp->evaluate('string(//norm[1]/metadaten/amtabk)'));
        $jurabk = trim((string)$xp->evaluate('string(//norm[1]/metadaten/jurabk)'));
        $chk($amtabk === 'GOT' && str_starts_with($jurabk, 'GOT 2022'), 'Dokument ist die GOT 2022 (' . $jurabk . ')');
        $res['meta']['title']        = trim((string)$xp->evaluate('string(//norm[1]/metadaten/langue)')) ?: 'Gebührenordnung für Tierärztinnen und Tierärzte';
        $res['meta']['ausfertigung'] = trim((string)$xp->evaluate('string(//norm[1]/metadaten/ausfertigung-datum)'));
        $res['meta']['fundstelle']   = trim((string)$xp->evaluate('string(//norm[1]/metadaten/fundstelle/periodikum)') . ' ' . (string)$xp->evaluate('string(//norm[1]/metadaten/fundstelle/zitstelle)'));
        $stand = [];
        foreach ($xp->query('//norm[1]/metadaten/standangabe') as $sa) {
            $stand[] = trim($xp->evaluate('string(standtyp)', $sa) . ': ' . $xp->evaluate('string(standkommentar)', $sa));
        }
        $res['meta']['stand'] = implode(' · ', $stand);

        $anlage = null;
        foreach ($xp->query('//norm') as $norm) {
            if (trim((string)$xp->evaluate('string(metadaten/enbez)', $norm)) === 'Anlage') { $anlage = $norm; break; }
        }
        $chk($anlage !== null, 'Anlage „Gebührenverzeichnis“ vorhanden');
        if (!$anlage) { return $res; }

        $tables = $xp->query('.//table', $anlage);
        $chk($tables->length === 4, 'Aufbau: 3 Inhaltsübersichten + 1 Gebührenverzeichnis (' . $tables->length . ' Tabellen)');
        if ($tables->length !== 4) { return $res; }

        $cells = function (\DOMNode $row) use ($xp): array {
            $out = [];
            foreach ($xp->query('./entry', $row) as $e) {
                $out[] = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $e->textContent));
            }
            return $out;
        };

        /* Inhaltsübersicht: Abschnitts-Startnummern sammeln */
        $tocStarts = [];
        for ($t = 0; $t < 3; $t++) {
            foreach ($xp->query('.//row', $tables->item($t)) as $row) {
                $c = array_values(array_filter($cells($row), fn($x) => $x !== ''));
                $last = end($c);
                if (count($c) >= 2 && preg_match('/^\d+$/', (string)$last)) {
                    $tocStarts[] = ['label' => $c[count($c) - 2], 'start' => (int)$last];
                }
            }
        }

        $part = '';
        $section = '';
        $expect = 1;
        $lastNo = 0;
        $headerSeen = false;
        $unclassified = 0;
        $badAmount = [];
        $gaps = [];
        $sum = 0.0;
        $headings = [];
        foreach ($xp->query('.//row', $tables->item(3)) as $row) {
            $c = array_values(array_filter($cells($row), fn($x) => $x !== ''));
            if (count($c) === 2 && $c[0] === 'Laufende Nummer' && $c[1] === 'Euro') { $headerSeen = true; continue; }
            if (count($c) === 0) { continue; }
            if (count($c) === 1) {
                $txt = $c[0];
                if ($txt === '') { continue; }
                if (preg_match('/^Teil [A-Z]$/u', $txt)) { $part = $txt; $section = ''; continue; }
                if (mb_strlen($txt) <= 160) {
                    $section = $txt;
                    $headings[] = ['text' => $txt, 'next' => $lastNo + 1];
                } else {
                    $res['notes'][] = ['after_number' => $lastNo, 'section' => $section, 'text' => $txt];
                }
                continue;
            }
            if (count($c) === 3 && preg_match('/^\d+$/', $c[0])) {
                $no = (int)$c[0];
                if ($no !== $expect) { $gaps[] = $expect . '→' . $no; }
                $expect = $no + 1;
                $lastNo = $no;
                $raw = $c[2];
                if (!preg_match('/^\d{1,3}(?:[ .\x{00A0}]\d{3})*,\d{2}$/u', $raw)) {
                    $badAmount[] = $no . ' („' . $raw . '“)';
                    continue;
                }
                $amount = (float)str_replace([' ', '.', "\u{00A0}", ','], ['', '', '', '.'], $raw);
                if ($amount <= 0 || $amount >= 100000) { $badAmount[] = $no . ' (' . $raw . ')'; continue; }
                if ($c[1] === '') { $unclassified++; continue; }
                $sum += $amount;
                $res['items'][] = ['number' => $no, 'part' => $part, 'section' => mb_substr($section, 0, 255), 'description' => $c[1], 'base_amount' => $amount];
                continue;
            }
            $unclassified++;
        }

        $n = count($res['items']);
        $chk($headerSeen, 'Spaltenkopf „Laufende Nummer / Euro“ gefunden');
        $chk($n > 500, $n . ' Positionen gelesen');
        $chk($gaps === [], $gaps ? 'Lücken/Sprünge in der Nummerierung: ' . implode(', ', array_slice($gaps, 0, 10)) : 'Laufende Nummern lückenlos 1 bis ' . $lastNo);
        $chk($n === $lastNo, 'Anzahl Positionen = höchste Nummer (' . $n . '/' . $lastNo . ')');
        $chk($badAmount === [], $badAmount ? 'Beträge nicht im amtlichen Format: ' . implode(', ', array_slice($badAmount, 0, 10)) : 'Alle Beträge im Format „1 234,56“ und > 0');
        $chk($unclassified === 0, $unclassified ? $unclassified . ' Tabellenzeilen nicht zuordenbar' : 'Jede Tabellenzeile zugeordnet (Position, Überschrift oder Hinweis)');

        /* Inhaltsübersicht ↔ Verzeichnis: Startnummern existieren, steigen je Teil monoton,
         * und wo ein Eintrag der Übersicht auch als Überschrift im Verzeichnis steht, beginnt sie genau dort. */
        $headingStart = [];
        foreach ($headings as $h) {
            $key = mb_strtolower(preg_replace('/^[\dA-Za-z]+[.)]\s*/u', '', $h['text']));
            $headingStart[$key][] = $h['next'];
        }
        $problems = [];
        $matched = 0;
        foreach ($tocStarts as $ts) {
            if ($ts['start'] < 1 || $ts['start'] > $lastNo) { $problems[] = $ts['label'] . ' (' . $ts['start'] . ' existiert nicht)'; continue; }
            $key = mb_strtolower(preg_replace('/^[\dA-Za-z]+[.)]\s*/u', '', $ts['label']));
            if (isset($headingStart[$key])) {
                if (in_array($ts['start'], $headingStart[$key], true)) { $matched++; }
                else { $problems[] = $ts['label'] . ' (Übersicht ' . $ts['start'] . ', Verzeichnis ' . implode('/', $headingStart[$key]) . ')'; }
            }
        }
        $chk(count($tocStarts) > 20 && $matched >= 10, 'Inhaltsübersicht gelesen (' . count($tocStarts) . ' Einträge, ' . $matched . ' Abschnittsanfänge bestätigt)');
        $warn($problems === [], $problems
            ? 'Abweichung in der amtlichen Quelle zwischen Inhaltsübersicht und Verzeichnis (unverändert übernommen): ' . implode(', ', array_slice($problems, 0, 8))
            : 'Inhaltsübersicht und Verzeichnis stimmen überein');
        $res['meta']['item_count'] = $n;
        $res['meta']['amount_sum'] = round($sum, 2);
        $res['meta']['note_count'] = count($res['notes']);
        $res['ok'] = $res['errors'] === [];
        return $res;
    }

    /** Speichert eine geprüfte Version als Entwurf. Gibt die neue Versions-ID zurück. */
    public function store(array $parsed, string $sourceUrl, string $by): int
    {
        if (empty($parsed['ok'])) {
            throw new \RuntimeException('Prüfung nicht bestanden – nichts gespeichert.');
        }
        $this->ensureSchema();
        $m = $parsed['meta'];
        if ($this->db->fetchColumn("SELECT id FROM got_versions WHERE source_sha256 = ?", [$m['sha256']])) {
            throw new \RuntimeException('Genau diese Datei (gleiche Prüfsumme) ist bereits importiert.');
        }
        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        try {
            $report = json_encode(['checks' => $parsed['checks'], 'warnings' => $parsed['warnings'] ?? [], 'meta' => $m], JSON_UNESCAPED_UNICODE);
            $id = (int)$this->db->insert(
                "INSERT INTO got_versions (title, source_url, source_sha256, source_builddate, ausfertigung, stand, fundstelle, item_count, amount_sum, status, report, imported_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)",
                [mb_substr((string)$m['title'], 0, 190), mb_substr($sourceUrl, 0, 255), $m['sha256'], (string)($m['builddate'] ?? ''),
                 preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($m['ausfertigung'] ?? '')) ? $m['ausfertigung'] : null,
                 mb_substr((string)($m['stand'] ?? ''), 0, 255), mb_substr((string)($m['fundstelle'] ?? ''), 0, 120),
                 (int)$m['item_count'], (float)$m['amount_sum'], $report, mb_substr($by, 0, 190)]
            );
            $st = $pdo->prepare("INSERT INTO got_items (version_id, number, part, section, description, base_amount) VALUES (?, ?, ?, ?, ?, ?)");
            foreach ($parsed['items'] as $it) {
                $st->execute([$id, $it['number'], $it['part'], $it['section'], $it['description'], $it['base_amount']]);
            }
            $sn = $pdo->prepare("INSERT INTO got_notes (version_id, after_number, section, text) VALUES (?, ?, ?, ?)");
            foreach ($parsed['notes'] as $no) {
                $sn->execute([$id, $no['after_number'], mb_substr((string)$no['section'], 0, 255), $no['text']]);
            }
            /* Gegenprobe aus der Datenbank */
            $cnt = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM got_items WHERE version_id = ?", [$id]);
            $sum = (float)$this->db->fetchColumn("SELECT COALESCE(SUM(base_amount),0) FROM got_items WHERE version_id = ?", [$id]);
            if ($cnt !== (int)$m['item_count'] || abs($sum - (float)$m['amount_sum']) > 0.001) {
                throw new \RuntimeException('Gegenprobe nach dem Speichern fehlgeschlagen.');
            }
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Aktiviert eine Version; die bisher aktive wird „abgelöst“ (bleibt lesbar für alte Abrechnungen). */
    public function activate(int $id, string $by): void
    {
        $v = $this->version($id);
        if (!$v) { throw new \RuntimeException('Version nicht gefunden.'); }
        if ($v['status'] === 'active') { return; }
        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        try {
            $this->db->execute("UPDATE got_versions SET status = 'retired' WHERE status = 'active'");
            $this->db->execute("UPDATE got_versions SET status = 'active', activated_by = ?, activated_at = NOW() WHERE id = ?", [mb_substr($by, 0, 190), $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Nur Entwürfe dürfen gelöscht werden (nie aktive oder abgelöste Versionen). */
    public function deleteDraft(int $id): bool
    {
        $v = $this->version($id);
        if (!$v || $v['status'] !== 'draft') { return false; }
        $this->db->execute("DELETE FROM got_items WHERE version_id = ?", [$id]);
        $this->db->execute("DELETE FROM got_notes WHERE version_id = ?", [$id]);
        $this->db->execute("DELETE FROM got_versions WHERE id = ? AND status = 'draft'", [$id]);
        return true;
    }
}
