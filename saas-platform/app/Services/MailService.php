<?php

declare(strict_types=1);

namespace Saas\Services;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use Saas\Core\Config;
use Saas\Core\Database;

class MailService
{
    private array $dbSettings = [];

    public function __construct(private Config $config, private Database $db)
    {
        try {
            $rows = $this->db->fetchAll("SELECT `key`, `value` FROM saas_settings WHERE `key` IN ('smtp_host','smtp_port','smtp_username','smtp_password','smtp_encryption','mail_from_address','mail_from_name','notify_email','notify_support_message','notify_support_reply_customer','platform_url')");
            foreach ($rows as $r) {
                $this->dbSettings[$r['key']] = $r['value'];
            }
        } catch (\Throwable) {}
    }

    private function mailer(): PHPMailer
    {
        $host       = (string)($this->dbSettings['smtp_host']        ?? $this->config->get('mail.host',            'localhost'));
        $port       = (int)($this->dbSettings['smtp_port']            ?? $this->config->get('mail.port',            587));
        $username   = (string)($this->dbSettings['smtp_username']     ?? $this->config->get('mail.username',        ''));
        $password   = (string)($this->dbSettings['smtp_password']     ?? $this->config->get('mail.password',        ''));
        $encryption = (string)($this->dbSettings['smtp_encryption']   ?? $this->config->get('mail.encryption',      'tls'));
        $fromAddr   = (string)($this->dbSettings['mail_from_address'] ?? $this->config->get('mail.from.address',   'noreply@therapano.de'));
        $fromName   = (string)($this->dbSettings['mail_from_name']    ?? $this->config->get('mail.from.name',      'TheraPano'));

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $host;
        $mail->SMTPAuth   = $username !== '';
        $mail->Username   = $username;
        $mail->Password   = $password;
        $mail->SMTPSecure = $encryption;
        $mail->Port       = $port;
        $mail->CharSet    = 'UTF-8';
        $mail->setFrom($fromAddr, $fromName);
        return $mail;
    }

