<?php

declare(strict_types=1);

namespace Saas\Services;

use Saas\Core\Database;

/**
 * Plattform-Auswertungen für den SaaS-Admin:
 *  - Nutzung (aus platform_usage_daily / platform_usage_hours, geschrieben von App\Services\UsageTracker)
 *  - Kunden-Umsatz und Volumen (Summen je Monat aus den Tabellen der Kunden)
 *
 * Datenschutz:
 *  - Es werden nur Summen/Zähler gelesen, nie einzelne Rechnungen, Patienten oder Halter.
 *  - Kunden mit Einstellung platform_analytics_optout = 1 fehlen in allen Umsatz-/Volumen-Auswertungen.
 *  - Nutzungsdaten enthalten nur pseudonyme Nutzer-Kennungen (HMAC), keine IPs.
 *
 * Ergebnisse werden 15 Minuten in storage/cache/analytics zwischengespeichert.
 */
class PlatformAnalyticsService
{
    /** Bereiche: Schlüssel => [Bezeichnung, Gruppe, Zielgruppe all|praxis|hundeschule] */
    public const AREAS = [
        'dashboard'         => ['Dashboard', 'Kern', 'all'],
        'kalender'          => ['Kalender & Termine', 'Kern', 'all'],
        'patienten'         => ['Patienten / Hunde', 'Kern', 'all'],
        'tierhalter'        => ['Tierhalter', 'Kern', 'all'],
        'suche'             => ['Suche', 'Kern', 'all'],
        'warteliste'        => ['Warteliste', 'Kern', 'all'],
        'google_kalender'   => ['Google-Kalender', 'Kern', 'all'],
        'rechnungen'        => ['Rechnungen', 'Finanzen', 'all'],
        'mahnwesen'         => ['Mahnwesen', 'Finanzen', 'all'],
        'ausgaben'          => ['Ausgaben', 'Finanzen', 'all'],
        'steuerexport'      => ['Steuerexport', 'Finanzen', 'all'],
        'auswertungen'      => ['Auswertungen', 'Finanzen', 'all'],
        'nachrichten'       => ['Nachrichten', 'Kommunikation', 'all'],
        'rundmail'          => ['Rundmail', 'Kommunikation', 'all'],
        'portal_verwaltung' => ['Besitzerportal-Verwaltung', 'Kommunikation', 'all'],
        'support'           => ['Support & Feedback', 'Kommunikation', 'all'],
        'hausaufgaben'      => ['Hausaufgaben', 'Behandlung', 'all'],
        'uebungen'          => ['Übungen', 'Behandlung', 'all'],
        'befunde'           => ['Befundbögen', 'Behandlung', 'praxis'],
        'anamnese'          => ['Anamnese & Eingänge', 'Behandlung', 'praxis'],
        'therapieplan'      => ['Therapieplan (TCP)', 'Behandlung', 'praxis'],
        'touren'            => ['Tourenplanung', 'Behandlung', 'praxis'],
        'diktat'            => ['Diktat', 'Werkzeuge', 'all'],
        'ki'                => ['KI-Assistent', 'Werkzeuge', 'all'],
        'kurse'             => ['Kurse', 'Hundeschule', 'hundeschule'],
        'trainingsplaene'   => ['Trainingspläne', 'Hundeschule', 'hundeschule'],
        'anwesenheit'       => ['Anwesenheit', 'Hundeschule', 'hundeschule'],
        'pakete'            => ['Karten & Pakete', 'Hundeschule', 'hundeschule'],
        'events'            => ['Events', 'Hundeschule', 'hundeschule'],
        'interessenten'     => ['Interessenten & Anfragen', 'Hundeschule', 'hundeschule'],
        'einwilligungen'    => ['Einwilligungen', 'Hundeschule', 'hundeschule'],
        'einstellungen'     => ['Einstellungen', 'System', 'all'],
        'profil'            => ['Profil', 'System', 'all'],
        'sonstiges'         => ['Sonstiges', 'System', 'all'],
        'p_uebersicht'      => ['Portal: Übersicht', 'Besitzerportal', 'all'],
        'p_tiere'           => ['Portal: Tiere', 'Besitzerportal', 'all'],
        'p_termine'         => ['Portal: Termine', 'Besitzerportal', 'all'],
        'p_rechnungen'      => ['Portal: Rechnungen', 'Besitzerportal', 'all'],
        'p_nachrichten'     => ['Portal: Nachrichten', 'Besitzerportal', 'all'],
        'p_hausaufgaben'    => ['Portal: Hausaufgaben', 'Besitzerportal', 'all'],
        'p_befunde'         => ['Portal: Befunde', 'Besitzerportal', 'praxis'],
        'p_profil'          => ['Portal: Profil', 'Besitzerportal', 'all'],
        'p_kurse'           => ['Portal: Kurse', 'Besitzerportal', 'hundeschule'],
        'p_training'        => ['Portal: Training', 'Besitzerportal', 'hundeschule'],
        'p_einwilligungen'  => ['Portal: Einwilligungen', 'Besitzerportal', 'hundeschule'],
        'p_pakete'          => ['Portal: Karten', 'Besitzerportal', 'hundeschule'],
        'p_hundeschule'     => ['Portal: Hundeschule', 'Besitzerportal', 'hundeschule'],
        'p_sonstiges'       => ['Portal: Sonstiges', 'Besitzerportal', 'all'],
    ];

