<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\View;
use Saas\Core\Session;
use Saas\Repositories\PlanRepository;
use Saas\Repositories\TenantRepository;
use Saas\Repositories\LegalRepository;
use Saas\Services\TenantProvisioningService;
use Saas\Services\PaymentService;

class RegistrationController extends Controller
{
    public function __construct(
        View                             $view,
        Session                          $session,
        private PlanRepository           $planRepo,
        private TenantRepository         $tenantRepo,
        private LegalRepository          $legalRepo,
        private TenantProvisioningService $provisioning,
        private PaymentService            $paymentService,
        private \Saas\Services\PushAdminNotificationService $pushAdmin,
        private \Saas\Core\Database $database
    ) {
        parent::__construct($view, $session);
    }

    private function db(): \Saas\Core\Database
    {
        return $this->database;
    }

    public function index(array $params = []): void
    {
        $plans = (new \Saas\Services\PracticeTypeService($this->db()))->bookablePlans($this->planRepo->allActive());

        $planCapacity = [];
        foreach ($plans as $p) {
            $planId = (int)$p['id'];
            $planCapacity[$planId] = $this->planRepo->isAtCapacity($planId);
        }

        $this->render('register/plans.twig', [
            'plans'          => $plans,
            'plan_capacity'  => $planCapacity,
            'stripe_enabled' => $this->paymentService->isStripeEnabled(),
            'paypal_enabled' => $this->paymentService->isPayPalEnabled(),
            'page_title'     => 'Tarif wählen',
        ]);
    }

    public function form(array $params = []): void
    {
        $planSlug = $params['plan'] ?? $this->get('plan', 'basic');
        $plan     = $this->planRepo->findBySlug($planSlug);
        if (!$plan) {
            $this->session->flash('error', 'Ungültiger Tarif.');
            $this->redirect('/register');
        }
        $pts = new \Saas\Services\PracticeTypeService($this->db());
        $planType = (string)($plan['practice_type'] ?? '');
        if ($planType !== '' && (!(int)($plan['is_active'] ?? 0) || !$pts->isReleased($planType))) {
            $this->session->flash('error', 'Dieser Tarif ist noch nicht verfügbar.');
            $this->redirect('/register');
        }

        $legalDocs = $this->legalRepo->allActive();
        $free      = \Saas\Services\PracticeTypeService::isFreePartnerPlan($plan);

        $this->render('register/form.twig', [
            'plan'            => $plan,
            'legal_docs'      => $legalDocs,
            'stripe_enabled'  => !$free && $this->paymentService->isStripeEnabled(),
            'stripe_pub_key'  => $this->paymentService->getStripePublicKey(),
            'paypal_enabled'  => !$free && $this->paymentService->isPayPalEnabled(),
            'page_title'      => 'Registrierung – ' . $plan['name'],
            'fixed_practice_type'       => $planType,
            'fixed_practice_type_label' => $planType !== '' ? \Saas\Services\PracticeTypeService::label($planType) : '',
        ]);
    }

