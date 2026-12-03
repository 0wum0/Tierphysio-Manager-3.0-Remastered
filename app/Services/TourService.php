<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Repositories\SettingsRepository;

/**
 * Tourenplanung für Hausbesuche.
 *
 * - Adressen der Tierhalter → Koordinaten (OpenStreetMap Nominatim, mit Cache)
 * - Strecke + Fahrzeiten (OSRM), Fallback: Luftlinie × Umwegfaktor
 * - Vorschlag für eine optimierte Reihenfolge (Nearest Neighbour + 2-opt)
 *
 * Es werden keine Termine verändert – alles ist nur Anzeige/Vorschlag.
 */
class TourService
{
    private const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';
    private const OSRM_URL      = 'https://router.project-osrm.org';
    private const USER_AGENT    = 'TheraPano-Tourenplanung/1.0 (+https://therapano.de)';
    private const DETOUR_FACTOR = 1.3;   // Luftlinie → Straße
    private const AVG_KMH       = 55.0;  // Fallback-Geschwindigkeit
    private const MAX_NEW_GEOCODES = 20; // pro Anfrage (Nominatim: max. 1 Anfrage/Sekunde)

    private bool $cacheReady = false;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsRepository $settings
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    /* ── Daten ─────────────────────────────────────────────────────────── */

    public function practiceAddress(): array
    {
        $s = [];
        try { $s = $this->settings->all(); } catch (\Throwable) {}
        return [
            'name'   => (string)($s['company_name'] ?? 'Praxis'),
            'street' => trim((string)($s['company_street'] ?? '')),
            'zip'    => trim((string)($s['company_zip'] ?? '')),
            'city'   => trim((string)($s['company_city'] ?? '')),
        ];
    }

