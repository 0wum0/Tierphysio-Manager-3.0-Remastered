<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Session;

/**
 * FeedbackController — Praxis-App
 *
 * Nimmt Feedback-/Support-Anfragen von eingeloggten Praxis-Nutzern entgegen
 * und speichert sie in der zentralen SaaS-Feedback-Tabelle.
 * Optional: Datei-Anhang (Screenshot) als image/pdf.
 */
class FeedbackController
{
    public function __construct(
        private readonly Config  $config,
        private readonly Session $session,
        private readonly \App\Services\PushNotificationService $push,
    ) {}

    public function submit(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Nicht authentifiziert.']);
            return;
        }

        /* post_max_size überschritten → PHP verwirft $_POST komplett und der
         * CSRF-Check würde irreführend fehlschlagen. Klar melden statt raten. */
        if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            http_response_code(413);
            echo json_encode(['error' => 'Anhang zu groß — die Upload-Grenze des Servers wurde überschritten. Bitte kleinere Datei wählen.']);
            return;
        }

        /* Token aus Formularfeld, sonst aus Header (?: statt ??, damit ein
         * leeres Feld nicht den Header-Fallback blockiert). */
        $token = (string)($this->post('_csrf_token') ?: ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!$this->session->validateCsrfToken($token)) {
            error_log(sprintf(
                '[FeedbackController] CSRF-Mismatch bei submit: token_leer=%d session_hat_token=%d user_id=%s',
                $token === '' ? 1 : 0,
                isset($_SESSION['_csrf_token']) ? 1 : 0,
                (string)($user['id'] ?? '?')
            ));
            http_response_code(403);
            echo json_encode(['error' => 'Sitzung abgelaufen oder Token ungültig — bitte Seite neu laden und erneut senden.']);
            return;
        }

        $type       = $this->sanitize($this->post('type', 'other'));
        $subject    = $this->sanitize($this->post('subject', ''));
        $message    = $this->sanitize($this->post('message', ''));
        $priority   = $this->sanitize($this->post('priority', 'normal'));
        $currentUrl = $this->sanitize($this->post('current_url', ''));
        $userAgent  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);

        if ($message === '') {
            http_response_code(422);
            echo json_encode(['error' => 'Nachricht darf nicht leer sein.']);
            return;
        }

        $allowedTypes = ['bug', 'feature', 'support', 'question', 'praise', 'other'];
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'other';
        }

        $allowedPriorities = ['low', 'normal', 'high', 'critical'];
        if (!in_array($priority, $allowedPriorities, true)) {
            $priority = 'normal';
        }

        if (mb_strlen($subject) > 255) {
            $subject = mb_substr($subject, 0, 255);
        }

        $attachmentPath = null;
        if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            $attachmentPath = $this->handleAttachment();
        }

        $tenantInfo = $this->resolveTenantInfo();

        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                http_response_code(500);
                echo json_encode(['error' => 'Datenbankverbindung nicht verfügbar.']);
                return;
            }

            $stmt = $pdo->prepare("
                INSERT INTO feedback
                    (tenant_id, tenant_name, email, category, subject, type, status, priority,
                     message, platform, user_id, user_name, user_agent, current_url, attachment_path)
                VALUES
                    (?, ?, ?, ?, ?, ?, 'open', ?,
                     ?, 'web', ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $tenantInfo['tenant_id'],
                $tenantInfo['tenant_name'],
                $tenantInfo['email'],
                $type,
                $subject ?: null,
                $type,
                $priority,
                $message,
                (int)$user['id'],
                $user['name'] ?? null,
                $userAgent ?: null,
                $currentUrl ?: null,
                $attachmentPath,
            ]);

            $newFeedbackId = (int)$pdo->lastInsertId();

            // Push an alle SaaS-Admins: neues Feedback eingegangen
            try {
                $this->push->notifyAdmins(
                    'saas_feedback',
                    sprintf(
                        '%s von %s: %s',
                        ucfirst($type),
                        $tenantInfo['tenant_name'] ?: 'Unbekannte Praxis',
                        mb_substr($subject !== '' ? $subject : $message, 0, 120)
                    ),
                    ['screen' => 'feedback'],
                    $priority === 'critical' || $priority === 'high' ? 'high' : 'normal'
                );
            } catch (\Throwable $e) {
                error_log('[FeedbackController] push notify failed: ' . $e->getMessage());
            }

            echo json_encode(['success' => true, 'message' => 'Dein Feedback wurde gesendet. Danke!', 'feedback_id' => $newFeedbackId, 'sent_at' => date('Y-m-d H:i:s')]);

            $this->sendSupportAlert($pdo, [
                'event'          => 'new',
                'feedback_id'    => $newFeedbackId,
                'tenant_name'    => $tenantInfo['tenant_name'] ?? null,
                'from_name'      => $user['name'] ?? null,
                'from_email'     => $user['email'] ?? ($tenantInfo['email'] ?? null),
                'subject'        => $subject,
                'message'        => $message,
                'type'           => $type,
                'priority'       => $priority,
                'has_attachment' => $attachmentPath !== null,
            ]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Fehler beim Speichern. Bitte versuche es erneut.']);
        }
    }

    /**
     * GET /feedback/replies
     * Returns unread admin replies for the current tenant (JSON, for polling).
     */
    public function replies(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Unauthenticated']);
            return;
        }

        $tenantInfo = $this->resolveTenantInfo();
        $tenantId   = $tenantInfo['tenant_id'];

        if (!$tenantId) {
            echo json_encode(['unread' => 0, 'items' => []]);
            return;
        }

        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                echo json_encode(['unread' => 0, 'items' => []]);
                return;
            }

            $stmt = $pdo->prepare("
                SELECT r.id, r.feedback_id, r.sender_name, r.message, r.is_read, r.created_at,
                       f.subject, f.type
                FROM feedback_replies r
                JOIN feedback f ON f.id = r.feedback_id
                WHERE f.tenant_id = ?
                  AND r.sender_type = 'admin'
                  AND r.is_read = 0
                ORDER BY r.created_at DESC
                LIMIT 20
            ");
            $stmt->execute([$tenantId]);
            $items = $stmt->fetchAll();

            echo json_encode(['unread' => count($items), 'items' => $items]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController::replies] ' . $e->getMessage());
            echo json_encode(['unread' => 0, 'items' => []]);
        }
    }

    /**
     * POST /feedback/replies/read
     * Marks admin replies as read for the current tenant.
     */
    public function markRepliesRead(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Unauthenticated']);
            return;
        }

        $token = (string)($this->post('_csrf_token') ?: ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!$this->session->validateCsrfToken($token)) {
            http_response_code(403);
            echo json_encode(['error' => 'CSRF invalid']);
            return;
        }

        $tenantInfo = $this->resolveTenantInfo();
        $tenantId   = $tenantInfo['tenant_id'];
        if (!$tenantId) {
            echo json_encode(['success' => true]);
            return;
        }

        try {
            $pdo = $this->getSaasDb();
            if ($pdo) {
                $stmt = $pdo->prepare("
                    UPDATE feedback_replies r
                    JOIN feedback f ON f.id = r.feedback_id
                    SET r.is_read = 1, r.read_at = NOW()
                    WHERE f.tenant_id = ? AND r.sender_type = 'admin' AND r.is_read = 0
                ");
                $stmt->execute([$tenantId]);

                $pdo->prepare("UPDATE feedback SET unread_replies = 0 WHERE tenant_id = ?")->execute([$tenantId]);
            }
        } catch (\Throwable) {}

        echo json_encode(['success' => true]);
    }

    /**
     * POST /feedback/{id}/reply
     * Allows the practice user to reply to a support conversation.
     */
    public function replyFromPractice(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Nicht authentifiziert.']);
            return;
        }

        $token = (string)($this->post('_csrf_token') ?: ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!$this->session->validateCsrfToken($token)) {
            http_response_code(403);
            echo json_encode(['error' => 'Ungültiger CSRF-Token.']);
            return;
        }

        $feedbackId = (int)($params['id'] ?? 0);
        $message    = $this->sanitize($this->post('message', ''));

        try {
            $att = $this->storeChatUpload();
        } catch (\RuntimeException $e) {
            http_response_code(422);
            echo json_encode(['error' => $e->getMessage()]);
            return;
        }

        if (($message === '' && $att === null) || $feedbackId === 0) {
            http_response_code(422);
            echo json_encode(['error' => 'Nachricht darf nicht leer sein.']);
            return;
        }

        $tenantInfo = $this->resolveTenantInfo();
        $tenantId   = $tenantInfo['tenant_id'];

        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                http_response_code(500);
                echo json_encode(['error' => 'Datenbankfehler.']);
                return;
            }

            // Verify feedback belongs to this tenant
            $check = $pdo->prepare("SELECT id FROM feedback WHERE id = ? AND tenant_id = ? LIMIT 1");
            $check->execute([$feedbackId, $tenantId]);
            if (!$check->fetch()) {
                http_response_code(403);
                echo json_encode(['error' => 'Kein Zugriff.']);
                return;
            }

            if ($att !== null && !$this->ensureReplyAttachmentColumns($pdo)) {
                http_response_code(503);
                echo json_encode(['error' => 'Anhänge sind noch nicht freigeschaltet. Bitte später erneut versuchen.']);
                return;
            }

            if ($att !== null) {
                $stmt = $pdo->prepare(
                    "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message, attachment_path, attachment_name, attachment_mime, attachment_size)
                     VALUES (?, 'tenant', ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$feedbackId, $user['name'] ?? 'Praxis', $message, $att['path'], $att['name'], $att['mime'], $att['size']]);
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message) VALUES (?, 'tenant', ?, ?)"
                );
                $stmt->execute([$feedbackId, $user['name'] ?? 'Praxis', $message]);
            }

            $replyId = (int)$pdo->lastInsertId();

            $reply = $this->fetchReply($pdo, $replyId);

            echo json_encode(['success' => true, 'reply' => $reply]);

            $subjRow = $pdo->prepare("SELECT subject FROM feedback WHERE id = ?");
            $subjRow->execute([$feedbackId]);
            $this->sendSupportAlert($pdo, [
                'event'          => 'reply',
                'feedback_id'    => $feedbackId,
                'tenant_name'    => $tenantInfo['tenant_name'] ?? null,
                'from_name'      => $user['name'] ?? null,
                'from_email'     => $user['email'] ?? ($tenantInfo['email'] ?? null),
                'subject'        => (string)($subjRow->fetchColumn() ?: ''),
                'message'        => $message !== '' ? $message : '(Anhang: ' . ($att['name'] ?? 'Datei') . ')',
                'has_attachment' => $att !== null,
            ]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController::replyFromPractice] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Fehler beim Speichern.']);
        }
    }

    /**
     * POST /feedback/{id}/status — Praxis markiert eigene Anfrage als erledigt oder öffnet sie wieder.
     * Body: status=resolved|open. Legt zusätzlich eine kurze Verlaufsnotiz an, damit der Support es sieht.
     */
    public function setStatus(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Nicht authentifiziert.']);
            return;
        }
        $token = (string)($this->post('_csrf_token') ?: ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
        if (!$this->session->validateCsrfToken($token)) {
            http_response_code(403);
            echo json_encode(['error' => 'Ungültiger CSRF-Token.']);
            return;
        }

        $feedbackId = (int)($params['id'] ?? 0);
        $status     = (string)$this->post('status', '');
        if ($feedbackId === 0 || !in_array($status, ['resolved', 'open'], true)) {
            http_response_code(422);
            echo json_encode(['error' => 'Ungültiger Status.']);
            return;
        }

        $tenantId = $this->resolveTenantInfo()['tenant_id'];
        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                http_response_code(500);
                echo json_encode(['error' => 'Datenbankfehler.']);
                return;
            }
            $check = $pdo->prepare("SELECT status, type FROM feedback WHERE id = ? AND tenant_id = ? LIMIT 1");
            $check->execute([$feedbackId, $tenantId]);
            $row = $check->fetch();
            if (!$row || ($row['type'] ?? '') === 'broadcast') {
                http_response_code(403);
                echo json_encode(['error' => 'Kein Zugriff.']);
                return;
            }
            if (($row['status'] ?? '') === $status) {
                echo json_encode(['success' => true, 'status' => $status, 'reply' => null]);
                return;
            }

            $pdo->prepare("UPDATE feedback SET status = ? WHERE id = ?")->execute([$status, $feedbackId]);
            $note = $status === 'resolved'
                ? '✅ Als erledigt markiert – vielen Dank für die Hilfe!'
                : '🔄 Anfrage wieder geöffnet.';
            $pdo->prepare("INSERT INTO feedback_replies (feedback_id, sender_type, sender_name, message) VALUES (?, 'tenant', ?, ?)")
                ->execute([$feedbackId, $user['name'] ?? 'Praxis', $note]);
            $reply = $this->fetchReply($pdo, (int)$pdo->lastInsertId());

            echo json_encode(['success' => true, 'status' => $status, 'reply' => $reply]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController::setStatus] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Status konnte nicht geändert werden.']);
        }
    }

    /**
     * GET /feedback/history
     * Returns the last 10 feedback items (any status) for the current tenant.
     */
    public function history(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Unauthenticated']);
            return;
        }

        $tenantInfo = $this->resolveTenantInfo();
        $tenantId   = $tenantInfo['tenant_id'];

        if (!$tenantId) {
            echo json_encode(['items' => []]);
            return;
        }

        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                echo json_encode(['items' => []]);
                return;
            }

            /* Nachrichten dieses Nutzers, die früher ohne Praxis-Zuordnung gespeichert wurden, nachträglich zuordnen */
            try {
                $uMail = (string)(Auth::user()['email'] ?? '');
                if ($uMail !== '') {
                    $pdo->prepare("UPDATE feedback SET tenant_id = ?, tenant_name = COALESCE(tenant_name, ?) WHERE tenant_id IS NULL AND email = ?")
                        ->execute([$tenantId, $tenantInfo['tenant_name'], $uMail]);
                }
            } catch (\Throwable) {}

            $stmt = $pdo->prepare("
                SELECT f.id, f.subject, f.type, f.status, f.priority, f.created_at,
                       f.unread_replies,
                       COALESCE((SELECT MAX(r4.created_at) FROM feedback_replies r4 WHERE r4.feedback_id = f.id), f.created_at) AS last_at,
                       (SELECT r5.sender_type FROM feedback_replies r5 WHERE r5.feedback_id = f.id ORDER BY r5.created_at DESC, r5.id DESC LIMIT 1) AS last_sender,
                       (SELECT COUNT(*) FROM feedback_replies r WHERE r.feedback_id = f.id) AS reply_count,
                       COALESCE(
                           (SELECT r2.message FROM feedback_replies r2 WHERE r2.feedback_id = f.id ORDER BY r2.created_at DESC LIMIT 1),
                           f.message
                       ) AS last_message
                FROM feedback f
                WHERE f.tenant_id = ?
                ORDER BY f.unread_replies DESC,
                         COALESCE((SELECT MAX(r3.created_at) FROM feedback_replies r3 WHERE r3.feedback_id = f.id), f.created_at) DESC
                LIMIT 60
            ");
            $stmt->execute([$tenantId]);
            $items = $stmt->fetchAll();

            // Count total unread — use feedback.unread_replies flag (covers both replies and broadcasts)
            $unreadStmt = $pdo->prepare("
                SELECT COUNT(*) FROM feedback WHERE tenant_id = ? AND unread_replies = 1
            ");
            $unreadStmt->execute([$tenantId]);
            $unread = (int)$unreadStmt->fetchColumn();

            echo json_encode(['items' => $items, 'unread' => $unread]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController::history] ' . $e->getMessage());
            echo json_encode(['items' => []]);
        }
    }

    /**
     * GET /feedback/{id}/thread
     * Returns full conversation thread for a specific feedback item.
     */
    public function thread(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $user = Auth::user();
        if (!$user) {
            http_response_code(401);
            echo json_encode(['error' => 'Unauthenticated']);
            return;
        }

        $feedbackId = (int)($params['id'] ?? 0);
        $tenantInfo = $this->resolveTenantInfo();
        $tenantId   = $tenantInfo['tenant_id'];

        try {
            $pdo = $this->getSaasDb();
            if ($pdo === null) {
                echo json_encode(['items' => []]);
                return;
            }

            $stmt = $pdo->prepare("
                SELECT f.id, f.subject, f.type, f.message, f.created_at, f.status, f.is_read AS seen,
                       CASE WHEN f.type = 'broadcast' THEN 'TheraPano.de' ELSE f.user_name END AS sender_name,
                       CASE WHEN f.type = 'broadcast' THEN 'admin' ELSE 'tenant' END AS sender_type
                FROM feedback f
                WHERE f.id = ? AND f.tenant_id = ?
                LIMIT 1
            ");
            $stmt->execute([$feedbackId, $tenantId]);
            $original = $stmt->fetch();

            if (!$original) {
                http_response_code(403);
                echo json_encode(['error' => 'Kein Zugriff.']);
                return;
            }

            $hasAtt = $this->ensureReplyAttachmentColumns($pdo);
            $stmt2 = $pdo->prepare(
                "SELECT id, sender_type, sender_name, message, created_at, is_read"
                . ($hasAtt ? ", attachment_path, attachment_name, attachment_mime, attachment_size" : "")
                . " FROM feedback_replies WHERE feedback_id = ? ORDER BY created_at ASC, id ASC"
            );
            $stmt2->execute([$feedbackId]);
            $replies = array_map([$this, 'withAttachment'], $stmt2->fetchAll());

            // Anhang der ursprünglichen Anfrage
            $own = $pdo->prepare("SELECT attachment_path FROM feedback WHERE id = ?");
            $own->execute([$feedbackId]);
            $ap = (string)($own->fetchColumn() ?: '');
            $original['attachment'] = $ap !== '' ? $this->attachmentInfo($ap, basename($ap), null, null, '/storage/feedback/' . basename($ap)) : null;

            // Mark all admin replies as read
            $pdo->prepare("
                UPDATE feedback_replies SET is_read = 1, read_at = NOW()
                WHERE feedback_id = ? AND sender_type = 'admin' AND is_read = 0
            ")->execute([$feedbackId]);
            $pdo->prepare("UPDATE feedback SET unread_replies = 0 WHERE id = ?")->execute([$feedbackId]);

            echo json_encode(['original' => $original, 'replies' => $replies]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController::thread] ' . $e->getMessage());
            echo json_encode(['items' => []]);
        }
    }

    // ── Private Helpers ──────────────────────────────────────────────────────

    private const UPLOAD_MAX   = 10485760; // 10 MB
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

    /** Legt die Anhang-Spalten in der SaaS-DB an, falls Migration 074 noch nicht lief. */
    private function ensureReplyAttachmentColumns(\PDO $pdo): bool
    {
        static $ok = null;
        if ($ok !== null) { return $ok; }
        try {
            $q = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'feedback_replies' AND COLUMN_NAME = 'attachment_path'");
            if (!(int)$q->fetchColumn()) {
                foreach (['attachment_path VARCHAR(255) DEFAULT NULL', 'attachment_name VARCHAR(255) DEFAULT NULL',
                          'attachment_mime VARCHAR(100) DEFAULT NULL', 'attachment_size INT UNSIGNED DEFAULT NULL'] as $col) {
                    $pdo->exec("ALTER TABLE feedback_replies ADD COLUMN {$col}");
                }
            }
            return $ok = true;
        } catch (\Throwable $e) {
            error_log('[FeedbackController] attachment columns: ' . $e->getMessage());
            return $ok = false;
        }
    }

    /** Speichert den Chat-Upload (Feld `file`): Bilder und Dokumente bis 10 MB. */
    private function storeChatUpload(): ?array
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { return null; }
        if ($f['error'] !== UPLOAD_ERR_OK) { throw new \RuntimeException('Upload fehlgeschlagen. Bitte erneut versuchen.'); }
        if ($f['size'] > self::UPLOAD_MAX) { throw new \RuntimeException('Datei zu groß (max. 10 MB).'); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
        if (!isset(self::UPLOAD_TYPES[$mime])) { throw new \RuntimeException('Dateityp nicht erlaubt. Erlaubt: Bilder, PDF, Word, Excel, PowerPoint, Text, CSV, ZIP.'); }
        $dir = rtrim((string)$this->config->get('storage.path', ''), '/') . '/feedback';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { throw new \RuntimeException('Speicherort nicht beschreibbar.'); }
        $name = 'feedback_' . bin2hex(random_bytes(12)) . '.' . self::UPLOAD_TYPES[$mime];
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { throw new \RuntimeException('Datei konnte nicht gespeichert werden.'); }
        $orig = preg_replace('/[^\p{L}\p{N}\s._()\-]/u', '_', basename((string)$f['name'])) ?: $name;
        return ['path' => 'storage/feedback/' . $name, 'name' => mb_substr($orig, 0, 200), 'mime' => $mime, 'size' => (int)$f['size']];
    }

    private function attachmentInfo(string $path, ?string $name, ?string $mime, $size, string $url): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return [
            'url'   => $url,
            'name'  => $name ?: basename($path),
            'mime'  => (string)$mime,
            'size'  => $size !== null ? (int)$size : null,
            'image' => in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true),
            'ext'   => $ext,
        ];
    }

    /** Ergänzt eine Antwortzeile um das `attachment`-Objekt und entfernt interne Pfade. */
    private function withAttachment(array $r): array
    {
        $p = (string)($r['attachment_path'] ?? '');
        $r['attachment'] = $p !== '' ? $this->attachmentInfo($p, $r['attachment_name'] ?? null, $r['attachment_mime'] ?? null, $r['attachment_size'] ?? null, '/feedback/reply-file/' . (int)$r['id']) : null;
        unset($r['attachment_path'], $r['attachment_name'], $r['attachment_mime'], $r['attachment_size']);
        return $r;
    }

    private function fetchReply(\PDO $pdo, int $replyId): array
    {
        $cols = 'id, sender_type, sender_name, message, created_at, is_read'
            . ($this->ensureReplyAttachmentColumns($pdo) ? ', attachment_path, attachment_name, attachment_mime, attachment_size' : '');
        $q = $pdo->prepare("SELECT {$cols} FROM feedback_replies WHERE id = ?");
        $q->execute([$replyId]);
        return $this->withAttachment($q->fetch() ?: []);
    }

    /**
     * GET /feedback/reply-file/{id} — Anhang einer Chat-Antwort (nur eigener Mandant).
     */
    public function replyFile(array $params = []): void
    {
        $user = Auth::user();
        if (!$user) { http_response_code(401); echo 'Nicht authentifiziert.'; return; }
        $id = (int)($params['id'] ?? 0);
        $tenantId = $this->resolveTenantInfo()['tenant_id'];
        $pdo = $this->getSaasDb();
        if ($pdo === null || !$tenantId || !$this->ensureReplyAttachmentColumns($pdo)) { http_response_code(404); echo 'Nicht gefunden.'; return; }
        $q = $pdo->prepare("SELECT r.attachment_path, r.attachment_name, r.attachment_mime FROM feedback_replies r JOIN feedback f ON f.id = r.feedback_id WHERE r.id = ? AND f.tenant_id = ?");
        $q->execute([$id, $tenantId]);
        $row = $q->fetch();
        if (!$row || empty($row['attachment_path'])) { http_response_code(404); echo 'Kein Anhang vorhanden.'; return; }
        $dir  = rtrim((string)$this->config->get('storage.path', ''), '/') . '/feedback';
        $path = realpath($dir . '/' . basename((string)$row['attachment_path']));
        if ($path === false || !str_starts_with($path, (string)realpath($dir) . DIRECTORY_SEPARATOR)) { http_response_code(404); echo 'Datei nicht gefunden.'; return; }
        $mime  = (string)($row['attachment_mime'] ?: (mime_content_type($path) ?: 'application/octet-stream'));
        $inline = str_starts_with($mime, 'image/') || $mime === 'application/pdf';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', (string)($row['attachment_name'] ?: basename($path))) . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        readfile($path);
        exit;
    }

    private function post(string $key, mixed $default = null): mixed
    {
        return $_POST[$key] ?? $default;
    }

    private function sanitize(mixed $value): string
    {
        return htmlspecialchars(strip_tags(trim((string)$value)), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Dringende E-Mail an den Betreiber. Antwort ist bereits ausgeliefert: Verbindung zuerst schließen,
     * damit ein langsamer Mailserver den Chat nicht blockiert. Fehler werden nur geloggt.
     */
    private function sendSupportAlert(\PDO $pdo, array $payload): void
    {
        try {
            $payload['message']     = htmlspecialchars_decode((string)$payload['message'], ENT_QUOTES);
            $payload['subject']     = htmlspecialchars_decode((string)($payload['subject'] ?? ''), ENT_QUOTES);
            $payload['tenant_name'] = htmlspecialchars_decode((string)($payload['tenant_name'] ?? ''), ENT_QUOTES);
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            (new \App\Services\SupportAlertMailer($this->config, $pdo))->send($payload);
        } catch (\Throwable $e) {
            error_log('[FeedbackController] support alert failed: ' . $e->getMessage());
        }
    }

    private function getSaasDb(): ?\PDO
    {
        $saasDb = $this->config->get('saas_db.database', '');
        if ($saasDb === '') {
            return null;
        }

        try {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $this->config->get('saas_db.host', 'localhost'),
                (int)$this->config->get('saas_db.port', 3306),
                $saasDb
            );
            return new \PDO($dsn, $this->config->get('saas_db.username'), $this->config->get('saas_db.password'), [
                \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\Throwable $e) {
            error_log('[FeedbackController getSaasDb] ' . $e->getMessage());
            return null;
        }
    }

    private function resolveTenantInfo(): array
    {
        $user  = Auth::user();
        $email = $user['email'] ?? null;

        $tenantId   = null;
        $tenantName = null;

        try {
            $pdo = $this->getSaasDb();
            if ($pdo !== null) {
                /* 1. Über den Praxis-Schlüssel der Datenbank (Prefix) — unabhängig davon, mit welcher E-Mail sich
                      der Nutzer angemeldet hat und welchen Status die Praxis hat. */
                $prefix = '';
                try { $prefix = (string)\App\Core\Application::getInstance()->getContainer()->get(\App\Core\Database::class)->getPrefix(); } catch (\Throwable) {}
                if ($prefix !== '') {
                    $stmt = $pdo->prepare("SELECT id, practice_name FROM tenants WHERE db_name IN (?, ?) ORDER BY id DESC LIMIT 1");
                    $stmt->execute([rtrim($prefix, '_') . '_', rtrim($prefix, '_')]);
                    $row = $stmt->fetch();
                    if ($row) { $tenantId = (int)$row['id']; $tenantName = $row['practice_name']; }
                }
                /* 2. Rückfall: Praxis-E-Mail = Nutzer-E-Mail (aktive/Test-Praxen zuerst, sonst jeder Status) */
                if ($tenantId === null && $email !== null) {
                    $stmt = $pdo->prepare("SELECT id, practice_name FROM tenants WHERE email = ? ORDER BY (status IN ('active','trial')) DESC, id DESC LIMIT 1");
                    $stmt->execute([$email]);
                    $row = $stmt->fetch();
                    if ($row) { $tenantId = (int)$row['id']; $tenantName = $row['practice_name']; }
                }
            }
        } catch (\Throwable $e) {
            error_log('[FeedbackController::resolveTenantInfo] ' . $e->getMessage());
        }

        return [
            'tenant_id'   => $tenantId,
            'tenant_name' => $tenantName,
            'email'       => $email,
        ];
    }

    private function handleAttachment(): ?string
    {
        $file          = $_FILES['attachment'];
        $maxSize       = 5 * 1024 * 1024; // 5 MB
        $allowedMimes  = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf'];

        if ($file['size'] > $maxSize) {
            return null;
        }

        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file['tmp_name']);
        if (!in_array($mimeType, $allowedMimes, true)) {
            return null;
        }

        $mimeExtMap = [
            'image/jpeg'      => 'jpg',
            'image/png'       => 'png',
            'image/webp'      => 'webp',
            'image/gif'       => 'gif',
            'application/pdf' => 'pdf',
        ];
        $ext      = $mimeExtMap[$mimeType] ?? 'bin';
        $filename = 'feedback_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $destDir  = rtrim($this->config->get('storage.path', ''), '/') . '/feedback';

        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }

        $destPath = $destDir . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return null;
        }

        return 'storage/feedback/' . $filename;
    }
}
