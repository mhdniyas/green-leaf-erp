<?php

declare(strict_types=1);

namespace App\Exports\PurchaseCreditNotes\Sheets;

use App\Support\SpreadsheetSanitizer;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PurchaseOverviewSheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<string, mixed> $report */
    public function __construct(private readonly array $report) {}

    public function title(): string
    {
        return 'Overview';
    }

    public function headings(): array
    {
        return ['Metric / Filter', 'Value'];
    }

    public function array(): array
    {
        $o = $this->report['overview'];
        $f = $this->report['filters'];

        return [
            ['Report', 'Purchase Credit Note Report (V1 + V2)'],
            ['Reporting Period', $o['period_label']],
            ['From Date', $o['from_date']],
            ['To Date', $o['to_date']],
            ['Vendor Filter', SpreadsheetSanitizer::sanitizeCell($o['supplier_name'])],
            ['Money Effect Filter', strtoupper((string) ($f['money_effect'] ?? 'ALL'))],
            ['Total Active Credit Notes', (int) $o['total_credit_notes']],
            ['Total Affected Vendors', (int) $o['total_affected_vendors']],
            ['Total Affected Purchase Invoices', (int) $o['total_affected_invoices']],
            ['Vendor Credit Issued (Period)', (float) $o['vendor_credit_total']],
            ['Money IN Refunds (Period)', (float) $o['money_in_total']],
            ['Money OUT Payments (Period)', (float) $o['money_out_total']],
            ['Utilized Vendor Credit (Period Notes)', (float) $o['period_utilized_credit']],
            ['Available Vendor Credit (Period Notes)', (float) $o['period_available_credit']],
            ['All-Time Current Available Vendor Credit', (float) $o['all_time_available_credit']],
            ['Generated At', now()->format('Y-m-d H:i:s')],
        ];
    }

    public function columnWidths(): array
    {
        return ['A' => 42, 'B' => 32];
    }

    public function columnFormats(): array
    {
        return ['A' => NumberFormat::FORMAT_TEXT];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '065F46']]],
            11 => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']]],
            15 => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']]],
            16 => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EEF2FF']]],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('A2');
                foreach (['B11', 'B12', 'B13', 'B14', 'B15', 'B16'] as $cell) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('₹#,##0.00');
                }
            },
        ];
    }
}
