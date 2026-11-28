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

class WarehouseSummarySheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Warehouse-wise Summary';
    }

    public function headings(): array
    {
        return ['Warehouse Code', 'Warehouse Name', 'Credit Notes', 'Stock IN Value', 'Stock OUT Value', 'Damage Value', 'Gross Adjustment'];
    }

    public function array(): array
    {
        $data = [];
        foreach ($this->rows as $row) {
            $data[] = [
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                (int) $row['credit_notes_count'],
                (float) $row['stock_in_value'],
                (float) $row['stock_out_value'],
                (float) $row['damage_value'],
                (float) $row['gross_adjustment_value'],
            ];
        }

        $last = count($data) + 1;
        $data[] = [
            'Grand Total',
            '',
            $last >= 2 ? "=SUM(C2:C{$last})" : 0,
            $last >= 2 ? "=SUM(D2:D{$last})" : 0.00,
            $last >= 2 ? "=SUM(E2:E{$last})" : 0.00,
            $last >= 2 ? "=SUM(F2:F{$last})" : 0.00,
            $last >= 2 ? "=SUM(G2:G{$last})" : 0.00,
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 26, 'C' => 14, 'D' => 16, 'E' => 16, 'F' => 16, 'G' => 18];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT,
            'D' => '₹#,##0.00',
            'E' => '₹#,##0.00',
            'F' => '₹#,##0.00',
            'G' => '₹#,##0.00',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        $totalRow = count($this->rows) + 2;

        return [
            1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '065F46']]],
            $totalRow => ['font' => ['bold' => true], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'ECFDF5']]],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $sheet->freezePane('A2');
                $lastDataRow = max(1, count($this->rows) + 1);
                $sheet->setAutoFilter("A1:G{$lastDataRow}");
            },
        ];
    }
}
