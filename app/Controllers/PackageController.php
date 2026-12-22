<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Repositories\PackageRepository;
use App\Repositories\OwnerRepository;

/**
 * PackageController — Pakete / Mehrfachkarten (Hundeschule).
 *
 * Verwaltet zwei Ebenen:
 *   - Paket-Katalog (Admin legt Angebote wie "10er Gruppen-Karte" an)
 *   - Gekaufte Pakete pro Halter (Balances) — werden bei Kursteilnahme eingelöst
 */
class PackageController extends Controller
{
    private PackageRepository $packages;
    private OwnerRepository $owners;

    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        PackageRepository $packages,
        OwnerRepository $owners,
        private readonly \App\Services\PushNotificationService $push,
    ) {
        parent::__construct($view, $session, $config, $translator);
        $this->packages = $packages;
        $this->owners   = $owners;
    }

    /* ═════════════════════ Übersicht ═════════════════════ */

    public function index(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');

        /* Outdated balances automatisch als expired markieren — einmal pro
         * Request reicht; idempotent und sehr schnell. */
        $this->packages->expireOutdated();

        $catalog  = $this->packages->listAll();
        $page     = max(1, (int)$this->get('page', 1));
        $status   = (string)$this->get('status', 'active');
        $balances = $this->packages->listBalances($page, 50, $status);

        $this->render('dogschool/packages/index.twig', [
            'page_title'  => 'Pakete / Karten',
            'active_nav'  => 'packages',
            'catalog'     => $catalog,
            'balances'    => $balances,
            'filter_status' => $status,
            'stats'       => $this->packages->stats(),
            'dog_options' => $this->packages->dogOptions(),
        ]);
    }

    /* ═════════════════════ Katalog ═════════════════════ */

    public function create(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->render('dogschool/packages/form.twig', [
            'page_title' => 'Neues Paket',
            'active_nav' => 'packages',
            'package'    => [
                'id'            => 0,
                'name'          => '',
                'description'   => '',
                'type'          => 'multi',
                'total_units'   => 10,
                'valid_days'    => 365,
                'price_cents'   => 0,
                'is_active'     => 1,
            ],
            'is_new' => true,
        ]);
    }

    public function edit(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $id  = (int)($params['id'] ?? 0);
        $pkg = $this->packages->findById($id);
        if (!$pkg) {
            $this->flash('error', 'Paket nicht gefunden.');
            $this->redirect('/pakete');
            return;
        }
        $this->render('dogschool/packages/form.twig', [
            'page_title' => 'Paket bearbeiten',
            'active_nav' => 'packages',
            'package'    => $pkg,
            'is_new'     => false,
        ]);
    }

    public function store(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->validateCsrf();

        $data = $this->collectPackageData();
        if ($data['name'] === '') {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Name darf nicht leer sein.'], 422);
            }
            $this->flash('error', 'Name darf nicht leer sein.');
            $this->redirect('/pakete/neu');
            return;
        }
        $id = $this->packages->create($data);

        /* Push an alle Portal-Besitzer: neues kaufbares Paket */
        if (!empty($data['is_active'])) {
            try {
                $price = number_format($data['price_cents'] / 100, 2, ',', '.');
                $this->push->notifyAllOwners(
                    'new_package',
                    "Neues Paket verfügbar: {$data['name']} ({$price} €)",
                    ['screen' => 'portal_packages'],
                    'package',
                    $id
                );
            } catch (\Throwable) {}
        }

        if ($this->isAjax()) {
            $this->json(['success' => true, 'id' => $id, 'redirect' => '/pakete']);
        }
        $this->flash('success', 'Paket angelegt.');
        $this->redirect('/pakete');
    }

    public function update(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->validateCsrf();

        $id = (int)($params['id'] ?? 0);
        if (!$this->packages->findById($id)) {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Paket nicht gefunden.'], 404);
            }
            $this->flash('error', 'Paket nicht gefunden.');
            $this->redirect('/pakete');
            return;
        }
        $this->packages->update($id, $this->collectPackageData());
        if ($this->isAjax()) {
            $this->json(['success' => true, 'id' => $id, 'redirect' => '/pakete']);
        }
        $this->flash('success', 'Paket aktualisiert.');
        $this->redirect('/pakete');
    }

    public function delete(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->validateCsrf();

        $id = (int)($params['id'] ?? 0);
        $this->packages->delete($id);
        $this->flash('success', 'Paket entfernt.');
        $this->redirect('/pakete');
    }

    /* ═════════════════════ Balance-Verkauf ═════════════════════ */

    public function sell(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->validateCsrf();

        $packageId = (int)$this->post('package_id', 0);
        $ownerId   = (int)$this->post('owner_id', 0);
        $patientId = ((int)$this->post('patient_id', 0)) ?: null;
        $notes     = trim((string)$this->post('notes', '')) ?: null;

        /* Premium-Auswahl: Hund gewählt → Halter automatisch; optional für alle Hunde des Halters */
        if ($patientId !== null && $ownerId === 0) {
            $ownerId = $this->packages->findPatientOwner($patientId);
        }
        if ($patientId !== null && $this->post('for_owner', '') === '1') {
            $patientId = null;
        }

        if ($packageId === 0 || $ownerId === 0) {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Paket und Halter sind erforderlich.'], 422);
            }
            $this->flash('error', 'Paket und Halter sind erforderlich.');
            $this->redirect('/pakete');
            return;
        }

        $ok = $this->packages->createBalance($packageId, $ownerId, $patientId, $notes);
        if ($ok === false) {
            if ($this->isAjax()) {
                $this->json(['success' => false, 'error' => 'Paket-Verkauf fehlgeschlagen.'], 422);
            }
            $this->flash('error', 'Paket-Verkauf fehlgeschlagen.');
        } else {
            if ($this->isAjax()) {
                $this->json(['success' => true, 'id' => $ok, 'redirect' => '/pakete']);
            }
            $this->flash('success', 'Paket verkauft.');
        }
        $this->redirect($this->returnTo('/pakete'));
    }

    public function showBalance(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');

        $id = (int)($params['balance_id'] ?? 0);
        $balance = $this->packages->findBalance($id);
        if (!$balance) {
            $this->flash('error', 'Kontostand nicht gefunden.');
            $this->redirect('/pakete');
            return;
        }
        $redemptions = $this->packages->redemptionsForBalance($id);
        $balance     = $this->packages->findBalanceDetailed($id) ?: $balance;

        $this->render('dogschool/packages/balance.twig', [
            'page_title'  => 'Paket-Kontostand',
            'active_nav'  => 'packages',
            'balance'     => $balance,
            'redemptions' => $redemptions,
            'session_choices' => $this->packages->sessionChoicesForOwner((int)$balance['owner_id'], ((int)($balance['patient_id'] ?? 0)) ?: null),
        ]);
    }

    public function redeem(array $params = []): void
    {
        $this->requireFeature('dogschool_packages');
        $this->validateCsrf();

        $balanceId    = (int)($params['balance_id'] ?? 0);
        $enrollmentId = ((int)$this->post('enrollment_id', 0)) ?: null;
        $sessionId    = ((int)$this->post('session_id', 0))    ?: null;
        $units        = max(1, (int)$this->post('units', 1));
        $notes        = trim((string)$this->post('notes', '')) ?: null;
        $userId       = (int)($this->session->getUser()['id'] ?? 0) ?: null;

        /* Premium: Termin aus Liste gewählt („Einschreibung|Termin“) */
        $pick = (string)$this->post('session_pick', '');
        if (preg_match('/^(\d+)\|(\d+)$/', $pick, $m)) {
            $enrollmentId = (int)$m[1];
            $sessionId    = (int)$m[2];
        }

        $ok = $this->packages->redeem($balanceId, $units, $enrollmentId, $sessionId, $userId, $notes);
        if (!$ok) {
            $this->flash('error', 'Einlösung fehlgeschlagen (kein Guthaben oder Status ≠ aktiv).');
        } else {
            $this->flash('success', 'Einheit(en) eingelöst.');
        }
        $this->redirect(((string)$this->post('return_to', '')) === '/pakete' ? '/pakete' : '/pakete/balance/' . $balanceId);
    }

    /* ═════════════════════ Helpers ═════════════════════ */

    private function collectPackageData(): array
    {
        return [
            'name'        => trim((string)$this->post('name', '')),
            'description' => trim((string)$this->post('description', '')),
            'type'        => (string)$this->post('type', 'multi'),
            'total_units' => max(1, (int)$this->post('total_units', 1)),
            'valid_days'  => ((int)$this->post('valid_days', 0)) ?: null,
            'price_cents' => max(0, (int)round(((float)$this->post('price_eur', 0)) * 100)),
            'is_active'   => (int)(bool)$this->post('is_active', 0),
        ];
    }
}