    public function send(string $to, string $toName, string $subject, string $htmlBody, string $textBody = ''): void
    {
        $mail = $this->mailer();
        $mail->addAddress($to, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $textBody ?: strip_tags($htmlBody);
        $mail->send();
    }

    /**
     * Dringende Support-Mail (hohe Priorität) an notify_email, sonst an alle aktiven Admins.
     * Wirft nie — Fehler werden geloggt.
     */
    public function sendSupportAlert(string $tenantName, string $fromEmail, string $message, string $subject = '', ?int $feedbackId = null): bool
    {
        try {
            if (($this->dbSettings['notify_support_message'] ?? '1') === '0') {
                return false;
            }
            $to = [];
            foreach (preg_split('/[\s,;]+/', (string)($this->dbSettings['notify_email'] ?? '')) ?: [] as $a) {
                if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) { $to[strtolower($a)] = $a; }
            }
            if (!$to) {
                foreach ($this->db->fetchAll("SELECT email FROM saas_admins WHERE is_active = 1") as $r) {
                    $a = trim((string)$r['email']);
                    if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) { $to[strtolower($a)] = $a; }
                }
            }
            if (!$to) { return false; }

            $tenantName = $tenantName !== '' ? $tenantName : 'Unbekannte Praxis';
            $mail = $this->mailer();
            $mail->Timeout = 8;
            foreach ($to as $a) { $mail->addAddress($a); }
            if ($fromEmail !== '' && filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) { $mail->addReplyTo($fromEmail); }
            $mail->Priority = 1;
            $mail->addCustomHeader('X-Priority', '1 (Highest)');
            $mail->addCustomHeader('Importance', 'High');
            $mail->addCustomHeader('X-MSMail-Priority', 'High');
            $mail->addCustomHeader('Priority', 'urgent');
            $mail->Subject = '[DRINGEND] Neue Support-Nachricht von ' . $tenantName . ': '
                . mb_substr($subject !== '' ? $subject : trim(preg_replace('/\s+/', ' ', $message) ?? ''), 0, 70);

            $base = rtrim((string)($this->dbSettings['platform_url'] ?? ''), '/');
            if ($base !== '' && !preg_match('#^https?://#', $base)) { $base = 'https://' . $base; }
            $link = ($base !== '' && $feedbackId) ? $base . '/admin/feedback/' . $feedbackId : '';
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

            $mail->isHTML(true);
            $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;color:#0f172a">'
                . '<div style="background:#dc2626;color:#fff;padding:14px 18px;border-radius:10px 10px 0 0;font-weight:700">Neue Support-Nachricht &ndash; bitte zeitnah antworten</div>'
                . '<div style="border:1px solid #e2e8f0;border-top:0;padding:18px;border-radius:0 0 10px 10px">'
                . '<p style="margin:0 0 10px"><strong>' . $e($tenantName) . '</strong>' . ($fromEmail !== '' ? ' &lt;' . $e($fromEmail) . '&gt;' : '') . '</p>'
                . '<div style="padding:14px;background:#f8fafc;border-left:4px solid #dc2626;white-space:pre-wrap">' . $e($message) . '</div>'
                . ($link !== '' ? '<p><a href="' . $e($link) . '" style="background:#dc2626;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600">Im Admin öffnen</a></p>' : '')
                . '</div></div>';
            $mail->AltBody = "NEUE SUPPORT-NACHRICHT (dringend)\n\nPraxis: $tenantName\nVon: $fromEmail\n\n$message\n" . ($link !== '' ? "\nIm Admin: $link\n" : '');
            $mail->send();
            return true;
        } catch (\Throwable $e) {
            error_log('[MailService::sendSupportAlert] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Bestätigung an die Praxis: Support hat geantwortet. Wirft nie — Fehler werden geloggt.
     */
    private string $lastError = '';

    /** Grund des letzten fehlgeschlagenen/übersprungenen Versands (für die Anzeige im Admin). */
    public function getLastError(): string { return $this->lastError; }

    public function sendSupportReplied(string $to, string $practiceName, string $subject, string $replyText, string $adminName = 'TheraPano Support'): bool
    {
        $this->lastError = '';
        try {
            if (($this->dbSettings['notify_support_reply_customer'] ?? '1') === '0') {
                $this->lastError = 'E-Mail an Praxen bei Antworten ist in den Einstellungen ausgeschaltet.';
                return false;
            }
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->lastError = 'Keine gültige E-Mail-Adresse der Praxis hinterlegt.';
                return false;
            }
            $e   = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
            $ref = $subject !== '' ? ' zu „' . mb_substr($subject, 0, 80) . '“' : '';
            $url = 'https://app.therapano.de';
            $mail = $this->mailer();
            $mail->Timeout = 8;
            $mail->addAddress($to, $practiceName);
            $mail->Subject = 'Ihre Support-Anfrage wurde beantwortet – TheraPano';
            $mail->isHTML(true);
            $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;color:#0f172a">'
                . '<div style="background:#2563eb;color:#fff;padding:14px 18px;border-radius:10px 10px 0 0;font-weight:700">Ihre Support-Anfrage wurde beantwortet</div>'
                . '<div style="border:1px solid #e2e8f0;border-top:0;padding:18px;border-radius:0 0 10px 10px">'
                . '<p>Hallo ' . $e($practiceName !== '' ? $practiceName : 'liebes Praxisteam') . ',</p>'
                . '<p>unser Support hat auf Ihre Anfrage' . $e($ref) . ' geantwortet:</p>'
                . '<div style="padding:14px;background:#f8fafc;border-left:4px solid #2563eb;white-space:pre-wrap">' . $e($replyText) . '</div>'
                . '<p style="font-size:13px;color:#64748b">&ndash; ' . $e($adminName) . '</p>'
                . '<p>Sie können direkt in TheraPano im Support-Chat weiterschreiben:</p>'
                . '<p><a href="' . $url . '" style="background:#2563eb;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600">TheraPano öffnen</a></p>'
                . '<p style="font-size:12px;color:#94a3b8">Bitte antworten Sie nicht auf diese E-Mail, sondern im Support-Chat in der App.</p>'
                . '</div></div>';
            $mail->AltBody = "Ihre Support-Anfrage$ref wurde beantwortet:\n\n$replyText\n\n– $adminName\n\nWeiterschreiben im Support-Chat: $url\n";
            $mail->send();
            return true;
        } catch (\Throwable $ex) {
            error_log('[MailService::sendSupportReplied] ' . $ex->getMessage());
            $this->lastError = 'Mailserver-Fehler: ' . mb_substr($ex->getMessage(), 0, 160);
            return false;
        }
    }

    /** Support schreibt eine Praxis/Hundeschule von sich aus an (Gesprächsart „direct“). */
    public function sendSupportMessage(string $to, string $practiceName, string $subject, string $text, string $adminName = 'TheraPano Support'): bool
    {
        $this->lastError = '';
        try {
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $this->lastError = 'Keine gültige E-Mail-Adresse der Praxis hinterlegt.';
                return false;
            }
            $e   = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
            $url = 'https://app.therapano.de';
            $mail = $this->mailer();
            $mail->Timeout = 8;
            $mail->addAddress($to, $practiceName);
            $mail->Subject = 'Neue Nachricht vom TheraPano-Support: ' . mb_substr($subject, 0, 90);
            $mail->isHTML(true);
            $mail->Body = '<div style="font-family:Arial,sans-serif;max-width:620px;margin:0 auto;color:#0f172a">'
                . '<div style="background:linear-gradient(135deg,#7c3aed,#2563eb);color:#fff;padding:14px 18px;border-radius:10px 10px 0 0;font-weight:700">Neue Nachricht vom TheraPano-Support</div>'
                . '<div style="border:1px solid #e2e8f0;border-top:0;padding:18px;border-radius:0 0 10px 10px">'
                . '<p>Hallo ' . $e($practiceName !== '' ? $practiceName : 'liebes Team') . ',</p>'
                . '<p><strong>' . $e($subject) . '</strong></p>'
                . '<div style="padding:14px;background:#f8fafc;border-left:4px solid #7c3aed;white-space:pre-wrap">' . $e($text) . '</div>'
                . '<p style="font-size:13px;color:#64748b">&ndash; ' . $e($adminName) . '</p>'
                . '<p>Antworten können Sie direkt in TheraPano über den Support-Knopf (Sprechblase unten rechts) – im Browser und in der Praxis-App:</p>'
                . '<p><a href="' . $url . '" style="background:#7c3aed;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:600">TheraPano öffnen</a></p>'
                . '<p style="font-size:12px;color:#94a3b8">Bitte antworten Sie nicht auf diese E-Mail, sondern im Support-Chat.</p>'
                . '</div></div>';
            $mail->AltBody = "Neue Nachricht vom TheraPano-Support: $subject\n\n$text\n\n– $adminName\n\nAntworten im Support-Chat: $url\n";
            $mail->send();
            return true;
        } catch (\Throwable $ex) {
            error_log('[MailService::sendSupportMessage] ' . $ex->getMessage());
            $this->lastError = 'Mailserver-Fehler: ' . mb_substr($ex->getMessage(), 0, 160);
            return false;
        }
    }