    public function submit(array $params = []): void
    {
        $this->verifyCsrf();

        $planSlug = $this->post('plan_slug', 'basic');
        $plan     = $this->planRepo->findBySlug($planSlug);
        if (!$plan) {
            $this->session->flash('error', 'Ungültiger Tarif.');
            $this->redirect('/register');
        }

        /* Praxisart: Tarife mit eigener Praxisart (Tierarzt, Connect-Partner) legen sie fest und sind nur
         * buchbar, wenn aktiv + freigeschaltet. Alle bisherigen Tarife: therapeut/trainer wie bisher. */
        $pts      = new \Saas\Services\PracticeTypeService($this->db());
        $planType = (string)($plan['practice_type'] ?? '');
        if ($planType !== '') {
            if (!(int)($plan['is_active'] ?? 0) || !$pts->isReleased($planType)) {
                $this->session->flash('error', 'Dieser Tarif ist noch nicht verfügbar.');
                $this->redirect('/register');
                return;
            }
            $practiceType = $planType;
        } else {
            $practiceType = \Saas\Services\PracticeTypeService::normalizeBookable((string)$this->post('practice_type'));
        }

        $data = [
            'practice_name' => trim($this->post('practice_name', '')),
            'owner_name'    => trim($this->post('owner_name', '')),
            'email'         => strtolower(trim($this->post('email', ''))),
            'phone'         => trim($this->post('phone', '')),
            'address'       => trim($this->post('address', '')),
            'city'          => trim($this->post('city', '')),
            'zip'           => trim($this->post('zip', '')),
            'country'       => $this->post('country', 'DE'),
            'plan_slug'     => $planSlug,
            'billing_cycle' => $this->post('billing_cycle', 'monthly'),
            'admin_password'=> $this->post('password', ''),
            'practice_type' => $practiceType,
        ];

        $errors = $this->validate($data);

        // Check legal acceptance
        $legalDocs = $this->legalRepo->allActive();
        foreach ($legalDocs as $doc) {
            if (!$this->post('legal_' . $doc['slug'])) {
                $errors[] = 'Bitte stimmen Sie der ' . $doc['title'] . ' zu.';
            }
        }

        if ($errors) {
            $this->session->flash('error', implode('<br>', $errors));
            $this->redirect('/register/' . $planSlug);
        }

        /* Plan-Kapazitätsprüfung – blockiert wenn max_subscribers erreicht. */
        if ($this->planRepo->isAtCapacity((int)$plan['id'])) {
            $this->session->flash('error', 'Dieser Tarif ist momentan ausgebucht. Bitte wählen Sie einen anderen Tarif.');
            $this->redirect('/register');
        }

        /* Default auf 'stripe' wenn Stripe aktiv ist — sonst 'manual'.
         * Schützt gegen Fälle, in denen das Form-Feld `payment_method` nicht
         * übertragen wurde (alte Form-Version im Cache, JS-Fehler, Bot). */
        $stripeActive  = $this->paymentService->isStripeEnabled();
        $defaultMethod = $stripeActive ? 'stripe' : 'manual';
        $paymentMethod = $this->post('payment_method', $defaultMethod);
        if (!in_array($paymentMethod, ['manual', 'stripe', 'paypal'], true)) {
            $paymentMethod = $defaultMethod;
        }
        if (\Saas\Services\PracticeTypeService::isFreePartnerPlan($plan)) {
            $paymentMethod = 'manual';
        }
        error_log("[RegistrationController] payment_method={$paymentMethod} stripe_enabled=" . ($stripeActive ? '1' : '0'));

        try {
            $result = $this->provisioning->provision($data);
            $tenantId = $result['tenant_id'];

            // Push an alle SaaS-Admins: neue Selbstregistrierung
            try {
                $this->pushAdmin->notifyAdmins(
                    'saas_new_registration',
                    "Neue Registrierung: {$data['practice_name']} ({$data['email']}, Plan: {$plan['name']})",
                    ['screen' => 'tenant_detail', 'tenant_id' => $tenantId],
                    'high'
                );
            } catch (\Throwable) {}

            // Record legal acceptances
            foreach ($legalDocs as $doc) {
                $this->legalRepo->recordAcceptance(
                    $tenantId,
                    (int)$doc['id'],
                    $doc['version'],
                    $_SERVER['REMOTE_ADDR'] ?? ''
                );
            }

            $baseUrl    = rtrim($_ENV['PLATFORM_URL'] ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/');
            $successUrl = $baseUrl . '/register/payment-success';
            $cancelUrl  = $baseUrl . '/register/' . $planSlug;

            // ── Stripe ──────────────────────────────────────────────────────
            if ($paymentMethod === 'stripe' && $this->paymentService->isStripeEnabled()) {
                try {
                    /* Trial-Dauer und Price-IDs kommen AUSSCHLIESSLICH aus dem Plan
                     * — nie aus Form-Input, Query-String oder Konstanten.
                     * Fallback trial_days = 0 statt hartem 14 (Phase-6-Regel:
                     * lieber keine Trial als falsche Trial). */
                    $trialDays = max(0, (int)($plan['trial_days'] ?? 0));
                    $amount    = (float)(
                        $data['billing_cycle'] === 'yearly'
                            ? ($plan['price_year']  ?? 0)
                            : ($plan['price_month'] ?? 0)
                    );

                    $checkoutUrl = $this->paymentService->createStripeCheckoutSession(
                        tenantId:        $tenantId,
                        email:           $data['email'],
                        planName:        $plan['name'],
                        amount:          $amount,
                        billingCycle:    $data['billing_cycle'],
                        successUrl:      $successUrl,
                        cancelUrl:       $cancelUrl,
                        trialDays:       $trialDays,
                        priceIdMonthly:  $plan['stripe_price_id']        ?? null,
                        priceIdYearly:   $plan['stripe_price_id_yearly'] ?? null
                    );
                    header('Location: ' . $checkoutUrl);
                    exit;
                } catch (\Throwable $e) {
                    /* Stripe-Fehler NICHT mehr stillschweigend zur Success-Seite durchreichen.
                     * Tenant ist bereits provisioniert — User bekommt Hinweis + Möglichkeit
                     * auf "Auf Rechnung" auszuweichen oder nochmal zu Stripe zu gehen. */
                    error_log('[RegistrationController] Stripe checkout failed: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
                    $this->render('register/success.twig', [
                        'owner_name'      => $data['owner_name'],
                        'email'           => $data['email'],
                        'practice_name'   => $data['practice_name'],
                        'plan_name'       => $plan['name'],
                        'page_title'      => 'Registrierung erfolgreich',
                        'stripe_error'    => $e->getMessage(),
                        'payment_pending' => true,
                    ]);
                    return;
                }
            }

            // ── PayPal ──────────────────────────────────────────────────────
            if ($paymentMethod === 'paypal' && $this->paymentService->isPayPalEnabled()) {
                try {
                    $approvalUrl = $this->paymentService->createPayPalSubscription(
                        tenantId:     $tenantId,
                        planName:     $plan['name'],
                        amount:       (float)($plan['price_monthly'] ?? $plan['price'] ?? 0),
                        billingCycle: $data['billing_cycle'],
                        returnUrl:    $successUrl,
                        cancelUrl:    $cancelUrl
                    );
                    header('Location: ' . $approvalUrl);
                    exit;
                } catch (\Throwable $e) {
                    // PayPal failed → fall through to success page
                }
            }

            // ── Manual / Fallback ───────────────────────────────────────────
            $this->render('register/success.twig', [
                'owner_name'    => $data['owner_name'],
                'email'         => $data['email'],
                'practice_name' => $data['practice_name'],
                'plan_name'     => $plan['name'],
                'page_title'    => 'Registrierung erfolgreich',
            ]);
        } catch (\Throwable $e) {
            $this->session->flash('error', 'Registrierung fehlgeschlagen: ' . $e->getMessage());
            $this->redirect('/register/' . $planSlug);
        }
    }

    public function paymentSuccess(array $params = []): void
    {
        $sessionId = $_GET['session_id']      ?? null;
        $tenantId  = (int)($_GET['tenant_id'] ?? 0);
        $ppSubId   = $_GET['subscription_id'] ?? null;

        if ($sessionId) {
            $this->paymentService->handleStripeCheckoutSuccess($sessionId);
        } elseif ($ppSubId && $tenantId) {
            $this->paymentService->handlePayPalReturn($tenantId, $ppSubId);
        }

        $this->render('register/payment_success.twig', ['page_title' => 'Zahlung erfolgreich']);
    }

    private function validate(array $data): array
    {
        $errors = [];
        if (empty($data['practice_name'])) $errors[] = 'Praxisname ist erforderlich.';
        if (empty($data['owner_name']))    $errors[] = 'Ihr Name ist erforderlich.';
        if (empty($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Bitte geben Sie eine gültige E-Mail-Adresse an.';
        } elseif ($this->tenantRepo->findByEmail($data['email'])) {
            $errors[] = 'Diese E-Mail-Adresse ist bereits registriert.';
        }
        if (strlen($data['admin_password']) < 8) {
            $errors[] = 'Das Passwort muss mindestens 8 Zeichen lang sein.';
        }
        return $errors;
    }
}
