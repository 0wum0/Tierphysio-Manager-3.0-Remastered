<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\Session;
use Saas\Core\View;
use Saas\Services\AgentReadyService;

/**
 * Öffentliche, maschinenlesbare Endpunkte für therapano.de
 * (robots.txt, sitemap.xml, llms.txt, MCP-Server-Card, MCP-Endpunkt)
 * sowie die Seiten „Über uns“ und „Kontakt“.
 */
class AgentReadyController extends Controller
{
    public function __construct(
        View                       $view,
        Session                    $session,
        private AgentReadyService  $agent
    ) {
        parent::__construct($view, $session);
    }

    private function text(string $body, string $type): void
    {
        header('Content-Type: ' . $type . '; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        header('X-Robots-Tag: noindex', false);
        echo $body;
        exit;
    }

    public function robots(array $params = []): void
    {
        $this->text($this->agent->robotsTxt(), 'text/plain');
    }

    public function sitemap(array $params = []): void
    {
        $this->text($this->agent->sitemapXml(), 'application/xml');
    }

    public function llms(array $params = []): void
    {
        $this->text($this->agent->llmsTxt(), 'text/plain');
    }

    public function serverCard(array $params = []): void
    {
        header('Access-Control-Allow-Origin: *');
        $this->text(
            (string)json_encode($this->agent->serverCard(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
            'application/json'
        );
    }

    public function about(array $params = []): void
    {
        $this->render('landing/about.twig', [
            'page_title' => 'Über TheraPano',
            'company'    => $this->agent->company(),
        ]);
    }

    public function contact(array $params = []): void
    {
        $c = $this->agent->company();
        $this->render('landing/contact.twig', [
            'page_title' => 'Kontakt',
            'company'    => $c,
            'tel_href'   => $this->agent->telHref($c['phone']),
        ]);
    }

    /** GET /mcp – Hinweis statt SSE-Stream (Server ist zustandslos). */
    public function mcpInfo(array $params = []): void
    {
        header('Allow: POST, OPTIONS');
        $this->json(['error' => 'Bitte JSON-RPC per POST senden.', 'server_card' => AgentReadyService::BASE_URL . '/.well-known/mcp/server-card.json'], 405);
    }

    public function mcpOptions(array $params = []): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept, Mcp-Protocol-Version, Mcp-Session-Id');
        http_response_code(204);
        exit;
    }

    /**
     * Minimaler, zustandsloser MCP-Server (Streamable HTTP, JSON-Antworten).
     * Nur lesend, nur öffentliche Produktdaten.
     */
    public function mcp(array $params = []): void
    {
        header('Access-Control-Allow-Origin: *');
        $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
        $req = json_decode($raw, true);
        if (!is_array($req)) {
            $this->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }
        // Batches werden der Einfachheit halber nicht unterstützt
        if (array_is_list($req)) {
            $this->json(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Batch nicht unterstützt']], 400);
        }

        $method = (string)($req['method'] ?? '');
        $hasId  = array_key_exists('id', $req);
        $id     = $req['id'] ?? null;

        // Notifications (ohne id) → 202 ohne Body
        if (!$hasId) {
            http_response_code(202);
            exit;
        }

        $result = null;
        $error  = null;
        switch ($method) {
            case 'initialize':
                $client = (string)($req['params']['protocolVersion'] ?? '');
                $supported = ['2025-06-18', '2025-03-26', '2024-11-05'];
                $result = [
                    'protocolVersion' => in_array($client, $supported, true) ? $client : $supported[0],
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => ['name' => 'de.therapano/public-info', 'title' => 'TheraPano – öffentliche Produktinfos', 'version' => '1.0.0'],
                    'instructions'    => 'Nur lesende Infos zu TheraPano (Produkt, Tarife, Kontakt). Keine Praxis- oder Patientendaten.',
                ];
                break;
            case 'ping':
                $result = new \stdClass();
                break;
            case 'tools/list':
                $result = ['tools' => $this->agent->mcpTools()];
                break;
            case 'tools/call':
                $name = (string)($req['params']['name'] ?? '');
                $text = $this->agent->callTool($name);
                if ($text === null) {
                    $error = ['code' => -32602, 'message' => 'Unbekanntes Tool: ' . $name];
                } else {
                    $result = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
                }
                break;
            default:
                $error = ['code' => -32601, 'message' => 'Methode nicht gefunden'];
        }

        $resp = ['jsonrpc' => '2.0', 'id' => $id];
        if ($error) {
            $resp['error'] = $error;
        } else {
            $resp['result'] = $result;
        }
        $this->json($resp);
    }
}
