<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\InvoiceRepository;
use App\Repositories\SettingsRepository;

class InvoiceService
{
    public function __construct(
        private readonly InvoiceRepository       $invoiceRepository,
        private readonly SettingsRepository      $settingsRepository,
        private readonly PushNotificationService $push
    ) {}

    public function findById(int $id): array|false
    {
        return $this->invoiceRepository->findById($id);
    }

    public function getPaginated(int $page, int $perPage, string $status = '', string $search = ''): array
    {
        return $this->invoiceRepository->getPaginated($page, $perPage, $status, $search);
    }

    public function getStats(): array
    {
        $this->invoiceRepository->ensurePaymentMethodColumns();
        return $this->invoiceRepository->getStats();
    }

    public function getInvoiceStatsByPatientId(int $patientId): array
    {
        return $this->invoiceRepository->getInvoiceStatsByPatientId($patientId);
    }

    public function findUnbilledAppointments(int $patientId): array
    {
        return $this->invoiceRepository->findUnbilledAppointments($patientId);
    }

    public function linkAppointments(int $invoiceId, array $appointmentIds, int $patientId): int
    {
        return $this->invoiceRepository->linkAppointments($invoiceId, $appointmentIds, $patientId);
    }

    public function getInvoiceStatsForPatients(array $patientIds): array
    {
        return $this->invoiceRepository->getInvoiceStatsForPatients($patientIds);
    }

    public function getChartData(string $type): array
    {
        return $this->invoiceRepository->getChartData($type);
    }

    public function getMonthlyChartData(): array
    {
        return $this->invoiceRepository->getMonthlyChartData();
    }

    public function getPositions(int $invoiceId): array
    {
        return $this->invoiceRepository->getPositions($invoiceId);
    }

    public function generateInvoiceNumber(): string
    {
        $prefix      = $this->settingsRepository->get('invoice_prefix', 'RE');
        $startNumber = (int)$this->settingsRepository->get('invoice_start_number', '1000');
        return $this->invoiceRepository->getNextInvoiceNumber($prefix, $startNumber);
    }

    public function create(array $data, array $positions): string
    {
        $totals = $this->calculateTotals($positions);

        $data['total_net']   = $totals['net'];
        $data['total_tax']   = $totals['tax'];
        $data['total_gross'] = $totals['gross'];
        $data['created_at']  = date('Y-m-d H:i:s');
        $data['updated_at']  = date('Y-m-d H:i:s');

        /* Ensure columns exist before INSERT */
        $this->invoiceRepository->ensurePaymentMethodColumns();

        /* Strip migration-007 columns — applied separately after INSERT */
        $paymentMethod = $data['payment_method'] ?? null;
        $paidAt        = $data['paid_at'] ?? null;
        unset($data['payment_method'], $data['paid_at']);

        $id = $this->invoiceRepository->create($data);

        foreach ($positions as $i => $pos) {
            $this->invoiceRepository->addPosition((int)$id, $pos, $i + 1);
        }

        /* Apply payment_method + paid_at if the columns exist (migration 006) */
        try {
            $extra = [];
            if ($paymentMethod !== null) {
                $extra['payment_method'] = $paymentMethod;
            }
            if ($paidAt !== null) {
                $extra['paid_at'] = $paidAt;
            }
            if (!empty($extra)) {
                $this->invoiceRepository->update((int)$id, $extra);
            }
        } catch (\Throwable) {
            /* migration 006 not yet run — ignore */
        }

        return $id;
    }

    public function update(int $id, array $data, array $positions): void
    {
        $totals = $this->calculateTotals($positions);

        $data['total_net']   = $totals['net'];
        $data['total_tax']   = $totals['tax'];
        $data['total_gross'] = $totals['gross'];
        $data['updated_at']  = date('Y-m-d H:i:s');

        $this->invoiceRepository->update($id, $data);
        $this->invoiceRepository->deletePositions($id);

        foreach ($positions as $i => $pos) {
            $this->invoiceRepository->addPosition($id, $pos, $i + 1);
        }
    }

    public function delete(int $id): void
    {
        $this->invoiceRepository->deletePositions($id);
        $this->invoiceRepository->delete($id);
    }

