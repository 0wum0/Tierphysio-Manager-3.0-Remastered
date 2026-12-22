<?php

declare(strict_types=1);

namespace Saas\Controllers;

use Saas\Core\Controller;
use Saas\Core\View;
use Saas\Core\Session;
use Saas\Core\Database;
use Saas\Repositories\NotificationRepository;

class FeedbackController extends Controller
{
    public function __construct(
        View                       $view,
        Session                    $session,
        private Database           $db,
        private NotificationRepository $notifRepo,
        private \Saas\Services\PushAdminNotificationService $pushAdmin,
        private \Saas\Services\MailService $mail
    ) {
        parent::__construct($view, $session);
    }

    /**
     * Ankündigungen (type='broadcast', 📢 Massen-Nachricht) erscheinen im Admin erst,
     * wenn die Praxis darauf geantwortet hat. Erwartet Alias `f` für die Tabelle feedback.
     */
    public const VISIBLE_SQL = "(COALESCE(f.type, '') <> 'broadcast' OR EXISTS (SELECT 1 FROM feedback_replies vr WHERE vr.feedback_id = f.id AND vr.sender_type = 'tenant'))";

    public function index(array $params = []): void
    {
        $this->requireAuth();

        $filter   = $_GET['filter'] ?? 'all';
        $category = $_GET['category'] ?? '';
        $q        = trim((string)($_GET['q'] ?? ''));
        $page     = max(1, (int)($_GET['page'] ?? 1));
        $perPage  = 40;
        $offset   = ($page - 1) * $perPage;

        $where  = [self::VISIBLE_SQL];
        $bind   = [];
        $unreadExpr = "(f.is_read = 0 OR EXISTS (SELECT 1 FROM feedback_replies ur WHERE ur.feedback_id = f.id AND ur.sender_type = 'tenant' AND ur.is_read = 0))";

        if ($filter === 'unread') {
            $where[] = $unreadExpr;
        } elseif ($filter === 'open') {
            $where[] = "COALESCE(f.status, 'open') IN ('open', 'in_progress')";
        } elseif ($filter === 'done') {
            $where[] = "f.status IN ('resolved', 'closed')";
        }
        if ($category && in_array($category, ['bug', 'feature', 'praise', 'other'], true)) {
            $where[] = 'f.category = ?';
            $bind[]  = $category;
        }
        if ($q !== '') {
            $where[] = '(t.practice_name LIKE ? OR f.tenant_name LIKE ? OR f.email LIKE ? OR f.message LIKE ? OR f.subject LIKE ?)';
            $like = '%' . $q . '%';
            array_push($bind, $like, $like, $like, $like, $like);
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM feedback f LEFT JOIN tenants t ON t.id = f.tenant_id {$whereSQL}", $bind
        );

        /* Messenger-Liste: letzte Nachricht des Verlaufs, Zeitpunkt, ungelesene Praxis-Nachrichten */
        $items = $this->db->fetchAll(
            "SELECT f.*, t.practice_name, t.status AS tenant_status,
                    lr.message AS last_message, lr.sender_type AS last_sender, lr.created_at AS last_reply_at,
                    lr.attachment_flag AS last_has_attachment,
                    (SELECT COUNT(*) FROM feedback_replies ur WHERE ur.feedback_id = f.id AND ur.sender_type = 'tenant' AND ur.is_read = 0)
                        + (CASE WHEN f.is_read = 0 THEN 1 ELSE 0 END) AS unread_count
             FROM feedback f
             LEFT JOIN tenants t ON t.id = f.tenant_id
             LEFT JOIN (
                 SELECT r.feedback_id, r.message, r.sender_type, r.created_at, 0 AS attachment_flag
                 FROM feedback_replies r
                 JOIN (SELECT feedback_id, MAX(id) AS max_id FROM feedback_replies GROUP BY feedback_id) m ON m.max_id = r.id
             ) lr ON lr.feedback_id = f.id
             {$whereSQL}
             ORDER BY COALESCE(lr.created_at, f.created_at) DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $bind
        );

        $vis = self::VISIBLE_SQL;
        $unreadCount = (int)$this->db->fetchColumn("SELECT COUNT(*) FROM feedback f WHERE {$unreadExpr} AND {$vis}");

        $stats = [
            'total'  => (int)$this->db->fetchColumn("SELECT COUNT(*) FROM feedback f WHERE {$vis}"),
            'unread' => $unreadCount,
            'open'   => (int)$this->db->fetchColumn("SELECT COUNT(*) FROM feedback f WHERE COALESCE(f.status, 'open') IN ('open', 'in_progress') AND {$vis}"),
        ];

        $this->render('admin/feedback/index.twig', [
            'items'        => $items,
            'stats'        => $stats,
            'filter'       => $filter,
            'category'     => $category,
            'q'            => $q,
            'page'         => $page,
            'per_page'     => $perPage,
            'total'        => $total,
            'total_pages'  => (int)ceil($total / $perPage),
            'page_title'   => 'Feedback',
        ]);
    }

