<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\View;
use Saas\Core\Session;
use Saas\Repositories\PlanRepository;
use Saas\Services\FeatureLabelService;

class PlansController extends Controller
{
    public function __construct(
        View                   $view,
        Session                $session,
        private PlanRepository $planRepo,
        private \Saas\Core\Database $db
    ) {
        parent::__construct($view, $session);
    }

    public function index(array $params = []): void
    {
        $this->requireAuth();

        $plans            = $this->planRepo->all();
        $subscriberCounts = [];
        foreach ($plans as $p) {
            $subscriberCounts[(int)$p['id']] = $this->planRepo->countActiveSubscribers((int)$p['id']);
        }

        $this->render('admin/plans/index.twig', [
            'plans'             => $plans,
            'releases'          => $this->releaseStatus($plans),
            'subscriber_counts' => $subscriberCounts,
            'page_title'        => 'Abo-Pläne verwalten',
        ]);
    }

    public function edit(array $params = []): void
    {
        $this->requireAuth();

        $plan = $this->planRepo->find((int)($params['id'] ?? 0));
        if (!$plan) {
            $this->notFound();
        }

        $features = json_decode($plan['features'] ?? '[]', true);
        $this->render('admin/plans/edit.twig', [
            'plan'             => $plan,
            'features'         => is_array($features) ? $features : [],
            'all_features'     => FeatureLabelService::all(),
            'subscriber_count' => $this->planRepo->countActiveSubscribers((int)$plan['id']),
            'page_title'       => 'Plan bearbeiten: ' . $plan['name'],
        ]);
    }

    public function update(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $id   = (int)($params['id'] ?? 0);
        $plan = $this->planRepo->find($id);
        if (!$plan) {
            $this->notFound();
        }

        $featuresRaw = $this->post('features', []);
        if (!is_array($featuresRaw)) {
            $featuresRaw = array_filter(array_map('trim', explode(',', $featuresRaw)));
        }

        $stripeId       = trim($this->post('stripe_price_id', ''));
        $stripeIdYearly = trim($this->post('stripe_price_id_yearly', ''));

        $maxSub = (int)$this->post('max_subscribers', $plan['max_subscribers'] ?? 99999999);
        if ($maxSub < 1)        { $maxSub = 1; }
        if ($maxSub > 99999999) { $maxSub = 99999999; }

        $updateData = [
            'name'                   => trim($this->post('name', $plan['name'])),
            'description'            => trim($this->post('description', '')),
            'price_month'            => (float)str_replace(',', '.', $this->post('price_month', $plan['price_month'])),
            'price_year'             => (float)str_replace(',', '.', $this->post('price_year', $plan['price_year'])),
            'max_users'              => (int)$this->post('max_users', $plan['max_users']),
            'max_subscribers'        => $maxSub,
            'features'               => json_encode(array_values($featuresRaw)),
            'is_active'              => (int)(bool)$this->post('is_active', 1),
            'is_public'              => (int)(bool)$this->post('is_public', 1),
            'trial_days'             => max(0, (int)$this->post('trial_days', $plan['trial_days'] ?? 14)),
            'stripe_price_id'        => $stripeId !== '' ? $stripeId : null,
            'stripe_price_id_yearly' => $stripeIdYearly !== '' ? $stripeIdYearly : null,
        ];

        if (!in_array('max_subscribers', $this->planRepo->getExistingColumnsPublic(), true)) {
            unset($updateData['max_subscribers']);
        }

        /* Praxisart + verbindliches Benutzerlimit (Masterplan Phase 3).
         * Die Praxisart eines Tarifs mit aktiven Kunden bleibt unverändert (sonst passten Tarif und Praxis nicht mehr). */
        $cols = $this->planRepo->getExistingColumnsPublic();
        if (in_array('practice_type', $cols, true)) {
            $pt = $this->postedPracticeType();
            if ($pt !== ($plan['practice_type'] ?? null) && $this->planRepo->countActiveSubscribers($id) > 0) {
                $this->session->flash('warning', 'Die Praxisart dieses Tarifs wurde nicht geändert, weil er aktive Kunden hat.');
            } else {
                $updateData['practice_type'] = $pt;
            }
        }
        if (in_array('enforce_user_limit', $cols, true)) {
            $updateData['enforce_user_limit'] = (int)(bool)$this->post('enforce_user_limit', 0);
        }

        /* Nur Spalten schreiben, die es in dieser Datenbank gibt (ältere Installationen) */
        $updateData = array_intersect_key($updateData, array_flip($this->planRepo->getExistingColumnsPublic()));
        $this->planRepo->update($id, $updateData);

        $this->session->flash('success', 'Plan aktualisiert.');
        $this->redirect('/admin/plans');
    }

    public function createForm(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');

        $this->render('admin/plans/create.twig', [
            'all_features' => FeatureLabelService::all(),
            'page_title'   => 'Neuen Plan erstellen',
        ]);
    }

