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

class WarehouseRegisterSheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
{
    /** @param array<int, array<string, mixed>> $rows */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Credit Note Register';
    }

    public function headings(): array
    {
        return [
            'Business Date',
            'Warehouse Code',
            'Warehouse Name',
            'Credit Note #',
            'Action',
            'Reason',
            'Journal Entry #',
            'Finalized By',
            'Stock IN Value',
            'Stock OUT Value',
            'Damage Value',
            'Gross Adjustment',
            'Status',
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
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action_label']),
                SpreadsheetSanitizer::sanitizeCell($row['reason']),
                SpreadsheetSanitizer::sanitizeCell($row['journal_entry_ref']),
                SpreadsheetSanitizer::sanitizeCell($row['finalized_by']),
                (float) $row['stock_in_value'],
                (float) $row['stock_out_value'],
                (float) $row['damage_value'],
                (float) $row['gross_adjustment_value'],
                SpreadsheetSanitizer::sanitizeCell($row['status']),
            ];
        }

        $last = count($data) + 1;
        $data[] = [
            'Grand Total',
            '',
            '',
            count($this->rows).' Notes',
            '',
            '',
            '',
            '',
            $last >= 2 ? "=SUM(I2:I{$last})" : 0.00,
            $last >= 2 ? "=SUM(J2:J{$last})" : 0.00,
            $last >= 2 ? "=SUM(K2:K{$last})" : 0.00,
            $last >= 2 ? "=SUM(L2:L{$last})" : 0.00,
            '',
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 14, 'B' => 16, 'C' => 24, 'D' => 22, 'E' => 16, 'F' => 20,
            'G' => 16, 'H' => 18, 'I' => 16, 'J' => 16, 'K' => 16, 'L' => 18, 'M' => 12,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_DATE_YYYYMMDD,
            'B' => NumberFormat::FORMAT_TEXT,
            'D' => NumberFormat::FORMAT_TEXT,
            'G' => NumberFormat::FORMAT_TEXT,
            'I' => '₹#,##0.00',
            'J' => '₹#,##0.00',
            'K' => '₹#,##0.00',
            'L' => '₹#,##0.00',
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
                $sheet->setAutoFilter("A1:M{$lastDataRow}");
            },
        ];
    }
}
