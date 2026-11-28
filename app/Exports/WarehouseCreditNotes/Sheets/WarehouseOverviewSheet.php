<?php

declare(strict_types=1);

namespace App\Exports\WarehouseCreditNotes\Sheets;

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

class WarehouseOverviewSheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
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
            ['Report', 'Warehouse Credit Note Report (Stock Valuation)'],
            ['Reporting Period', $o['period_label']],
            ['From Date', $o['from_date']],
            ['To Date', $o['to_date']],
            ['Warehouse Filter', SpreadsheetSanitizer::sanitizeCell($o['warehouse_name'])],
            ['Inventory Action Filter', strtoupper((string) ($f['inventory_action'] ?? 'ALL'))],
            ['Total Active Credit Notes', (int) $o['total_credit_notes']],
            ['Total Affected Warehouses', (int) $o['total_affected_warehouses']],
            ['Stock IN Valuation (INR)', (float) $o['stock_in_value']],
            ['Stock OUT Valuation (FIFO INR)', (float) $o['stock_out_value']],
            ['Damage Valuation (FIFO INR)', (float) $o['damage_value']],
            ['Gross Adjustment Value (INR)', (float) $o['gross_adjustment_value']],
            ['Net Stock Valuation Movement (INR)', (float) $o['net_movement_value']],
            ['Generated At', now()->format('Y-m-d H:i:s')],
        ];
    }

    public function columnWidths(): array
    {
        return ['A' => 36, 'B' => 32];
    }

    public function columnFormats(): array
    {
        return ['A' => NumberFormat::FORMAT_TEXT];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '065F46']]],
            13 => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']]],
            14 => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']]],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('A2');
                foreach (['B10', 'B11', 'B12', 'B13', 'B14'] as $cell) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('₹#,##0.00');
                }
            },
        ];
    }
}
