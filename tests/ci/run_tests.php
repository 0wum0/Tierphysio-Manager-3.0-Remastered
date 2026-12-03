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

/* ── Diktat: nur echte Audiodateien, Korrektur darf nichts erfinden ── */
$tests['Diktat: Audioformat-Prüfung und Korrektur-Sicherheitsnetz'] = function (): void {
    $dir = sys_get_temp_dir();
    $webm = tempnam($dir, 'dk'); file_put_contents($webm, "\x1A\x45\xDF\xA3" . str_repeat("\0", 900));
    $txt  = tempnam($dir, 'dk'); file_put_contents($txt, '<?php echo 1; ?>' . str_repeat(' ', 900));
    $m4a  = tempnam($dir, 'dk'); file_put_contents($m4a, "\0\0\0\x20ftypM4A " . str_repeat("\0", 900));
    $N = [\App\Controllers\DictationController::class, 'normalizeMime'];
    check($N('audio/webm;codecs=opus', $webm) === 'audio/webm', 'WebM erkannt');
    check($N('application/octet-stream', $webm) === 'audio/webm', 'WebM per Signatur');
    check(in_array($N('application/octet-stream', $m4a), ['audio/mp4', 'audio/x-m4a'], true), 'Safari-M4A erkannt');
    check($N('application/octet-stream', $txt) === null, 'PHP-Datei abgelehnt');
    check($N('text/plain', $txt) === null, 'Text abgelehnt');
    @unlink($webm); @unlink($txt); @unlink($m4a);

    // Korrektur: weicht die Länge stark ab → Rohtext bleibt
    $ai = new class extends \App\Services\AiService {
        public ?string $answer = null;
        public function __construct() {}
        public function isConfigured(): bool { return true; }
        public function generateText(string $s, string $u, ?string $p = null, float $t = 0.4): ?string { return $this->answer; }
    };
    $raw = 'druckdolenz bws punkt heute bgm und akupunktur komma lief gut';
    $ai->answer = 'Druckdolenz BWS. Heute BGM und Akupunktur, lief gut.';
    check($ai->polishTranscript($raw) === 'Druckdolenz BWS. Heute BGM und Akupunktur, lief gut.', 'Korrektur übernommen');
    $ai->answer = 'Der Hund zeigt eine deutliche Druckdolenz im Bereich der Brustwirbelsäule. Es wurde heute eine Bindegewebsmassage sowie eine Akupunktur durchgeführt, die Behandlung verlief insgesamt sehr gut und der Patient war entspannt.';
    check($ai->polishTranscript($raw) === $raw, 'stark umformuliert → Rohtext');
    $ai->answer = null;
    check($ai->polishTranscript($raw) === $raw, 'KI nicht erreichbar → Rohtext');
    $ai->answer = '„Druckdolenz BWS. Heute BGM und Akupunktur, lief gut.“';
    check($ai->polishTranscript($raw) === 'Druckdolenz BWS. Heute BGM und Akupunktur, lief gut.', 'Anführungszeichen entfernt');
};