    public function sendWelcome(
        string $email,
        string $name,
        string $practiceName,
        string $loginEmail,
        string $password,
        string $licenseToken
    ): void {
        $platformUrl = rtrim($this->config->get('platform.url', ''), '/');
        $loginUrl    = $platformUrl ? $platformUrl . '/login' : '/login';
        $mail   = $this->mailer();
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->Subject = 'Willkommen bei TheraPano – Ihre Zugangsdaten';
        $mail->Body    = $this->welcomeHtml($name, $practiceName, $loginEmail, $password, $loginUrl);
        $mail->AltBody = "Willkommen {$name},\n\nIhre Praxis '{$practiceName}' wurde erfolgreich eingerichtet.\n\nLogin: {$loginEmail}\nPasswort: {$password}\nLogin-URL: {$loginUrl}\n\nBitte ändern Sie Ihr Passwort nach dem ersten Login.\n\nMit freundlichen Grüßen\nDas TheraPano-Team";
        $mail->send();
    }

    public function sendPasswordReset(string $email, string $name, string $resetUrl): void
    {
        $mail = $this->mailer();
        $mail->addAddress($email, $name);
        $mail->isHTML(true);
        $mail->Subject = 'Passwort zurücksetzen – TheraPano';
        $mail->Body    = $this->resetHtml($name, $resetUrl);
        $mail->AltBody = "Hallo {$name},\n\nPasswort zurücksetzen: {$resetUrl}\n\nDieser Link ist 2 Stunden gültig.";
        $mail->send();
    }

