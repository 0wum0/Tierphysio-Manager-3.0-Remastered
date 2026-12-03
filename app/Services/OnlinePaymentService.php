<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Repositories\SettingsRepository;

/**
 * Online-Zahlung offener Rechnungen im Besitzerportal.
 *
 * Wege (jede Praxis schaltet in den Einstellungen frei, was sie anbietet):
 *  - Überweisung mit GiroCode (EPC-QR) – IBAN aus den Bankdaten
 *  - PayPal.me-Link der Praxis (Betrag vorausgefüllt, Bestätigung manuell)
 *  - Stripe Checkout mit dem eigenen Stripe-Konto der Praxis
 *    (Karte, Apple/Google Pay, SEPA, Klarna – je nach Stripe-Dashboard).
 *    Bezahlt-Markierung automatisch: beim Rücksprung und beim Öffnen der
 *    Rechnungsliste wird die Checkout-Session bei Stripe geprüft (kein Webhook nötig).
 */
class OnlinePaymentService
{
    private const STRIPE_API = 'https://api.stripe.com/v1';
    private bool $tableReady = false;
    private ?array $settingsCache = null;

    public function __construct(
        private readonly Database $db,
        private readonly SettingsRepository $settingsRepo,
        private readonly InvoiceService $invoiceService
    ) {}

    private function t(string $table): string
    {
        return $this->db->prefix($table);
    }

    private function s(string $key, string $default = ''): string
    {
        if ($this->settingsCache === null) {
            try { $this->settingsCache = $this->settingsRepo->all(); } catch (\Throwable) { $this->settingsCache = []; }
        }
        return trim((string)($this->settingsCache[$key] ?? $default));
    }

    /* ── Konfiguration ─────────────────────────────────────────────────── */

