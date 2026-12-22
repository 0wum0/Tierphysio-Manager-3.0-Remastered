<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\Database;
use Saas\Core\Session;
use Saas\Core\View;
use Saas\Repositories\ActivityLogRepository;
use Saas\Services\GotCatalogService;

/**
 * GOT-Katalog (Masterplan Phase 5): Import nur aus amtlicher Quelle, versioniert, mit Prüfbericht.
 * Ansehen: alle Admins. Importieren/Aktivieren/Entwurf löschen: nur Superadmin.
 */
class GotCatalogController extends Controller
{
    private GotCatalogService $got;

    public function __construct(View $view, Session $session, private readonly Database $db)
    {
        parent::__construct($view, $session);
        $this->got = new GotCatalogService($db);
    }

    /** GET /admin/got */
    public function index(array $params = []): void
    {
        $this->requireAuth();
        $versions = $this->got->versions();
        $selId = (int)($this->get('v', 0) ?: 0);
        if ($selId === 0) {
            foreach ($versions as $v) { if ($v['status'] === 'active') { $selId = (int)$v['id']; break; } }
            if ($selId === 0 && $versions) { $selId = (int)$versions[0]['id']; }
        }
        $sel = $selId ? $this->got->version($selId) : null;
        $q = trim((string)$this->get('q', ''));
        $this->render('admin/got/index.twig', [
            'page_title'  => 'GOT-Katalog',
            'active_nav'  => 'got',
            'versions'    => $versions,
            'sel'         => $sel ?: null,
            'report'      => $sel ? (json_decode((string)$sel['report'], true) ?: []) : [],
            'items'       => $sel ? $this->got->items((int)$sel['id'], $q, $q === '' ? 40 : 200) : [],
            'q'           => $q,
            'source_url'  => GotCatalogService::SOURCE_URL,
            'source_page' => GotCatalogService::SOURCE_PAGE,
            'is_super'    => $this->session->get('saas_role', '') === 'superadmin',
            'last_check'  => $this->session->get('got_last_check'),
        ]);
        $this->session->remove('got_last_check');
    }

    /** POST /admin/got/import — Quelle: amtlicher Download oder hochgeladene xml.zip von dort */
    public function import(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();
        try {
            if (($this->post('mode', '') === 'upload')) {
                $f = $_FILES['zip'] ?? null;
                if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                    throw new \RuntimeException('Bitte die Datei xml.zip von gesetze-im-internet.de auswählen.');
                }
                $bytes = (string)file_get_contents($f['tmp_name']);
                $source = GotCatalogService::SOURCE_URL . ' (manuell hochgeladen)';
            } else {
                $bytes = $this->got->download();
                $source = GotCatalogService::SOURCE_URL;
            }
            $parsed = $this->got->parseZip($bytes);
            $this->session->set('got_last_check', ['ok' => $parsed['ok'], 'checks' => $parsed['checks'], 'meta' => $parsed['meta']]);
            if (!$parsed['ok']) {
                $this->session->flash('error', 'Prüfung nicht bestanden – es wurde nichts gespeichert.');
                $this->redirect('/admin/got');
                return;
            }
            $by = (string)($this->session->get('saas_user') ?? 'admin');
            $id = $this->got->store($parsed, $source, $by);
            (new ActivityLogRepository($this->db))->log('got.import', $by, 'got_version', $id,
                $parsed['meta']['item_count'] . ' Positionen, SHA-256 ' . substr($parsed['meta']['sha256'], 0, 16) . '…');
            $this->session->flash('success', 'Import geprüft und als Entwurf gespeichert (' . $parsed['meta']['item_count'] . ' Positionen). Bitte Stichproben prüfen und dann aktivieren.');
            $this->redirect('/admin/got?v=' . $id);
        } catch (\Throwable $e) {
            $this->session->flash('error', $e->getMessage());
            $this->redirect('/admin/got');
        }
    }

    /** POST /admin/got/{id}/aktivieren */
    public function activate(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();
        $id = (int)($params['id'] ?? 0);
        $v = $this->got->version($id);
        if (!$v) { $this->session->flash('error', 'Version nicht gefunden.'); $this->redirect('/admin/got'); return; }
        $rep = json_decode((string)$v['report'], true) ?: [];
        if ($this->post('confirm_sample', '') !== '1' || (!empty($rep['warnings']) && $this->post('confirm_warnings', '') !== '1')) {
            $this->session->flash('error', 'Bitte bestätigen, dass Stichproben mit der amtlichen Fassung verglichen' . (!empty($rep['warnings']) ? ' und die Hinweise geprüft' : '') . ' wurden.');
            $this->redirect('/admin/got?v=' . $id);
            return;
        }
        $by = (string)($this->session->get('saas_user') ?? 'admin');
        $this->got->activate($id, $by);
        (new ActivityLogRepository($this->db))->log('got.activate', $by, 'got_version', $id, 'Version ' . $id . ' aktiv');
        $this->session->flash('success', 'GOT-Version aktiviert. Praxen rechnen ab sofort mit dieser Version; bereits erstellte Positionen bleiben unverändert.');
        $this->redirect('/admin/got?v=' . $id);
    }

    /** POST /admin/got/{id}/loeschen — nur Entwürfe */
    public function deleteDraft(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();
        $id = (int)($params['id'] ?? 0);
        $ok = $this->got->deleteDraft($id);
        if ($ok) {
            (new ActivityLogRepository($this->db))->log('got.delete_draft', (string)($this->session->get('saas_user') ?? 'admin'), 'got_version', $id, null);
        }
        $this->session->flash($ok ? 'success' : 'error', $ok ? 'Entwurf gelöscht.' : 'Nur Entwürfe können gelöscht werden.');
        $this->redirect('/admin/got');
    }
}