    /**
     * Support-Statistik: Eingang, Erledigung, offene Tickets im Verlauf, Status je Art,
     * Störungen je Praxis, offene nach Priorität, Plattform, Reaktions-/Lösungszeiten.
     * Zeitraum per ?range=30|90|365|all (Standard 90).
     */
    public function stats(array $params = []): void
    {
        $this->requireAuth();
        $range  = in_array($_GET['range'] ?? '90', ['30', '90', '365', 'all'], true) ? ($_GET['range'] ?? '90') : '90';
        $vis    = self::VISIBLE_SQL;
        $typeSql = "COALESCE(NULLIF(f.type, ''), NULLIF(f.category, ''), 'other')";

        $firstTs = $this->db->fetchColumn("SELECT MIN(f.created_at) FROM feedback f WHERE {$vis}");
        $now     = new \DateTimeImmutable('now');
        $from    = match ($range) {
            '30'    => $now->modify('-30 days'),
            '365'   => $now->modify('-365 days'),
            'all'   => $firstTs ? new \DateTimeImmutable((string)$firstTs) : $now->modify('-30 days'),
            default => $now->modify('-90 days'),
        };
        $fromSql = $from->format('Y-m-d 00:00:00');
        $monthly = $range === '365' || ($range === 'all' && $from < $now->modify('-120 days'));

        $rows = $this->db->fetchAll(
            "SELECT f.id, f.created_at, f.resolved_at, COALESCE(f.status, 'open') AS status,
                    COALESCE(f.priority, 'normal') AS priority, {$typeSql} AS t,
                    COALESCE(NULLIF(f.platform, ''), 'web') AS platform,
                    COALESCE(t.practice_name, f.tenant_name, 'Unbekannt') AS practice,
                    (SELECT MIN(r.created_at) FROM feedback_replies r WHERE r.feedback_id = f.id AND r.sender_type = 'admin') AS first_reply
             FROM feedback f LEFT JOIN tenants t ON t.id = f.tenant_id
             WHERE {$vis}"
        );

        $isDone = fn(array $r) => in_array($r['status'], ['resolved', 'closed'], true);
        $doneAt = function (array $r) use ($isDone): ?string {
            return $isDone($r) ? ($r['resolved_at'] ?: null) : null;
        };

        /* ── Zeitachse (Wochen bzw. Monate) ── */
        $buckets = [];
        $cursor  = $monthly ? $from->modify('first day of this month')->setTime(0, 0) : $from->modify('monday this week')->setTime(0, 0);
        while ($cursor <= $now) {
            $next = $monthly ? $cursor->modify('+1 month') : $cursor->modify('+1 week');
            $buckets[] = [
                'label' => $monthly ? $this->monthLabel($cursor) : 'KW ' . $cursor->format('W') . ' (' . $cursor->format('d.m.') . ')',
                'start' => $cursor->format('Y-m-d H:i:s'),
                'end'   => $next->format('Y-m-d H:i:s'),
                'in' => 0, 'bugs' => 0, 'done' => 0, 'open_end' => 0,
            ];
            $cursor = $next;
        }

        $kpi = ['reported' => 0, 'bugs' => 0, 'done_period' => 0, 'open' => 0, 'in_progress' => 0, 'done' => 0,
                'bugs_open' => 0, 'critical_open' => 0];
        $byType = []; $byPractice = []; $prioOpen = ['critical' => 0, 'high' => 0, 'normal' => 0, 'low' => 0];
        $platform = []; $resolveHours = []; $replyHours = [];

        foreach ($rows as $r) {
            $created = (string)$r['created_at'];
            $done    = $doneAt($r);
            $inPeriod = $created >= $fromSql;
            $st = $isDone($r) ? 'done' : ($r['status'] === 'in_progress' ? 'in_progress' : 'open');

            /* Aktueller Stand (unabhängig vom Zeitraum) */
            $kpi[$st]++;
            if ($st !== 'done') {
                $prioOpen[$r['priority']] = ($prioOpen[$r['priority']] ?? 0) + 1;
                if ($r['t'] === 'bug') { $kpi['bugs_open']++; }
                if ($r['priority'] === 'critical') { $kpi['critical_open']++; }
            }

            foreach ($buckets as &$b) {
                if ($created >= $b['start'] && $created < $b['end']) {
                    $b['in']++;
                    if ($r['t'] === 'bug') { $b['bugs']++; }
                }
                if ($done && $done >= $b['start'] && $done < $b['end']) { $b['done']++; }
                $endCut = min($b['end'], $now->format('Y-m-d H:i:s'));
                if ($created < $endCut && (!$done || $done >= $endCut) && !($isDone($r) && !$done)) { $b['open_end']++; }
            }
            unset($b);

            if ($done && $done >= $fromSql) { $kpi['done_period']++; }
            if (!$inPeriod) { continue; }

            $kpi['reported']++;
            if ($r['t'] === 'bug') {
                $kpi['bugs']++;
                $byPractice[$r['practice']] ??= ['open' => 0, 'in_progress' => 0, 'done' => 0];
                $byPractice[$r['practice']][$st]++;
            }
            $byType[$r['t']] ??= ['open' => 0, 'in_progress' => 0, 'done' => 0];
            $byType[$r['t']][$st]++;
            $platform[$r['platform']] = ($platform[$r['platform']] ?? 0) + 1;
            if ($done) { $resolveHours[] = max(0, (strtotime($done) - strtotime($created)) / 3600); }
            if ($r['first_reply']) { $replyHours[] = max(0, (strtotime((string)$r['first_reply']) - strtotime($created)) / 3600); }
        }

        $median = function (array $v): ?float {
            if (!$v) { return null; }
            sort($v); $n = count($v); $m = intdiv($n, 2);
            return $n % 2 ? $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
        };

        $typeLabels = ['bug' => 'Fehler / Störung', 'support' => 'Hilfe', 'question' => 'Frage', 'feature' => 'Wunsch',
                       'praise' => 'Lob', 'other' => 'Sonstiges', 'broadcast' => 'Antwort auf Neuigkeit', 'direct' => 'Nachricht vom Support'];
        uasort($byType, fn($a, $b) => array_sum($b) <=> array_sum($a));
        uasort($byPractice, fn($a, $b) => array_sum($b) <=> array_sum($a));
        $byPractice = array_slice($byPractice, 0, 8, true);
        arsort($platform);
        $platLabels = ['web' => 'Web', 'android' => 'Android', 'ios' => 'iOS'];

        $this->render('admin/feedback/stats.twig', [
            'page_title'  => 'Support-Statistik',
            'range'       => $range,
            'from'        => $from->format('d.m.Y'),
            'monthly'     => $monthly,
            'kpi'         => $kpi + [
                'resolve_median_h' => $median($resolveHours),
                'reply_median_h'   => $median($replyHours),
                'resolve_count'    => count($resolveHours),
                'reply_count'      => count($replyHours),
                'total_all'        => count($rows),
            ],
            'timeline' => [
                'labels'   => array_column($buckets, 'label'),
                'in'       => array_column($buckets, 'in'),
                'bugs'     => array_column($buckets, 'bugs'),
                'done'     => array_column($buckets, 'done'),
                'open_end' => array_column($buckets, 'open_end'),
            ],
            'by_type' => array_map(fn($k, $v) => ['key' => $k, 'label' => $typeLabels[$k] ?? $k] + $v + ['total' => array_sum($v)], array_keys($byType), $byType),
            'by_practice' => array_map(fn($k, $v) => ['label' => $k] + $v + ['total' => array_sum($v)], array_keys($byPractice), $byPractice),
            'prio_open' => $prioOpen,
            'platform'  => array_map(fn($k, $v) => ['label' => $platLabels[$k] ?? ucfirst((string)$k), 'count' => $v], array_keys($platform), $platform),
        ]);
    }

    private function monthLabel(\DateTimeImmutable $d): string
    {
        $m = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
        return $m[(int)$d->format('n') - 1] . ' ' . $d->format('Y');
    }

    public function show(array $params = []): void
    {
        $this->requireAuth();
        $id   = (int)($params['id'] ?? 0);
        try {
            /* inkl. Tarif + Tenant-Kennung für "Für Claude kopieren" */
            $item = $this->db->fetch(
                "SELECT f.*, t.practice_name, t.status AS tenant_status, t.email AS tenant_email,
                        t.tid AS tenant_tid, p.name AS plan_name, p.slug AS plan_slug
                 FROM feedback f
                 LEFT JOIN tenants t ON t.id = f.tenant_id
                 LEFT JOIN plans p ON p.id = t.plan_id
                 WHERE f.id = ?",
                [$id]
            );
        } catch (\Throwable) {
            $item = $this->db->fetch(
                "SELECT f.*, t.practice_name, t.status AS tenant_status, t.email AS tenant_email
                 FROM feedback f
                 LEFT JOIN tenants t ON t.id = f.tenant_id
                 WHERE f.id = ?",
                [$id]
            );
        }
        if (!$item) {
            $this->session->flash('error', 'Feedback nicht gefunden.');
            $this->redirect('/admin/feedback');
        }

        // Mark as read
        if (!$item['is_read']) {
            $this->db->execute(
                "UPDATE feedback SET is_read = 1, read_at = NOW() WHERE id = ?", [$id]
            );
            $item['is_read'] = 1;
        }
        // Praxis-Nachrichten im Verlauf gelten damit als gelesen (Anzeige „Gelesen“ in der Praxis-App)
        $this->db->execute("UPDATE feedback_replies SET is_read = 1, read_at = NOW() WHERE feedback_id = ? AND sender_type = 'tenant' AND is_read = 0", [$id]);

        $replies = $this->db->fetchAll(
            "SELECT * FROM feedback_replies WHERE feedback_id = ? ORDER BY created_at ASC",
            [$id]
        );

        /* Verlauf als Blasen: mehrere Dateien direkt hintereinander (ohne Text) = eine Blase mit Galerie */
        $isImg = static fn(string $p): bool => in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        $msgs = [[
            'from' => ($item['type'] ?? '') === 'direct' ? 'admin' : 'tenant', 'name' => ($item['type'] ?? '') === 'direct' ? 'TheraPano Support' : '',
            'message' => (string)$item['message'], 'at' => (string)$item['created_at'], 'read' => null,
            'atts' => !empty($item['attachment_path'])
                ? [['url' => '/admin/feedback/' . $id . '/anhang', 'name' => 'Anhang', 'image' => $isImg((string)$item['attachment_path'])]] : [],
        ]];
        foreach ($replies as $r) {
            $ap = (string)($r['attachment_path'] ?? '');
            $msgs[] = [
                'from' => $r['sender_type'] === 'admin' ? 'admin' : 'tenant', 'name' => (string)($r['sender_name'] ?? ''),
                'message' => (string)$r['message'], 'at' => (string)$r['created_at'], 'read' => (int)($r['is_read'] ?? 0),
                'atts' => $ap !== '' ? [['url' => '/admin/feedback-file/' . (int)$r['id'], 'name' => (string)($r['attachment_name'] ?: basename($ap)), 'image' => $isImg($ap)]] : [],
            ];
        }

        $this->render('admin/feedback/show.twig', [
            'item'       => $item,
            'replies'    => $replies,
            'bubbles'    => self::groupMessages($msgs),
            'page_title' => 'Feedback #' . $id,
        ]);
    }

