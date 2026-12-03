<?php

declare(strict_types=1);

/**
 * Automatische Tests für die CI (GitHub Actions) — ohne Datenbank, ohne Netzwerk.
 * Aufruf: php tests/ci/run_tests.php
 * Jeder Test ist eine Closure; ein Fehler (Exception) = Test rot. Exit-Code 1, wenn ein Test rot ist.
 *
 * Abgedeckt sind die Stellen, an denen es im Dezember 2026 live gebrannt hat:
 * Mahnwesen (Fehler 500 durch created_by), Mail-Fehlermeldungen, PDF-Schriftzüge pro Praxis,
 * Prüfadresse /healthz.php.
 */

$root = dirname(__DIR__, 2);
$tmp  = sys_get_temp_dir() . '/tp-ci-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/uploads', 0777, true);

define('ROOT_PATH', $root);
define('APP_PATH', $root . '/app');
define('PUBLIC_PATH', $root . '/public');
define('STORAGE_PATH', $tmp);           // tenant_storage_path() fällt ohne App-Container hierauf zurück
define('TEMPLATES_PATH', $root . '/templates');
define('PLUGINS_PATH', $root . '/plugins');

require $root . '/vendor/autoload.php';
if (is_file($root . '/app/helpers.php')) {
    require_once $root . '/app/helpers.php';
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$tests = [];

/* ── Mahnwesen: created_by darf nie eine ungültige Benutzer-ID sein (sonst Fremdschlüssel → Fehler 500) ── */
$tests['Mahnwesen: Erinnerung mit unbekanntem Benutzer wird ohne Ersteller gespeichert'] = function (): void {
    $db = new class extends \App\Core\Database {
        public array $executed = [];
        public array $users = [7];
        public function __construct() {}
        public function prefix(string $table): string { return 't_demo_' . $table; }
        public function fetch(string $sql, array $params = []): array|false
        {
            if (str_contains($sql, 't_demo_users')) {
                return in_array((int)$params[0], $this->users, true) ? ['id' => (int)$params[0]] : false;
            }
            return false;
        }
        public function execute(string $sql, array $params = []): int { $this->executed[] = [$sql, $params]; return 1; }
        public function lastInsertId(): string { return '42'; }
    };
    $repo = new \App\Repositories\ReminderDunningRepository($db);

    foreach ([0, null, 999] as $bad) {
        $db->executed = [];
        $id = $repo->createReminder(['invoice_id' => 5, 'due_date' => '2026-12-10', 'notes' => '', 'created_by' => $bad]);
        check($id === 42, 'createReminder soll die neue ID liefern');
        check(end($db->executed)[1][4] === null, 'created_by muss NULL sein bei Benutzer ' . var_export($bad, true));
    }
    $db->executed = [];
    $repo->createReminder(['invoice_id' => 5, 'created_by' => 7]);
    check(end($db->executed)[1][4] === 7, 'gültiger Benutzer muss gespeichert werden');

    $db->executed = [];
    $repo->createDunning(['invoice_id' => 5, 'level' => 2, 'created_by' => 999]);
    check(end($db->executed)[1][5] === null, 'Mahnung: created_by muss NULL sein bei unbekanntem Benutzer');
};

/* ── PDF-Schriftzüge: eigenes Bild der Praxis vs. gemeinsames Standardbild ── */
$tests['PDF: Schriftzug-Pfade (eigenes Bild, Standard, Rückfall, kein Pfad-Ausbruch)'] = function () use ($root, $tmp): void {
    $ref = new ReflectionClass(\App\Services\PdfService::class);
    $pdf = $ref->newInstanceWithoutConstructor();
    $m   = $ref->getMethod('resolveAssetImg');
    $m->setAccessible(true);

    file_put_contents($tmp . '/uploads/pdf-rechnung-test.png', 'x');
    $own = $m->invoke($pdf, 'uploads/pdf-rechnung-test.png', 'rechnung-script.png');
    check(realpath($own) === realpath($tmp . '/uploads/pdf-rechnung-test.png'), 'eigenes Bild muss aus dem Praxis-Ordner kommen: ' . $own);

    $missing = $m->invoke($pdf, 'uploads/gibt-es-nicht.png', 'rechnung-script.png');
    check($missing === $root . '/public/assets/img/rechnung-script.png', 'fehlendes eigenes Bild → Standardbild');

    $legacy = $m->invoke($pdf, 'rechnung-script.png');
    check($legacy === $root . '/public/assets/img/rechnung-script.png', 'alter Wert → gemeinsames Standardbild');
    check(is_file($legacy), 'Standardbild rechnung-script.png muss im Repo liegen');

    $evil = $m->invoke($pdf, '../../../etc/passwd');
    check($evil === $root . '/public/assets/img/passwd', 'Pfad-Ausbruch muss auf basename reduziert werden');
    $evil2 = $m->invoke($pdf, 'uploads/../../secret.txt');
    check(str_ends_with($evil2, '/uploads/secret.txt') || str_ends_with($evil2, 'rechnung-script.png') || str_ends_with($evil2, '/secret.txt'), 'uploads/..-Ausbruch muss auf basename reduziert werden');
    check(!str_contains($evil2, '..'), 'kein ".." im aufgelösten Pfad');
};

/* ── Mail: Fehlermeldung enthält die Antwort des Servers, nicht nur die Kurzfassung ── */
$tests['Mail: getLastError liefert Details des Mailservers'] = function (): void {
    $settings = new class extends \App\Repositories\SettingsRepository {
        public function __construct() {}
        public function get(string $key, mixed $default = null): mixed { return $default; }
    };
    $mail = new \App\Services\MailService($settings);
    $ok = $mail->testConnection([
        'smtp_host' => '127.0.0.1', 'smtp_port' => 1, 'smtp_username' => '', 'smtp_password' => '',
        'smtp_encryption' => 'none', 'mail_from_address' => 'ci@example.com', 'mail_from_name' => 'CI',
    ], 'ziel@example.com');
    check($ok === false, 'Verbindung zu Port 1 muss scheitern');
    $err = $mail->getLastError();
    check($err !== '', 'Fehlermeldung darf nicht leer sein');
    check(str_contains($err, 'SMTP'), 'Fehlermeldung soll SMTP-Details enthalten: ' . $err);
};

/* ── Prüfadresse /healthz.php ── */
$tests['Health: /healthz.php liefert gültiges JSON mit Commit'] = function () use ($root): void {
    $out  = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/public/healthz.php'));
    $json = json_decode((string)$out, true);
    check(is_array($json), 'kein JSON: ' . $out);
    check(array_key_exists('commit', $json) && array_key_exists('ok', $json), 'Felder commit/ok fehlen');
    if (is_dir($root . '/.git')) {
        check(is_string($json['commit']) && preg_match('/^[0-9a-f]{40}$/', $json['commit']) === 1, 'Commit fehlt oder ungültig');
    }
};

/* ── Anamnesebogen: Befund-Uploads (Dateinamen säubern, nur gültige Einträge, kein Pfad-Ausbruch) ── */
$tests['Anamnesebogen: Befund-Dateien werden sicher benannt und gefiltert'] = function () use ($root, $tmp): void {
    require_once $root . '/plugins/patient-intake/IntakeController.php';
    $c = \Plugins\PatientIntake\IntakeController::class;
    check($c::cleanDocumentName('../../etc/Röntgen Hüfte.jpg', 'jpg') === 'Röntgen Hüfte.jpg', 'Pfad muss entfernt werden');
    check($c::cleanDocumentName('C:\\Users\\x\\OP<Bericht>.pdf', 'pdf') === 'OPBericht.pdf', 'Windows-Pfad/Sonderzeichen');
    check($c::cleanDocumentName("  ..  ", 'pdf') === 'Befund.pdf', 'leerer Name → Befund.pdf');
    check(mb_strlen($c::cleanDocumentName(str_repeat('a', 300) . '.pdf', 'pdf')) === 120, 'max. 120 Zeichen');

    $ref = new ReflectionClass($c);
    $obj = $ref->newInstanceWithoutConstructor();
    $m   = $ref->getMethod('submissionDocuments');
    $m->setAccessible(true);
    @mkdir($tmp . '/intake/docs', 0777, true);
    $good = 'befund_' . str_repeat('ab', 16) . '.pdf';
    file_put_contents($tmp . '/intake/docs/' . $good, '%PDF');
    $list = $m->invoke($obj, ['documents_json' => json_encode([
        ['file' => $good, 'name' => 'Röntgen.pdf', 'mime' => 'application/pdf', 'size' => 4],
        ['file' => '../../config/app.php', 'name' => 'x'],
        ['file' => 'befund_zz.php', 'name' => 'y'],
        ['file' => 'befund_' . str_repeat('cd', 16) . '.jpg', 'name' => 'fehlt.jpg', 'mime' => 'image/jpeg'],
    ])]);
    check(count($list) === 2, 'nur gültige Dateinamen dürfen durch: ' . count($list));
    check($list[0]['exists'] === true && $list[0]['index'] === 0, 'vorhandene Datei erkannt');
    check($list[1]['exists'] === false && $list[1]['index'] === 3 && $list[1]['is_image'] === true, 'fehlende Datei markiert, Index bleibt stabil');
    check($m->invoke($obj, ['documents_json' => null]) === [], 'ohne Befunde → leere Liste');
};

/* ── Hausaufgaben: Anlegen darf nach dem Speichern keinen TypeError werfen (lastInsertId ist ein String) ── */
$tests['Hausaufgaben: createPatientHomework liefert int (kein Fehler 500 nach dem Speichern)'] = function (): void {
    $db = new class extends \App\Core\Database {
        public array $q = [];
        public function __construct() {}
        public function prefix(string $table): string { return 't_demo_' . $table; }
        public function query(string $sql, array $params = []): \PDOStatement { $this->q[] = [$sql, $params]; return new \PDOStatement(); }
        public function lastInsertId(): string { return '17'; }
    };
    $repo = new \App\Repositories\HomeworkRepository($db);
    $id = $repo->createPatientHomework([
        'patient_id' => 8, 'title' => 'T', 'description' => 'D', 'category' => 'sonstiges', 'category_emoji' => '📌',
        'frequency' => 'daily', 'duration_value' => 10, 'duration_unit' => 'minutes', 'start_date' => '2026-12-03', 'assigned_by' => 1,
    ]);
    check($id === 17, 'ID muss als int 17 kommen');
    $del = new class extends \App\Core\Database {
        public function __construct() {}
        public function prefix(string $table): string { return 't_demo_' . $table; }
        public function query(string $sql, array $params = []): \PDOStatement {
            return new class extends \PDOStatement { public function rowCount(): int { return 1; } };
        }
    };
    $repo2 = new \App\Repositories\HomeworkRepository($del);
    check($repo2->deletePatientHomework(5) === true, 'Löschen muss true liefern (kein Fehler wegen fehlendem rowCount)');
    check($repo2->deletePatientHomework(5, 8) === true, 'Löschen mit Patient');
    check($repo2->updateStatus(5, 'completed') === true, 'Status setzen');
    check(str_contains($db->q[0][0], 't_demo_patient_homework'), 'Tabelle mit Praxis-Präfix');
};

/* ── Rechnungsentwurf aus Terminen: nur unberechnete Termine des Patienten verknüpfen ── */
$tests['Rechnung aus Terminen: Abfrage + Verknüpfung nur für unberechnete Termine des Patienten'] = function (): void {
    $db = new class extends \App\Core\Database {
        public array $q = [];
        public function __construct() {}
        public function prefix(string $table): string { return 't_demo_' . $table; }
        public function fetchAll(string $sql, array $params = []): array { $this->q[] = [$sql, $params]; return [['id' => 3], ['id' => 5]]; }
        public function query(string $sql, array $params = []): \PDOStatement {
            $this->q[] = [$sql, $params];
            return new class extends \PDOStatement { public function rowCount(): int { return 2; } };
        }
    };
    $repo = new \App\Repositories\InvoiceRepository($db);
    $rows = $repo->findUnbilledAppointments(8);
    check(count($rows) === 2, 'Liste kommt durch');
    $sql = $db->q[0][0];
    check(str_contains($sql, 't_demo_appointments') && str_contains($sql, 't_demo_invoices'), 'Tabellen mit Praxis-Präfix');
    check(str_contains($sql, "NOT IN ('cancelled','noshow')"), 'abgesagte Termine ausgeschlossen');
    check(str_contains($sql, "i.status = 'cancelled'"), 'stornierte Rechnung macht Termin wieder abrechenbar');
    check($db->q[0][1][0] === 8, 'nur dieser Patient');
    check($repo->findUnbilledAppointments(0) === [], 'ohne Patient keine Abfrage');

    $db->q = [];
    $n = $repo->linkAppointments(42, [3, '5', 99, 'x', 3], 8);
    check($n === 2, 'zwei Termine verknüpft');
    $upd = end($db->q);
    check(str_starts_with(trim($upd[0]), 'UPDATE `t_demo_appointments` SET invoice_id'), 'UPDATE auf Termine');
    check($upd[1] === [42, 8, 3, 5], 'fremde/berechnete IDs (99) werden ignoriert: ' . json_encode($upd[1]));
    check($repo->linkAppointments(42, [], 8) === 0, 'leere Auswahl → nichts');
};

/* ── Ausführen ── */
$failed = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "  ✓ {$name}\n";
    } catch (\Throwable $e) {
        $failed++;
        echo "  ✗ {$name}\n      → " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
    }
}
echo "\n" . (count($tests) - $failed) . '/' . count($tests) . " Tests bestanden\n";
exit($failed > 0 ? 1 : 0);
