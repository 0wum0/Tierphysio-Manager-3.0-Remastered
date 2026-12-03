<?php

declare(strict_types=1);

namespace Saas\Services;

use Saas\Repositories\PlanRepository;
use Saas\Repositories\SettingsRepository;

/**
 * Agent-Readiness für die Marketing-Domain therapano.de:
 * Firmendaten, JSON-LD, Sitemap-Liste, llms.txt und HTML→Markdown.
 *
 * Firmendaten kommen ausschließlich aus den Plattform-Einstellungen
 * (saas_settings, gleiche Quelle wie das Impressum) – nichts hartkodiert.
 */
class AgentReadyService
{
    public const BASE_URL = 'https://therapano.de';

    /** Öffentliche Seiten: Pfad => [Titel, Priorität, Änderungsfrequenz] */
    public const PUBLIC_PAGES = [
        '/'                 => ['TheraPano – Praxis-Software für Tiertherapie', '1.0', 'weekly'],
        '/ueber-uns'        => ['Über TheraPano', '0.7', 'monthly'],
        '/kontakt'          => ['Kontakt', '0.7', 'monthly'],
        '/demo'             => ['Live-Demo', '0.8', 'monthly'],
        '/register'         => ['Registrieren & Tarife', '0.8', 'weekly'],
        '/impressum'        => ['Impressum', '0.3', 'yearly'],
        '/datenschutz'      => ['Datenschutzerklärung', '0.3', 'yearly'],
        '/legal/agb'        => ['Allgemeine Geschäftsbedingungen', '0.3', 'yearly'],
        '/legal/av-vertrag' => ['Auftragsverarbeitungsvertrag', '0.3', 'yearly'],
    ];

    private ?array $settings = null;
    private ?array $plans = null;

    public function __construct(
        private SettingsRepository $settingsRepo,
        private PlanRepository     $planRepo
    ) {}

    private function settings(): array
    {
        if ($this->settings === null) {
            try {
                $this->settings = $this->settingsRepo->allFlat();
            } catch (\Throwable) {
                $this->settings = [];
            }
        }
        return $this->settings;
    }

    public function plans(): array
    {
        if ($this->plans === null) {
            try {
                $this->plans = $this->planRepo->allActive();
            } catch (\Throwable) {
                $this->plans = [];
            }
        }
        return $this->plans;
    }

    public function company(): array
    {
        $s = $this->settings();
        return [
            'name'    => trim((string)($s['company_name'] ?? '')) ?: 'TheraPano',
            'owner'   => trim((string)($s['company_owner'] ?? '')),
            'street'  => trim((string)($s['company_address'] ?? '')),
            'zip'     => trim((string)($s['company_zip'] ?? '')),
            'city'    => trim((string)($s['company_city'] ?? '')),
            'country' => trim((string)($s['company_country'] ?? '')) ?: 'Deutschland',
            'phone'   => trim((string)($s['company_phone'] ?? '')),
            'email'   => trim((string)($s['company_email'] ?? '')) ?: 'info@therapano.de',
        ];
    }

    /**
     * sameAs: eigene Profile/Präsenzen. Zusätzliche Social-Profile können in den
     * Einstellungen unter `company_social_links` (eine URL pro Zeile) gepflegt werden.
     */
    public function sameAs(): array
    {
        $links = ['https://app.therapano.de', 'https://portal.therapano.de'];
        $extra = (string)($this->settings()['company_social_links'] ?? '');
        foreach (preg_split('/[\s,]+/', $extra) ?: [] as $u) {
            if (preg_match('#^https://[^\s"<>]+$#', $u)) {
                $links[] = $u;
            }
        }
        return array_values(array_unique($links));
    }

    public function telHref(string $phone): string
    {
        return preg_replace('/[^0-9+]/', '', $phone) ?? '';
    }