    /** Termine eines Tages inkl. Halteradresse (über Termin-Halter oder Patienten-Halter). */
    public function appointmentsForDay(string $date): array
    {
        $a = $this->t('appointments');
        $p = $this->t('patients');
        $o = $this->t('owners');
        try {
            return $this->db->fetchAll(
                "SELECT a.id, a.title, a.start_at, a.end_at, a.status, a.patient_id,
                        p.name AS patient_name,
                        o.id AS owner_id, o.first_name, o.last_name, o.phone, o.street, o.zip, o.city
                   FROM `{$a}` a
              LEFT JOIN `{$p}` p ON p.id = a.patient_id
              LEFT JOIN `{$o}` o ON o.id = COALESCE(a.owner_id, p.owner_id)
                  WHERE a.start_at >= ? AND a.start_at < ?
                    AND a.status NOT IN ('cancelled','noshow')
                    AND a.all_day = 0
               ORDER BY a.start_at ASC
                  LIMIT 60",
                [$date . ' 00:00:00', date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00']
            );
        } catch (\Throwable $e) {
            error_log('[TourService] appointments: ' . $e->getMessage());
            return [];
        }
    }

    /* ── Geokodierung ──────────────────────────────────────────────────── */

    public static function addressLine(string $street, string $zip, string $city): string
    {
        return trim(preg_replace('/\s+/', ' ', trim($street) . ', ' . trim($zip . ' ' . $city)) ?? '', ' ,');
    }

    private function ensureCache(): void
    {
        if ($this->cacheReady) return;
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `{$this->t('geo_cache')}` (
                `address_hash` CHAR(40) NOT NULL PRIMARY KEY,
                `address`      VARCHAR(255) NOT NULL,
                `lat`          DECIMAL(10,7) NULL,
                `lng`          DECIMAL(10,7) NULL,
                `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $this->cacheReady = true;
    }

    /**
     * @param array<string,array{street:string,zip:string,city:string}> $addresses key → Adresse
     * @return array<string,array{lat:float,lng:float}|null>
     */
    public function geocodeMany(array $addresses): array
    {
        $out = [];
        try { $this->ensureCache(); } catch (\Throwable $e) { error_log('[TourService] cache: ' . $e->getMessage()); }
        $new = 0;
        foreach ($addresses as $key => $adr) {
            $line = self::addressLine($adr['street'] ?? '', $adr['zip'] ?? '', $adr['city'] ?? '');
            if (($adr['zip'] ?? '') === '' && ($adr['city'] ?? '') === '') { $out[$key] = null; continue; }
            $hash = sha1(mb_strtolower($line));
            $row = false;
            try {
                $row = $this->db->fetch("SELECT lat, lng FROM `{$this->t('geo_cache')}` WHERE address_hash = ?", [$hash]);
            } catch (\Throwable) {}
            if ($row) {
                $out[$key] = ($row['lat'] !== null) ? ['lat' => (float)$row['lat'], 'lng' => (float)$row['lng']] : null;
                continue;
            }
            if ($new >= self::MAX_NEW_GEOCODES) { $out[$key] = null; continue; }
            if ($new > 0) usleep(1100000);
            $new++;
            $coords = $this->nominatim($adr);
            if ($coords === false) { $out[$key] = null; continue; } // Dienst nicht erreichbar → nicht cachen
            try {
                $this->db->query(
                    "INSERT IGNORE INTO `{$this->t('geo_cache')}` (address_hash, address, lat, lng) VALUES (?, ?, ?, ?)",
                    [$hash, mb_substr($line, 0, 255), $coords['lat'] ?? null, $coords['lng'] ?? null]
                );
            } catch (\Throwable) {}
            $out[$key] = $coords ?: null;
        }
        return $out;
    }

    /** @return array{lat:float,lng:float}|null|false  (false = Dienst nicht erreichbar) */
    private function nominatim(array $adr): array|null|false
    {
        $q = http_build_query([
            'street'       => $adr['street'] ?? '',
            'postalcode'   => $adr['zip'] ?? '',
            'city'         => $adr['city'] ?? '',
            'countrycodes' => 'de,at,ch',
            'format'       => 'jsonv2',
            'limit'        => 1,
        ]);
        $res = $this->httpGet(self::NOMINATIM_URL . '?' . $q);
        if ($res === null) return false;
        $data = json_decode($res, true);
        if (!is_array($data)) return false;
        if (!$data) {
            // zweiter Versuch: nur PLZ + Ort (z. B. bei Tippfehler in der Straße)
            $q2 = http_build_query(['postalcode' => $adr['zip'] ?? '', 'city' => $adr['city'] ?? '', 'countrycodes' => 'de,at,ch', 'format' => 'jsonv2', 'limit' => 1]);
            usleep(1100000);
            $res2 = $this->httpGet(self::NOMINATIM_URL . '?' . $q2);
            $data = $res2 !== null ? (json_decode($res2, true) ?: []) : [];
            if (!$data) return null;
        }
        return ['lat' => (float)$data[0]['lat'], 'lng' => (float)$data[0]['lon']];
    }

    private function httpGet(string $url, int $timeout = 8): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Accept-Language: de'],
        ]);
        $raw    = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $status < 200 || $status >= 300) {
            error_log('[TourService] HTTP ' . $status . ' ' . preg_replace('/\?.*/', '', $url));
            return null;
        }
        return (string)$raw;
    }

    /* ── Strecke ───────────────────────────────────────────────────────── */

    public static function haversineKm(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;
        return 2 * $r * asin(min(1.0, sqrt($h)));
    }

    /** Schätzung, wenn OSRM nicht erreichbar ist. */
    public static function estimateLeg(array $a, array $b): array
    {
        $km = self::haversineKm($a, $b) * self::DETOUR_FACTOR;
        return ['distance_km' => round($km, 1), 'duration_min' => (int)round($km / self::AVG_KMH * 60)];
    }

    /**
     * Strecke über alle Punkte in der gegebenen Reihenfolge.
     * @param array<int,array{lat:float,lng:float}> $points
     * @return array{legs:array,geometry:?array,source:string}
     */
    public function route(array $points): array
    {
        $points = array_values($points);
        if (count($points) < 2) return ['legs' => [], 'geometry' => null, 'source' => 'none'];
        $coords = implode(';', array_map(fn($p) => sprintf('%.6f,%.6f', $p['lng'], $p['lat']), $points));
        $res = $this->httpGet(self::OSRM_URL . '/route/v1/driving/' . $coords . '?overview=simplified&geometries=geojson&steps=false', 10);
        $data = $res !== null ? json_decode($res, true) : null;
        if (is_array($data) && ($data['code'] ?? '') === 'Ok' && !empty($data['routes'][0]['legs'])) {
            $legs = [];
            foreach ($data['routes'][0]['legs'] as $leg) {
                $legs[] = ['distance_km' => round(($leg['distance'] ?? 0) / 1000, 1), 'duration_min' => (int)round(($leg['duration'] ?? 0) / 60)];
            }
            return ['legs' => $legs, 'geometry' => $data['routes'][0]['geometry']['coordinates'] ?? null, 'source' => 'osrm'];
        }
        $legs = [];
        for ($i = 1; $i < count($points); $i++) {
            $legs[] = self::estimateLeg($points[$i - 1], $points[$i]);
        }
        return ['legs' => $legs, 'geometry' => null, 'source' => 'luftlinie'];
    }

    /**
     * Optimierte Reihenfolge (offene Tour ab Startpunkt, Rückkehr zum Start, wenn $roundTrip).
     * Index 0 = Startpunkt (bleibt fest). Gibt die Reihenfolge der Indizes zurück.
     */
    public static function optimizeOrder(array $points, bool $roundTrip = true): array
    {
        $n = count($points);
        if ($n <= 3) return range(0, $n - 1);
        $d = [];
        for ($i = 0; $i < $n; $i++) for ($j = 0; $j < $n; $j++) $d[$i][$j] = $i === $j ? 0.0 : self::haversineKm($points[$i], $points[$j]);

        // Nearest Neighbour ab Index 0
        $order = [0]; $left = range(1, $n - 1);
        while ($left) {
            $last = end($order); $best = null; $bestD = INF;
            foreach ($left as $k => $c) { if ($d[$last][$c] < $bestD) { $bestD = $d[$last][$c]; $best = $k; } }
            $order[] = $left[$best]; unset($left[$best]);
        }
        // 2-opt
        $len = function (array $o) use ($d, $roundTrip): float {
            $s = 0.0; for ($i = 1; $i < count($o); $i++) $s += $d[$o[$i - 1]][$o[$i]];
            return $roundTrip ? $s + $d[end($o)][$o[0]] : $s;
        };
        $improved = true; $guard = 0;
        while ($improved && $guard++ < 200) {
            $improved = false;
            for ($i = 1; $i < $n - 1; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    $cand = array_merge(array_slice($order, 0, $i), array_reverse(array_slice($order, $i, $k - $i + 1)), array_slice($order, $k + 1));
                    if ($len($cand) + 1e-9 < $len($order)) { $order = $cand; $improved = true; }
                }
            }
        }
        return $order;
    }

    public static function googleMapsUrl(array $addressLines): string
    {
        $lines = array_values(array_filter($addressLines));
        if (count($lines) < 2) return '';
        $origin = array_shift($lines);
        $dest   = array_pop($lines);
        $params = ['api' => 1, 'origin' => $origin, 'destination' => $dest, 'travelmode' => 'driving'];
        if ($lines) $params['waypoints'] = implode('|', array_slice($lines, 0, 9));
        return 'https://www.google.com/maps/dir/?' . http_build_query($params);
    }

    /* ── Gesamtplan ────────────────────────────────────────────────────── */

    public function planDay(string $date, bool $fromPractice = true, array $excludeIds = []): array
    {
        $practice = $this->practiceAddress();
        $apts = array_values(array_filter($this->appointmentsForDay($date), fn($a) => !in_array((int)$a['id'], $excludeIds, true)));

        $toGeo = [];
        if ($fromPractice && ($practice['zip'] !== '' || $practice['city'] !== '')) {
            $toGeo['start'] = $practice;
        }
        foreach ($apts as $a) {
            $toGeo['a' . $a['id']] = ['street' => (string)$a['street'], 'zip' => (string)$a['zip'], 'city' => (string)$a['city']];
        }
        $geo = $this->geocodeMany($toGeo);

        $stops = []; $noAddress = [];
        foreach ($apts as $a) {
            $c = $geo['a' . $a['id']] ?? null;
            $item = [
                'id'           => (int)$a['id'],
                'start'        => date('H:i', strtotime((string)$a['start_at'])),
                'end'          => date('H:i', strtotime((string)$a['end_at'])),
                'start_ts'     => strtotime((string)$a['start_at']),
                'end_ts'       => strtotime((string)$a['end_at']),
                'title'        => (string)$a['title'],
                'patient'      => (string)($a['patient_name'] ?? ''),
                'patient_id'   => $a['patient_id'] !== null ? (int)$a['patient_id'] : null,
                'owner'        => trim(($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? '')),
                'phone'        => (string)($a['phone'] ?? ''),
                'address'      => self::addressLine((string)$a['street'], (string)$a['zip'], (string)$a['city']),
                'lat'          => $c['lat'] ?? null,
                'lng'          => $c['lng'] ?? null,
            ];
            if ($c) $stops[] = $item; else $noAddress[] = $item;
        }

        $start = null;
        if (!empty($geo['start'])) {
            $start = ['label' => $practice['name'], 'address' => self::addressLine($practice['street'], $practice['zip'], $practice['city'])] + $geo['start'];
        }

        // Tour in Terminreihenfolge
        $points = [];
        if ($start) $points[] = $start;
        foreach ($stops as $s) $points[] = ['lat' => $s['lat'], 'lng' => $s['lng']];
        if ($start && $stops) $points[] = $start; // Rückfahrt
        $route = $this->route($points);

        $offset = $start ? 0 : -1;
        $warnings = [];
        foreach ($stops as $i => &$s) {
            $legIdx = $i + $offset;
            $s['leg'] = ($legIdx >= 0 && isset($route['legs'][$legIdx])) ? $route['legs'][$legIdx] : null;
            if ($i > 0 && $s['leg']) {
                $gap = (int)floor(($s['start_ts'] - $stops[$i - 1]['end_ts']) / 60);
                $s['gap_min'] = $gap;
                if ($s['leg']['duration_min'] > $gap) {
                    $s['warning'] = 'Fahrzeit ca. ' . $s['leg']['duration_min'] . ' Min, aber nur ' . max(0, $gap) . ' Min Zeit seit dem vorherigen Termin.';
                    $warnings[] = $s['start'] . ' ' . ($s['patient'] ?: $s['title']) . ': ' . $s['warning'];
                }
            }
        }
        unset($s);
        $return = ($start && $stops) ? (end($route['legs']) ?: null) : null;

        $totalKm = 0.0; $totalMin = 0;
        foreach ($route['legs'] as $l) { $totalKm += $l['distance_km']; $totalMin += $l['duration_min']; }

        // Optimierungsvorschlag (nur Reihenfolge, Zeiten bleiben unverändert)
        $suggestion = null;
        if (count($stops) >= 3) {
            $pts = $start ? array_merge([$start], array_map(fn($s) => ['lat' => $s['lat'], 'lng' => $s['lng']], $stops))
                          : array_map(fn($s) => ['lat' => $s['lat'], 'lng' => $s['lng']], $stops);
            $order = self::optimizeOrder($pts, (bool)$start);
            $idxs  = $start ? array_map(fn($i) => $i - 1, array_slice($order, 1)) : $order;
            $current = range(0, count($stops) - 1);
            if ($idxs !== $current) {
                $optPts = [];
                if ($start) $optPts[] = $start;
                foreach ($idxs as $i) $optPts[] = $pts[$start ? $i + 1 : $i];
                if ($start) $optPts[] = $start;
                $optRoute = $this->route($optPts);
                $km = 0.0; $min = 0;
                foreach ($optRoute['legs'] as $l) { $km += $l['distance_km']; $min += $l['duration_min']; }
                if ($min < $totalMin || $km < $totalKm - 0.5) {
                    $suggestion = [
                        'order'        => array_map(fn($i) => $stops[$i]['id'], $idxs),
                        'labels'       => array_map(fn($i) => ($stops[$i]['patient'] ?: $stops[$i]['title']) . ' (' . $stops[$i]['address'] . ')', $idxs),
                        'distance_km'  => round($km, 1),
                        'duration_min' => $min,
                        'saving_km'    => round($totalKm - $km, 1),
                        'saving_min'   => $totalMin - $min,
                    ];
                }
            }
        }

        $lines = [];
        if ($start) $lines[] = $start['address'];
        foreach ($stops as $s) $lines[] = $s['address'];
        if ($start && $stops) $lines[] = $start['address'];

        return [
            'date'          => $date,
            'start'         => $start,
            'practice_set'  => $practice['zip'] !== '' || $practice['city'] !== '',
            'stops'         => array_map(function ($s) { unset($s['start_ts'], $s['end_ts']); return $s; }, $stops),
            'no_address'    => array_map(function ($s) { unset($s['start_ts'], $s['end_ts']); return $s; }, $noAddress),
            'return_leg'    => $return,
            'total_km'      => round($totalKm, 1),
            'total_min'     => $totalMin,
            'geometry'      => $route['geometry'],
            'route_source'  => $route['source'],
            'warnings'      => $warnings,
            'suggestion'    => $suggestion,
            'maps_url'      => self::googleMapsUrl($lines),
        ];
    }
}
