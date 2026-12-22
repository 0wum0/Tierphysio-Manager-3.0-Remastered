<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Config;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Services\OwnerService;
use App\Services\PatientService;
use App\Services\PushNotificationService;

class OwnerController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly OwnerService $ownerService,
        private readonly PatientService $patientService,
        private readonly PushNotificationService $push,
        private readonly \App\Core\Database $db
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        $search = $this->get('search', '');
        $page   = (int)$this->get('page', 1);
        $result = $this->ownerService->getPaginated($page, 15, $search);

        $this->render('owners/index.twig', [
            'page_title' => $this->translator->trans('nav.owners'),
            'owners'     => $result['items'],
            'pagination' => $result,
            'search'     => $search,
        ]);
    }

    private function gdprHeal(): \App\Services\GdprConsentHeal
    {
        $db = \App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class);
        return new \App\Services\GdprConsentHeal($db);
    }

    /** GET /tierhalter/datenschutz — Tierhalter ohne erfasste Datenschutz-Einwilligung (Ticket #62). */
    public function gdprMissing(array $params = []): void
    {
        $this->requireAdmin();
        $heal = $this->gdprHeal();
        $healed = 0;
        try { $healed = $heal->heal(); } catch (\Throwable $e) { error_log('[gdpr] heal: ' . $e->getMessage()); }
        $this->render('owners/gdpr_missing.twig', [
            'page_title' => 'Datenschutz-Einwilligungen nachtragen',
            'owners'     => $heal->missing(),
            'healed'     => $healed,
        ]);
    }

    /** POST /tierhalter/datenschutz — Praxis bestätigt die Einwilligung (Datum = Anlagedatum). */
    public function gdprConfirm(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();
        $ids = $_POST['ids'] ?? [];
        $n = 0;
        if (is_array($ids) && $this->post('confirm_controller') === '1') {
            $n = $this->gdprHeal()->confirmByPractice($ids);
        }
        $this->session->flash($n > 0 ? 'success' : 'error', $n > 0
            ? "Datenschutz-Einwilligung für {$n} Tierhalter mit dem Anlagedatum nachgetragen."
            : 'Nichts nachgetragen – bitte Tierhalter auswählen und die Bestätigung anhaken.');
        $this->redirect('/tierhalter/datenschutz');
    }

    public function show(array $params = []): void
    {
        $owner = $this->ownerService->findById((int)$params['id']);
        if (!$owner) {
            $this->abort(404);
        }

        $animals  = $this->patientService->findByOwner((int)$params['id']);

        /* Hundeschule: Kurse, Pakete, Einwilligungen aller Hunde des Halters (nur Trainer) */
        $ownerDogs = null;
        $dogBadges = [];
        try {
            $type = (string)($this->db->safeFetchColumn(
                "SELECT `value` FROM `{$this->db->prefix('settings')}` WHERE `key` = 'practice_type'"
            ) ?? 'therapeut');
            if ($type === 'trainer') {
                $svc       = new \App\Services\DogProfileService($this->db);
                $ownerDogs = $svc->forOwner((int)$params['id']);
                $dogBadges = $svc->listBadges(array_column($animals, 'id'));
            }
        } catch (\Throwable) {
            $ownerDogs = null;
        }

        $this->render('owners/show.twig', [
            'page_title' => $owner['first_name'] . ' ' . $owner['last_name'],
            'owner'      => $owner,
            'animals'    => $animals,
            'owner_dogs' => $ownerDogs,
            'dog_badges' => $dogBadges,
        ]);
    }

    public function store(array $params = []): void
    {
        $this->validateCsrf();

        $data = [
            'first_name' => $this->sanitize($this->post('first_name', '')),
            'last_name'  => $this->sanitize($this->post('last_name', '')),
            'email'      => $this->sanitize($this->post('email', '')),
            'phone'      => $this->sanitize($this->post('phone', '')),
            'birth_date' => $this->post('birth_date', null) ?: null,
            'street'     => $this->sanitize($this->post('street', '')),
            'zip'        => $this->sanitize($this->post('zip', '')),
            'city'       => $this->sanitize($this->post('city', '')),
            'notes'      => $this->post('notes', ''),
        ];

        if (empty($data['first_name']) || empty($data['last_name'])) {
            $this->session->flash('error', $this->translator->trans('owners.fill_required'));
            $this->redirect('/tierhalter');
            return;
        }

        $ownerId = $this->ownerService->create($data);

        // Push-Notification: Therapeuten über neuen Besitzer informieren
        try {
            $tenantId = $this->push->currentTenantId(); // crc32(prefix) — Session kennt kein 'tenant_id'
            if ($tenantId > 0) {
                $ownerName = trim($data['first_name'] . ' ' . $data['last_name']);
                $this->push->notifyAllTherapists(
                    $tenantId, 'new_owner_registered',
                    'Ein neuer Besitzer wurde angelegt: ' . $ownerName,
                    ['screen' => 'owner_detail', 'owner_id' => (int)$ownerId],
                    'owner', (int)$ownerId
                );
            }
        } catch (\Throwable) {}

        if ($this->post('create_animal') === '1') {
            $animalData = [
                'name'    => $this->sanitize($this->post('animal_name', '')),
                'species' => $this->sanitize($this->post('animal_species', '')),
                'breed'   => $this->sanitize($this->post('animal_breed', '')),
                'owner_id'=> (int)$ownerId,
                'status'  => 'aktiv',
            ];

            if (!empty($animalData['name'])) {
                $this->patientService->create($animalData);
            }
        }

        $this->session->flash('success', $this->translator->trans('owners.created'));
        $this->redirect("/tierhalter/{$ownerId}");
    }

    public function update(array $params = []): void
    {
        $this->validateCsrf();

        $owner = $this->ownerService->findById((int)$params['id']);
        if (!$owner) {
            $this->abort(404);
        }

        $data = [
            'first_name' => $this->sanitize($this->post('first_name', '')),
            'last_name'  => $this->sanitize($this->post('last_name', '')),
            'email'      => $this->sanitize($this->post('email', '')),
            'phone'      => $this->sanitize($this->post('phone', '')),
            'birth_date' => $this->post('birth_date', null) ?: null,
            'street'     => $this->sanitize($this->post('street', '')),
            'zip'        => $this->sanitize($this->post('zip', '')),
            'city'       => $this->sanitize($this->post('city', '')),
            'notes'      => $this->post('notes', ''),
        ];

        $this->ownerService->update((int)$params['id'], $data);

        /* Datenschutz-Einwilligung nachtragen / widerrufen (nur aus dem Bearbeiten-Fenster) */
        if ($this->post('gdpr_form') === '1') {
            try {
                if ($this->post('gdpr_consent') === '1') {
                    $this->ownerService->setGdprConsent((int)$params['id'], true);
                } elseif ($this->post('gdpr_revoke') === '1') {
                    $this->ownerService->setGdprConsent((int)$params['id'], false);
                }
            } catch (\Throwable $e) {
                error_log('[OwnerController] gdpr consent: ' . $e->getMessage());
            }
        }

        $this->session->flash('success', $this->translator->trans('owners.updated'));
        $this->redirect("/tierhalter/{$params['id']}");
    }

    public function delete(array $params = []): void
    {
        $this->validateCsrf();
        $this->requireAdmin();

        $owner = $this->ownerService->findById((int)$params['id']);
        if (!$owner) {
            $this->abort(404);
        }

        $this->ownerService->delete((int)$params['id']);
        $this->session->flash('success', $this->translator->trans('owners.deleted'));
        $this->redirect('/tierhalter');
    }
}