    public function store(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $slug = strtolower(preg_replace('/[^a-z0-9-]/', '-', trim($this->post('slug', ''))));
        if ($slug === '') {
            $this->session->flash('error', 'Slug ist erforderlich.');
            $this->redirect('/admin/plans/create');
        }

        if ($this->planRepo->findBySlug($slug)) {
            $this->session->flash('error', "Ein Plan mit dem Slug '{$slug}' existiert bereits.");
            $this->redirect('/admin/plans/create');
        }

        $featuresRaw = $this->post('features', []);
        if (!is_array($featuresRaw)) {
            $featuresRaw = array_filter(array_map('trim', explode(',', $featuresRaw)));
        }

        $stripeId       = trim($this->post('stripe_price_id', ''));
        $stripeIdYearly = trim($this->post('stripe_price_id_yearly', ''));

        $maxSub = (int)$this->post('max_subscribers', 99999999);
        if ($maxSub < 1)        { $maxSub = 1; }
        if ($maxSub > 99999999) { $maxSub = 99999999; }

        $newId = $this->planRepo->create([
            'practice_type'          => $this->postedPracticeType(),
            'enforce_user_limit'     => (int)(bool)$this->post('enforce_user_limit', 0),
            'slug'                   => $slug,
            'name'                   => trim($this->post('name', 'Neuer Plan')),
            'description'            => trim($this->post('description', '')),
            'price_month'            => (float)str_replace(',', '.', $this->post('price_month', '0')),
            'price_year'             => (float)str_replace(',', '.', $this->post('price_year', '0')),
            'max_users'              => (int)$this->post('max_users', 1),
            'max_subscribers'        => $maxSub,
            'features'               => json_encode(array_values($featuresRaw)),
            'is_active'              => (int)(bool)$this->post('is_active', 1),
            'is_public'              => (int)(bool)$this->post('is_public', 1),
            'trial_days'             => max(0, (int)$this->post('trial_days', 14)),
            'stripe_price_id'        => $stripeId !== '' ? $stripeId : null,
            'stripe_price_id_yearly' => $stripeIdYearly !== '' ? $stripeIdYearly : null,
        ]);

        $this->session->flash('success', 'Neuer Plan erstellt.');
        $this->redirect('/admin/plans/' . $newId . '/edit');
    }

    /**
     * Freischalt-Status + Prüfpunkte je neuer Praxisart. Freischalten nur, wenn alle Punkte erfüllt sind
     * (aktiver Tarif mit Preis bzw. kostenloser Partner-Tarif). Sperren geht immer.
     */
    private function releaseStatus(array $plans): array
    {
        $svc = new \Saas\Services\PracticeTypeService($this->db);
        $out = [];
        foreach (array_keys(\Saas\Services\PracticeTypeService::RELEASE_KEYS) as $type) {
            $typed  = array_values(array_filter($plans, fn($p) => ($p['practice_type'] ?? '') === $type));
            $active = array_values(array_filter($typed, fn($p) => (int)$p['is_active'] === 1));
            $checks = [['ok' => $typed !== [], 'text' => count($typed) . ' Tarif(e) für diese Praxisart angelegt']];
            $checks[] = ['ok' => $active !== [], 'text' => count($active) . ' davon aktiv'];
            if ($type === 'tierarzt') {
                $noPrice = array_filter($active, fn($p) => (float)$p['price_month'] <= 0);
                $checks[] = ['ok' => $active !== [] && !$noPrice, 'text' => $noPrice ? 'Preis fehlt bei: ' . implode(', ', array_column($noPrice, 'name')) : 'Preise festgelegt'];
            }
            $checks[] = ['ok' => false, 'text' => 'Fachliche/rechtliche Abnahme der Module (Masterplan) – bitte selbst bestätigen', 'info' => true];
            $ready = true;
            foreach ($checks as $c) { if (empty($c['info']) && !$c['ok']) { $ready = false; } }
            $out[] = [
                'type'   => $type,
                'label'  => \Saas\Services\PracticeTypeService::label($type),
                'on'     => $svc->isReleased($type),
                'ready'  => $ready,
                'checks' => $checks,
            ];
        }
        return $out;
    }

    /** POST /admin/plans/freischaltung — nur Superadmin */
    public function release(array $params = []): void
    {
        $this->requireRole('superadmin');
        $this->verifyCsrf();
        $type = (string)$this->post('type', '');
        $on   = (string)$this->post('on', '0') === '1';
        if (!isset(\Saas\Services\PracticeTypeService::RELEASE_KEYS[$type])) {
            $this->session->flash('error', 'Unbekannte Praxisart.');
            $this->redirect('/admin/plans');
            return;
        }
        if ($on) {
            foreach ($this->releaseStatus($this->planRepo->all()) as $r) {
                if ($r['type'] === $type && !$r['ready']) {
                    $this->session->flash('error', 'Freischaltung nicht möglich: Bitte zuerst einen aktiven Tarif mit Preis anlegen.');
                    $this->redirect('/admin/plans#freischaltung');
                    return;
                }
            }
        }
        (new \Saas\Services\PracticeTypeService($this->db))->setReleased($type, $on);
        (new \Saas\Repositories\ActivityLogRepository($this->db))->log(
            'plans.practice_release', (string)($this->session->get('saas_user') ?? 'admin'), 'practice_type', null,
            $type . ' → ' . ($on ? 'freigeschaltet' : 'gesperrt')
        );
        $this->session->flash('success', \Saas\Services\PracticeTypeService::label($type) . ($on ? ' freigeschaltet.' : ' gesperrt. Bestehende Kunden bleiben unverändert.'));
        $this->redirect('/admin/plans#freischaltung');
    }

    /** '' / unbekannt → NULL (= regulärer Tarif für Therapie + Hundeschule) */
    private function postedPracticeType(): ?string
    {
        $pt = strtolower(trim((string)$this->post('practice_type', '')));
        return in_array($pt, ['tierarzt', 'connect_partner'], true) ? $pt : null;
    }

    public function toggleActive(array $params = []): void
    {
        $this->requireRole('superadmin', 'admin');
        $this->verifyCsrf();

        $id   = (int)($params['id'] ?? 0);
        $plan = $this->planRepo->find($id);
        if (!$plan) {
            $this->notFound();
        }

        $this->planRepo->toggleActive($id);
        $state = $plan['is_active'] ? 'deaktiviert' : 'aktiviert';
        $this->session->flash('success', "Plan '{$plan['name']}' {$state}.");
        $this->redirect('/admin/plans');
    }
}