    public function sendStatusNotification(string $email, string $name, string $status): void
    {
        $messages = [
            'suspended' => 'Ihr Konto wurde gesperrt. Bitte kontaktieren Sie den Support.',
            'cancelled' => 'Ihr Abonnement wurde gekündigt. Wir bedauern Ihren Abgang.',
            'active'    => 'Ihr Konto wurde reaktiviert. Willkommen zurück!',
        ];
        $mail = $this->mailer();
        $mail->addAddress($email, $name);
        $mail->Subject = 'Kontostatusänderung – TheraPano';
        $mail->Body    = '<p>Hallo ' . htmlspecialchars($name) . ',</p><p>' . ($messages[$status] ?? 'Ihr Kontostatus hat sich geändert.') . '</p>';
        $mail->AltBody = 'Hallo ' . $name . ', ' . ($messages[$status] ?? 'Ihr Kontostatus hat sich geändert.');
        $mail->send();
    }

    private function welcomeHtml(string $name, string $practice, string $email, string $password, string $appUrl): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="de">
<head><meta charset="UTF-8"><style>
body{font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0}
.wrap{max-width:600px;margin:40px auto;background:#fff;border-radius:8px;overflow:hidden}
.header{background:#2563eb;color:#fff;padding:30px;text-align:center}
.body{padding:30px}
.box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:20px;margin:20px 0}
.box p{margin:4px 0}
.footer{background:#f8fafc;padding:15px;text-align:center;font-size:12px;color:#64748b}
</style></head>
<body>
<div class="wrap">
  <div class="header"><h1>Willkommen bei Tierphysio Manager</h1></div>
  <div class="body">
    <p>Hallo <strong>{$name}</strong>,</p>
    <p>Ihre Praxis <strong>{$practice}</strong> wurde erfolgreich eingerichtet. Hier sind Ihre Zugangsdaten:</p>
    <div class="box">
      <p><strong>Login-E-Mail:</strong> {$email}</p>
      <p><strong>Passwort:</strong> {$password}</p>
      <p><strong>Login-URL:</strong> <a href="{$appUrl}">{$appUrl}</a></p>
    </div>
    <p><strong>Bitte ändern Sie Ihr Passwort nach dem ersten Login!</strong></p>
    <p>Bei Fragen stehen wir Ihnen gerne zur Verfügung.</p>
    <p>Mit freundlichen Grüßen<br>Das Tierphysio Team</p>
  </div>
  <div class="footer">TheraPano &bull; DSGVO-konform &bull; EU-Hosting</div>
</div>
</body></html>
HTML;
    }

    private function resetHtml(string $name, string $resetUrl): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="de">
<head><meta charset="UTF-8"><style>
body{font-family:Arial,sans-serif;background:#f4f4f4;margin:0;padding:0}
.wrap{max-width:600px;margin:40px auto;background:#fff;border-radius:8px;overflow:hidden}
.header{background:#2563eb;color:#fff;padding:30px;text-align:center}
.body{padding:30px}
.btn{display:inline-block;background:#2563eb;color:#fff;padding:12px 24px;border-radius:6px;text-decoration:none;margin:20px 0}
.footer{background:#f8fafc;padding:15px;text-align:center;font-size:12px;color:#64748b}
</style></head>
<body>
<div class="wrap">
  <div class="header"><h1>Passwort zurücksetzen</h1></div>
  <div class="body">
    <p>Hallo <strong>{$name}</strong>,</p>
    <p>Sie haben eine Anfrage zum Zurücksetzen Ihres Passworts gestellt.</p>
    <a href="{$resetUrl}" class="btn">Passwort jetzt zurücksetzen</a>
    <p>Dieser Link ist <strong>2 Stunden</strong> gültig.</p>
    <p>Falls Sie diese Anfrage nicht gestellt haben, ignorieren Sie diese E-Mail.</p>
  </div>
  <div class="footer">TheraPano &bull; DSGVO-konform &bull; EU-Hosting</div>
</div>
</body></html>
HTML;
    }
}