/* ── Tourenplanung: Reihenfolge, Warnungen, Maps-Link ── */
$tests['Tourenplanung: Optimierung, knappe Zeiten, Google-Maps-Link'] = function (): void {
    $T = \App\Services\TourService::class;
    $a = ['lat' => 52.1500, 'lng' => 10.3300]; $b = ['lat' => 52.2700, 'lng' => 10.5200];
    $km = $T::haversineKm($a, $b);
    check($km > 17 && $km < 19, 'Luftlinie Salzgitter–Braunschweig ≈ 18 km: ' . round($km, 1));
    // Punkte auf einer Linie, absichtlich durcheinander: Start 0, dann 3,1,2 → optimal 0,1,2,3
    $pts = [['lat' => 52.0, 'lng' => 10.0], ['lat' => 52.0, 'lng' => 10.3], ['lat' => 52.0, 'lng' => 10.1], ['lat' => 52.0, 'lng' => 10.2]];
    $order = $T::optimizeOrder($pts, false);
    check($order === [0, 2, 3, 1], 'offene Tour sortiert entlang der Linie: ' . json_encode($order));
    check($T::optimizeOrder([$a, $b], true) === [0, 1], 'zwei Punkte bleiben');
    $url = $T::googleMapsUrl(['Praxisweg 1, 38259 Salzgitter', 'A-Str. 2, 38100 Braunschweig', 'Praxisweg 1, 38259 Salzgitter']);
    check(str_starts_with($url, 'https://www.google.com/maps/dir/?api=1&origin=') && str_contains($url, 'waypoints='), 'Maps-Link mit Zwischenstopp');
    check(\App\Controllers\TourController::validDate('2026-02-30') === null && \App\Controllers\TourController::validDate('2026-12-03') === '2026-12-03', 'Datumsprüfung');

    $svc = new class extends \App\Services\TourService {
        public function __construct() {}
        public function practiceAddress(): array { return ['name' => 'Praxis', 'street' => 'Praxisweg 1', 'zip' => '38259', 'city' => 'Salzgitter']; }
        public function appointmentsForDay(string $date): array {
            $r = fn($id, $s, $e, $city) => ['id' => $id, 'title' => 'T' . $id, 'start_at' => "$date $s:00", 'end_at' => "$date $e:00", 'status' => 'scheduled',
                'patient_id' => $id, 'patient_name' => 'Tier' . $id, 'owner_id' => $id, 'first_name' => 'A', 'last_name' => 'B', 'phone' => '', 'street' => 'Weg ' . $id, 'zip' => $city ? '38000' : '', 'city' => $city];
            return [$r(1, '09:00', '10:00', 'Nord'), $r(2, '10:05', '11:00', 'Süd'), $r(3, '13:00', '14:00', ''), $r(4, '15:00', '16:00', 'Nord2')];
        }
        public function geocodeMany(array $addresses): array {
            $map = ['start' => ['lat' => 52.0, 'lng' => 10.0], 'a1' => ['lat' => 52.5, 'lng' => 10.0], 'a2' => ['lat' => 51.5, 'lng' => 10.0], 'a4' => ['lat' => 52.55, 'lng' => 10.0]];
            $o = []; foreach ($addresses as $k => $_) $o[$k] = $map[$k] ?? null; return $o;
        }
        public function route(array $points): array {
            $legs = []; for ($i = 1; $i < count($points); $i++) $legs[] = self::estimateLeg($points[$i - 1], $points[$i]);
            return ['legs' => $legs, 'geometry' => null, 'source' => 'luftlinie'];
        }
    };
    $plan = $svc->planDay('2026-12-03');
    check(count($plan['stops']) === 3 && count($plan['no_address']) === 1, 'Termin ohne Adresse separat');
    check($plan['start'] !== null && $plan['return_leg'] !== null, 'Start und Rückfahrt');
    check(!empty($plan['stops'][1]['warning']) && count($plan['warnings']) === 1, '5 Min Pause bei ~100 km Fahrt → Warnung');
    check($plan['suggestion'] !== null && $plan['suggestion']['order'][0] === 1 && $plan['suggestion']['order'][1] === 4, 'Vorschlag: Nord-Termine zusammen: ' . json_encode($plan['suggestion']['order'] ?? null));
    check(count($svc->planDay('2026-12-03', true, [2])['stops']) === 2, 'Termin ausblenden');
};