    public const CHANNELS = [
        'web'        => ['Web-App', '#7c3aed'],
        'praxis_app' => ['Praxis-App', '#0ea5e9'],
        'portal_web' => ['Besitzerportal (Web)', '#f59e0b'],
        'halter_app' => ['Halter-App', '#10b981'],
    ];

    private ?array $tenantCache = null;

    public function __construct(private readonly Database $db) {}

    /* ═══════════════════════ Kunden ═══════════════════════ */

    /**
     * Alle Kunden mit Präfix, Name, Status und Art (praxis|hundeschule).
     * @return array<string, array{id:int,name:string,status:string,prefix:string,type:string,optout:bool,created_at:?string}>
     */
    public function tenants(): array
    {
        if ($this->tenantCache !== null) {
            return $this->tenantCache;
        }
        $out = [];
        try {
            $rows = $this->db->fetchAll(
                "SELECT id, practice_name, status, db_name, created_at FROM tenants
                  WHERE db_name IS NOT NULL AND db_name <> '' AND status <> 'deleted'"
            );
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($rows as $r) {
            $prefix = (string)$r['db_name'];
            if (!preg_match('/^t_[a-z0-9_]+_$/i', $prefix)) {
                continue;
            }
            $settings = $this->settings($prefix, ['practice_type', 'platform_analytics_optout']);
            $pt = strtolower((string)($settings['practice_type'] ?? 'therapeut'));
            $out[$prefix] = [
                'id'         => (int)$r['id'],
                'name'       => (string)$r['practice_name'],
                'status'     => (string)$r['status'],
                'prefix'     => $prefix,
                'type'       => in_array($pt, ['trainer', 'dogschool', 'hundeschule'], true) ? 'hundeschule' : 'praxis',
                'optout'     => ($settings['platform_analytics_optout'] ?? '') === '1',
                'created_at' => $r['created_at'] ?? null,
            ];
        }
        return $this->tenantCache = $out;
    }

    private function settings(string $prefix, array $keys): array
    {
        try {
            $in = implode(',', array_fill(0, count($keys), '?'));
            $rows = $this->db->fetchAll("SELECT `key`, `value` FROM `{$prefix}settings` WHERE `key` IN ({$in})", $keys);
            return array_column($rows, 'value', 'key');
        } catch (\Throwable) {
            return [];
        }
    }

    /* ═══════════════════════ Wer war online ═══════════════════════ */

    /**
     * Zuletzt online je Praxis/Hundeschule + Sitzungsverlauf. Ungecacht (soll aktuell sein).
     * Zeiten stehen in Europe/Berlin (so schreibt sie die App).
     * @param ?int $tenantId nur diesen Kunden im Verlauf zeigen
     */
    public function online(?int $tenantId = null, int $days = 14, ?int $now = null): array
    {
        $tz  = new \DateTimeZone('Europe/Berlin');
        $now = (new \DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz);
        $at  = static fn(string $v): \DateTimeImmutable => new \DateTimeImmutable($v, $tz);
        $q   = function (string $sql, array $p = []): array {
            try {
                return $this->db->fetchAll($sql, $p);
            } catch (\Throwable) {
                return []; // Tabellen entstehen erst mit dem ersten Zugriff
            }
        };
        $dayLabel = static function (\DateTimeImmutable $d) use ($now): string {
            return match ($d->format('Y-m-d')) {
                $now->format('Y-m-d') => 'heute',
                $now->modify('-1 day')->format('Y-m-d') => 'gestern',
                default => ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)$d->format('w')] . ', ' . $d->format('d.m.Y'),
            };
        };
        $labels = ['web' => 'Web', 'praxis_app' => 'App'];

