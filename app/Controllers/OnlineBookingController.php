<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Database;
use App\Services\DogschoolSchemaService;
use App\Services\MailService;

/**
 * OnlineBookingController
 *
 * Öffentliches Buchungs-Portal + interne Verwaltung der eingehenden
 * Anfragen. Die öffentlichen Routen haben KEINE Auth — stattdessen:
 *   - Honeypot-Feld gegen Bots
 *   - Rate-Limit per IP (max 5 Anfragen/Stunde)
 *   - IP + User-Agent loggen für spätere Spam-Auswertung
 *
 * Nach Approval durch einen Admin wird die Anfrage in einen Lead
 * konvertiert (status = approved → lead_id gesetzt).
 */
class OnlineBookingController extends Controller
{
    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        private readonly Database $db,
        private readonly DogschoolSchemaService $schema,
        private readonly MailService $mailService,
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    /* ═══════════════════════ Interne Verwaltung ═══════════════════════ */

    public function adminIndex(array $params = []): void
    {
        $this->requireFeature('dogschool_online_booking');

        $status = (string)$this->get('status', 'pending');
        $conds  = [];
        $par    = [];
        if ($status !== '' && $status !== 'all') {
            $conds[] = 'status = ?';
            $par[]   = $status;
        }
        $where = $conds ? 'WHERE ' . implode(' AND ', $conds) : '';
        $where = str_replace('status = ?', 'r.status = ?', $where);
        $rows = $this->db->safeFetchAll(
            "SELECT r.*, c.name AS course_name
               FROM `{$this->db->prefix('dogschool_booking_requests')}` r
               LEFT JOIN `{$this->db->prefix('dogschool_courses')}` c ON c.id = r.course_id
              {$where}
              ORDER BY r.status = 'pending' DESC, r.created_at DESC",
            $par
        );
        $counts = [];
        foreach ($this->db->safeFetchAll(
            "SELECT status, COUNT(*) AS n FROM `{$this->db->prefix('dogschool_booking_requests')}` GROUP BY status"
        ) as $c) {
            $counts[$c['status']] = (int)$c['n'];
        }
        $this->render('dogschool/booking/admin_index.twig', [
            'page_title' => 'Buchungsanfragen',
            'active_nav' => 'booking_admin',
            'rows'       => $rows,
            'counts'     => $counts,
            'filter_status' => $status,
            'booking_url'   => preg_replace('#/datenschutz(/|$)#', '/buchung$1', \App\Services\PrivacyLink::currentUrl()),
        ]);
    }

