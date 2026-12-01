<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sofort-E-Mail mit HOHER Priorität an den SaaS-Betreiber, sobald eine Praxis eine Nachricht
 * im Support-Chat schickt (neue Anfrage oder Antwort in einem bestehenden Verlauf).
 *
 * Konfiguration kommt aus der SaaS-DB (`saas_settings`):
 *   - smtp_*, mail_from_*  → Versand (Fallback: MAIL_* der Praxis-App)
 *   - notify_email         → Empfänger (mehrere mit Komma); leer → alle aktiven SaaS-Admins
 *   - notify_support_message → '0' schaltet ab; fehlt/anderer Wert = an
 * Fehler werden nur geloggt und blockieren den Chat nie.
 */
final class SupportAlertMailer
{
    public function __construct(private readonly Config $config, private readonly \PDO $saasDb) {}

    /**
     * @param array{event:string,feedback_id:int,tenant_name?:?string,from_name?:?string,from_email?:?string,
     *              subject?:?string,message:string,type?:?string,priority?:?string,has_attachment?:bool} $m
     */
    public function send(array $m): bool
    {
        try {
            $s = $this->settings();
            if (($s['notify_support_message'] ?? '1') === '0') {
                return false;
            }
            $recipients = $this->recipients($s);
            if (!$recipients) {
                error_log('[SupportAlertMailer] kein Empfänger (notify_email leer und kein aktiver SaaS-Admin)');
                return false;
            }

            $mail = $this->mailer($s);
            foreach ($recipients as $to) {
                $mail->addAddress($to);
            }
            $fromEmail = trim((string)($m['from_email'] ?? ''));
            if ($fromEmail !== '' && filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                $mail->addReplyTo($fromEmail, (string)($m['from_name'] ?? ''));
            }

            /* Hohe Dringlichkeit — von Outlook, Gmail, Apple Mail und Handy-Clients erkannt */
            $mail->Priority = 1;
            $mail->addCustomHeader('X-Priority', '1 (Highest)');
            $mail->addCustomHeader('Importance', 'High');
            $mail->addCustomHeader('X-MSMail-Priority', 'High');
            $mail->addCustomHeader('Priority', 'urgent');

            $tenant  = trim((string)($m['tenant_name'] ?? '')) ?: 'Unbekannte Praxis';
            $isReply = ($m['event'] ?? 'new') === 'reply';
            $excerpt = trim(preg_replace('/\s+/', ' ', (string)$m['message']) ?? '');
            $subject = trim((string)($m['subject'] ?? ''));

            $mail->Subject = sprintf(
                '[DRINGEND] %s von %s%s',
                $isReply ? 'Neue Antwort im Support-Chat' : 'Neue Support-Nachricht',
                $tenant,
                $subject !== '' ? ': ' . mb_substr($subject, 0, 80) : ': ' . mb_substr($excerpt, 0, 60)
            );

            $link = $this->adminLink((int)$m['feedback_id'], $s);
            $mail->isHTML(true);
            $mail->Body    = $this->html($m, $tenant, $isReply, $link);
            $mail->AltBody = $this->text($m, $tenant, $isReply, $link);
            $mail->send();
            return true;
        } catch (\Throwable $e) {
            error_log('[SupportAlertMailer] ' . $e->getMessage());
            return false;
        }
    }

    /** @return array<string,string> */
    private function settings(): array
    {
        $out = [];
        $rows = $this->saasDb->query(
            "SELECT `key`, `value` FROM saas_settings WHERE `key` IN
             ('smtp_host','smtp_port','smtp_username','smtp_password','smtp_encryption','mail_from_address','mail_from_name',
              'notify_email','notify_support_message','platform_url')"
        )->fetchAll();
        foreach ($rows as $r) {
            $out[(string)$r['key']] = (string)$r['value'];
        }
        return $out;
    }

