<?php

declare(strict_types=1);

namespace Plugins\PatientIntake;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\SettingsRepository;

/**
 * Verwaltung der Anamnesebögen (nur Praxis-Admin): Bogen für die Online-Anmeldung auswählen,
 * eigene Bögen erstellen/bearbeiten/duplizieren/löschen.
 */
class IntakeFormController extends Controller
{
    private IntakeFormRepository $forms;

    public function __construct(
        View $view, Session $session, Config $config, Translator $translator,
        Database $db, private readonly SettingsRepository $settings
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->forms = new IntakeFormRepository($db);
    }

    private function defaultKey(): string
    {
        return IntakeFormTemplates::defaultKey((string)$this->settings->get('practice_type', 'therapeut'));
    }

    private function activeKey(): string
    {
        $key = (string)$this->settings->get('intake_active_form', $this->defaultKey());
        $valid = isset(IntakeFormTemplates::builtins()[$key])
            || (preg_match('/^c(\d+)$/', $key, $m) && $this->forms->find((int)$m[1]) !== null);
        return $valid ? $key : $this->defaultKey();
    }

    public function index(array $params = []): void
    {
        $customs = [];
        foreach ($this->forms->all() as $r) {
            $s = json_decode((string)$r['schema_json'], true);
            $n = 0; foreach (($s['sections'] ?? []) as $sec) { $n += count($sec['fields'] ?? []); }
            $customs[] = ['key' => 'c' . (int)$r['id'], 'id' => (int)$r['id'], 'title' => $r['title'], 'description' => $r['description'], 'questions' => $n];
        }
        $builtins = [];
        foreach (IntakeFormTemplates::builtins() as $key => $b) {
            $n = 0; foreach (($b['schema']['sections'] ?? []) as $sec) { $n += count($sec['fields']); }
            $builtins[] = ['key' => $key, 'title' => $b['title'], 'description' => $b['description'], 'questions' => $b['schema'] ? $n : null];
        }
        $intake = new IntakeController(
            $this->view, $this->session, $this->config, $this->translator,
            \App\Core\Application::getInstance()->getContainer()->get(Database::class), $this->settings
        );
        $slug   = $intake->currentTenantSlug();
        $appUrl = rtrim((string)($_ENV['APP_URL'] ?? ''), '/');

        $activeKey = $this->activeKey();
        $active = null;
        foreach (array_merge($customs, $builtins) as $f) { if ($f['key'] === $activeKey) { $active = $f + ['custom' => isset($f['id'])]; } }

        $this->render('@patient-intake/forms_index.twig', [
            'page_title' => 'Anmeldebogen',
            'active'     => $active,
            'privacy_own'=> $intake->privacyVars()['privacy_own'],
            'contract_hours'   => max(1, (int)$this->settings->get('contract_cancellation_hours', '24')),
            'contract_percent' => max(0, min(100, (int)$this->settings->get('contract_no_show_percent', '50'))),
            'builtins'   => $builtins,
            'customs'    => $customs,
            'active_key' => $activeKey,
            'tenant_slug'=> $slug,
            'app_url'    => $appUrl,
            'csrf_token' => $this->session->generateCsrfToken(),
            'success'    => $this->session->getFlash('success'),
            'error'      => $this->session->getFlash('error'),
        ]);
    }

    /** GET /anamnesebogen/neu (optional ?kopie=physio|cN) und GET /anamnesebogen/{id} */
    public function edit(array $params = []): void
    {
        $id = isset($params['id']) && ctype_digit((string)$params['id']) ? (int)$params['id'] : 0;
        $title = ''; $desc = ''; $schema = null;

        if ($id > 0) {
            $row = $this->forms->find($id);
            if (!$row) { $this->session->flash('error', 'Bogen nicht gefunden.'); $this->redirect('/anamnesebogen'); return; }
            $title = (string)$row['title']; $desc = (string)$row['description'];
            $schema = json_decode((string)$row['schema_json'], true);
        } else {
            $copy = (string)($_GET['kopie'] ?? '');
            $b = IntakeFormTemplates::builtins();
            if (isset($b[$copy]) && $b[$copy]['schema']) { $schema = $b[$copy]['schema']; $title = 'Kopie von ' . $b[$copy]['title']; }
            elseif (preg_match('/^c(\d+)$/', $copy, $m) && ($r = $this->forms->find((int)$m[1]))) { $schema = json_decode((string)$r['schema_json'], true); $title = 'Kopie von ' . $r['title']; }
        }
        if (!is_array($schema) || empty($schema['sections'])) {
            $schema = ['sections' => [['title' => 'Angaben zum Tier', 'intro' => '', 'fields' => [
                ['key' => 'anliegen', 'type' => 'textarea', 'label' => 'Warum kommen Sie zu uns?', 'required' => true, 'maps_to' => 'reason'],
            ]]]];
        }
        /* „Bearbeiten“ des aktiven Bogens: die Kopie wird beim Speichern automatisch zum Anmeldebogen */
        $makeActive = $id > 0 ? ($this->activeKey() === 'c' . $id) : !empty($_GET['aktiv']);
        if (!empty($_GET['aktiv']) && $id === 0 && str_starts_with($title, 'Kopie von ')) { $title = substr($title, strlen('Kopie von ')); }
        $this->render('@patient-intake/forms_edit.twig', [
            'page_title'  => $id > 0 ? 'Anamnesebogen bearbeiten' : 'Neuer Anamnesebogen',
            'make_active' => $makeActive,
            'form_id'     => $id,
            'form_title'  => $title,
            'form_desc'   => $desc,
            'schema_json' => json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'csrf_token'  => $this->session->generateCsrfToken(),
        ]);
    }

