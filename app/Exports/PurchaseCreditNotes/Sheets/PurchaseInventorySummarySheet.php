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

class PurchaseInventorySummarySheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Inventory Summary';
    }

    public function headings(): array
    {
        return ['Product Code', 'Product Name', 'Grade', 'Inventory Action', 'Quantity', 'Unit', 'Stock Valuation'];
    }

    public function array(): array
    {
        $data = [];
        foreach ($this->rows as $row) {
            $data[] = [
                SpreadsheetSanitizer::sanitizeCell($row['product_code']),
                SpreadsheetSanitizer::sanitizeCell($row['product_name']),
                SpreadsheetSanitizer::sanitizeCell($row['grade']),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action_label']),
                (float) $row['quantity'],
                SpreadsheetSanitizer::sanitizeCell($row['unit']),
                (float) $row['stock_valuation'],
            ];
        }

        $last = count($data) + 1;
        $data[] = [
            'Grand Total', '', '', '', '', '',
            $last >= 2 ? "=SUM(G2:G{$last})" : 0.00,
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return ['A' => 15, 'B' => 26, 'C' => 10, 'D' => 18, 'E' => 12, 'F' => 8, 'G' => 16];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_TEXT,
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
