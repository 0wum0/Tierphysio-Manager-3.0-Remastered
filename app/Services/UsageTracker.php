<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Session;

/**
 * Datensparsame Nutzungszählung für die Plattform-Auswertung im SaaS-Admin.
 *
 * Gespeichert werden ausschließlich Tageszähler:
 *   Kunde (Tabellen-Präfix) · Tag · Kanal · Bereich · Art (Aufruf/Aktion) · pseudonyme Nutzer-Kennung
 * plus Stundenzähler je Kunde/Tag/Kanal
 * und für Praxis/Hundeschule (nicht Tierhalter) Online-Sitzungen: Kunde · Kanal · von · bis (ohne Person).
 *
 * NICHT gespeichert: IP-Adressen, URLs mit IDs, Inhalte, Patienten- oder Halterdaten.
 * Die Nutzer-Kennung ist ein gekürzter HMAC (APP_KEY) aus Präfix + Rolle + ID und
 * lässt sich ohne den Schlüssel nicht auf eine Person zurückführen.
 * Gezählt wird nur, wenn ein angemeldeter Nutzer erkannt wurde. Rohdaten älter als
 * 13 Monate werden automatisch gelöscht. Fehler hier dürfen nie eine Anfrage stören.
 */
final class UsageTracker
{
    private static bool $started = false;
    private static ?string $actorRole = null;
    private static ?int $actorId = null;
    private static ?\Closure $resolve = null;

    /** Wird einmal pro Anfrage aus Application::run() aufgerufen. */
    public static function begin(callable $services): void
    {
        if (self::$started || PHP_SAPI === 'cli') {
            return;
        }
        self::$started = true;
        self::$resolve = \Closure::fromCallable($services);
        register_shutdown_function([self::class, 'flush']);
    }

    /** Für Token-basierte Zugriffe (Apps): wer ist angemeldet? role = staff | owner */
    public static function actor(string $role, int $id): void
    {
        if ($id > 0) {
            self::$actorRole = $role;
            self::$actorId   = $id;
        }
    }

