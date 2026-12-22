<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Services\DatevExportService;

class DatevExportController extends Controller
{
    public function __construct(
        \App\Core\View $view,
        \App\Core\Session $session,
        \App\Core\Config $config,
        \App\Core\Translator $translator,
        private readonly DatevExportService $service,
    ) {
        parent::__construct($view, $session, $config, $translator);
    }

    public function index(array $params = []): void
    {
        $this->requireFeature('dogschool_datev_export');

        $from = (string)$this->get('from', date('Y-m-01'));
        $to   = (string)$this->get('to',   date('Y-m-d'));
        $isDate = static fn(string $d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        if (!$isDate($from)) { $from = date('Y-m-01'); }
        if (!$isDate($to))   { $to   = date('Y-m-d'); }
        if ($from > $to)     { [$from, $to] = [$to, $from]; }

        $summary = $this->service->summaryByTaxRate($from, $to);

        /* Schnellauswahl – serverseitig berechnet (keine Zeitzonen-Verschiebung) */
        $q      = (int)ceil((int)date('n') / 3);
        $qStart = date('Y') . '-' . str_pad((string)(($q - 1) * 3 + 1), 2, '0', STR_PAD_LEFT) . '-01';
        $pqStart = date('Y-m-d', strtotime($qStart . ' -3 months'));
        $presets = [
            ['label' => 'Dieser Monat',  'from' => date('Y-m-01'), 'to' => date('Y-m-t')],
            ['label' => 'Vormonat',      'from' => date('Y-m-01', strtotime('first day of last month')), 'to' => date('Y-m-t', strtotime('first day of last month'))],
            ['label' => 'Quartal',       'from' => $qStart, 'to' => date('Y-m-t', strtotime($qStart . ' +2 months'))],
            ['label' => 'Vorquartal',    'from' => $pqStart, 'to' => date('Y-m-t', strtotime($pqStart . ' +2 months'))],
            ['label' => 'Dieses Jahr',   'from' => date('Y-01-01'), 'to' => date('Y-12-31')],
            ['label' => 'Vorjahr',       'from' => (date('Y') - 1) . '-01-01', 'to' => (date('Y') - 1) . '-12-31'],
        ];

        $this->render('dogschool/datev/index.twig', [
            'page_title'  => 'Steuerexport',
            'active_nav'  => 'datev',
            'from'        => $from,
            'to'          => $to,
            'summary'     => $summary,
            'total_net'   => array_sum(array_column($summary, 'net')),
            'total_tax'   => array_sum(array_column($summary, 'tax')),
            'total_gross' => array_sum(array_column($summary, 'gross')),
            'breakdown'   => $this->service->breakdown($from, $to),
            'presets'     => $presets,
        ]);
    }

    public function download(array $params = []): void
    {
        $this->requireFeature('dogschool_datev_export');
        $this->validateCsrf();

        $from = (string)$this->post('from', date('Y-m-01'));
        $to   = (string)$this->post('to',   date('Y-m-d'));
        $mode = (string)$this->post('mode', 'simple'); /* simple | datev | kassenbuch */

        $export = match($mode) {
            'datev'        => $this->service->generateSteuerberaterCsv($from, $to, 'datev'),
            'kassenbuch'   => $this->service->generateKassenbuchCsv($from, $to),
            'zip_receipts' => $this->service->exportWithReceipts($from, $to),
            default        => $this->service->generateSteuerberaterCsv($from, $to, 'simple'),
        };

        /* ZIP liefert eigenen MIME mit — alle anderen Modi sind CSV */
        $mime = $export['mime'] ?? 'text/csv; charset=utf-8';
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
        header('Content-Length: ' . strlen($export['content']));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo $export['content'];
        exit;
    }
}
