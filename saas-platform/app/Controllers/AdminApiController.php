<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\ApiAuth;
use Saas\Core\Controller;
use Saas\Core\Database;
use Saas\Core\Session;
use Saas\Core\View;
use Saas\Repositories\ActivityLogRepository;
use Saas\Repositories\AdminRepository;
use Saas\Repositories\PlanRepository;
use Saas\Repositories\SaasInvoiceRepository;
use Saas\Repositories\SubscriptionRepository;
use Saas\Repositories\TenantRepository;

/**
 * JSON-Schnittstelle für die native Admin-App (Token-Anmeldung, siehe Core\ApiAuth).
 * Lesende Endpunkte liegen hier; schreibende Aktionen und der Support-Chat nutzen die vorhandenen Admin-Routen
 * (die mit Token-Anmeldung ohne Änderung funktionieren).
 */
class AdminApiController extends Controller
{
    private const MONTHS = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];

    public function __construct(
        View                              $view,
        Session                           $session,
        private Database                  $db,
        private AdminRepository           $adminRepo,
        private TenantRepository          $tenantRepo,
        private SubscriptionRepository    $subRepo,
        private SaasInvoiceRepository     $invoiceRepo,
        private PlanRepository            $planRepo,
        private ActivityLogRepository     $activityRepo
    ) {
        parent::__construct($view, $session);
    }

    // ── Anmeldung ──────────────────────────────────────────────────────────

    /** POST /api/admin/v1/login  {email, password, device?} */
    public function login(array $params = []): void
    {
        $in       = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
        $email    = trim((string)($in['email'] ?? ''));
        $password = (string)($in['password'] ?? '');
        $device   = (string)($in['device'] ?? 'Android');

        if ($email === '' || $password === '') {
            $this->json(['success' => false, 'message' => 'Bitte E-Mail und Passwort eingeben.'], 422);
        }
        $admin = $this->adminRepo->findByEmail($email);
        if (!$admin || !(int)($admin['is_active'] ?? 1) || !password_verify($password, (string)$admin['password'])) {
            usleep(500000); // bremst Durchprobieren
            $this->json(['success' => false, 'message' => 'Ungültige Anmeldedaten.'], 401);
        }
        $token = ApiAuth::issue($this->db, (int)$admin['id'], $device);
        $this->adminRepo->updateLastLogin((int)$admin['id']);
        $this->json([
            'success' => true,
            'token'   => $token,
            'admin'   => ['id' => (int)$admin['id'], 'name' => $admin['name'], 'email' => $admin['email'], 'role' => $admin['role']],
        ]);
    }

    /** POST /api/admin/v1/logout */
    public function logout(array $params = []): void
    {
        $this->requireAuth();
        if (!empty($_SESSION['_api_token'])) {
            ApiAuth::revoke($this->db, (string)$_SESSION['_api_token']);
        }
        $this->json(['success' => true]);
    }

    /** GET /api/admin/v1/me */
    public function me(array $params = []): void
    {
        $this->requireAuth();
        $this->json(['success' => true, 'admin' => [
            'id' => $this->session->get('saas_user_id'), 'name' => $this->session->get('saas_user'),
            'email' => $this->session->get('saas_email'), 'role' => $this->session->get('saas_role'),
        ]]);
    }

    /**
     * GET /api/admin/v1/web-session?to=/admin/...  (Token im Header)
     * Erzeugt eine normale Browser-Sitzung und leitet auf einen Admin-Bereich weiter – für die eingebettete
     * Web-Ansicht der App (selten genutzte Werkzeuge ohne eigene native Oberfläche).
     */
    public function webSession(array $params = []): void
    {
        $this->requireAuth();
        $to = (string)($_GET['to'] ?? '/admin');
        if (!preg_match('#^/admin(/[A-Za-z0-9._~\-/]*)?(\?[A-Za-z0-9._~\-=&%]*)?$#', $to) || str_contains($to, '//') || str_contains($to, '..')) {
            $to = '/admin';
        }
        $keep = ['saas_user_id' => $_SESSION['saas_user_id'], 'saas_user' => $_SESSION['saas_user'], 'saas_email' => $_SESSION['saas_email'], 'saas_role' => $_SESSION['saas_role']];
        $_SESSION = [];
        $this->session->forceStart();
        $this->session->regenerate();
        foreach ($keep as $k => $v) {
            $this->session->set($k, $v);
        }
        $this->redirect($to);
    }

    // ── Dashboard ──────────────────────────────────────────────────────────

    /** GET /api/admin/v1/dashboard */
    public function dashboard(array $params = []): void
    {
        $this->requireAuth();
        $stats = $this->tenantRepo->getStats();
        $stats['active_subscriptions'] = $this->subRepo->countActive();
        $stats['mrr']                  = $this->subRepo->revenueThisMonth();
        $stats['arr']                  = round($stats['mrr'] * 12, 2);
        $stats['trial_expiring_soon']  = $this->tenantRepo->countTrialExpiringSoon(7);
        $stats['new_this_month']       = $this->tenantRepo->countNewThisMonth();
        $stats['churn_this_month']     = $this->tenantRepo->countChurnThisMonth();
        $stats['unread_feedback']      = $this->safeColumn("SELECT COUNT(*) FROM feedback f WHERE f.is_read = 0 AND " . \Saas\Controllers\FeedbackController::VISIBLE_SQL);
        $stats['open_feedback']        = $this->safeColumn("SELECT COUNT(*) FROM feedback f WHERE f.status IN ('open','in_progress') AND " . \Saas\Controllers\FeedbackController::VISIBLE_SQL);
        $stats['paid_this_month']      = (float)$this->safeColumn(
            "SELECT COALESCE(SUM(total_gross),0) FROM saas_invoices WHERE status='paid' AND total_gross > 0 AND paid_at >= DATE_FORMAT(NOW(),'%Y-%m-01')"
        );

        $rev = []; $reg = [];
        for ($i = 11; $i >= 0; $i--) {
            $ts    = strtotime("-{$i} months");
            $first = date('Y-m-01', $ts);
            $label = self::MONTHS[(int)date('n', $ts) - 1];
            $rev[] = ['label' => $label, 'value' => (float)$this->safeColumn(
                "SELECT COALESCE(SUM(CASE WHEN s.billing_cycle='yearly' THEN s.amount/12 ELSE s.amount END),0) FROM subscriptions s
                 WHERE s.status='active' AND s.billing_cycle != 'lifetime' AND DATE(s.started_at) <= LAST_DAY(?) AND (s.ends_at IS NULL OR DATE(s.ends_at) >= ?)",
                [$first, $first]
            )];
            $reg[] = ['label' => $label, 'value' => (int)$this->safeColumn(
                "SELECT COUNT(*) FROM tenants WHERE YEAR(created_at) = ? AND MONTH(created_at) = ?", [(int)date('Y', $ts), (int)date('n', $ts)]
            )];
        }

        $plans = $this->db->fetchAll(
            "SELECT COALESCE(p.name,'Ohne Tarif') AS label, COUNT(t.id) AS value FROM tenants t LEFT JOIN plans p ON p.id = t.plan_id
             WHERE t.status IN ('active','trial') GROUP BY p.id, p.name ORDER BY value DESC"
        );
        $statuses = $this->db->fetchAll("SELECT status AS label, COUNT(*) AS value FROM tenants GROUP BY status ORDER BY value DESC");

        $trials = [];
        try {
            $trials = $this->db->fetchAll(
                "SELECT t.id, t.practice_name, t.owner_name, DATEDIFF(t.trial_ends_at, NOW()) AS days_left
                 FROM tenants t WHERE t.status='trial' AND t.trial_ends_at IS NOT NULL
                   AND t.trial_ends_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 7 DAY) ORDER BY t.trial_ends_at ASC LIMIT 10"
            );
        } catch (\Throwable) {
        }

        $recent = array_map(fn(array $t) => $this->tenantRow($t), $this->tenantRepo->all(6, 0));

        $this->json(['success' => true, 'stats' => $stats, 'revenue_chart' => $rev, 'registrations_chart' => $reg,
            'plans' => $this->castCounts($plans), 'statuses' => $this->castCounts($statuses),
            'trials_expiring' => $trials, 'recent_tenants' => $recent]);
    }

    // ── Praxen ─────────────────────────────────────────────────────────────

    /** GET /api/admin/v1/tenants?q=&status=&page= */
    public function tenants(array $params = []): void
    {
        $this->requireAuth();
        $q      = trim((string)($_GET['q'] ?? ''));
        $status = trim((string)($_GET['status'] ?? ''));
        $page   = max(1, (int)($_GET['page'] ?? 1));
        $per    = 25;
        $total  = $this->tenantRepo->countFiltered($q, $status);
        $items  = $this->tenantRepo->listFiltered($q, $status, $per, ($page - 1) * $per);
        $this->json(['success' => true, 'total' => $total, 'page' => $page, 'has_next' => ($page * $per) < $total,
            'counts' => $this->tenantRepo->getStats(), 'items' => array_map(fn(array $t) => $this->tenantRow($t), $items)]);
    }

    /** GET /api/admin/v1/tenants/{id} */
    public function tenant(array $params = []): void
    {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $t  = $this->tenantRepo->find($id);
        if (!$t) {
            $this->json(['success' => false, 'message' => 'Praxis nicht gefunden.'], 404);
        }
        $sub  = $this->subRepo->findByTenant($id);
        $invs = $this->db->fetchAll(
            "SELECT id, invoice_number, status, total_gross, issue_date, due_date FROM saas_invoices WHERE tenant_id = ? ORDER BY created_at DESC LIMIT 8", [$id]
        );
        $fb = $this->db->fetchAll(
            "SELECT f.id, f.subject, f.status, f.created_at FROM feedback f WHERE f.tenant_id = ? AND " . \Saas\Controllers\FeedbackController::VISIBLE_SQL . " ORDER BY f.created_at DESC LIMIT 5", [$id]
        );
        $row = $this->tenantRow($t);
        $row['uuid']       = $t['uuid'] ?? null;
        $row['phone']      = $t['phone'] ?? null;
        $row['address']    = trim(($t['address'] ?? '') . ' ' . ($t['zip'] ?? '') . ' ' . ($t['city'] ?? ''));
        $row['db_name']    = $t['db_name'] ?? null;
        $row['max_users']  = isset($t['max_users']) ? (int)$t['max_users'] : null;
        $this->json(['success' => true, 'tenant' => $row,
            'subscription' => $sub ? [
                'status' => $sub['status'] ?? null, 'amount' => isset($sub['amount']) ? (float)$sub['amount'] : null,
                'billing_cycle' => $sub['billing_cycle'] ?? null, 'next_billing' => $sub['next_billing'] ?? null,
                'trial_ends_at' => $sub['trial_ends_at'] ?? null, 'started_at' => $sub['started_at'] ?? null,
            ] : null,
            'invoices' => array_map(fn(array $i) => $this->invoiceBrief($i), $invs),
            'feedback' => $fb,
            'can_manage' => in_array($this->session->get('saas_role'), ['superadmin', 'admin'], true),
        ]);
    }

    // ── Rechnungen ─────────────────────────────────────────────────────────

    /** GET /api/admin/v1/invoices?status=&search=&page= */
    public function invoices(array $params = []): void
    {
        $this->requireAuth();
        $this->invoiceRepo->markOverdueAutomatic();
        $page   = max(1, (int)($_GET['page'] ?? 1));
        $result = $this->invoiceRepo->getPaginated($page, 20, trim((string)($_GET['status'] ?? '')), trim((string)($_GET['search'] ?? '')), '');
        $this->json(['success' => true, 'stats' => $this->invoiceRepo->getStats(), 'total' => $result['total'],
            'page' => $result['page'], 'has_next' => $result['has_next'],
            'items' => array_map(fn(array $i) => $this->invoiceBrief($i), $result['items'])]);
    }

    /** GET /api/admin/v1/invoices/{id} */
    public function invoice(array $params = []): void
    {
        $this->requireAuth();
        $id = (int)($params['id'] ?? 0);
        $i  = $this->invoiceRepo->findById($id);
        if (!$i) {
            $this->json(['success' => false, 'message' => 'Rechnung nicht gefunden.'], 404);
        }
        $t = $this->tenantRepo->find((int)$i['tenant_id']);
        $positions = array_map(static fn(array $p) => [
            'description' => $p['description'] ?? '', 'quantity' => (float)($p['quantity'] ?? 1),
            'unit_price' => (float)($p['unit_price'] ?? 0), 'tax_rate' => (float)($p['tax_rate'] ?? 0), 'total' => (float)($p['total'] ?? $p['total_net'] ?? 0),
        ], $this->invoiceRepo->getPositions($id));
        $row = $this->invoiceBrief($i);
        $row['total_net'] = (float)($i['total_net'] ?? 0);
        $row['total_tax'] = (float)($i['total_tax'] ?? 0);
        $row['paid_at']   = $i['paid_at'] ?? null;
        $row['notes']     = $i['notes'] ?? null;
        $row['tenant_id'] = (int)$i['tenant_id'];
        $row['tenant']    = $t ? ($t['practice_name'] ?: $t['owner_name']) : null;
        $row['tenant_email'] = $t['email'] ?? null;
        $this->json(['success' => true, 'invoice' => $row, 'positions' => $positions]);
    }

    // ── Tarife, Aktivität ──────────────────────────────────────────────────

    /** GET /api/admin/v1/plans */
    public function plans(array $params = []): void
    {
        $this->requireAuth();
        $out = [];
        foreach ($this->planRepo->all() as $p) {
            $out[] = [
                'id' => (int)$p['id'], 'name' => $p['name'] ?? '', 'slug' => $p['slug'] ?? '',
                'price_month' => isset($p['price_month']) ? (float)$p['price_month'] : null,
                'price_year' => isset($p['price_year']) ? (float)$p['price_year'] : null,
                'max_users' => isset($p['max_users']) ? (int)$p['max_users'] : null,
                'is_active' => (bool)($p['is_active'] ?? true),
                'subscribers' => $this->planRepo->countActiveSubscribers((int)$p['id']),
            ];
        }
        $this->json(['success' => true, 'items' => $out]);
    }

    /** GET /api/admin/v1/activity?page= */
    public function activity(array $params = []): void
    {
        $this->requireAuth();
        $page = max(1, (int)($_GET['page'] ?? 1));
        $r = $this->activityRepo->getPaginated($page, 30);
        $this->json(['success' => true, 'page' => $r['page'], 'has_next' => $r['has_next'], 'items' => array_map(static fn(array $a) => [
            'id' => (int)$a['id'], 'action' => $a['action'] ?? '', 'actor' => $a['actor'] ?? '', 'subject' => $a['subject'] ?? null,
            'detail' => $a['detail'] ?? null, 'created_at' => $a['created_at'] ?? null,
        ], $r['items'])]);
    }

    // ── Helfer ─────────────────────────────────────────────────────────────

    private function safeColumn(string $sql, array $args = []): mixed
    {
        try {
            return $this->db->fetchColumn($sql, $args) ?? 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function castCounts(array $rows): array
    {
        return array_map(static fn(array $r) => ['label' => (string)$r['label'], 'value' => (int)$r['value']], $rows);
    }

    private function tenantRow(array $t): array
    {
        return [
            'id' => (int)$t['id'], 'practice_name' => $t['practice_name'] ?? '', 'owner_name' => $t['owner_name'] ?? '',
            'email' => $t['email'] ?? '', 'city' => $t['city'] ?? '', 'country' => $t['country'] ?? '',
            'status' => $t['status'] ?? '', 'plan_name' => $t['plan_name'] ?? null,
            'created_at' => $t['created_at'] ?? null, 'trial_ends_at' => $t['trial_ends_at'] ?? null,
            'last_login_at' => $t['last_login_at'] ?? null, 'is_founder' => !empty($t['is_founder']),
            'grandfathered_price' => isset($t['grandfathered_price']) ? (float)$t['grandfathered_price'] : null,
            'next_billing' => $t['next_billing'] ?? null,
        ];
    }

    private function invoiceBrief(array $i): array
    {
        return [
            'id' => (int)$i['id'], 'number' => $i['invoice_number'] ?? '', 'status' => $i['status'] ?? '', 'type' => $i['type'] ?? null,
            'total' => (float)($i['total_gross'] ?? 0), 'issue_date' => $i['issue_date'] ?? null, 'due_date' => $i['due_date'] ?? null,
            'tenant' => $i['tenant_display'] ?? null, 'days_overdue' => isset($i['days_overdue']) ? (int)$i['days_overdue'] : null,
        ];
    }
}