    /** POST /anamnesebogen/speichern (AJAX) */
    public function save(array $params = []): void
    {
        $this->validateCsrf();
        $id    = (int)($this->post('id', 0));
        $title = trim(mb_substr(strip_tags((string)$this->post('title', '')), 0, 150));
        $desc  = trim(mb_substr(strip_tags((string)$this->post('description', '')), 0, 300));
        if ($title === '') { $this->json(['ok' => false, 'error' => 'Bitte einen Namen für den Bogen angeben.'], 422); return; }
        try {
            $schema = IntakeFormTemplates::sanitizeSchema(json_decode((string)$this->post('schema', ''), true));
        } catch (\InvalidArgumentException $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage()], 422); return;
        }
        $json = json_encode($schema, JSON_UNESCAPED_UNICODE);
        try {
            if ($id > 0 && $this->forms->find($id)) { $this->forms->update($id, $title, $desc, $json); }
            else { $id = $this->forms->create($title, $desc, $json); }
        } catch (\Throwable $e) {
            error_log('[IntakeForms] save: ' . $e->getMessage());
            $this->json(['ok' => false, 'error' => 'Speichern fehlgeschlagen. Bitte die Seite neu laden und erneut versuchen.'], 500); return;
        }
        if (!empty($this->post('make_active', ''))) {
            $this->settings->set('intake_active_form', 'c' . $id);
            $this->session->flash('success', 'Anmeldebogen „' . $title . '“ gespeichert. Neue Anmeldungen und Einladungen verwenden ihn ab sofort.');
            $this->json(['ok' => true, 'id' => $id, 'redirect' => '/anamnesebogen']);
            return;
        }
        $this->session->flash('success', 'Bogen „' . $title . '“ gespeichert.');
        $this->json(['ok' => true, 'id' => $id, 'redirect' => '/anamnesebogen']);
    }

    /** POST /anamnesebogen/aktivieren — welcher Bogen gilt für Online-Anmeldung und Einladungen */
    public function activate(array $params = []): void
    {
        $this->validateCsrf();
        $key = (string)$this->post('key', '');
        $ok = isset(IntakeFormTemplates::builtins()[$key]) || (preg_match('/^c(\d+)$/', $key, $m) && $this->forms->find((int)$m[1]));
        if (!$ok) { $this->session->flash('error', 'Bogen nicht gefunden.'); $this->redirect('/anamnesebogen'); return; }
        $this->settings->set('intake_active_form', $key);
        $this->session->flash('success', 'Dieser Bogen wird ab sofort für neue Anmeldungen und Einladungen verwendet.');
        $this->redirect('/anamnesebogen');
    }

    /** POST /anamnesebogen/einstellungen — Absagefrist und Ausfallhonorar im Behandlungsvertrag */
    public function saveSettings(array $params = []): void
    {
        $this->validateCsrf();
        $hours   = max(1, min(168, (int)$this->post('contract_cancellation_hours', 24)));
        $percent = max(0, min(100, (int)$this->post('contract_no_show_percent', 50)));
        $this->settings->set('contract_cancellation_hours', (string)$hours);
        $this->settings->set('contract_no_show_percent', (string)$percent);
        $this->session->flash('success', 'Behandlungsvertrag gespeichert: kostenfreie Absage bis ' . $hours . ' Stunden vorher'
            . ($percent > 0 ? ', Ausfallhonorar ' . $percent . ' %.' : ', kein Ausfallhonorar.'));
        $this->redirect('/anamnesebogen');
    }

    /** POST /anamnesebogen/{id}/loeschen */
    public function delete(array $params = []): void
    {
        $this->validateCsrf();
        $id = (int)($params['id'] ?? 0);
        if ($id > 0 && $this->forms->find($id)) {
            if ($this->activeKey() === 'c' . $id) { $this->settings->set('intake_active_form', $this->defaultKey()); }
            $this->forms->delete($id);
            $this->session->flash('success', 'Bogen gelöscht. Bereits eingegangene Anmeldungen behalten ihre Antworten.');
        }
        $this->redirect('/anamnesebogen');
    }
}