/* ── Online-Zahlung: GiroCode, IBAN, Stripe-Bestätigung nur bei passendem Betrag ── */
$tests['Online-Zahlung: GiroCode, IBAN-Prüfung, Stripe-Bestätigung abgesichert'] = function (): void {
    $P = \App\Services\OnlinePaymentService::class;
    check($P::validIban('DE89 3704 0044 0532 0130 00') && !$P::validIban('DE89370400440532013001'), 'IBAN-Prüfsumme');
    check($P::validStripeKey('sk_live_' . str_repeat('a', 24)) && $P::validStripeKey('rk_test_' . str_repeat('B', 24)) && !$P::validStripeKey('pk_live_abc'), 'nur geheime/eingeschränkte Stripe-Schlüssel');
    check($P::cleanPaypalMe('https://www.paypal.me/Praxis.W/') === 'Praxis.W' && $P::cleanPaypalMe('<script>') === '', 'PayPal.me bereinigt');
    $epc = $P::epcPayload('Praxis', 'DE89370400440532013000', 'COBADEFFXXX', 95, 'Rechnung R-1');
    $l = explode("\n", $epc);
    check($l[0] === 'BCD' && $l[3] === 'SCT' && $l[6] === 'DE89370400440532013000' && $l[7] === 'EUR95.00' && $l[10] === 'Rechnung R-1', 'EPC-Format');
    check(str_starts_with($P::qrSvg($epc), '<svg'), 'QR als SVG');
    check($P::isPayable(['status' => 'open', 'total_gross' => 10]) && !$P::isPayable(['status' => 'paid', 'total_gross' => 10]) && !$P::isPayable(['status' => 'open', 'total_gross' => 10, 'invoice_type' => 'cancellation']), 'nur offene Rechnungen');

    $db = new class extends \App\Core\Database {
        public array $q = []; public $row = false;
        public function __construct() {}
        public function prefix(string $t): string { return 't_demo_' . $t; }
        public function fetch(string $sql, array $p = []): array|false { return $this->row; }
        public function fetchAll(string $sql, array $p = []): array { return []; }
        public function query(string $sql, array $p = []): \PDOStatement { $this->q[] = [$sql, $p]; return new \PDOStatement(); }
    };
    $settings = new class extends \App\Repositories\SettingsRepository {
        public function __construct() {}
        public function all(): array { return ['online_pay_stripe_enabled' => '1', 'online_pay_stripe_secret' => 'sk_test_' . str_repeat('x', 24), 'bank_iban' => 'DE89370400440532013000', 'company_name' => 'Praxis']; }
    };
    $inv = new class extends \App\Services\InvoiceService {
        public array $updates = [];
        public function __construct() {}
        public function findById(int $id): array|false { return ['id' => $id, 'status' => 'open', 'patient_id' => 5, 'invoice_number' => 'R-1', 'total_gross' => 95]; }
        public function updateStatus(int $id, string $status, ?string $paidAt = null, ?string $c = null): void { $this->updates[] = [$id, $status]; }
    };
    $svc = new class($db, $settings, $inv) extends \App\Services\OnlinePaymentService {
        public ?array $fake = null;
        protected function stripe(string $method, string $path, array $fields = []): ?array { return $this->fake; }
    };
    check($svc->config()['stripe'] === true && $svc->config()['transfer'] === true, 'Konfiguration erkannt');
    check($svc->verifyStripeSession('evil') === 'unknown', 'ungültige Session-ID');
    $db->row = false;
    check($svc->verifyStripeSession('cs_test_abc') === 'unknown', 'fremde Session (nicht in dieser Praxis) → unbekannt');
    $db->row = ['id' => 1, 'invoice_id' => 7, 'amount' => '95.00', 'status' => 'pending', 'session_id' => 'cs_test_abc'];
    check($svc->verifyStripeSession('cs_test_abc', 8) === 'unknown', 'Session gehört zu anderer Rechnung');
    $svc->fake = ['payment_status' => 'paid', 'amount_total' => 100, 'currency' => 'eur', 'metadata' => ['invoice_id' => '7']];
    check($svc->verifyStripeSession('cs_test_abc', 7) === 'pending' && !$inv->updates, 'falscher Betrag → nicht bezahlt');
    $svc->fake = ['payment_status' => 'unpaid', 'amount_total' => 9500, 'currency' => 'eur', 'metadata' => ['invoice_id' => '7']];
    check($svc->verifyStripeSession('cs_test_abc', 7) === 'pending' && !$inv->updates, 'unbezahlt → offen');
    $svc->fake = ['payment_status' => 'paid', 'amount_total' => 9500, 'currency' => 'eur', 'metadata' => ['invoice_id' => '7']];
    check($svc->verifyStripeSession('cs_test_abc', 7) === 'paid' && $inv->updates === [[7, 'paid']], 'bezahlt → Rechnung auf bezahlt');
    $tl = array_values(array_filter($db->q, fn($x) => str_contains($x[0], 't_demo_patient_timeline')));
    check(count($tl) === 1 && $tl[0][1][0] === 5, 'Verlaufseintrag beim Patienten');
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