    public function jsonLd(string $path = '/', string $title = ''): string
    {
        $base = self::BASE_URL;
        $c    = $this->company();
        $url  = $base . ($path === '/' ? '/' : $path);

        $org = [
            '@type'  => ['Organization', 'LocalBusiness'],
            '@id'    => $base . '/#organization',
            'name'   => $c['name'],
            'url'    => $base . '/',
            'logo'   => $base . '/logo.svg',
            'image'  => $base . '/logo.svg',
            'email'  => $c['email'],
            'sameAs' => $this->sameAs(),
            'contactPoint' => [[
                '@type'             => 'ContactPoint',
                'contactType'       => 'customer support',
                'email'             => $c['email'],
                'availableLanguage' => ['de'],
                'areaServed'        => ['DE', 'AT', 'CH'],
            ]],
        ];
        if ($c['owner'] !== '') {
            $org['founder'] = ['@type' => 'Person', 'name' => $c['owner']];
        }
        if ($c['phone'] !== '') {
            $org['telephone'] = $c['phone'];
            $org['contactPoint'][0]['telephone'] = $c['phone'];
        }
        if ($c['street'] !== '' || $c['city'] !== '') {
            $org['address'] = array_filter([
                '@type'           => 'PostalAddress',
                'streetAddress'   => $c['street'],
                'postalCode'      => $c['zip'],
                'addressLocality' => $c['city'],
                'addressCountry'  => $c['country'] === 'Deutschland' ? 'DE' : $c['country'],
            ]);
        }

        $offers = [];
        foreach ($this->plans() as $p) {
            $offers[] = [
                '@type'         => 'Offer',
                'name'          => (string)($p['name'] ?? ''),
                'price'         => number_format((float)($p['price_month'] ?? 0), 2, '.', ''),
                'priceCurrency' => 'EUR',
                'url'           => $base . '/register/' . rawurlencode((string)($p['slug'] ?? '')),
                'category'      => 'Monatsabo',
            ];
        }

        $software = [
            '@type'               => 'SoftwareApplication',
            '@id'                 => $base . '/#software',
            'name'                => 'TheraPano',
            'applicationCategory' => 'BusinessApplication',
            'applicationSubCategory' => 'Praxisverwaltung für Tiertherapie',
            'operatingSystem'     => 'Web, Android, Windows',
            'url'                 => $base . '/',
            'inLanguage'          => 'de',
            'description'         => 'Praxis-Software für Tierphysiotherapeuten, Tierheilpraktiker und Hundeschulen: Patientenakte, Termine, GoBD-konforme Rechnungen, Besitzerportal.',
            'publisher'           => ['@id' => $base . '/#organization'],
        ];
        if ($offers) {
            $software['offers'] = $offers;
        }

        $graph = [
            $org,
            [
                '@type'      => 'WebSite',
                '@id'        => $base . '/#website',
                'url'        => $base . '/',
                'name'       => 'TheraPano',
                'inLanguage' => 'de',
                'publisher'  => ['@id' => $base . '/#organization'],
            ],
            [
                '@type'      => 'WebPage',
                '@id'        => $url . '#webpage',
                'url'        => $url,
                'name'       => $title !== '' ? $title : (self::PUBLIC_PAGES[$path][0] ?? 'TheraPano'),
                'isPartOf'   => ['@id' => $base . '/#website'],
                'about'      => ['@id' => $base . '/#software'],
                'inLanguage' => 'de',
            ],
            $software,
        ];

        if ($path !== '/') {
            $graph[] = [
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Startseite', 'item' => $base . '/'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => self::PUBLIC_PAGES[$path][0] ?? ($title ?: $path), 'item' => $url],
                ],
            ];
        }

        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP
        );
        return $json ?: '{}';
    }

    public function robotsTxt(): string
    {
        $b = self::BASE_URL;
        return "# TheraPano – robots.txt\n"
            . "User-agent: *\n"
            . "Content-Signal: search=yes, ai-input=yes, ai-train=no\n"
            . "Allow: /\n"
            . "Disallow: /admin\n"
            . "Disallow: /account\n"
            . "Disallow: /api/\n"
            . "Disallow: /login\n"
            . "Disallow: /logout\n"
            . "Disallow: /forgot-password\n"
            . "Disallow: /reset-password\n"
            . "Disallow: /check-tid\n"
            . "Disallow: /register/payment-success\n"
            . "\n"
            . "Sitemap: {$b}/sitemap.xml\n";
    }

    public function sitemapXml(): string
    {
        $b   = self::BASE_URL;
        $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
             . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        $paths = self::PUBLIC_PAGES;
        foreach ($this->plans() as $p) {
            $slug = (string)($p['slug'] ?? '');
            if ($slug !== '' && preg_match('/^[a-z0-9_-]+$/i', $slug)) {
                $paths['/register/' . $slug] = ['', '0.6', 'monthly'];
            }
        }
        foreach ($paths as $path => [, $prio, $freq]) {
            $out .= "  <url><loc>" . htmlspecialchars($b . $path, ENT_XML1) . "</loc>"
                  . "<changefreq>{$freq}</changefreq><priority>{$prio}</priority></url>\n";
        }
        return $out . "</urlset>\n";
    }

    public function llmsTxt(): string
    {
        $b = self::BASE_URL;
        $c = $this->company();
        $lines = [
            '# TheraPano',
            '',
            '> TheraPano ist eine webbasierte Praxis-Software (SaaS, EU-Hosting, DSGVO, GoBD) für Tierphysiotherapeuten, Tierheilpraktiker, mobile Praxen und Hundeschulen. Sie vereint Patientenakte, Terminplanung, Rechnungen mit Mahnwesen, Therapieverlauf (TCP), 3D-Schmerzanalyse und ein Besitzerportal.',
            '',
            '- Web-App für Praxen: https://app.therapano.de',
            '- Besitzerportal für Tierhalter: https://portal.therapano.de',
            '- Alle Seiten dieser Domain liefern mit `Accept: text/markdown` (oder Endung `.md`) eine Markdown-Fassung.',
            '',
            '## Seiten',
            '',
        ];
        foreach (self::PUBLIC_PAGES as $path => [$title]) {
            $md = $path === '/' ? '/index.md' : $path . '.md';
            $lines[] = "- [{$title}]({$b}{$md})";
        }
        $plans = $this->plans();
        if ($plans) {
            $lines[] = '';
            $lines[] = '## Tarife';
            $lines[] = '';
            foreach ($plans as $p) {
                $price = number_format((float)($p['price_month'] ?? 0), 2, ',', '.');
                $desc  = trim(strip_tags((string)($p['description'] ?? '')));
                $lines[] = '- [' . ($p['name'] ?? '') . "]({$b}/register/" . rawurlencode((string)($p['slug'] ?? '')) . "): {$price} € / Monat" . ($desc !== '' ? " – {$desc}" : '');
            }
        }
        $lines[] = '';
        $lines[] = '## Kontakt';
        $lines[] = '';
        $lines[] = '- E-Mail: ' . $c['email'];
        if ($c['phone'] !== '') {
            $lines[] = '- Telefon: ' . $c['phone'];
        }
        $lines[] = "- Kontaktseite: {$b}/kontakt";
        $lines[] = '';
        $lines[] = '## Für Agenten';
        $lines[] = '';
        $lines[] = "- MCP-Server-Card: {$b}/.well-known/mcp/server-card.json";
        $lines[] = "- MCP-Endpunkt (nur lesend, Streamable HTTP): {$b}/mcp";
        $lines[] = "- Sitemap: {$b}/sitemap.xml";
        $lines[] = '';
        $lines[] = '## Optional';
        $lines[] = '';
        $lines[] = "- [Live-Demo]({$b}/demo)";
        $lines[] = "- [Datenschutz]({$b}/datenschutz.md)";
        return implode("\n", $lines) . "\n";
    }

    public function serverCard(): array
    {
        $b = self::BASE_URL;
        return [
            '$schema'         => 'https://static.modelcontextprotocol.io/schemas/mcp-server-card/v1.json',
            'version'         => '1.0',
            'protocolVersion' => '2025-06-18',
            'serverInfo'      => [
                'name'    => 'de.therapano/public-info',
                'title'   => 'TheraPano – öffentliche Produktinfos',
                'version' => '1.0.0',
            ],
            'description'      => 'Nur lesender MCP-Server mit öffentlichen Infos zu TheraPano: Produkt, Tarife, Kontakt. Keine Praxis- oder Patientendaten.',
            'documentationUrl' => $b . '/llms.txt',
            'iconUrl'          => $b . '/logo.svg',
            'transport'        => ['type' => 'streamable-http', 'endpoint' => $b . '/mcp'],
            'capabilities'     => ['tools' => ['listChanged' => false]],
            'authentication'   => ['required' => false],
            'tools'            => array_map(
                fn(array $t) => ['name' => $t['name'], 'title' => $t['title'], 'description' => $t['description']],
                $this->mcpTools()
            ),
        ];
    }

    public function mcpTools(): array
    {
        $none = ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
        return [
            ['name' => 'get_product_info', 'title' => 'Produktinfos',  'description' => 'Was TheraPano ist, für wen es gedacht ist und welche Funktionen es bietet.', 'inputSchema' => $none, 'annotations' => ['readOnlyHint' => true]],
            ['name' => 'get_pricing',      'title' => 'Tarife',        'description' => 'Aktuelle Tarife mit Monats-/Jahrespreis und Registrierungslink.',          'inputSchema' => $none, 'annotations' => ['readOnlyHint' => true]],
            ['name' => 'get_contact',      'title' => 'Kontakt',       'description' => 'Kontaktdaten des Anbieters (E-Mail, Telefon, Adresse).',                   'inputSchema' => $none, 'annotations' => ['readOnlyHint' => true]],
        ];
    }

    public function callTool(string $name): ?string
    {
        switch ($name) {
            case 'get_product_info':
                return $this->llmsTxt();
            case 'get_pricing':
                $rows = [];
                foreach ($this->plans() as $p) {
                    $rows[] = [
                        'name'        => $p['name'] ?? '',
                        'slug'        => $p['slug'] ?? '',
                        'price_month' => (float)($p['price_month'] ?? 0),
                        'price_year'  => (float)($p['price_year'] ?? 0),
                        'currency'    => 'EUR',
                        'description' => trim(strip_tags((string)($p['description'] ?? ''))),
                        'register_url'=> self::BASE_URL . '/register/' . rawurlencode((string)($p['slug'] ?? '')),
                    ];
                }
                return (string)json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            case 'get_contact':
                $c = $this->company();
                return (string)json_encode([
                    'name'    => $c['name'],
                    'email'   => $c['email'],
                    'phone'   => $c['phone'],
                    'address' => trim($c['street'] . ', ' . $c['zip'] . ' ' . $c['city'], ', '),
                    'contact_page' => self::BASE_URL . '/kontakt',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        }
        return null;
    }

    /** Wandelt eine gerenderte HTML-Seite (Inhalt von <main>) in Markdown um. */
    public static function htmlToMarkdown(string $html, string $url = ''): string
    {
        $title = '';
        if (preg_match('#<title>(.*?)</title>#is', $html, $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (preg_match('#<main[^>]*>(.*)</main>#is', $html, $m)) {
            $html = $m[1];
        }
        $html = preg_replace('#<(script|style|svg|noscript|template|form|button)\b[^>]*>.*?</\1>#is', '', $html) ?? $html;
        $html = preg_replace('#<!--.*?-->#s', '', $html) ?? $html;

        $html = preg_replace_callback('#<h([1-6])[^>]*>(.*?)</h\1>#is', function ($m) {
            $t = trim(preg_replace('/\s+/', ' ', strip_tags($m[2])) ?? '');
            return $t === '' ? '' : "\n\n" . str_repeat('#', (int)$m[1]) . ' ' . $t . "\n\n";
        }, $html) ?? $html;
        $html = preg_replace_callback('#<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', function ($m) {
            $t = trim(preg_replace('/\s+/', ' ', strip_tags($m[2])) ?? '');
            $h = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($t === '' || str_starts_with($h, '#') || str_starts_with($h, 'javascript:')) {
                return $t;
            }
            if (str_starts_with($h, '/')) {
                $h = self::BASE_URL . $h;
            }
            return '[' . $t . '](' . $h . ')';
        }, $html) ?? $html;
        $html = preg_replace('#<(strong|b)\b[^>]*>(.*?)</\1>#is', '**$2**', $html) ?? $html;
        $html = preg_replace('#<li\b[^>]*>#i', "\n- ", $html) ?? $html;
        $html = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $html = preg_replace('#</(p|div|section|ul|ol|li|tr|table|header|footer|article|dl|dd|dt)>#i', "\n", $html) ?? $html;
        $html = preg_replace('#<(p|section|table|header|article)\b[^>]*>#i', "\n\n", $html) ?? $html;

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn($l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l) ?? ''), explode("\n", $text));
        $out = [];
        $blank = true;
        foreach ($lines as $l) {
            if ($l === '' || $l === '-') {
                if (!$blank) { $out[] = ''; }
                $blank = true;
                continue;
            }
            $out[] = $l;
            $blank = false;
        }
        $body = trim(implode("\n", $out));
        if ($title !== '' && !str_starts_with($body, '# ')) {
            $body = '# ' . $title . "\n\n" . $body;
        }
        if ($url !== '') {
            $body .= "\n\n---\nQuelle: " . $url . "\n";
        }
        return $body . "\n";
    }
}
