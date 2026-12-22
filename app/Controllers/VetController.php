<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Repositories\SettingsRepository;
use App\Services\FeatureGateService;
use App\Services\InvoiceService;
use App\Services\VetService;

/**
 * Tierarzt-Bereich (Masterplan Phase 5). Grundgate über FeatureRouteMap '/tierarzt' → tierarzt_records;
 * jedes Teilmodul prüft zusätzlich sein eigenes Flag (serverseitig, nicht nur im Menü).
 */
class VetController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly VetService $vet,
        private readonly FeatureGateService $gate,
        private readonly InvoiceService $invoices,
        private readonly SettingsRepository $settings,
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    private function uid(): int
    {
        return (int)($this->session->getUser()['id'] ?? 0);
    }

    private function mods(): array
    {
        $m = [];
        foreach (['records', 'vaccinations', 'surgery', 'lab', 'medications', 'got_billing'] as $k) {
            $m[$k] = $this->gate->isEnabled('tierarzt_' . $k);
        }
        return $m;
    }

    private function need(string $module): void
    {
        $this->gate->requireFeature('tierarzt_' . $module);
    }

    private function patientOr404(int $id): array
    {
        $p = $this->vet->patient($id);
        if (!$p) {
            $this->flash('error', 'Tier nicht gefunden.');
            $this->redirect('/tierarzt');
        }
        return $p;
    }

    private function str(string $k, int $max = 5000): string
    {
        return mb_substr(trim((string)$this->post($k, '')), 0, $max);
    }

    private function date(string $k): ?string
    {
        $v = trim((string)$this->post($k, ''));
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
    }

    private function back(int $patientId, string $tab): void
    {
        $this->redirect('/tierarzt/patient/' . $patientId . '#' . $tab);
    }

    /** GET /tierarzt */
    public function index(array $params = []): void
    {
        $mods = $this->mods();
        $q = trim((string)$this->get('q', ''));
        $this->render('vet/index.twig', [
            'page_title' => 'Tierarzt',
            'mods'       => $mods,
            'q'          => $q,
            'patients'   => $this->vet->searchPatients($q, $q === '' ? 20 : 100),
            'recent'     => $this->vet->recentRecords(12),
            'due'        => $mods['vaccinations'] ? $this->vet->dueVaccinations(30) : [],
            'expiring'   => $mods['medications'] ? $this->vet->expiringBatches(60) : [],
            'got'        => $mods['got_billing'] ? $this->vet->gotVersion() : null,
        ]);
    }

    /** GET /tierarzt/patient/{id} */
    public function patient(array $params = []): void
    {
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $mods = $this->mods();
        $records = $this->vet->records((int)$p['id']);
        if ($mods['got_billing']) {
            foreach ($records as &$r) {
                $r['got'] = $this->vet->gotPositions((int)$r['id']);
                $r['got_sum'] = array_sum(array_map(fn($x) => (float)$x['amount'], $r['got']));
            }
            unset($r);
        }
        $this->render('vet/patient.twig', [
            'page_title'   => 'Akte ' . $p['name'],
            'p'            => $p,
            'mods'         => $mods,
            'records'      => $records,
            'vaccinations' => $mods['vaccinations'] ? $this->vet->vaccinations((int)$p['id']) : [],
            'surgeries'    => $mods['surgery'] ? $this->vet->surgeries((int)$p['id']) : [],
            'labs'         => $mods['lab'] ? $this->vet->labResults((int)$p['id']) : [],
            'usages'       => $mods['medications'] ? $this->vet->usages((int)$p['id']) : [],
            'batches'      => $mods['medications'] ? $this->vet->batchesForUse() : [],
            'got'          => $mods['got_billing'] ? $this->vet->gotVersion() : null,
            'got_modes'    => VetService::MODES,
            'now'          => date('Y-m-d\TH:i'),
            'today'        => date('Y-m-d'),
        ]);
    }

    /** POST /tierarzt/patient/{id}/konsultation */
    public function storeRecord(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('records');
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $visit = trim((string)$this->post('visit_at', ''));
        $ts = strtotime(str_replace('T', ' ', $visit));
        $d = [
            'visit_at'    => $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s'),
            'reason'      => $this->str('reason', 500),
            'anamnesis'   => $this->str('anamnesis'), 'findings' => $this->str('findings'),
            'diagnosis'   => $this->str('diagnosis'), 'therapy' => $this->str('therapy'), 'notes' => $this->str('notes'),
            'emergency'   => $this->post('emergency', '') === '1',
            'corrects_id' => (int)$this->post('corrects_id', 0),
        ];
        if ($d['reason'] === '' && $d['diagnosis'] === '') {
            $this->flash('error', 'Bitte mindestens Grund der Konsultation oder Diagnose angeben.');
            $this->back((int)$p['id'], 'akte');
        }
        if ($d['corrects_id']) {
            $orig = $this->vet->record($d['corrects_id']);
            if (!$orig || (int)$orig['patient_id'] !== (int)$p['id']) { $d['corrects_id'] = 0; }
        }
        $this->vet->addRecord((int)$p['id'], $d, $this->uid());
        $this->flash('success', $d['corrects_id'] ? 'Berichtigung gespeichert (der ursprüngliche Eintrag bleibt erhalten).' : 'Konsultation gespeichert.');
        $this->back((int)$p['id'], 'akte');
    }

    /** POST /tierarzt/patient/{id}/impfung */
    public function storeVaccination(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('vaccinations');
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $d = [
            'vaccinated_on' => $this->date('vaccinated_on') ?? date('Y-m-d'),
            'vaccine' => $this->str('vaccine', 190), 'manufacturer' => $this->str('manufacturer', 190),
            'batch_no' => $this->str('batch_no', 80), 'diseases' => $this->str('diseases', 255),
            'next_due' => $this->date('next_due'), 'notes' => $this->str('notes'),
        ];
        if ($d['vaccine'] === '') {
            $this->flash('error', 'Bitte den Impfstoff angeben.');
            $this->back((int)$p['id'], 'impfungen');
        }
        if ($d['next_due'] && $d['next_due'] <= $d['vaccinated_on']) {
            $this->flash('error', 'Die nächste Fälligkeit muss nach dem Impfdatum liegen.');
            $this->back((int)$p['id'], 'impfungen');
        }
        $this->vet->addVaccination((int)$p['id'], $d, $this->uid());
        $this->flash('success', 'Impfung eingetragen.');
        $this->back((int)$p['id'], 'impfungen');
    }

    /** POST /tierarzt/patient/{id}/op */
    public function storeSurgery(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('surgery');
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $time = fn(string $k) => preg_match('/^\d{2}:\d{2}$/', (string)$this->post($k, '')) ? $this->post($k) . ':00' : null;
        $d = [
            'surgery_on' => $this->date('surgery_on') ?? date('Y-m-d'), 'procedure_name' => $this->str('procedure_name', 255),
            'surgeon' => $this->str('surgeon', 190), 'anesthetist' => $this->str('anesthetist', 190),
            'asa_class' => in_array($this->post('asa_class', ''), ['I', 'II', 'III', 'IV', 'V', 'E'], true) ? $this->post('asa_class') : null,
            'premedication' => $this->str('premedication'), 'induction' => $this->str('induction'), 'maintenance' => $this->str('maintenance'),
            'start_time' => $time('start_time'), 'end_time' => $time('end_time'),
            'monitoring' => $this->str('monitoring'), 'complications' => $this->str('complications'), 'notes' => $this->str('notes'),
        ];
        if ($d['procedure_name'] === '') {
            $this->flash('error', 'Bitte den Eingriff angeben.');
            $this->back((int)$p['id'], 'op');
        }
        $this->vet->addSurgery((int)$p['id'], $d, $this->uid());
        $this->flash('success', 'OP-/Narkoseprotokoll gespeichert.');
        $this->back((int)$p['id'], 'op');
    }

    /** POST /tierarzt/patient/{id}/labor */
    public function storeLab(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('lab');
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $kind = in_array($this->post('kind', ''), ['labor', 'roentgen', 'ultraschall', 'sonstiges'], true) ? $this->post('kind') : 'labor';
        $values = [];
        $names = (array)($_POST['v_name'] ?? []);
        foreach ($names as $i => $n) {
            $n = mb_substr(trim((string)$n), 0, 80);
            if ($n === '') { continue; }
            $values[] = [
                'name'  => $n,
                'value' => mb_substr(trim((string)($_POST['v_value'][$i] ?? '')), 0, 40),
                'unit'  => mb_substr(trim((string)($_POST['v_unit'][$i] ?? '')), 0, 20),
                'ref'   => mb_substr(trim((string)($_POST['v_ref'][$i] ?? '')), 0, 40),
            ];
            if (count($values) >= 60) { break; }
        }
        $d = ['result_on' => $this->date('result_on') ?? date('Y-m-d'), 'kind' => $kind, 'title' => $this->str('title', 255), 'findings' => $this->str('findings')];
        if ($d['title'] === '') {
            $this->flash('error', 'Bitte einen Titel angeben (z. B. „Blutbild“).');
            $this->back((int)$p['id'], 'labor');
        }
        $this->vet->addLabResult((int)$p['id'], $d, $values, $this->uid());
        $this->flash('success', 'Befund gespeichert.');
        $this->back((int)$p['id'], 'labor');
    }

    /** POST /tierarzt/patient/{id}/arzneimittel */
    public function storeUsage(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('medications');
        $p = $this->patientOr404((int)($params['id'] ?? 0));
        $ts = strtotime(str_replace('T', ' ', (string)$this->post('used_at', '')));
        try {
            $this->vet->addUsage((int)$p['id'], [
                'batch_id' => (int)$this->post('batch_id', 0),
                'used_at'  => $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s'),
                'kind'     => $this->post('kind', '') === 'abgabe' ? 'abgabe' : 'anwendung',
                'qty'      => (float)str_replace(',', '.', (string)$this->post('qty', '0')),
                'dosage'   => $this->str('dosage', 255), 'withdrawal' => $this->str('withdrawal', 255), 'notes' => $this->str('notes'),
            ], $this->uid());
            $this->flash('success', 'Arzneimittel dokumentiert, Bestand der Charge angepasst.');
        } catch (\RuntimeException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->back((int)$p['id'], 'arznei');
    }

    /** GET /tierarzt/medikamente */
    public function drugs(array $params = []): void
    {
        $this->need('medications');
        $this->render('vet/drugs.twig', ['page_title' => 'Arzneimittel & Chargen', 'drugs' => $this->vet->drugs(), 'today' => date('Y-m-d')]);
    }

    /** POST /tierarzt/medikamente */
    public function storeDrug(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('medications');
        $d = ['name' => $this->str('name', 190), 'active_ingredient' => $this->str('active_ingredient', 190), 'form' => $this->str('form', 80), 'unit' => $this->str('unit', 20)];
        if ($d['name'] === '') {
            $this->flash('error', 'Bitte den Namen angeben.');
        } else {
            $this->vet->addDrug($d);
            $this->flash('success', 'Arzneimittel angelegt.');
        }
        $this->redirect('/tierarzt/medikamente');
    }

    /** POST /tierarzt/medikamente/{id}/charge */
    public function storeBatch(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('medications');
        $qty = (float)str_replace(',', '.', (string)$this->post('qty', '0'));
        $batch = $this->str('batch_no', 80);
        if ($batch === '' || $qty <= 0) {
            $this->flash('error', 'Bitte Chargennummer und eine Menge größer 0 angeben.');
            $this->redirect('/tierarzt/medikamente');
        }
        try {
            $this->vet->addBatch((int)($params['id'] ?? 0), ['batch_no' => $batch, 'expires_on' => $this->date('expires_on'), 'qty' => $qty, 'received_on' => $this->date('received_on')]);
            $this->flash('success', 'Charge eingebucht.');
        } catch (\RuntimeException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect('/tierarzt/medikamente');
    }

    /* ───────────────────────── GOT ───────────────────────── */

    private function recordOr404(int $id): array
    {
        $r = $this->vet->record($id);
        if (!$r) {
            $this->flash('error', 'Konsultation nicht gefunden.');
            $this->redirect('/tierarzt');
        }
        return $r;
    }

    /** GET /tierarzt/got/suche?q= (JSON) */
    public function gotSearch(array $params = []): void
    {
        $this->need('got_billing');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['items' => $this->vet->gotSearch((string)$this->get('q', ''))], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** POST /tierarzt/konsultation/{id}/got */
    public function addGot(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('got_billing');
        $r = $this->recordOr404((int)($params['id'] ?? 0));
        try {
            $this->vet->addGotPosition(
                $r,
                (int)$this->post('got_number', 0),
                (float)str_replace(',', '.', (string)$this->post('factor', '1')),
                (float)str_replace(',', '.', (string)$this->post('quantity', '1')),
                (string)$this->post('mode', 'regular'),
                $this->str('reason', 500),
                $this->post('agreement', '') === '1',
                $this->uid()
            );
            $this->flash('success', 'GOT-Position hinzugefügt.');
        } catch (\RuntimeException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect('/tierarzt/patient/' . (int)$r['patient_id'] . '#k' . (int)$r['id']);
    }

    /** POST /tierarzt/konsultation/{id}/got/{pos}/loeschen */
    public function deleteGot(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('got_billing');
        $r = $this->recordOr404((int)($params['id'] ?? 0));
        $ok = $this->vet->deleteGotPosition($r, (int)($params['pos'] ?? 0));
        $this->flash($ok ? 'success' : 'error', $ok ? 'Position entfernt.' : 'Position kann nicht mehr entfernt werden (bereits abgerechnet).');
        $this->redirect('/tierarzt/patient/' . (int)$r['patient_id'] . '#k' . (int)$r['id']);
    }

    /** POST /tierarzt/konsultation/{id}/notdienstgebuehr */
    public function emergencyFee(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('got_billing');
        $r = $this->recordOr404((int)($params['id'] ?? 0));
        $waive = $this->post('waive', '') === '1';
        $reason = $this->str('reason', 500);
        if ($waive && $reason === '') {
            $this->flash('error', 'Das Absehen von der Notdienstgebühr ist nur im begründeten Einzelfall möglich (§ 4 Abs. 3 GOT) – bitte Begründung angeben.');
        } else {
            $this->vet->setEmergencyFee((int)$r['id'], $waive, $reason);
            $this->flash('success', $waive ? 'Notdienstgebühr wird nicht berechnet.' : 'Notdienstgebühr wird berechnet.');
        }
        $this->redirect('/tierarzt/patient/' . (int)$r['patient_id'] . '#k' . (int)$r['id']);
    }

    /** POST /tierarzt/konsultation/{id}/rechnung — Rechnungsentwurf im bestehenden Rechnungsmodul */
    public function invoice(array $params = []): void
    {
        $this->validateCsrf();
        $this->need('got_billing');
        $r = $this->recordOr404((int)($params['id'] ?? 0));
        $p = $this->patientOr404((int)$r['patient_id']);
        if (!empty($r['invoice_id'])) {
            $this->redirect('/rechnungen/' . (int)$r['invoice_id']);
        }
        if (empty($p['owner_id'])) {
            $this->flash('error', 'Dem Tier ist kein Halter zugeordnet.');
            $this->redirect('/tierarzt/patient/' . (int)$p['id'] . '#k' . (int)$r['id']);
        }
        try {
            $s = $this->settings->all();
            $tax = (($s['kleinunternehmer'] ?? '0') === '1') ? 0.0 : (float)($s['default_tax_rate'] ?? 19);
            $positions = $this->vet->invoicePositions($r, $p, $tax);
            $v = $this->vet->gotVersion();
            $id = (int)$this->invoices->create([
                'invoice_number' => $this->invoices->generateInvoiceNumber(),
                'patient_id'     => (int)$p['id'],
                'owner_id'       => (int)$p['owner_id'],
                'status'         => 'draft',
                'issue_date'     => date('Y-m-d'),
                'due_date'       => date('Y-m-d', strtotime('+14 days')),
                'service_date'   => substr((string)$r['visit_at'], 0, 10),
                'diagnosis'      => trim((string)$r['diagnosis']) !== '' ? $r['diagnosis'] : $r['reason'],
                'notes'          => 'Tierart: ' . $p['species'] . ' · Leistung vom ' . date('d.m.Y', strtotime((string)$r['visit_at'])) . "\nAbrechnung nach der Gebührenordnung für Tierärztinnen und Tierärzte (GOT)" . ($v ? ', ' . $v['fundstelle'] : '') . '.',
                'payment_terms'  => '',
                'payment_method' => 'rechnung',
            ], $positions);
            $this->vet->markInvoiced((int)$r['id'], $id);
            $this->flash('success', 'Rechnungsentwurf erstellt – bitte prüfen und dann abschließen.');
            $this->redirect('/rechnungen/' . $id);
        } catch (\RuntimeException $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect('/tierarzt/patient/' . (int)$p['id'] . '#k' . (int)$r['id']);
        }
    }
}
