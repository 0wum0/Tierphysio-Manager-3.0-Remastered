<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Controller;
use App\Core\Database;
use App\Core\Session;
use App\Core\Translator;
use App\Core\View;
use App\Services\ConnectService;
use App\Services\MailService;

/**
 * TheraPano Connect – Praxisseiten (/connect…, Feature `connect`) und die öffentliche
 * Freigabeseite für Tierhalter (/connect-freigabe/{token}, ohne Anmeldung).
 */
class ConnectController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Config $config,
        Translator $translator,
        private readonly Database $db,
        private readonly ConnectService $connect,
        private readonly MailService $mail
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    private function actor(): string
    {
        $u = $this->session->getUser() ?? [];
        return trim(($u['name'] ?? 'Benutzer') . ' (#' . ($u['id'] ?? '?') . ')');
    }

    private function isAdmin(): bool
    {
        return (($this->session->getUser() ?? [])['role'] ?? '') === 'admin';
    }

    private function fail(\Throwable $e, string $to): void
    {
        if (!$e instanceof \RuntimeException) {
            error_log('[Connect] ' . $e->getMessage());
        }
        $this->flash('error', $e instanceof \RuntimeException ? $e->getMessage() : 'Connect ist gerade nicht erreichbar. Bitte später erneut versuchen.');
        $this->redirect($to);
    }

    private function consentUrl(string $token): string
    {
        $base = rtrim((string)$this->config->get('app.url', ''), '/');
        if ($base === '' || str_contains($base, 'localhost')) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'app.therapano.de');
        }
        return $base . '/connect-freigabe/' . $token;
    }

    /* ── Übersicht ── */

    public function index(array $params = []): void
    {
        try {
            $me    = $this->connect->self();
            $links = $this->connect->links();
            $cases = $this->connect->cases();
        } catch (\Throwable $e) {
            error_log('[Connect] index: ' . $e->getMessage());
            $this->render('connect/index.twig', ['page_title' => 'Connect', 'unavailable' => true]);
            return;
        }
        $this->render('connect/index.twig', [
            'page_title'  => 'Connect',
            'me'          => $me,
            'links'       => $links,
            'cases'       => $cases,
            'is_admin'    => $this->isAdmin(),
            'new_code'    => $this->session->get('connect_new_code'),
            'new_consent' => $this->session->get('connect_new_consent'),
        ]);
        $this->session->set('connect_new_code', null);
        $this->session->set('connect_new_consent', null);
    }

    public function createInvite(array $params = []): void
    {
        $this->validateCsrf();
        if (!$this->isAdmin()) { $this->abort(403); }
        try {
            $code = $this->connect->createInvite($this->actor());
            $this->session->set('connect_new_code', $code);
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
        }
        $this->redirect('/connect');
    }

    public function acceptInvite(array $params = []): void
    {
        $this->validateCsrf();
        if (!$this->isAdmin()) { $this->abort(403); }
        try {
            $this->connect->acceptInvite((string)$this->post('code', ''), $this->actor());
            $this->flash('success', 'Verbindung hergestellt. Sie können jetzt Fälle mit dieser Praxis anlegen.');
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
        }
        $this->redirect('/connect');
    }

    public function endLink(array $params = []): void
    {
        $this->validateCsrf();
        if (!$this->isAdmin()) { $this->abort(403); }
        try {
            $this->connect->endLink((int)($params['id'] ?? 0), $this->actor());
            $this->flash('success', 'Verbindung beendet. Gemeinsame Fälle sind für beide Seiten gesperrt.');
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
        }
        $this->redirect('/connect');
    }

    /* ── Fälle ── */

    public function newCase(array $params = []): void
    {
        try {
            $links = array_values(array_filter($this->connect->links(), fn($l) => $l['status'] === 'active'));
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
            return;
        }
        $patients = [];
        try {
            $patients = $this->db->fetchAll(
                "SELECT p.id, p.name, p.species, o.first_name, o.last_name, o.email
                   FROM `{$this->db->prefix('patients')}` p
                   LEFT JOIN `{$this->db->prefix('owners')}` o ON o.id = p.owner_id
                  ORDER BY p.name LIMIT 2000"
            );
        } catch (\Throwable $e) {
            error_log('[Connect] patients: ' . $e->getMessage());
        }
        $this->render('connect/case_new.twig', [
            'page_title' => 'Connect – Neuer Fall',
            'links'      => $links,
            'patients'   => $patients,
            'preselect'  => (int)$this->get('patient', 0),
        ]);
    }

    public function storeCase(array $params = []): void
    {
        $this->validateCsrf();
        $patientId = (int)$this->post('patient_id', 0);
        $partner   = (int)$this->post('partner_tenant', 0);
        $patient = $patientId > 0 ? $this->db->fetch("SELECT * FROM `{$this->db->prefix('patients')}` WHERE id = ?", [$patientId]) : false;
        if (!$patient) {
            $this->flash('error', 'Bitte ein Tier auswählen.');
            $this->redirect('/connect/fall/neu');
            return;
        }
        $owner = !empty($patient['owner_id'])
            ? ($this->db->fetch("SELECT first_name, last_name, email FROM `{$this->db->prefix('owners')}` WHERE id = ?", [(int)$patient['owner_id']]) ?: [])
            : [];
        try {
            [$case, $token] = $this->connect->createCase($partner, $patient, $owner, (string)$this->post('purpose', ''), $this->actor());
        } catch (\Throwable $e) {
            $this->fail($e, '/connect/fall/neu');
            return;
        }
        $url  = $this->consentUrl($token);
        $sent = false;
        if (!empty($owner['email']) && $this->post('send_mail', '1') === '1') {
            $sent = $this->sendConsentMail($owner, (string)$patient['name'], $url, $case);
        }
        $this->session->set('connect_new_consent', ['case_id' => (int)$case['id'], 'url' => $url, 'mailed' => $sent]);
        $this->flash('success', $sent
            ? 'Fall angelegt. Der Halter hat eine E-Mail mit der Freigabe-Anfrage erhalten.'
            : 'Fall angelegt. Bitte geben Sie dem Halter den Freigabe-Link weiter.');
        $this->redirect('/connect/fall/' . (int)$case['id']);
    }

    private function sendConsentMail(array $owner, string $animal, string $url, array $case): bool
    {
        try {
            $me   = $this->connect->self()['name'];
            $name = trim(($owner['first_name'] ?? '') . ' ' . ($owner['last_name'] ?? ''));
            $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
            $body = '<p>Hallo ' . $h($name) . ',</p>'
                . '<p>' . $h($me) . ' möchte Befunde zu <strong>' . $h($animal) . '</strong> mit einer weiteren Praxis austauschen. '
                . 'Das geschieht nur, wenn Sie zustimmen. Sie können Ihre Zustimmung jederzeit über denselben Link widerrufen.</p>'
                . '<p><a href="' . $h($url) . '">Anfrage ansehen und entscheiden</a></p>'
                . '<p style="color:#666;font-size:12px">Der Link ist 30 Tage gültig. Wenn Sie diese Anfrage nicht erwartet haben, ignorieren Sie diese E-Mail.</p>';
            return $this->mail->sendRaw((string)$owner['email'], $name, 'Freigabe-Anfrage für ' . $animal, $body);
        } catch (\Throwable $e) {
            error_log('[Connect] Freigabe-Mail: ' . $e->getMessage());
            return false;
        }
    }

    public function showCase(array $params = []): void
    {
        $id = (int)($params['id'] ?? 0);
        try {
            $case = $this->connect->caseView($id);
            $docs = $this->connect->documents($id);
            $log  = $this->connect->auditForCase($id);
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
            return;
        }
        $new = $this->session->get('connect_new_consent');
        $this->render('connect/case_show.twig', [
            'page_title' => 'Connect – Fall',
            'case'       => $case,
            'docs'       => $docs,
            'log'        => $log,
            'consent_url'=> ($new && (int)$new['case_id'] === $id) ? $new : null,
        ]);
        if ($new && (int)$new['case_id'] === $id) {
            $this->session->set('connect_new_consent', null);
        }
    }

    public function upload(array $params = []): void
    {
        $this->validateCsrf();
        $id = (int)($params['id'] ?? 0);
        try {
            $this->connect->upload($id, $_FILES['file'] ?? [], (string)$this->post('title', ''), $this->actor());
            $this->flash('success', 'Befund geteilt.');
        } catch (\Throwable $e) {
            $this->fail($e, '/connect/fall/' . $id);
        }
        $this->redirect('/connect/fall/' . $id);
    }

    public function download(array $params = []): void
    {
        $id = (int)($params['id'] ?? 0);
        try {
            [$path, $name] = $this->connect->download($id, (int)($params['doc'] ?? 0), $this->actor());
        } catch (\Throwable $e) {
            $this->fail($e, '/connect/fall/' . $id);
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: ' . ($this->get('inline') ? 'inline' : 'attachment') . '; filename="' . addcslashes($name, '"\\') . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        readfile($path);
        exit;
    }

    public function reissue(array $params = []): void
    {
        $this->validateCsrf();
        $id = (int)($params['id'] ?? 0);
        try {
            $token = $this->connect->reissueConsent($id, $this->actor());
            $this->session->set('connect_new_consent', ['case_id' => $id, 'url' => $this->consentUrl($token), 'mailed' => false]);
            $this->flash('success', 'Neuer Freigabe-Link erstellt. Der bisherige Link ist ungültig.');
        } catch (\Throwable $e) {
            $this->fail($e, '/connect/fall/' . $id);
        }
        $this->redirect('/connect/fall/' . $id);
    }

    public function close(array $params = []): void
    {
        $this->validateCsrf();
        $id = (int)($params['id'] ?? 0);
        try {
            $this->connect->closeCase($id, $this->actor());
            $this->flash('success', 'Fall abgeschlossen. Der Austausch ist für beide Praxen beendet.');
        } catch (\Throwable $e) {
            $this->fail($e, '/connect');
        }
        $this->redirect('/connect/fall/' . $id);
    }

    /* ── Öffentlich: Tierhalter ── */

    public function ownerShow(array $params = []): void
    {
        $token = (string)($params['token'] ?? '');
        $row = null;
        try {
            $row = $this->connect->consentByToken($token);
        } catch (\Throwable $e) {
            error_log('[Connect] consent show: ' . $e->getMessage());
        }
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $this->render('connect/owner_consent.twig', [
            'row'     => $row,
            'token'   => $token,
            'expired' => $row && $row['consent_status'] === 'pending' && strtotime((string)$row['expires_at']) < time(),
            'done'    => $this->session->get('connect_owner_done'),
        ]);
        $this->session->set('connect_owner_done', null);
    }

    public function ownerDecide(array $params = []): void
    {
        $this->validateCsrf();
        $token = (string)($params['token'] ?? '');
        $decision = (string)$this->post('decision', '');
        if ($decision === 'grant' && $this->post('confirm') !== '1') {
            $this->session->set('connect_owner_done', ['error' => 'Bitte bestätigen Sie, dass Sie die Informationen gelesen haben.']);
            $this->redirect('/connect-freigabe/' . $token);
            return;
        }
        try {
            $this->connect->ownerDecision($token, $decision, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
            $msg = ['grant' => 'Vielen Dank – Ihre Freigabe ist erteilt.', 'decline' => 'Sie haben die Anfrage abgelehnt. Es werden keine Daten geteilt.',
                    'revoke' => 'Ihre Freigabe ist widerrufen. Ab sofort werden keine Daten mehr geteilt.'][$decision] ?? 'Gespeichert.';
            $this->session->set('connect_owner_done', ['ok' => $msg]);
        } catch (\Throwable $e) {
            $this->session->set('connect_owner_done', ['error' => $e instanceof \RuntimeException ? $e->getMessage() : 'Gerade nicht möglich. Bitte später erneut versuchen.']);
        }
        $this->redirect('/connect-freigabe/' . $token);
    }
}