    public function adminUpdate(array $params = []): void
    {
        $this->requireFeature('dogschool_online_booking');
        $this->validateCsrf();

        $id     = (int)($params['id'] ?? 0);
        $status = (string)$this->post('status', 'pending');
        $allowed = ['pending','approved','declined','spam'];
        if (!in_array($status, $allowed, true)) {
            $this->redirect('/anfragen');
            return;
        }

        $this->db->safeExecute(
            "UPDATE `{$this->db->prefix('dogschool_booking_requests')}`
                SET status = ? WHERE id = ?",
            [$status, $id]
        );

        /* Bei Approval: in Lead konvertieren (falls nicht bereits geschehen) */
        if ($status === 'approved') {
            $req = $this->db->safeFetch(
                "SELECT * FROM `{$this->db->prefix('dogschool_booking_requests')}` WHERE id = ?",
                [$id]
            );
            if ($req && empty($req['lead_id'])) {
                try {
                    $leadId = (int)$this->db->insert(
                        "INSERT INTO `{$this->db->prefix('dogschool_leads')}`
                            (source, first_name, last_name, email, phone,
                             dog_name, dog_breed, dog_age_months, message,
                             interest, status)
                         VALUES ('Online-Buchung', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new')",
                        [
                            $req['first_name'], $req['last_name'], $req['email'], $req['phone'],
                            $req['dog_name'], $req['dog_breed'], $req['dog_age_months'],
                            $req['message'], $req['requested_for'],
                        ]
                    );
                    $this->db->safeExecute(
                        "UPDATE `{$this->db->prefix('dogschool_booking_requests')}`
                            SET lead_id = ? WHERE id = ?",
                        [$leadId, $id]
                    );
                } catch (\Throwable $e) {
                    error_log('[OnlineBooking convert] ' . $e->getMessage());
                }
            }
        }

        $msg = ['approved' => 'Anfrage angenommen – als Interessent übernommen.', 'declined' => 'Anfrage abgelehnt.', 'spam' => 'Als Spam markiert.', 'pending' => 'Wieder auf offen gesetzt.'][$status] ?? 'Status aktualisiert.';
        $this->flash('success', $msg);
        $back = (string)$this->post('return_status', '');
        $this->redirect('/anfragen' . (in_array($back, ['pending', 'approved', 'declined', 'spam', 'all'], true) ? '?status=' . $back : ''));
    }

    /* ═══════════════════════ Öffentliches Portal ═══════════════════════ */

    /*
     * Fester Link je Hundeschule: /buchung/{kennung} (Kennung wie im Anmeldelink).
     * app.therapano.de wird von allen geteilt → ohne Kennung ist unklar, welche Hundeschule gemeint ist.
     *  - /buchung ohne Kennung: eingeloggt → eigene /buchung/{kennung}; sonst neutraler Hinweis (nie fremde Daten).
     *  - Tiertherapie-Praxen (practice_type ≠ trainer) haben keine Buchungsanfragen (dogschool_* ist Trainer-only)
     *    → /buchung/{kennung} leitet auf ihre Online-Anmeldung /anmeldung/{kennung} weiter.
     */

    /**
     * Ermittelt die Kennung für diesen Request und stellt die DB auf die Praxis um.
     * Liefert die Kennung, '' = eingeloggt ohne Kennung im Link (alte Formulare), null = unbekannt.
     */
    private function bookingTenant(array $params): ?string
    {
        $slug = strtolower(trim((string)($params['slug'] ?? '')));
        if ($slug !== '') {
            return \App\Services\TenantSlugResolver::apply($slug) ? $slug : null;
        }
        if ($this->session->isLoggedIn()) {
            $own = \App\Services\PrivacyLink::currentSlug();
            return $own !== '' ? $own : '';
        }
        return null;
    }

    private function isTrainerTenant(): bool
    {
        try {
            $v = $this->db->safeFetchColumn(
                "SELECT `value` FROM `{$this->db->prefix('settings')}` WHERE `key` = 'practice_type'"
            );
            return strtolower(trim((string)($v ?? 'therapeut'))) === 'trainer';
        } catch (\Throwable) {
            return false;
        }
    }

    private function companyName(): string
    {
        try {
            return (string)($this->db->safeFetchColumn(
                "SELECT `value` FROM `{$this->db->prefix('settings')}` WHERE `key` = 'company_name'"
            ) ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    private function renderBookingUnknown(): void
    {
        http_response_code(200);
        $this->view->render('dogschool/booking/public_unknown.twig', [
            'page_title' => 'Buchungsanfrage',
        ]);
    }

    public function publicForm(array $params = []): void
    {
        $slug = $this->bookingTenant($params);
        if ($slug === null) {
            $this->renderBookingUnknown();
            return;
        }
        /* Ohne Kennung im Link, aber eingeloggt → auf den festen Link umleiten */
        if (($params['slug'] ?? '') === '' && $slug !== '') {
            $this->redirect('/buchung/' . $slug);
            return;
        }
        /* Tiertherapie-Praxis → ihre Online-Anmeldung (dort landen Neuanmeldungen im Eingang) */
        if (!$this->isTrainerTenant()) {
            if ($slug !== '') {
                $this->redirect('/anmeldung/' . $slug);
            } else {
                $this->renderBookingUnknown();
            }
            return;
        }

        /* Schema idempotent sicherstellen — öffentlicher Weg hat kein requireFeature */
        try { $this->schema->ensure(); } catch (\Throwable) {}

        /* Aktive Kurse anzeigen (falls vorhanden) */
        $courses = $this->db->safeFetchAll(
            "SELECT c.id, c.name, c.type, c.level, c.start_date, c.start_time, c.weekday,
                    c.duration_minutes, c.num_sessions, c.description,
                    c.max_participants, c.price_cents, c.location,
                    (SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_enrollments')}` e
                      WHERE e.course_id = c.id AND e.status = 'active') AS enrolled
               FROM `{$this->db->prefix('dogschool_courses')}` c
              WHERE c.status IN ('active','full')
                AND (c.start_date IS NULL OR c.start_date >= CURDATE())
              ORDER BY c.start_date ASC
              LIMIT 20"
        );

        /* Eingaben nach Fehler wiederherstellen; Kurs per Link vorwählbar (?kurs=ID) */
        $old = $this->session->get('booking_old', []);
        $this->session->remove('booking_old');
        $preCourse = (int)($old['course_id'] ?? $this->get('kurs', 0));
        $preFor    = (string)($old['requested_for'] ?? ($preCourse > 0 ? 'course' : ''));

        $this->view->render('dogschool/booking/public_form.twig', [
            'page_title'   => 'Buchungsanfrage',
            'courses'      => $courses,
            'old'          => is_array($old) ? $old : [],
            'pre_course'   => $preCourse,
            'pre_for'      => in_array($preFor, ['course', 'trial', 'consultation'], true) ? $preFor : 'course',
            'layout'       => 'layouts/public.twig',
            'booking_base' => '/buchung/' . $slug,
            'company_name' => $this->companyName(),
        ]);
    }

    public function publicSubmit(array $params = []): void
    {
        $slug = $this->bookingTenant($params);
        /* Unbekannte Hundeschule oder Praxis ohne Buchungsanfragen → nichts speichern */
        if ($slug === null || !$this->isTrainerTenant()) {
            $this->redirect($slug ? '/buchung/' . $slug : '/buchung');
            return;
        }
        $base = $slug !== '' ? '/buchung/' . $slug : '/buchung';

        try { $this->schema->ensure(); } catch (\Throwable) {}

        /* Honeypot — wenn das versteckte Feld ausgefüllt ist, ist es ein Bot */
        if (trim((string)$this->post('website', '')) !== '') {
            /* Bot erkennen: so tun als wäre erfolgreich, aber nichts speichern */
            $this->redirect($base . '/danke');
            return;
        }

        /* Rate-Limit per IP: max 5 / Stunde */
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip !== '') {
            $recentCount = (int)$this->db->safeFetchColumn(
                "SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_booking_requests')}`
                  WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)",
                [$ip]
            );
            if ($recentCount >= 5) {
                $this->flash('error', 'Zu viele Anfragen von dieser IP. Bitte später erneut versuchen.');
                $this->redirect($base);
                return;
            }
        }

        /* Eingaben merken, damit nach einem Fehler nichts neu getippt werden muss */
        $keep = [];
        foreach (['first_name','last_name','email','phone','dog_name','dog_breed','dog_age_months','message','requested_for','course_id'] as $k) {
            $keep[$k] = mb_substr(trim((string)$this->post($k, '')), 0, 2000);
        }
        $this->session->set('booking_old', $keep);

        /* Pflichtfelder */
        $firstName = trim((string)$this->post('first_name', ''));
        $lastName  = trim((string)$this->post('last_name', ''));
        $email     = trim((string)$this->post('email', ''));
        if ($firstName === '' || $lastName === '' || $email === '') {
            $this->flash('error', 'Name und E-Mail sind Pflichtfelder.');
            $this->redirect($base);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->flash('error', 'Bitte eine gültige E-Mail-Adresse eingeben.');
            $this->redirect($base);
            return;
        }

        /* DSGVO-Einwilligung Pflicht — Clientseitig ist die Checkbox
         * `required`, serverseitig absichern damit kein manipulierter
         * Request ohne aktive Zustimmung durchkommt. */
        if ((string)$this->post('gdpr_consent', '') !== '1') {
            $this->flash('error', 'Bitte bestätige die Datenschutzerklärung, um deine Anfrage zu senden.');
            $this->redirect($base);
            return;
        }

        /* Anliegen nur aus der festen Liste; Kurs muss buchbar sein (aktiv, nicht vorbei) */
        $requestedFor = (string)$this->post('requested_for', 'course');
        if (!in_array($requestedFor, ['course', 'trial', 'consultation'], true)) {
            $requestedFor = 'course';
        }
        $courseId = (int)$this->post('course_id', 0);
        if ($courseId > 0) {
            $ok = (int)$this->db->safeFetchColumn(
                "SELECT COUNT(*) FROM `{$this->db->prefix('dogschool_courses')}`
                  WHERE id = ? AND status IN ('active','full')
                    AND (start_date IS NULL OR start_date >= CURDATE())",
                [$courseId]
            );
            if ($ok === 0) {
                $courseId = 0;
            }
        }
        $this->session->remove('booking_old');

        $token = bin2hex(random_bytes(16));
        $this->db->safeExecute(
            "INSERT INTO `{$this->db->prefix('dogschool_booking_requests')}`
                (token, course_id, first_name, last_name, email, phone,
                 dog_name, dog_breed, dog_age_months, message, requested_for,
                 ip_address, user_agent, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')",
            [
                $token,
                $courseId ?: null,
                $firstName, $lastName, $email,
                trim((string)$this->post('phone', '')) ?: null,
                trim((string)$this->post('dog_name', '')) ?: null,
                trim((string)$this->post('dog_breed', '')) ?: null,
                ((int)$this->post('dog_age_months', 0)) ?: null,
                trim((string)$this->post('message', '')) ?: null,
                $requestedFor,
                $ip,
                substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
            ]
        );

        /* ── Eingangsbestätigung an den Anfragenden senden (tenant-type-aware).
         * Fehler beim Mail-Versand blockieren NICHT die Weiterleitung zur
         * Danke-Seite — die Anfrage ist in der DB sicher gelandet. */
        try {
            $subjectMap   = [
                'course'       => 'Kursbuchung',
                'trial'        => 'Probetraining',
                'consultation' => 'Beratungsgespräch',
            ];
            $this->mailService->sendBookingRequestConfirmation(
                $email,
                $firstName,
                trim((string)$this->post('dog_name', '')) ?: null,
                $subjectMap[$requestedFor] ?? null
            );
        } catch (\Throwable $e) {
            error_log('[OnlineBooking publicSubmit mail] ' . $e->getMessage());
        }

        $this->redirect($base . '/danke');
    }

    public function publicThanks(array $params = []): void
    {
        $slug = strtolower(trim((string)($params['slug'] ?? '')));
        $company = '';
        $base    = '';
        if ($slug !== '' && \App\Services\TenantSlugResolver::apply($slug)) {
            $company = $this->companyName();
            $base    = '/buchung/' . $slug;
        }
        $this->view->render('dogschool/booking/public_thanks.twig', [
            'page_title'   => 'Danke',
            'layout'       => 'layouts/public.twig',
            'company_name' => $company,
            'booking_base' => $base,
        ]);
    }
}