    /**
     * GET /admin/feedback/{id}/anhang
     *
     * Liefert den Feedback-Anhang direkt aus dem SaaS-Admin aus, ohne dass der
     * Admin in der Praxis-App (app.therapano.de) als Mitarbeiter des jeweiligen
     * Tenants eingeloggt sein muss. Vorher verlinkte show.twig direkt auf
     * https://app.therapano.de/{attachment_path} — diese Route dort verlangt
     * ['auth'] (Praxis-Mitarbeiter-Session), die ein SaaS-Admin i.d.R. nicht hat.
     * saas-platform liegt auf demselben Server als Sibling-Ordner des Haupt-Repos
     * und kann daher direkt (Dateisystem, kein HTTP) auf storage/feedback/
     * zugreifen — analog zum Muster in TenantHealthService::checkStorage().
     */
    public function attachment(array $params = []): void
    {
        $this->requireAuth();

        $id   = (int)($params['id'] ?? 0);
        $item = $this->db->fetch("SELECT attachment_path FROM feedback WHERE id = ?", [$id]);

        if (!$item || empty($item['attachment_path'])) {
            http_response_code(404);
            echo 'Kein Anhang vorhanden.';
            return;
        }

        /* attachment_path ist serverseitig erzeugt (FeedbackController::handleAttachment()
         * im Hauptrepo, Format 'storage/feedback/feedback_<hex>.<ext>') — trotzdem defensiv
         * per basename() + Containment-Check behandeln, nie dem gespeicherten Pfad blind
         * vertrauen. */
        $file = basename((string)$item['attachment_path']);
        if ($file === '') {
            http_response_code(404);
            echo 'Kein Anhang vorhanden.';
            return;
        }

        $base = defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 3) . '/storage';
        $dir  = $base . '/feedback';
        $path = realpath($dir . '/' . $file);

        if ($path === false || !str_starts_with($path, realpath($dir) . DIRECTORY_SEPARATOR)) {
            http_response_code(404);
            echo 'Datei nicht gefunden.';
            return;
        }