    public function config(): array
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $this->s('bank_iban')) ?? '');
        $paypal = self::cleanPaypalMe($this->s('online_pay_paypal_me'));
        $stripeKey = $this->s('online_pay_stripe_secret');
        return [
            'transfer' => $this->s('online_pay_transfer', '1') === '1' && self::validIban($iban),
            'iban'     => $iban,
            'bic'      => strtoupper($this->s('bank_bic')),
            'bank'     => $this->s('bank_name'),
            'recipient'=> $this->s('company_name') ?: 'Praxis',
            'paypal'   => $paypal !== '' ? $paypal : null,
            'stripe'   => $this->s('online_pay_stripe_enabled', '0') === '1' && self::validStripeKey($stripeKey),
        ];
    }

    public function anyEnabled(): bool
    {
        $c = $this->config();
        return $c['transfer'] || $c['paypal'] !== null || $c['stripe'];
    }

    public static function validIban(string $iban): bool
    {
        $iban = strtoupper(preg_replace('/\s+/', '', $iban) ?? '');
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) return false;
        $r = substr($iban, 4) . substr($iban, 0, 4);
        $num = '';
        foreach (str_split($r) as $ch) $num .= ctype_alpha($ch) ? (string)(ord($ch) - 55) : $ch;
        $mod = 0;
        foreach (str_split($num, 7) as $part) $mod = (int)(($mod . $part) % 97);
        return $mod === 1;
    }

    public static function validStripeKey(string $k): bool
    {
        return (bool)preg_match('/^(sk|rk)_(live|test)_[A-Za-z0-9]{10,}$/', $k);
    }

    public static function cleanPaypalMe(string $v): string
    {
        $v = trim($v);
        $v = preg_replace('#^(https?://)?(www\.)?(paypal\.me|paypal\.com/paypalme)/#i', '', $v) ?? '';
        $v = trim($v, "/ \t");
        return preg_match('/^[A-Za-z0-9._-]{2,40}$/', $v) ? $v : '';
    }

    /* ── Überweisung / GiroCode ────────────────────────────────────────── */

    /** EPC069-12 („GiroCode“) – von allen deutschen Banking-Apps lesbar. */
    public static function epcPayload(string $recipient, string $iban, string $bic, float $amount, string $reference): string
    {
        $clean = fn(string $s, int $max) => mb_substr(trim(preg_replace('/[\r\n]+/', ' ', $s) ?? ''), 0, $max);
        return implode("\n", [
            'BCD', '002', '1', 'SCT',
            $clean(strtoupper($bic), 11),
            $clean($recipient, 70),
            strtoupper(preg_replace('/\s+/', '', $iban) ?? ''),
            'EUR' . number_format(max(0.01, round($amount, 2)), 2, '.', ''),
            '', '',
            $clean($reference, 140),
        ]);
    }

    public static function qrSvg(string $payload, int $size = 220): string
    {
        if (!class_exists('\TCPDF2DBarcode')) {
            $f = dirname(__DIR__, 2) . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';
            if (is_file($f)) require_once $f;
        }
        if (!class_exists('\TCPDF2DBarcode')) return '';
        $bc = new \TCPDF2DBarcode($payload, 'QRCODE,M');
        $arr = $bc->getBarcodeArray();
        $n = (int)($arr['num_cols'] ?? 0);
        if ($n <= 0) return '';
        $cell = max(1, (int)floor($size / ($n + 8)));
        $dim = ($n + 8) * $cell;
        $rects = '';
        for ($r = 0; $r < $arr['num_rows']; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if (!empty($arr['bcode'][$r][$c])) {
                    $rects .= '<rect x="' . (($c + 4) * $cell) . '" y="' . (($r + 4) * $cell) . '" width="' . $cell . '" height="' . $cell . '"/>';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $dim . ' ' . $dim . '" width="' . $dim . '" height="' . $dim . '" role="img" aria-label="GiroCode"><rect width="100%" height="100%" fill="#fff"/><g fill="#000">' . $rects . '</g></svg>';
    }

    public static function paypalUrl(string $user, float $amount): string
    {
        return 'https://paypal.me/' . rawurlencode($user) . '/' . number_format(round($amount, 2), 2, '.', '') . 'EUR';
    }

    public static function isPayable(array $invoice): bool
    {
        return in_array((string)($invoice['status'] ?? ''), ['open', 'overdue'], true)
            && (float)($invoice['total_gross'] ?? 0) > 0
            && (($invoice['invoice_type'] ?? 'normal') !== 'cancellation');
    }

    /* ── Stripe ────────────────────────────────────────────────────────── */

    private function ensureTable(): void
    {
        if ($this->tableReady) return;
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS `{$this->t('online_payments')}` (
                `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `invoice_id`  INT UNSIGNED NOT NULL,
                `provider`    VARCHAR(20) NOT NULL,
                `session_id`  VARCHAR(255) NOT NULL,
                `amount`      DECIMAL(10,2) NOT NULL,
                `status`      VARCHAR(20) NOT NULL DEFAULT 'pending',
                `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `paid_at`     DATETIME NULL,
                UNIQUE KEY `uq_session` (`session_id`),
                KEY `idx_invoice` (`invoice_id`),
                KEY `idx_status` (`status`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $this->tableReady = true;
    }

    protected function stripe(string $method, string $path, array $fields = []): ?array
    {
        $key = $this->s('online_pay_stripe_secret');
        if (!self::validStripeKey($key)) return null;
        $ch = curl_init(self::STRIPE_API . $path . ($method === 'GET' && $fields ? '?' . http_build_query($fields) : ''));
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $key . ':',
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => ['Stripe-Version: 2024-06-20'],
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = http_build_query($fields);
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if ($status < 200 || $status >= 300 || !is_array($data)) {
            error_log('[OnlinePayment] Stripe ' . $path . ' HTTP ' . $status . ': ' . substr((string)($data['error']['message'] ?? $raw), 0, 300));
            return null;
        }
        return $data;
    }

    /** Legt eine Stripe-Checkout-Session an und gibt die Bezahl-URL zurück. */
    public function createStripeCheckout(array $invoice, string $customerEmail, string $successUrl, string $cancelUrl): ?string
    {
        if (!$this->config()['stripe'] || !self::isPayable($invoice)) return null;
        $amount = (int)round((float)$invoice['total_gross'] * 100);
        $fields = [
            'mode'                 => 'payment',
            'success_url'          => $successUrl,
            'cancel_url'           => $cancelUrl,
            'client_reference_id'  => (string)$invoice['id'],
            'locale'               => 'de',
            'line_items[0][quantity]' => 1,
            'line_items[0][price_data][currency]' => 'eur',
            'line_items[0][price_data][unit_amount]' => $amount,
            'line_items[0][price_data][product_data][name]' => 'Rechnung ' . $invoice['invoice_number'],
            'metadata[invoice_id]' => (string)$invoice['id'],
            'metadata[invoice_number]' => (string)$invoice['invoice_number'],
            'payment_intent_data[description]' => 'Rechnung ' . $invoice['invoice_number'],
            'payment_intent_data[metadata][invoice_id]' => (string)$invoice['id'],
        ];
        if (filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
            $fields['customer_email'] = $customerEmail;
        }
        $res = $this->stripe('POST', '/checkout/sessions', $fields);
        if (!$res || empty($res['id']) || empty($res['url'])) return null;
        try {
            $this->ensureTable();
            $this->db->query(
                "INSERT INTO `{$this->t('online_payments')}` (invoice_id, provider, session_id, amount) VALUES (?, 'stripe', ?, ?)",
                [(int)$invoice['id'], (string)$res['id'], round($amount / 100, 2)]
            );
        } catch (\Throwable $e) {
            error_log('[OnlinePayment] insert: ' . $e->getMessage());
        }
        return (string)$res['url'];
    }

    /**
     * Prüft eine Checkout-Session bei Stripe und markiert die Rechnung als bezahlt.
     * Gibt 'paid', 'pending' oder 'unknown' zurück.
     */
    public function verifyStripeSession(string $sessionId, ?int $expectInvoiceId = null): string
    {
        if (!preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $sessionId)) return 'unknown';
        try { $this->ensureTable(); } catch (\Throwable) {}
        $row = false;
        try {
            $row = $this->db->fetch("SELECT * FROM `{$this->t('online_payments')}` WHERE session_id = ? LIMIT 1", [$sessionId]);
        } catch (\Throwable) {}
        if (!$row) return 'unknown';                       // nur eigene Sessions dieser Praxis
        if ($expectInvoiceId !== null && (int)$row['invoice_id'] !== $expectInvoiceId) return 'unknown';
        if ($row['status'] === 'paid') return 'paid';

        $s = $this->stripe('GET', '/checkout/sessions/' . rawurlencode($sessionId));
        if (!$s) return 'pending';
        $paid = ($s['payment_status'] ?? '') === 'paid'
             && (int)($s['amount_total'] ?? 0) === (int)round((float)$row['amount'] * 100)
             && strtolower((string)($s['currency'] ?? '')) === 'eur'
             && (string)($s['metadata']['invoice_id'] ?? '') === (string)$row['invoice_id'];
        if (!$paid) {
            if (($s['status'] ?? '') === 'expired') {
                try { $this->db->query("UPDATE `{$this->t('online_payments')}` SET status='expired' WHERE id=?", [(int)$row['id']]); } catch (\Throwable) {}
            }
            return 'pending';
        }
        $this->markPaid((int)$row['invoice_id'], 'Stripe', (int)$row['id']);
        return 'paid';
    }

    /** Offene Stripe-Sessions der letzten 3 Tage nachprüfen (z. B. beim Öffnen der Rechnungsliste). */
    public function syncPending(int $limit = 10): int
    {
        if (!$this->config()['stripe']) return 0;
        $n = 0;
        try {
            $this->ensureTable();
            $rows = $this->db->fetchAll(
                "SELECT session_id, invoice_id FROM `{$this->t('online_payments')}`
                  WHERE status='pending' AND provider='stripe' AND created_at >= ?
               ORDER BY id DESC LIMIT " . max(1, min(25, $limit)),
                [date('Y-m-d H:i:s', strtotime('-3 days'))]
            );
            foreach ($rows as $r) {
                if ($this->verifyStripeSession((string)$r['session_id']) === 'paid') $n++;
            }
        } catch (\Throwable $e) {
            error_log('[OnlinePayment] sync: ' . $e->getMessage());
        }
        return $n;
    }

    private function markPaid(int $invoiceId, string $provider, int $paymentRowId): void
    {
        $now = date('Y-m-d H:i:s');
        try {
            $this->db->query("UPDATE `{$this->t('online_payments')}` SET status='paid', paid_at=? WHERE id=? AND status<>'paid'", [$now, $paymentRowId]);
        } catch (\Throwable) {}
        $inv = $this->invoiceService->findById($invoiceId);
        if (!$inv || ($inv['status'] ?? '') === 'paid' || ($inv['status'] ?? '') === 'cancelled') return;
        $this->invoiceService->updateStatus($invoiceId, 'paid', $now);
        if (!empty($inv['patient_id'])) {
            try {
                $this->db->query(
                    "INSERT INTO `{$this->t('patient_timeline')}` (patient_id, type, title, content, status_badge, entry_date, user_id)
                     VALUES (?, 'payment', ?, ?, 'online', ?, NULL)",
                    [(int)$inv['patient_id'], 'Rechnung ' . $inv['invoice_number'] . ' online bezahlt',
                     'Online-Zahlung (' . $provider . ') über das Besitzerportal am ' . date('d.m.Y \u\m H:i \U\h\r') . ' eingegangen.', $now]
                );
            } catch (\Throwable $e) {
                error_log('[OnlinePayment] timeline: ' . $e->getMessage());
            }
        }
    }
}
