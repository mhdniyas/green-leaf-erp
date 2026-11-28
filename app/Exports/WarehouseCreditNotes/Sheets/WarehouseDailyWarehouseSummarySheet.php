<?php

declare(strict_types=1);

namespace App\Exports\WarehouseCreditNotes\Sheets;

use App\Support\SpreadsheetSanitizer;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class WarehouseDailyWarehouseSummarySheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Daily Warehouse-wise';
    }

    public function headings(): array
    {
        return ['Date', 'Warehouse Code', 'Warehouse Name', 'Credit Notes', 'Stock IN Value', 'Stock OUT Value', 'Damage Value', 'Gross Adjustment'];
    }

    public function array(): array
    {
        $data = [];
        foreach ($this->rows as $row) {
            $data[] = [
                ExcelDate::PHPToExcel(Carbon::parse($row['date'])),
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
            '',
            $last >= 2 ? "=SUM(D2:D{$last})" : 0,
            $last >= 2 ? "=SUM(E2:E{$last})" : 0.00,
            $last >= 2 ? "=SUM(F2:F{$last})" : 0.00,
            $last >= 2 ? "=SUM(G2:G{$last})" : 0.00,
            $last >= 2 ? "=SUM(H2:H{$last})" : 0.00,
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return ['A' => 14, 'B' => 16, 'C' => 24, 'D' => 14, 'E' => 16, 'F' => 16, 'G' => 16, 'H' => 18];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_DATE_YYYYMMDD,
            'B' => NumberFormat::FORMAT_TEXT,
            'E' => '₹#,##0.00',
            'F' => '₹#,##0.00',
            'G' => '₹#,##0.00',
            'H' => '₹#,##0.00',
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
                $sheet->setAutoFilter("A1:H{$lastDataRow}");
            },
        ];
    }
}