        $rows = [];
        foreach ($this->tenants() as $prefix => $t) {
            $rows[$prefix] = $t + ['last' => null, 'exact' => false, 'last_label' => null, 'online' => false, 'channel' => null, 'week' => 0];
        }
        /* Fallback für die Zeit vor den Sitzungen: stundengenau */
        foreach ($q("SELECT tenant_prefix p, channel, MAX(CONCAT(day, ' ', LPAD(hour, 2, '0'), ':00:00')) m
                       FROM platform_usage_hours WHERE channel IN ('web','praxis_app') GROUP BY tenant_prefix, channel") as $r) {
            if (isset($rows[$r['p']]) && ($rows[$r['p']]['last'] === null || $at($r['m']) > $rows[$r['p']]['last'])) {
                $rows[$r['p']] = array_merge($rows[$r['p']], ['last' => $at($r['m']), 'channel' => $labels[$r['channel']] ?? $r['channel']]);
            }
        }
        foreach ($q("SELECT tenant_prefix p, channel, MAX(last_at) m FROM platform_usage_sessions GROUP BY tenant_prefix, channel") as $r) {
            if (!isset($rows[$r['p']])) {
                continue;
            }
            $m = $at($r['m']);
            $cur = $rows[$r['p']];
            /* minutengenau gewinnt gegen den Stundenwert derselben Stunde */
            if ($cur['last'] === null || $m >= $cur['last'] || (!$cur['exact'] && $m->format('YmdH') === $cur['last']->format('YmdH'))) {
                $rows[$r['p']] = array_merge($cur, ['last' => $m, 'exact' => true, 'channel' => $labels[$r['channel']] ?? $r['channel']]);
            }
        }
        foreach ($q("SELECT tenant_prefix p, COUNT(DISTINCT DATE(started_at)) n FROM platform_usage_sessions
                      WHERE started_at >= ? GROUP BY tenant_prefix", [$now->modify('-6 days')->format('Y-m-d 00:00:00')]) as $r) {
            if (isset($rows[$r['p']])) {
                $rows[$r['p']]['week'] = (int)$r['n'];
            }
        }
        foreach ($rows as &$row) {
            if ($row['last'] !== null) {
                $row['online'] = $row['exact'] && $now->getTimestamp() - $row['last']->getTimestamp() <= 15 * 60;
                $row['last_label'] = $dayLabel($row['last']) . ($row['exact'] ? ', ' . $row['last']->format('H:i') . ' Uhr' : ', ca. ' . $row['last']->format('G') . ' Uhr');
            }
        }
        unset($row);
        uasort($rows, static fn($a, $b) => [$b['last']?->getTimestamp() ?? 0, $a['name']] <=> [$a['last']?->getTimestamp() ?? 0, $b['name']]);

        $selected = null;
        foreach ($rows as $prefix => $row) {
            if ($tenantId !== null && $row['id'] === $tenantId) {
                $selected = $row;
            }
        }
        $where = 'last_at >= ?';
        $args  = [$now->modify('-' . ($days - 1) . ' days')->format('Y-m-d 00:00:00')];
        if ($selected !== null) {
            $where .= ' AND tenant_prefix = ?';
            $args[] = $selected['prefix'];
        }
        $history = [];
        foreach ($q("SELECT tenant_prefix p, channel, started_at s, last_at l FROM platform_usage_sessions
                      WHERE {$where} ORDER BY started_at DESC LIMIT 300", $args) as $r) {
            if (!isset($rows[$r['p']])) {
                continue;
            }
            $s = $at($r['s']);
            $l = $at($r['l']);
            $min = (int)max(1, round(($l->getTimestamp() - $s->getTimestamp()) / 60));
            $history[$dayLabel($s)][] = [
                'id'       => $rows[$r['p']]['id'],
                'name'     => $rows[$r['p']]['name'],
                'type'     => $rows[$r['p']]['type'],
                'channel'  => $labels[$r['channel']] ?? $r['channel'],
                'from'     => $s->format('H:i'),
                'to'       => $l->format('H:i'),
                'duration' => $min < 60 ? $min . ' Min.' : intdiv($min, 60) . ' Std. ' . ($min % 60) . ' Min.',
            ];
        }

        return [
            'rows'     => array_values($rows),
            'now_count'=> count(array_filter($rows, static fn($r) => $r['online'])),
            'today'    => count(array_filter($rows, static fn($r) => $r['last']?->format('Y-m-d') === $now->format('Y-m-d'))),
            'history'  => $history,
            'selected' => $selected,
            'days'     => $days,
            'stand'    => $now->format('H:i'),
        ];
    }

    /* ═══════════════════════ Nutzung ═══════════════════════ */

    public function hasUsageData(): bool
    {
        try {
            return (bool)$this->db->fetchColumn("SELECT 1 FROM platform_usage_daily LIMIT 1");
        } catch (\Throwable) {
            return false;
        }
    }

    /** Komplette Nutzungsauswertung für $days Tage (mit Vergleich zum Zeitraum davor). */
    public function usage(int $days = 30): array
    {
        $days = max(7, min(365, $days));
        return $this->cached("usage_{$days}", fn() => $this->buildUsage($days));
    }

    private function buildUsage(int $days): array
    {
        $tenants = $this->tenants();
        $today   = date('Y-m-d');
        $from    = date('Y-m-d', strtotime("-" . ($days - 1) . " days"));
        $pFrom   = date('Y-m-d', strtotime("-" . (2 * $days - 1) . " days"));
        $pTo     = date('Y-m-d', strtotime("-{$days} days"));

        $q = function (string $sql, array $p = []): array {
            try {
                return $this->db->fetchAll($sql, $p);
            } catch (\Throwable) {
                return [];
            }
        };

        /* Gesamtsummen jetzt / davor */
        $tot = function (string $a, string $b) use ($q): array {
            $r = $q(
                "SELECT COALESCE(SUM(CASE WHEN kind='view' THEN hits END),0) views,
                        COALESCE(SUM(CASE WHEN kind<>'view' THEN hits END),0) actions,
                        COUNT(DISTINCT CONCAT(tenant_prefix,'|',user_hash)) users,
                        COUNT(DISTINCT tenant_prefix) tenants
                   FROM platform_usage_daily WHERE day BETWEEN ? AND ?",
                [$a, $b]
            );
            return array_map('intval', $r[0] ?? ['views' => 0, 'actions' => 0, 'users' => 0, 'tenants' => 0]);
        };
        $now  = $tot($from, $today);
        $prev = $tot($pFrom, $pTo);

        /* DAU / WAU / MAU */
        $dau = (float)($q(
            "SELECT AVG(u) a FROM (SELECT day, COUNT(DISTINCT CONCAT(tenant_prefix,'|',user_hash)) u
               FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY day) x",
            [$from, $today]
        )[0]['a'] ?? 0);
        $wau = (int)($q(
            "SELECT COUNT(DISTINCT CONCAT(tenant_prefix,'|',user_hash)) n FROM platform_usage_daily WHERE day >= ?",
            [date('Y-m-d', strtotime('-6 days'))]
        )[0]['n'] ?? 0);
        $mau = (int)($q(
            "SELECT COUNT(DISTINCT CONCAT(tenant_prefix,'|',user_hash)) n FROM platform_usage_daily WHERE day >= ?",
            [date('Y-m-d', strtotime('-29 days'))]
        )[0]['n'] ?? 0);

        /* Tagesverlauf je Kanal */
        $series = [];
        foreach ($q(
            "SELECT day, channel, SUM(hits) h FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY day, channel",
            [$from, $today]
        ) as $r) {
            $series[$r['day']][$r['channel']] = (int)$r['h'];
        }
        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $row = ['day' => $d];
            foreach (array_keys(self::CHANNELS) as $c) {
                $row[$c] = $series[$d][$c] ?? 0;
            }
            $daily[] = $row;
        }

        /* Kanäle */
        $channels = [];
        foreach ($q(
            "SELECT channel, SUM(hits) h, COUNT(DISTINCT CONCAT(tenant_prefix,'|',user_hash)) u, COUNT(DISTINCT tenant_prefix) t
               FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY channel",
            [$from, $today]
        ) as $r) {
            $channels[$r['channel']] = ['hits' => (int)$r['h'], 'users' => (int)$r['u'], 'tenants' => (int)$r['t']];
        }

        /* Bereiche jetzt + davor, inkl. Kundenzahl je Art */
        $areaNow = [];
        foreach ($q(
            "SELECT area, tenant_prefix, SUM(hits) h, COUNT(DISTINCT user_hash) u
               FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY area, tenant_prefix",
            [$from, $today]
        ) as $r) {
            $a = $r['area'];
            $areaNow[$a]['hits']    = ($areaNow[$a]['hits'] ?? 0) + (int)$r['h'];
            $areaNow[$a]['users']   = ($areaNow[$a]['users'] ?? 0) + (int)$r['u'];
            $areaNow[$a]['tenants'][$r['tenant_prefix']] = true;
        }
        $areaPrev = [];
        foreach ($q(
            "SELECT area, SUM(hits) h FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY area",
            [$pFrom, $pTo]
        ) as $r) {
            $areaPrev[$r['area']] = (int)$r['h'];
        }

        /* aktive Kunden je Art (Basis für "wie viele nutzen es") */
        $activePrefixes = array_column($q(
            "SELECT DISTINCT tenant_prefix p FROM platform_usage_daily WHERE day BETWEEN ? AND ?",
            [$from, $today]
        ), 'p');
        $activeByType = ['praxis' => 0, 'hundeschule' => 0];
        foreach ($activePrefixes as $p) {
            $activeByType[$tenants[$p]['type'] ?? 'praxis']++;
        }

        $areas = [];
        foreach (self::AREAS as $key => [$label, $group, $aud]) {
            $n     = $areaNow[$key] ?? null;
            $hits  = (int)($n['hits'] ?? 0);
            $tcnt  = $n ? count($n['tenants']) : 0;
            $base  = $aud === 'all' ? array_sum($activeByType) : $activeByType[$aud];
            $prevH = $areaPrev[$key] ?? 0;
            $areas[] = [
                'key'      => $key,
                'label'    => $label,
                'group'    => $group,
                'audience' => $aud,
                'portal'   => str_starts_with($key, 'p_'),
                'hits'     => $hits,
                'users'    => (int)($n['users'] ?? 0),
                'tenants'  => $tcnt,
                'reach'    => $base > 0 ? round(100 * $tcnt / $base) : null,
                'trend'    => $prevH > 0 ? round(100 * ($hits - $prevH) / $prevH) : ($hits > 0 ? null : 0),
            ];
        }
        usort($areas, fn($a, $b) => $b['hits'] <=> $a['hits']);
        $staffAreas  = array_values(array_filter($areas, fn($a) => !$a['portal'] && $a['key'] !== 'sonstiges'));
        $portalAreas = array_values(array_filter($areas, fn($a) => $a['portal'] && $a['key'] !== 'p_sonstiges'));
        $maxStaff    = max(1, $staffAreas[0]['hits'] ?? 1);

        /* kaum genutzt: Reichweite < 25 % der passenden aktiven Kunden (nur wenn es aktive Kunden gibt) */
        $underused = array_values(array_filter(
            $staffAreas,
            fn($a) => $a['reach'] !== null && $a['reach'] < 25 && !in_array($a['key'], ['profil', 'suche'], true)
        ));
        usort($underused, fn($a, $b) => [$a['reach'], $a['hits']] <=> [$b['reach'], $b['hits']]);

        /* Heatmap Wochentag × Stunde */
        $heat = array_fill(0, 7, array_fill(0, 24, 0));
        foreach ($q(
            "SELECT WEEKDAY(day) wd, hour, SUM(hits) h FROM platform_usage_hours WHERE day BETWEEN ? AND ? GROUP BY wd, hour",
            [$from, $today]
        ) as $r) {
            $heat[(int)$r['wd']][(int)$r['hour']] = (int)$r['h'];
        }
        $heatMax = max(1, max(array_map('max', $heat)));

        /* Kunden: Aktivität, Trend, Risiko */
        $tNow = [];
        foreach ($q(
            "SELECT tenant_prefix p, SUM(hits) h, COUNT(DISTINCT user_hash) u, MAX(day) last_day
               FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY tenant_prefix",
            [$from, $today]
        ) as $r) {
            $tNow[$r['p']] = $r;
        }
        $tPrev = array_column($q(
            "SELECT tenant_prefix p, SUM(hits) h FROM platform_usage_daily WHERE day BETWEEN ? AND ? GROUP BY tenant_prefix",
            [$pFrom, $pTo]
        ), 'h', 'p');
        $tLast = array_column($q("SELECT tenant_prefix p, MAX(day) d FROM platform_usage_daily GROUP BY tenant_prefix"), 'd', 'p');
        $tTop = [];
        foreach ($q(
            "SELECT tenant_prefix p, area, SUM(hits) h FROM platform_usage_daily
              WHERE day BETWEEN ? AND ? AND area NOT IN ('dashboard','sonstiges') AND area NOT LIKE 'p\\_%'
              GROUP BY tenant_prefix, area",
            [$from, $today]
        ) as $r) {
            if (!isset($tTop[$r['p']]) || $r['h'] > $tTop[$r['p']][1]) {
                $tTop[$r['p']] = [$r['area'], (int)$r['h']];
            }
        }
        $tPortal = array_column($q(
            "SELECT tenant_prefix p, COUNT(DISTINCT user_hash) u FROM platform_usage_daily
              WHERE day BETWEEN ? AND ? AND channel IN ('portal_web','halter_app') GROUP BY tenant_prefix",
            [$from, $today]
        ), 'u', 'p');

        $customers = [];
        foreach ($tenants as $p => $t) {
            if (!in_array($t['status'], ['active', 'trial'], true)) {
                continue;
            }
            $h     = (int)($tNow[$p]['h'] ?? 0);
            $ph    = (int)($tPrev[$p] ?? 0);
            $last  = $tLast[$p] ?? null;
            $idle  = $last ? (int)floor((strtotime($today) - strtotime($last)) / 86400) : null;
            $trend = $ph > 0 ? (int)round(100 * ($h - $ph) / $ph) : null;
            $risk  = null;
            if ($last === null) {
                $risk = 'nie aktiv';
            } elseif ($idle >= 14) {
                $risk = "seit {$idle} Tagen inaktiv";
            } elseif ($trend !== null && $trend <= -50 && $ph >= 20) {
                $risk = "Nutzung {$trend} %";
            }
            $top = $tTop[$p][0] ?? null;
            $customers[] = [
                'id'        => $t['id'],
                'name'      => $t['name'],
                'type'      => $t['type'],
                'status'    => $t['status'],
                'hits'      => $h,
                'users'     => (int)($tNow[$p]['u'] ?? 0) - (int)($tPortal[$p] ?? 0) > 0 ? (int)($tNow[$p]['u'] ?? 0) - (int)($tPortal[$p] ?? 0) : 0,
                'portal'    => (int)($tPortal[$p] ?? 0),
                'last_day'  => $last,
                'idle'      => $idle,
                'trend'     => $trend,
                'top_area'  => $top ? (self::AREAS[$top][0] ?? $top) : null,
                'risk'      => $risk,
            ];
        }
        usort($customers, fn($a, $b) => $b['hits'] <=> $a['hits']);

        /* Praxis vs. Hundeschule */
        $byType = ['praxis' => ['tenants' => 0, 'hits' => 0, 'areas' => []], 'hundeschule' => ['tenants' => 0, 'hits' => 0, 'areas' => []]];
        foreach ($q(
            "SELECT tenant_prefix p, area, SUM(hits) h FROM platform_usage_daily
              WHERE day BETWEEN ? AND ? AND area NOT LIKE 'p\\_%' AND area NOT IN ('sonstiges','profil')
              GROUP BY tenant_prefix, area",
            [$from, $today]
        ) as $r) {
            $ty = $tenants[$r['p']]['type'] ?? 'praxis';
            $byType[$ty]['hits'] += (int)$r['h'];
            $byType[$ty]['areas'][$r['area']] = ($byType[$ty]['areas'][$r['area']] ?? 0) + (int)$r['h'];
        }
        foreach ($byType as $ty => &$b) {
            $b['tenants'] = $activeByType[$ty];
            $b['avg']     = $b['tenants'] > 0 ? (int)round($b['hits'] / $b['tenants']) : 0;
            arsort($b['areas']);
            $b['top'] = [];
            foreach (array_slice($b['areas'], 0, 5, true) as $k => $v) {
                $b['top'][] = ['label' => self::AREAS[$k][0] ?? $k, 'hits' => $v, 'pct' => $b['hits'] > 0 ? round(100 * $v / $b['hits']) : 0];
            }
            unset($b['areas']);
        }
        unset($b);

        $pct = fn(int $a, int $b) => $b > 0 ? (int)round(100 * ($a - $b) / $b) : null;

        return [
            'days'        => $days,
            'from'        => $from,
            'to'          => $today,
            'has_data'    => $now['views'] + $now['actions'] > 0,
            'kpi'         => [
                'views'          => $now['views'],
                'actions'        => $now['actions'],
                'users'          => $now['users'],
                'tenants'        => $now['tenants'],
                'tenants_total'  => count(array_filter($tenants, fn($t) => in_array($t['status'], ['active', 'trial'], true))),
                'views_trend'    => $pct($now['views'], $prev['views']),
                'actions_trend'  => $pct($now['actions'], $prev['actions']),
                'users_trend'    => $pct($now['users'], $prev['users']),
                'dau'            => round($dau, 1),
                'wau'            => $wau,
                'mau'            => $mau,
                'stickiness'     => $mau > 0 ? (int)round(100 * $dau / $mau) : 0,
            ],
            'daily'       => $daily,
            'channels'    => $channels,
            'staff_areas' => $staffAreas,
            'portal_areas'=> $portalAreas,
            'max_staff'   => $maxStaff,
            'underused'   => array_slice($underused, 0, 10),
            'heat'        => $heat,
            'heat_max'    => $heatMax,
            'customers'   => $customers,
            'at_risk'     => array_values(array_filter($customers, fn($c) => $c['risk'] !== null)),
            'by_type'     => $byType,
        ];
    }