    public function updateStatus(int $id, string $status, ?string $paidAt = null, ?string $cancellationReason = null): void
    {
        $data = [
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        
        if ($status === 'cancelled') {
            if ($cancellationReason !== null) {
                $data['cancellation_reason'] = $cancellationReason;
            }
        } else {
            $data['cancellation_reason'] = null;
        }

        $this->invoiceRepository->update($id, $data);

        try {
            if ($status === 'paid') {
                $this->invoiceRepository->update($id, [
                    'paid_at' => $paidAt ?? date('Y-m-d H:i:s'),
                ]);
            } else {
                $this->invoiceRepository->update($id, ['paid_at' => null]);
            }
        } catch (\Throwable) {
            /* paid_at column not yet migrated — ignore */
        }
    }

    /**
     * Zahlungsart beim Zahlungseingang festhalten (z. B. Rechnung verschickt, beim nächsten Termin bar bezahlt).
     * Ändert nur, wie bezahlt wurde – Rechnungsnummer und Beträge bleiben, kein Storno nötig.
     */
    public function setPaymentMethod(int $id, string $method): void
    {
        if (!in_array($method, ['rechnung', 'bar'], true)) {
            return;
        }
        try {
            $this->invoiceRepository->update($id, ['payment_method' => $method]);
        } catch (\Throwable) {
            /* payment_method column not yet migrated — ignore */
        }
    }

    public function markEmailSent(int $id): void
    {
        $this->invoiceRepository->markEmailSent($id);
    }

    public function markOverdueAutomatic(): void
    {
        $newlyOverdue = $this->invoiceRepository->markOverdueAutomatic();

        if (!$this->push->isEnabled() || empty($newlyOverdue)) {
            return;
        }

        $tenantId = $this->push->currentTenantId();

        foreach ($newlyOverdue as $inv) {
            $amount    = number_format((float)($inv['total_gross'] ?? 0), 2, ',', '.') . ' €';
            $ownerName = trim((string)($inv['owner_name'] ?? 'Besitzer'));
            $invId     = (int)$inv['id'];

            try {
                $this->push->notifyAllTherapists(
                    $tenantId, 'invoice_paid_staff',
                    "Überfällige Rechnung: {$ownerName} · {$amount}",
                    ['screen' => 'invoices', 'invoice_id' => $invId],
                    'invoice', $invId, 'high'
                );
            } catch (\Throwable) {}

            if (!empty($inv['portal_user_id'])) {
                try {
                    $this->push->notifyOwner(
                        $tenantId, (int)$inv['portal_user_id'],
                        'invoice_overdue',
                        "Ihre Rechnung über {$amount} ist überfällig. Bitte begleichen Sie den Betrag.",
                        ['screen' => 'invoices', 'invoice_id' => $invId],
                        'invoice', $invId, 'high'
                    );
                } catch (\Throwable) {}
            }

            $this->invoiceRepository->markPushOverdueSent($invId);
        }
    }

    public function getRevenueByMonth(int $months = 24): array  { return $this->invoiceRepository->getRevenueByMonth($months); }
    public function getRevenueByQuarter(int $years = 3): array  { return $this->invoiceRepository->getRevenueByQuarter($years); }
    public function getRevenueByYear(): array                   { return $this->invoiceRepository->getRevenueByYear(); }
    public function getFinancialSummary(): array                { return $this->invoiceRepository->getFinancialSummary(); }
    public function getOwnerPaymentSpeed(): array               { return $this->invoiceRepository->getOwnerPaymentSpeed(); }
    public function getOwnerRevenue(int $limit = 15): array     { return $this->invoiceRepository->getOwnerRevenue($limit); }
    public function getOverdueAging(): array                    { return $this->invoiceRepository->getOverdueAging(); }
    public function getPaymentMethodStats(): array              { return $this->invoiceRepository->getPaymentMethodStats(); }
    public function getRevenueForForecast(int $months = 18): array { return $this->invoiceRepository->getRevenueForForecast($months); }
    public function getTopPositions(int $limit = 10): array        { return $this->invoiceRepository->getTopPositions($limit); }
    public function getOwnerActivity(int $limit = 15): array       { return $this->invoiceRepository->getOwnerActivity($limit); }
    public function getOwnerMonthlyRevenue(int $topN = 5): array   { return $this->invoiceRepository->getOwnerMonthlyRevenue($topN); }

    private function calculateTotals(array $positions): array
    {
        $net = 0.0;
        $tax = 0.0;

        foreach ($positions as $pos) {
            $lineNet  = (float)$pos['quantity'] * (float)$pos['unit_price'];
            $lineTax  = $lineNet * ((float)$pos['tax_rate'] / 100);
            $net     += $lineNet;
            $tax     += $lineTax;
        }

        return [
            'net'   => round($net, 2),
            'tax'   => round($tax, 2),
            'gross' => round($net + $tax, 2),
        ];
    }
}