    /** @return string[] */
    private function recipients(array $s): array
    {
        $list = [];
        foreach (preg_split('/[\s,;]+/', (string)($s['notify_email'] ?? '')) ?: [] as $addr) {
            if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $list[strtolower($addr)] = $addr;
            }
        }
        if (!$list) {
            foreach ($this->saasDb->query("SELECT email FROM saas_admins WHERE is_active = 1")->fetchAll() as $r) {
                $addr = trim((string)$r['email']);
                if ($addr !== '' && filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $list[strtolower($addr)] = $addr;
                }
            }
        }
        return array_values($list);
    }

    private function mailer(array $s): PHPMailer
    {
        $host = ($s['smtp_host'] ?? '') !== '' ? $s['smtp_host'] : (string)$this->config->get('mail.host', 'localhost');
        $port = ($s['smtp_host'] ?? '') !== '' ? (int)($s['smtp_port'] ?? 587) : (int)$this->config->get('mail.port', 587);
        $user = ($s['smtp_host'] ?? '') !== '' ? (string)($s['smtp_username'] ?? '') : (string)$this->config->get('mail.username', '');
        $pass = ($s['smtp_host'] ?? '') !== '' ? (string)($s['smtp_password'] ?? '') : (string)$this->config->get('mail.password', '');
        $enc  = ($s['smtp_host'] ?? '') !== '' ? (string)($s['smtp_encryption'] ?? 'tls') : (string)$this->config->get('mail.encryption', 'tls');
        $from = ($s['mail_from_address'] ?? '') !== '' ? $s['mail_from_address'] : (string)$this->config->get('mail.from_address', 'noreply@therapano.de');
        $name = ($s['mail_from_name'] ?? '') !== '' ? $s['mail_from_name'] : 'TheraPano Support';

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = $user !== '';
        $mail->Username   = $user;
        $mail->Password   = $pass;
        $mail->SMTPSecure = $enc === 'none' ? '' : $enc;
        $mail->Port       = $port;
        $mail->CharSet    = 'UTF-8';
        $mail->Timeout    = 8; /* Chat darf nicht hängen, wenn der Mailserver langsam ist */
        $mail->setFrom($from, $name);
        return $mail;
    }

    private function adminLink(int $feedbackId, array $s): string
    {
        $base = rtrim((string)(($s['platform_url'] ?? '') ?: ($_ENV['PLATFORM_URL'] ?? '')), '/');
        if ($base !== '' && !preg_match('#^https?://#', $base)) {
            $base = 'https://' . $base;
        }
        return $base !== '' ? $base . '/admin/feedback/' . $feedbackId : '';
    }

    private function html(array $m, string $tenant, bool $isReply, string $link): string
    {
        $e = static fn(?string $v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $rows = [
            'Praxis'   => $tenant,
            'Von'      => trim((string)($m['from_name'] ?? '')) . (($m['from_email'] ?? '') !== '' ? ' <' . $m['from_email'] . '>' : ''),
            'Betreff'  => (string)($m['subject'] ?? ''),
            'Art'      => $isReply ? 'Antwort im bestehenden Verlauf' : 'Neue Anfrage (' . ($m['type'] ?? 'other') . ')',
            'Priorität laut Absender' => (string)($m['priority'] ?? ''),
        ];
        $tr = '';
        foreach ($rows as $k => $v) {
            if (trim($v) === '' || trim($v) === '<>') { continue; }
            $tr .= '<tr><td style="padding:4px 12px 4px 0;color:#64748b;white-space:nowrap">' . $e($k) . '</td><td style="padding:4px 0">' . $e($v) . '</td></tr>';
        }
        $btn = $link !== ''
            ? '<p style="margin:20px 0 0"><a href="' . $e($link) . '" style="background:#dc2626;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600">Im Admin öffnen und antworten</a></p>'
            : '';
        $att = !empty($m['has_attachment']) ? '<p style="color:#64748b;font-size:13px">Mit Anhang (im Admin einsehbar).</p>' : '';

        return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:620px;margin:0 auto;color:#0f172a">'
            . '<div style="background:#dc2626;color:#fff;padding:14px 18px;border-radius:10px 10px 0 0;font-weight:700;font-size:16px">'
            . ($isReply ? 'Neue Antwort im Support-Chat' : 'Neue Support-Nachricht') . ' &ndash; bitte zeitnah antworten</div>'
            . '<div style="border:1px solid #e2e8f0;border-top:0;padding:18px;border-radius:0 0 10px 10px">'
            . '<table style="font-size:14px;border-collapse:collapse">' . $tr . '</table>'
            . '<div style="margin-top:14px;padding:14px;background:#f8fafc;border-left:4px solid #dc2626;border-radius:6px;white-space:pre-wrap;font-size:15px;line-height:1.5">'
            . $e((string)$m['message']) . '</div>' . $att . $btn . '</div></div>';
    }

    private function text(array $m, string $tenant, bool $isReply, string $link): string
    {
        $t = ($isReply ? 'NEUE ANTWORT IM SUPPORT-CHAT' : 'NEUE SUPPORT-NACHRICHT') . " (dringend)\n\n"
           . 'Praxis:  ' . $tenant . "\n"
           . 'Von:     ' . trim((string)($m['from_name'] ?? '') . ' ' . (string)($m['from_email'] ?? '')) . "\n";
        if (trim((string)($m['subject'] ?? '')) !== '') {
            $t .= 'Betreff: ' . $m['subject'] . "\n";
        }
        $t .= "\nNachricht:\n" . $m['message'] . "\n";
        if ($link !== '') {
            $t .= "\nIm Admin antworten: " . $link . "\n";
        }
        return $t;
    }
}
