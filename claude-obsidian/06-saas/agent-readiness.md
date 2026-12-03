# Agent-Readiness therapano.de (Hostinger-Checkliste, 16 Punkte)

Stand: 2026-12-03 · Anlass: Hostinger-Hinweis „Make therapano.de more agent-ready“.
Gilt nur für die Marketing-Domain **therapano.de** (saas-platform). app./portal. unverändert.

## Dateien
- `saas-platform/app/Services/AgentReadyService.php` – Firmendaten (aus `saas_settings`, gleiche Quelle wie Impressum), JSON-LD, robots.txt, sitemap.xml, llms.txt, Server-Card, MCP-Tools, HTML→Markdown.
- `saas-platform/app/Controllers/AgentReadyController.php` – Endpunkte + Seiten „Über uns“/„Kontakt“ + MCP-Endpunkt.
- `saas-platform/app/Core/Application.php` – Twig-Funktionen `seo_canonical()`, `seo_markdown_url()`, `seo_jsonld(title)`; Content-Negotiation + Link-Header in `run()`.
- `saas-platform/app/Core/Router.php` – neue Methode `options()`.
- `saas-platform/templates/layouts/landing.twig` + `public.twig` – canonical, alternate (Markdown), describedby (llms.txt), JSON-LD, Footer-Links „Über uns“/„Kontakt“, WebMCP-Script.
- `saas-platform/templates/landing/about.twig`, `contact.twig`, `saas-platform/public/logo.svg`.

## Umsetzung je Punkt
| # | Punkt | Umsetzung |
|---|---|---|
| 1,2,4 | robots.txt, Content-Signal, Sitemap-Zeile | `GET /robots.txt` (dynamisch): `Content-Signal: search=yes, ai-input=yes, ai-train=no`, Disallow für admin/account/api/login, `Sitemap:` |
| 3 | sitemap.xml | `GET /sitemap.xml`: `AgentReadyService::PUBLIC_PAGES` + `/register/{slug}` aktiver Tarife |
| 5 | canonical | in beiden Layouts, immer `https://therapano.de` + Pfad (ohne Query) |
| 6–9 | JSON-LD, Organization/LocalBusiness, sameAs, mehrere Typen | `@graph`: Organization+LocalBusiness, WebSite, WebPage, SoftwareApplication (Offers aus `plans`), BreadcrumbList (Unterseiten). sameAs = app./portal. + Setting `company_social_links` (URLs, je Zeile) |
| 10 | Über/Kontakt/Rechtliches verlinkt | Footer: Über uns, Kontakt, Impressum, Datenschutz, AGB, AV-Vertrag |
| 11 | mailto/tel | Kontaktseite + JSON-LD `email`/`telephone`/`contactPoint` |
| 12 | /llms.txt | `GET /llms.txt` (Seiten als .md-Links, Tarife, Kontakt, MCP) |
| 13 | Markdown per Accept | `Accept: text/markdown` (q ≥ html) **oder** URL-Endung `.md` (`/index.md` = Startseite) → HTML aus `<main>` wird nach Markdown konvertiert, `Content-Type: text/markdown`, `X-Markdown-Tokens` |
| 14 | RFC-8288 Link-Header | auf allen öffentlichen Seiten: `Link: </llms.txt>; rel="describedby"; type="text/plain", <…md>; rel="alternate"; type="text/markdown"` + `Vary: Accept` |
| 15 | WebMCP | `navigator.modelContext.registerTool()` mit `get_pricing`, `get_contact`, `get_product_info`, `open_page` (nur wenn Browser es unterstützt) |
| 16 | MCP-Server-Card | `GET /.well-known/mcp/server-card.json` (+ Alias `/.well-known/mcp.json`) → zeigt auf echten Endpunkt `POST /mcp` |

## MCP-Endpunkt `/mcp`
Zustandslos, Streamable HTTP mit JSON-Antworten, **nur lesend, nur öffentliche Produktdaten** (keine Praxis-/Patientendaten, keine Auth). Methoden: `initialize`, `ping`, `tools/list`, `tools/call`; Notifications → 202. Tools: `get_product_info`, `get_pricing`, `get_contact`.

## Regeln
- Öffentliche Pfade für Markdown/Link-Header: nur `PUBLIC_PAGES` + `/register/{slug}` + `/legal/{slug}` (nie admin/account/api).
- Neue öffentliche Seite → in `AgentReadyService::PUBLIC_PAGES` eintragen (Sitemap, llms.txt, Markdown).
- Lokal testen: `composer install` in saas-platform, `.env` mit Test-DB, `php -S` mit Router, der `SCRIPT_NAME=/saas-platform/public/index.php` setzt (sonst kürzt der Router Pfade mit Punkt-Ordnern).

## TODO
- [ ] Echte Social-Profile in Setting `company_social_links` eintragen (sameAs).