        $mime = mime_content_type($path) ?: 'application/octet-stream';
        self::sendFeedbackFile($path, $mime, $file, true);
    }

    public function reply(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $id      = (int)($params['id'] ?? 0);
        $message = trim($_POST['reply_message'] ?? '');

        /* Optionaler Anhang (Bild/PDF) aus dem Messenger-Eingabefeld */
        $att = null;
        try {
            $att = $this->saveUpload('reply_file');
        } catch (\RuntimeException $e) {
            $this->session->flash('error', $e->getMessage());
            $this->redirect('/admin/feedback/' . $id);
            return;
        }
        if ($att !== null && !$this->ensureReplyAttachmentColumns()) {
            $att = null;
        }

        if (($message === '' && $att === null) || $id === 0) {
            $this->session->flash('error', 'Nachricht darf nicht leer sein.');
            $this->redirect('/admin/feedback/' . $id);
            return;
        }

        $this->storeAdminReply($id, $message, $att);

        $this->session->flash('success', 'Antwort gesendet. ' . $this->lastDelivery['summary']);
        $this->redirect('/admin/feedback/' . $id);
    }

    /**
     * Speichert eine Admin-Antwort und löst Benachrichtigungen aus
     * (SaaS-Notification, Push an den Praxis-Nutzer, E-Mail an die Praxis).
     * Gemeinsam genutzt von der Detailseite und der Support-Bubble.
     */
    /** Ergebnis der letzten Benachrichtigung an die Praxis (für Anzeige im Admin). @var array{mail:string,push:string,summary:string} */
    private array $lastDelivery = ['mail' => '', 'push' => '', 'summary' => ''];

    private function storeAdminReply(int $id, string $message, ?array $att = null, bool $notify = true, string $mailText = ''): string
    {
        $this->lastDelivery = ['mail' => 'nicht versucht', 'push' => 'nicht versucht', 'summary' => ''];
        $adminName = (string)$this->session->get('saas_user', 'TheraPano Support');

        if ($att !== null && $this->ensureReplyAttachmentColumns()) {
            $this->db->execute(
                "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message, attachment_path, attachment_name, attachment_mime, attachment_size)
                 VALUES (?, 'admin', ?, ?, ?, ?, ?, ?)",
                [$id, $adminName, $message, $att['path'], $att['name'], $att['mime'], $att['size']]
            );
        } else {
            $this->db->execute(
                "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message) VALUES (?, 'admin', ?, ?)",
                [$id, $adminName, $message]
            );
        }

        $this->db->execute(
            "UPDATE feedback SET unread_replies = 1, is_read = 1, status = IF(status = 'open', 'in_progress', status) WHERE id = ?",
            [$id]
        );

        /* Mehrere Dateien auf einmal: nur die letzte Teil-Nachricht benachrichtigt die Praxis (eine Mail statt einer pro Bild) */
        if (!$notify) {
            $this->lastDelivery['summary'] = 'Teil einer Mehrfach-Sendung – Benachrichtigung folgt mit der letzten Datei.';
            return $adminName;
        }

        // Create SaaS notification
        try {
            $fb = $this->db->fetch("SELECT tenant_id, tenant_name, user_id, subject FROM feedback WHERE id = ?", [$id]);
            $this->notifRepo->create(
                'feedback',
                'Support-Antwort gesendet',
                ($fb['tenant_name'] ?? 'Praxis') . ': Antwort auf Feedback #' . $id,
                ['feedback_id' => $id]
            );

            // Push an den Praxis-Nutzer, der das Feedback eingereicht hat
            if (!empty($fb['tenant_id']) && !empty($fb['user_id'])) {
                $tenant = $this->db->fetch(
                    "SELECT db_name FROM tenants WHERE id = ?",
                    [(int)$fb['tenant_id']]
                );
                if (!empty($tenant['db_name'])) {
                    // Legacy-Zeilen speichern db_name ohne abschließenden Unterstrich —
                    // normalisieren, sonst stimmt crc32(prefix) nicht mit dem Browser-JWT überein
                    $prefix = rtrim((string)$tenant['db_name'], '_') . '_';
                    $queued = $this->pushAdmin->notifyTenantUser(
                        $prefix,
                        (int)$fb['user_id'],
                        'feedback_reply',
                        'Antwort auf dein Feedback',
                        'Support hat auf "' . mb_substr((string)($fb['subject'] ?: 'dein Feedback'), 0, 80) . '" geantwortet.',
                        ['screen' => 'feedback', 'feedback_id' => $id]
                    );
                    $this->lastDelivery['push'] = $queued
                        ? 'abgeschickt'
                        : ($this->pushAdmin->isEnabled() ? 'nicht möglich' : 'nicht aktiv (kein Push-Server)');
                } else {
                    $this->lastDelivery['push'] = 'Praxis nicht gefunden';
                }
            } else {
                $this->lastDelivery['push'] = 'kein Empfänger (Anfrage ohne Nutzer)';
            }
        } catch (\Throwable) {}

        // E-Mail an die Praxis: Anfrage wurde beantwortet
        try {
            $mf = $this->db->fetch(
                "SELECT f.email, f.tenant_name, f.subject, t.email AS tenant_email
                 FROM feedback f LEFT JOIN tenants t ON t.id = f.tenant_id WHERE f.id = ?",
                [$id]
            );
            $to = trim((string)(($mf['email'] ?? '') ?: ($mf['tenant_email'] ?? '')));
            if ($mf && $to !== '') {
                $mailBody = $message !== '' ? $message : ($mailText !== '' ? $mailText : ($att !== null ? '(Datei: ' . ($att['name'] ?? 'Anhang') . ')' : ''));
                $sent = $this->mail->sendSupportReplied($to, (string)($mf['tenant_name'] ?? ''), (string)($mf['subject'] ?? ''), $mailBody, (string)$adminName);
                $this->lastDelivery['mail'] = $sent ? 'gesendet an ' . $to : 'NICHT gesendet: ' . ($this->mail->getLastError() ?: 'unbekannter Fehler');
            } else {
                $this->lastDelivery['mail'] = 'NICHT gesendet: keine E-Mail-Adresse der Praxis hinterlegt';
            }
        } catch (\Throwable $e) {
            error_log('[FeedbackController::reply] customer mail: ' . $e->getMessage());
            $this->lastDelivery['mail'] = 'NICHT gesendet: ' . mb_substr($e->getMessage(), 0, 120);
        }

        $pushNote = str_contains($this->lastDelivery['push'], 'nicht aktiv') ? '' : ' · Push: ' . $this->lastDelivery['push'];
        $this->lastDelivery['summary'] = 'E-Mail: ' . $this->lastDelivery['mail'] . $pushNote
            . ' · In der Praxis-App erscheint die Antwort innerhalb weniger Sekunden, solange die Seite offen ist.';
        return $adminName;
    }

    // ── Support-Bubble (JSON) ──────────────────────────────────────────────

    private const UPLOAD_MAX = 10485760; // 10 MB
    private const UPLOAD_TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'text/plain' => 'txt', 'text/csv' => 'csv', 'application/zip' => 'zip',
    ];

    /** Legt die Anhang-Spalten an, falls Migration 074 noch nicht lief. */
    /** Sitzungssperre lösen — nur in lesenden Endpunkten, die die Sitzung danach nicht mehr schreiben. */
    private function releaseSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function ensureReplyAttachmentColumns(): bool
    {
        static $ok = null;
        if ($ok !== null) { return $ok; }
        try {
            if (!empty($_SESSION['_fb_att_cols'])) { return $ok = true; }
            /* SHOW COLUMNS statt information_schema — Letzteres ist bei vielen Praxis-Tabellen in derselben DB sehr langsam */
            $has = (bool)$this->db->fetch("SHOW COLUMNS FROM feedback_replies LIKE 'attachment_path'");
            if (!$has) {
                foreach (['attachment_path VARCHAR(255) DEFAULT NULL', 'attachment_name VARCHAR(255) DEFAULT NULL',
                          'attachment_mime VARCHAR(100) DEFAULT NULL', 'attachment_size INT UNSIGNED DEFAULT NULL'] as $col) {
                    $this->db->execute("ALTER TABLE feedback_replies ADD COLUMN {$col}");
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION['_fb_att_cols'] = 1; }
            return $ok = true;
        } catch (\Throwable $e) {
            error_log('[FeedbackController] attachment columns: ' . $e->getMessage());
            return $ok = false;
        }
    }

    /** Speichert den Upload `file` (Bild/Dokument). null = kein Upload; wirft bei ungültiger Datei. */
    private function saveUpload(string $field = 'file'): ?array
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return null; }
        if ($f['error'] !== UPLOAD_ERR_OK) { throw new \RuntimeException('Upload fehlgeschlagen. Bitte erneut versuchen.'); }
        if ($f['size'] > self::UPLOAD_MAX) { throw new \RuntimeException('Datei zu groß (max. 10 MB).'); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
        if (!isset(self::UPLOAD_TYPES[$mime])) { throw new \RuntimeException('Dateityp nicht erlaubt. Erlaubt: Bilder, PDF, Word, Excel, PowerPoint, Text, CSV, ZIP.'); }
        $dir = (defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 3) . '/storage') . '/feedback';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { throw new \RuntimeException('Speicherort nicht beschreibbar.'); }
        $name = 'feedback_' . bin2hex(random_bytes(12)) . '.' . self::UPLOAD_TYPES[$mime];
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { throw new \RuntimeException('Datei konnte nicht gespeichert werden.'); }
        $orig = preg_replace('/[^\p{L}\p{N}\s._()\-]/u', '_', basename((string)$f['name'])) ?: $name;
        return ['path' => 'storage/feedback/' . $name, 'name' => mb_substr($orig, 0, 200), 'mime' => $mime, 'size' => (int)$f['size']];
    }

    private function attachmentOut(?string $path, ?string $name, ?string $mime, $size, string $url): ?array
    {
        if (!$path) { return null; }
        $mime = $mime ?: (mime_content_type((string)$path) ?: '');
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return [
            'url'   => $url,
            'name'  => $name ?: basename($path),
            'mime'  => $mime,
            'size'  => $size !== null ? (int)$size : null,
            'image' => in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true),
            'ext'   => $ext,
        ];
    }

    /**
     * Fasst Nachrichten zusammen, die nur aus einer Datei bestehen und innerhalb von 5 Minuten
     * direkt auf eine Nachricht derselben Seite folgen (so werden mehrere Bilder in einer Blase gezeigt).
     * Eingabe/Ausgabe: ['from','name','message','at','read','atts'=>[...]]
     */
    public static function groupMessages(array $msgs): array
    {
        $out = [];
        foreach ($msgs as $m) {
            $n = count($out);
            if ($n > 0) {
                $prev = $out[$n - 1];
                $gap  = abs((strtotime((string)$m['at']) ?: 0) - (strtotime((string)$prev['at']) ?: 0));
                if ($prev['from'] === $m['from'] && trim((string)$m['message']) === '' && !empty($m['atts']) && $gap <= 300) {
                    $out[$n - 1]['atts'] = array_merge($prev['atts'], $m['atts']);
                    $out[$n - 1]['at']   = $m['at'];
                    if ($m['read'] !== null) { $out[$n - 1]['read'] = $m['read']; }
                    continue;
                }
            }
            $out[] = $m;
        }
        return $out;
    }

    /** GET /api/admin/support/threads — Liste der letzten Konversationen */
    public function apiThreads(array $params = []): void
    {
        $this->requireAuth();
        $hasAtt = $this->ensureReplyAttachmentColumns();
        $this->releaseSession();
        /* Letzte Antwort je offener Anfrage einmal gesammelt ermitteln (statt 4 Unterabfragen pro Zeile) */
        $attSel = $hasAtt ? ', lr.attachment_name AS last_att' : ', NULL AS last_att';
        $rows = $this->db->fetchAll(
            "SELECT f.id, f.tenant_id, f.tenant_name, tn.status AS tenant_status, f.subject, f.message, f.status, f.is_read, f.priority, f.type, f.user_name, f.created_at, f.attachment_path,
                    COALESCE(lr.created_at, f.created_at) AS last_at,
                    lr.sender_type AS last_sender,
                    lr.message AS last_message
                    {$attSel}
             FROM feedback f
             LEFT JOIN tenants tn ON tn.id = f.tenant_id
             LEFT JOIN (
                 SELECT r.feedback_id, MAX(r.id) AS last_id
                 FROM feedback_replies r
                 JOIN feedback fo ON fo.id = r.feedback_id AND fo.status IN ('open','in_progress')
                 GROUP BY r.feedback_id
             ) a ON a.feedback_id = f.id
             LEFT JOIN feedback_replies lr ON lr.id = a.last_id
             WHERE f.status IN ('open','in_progress') AND " . self::VISIBLE_SQL . "
             ORDER BY last_at DESC
             LIMIT 30"
        );
        $items = [];
        foreach ($rows as $r) {
            $lastIsTenant = ($r['last_sender'] ?? 'tenant') !== 'admin';
            $text = trim(html_entity_decode((string)($r['last_message'] ?? $r['message']), ENT_QUOTES, 'UTF-8'));
            if ($text === '' && !empty($r['last_att'])) { $text = '📎 ' . $r['last_att']; }
            if ($text === '' && $r['last_sender'] === null && !empty($r['attachment_path'])) { $text = '📎 Anhang'; }
            $items[] = [
                'id'          => (int)$r['id'],
                'tenant_id'   => $r['tenant_id'] ? (int)$r['tenant_id'] : null,
                'tenant'      => (string)($r['tenant_name'] ?: 'Unbekannte Praxis'),
                'tenant_status' => (string)($r['tenant_status'] ?? ''),
                'subject'     => (string)($r['subject'] ?? ''),
                'preview'     => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags($text)) ?? ''), 0, 110),
                'status'      => (string)$r['status'],
                'priority'    => (string)($r['priority'] ?? 'normal'),
                'type'        => (string)($r['type'] ?? ''),
                'user_name'   => (string)($r['user_name'] ?? ''),
                'needs_reply' => $lastIsTenant,
                'unread'      => !(int)$r['is_read'],
                'last_at'     => (string)$r['last_at'],
            ];
        }
        $waiting = count(array_filter($items, static fn(array $i): bool => $i['needs_reply']));
        $this->json(['success' => true, 'items' => $items, 'waiting' => $waiting]);
    }

    /** GET /api/admin/support/threads/{id} — Verlauf einer Konversation */
    public function apiThread(array $params = []): void
    {
        $this->requireAuth();
        $this->ensureReplyAttachmentColumns();
        $this->releaseSession();
        $id = (int)($params['id'] ?? 0);
        $f  = $this->db->fetch("SELECT f.*, tn.status AS tenant_status FROM feedback f LEFT JOIN tenants tn ON tn.id = f.tenant_id WHERE f.id = ?", [$id]);
        if (!$f) {
            $this->json(['success' => false, 'message' => 'Anfrage nicht gefunden.'], 404);
        }
        if (!(int)$f['is_read']) {
            $this->db->execute("UPDATE feedback SET is_read = 1, read_at = NOW() WHERE id = ?", [$id]);
        }
        $this->db->execute("UPDATE feedback_replies SET is_read = 1, read_at = NOW() WHERE feedback_id = ? AND sender_type = 'tenant' AND is_read = 0", [$id]);
        $dec = static fn(string $t): string => html_entity_decode($t, ENT_QUOTES, 'UTF-8');
        $messages = [[
            'id'         => 0,
            'from'       => ($f['type'] ?? '') === 'direct' ? 'admin' : 'tenant',
            'name'       => ($f['type'] ?? '') === 'direct' ? 'TheraPano Support' : (string)($f['user_name'] ?: $f['tenant_name'] ?: 'Praxis'),
            'message'    => ($f['type'] ?? '') === 'direct' ? (string)$f['message'] : $dec((string)$f['message']),
            'at'         => (string)$f['created_at'],
            'attachment' => $this->attachmentOut($f['attachment_path'] ?? null, null, null, null, '/admin/feedback/' . $id . '/anhang'),
        ]];
        $hasAtt = $this->ensureReplyAttachmentColumns();
        $cols   = 'id, sender_type, sender_name, message, created_at, is_read' . ($hasAtt ? ', attachment_path, attachment_name, attachment_mime, attachment_size' : '');
        foreach ($this->db->fetchAll("SELECT {$cols} FROM feedback_replies WHERE feedback_id = ? ORDER BY created_at ASC, id ASC", [$id]) as $r) {
            $isAdmin = $r['sender_type'] === 'admin';
            $messages[] = [
                'id'         => (int)$r['id'],
                'from'       => $isAdmin ? 'admin' : 'tenant',
                'name'       => (string)$r['sender_name'],
                'message'    => $isAdmin ? (string)$r['message'] : $dec((string)$r['message']),
                'at'         => (string)$r['created_at'],
                'read'       => $isAdmin ? (bool)(int)$r['is_read'] : null,
                'attachment' => $hasAtt ? $this->attachmentOut($r['attachment_path'] ?? null, $r['attachment_name'] ?? null, $r['attachment_mime'] ?? null, $r['attachment_size'] ?? null, '/admin/feedback-file/' . (int)$r['id']) : null,
            ];
        }
        $this->json([
            'success'  => true,
            'thread'   => [
                'id'        => $id,
                'tenant_id' => $f['tenant_id'] ? (int)$f['tenant_id'] : null,
                'tenant'    => (string)($f['tenant_name'] ?: 'Unbekannte Praxis'),
                'tenant_status' => (string)($f['tenant_status'] ?? ''),
                'subject'   => (string)($f['subject'] ?? ''),
                'status'    => (string)$f['status'],
                'type'      => (string)($f['type'] ?? ''),
                'priority'  => (string)($f['priority'] ?? 'normal'),
                'user_name' => (string)($f['user_name'] ?? ''),
                'current_url' => (string)($f['current_url'] ?? ''),
                'platform'  => (string)($f['platform'] ?? ''),
                'created_at' => (string)$f['created_at'],
            ],
            'messages' => $messages,
        ]);
    }

    /** POST /api/admin/support/threads/{id}/reply — Antwort (Text und/oder Datei) aus der Bubble */
    public function apiReply(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $id      = (int)($params['id'] ?? 0);
        $message = trim((string)($_POST['message'] ?? ''));
        if ($id === 0) {
            $this->json(['success' => false, 'message' => 'Anfrage nicht gefunden.'], 404);
        }
        try {
            $att = $this->saveUpload('file');
        } catch (\RuntimeException $e) {
            $this->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
        if ($message === '' && $att === null) {
            $this->json(['success' => false, 'message' => 'Nachricht oder Datei erforderlich.'], 422);
        }
        if (!$this->db->fetch("SELECT id FROM feedback WHERE id = ?", [$id])) {
            $this->json(['success' => false, 'message' => 'Anfrage nicht gefunden.'], 404);
        }
        if ($att !== null && !$this->ensureReplyAttachmentColumns()) {
            $this->json(['success' => false, 'message' => 'Anhänge sind noch nicht freigeschaltet (Datenbank-Update 074 fehlt).'], 500);
        }
        $notify   = (string)($_POST['notify'] ?? '1') !== '0';
        $mailText = mb_substr(trim((string)($_POST['mail_text'] ?? '')), 0, 5000);
        $this->storeAdminReply($id, $message, $att, $notify, $mailText);
        /* Ohne Push-Server ist E-Mail der Weg im Hintergrund → nur ein E-Mail-Fehler ist eine Warnung */
        $failed = str_contains($this->lastDelivery['mail'], 'NICHT');
        $this->json(['success' => true, 'delivery' => $this->lastDelivery, 'delivery_warning' => $failed]);
    }

    /** POST /api/admin/support/threads/{id}/status — Bearbeitungsstand ändern */
    public function apiStatus(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $id     = (int)($params['id'] ?? 0);
        $status = (string)($_POST['status'] ?? '');
        if (!in_array($status, ['open', 'in_progress', 'resolved', 'closed'], true)) {
            $this->json(['success' => false, 'message' => 'Ungültiger Status.'], 422);
        }
        $resolvedAt = in_array($status, ['resolved', 'closed'], true) ? 'NOW()' : 'NULL';
        $this->db->execute(
            "UPDATE feedback SET status = ?, resolved_at = {$resolvedAt}, is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ?",
            [$status, $id]
        );
        $this->json(['success' => true, 'status' => $status]);
    }

    /** GET /admin/feedback-file/{id} — Anhang einer Chat-Antwort (Admin-Session) */
    public function replyFile(array $params = []): void
    {
        $this->requireAuth();
        $id  = (int)($params['id'] ?? 0);
        if (!$this->ensureReplyAttachmentColumns()) { http_response_code(404); echo 'Nicht gefunden.'; return; }
        $row = $this->db->fetch("SELECT attachment_path, attachment_name, attachment_mime FROM feedback_replies WHERE id = ?", [$id]);
        if (!$row || empty($row['attachment_path'])) { http_response_code(404); echo 'Kein Anhang vorhanden.'; return; }
        $file = basename((string)$row['attachment_path']);
        $dir  = (defined('STORAGE_PATH') ? STORAGE_PATH : dirname(__DIR__, 3) . '/storage') . '/feedback';
        $path = realpath($dir . '/' . $file);
        if ($path === false || !str_starts_with($path, (string)realpath($dir) . DIRECTORY_SEPARATOR)) { http_response_code(404); echo 'Datei nicht gefunden.'; return; }
        $mime  = (string)($row['attachment_mime'] ?: (mime_content_type($path) ?: 'application/octet-stream'));
        $isImg = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
        self::sendFeedbackFile($path, $mime, (string)($row['attachment_name'] ?: $file), $isImg);
    }

    /**
     * Liefert einen Support-Anhang aus: Sitzungssperre lösen (sonst laden Galerie-Bilder nacheinander),
     * Browser-Cache mit ETag, und mit ?thumb=1 ein verkleinertes Vorschaubild (max. 640 px, JPEG),
     * das einmalig unter feedback/.thumbs/ erzeugt wird. Ohne GD oder bei Fehlern: Original.
     */
    private static function sendFeedbackFile(string $path, string $mime, string $name, bool $inline): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (!empty($_GET['thumb']) && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $thumb = self::feedbackThumb($path);
            if ($thumb !== null) {
                $path = $thumb;
                $mime = 'image/jpeg';
            }
        }
        $etag = '"' . md5($path . '|' . (int)@filemtime($path) . '|' . (int)@filesize($path)) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: private, max-age=604800');
        if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            exit;
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
        exit;
    }

    private static function feedbackThumb(string $src): ?string
    {
        try {
            if (!function_exists('imagecreatefromstring')) {
                return null;
            }
            $info = @getimagesize($src);
            if (!$info || empty($info[0]) || empty($info[1])) {
                return null;
            }
            [$w, $h] = $info;
            $max = 640;
            if ($w <= $max && $h <= $max && (int)@filesize($src) < 307200) {
                return null; /* schon klein genug */
            }
            if ($w * $h > 40000000) {
                return null; /* Speicherschutz */
            }
            $dir = dirname($src) . '/.thumbs';
            $dst = $dir . '/' . substr(md5(basename($src)), 0, 12) . '_' . $max . '.jpg';
            $srcSize = (int)@filesize($src);
            if (is_file($dst) && filemtime($dst) >= filemtime($src)) {
                return filesize($dst) < $srcSize ? $dst : null; /* Vorschau nur, wenn sie wirklich kleiner ist */
            }
            $img = @imagecreatefromstring((string)file_get_contents($src));
            if (!$img) {
                return null;
            }
            if (($info[2] ?? 0) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
                $o = (int)((@exif_read_data($src) ?: [])['Orientation'] ?? 1);
                $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
                if ($deg !== 0) {
                    $rot = imagerotate($img, $deg, 0);
                    if ($rot) { imagedestroy($img); $img = $rot; }
                }
            }
            $w = imagesx($img); $h = imagesy($img);
            $r = min(1, $max / max($w, $h));
            $nw = max(1, (int)round($w * $r)); $nh = max(1, (int)round($h * $r));
            $t = imagecreatetruecolor($nw, $nh);
            imagefill($t, 0, 0, imagecolorallocate($t, 255, 255, 255));
            imagecopyresampled($t, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $ok = @imagejpeg($t, $dst, 80);
            imagedestroy($img); imagedestroy($t);
            return ($ok && filesize($dst) < $srcSize) ? $dst : null;
        } catch (\Throwable $e) {
            error_log('[feedback thumb] ' . $e->getMessage());
            return null;
        }
    }

    public function apiUnreadCount(array $params = []): void
    {
        header('Content-Type: application/json');
        $this->requireAuth();
        $this->releaseSession();
        $open = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM feedback f WHERE f.status IN ('open','in_progress') AND " . self::VISIBLE_SQL
        );
        echo json_encode(['open' => $open]);
    }

    public function delete(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $id = (int)($params['id'] ?? 0);
        $this->db->execute("DELETE FROM feedback WHERE id = ?", [$id]);
        $this->session->flash('success', 'Feedback gelöscht.');
        $this->redirect('/admin/feedback');
    }

    public function markAllRead(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();
        $this->db->execute("UPDATE feedback SET is_read = 1, read_at = NOW() WHERE is_read = 0");
        $this->session->flash('success', 'Alle als gelesen markiert.');
        $this->redirect('/admin/feedback');
    }

    public function updateStatus(array $params = []): void
    {
        $this->requireAuth();
        $this->verifyCsrf();

        $id     = (int)($params['id'] ?? 0);
        $status = $_POST['status'] ?? '';
        $note   = trim($_POST['admin_note'] ?? '');

        $allowed = ['open', 'in_progress', 'resolved', 'closed'];
        if (!in_array($status, $allowed, true)) {
            $this->session->flash('error', 'Ungültiger Status.');
            $this->redirect('/admin/feedback/' . $id);
            return;
        }

        $resolvedAt = in_array($status, ['resolved', 'closed'], true) ? 'NOW()' : 'NULL';

        $this->db->execute(
            "UPDATE feedback SET status = ?, admin_note = ?, resolved_at = {$resolvedAt}, is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ?",
            [$status, $note ?: null, $id]
        );

        $this->session->flash('success', 'Status aktualisiert.');
        $this->redirect('/admin/feedback/' . $id);
    }

    /**
     * GET  /admin/feedback/broadcast  — Broadcast-Formular
     * POST /admin/feedback/broadcast  — Broadcast senden
     */
    public function broadcast(array $params = []): void
    {
        $this->requireAuth();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->verifyCsrf();

            $subject = trim($_POST['subject'] ?? '');
            $message = trim($_POST['message'] ?? '');
            $filter  = $_POST['filter'] ?? 'all'; // all | active | trial

            if ($subject === '' || $message === '') {
                $this->session->flash('error', 'Betreff und Nachricht sind Pflichtfelder.');
                $this->redirect('/admin/feedback/broadcast');
                return;
            }

            $allowed = ['all', 'active', 'trial'];
            if (!in_array($filter, $allowed, true)) {
                $filter = 'all';
            }

            $statusCond = match($filter) {
                'active' => "status = 'active'",
                'trial'  => "status = 'trial'",
                default  => "status IN ('active','trial')",
            };

            $tenants = $this->db->fetchAll(
                "SELECT id, practice_name, email FROM tenants WHERE {$statusCond} ORDER BY practice_name ASC"
            );

            $senderName = 'TheraPano.de';
            $sent       = 0;

            foreach ($tenants as $tenant) {
                try {
                    // Insert as a broadcast feedback entry
                    $this->db->execute(
                        "INSERT INTO feedback (tenant_id, tenant_name, email, category, subject, type, status, message, platform)
                         VALUES (?, ?, ?, 'broadcast', ?, 'broadcast', 'open', ?, 'web')",
                        [
                            $tenant['id'],
                            $tenant['practice_name'],
                            $tenant['email'],
                            $subject,
                            $message,
                        ]
                    );
                    $newId = (int)$this->db->lastInsertId();

                    // Add a reply from admin so it shows in chat
                    $this->db->execute(
                        "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message) VALUES (?, 'admin', ?, ?)",
                        [$newId, $senderName, $message]
                    );

                    // Mark as having unread reply for tenant; für den Admin gilt die eigene Ankündigung als gelesen
                    $this->db->execute(
                        "UPDATE feedback SET unread_replies = 1, is_read = 1, read_at = NOW() WHERE id = ?",
                        [$newId]
                    );

                    $sent++;
                } catch (\Throwable $e) {
                    error_log('[FeedbackController::broadcast] tenant ' . $tenant['id'] . ': ' . $e->getMessage());
                }
            }

            $this->session->flash('success', "Nachricht an {$sent} Praxen gesendet.");
            $this->redirect('/admin/feedback/broadcast');
            return;
        }

        // GET — Formular anzeigen
        $stats = [
            'active' => (int)$this->db->fetchColumn("SELECT COUNT(*) FROM tenants WHERE status = 'active'"),
            'trial'  => (int)$this->db->fetchColumn("SELECT COUNT(*) FROM tenants WHERE status = 'trial'"),
        ];

        $this->render('admin/feedback/broadcast.twig', [
            'stats'      => $stats,
            'page_title' => 'Massen-Nachricht senden',
        ]);
    }

    // ── Einzel-Nachricht an eine Praxis / Hundeschule (Support schreibt zuerst) ──

    /**
     * GET  /admin/feedback/neu[?tenant=ID]  — Formular
     * POST /admin/feedback/neu              — senden (auch aus der Praxis-Detailseite)
     *
     * Legt ein Gespräch type='direct' an: die erste Nachricht stammt vom Support (feedback.message),
     * die Praxis sieht es im Support-Chat (Web + Praxis-App) als ungelesen, bekommt E-Mail und Push
     * und kann antworten. Antworten laufen über den normalen Support-Ablauf.
     */
    public function compose(array $params = []): void
    {
        $this->requireAuth();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->verifyCsrf();
            $tenantId = (int)($_POST['tenant_id'] ?? 0);
            $subject  = trim((string)($_POST['subject'] ?? ''));
            $message  = trim((string)($_POST['message'] ?? ''));
            $back     = (string)($_POST['return_to'] ?? '');
            $back     = preg_match('#^/admin/[a-z0-9/_-]*$#i', $back) ? $back : '/admin/feedback/neu' . ($tenantId ? '?tenant=' . $tenantId : '');

            $tenant = $tenantId > 0
                ? $this->db->fetch("SELECT id, practice_name, email, status FROM tenants WHERE id = ?", [$tenantId])
                : false;
            if (!$tenant) {
                $this->session->flash('error', 'Bitte eine Praxis oder Hundeschule auswählen.');
                $this->redirect($back);
                return;
            }
            if ($message === '') {
                $this->session->flash('error', 'Bitte eine Nachricht eingeben.');
                $this->redirect($back);
                return;
            }
            try {
                $att = $this->saveUpload('file');
            } catch (\RuntimeException $e) {
                $this->session->flash('error', $e->getMessage());
                $this->redirect($back);
                return;
            }

            try {
                $id = $this->createDirectMessage($tenant, $subject, $message, $att);
            } catch (\Throwable $e) {
                error_log('[FeedbackController::compose] ' . $e->getMessage());
                $this->session->flash('error', 'Nachricht konnte nicht gespeichert werden: ' . mb_substr($e->getMessage(), 0, 160));
                $this->redirect($back);
                return;
            }
            $this->session->flash('success', 'Nachricht an ' . $tenant['practice_name'] . ' gesendet. ' . $this->lastDelivery['summary']);
            $this->redirect('/admin/feedback/' . $id);
            return;
        }

        $tenants = [];
        try {
            $tenants = $this->db->fetchAll(
                "SELECT id, practice_name, email, city, status FROM tenants
                  WHERE status NOT IN ('deleted') ORDER BY practice_name ASC"
            );
        } catch (\Throwable) {}

        $this->render('admin/feedback/compose.twig', [
            'page_title'  => 'Neue Nachricht',
            'active_nav'  => 'feedback',
            'tenants'     => $tenants,
            'selected'    => (int)($_GET['tenant'] ?? 0),
        ]);
    }

    /** Erweitert die ENUM-Spalten type/category um 'direct', falls nötig (bestehende Werte bleiben). */
    private function ensureDirectType(): void
    {
        foreach (['type', 'category'] as $col) {
            $row = $this->db->fetch("SHOW COLUMNS FROM feedback LIKE '{$col}'");
            $def = (string)($row['Type'] ?? '');
            if ($def === '' || !str_starts_with(strtolower($def), 'enum(') || str_contains($def, "'direct'")) {
                continue;
            }
            $newDef  = substr($def, 0, -1) . ",'direct')";
            $null    = (($row['Null'] ?? 'YES') === 'NO') ? 'NOT NULL' : 'NULL';
            $default = $row['Default'] !== null ? " DEFAULT '" . str_replace("'", "''", (string)$row['Default']) . "'" : '';
            $this->db->exec("ALTER TABLE feedback MODIFY COLUMN `{$col}` {$newDef} {$null}{$default}");
        }
    }

    /** @return int neue Gesprächs-ID */
    private function createDirectMessage(array $tenant, string $subject, string $message, ?array $att): int
    {
        $this->ensureDirectType();
        $this->lastDelivery = ['mail' => 'nicht versucht', 'push' => 'nicht versucht', 'summary' => ''];
        $adminName = (string)$this->session->get('saas_user', 'TheraPano Support');
        $subject   = $subject !== '' ? mb_substr($subject, 0, 250) : 'Nachricht vom TheraPano-Support';

        $this->db->execute(
            "INSERT INTO feedback (tenant_id, tenant_name, email, category, subject, type, status, priority, message, platform, user_name, is_read, read_at, unread_replies)
             VALUES (?, ?, ?, 'direct', ?, 'direct', 'in_progress', 'normal', ?, 'web', ?, 1, NOW(), 1)",
            [(int)$tenant['id'], (string)$tenant['practice_name'], (string)($tenant['email'] ?? ''), $subject, $message, 'TheraPano Support']
        );
        $id = (int)$this->db->lastInsertId();

        /* Anhang als zweite Support-Nachricht ohne Text (wird im Chat zur selben Blase gruppiert) */
        if ($att !== null && $this->ensureReplyAttachmentColumns()) {
            $this->db->execute(
                "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message, attachment_path, attachment_name, attachment_mime, attachment_size)
                 VALUES (?, 'admin', ?, '', ?, ?, ?, ?)",
                [$id, $adminName, $att['path'], $att['name'], $att['mime'], $att['size']]
            );
        }

        try {
            $this->notifRepo->create('feedback', 'Nachricht gesendet', $tenant['practice_name'] . ': ' . $subject, ['feedback_id' => $id]);
        } catch (\Throwable) {}

        /* E-Mail */
        try {
            $to = trim((string)($tenant['email'] ?? ''));
            $ok = $this->mail->sendSupportMessage($to, (string)$tenant['practice_name'], $subject, $message . ($att ? "\n\n(Anhang: " . $att['name'] . ')' : ''), $adminName);
            $this->lastDelivery['mail'] = $ok ? 'gesendet an ' . $to : 'NICHT gesendet: ' . ($this->mail->getLastError() ?: 'unbekannter Fehler');
        } catch (\Throwable $e) {
            $this->lastDelivery['mail'] = 'NICHT gesendet: ' . mb_substr($e->getMessage(), 0, 120);
        }

        /* Push an die Admins der Praxis (max. 5) */
        try {
            $t = $this->db->fetch("SELECT db_name FROM tenants WHERE id = ?", [(int)$tenant['id']]);
            $prefix = !empty($t['db_name']) ? rtrim((string)$t['db_name'], '_') . '_' : '';
            if ($prefix !== '' && preg_match('/^t_[a-z0-9_]+_$/i', $prefix) && $this->pushAdmin->isEnabled()) {
                $users = $this->db->fetchAll(
                    "SELECT id FROM `{$prefix}users` WHERE active = 1 ORDER BY (role = 'admin') DESC, id ASC LIMIT 5"
                );
                $n = 0;
                foreach ($users as $u) {
                    if ($this->pushAdmin->notifyTenantUser($prefix, (int)$u['id'], 'feedback_reply', 'Neue Nachricht vom Support',
                        mb_substr($subject, 0, 80), ['screen' => 'feedback', 'feedback_id' => $id])) {
                        $n++;
                    }
                }
                $this->lastDelivery['push'] = $n > 0 ? "an {$n} Nutzer abgeschickt" : 'nicht möglich';
            } else {
                $this->lastDelivery['push'] = 'nicht aktiv (kein Push-Server)';
            }
        } catch (\Throwable) {
            $this->lastDelivery['push'] = 'nicht möglich';
        }

        $pushNote = str_contains($this->lastDelivery['push'], 'nicht aktiv') ? '' : ' · Push: ' . $this->lastDelivery['push'];
        $this->lastDelivery['summary'] = 'E-Mail: ' . $this->lastDelivery['mail'] . $pushNote
            . ' · Die Praxis sieht die Nachricht im Support-Chat (Web und Praxis-App).';
        return $id;
    }

    // ── Public API: called by TierPhysio mobile app ────────────────────────
    public function apiSubmit(array $params = []): void
    {
        header('Content-Type: application/json');

        $raw = file_get_contents('php://input');
        $data = json_decode($raw ?: '', true) ?? [];

        // Also accept Bearer token to identify tenant
        $tenantId   = null;
        $tenantName = $data['tenant_name'] ?? null;

        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (str_starts_with($authHeader, 'Bearer ')) {
            $token = substr($authHeader, 7);
            try {
                $row = $this->db->fetch(
                    "SELECT t.id, t.practice_name FROM mobile_api_tokens mat
                     JOIN users u ON u.id = mat.user_id
                     JOIN tenants t ON t.tid = mat.tenant_prefix
                     WHERE mat.token_hash = SHA2(?, 256) AND mat.expires_at > NOW() AND mat.revoked = 0
                     LIMIT 1",
                    [$token]
                );
                if ($row) {
                    $tenantId   = $row['id'] ?? null;
                    $tenantName = $row['practice_name'] ?? $tenantName;
                }
            } catch (\Throwable) {}
        }

        $message  = trim($data['message'] ?? '');
        $category = $data['category'] ?? 'other';
        $rating   = isset($data['rating']) ? (int)$data['rating'] : null;
        $platform = $data['platform'] ?? 'android';
        $version  = $data['app_version'] ?? null;
        $email    = $data['email'] ?? null;

        if (!$message) {
            http_response_code(422);
            echo json_encode(['error' => 'message is required']);
            return;
        }

        if (!in_array($category, ['bug', 'feature', 'praise', 'other'], true)) {
            $category = 'other';
        }
        if ($rating !== null) {
            $rating = max(1, min(5, $rating));
        }

        try {
            $this->db->execute(
                "INSERT INTO feedback (tenant_id, tenant_name, email, category, message, rating, app_version, platform)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$tenantId, $tenantName, $email, $category, $message, $rating, $version, $platform]
            );
            $apiFeedbackId = (int)$this->db->lastInsertId();

            // Create SaaS notification for new feedback
            try {
                $this->notifRepo->create(
                    'feedback',
                    'Neues Feedback eingegangen',
                    ($tenantName ?? 'Anonym') . ': ' . mb_substr($message, 0, 80) . (mb_strlen($message) > 80 ? '…' : ''),
                    ['category' => $category, 'rating' => $rating]
                );
            } catch (\Throwable) {}

            echo json_encode(['success' => true, 'message' => 'Danke für dein Feedback!']);

            // Dringende E-Mail an den Betreiber (nach dem Ausliefern der Antwort, Fehler werden nur geloggt)
            if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); }
            $this->mail->sendSupportAlert((string)($tenantName ?? ''), (string)($email ?? ''), $message, '', $apiFeedbackId ?: null);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Server error']);
        }
    }
}