    /* ═══════════════════════ Kunden-Umsatz ═══════════════════════ */

    public function revenue(): array
    {
        return $this->cached('revenue', fn() => $this->buildRevenue());
    }

    private function buildRevenue(): array
    {
        $tenants = $this->tenants();
        $months  = [];
        for ($i = 23; $i >= 0; $i--) {
            $months[] = date('Y-m', strtotime(date('Y-m-01') . " -{$i} months"));
        }
        $start   = $months[0] . '-01';
        $cur12   = array_slice($months, 12);
        $prev12  = array_slice($months, 0, 12);

        $platform = array_fill_keys($months, ['billed' => 0.0, 'paid' => 0.0, 'invoices' => 0, 'tenants' => 0,
                                               'appointments' => 0, 'patients' => 0]);
        $per      = [];
        $optout   = 0;
        $included = 0;

        foreach ($tenants as $p => $t) {
            if ($t['optout']) {
                $optout++;
                continue;
            }
            $billed = $this->monthly(
                "SELECT DATE_FORMAT(issue_date,'%Y-%m') m, SUM(total_gross) s, COUNT(*) n FROM `{$p}invoices`
                  WHERE issue_date >= ? AND status NOT IN ('draft','cancelled','cancellation') GROUP BY m",
                [$start]
            );
            $paid = $this->monthly(
                "SELECT DATE_FORMAT(COALESCE(paid_at, issue_date),'%Y-%m') m, SUM(total_gross) s, COUNT(*) n FROM `{$p}invoices`
                  WHERE status = 'paid' AND COALESCE(paid_at, issue_date) >= ? GROUP BY m",
                [$start]
            );
            $appts = $this->monthly(
                "SELECT DATE_FORMAT(start_at,'%Y-%m') m, 0 s, COUNT(*) n FROM `{$p}appointments`
                  WHERE start_at >= ? AND start_at < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    AND (status IS NULL OR status NOT IN ('cancelled','canceled','abgesagt')) GROUP BY m",
                [$start]
            );
            $pats = $this->monthly(
                "SELECT DATE_FORMAT(created_at,'%Y-%m') m, 0 s, COUNT(*) n FROM `{$p}patients` WHERE created_at >= ? GROUP BY m",
                [$start]
            );
            if ($billed === null && $appts === null) {
                continue; // Tabellen fehlen (z. B. Kunde nicht eingerichtet)
            }
            $included++;
            $sum12 = 0.0; $sumPrev = 0.0; $cnt12 = 0;
            $series = [];
            foreach ($months as $m) {
                $b  = (float)($billed[$m]['s'] ?? 0);
                $n  = (int)($billed[$m]['n'] ?? 0);
                $platform[$m]['billed']       += $b;
                $platform[$m]['paid']         += (float)($paid[$m]['s'] ?? 0);
                $platform[$m]['invoices']     += $n;
                $platform[$m]['appointments'] += (int)($appts[$m]['n'] ?? 0);
                $platform[$m]['patients']     += (int)($pats[$m]['n'] ?? 0);
                if ($b > 0) {
                    $platform[$m]['tenants']++;
                }
                if (in_array($m, $cur12, true)) {
                    $sum12 += $b; $cnt12 += $n;
                    $series[] = round($b, 2);
                } else {
                    $sumPrev += $b;
                }
            }
            $per[] = [
                'id'        => $t['id'],
                'name'      => $t['name'],
                'type'      => $t['type'],
                'status'    => $t['status'],
                'sum12'     => round($sum12, 2),
                'prev12'    => round($sumPrev, 2),
                'trend'     => $sumPrev > 0 ? (int)round(100 * ($sum12 - $sumPrev) / $sumPrev) : null,
                'invoices'  => $cnt12,
                'avg_inv'   => $cnt12 > 0 ? round($sum12 / $cnt12, 2) : 0,
                'per_month' => round($sum12 / 12, 2),
                'series'    => $series,
                'this_month'=> round((float)($billed[end($months)]['s'] ?? 0), 2),
            ];
        }
        usort($per, fn($a, $b) => $b['sum12'] <=> $a['sum12']);

        /* Monatsreihen */
        $rows = [];
        foreach ($platform as $m => $v) {
            $rows[] = ['month' => $m] + array_map(fn($x) => is_float($x) ? round($x, 2) : $x, $v);
        }
        $last12 = array_slice($rows, 12);
        $prev   = array_slice($rows, 0, 12);
        $sum    = fn(array $r, string $k) => array_sum(array_column($r, $k));

        /* Stärkste/schwächste Monate der letzten 12 (Ø je umsatzstarkem Kunden, damit Wachstum nicht verzerrt) */
        $ranked = array_values(array_filter($last12, fn($r) => $r['month'] !== date('Y-m')));
        foreach ($ranked as &$r) {
            $r['per_tenant'] = $r['tenants'] > 0 ? round($r['billed'] / $r['tenants'], 2) : 0;
        }
        unset($r);
        $byVal = $ranked;
        usort($byVal, fn($a, $b) => $b['billed'] <=> $a['billed']);
        $best  = array_slice($byVal, 0, 3);
        $worst = array_slice(array_reverse(array_filter($byVal, fn($r) => $r['billed'] > 0)), 0, 3);

        /* Saison: Ø je Kalendermonat über alle Jahre mit Daten (Index 100 = Durchschnitt) */
        $cal = array_fill(1, 12, []);
        foreach ($rows as $r) {
            if ($r['billed'] > 0 && $r['month'] !== date('Y-m')) {
                $cal[(int)substr($r['month'], 5, 2)][] = $r['tenants'] > 0 ? $r['billed'] / $r['tenants'] : 0;
            }
        }
        $calAvg = array_map(fn($v) => $v ? array_sum($v) / count($v) : null, $cal);
        $mean   = array_filter($calAvg, fn($v) => $v !== null);
        $mean   = $mean ? array_sum($mean) / count($mean) : 0;
        $season = [];
        foreach ($calAvg as $mi => $v) {
            $season[] = ['m' => $mi, 'index' => ($v !== null && $mean > 0) ? (int)round(100 * $v / $mean) : null];
        }

        /* Praxis vs. Hundeschule */
        $types = ['praxis' => ['tenants' => 0, 'sum12' => 0.0], 'hundeschule' => ['tenants' => 0, 'sum12' => 0.0]];
        foreach ($per as $c) {
            $types[$c['type']]['tenants']++;
            $types[$c['type']]['sum12'] += $c['sum12'];
        }
        foreach ($types as &$ty) {
            $ty['avg'] = $ty['tenants'] > 0 ? round($ty['sum12'] / $ty['tenants'], 2) : 0;
        }
        unset($ty);

        $s12 = $sum($last12, 'billed'); $sPrev = $sum($prev, 'billed');
        return [
            'months'    => $rows,
            'last12'    => $last12,
            'prev12'    => $prev,
            'kpi'       => [
                'billed12'     => round($s12, 2),
                'billed_trend' => $sPrev > 0 ? (int)round(100 * ($s12 - $sPrev) / $sPrev) : null,
                'paid12'       => round($sum($last12, 'paid'), 2),
                'paid_rate'    => $s12 > 0 ? (int)round(100 * $sum($last12, 'paid') / $s12) : null,
                'invoices12'   => $sum($last12, 'invoices'),
                'avg_invoice'  => $sum($last12, 'invoices') > 0 ? round($s12 / $sum($last12, 'invoices'), 2) : 0,
                'this_month'   => end($rows)['billed'] ?? 0,
                'appointments12' => $sum($last12, 'appointments'),
                'patients12'   => $sum($last12, 'patients'),
                'per_tenant'   => $included > 0 ? round($s12 / $included, 2) : 0,
            ],
            'best'      => $best,
            'worst'     => $worst,
            'season'    => $season,
            'top'       => array_slice($per, 0, 10),
            'top_praxis'=> array_slice(array_values(array_filter($per, fn($c) => $c['type'] === 'praxis')), 0, 5),
            'top_hund'  => array_slice(array_values(array_filter($per, fn($c) => $c['type'] === 'hundeschule')), 0, 5),
            'growth'    => array_slice(array_values(array_filter(
                (function () use ($per) { $g = $per; usort($g, fn($a, $b) => ($b['trend'] ?? -999) <=> ($a['trend'] ?? -999)); return $g; })(),
                fn($c) => $c['trend'] !== null && $c['prev12'] >= 100
            )), 0, 5),
            'types'     => $types,
            'included'  => $included,
            'optout'    => $optout,
        ];
    }

    /** @return array<string, array{s:float,n:int}>|null  null = Tabelle fehlt */
    private function monthly(string $sql, array $params): ?array
    {
        try {
            $out = [];
            foreach ($this->db->fetchAll($sql, $params) as $r) {
                $out[(string)$r['m']] = ['s' => (float)$r['s'], 'n' => (int)$r['n']];
            }
            return $out;
        } catch (\Throwable) {
            return null;
        }
    }

    /* ═══════════════════════ Cache ═══════════════════════ */

    private function cached(string $key, callable $build): array
    {
        $dir  = dirname(__DIR__, 2) . '/storage/cache/analytics';
        $file = $dir . '/' . $key . '.json';
        if (empty($_GET['refresh']) && is_file($file) && filemtime($file) > time() - 900) {
            $data = json_decode((string)file_get_contents($file), true);
            if (is_array($data)) {
                $data['cached_at'] = date('H:i', (int)filemtime($file));
                return $data;
            }
        }
        $data = $build();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
        $data['cached_at'] = date('H:i');
        return $data;
    }
}
