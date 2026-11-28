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

class WarehouseProductAdjustmentsSheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Product Adjustments';
    }

    public function headings(): array
    {
        return [
            'Business Date',
            'Warehouse Code',
            'Warehouse Name',
            'Credit Note #',
            'Product Code',
            'Product Name',
            'Grade',
            'Action',
            'Qty',
            'Unit',
            'Base Qty',
            'Valuation Rate',
            'Stock IN Value',
            'FIFO Cost',
            'Wastage Ref',
        ];
    }

    public function array(): array
    {
        $data = [];
        foreach ($this->rows as $row) {
            $data[] = [
                $row['business_date'] !== '' ? ExcelDate::PHPToExcel(Carbon::parse($row['business_date'])) : '',
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_code']),
                SpreadsheetSanitizer::sanitizeCell($row['warehouse_name']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['product_code']),
                SpreadsheetSanitizer::sanitizeCell($row['product_name']),
                SpreadsheetSanitizer::sanitizeCell($row['grade']),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action_label']),
                (float) $row['quantity'],
                SpreadsheetSanitizer::sanitizeCell($row['unit']),
                (float) $row['base_qty'],
                (float) $row['valuation_rate'],
                (float) $row['stock_in_value'],
                (float) $row['fifo_cost'],
                SpreadsheetSanitizer::sanitizeCell($row['wastage_ref']),
            ];
        }

        $last = count($data) + 1;
        $data[] = [
            'Grand Total',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            $last >= 2 ? "=SUM(M2:M{$last})" : 0.00,
            $last >= 2 ? "=SUM(N2:N{$last})" : 0.00,
            '',
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 14, 'B' => 15, 'C' => 22, 'D' => 22, 'E' => 15,
            'F' => 24, 'G' => 12, 'H' => 14, 'I' => 11, 'J' => 8,
            'K' => 11, 'L' => 14, 'M' => 16, 'N' => 16, 'O' => 14,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_DATE_YYYYMMDD,
            'B' => NumberFormat::FORMAT_TEXT,
            'D' => NumberFormat::FORMAT_TEXT,
            'E' => NumberFormat::FORMAT_TEXT,
            'L' => '₹#,##0.00',
            'M' => '₹#,##0.00',
            'N' => '₹#,##0.00',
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
                $sheet->setAutoFilter("A1:O{$lastDataRow}");
            },
        ];
    }
}