    public static function flush(): void
    {
        try {
            $code = http_response_code();
            if (is_int($code) && $code >= 400) {
                return;
            }
            $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                return;
            }
            $path = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
            /* Weiterleitungen bei GET nicht zählen (sonst doppelt), Aktionen mit Redirect schon */
            if ($method === 'GET' && is_int($code) && $code >= 300) {
                return;
            }
            /* Dateien/Bilder/PDFs/Exporte sind keine Seitenaufrufe */
            if (preg_match('#\.(jpe?g|png|gif|webp|svg|ico|css|js|map|pdf|csv|zip|mp4|webm|mov|mp3|ics|woff2?)$#i', $path)
                || preg_match('#/(foto|fotos|photo|anhang|datei|download|avatar|bild|logo)(/|$)#i', $path)) {
                return;
            }
            /* Hintergrund-Abrufe, die auf jeder Seite mitlaufen */
            if (preg_match('#^/(api/portal-admin/nachrichten-drawer|feedback/history|api/mahnwesen/alert|api/notifications|notifications/api|api/mobile/notifications|api/portal/mobile/nachrichten/ungelesen)#', $path)) {
                return;
            }
            $hit  = self::classify($path, $method);
            if ($hit === null) {
                return;
            }
            [$channel, $area, $kind] = $hit;

            /** @var array{0:?Database,1:?Session} $svc */
            $svc = (self::$resolve)();
            $db  = $svc[0] ?? null;
            $ses = $svc[1] ?? null;
            if (!$db instanceof Database) {
                return;
            }
            $prefix = $db->getPrefix();
            if ($prefix === '' || !preg_match('/^t_[a-z0-9_]+_$/i', $prefix)) {
                return;
            }

            [$role, $id] = self::who($channel, $ses);
            if ($id <= 0) {
                return;
            }
            $key  = (string)($_ENV['APP_KEY'] ?? '') ?: 'therapano-usage';
            $hash = substr(hash_hmac('sha256', $prefix . '|' . $role . '|' . $id, $key), 0, 16);

            self::write($db, $prefix, $channel, $area, $kind, $hash);
            if ($role === 'staff') {
                self::touchSession($db->getPdo(), $prefix, $channel);
            }
        } catch (\Throwable $e) {
            error_log('[UsageTracker] ' . $e->getMessage());
        }
    }

    /**
     * Ordnet einen Pfad Kanal, Bereich und Art zu. null = nicht zählen.
     * @return array{0:string,1:string,2:string}|null
     */
    public static function classify(string $path, string $method): ?array
    {
        $path = '/' . trim(strtolower($path), '/');
        $xhr  = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

        /* Halter-App */
        if (preg_match('#^/api/portal/mobile/([a-z0-9_-]+)#', $path, $m)) {
            $map = [
                'dashboard' => 'p_uebersicht', 'tiere' => 'p_tiere', 'termine' => 'p_termine', 'rechnungen' => 'p_rechnungen',
                'nachrichten' => 'p_nachrichten', 'hausaufgaben' => 'p_hausaufgaben', 'befunde' => 'p_befunde',
                'profil' => 'p_profil', 'einwilligungen' => 'p_einwilligungen', 'hundeschule' => 'p_hundeschule',
            ];
            $area = $map[$m[1]] ?? null;
            if ($area === 'p_hundeschule' && preg_match('#/hundeschule/(kurse|pakete|einwilligungen|aufgaben|warteliste)#', $path, $s)) {
                $area = ['kurse' => 'p_kurse', 'pakete' => 'p_pakete', 'einwilligungen' => 'p_einwilligungen', 'aufgaben' => 'p_training', 'warteliste' => 'p_kurse'][$s[1]];
            }
            return $area ? ['halter_app', $area, $method === 'GET' ? 'view' : 'action'] : null;
        }

        /* Praxis-/Trainer-App */
        if (preg_match('#^/api/mobile/([a-z0-9_-]+)#', $path, $m)) {
            $area = self::staffArea($m[1]);
            return $area ? ['praxis_app', $area, $method === 'GET' ? 'view' : 'action'] : null;
        }

        /* Besitzerportal im Browser */
        if (preg_match('#^/portal(?:/([a-z0-9_-]+))?#', $path, $m) && !str_starts_with($path, '/portal-admin')) {
            $seg = $m[1] ?? 'dashboard';
            if (in_array($seg, ['login', 'logout', 'cron', 'einladung', 'passwort', 'reset'], true) || preg_match('#/(foto|anhang)/#', $path)) {
                return null;
            }
            $map = [
                'dashboard' => 'p_uebersicht', 'tiere' => 'p_tiere', 'termine' => 'p_termine', 'rechnungen' => 'p_rechnungen',
                'nachrichten' => 'p_nachrichten', 'hausaufgaben' => 'p_hausaufgaben', 'befunde' => 'p_befunde', 'profil' => 'p_profil',
                'kurse' => 'p_kurse', 'training' => 'p_training', 'einwilligungen' => 'p_einwilligungen', 'pakete' => 'p_pakete',
                'warteliste' => 'p_kurse', 'tcp' => 'p_hausaufgaben',
            ];
            $area = $map[$seg] ?? 'p_sonstiges';
            return ['portal_web', $area, ($method === 'GET' && !$xhr) ? 'view' : 'action'];
        }

        /* Web-App der Praxis/Hundeschule */
        $seg = explode('/', ltrim($path, '/'))[0] ?? '';
        if ($seg === 'api') {
            $seg = explode('/', ltrim($path, '/'))[1] ?? '';
            $area = self::staffArea($seg);
            return $area ? ['web', $area, 'action'] : null;
        }
        $area = self::staffArea($seg === '' ? 'dashboard' : $seg, $path);
        if ($area === null) {
            return null;
        }
        return ['web', $area, ($method === 'GET' && !$xhr) ? 'view' : 'action'];
    }

    /** Bereich für Praxis-Seite (Web + Praxis-App). null = nicht zählen (Technik, Bilder, Polling). */
    private static function staffArea(string $seg, string $path = ''): ?string
    {
        if (str_starts_with($path, '/hundeschule/')) {
            if (str_contains($path, 'rechnungen') || str_contains($path, 'steuerexport')) return 'rechnungen';
            if (str_contains($path, 'kalender-feed')) return null;
        }
        static $map = [
            'dashboard' => 'dashboard', 'hundeschule' => 'dashboard', 'me' => null, 'ping' => null, 'features' => null,
            'login' => null, 'logout' => null, 'system' => null, 'notifications' => null, 'ui-settings' => null,
            'cron' => null, 'uploads' => null, 'storage' => null, 'theme-assets' => null, 'patient-photos' => null,
            'forgot-password' => null, 'reset-password' => null, 'datenschutz' => null, 'buchung' => null, 'anmeldung' => null,
            'einladung' => null, 'intake' => null, 'anmelde-qr' => 'anamnese', 'onboarding' => null, 'invoice-form-data' => 'rechnungen',
            'kalender' => 'kalender', 'appointments' => 'kalender', 'google-kalender' => 'google_kalender', 'google-sync' => 'google_kalender',
            'erinnerungen' => 'kalender', 'warteliste' => 'warteliste', 'ueberfaellig' => 'kalender',
            'patienten' => 'patienten', 'patients' => 'patienten', 'patient-timeline' => 'patienten', 'global-search' => 'suche', 'search' => 'suche',
            'tierhalter' => 'tierhalter', 'owners' => 'tierhalter',
            'rechnungen' => 'rechnungen', 'invoices' => 'rechnungen', 'mahnwesen' => 'mahnwesen', 'mahnungen' => 'mahnwesen',
            'ausgaben' => 'ausgaben', 'steuerexport' => 'steuerexport', 'auswertungen' => 'auswertungen', 'berichte' => 'auswertungen', 'analytics' => 'auswertungen',
            'mailbox' => 'nachrichten', 'nachrichten' => 'nachrichten', 'bulk-mail' => 'rundmail', 'support' => 'support', 'feedback' => 'support',
            'portal-admin' => 'portal_verwaltung', 'portal' => 'portal_verwaltung', 'einladungen' => 'portal_verwaltung',
            'hausaufgaben' => 'hausaufgaben', 'homework' => 'hausaufgaben', 'tcp' => 'therapieplan', 'uebungen' => 'uebungen',
            'befund' => 'befunde', 'befunde' => 'befunde', 'anamnesebogen' => 'anamnese', 'eingangsmeldungen' => 'anamnese',
            'touren' => 'touren', 'diktat' => 'diktat', 'ki' => 'ki', 'ai' => 'ki',
            'einstellungen' => 'einstellungen', 'settings' => 'einstellungen', 'design' => 'einstellungen', 'benutzer' => 'einstellungen',
            'behandlungsarten' => 'einstellungen', 'treatment-types' => 'einstellungen', 'profil' => 'profil',
            'kurse' => 'kurse', 'kursarten' => 'kurse', 'dogschool' => 'kurse', 'trainingsplaene' => 'trainingsplaene', 'anwesenheit' => 'anwesenheit',
            'pakete' => 'pakete', 'events' => 'events', 'interessenten' => 'interessenten', 'anfragen' => 'interessenten',
            'einwilligungen' => 'einwilligungen', 'consents' => 'einwilligungen', 'trainer' => 'einstellungen',
        ];
        if (array_key_exists($seg, $map)) {
            return $map[$seg];
        }
        return $seg === '' ? null : 'sonstiges';
    }

    /** @return array{0:string,1:int} */
    private static function who(string $channel, ?Session $ses): array
    {
        if (self::$actorId !== null) {
            return [(string)self::$actorRole, (int)self::$actorId];
        }
        if ($channel === 'portal_web') {
            return ['owner', (int)($ses?->get('owner_portal_user_id') ?? 0)];
        }
        if ($channel === 'web') {
            $u = Auth::user();
            return ['staff', (int)($u['id'] ?? 0)];
        }
        return ['', 0];
    }

    private static function write(Database $db, string $prefix, string $channel, string $area, string $kind, string $hash): void
    {
        $pdo  = $db->getPdo();
        $day  = date('Y-m-d');
        $hour = (int)date('G');
        $run  = function () use ($pdo, $prefix, $day, $hour, $channel, $area, $kind, $hash): void {
            $pdo->prepare(
                "INSERT INTO `platform_usage_daily` (tenant_prefix, day, channel, area, kind, user_hash, hits)
                 VALUES (?, ?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1"
            )->execute([$prefix, $day, $channel, $area, $kind, $hash]);
            $pdo->prepare(
                "INSERT INTO `platform_usage_hours` (tenant_prefix, day, hour, channel, hits)
                 VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1"
            )->execute([$prefix, $day, $hour, $channel]);
        };
        try {
            $run();
        } catch (\PDOException $e) {
            if (!str_contains($e->getMessage(), '1146') && ($e->errorInfo[1] ?? 0) !== 1146) {
                throw $e;
            }
            self::ensureTables($pdo);
            $run();
        }
        /* Aufräumen: Rohdaten älter als 13 Monate (selten, damit es nichts kostet) */
        if (random_int(1, 2000) === 1) {
            $cut = date('Y-m-d', strtotime('-13 months'));
            $pdo->prepare("DELETE FROM `platform_usage_daily` WHERE day < ?")->execute([$cut]);
            $pdo->prepare("DELETE FROM `platform_usage_hours` WHERE day < ?")->execute([$cut]);
        }
    }

    /** Pause, ab der eine neue Online-Sitzung beginnt (Minuten). */
    public const SESSION_GAP = 15;

    /** Verlängert die laufende Sitzung der Praxis oder beginnt eine neue (Zeiten in Europe/Berlin). */
    public static function touchSession(\PDO $pdo, string $prefix, string $channel, ?int $now = null): void
    {
        $now ??= time();
        $run = function () use ($pdo, $prefix, $channel, $now): void {
            $st = $pdo->prepare("SELECT id FROM `platform_usage_sessions`
                                  WHERE tenant_prefix = ? AND channel = ? AND last_at >= ? ORDER BY last_at DESC LIMIT 1");
            $st->execute([$prefix, $channel, date('Y-m-d H:i:s', $now - self::SESSION_GAP * 60)]);
            $id = (int)$st->fetchColumn();
            if ($id > 0) {
                $pdo->prepare("UPDATE `platform_usage_sessions` SET last_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', $now), $id]);
                return;
            }
            $pdo->prepare("INSERT INTO `platform_usage_sessions` (tenant_prefix, channel, started_at, last_at) VALUES (?, ?, ?, ?)")
                ->execute([$prefix, $channel, date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now)]);
            if (random_int(1, 500) === 1) {
                $pdo->prepare("DELETE FROM `platform_usage_sessions` WHERE last_at < ?")->execute([date('Y-m-d H:i:s', strtotime('-13 months', $now))]);
            }
        };
        try {
            $run();
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) !== 1146 && !str_contains($e->getMessage(), '1146')) {
                throw $e;
            }
            self::ensureTables($pdo);
            $run();
        }
    }

    public static function ensureTables(\PDO $pdo): void
    {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `platform_usage_daily` (
                tenant_prefix VARCHAR(64) NOT NULL,
                day DATE NOT NULL,
                channel VARCHAR(16) NOT NULL,
                area VARCHAR(32) NOT NULL,
                kind VARCHAR(8) NOT NULL,
                user_hash CHAR(16) NOT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_prefix, day, channel, area, kind, user_hash),
                KEY idx_day (day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `platform_usage_hours` (
                tenant_prefix VARCHAR(64) NOT NULL,
                day DATE NOT NULL,
                hour TINYINT UNSIGNED NOT NULL,
                channel VARCHAR(16) NOT NULL,
                hits INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_prefix, day, hour, channel),
                KEY idx_day (day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `platform_usage_sessions` (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                tenant_prefix VARCHAR(64) NOT NULL,
                channel VARCHAR(16) NOT NULL,
                started_at DATETIME NOT NULL,
                last_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_tenant (tenant_prefix, channel, last_at),
                KEY idx_last (last_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    }
}
