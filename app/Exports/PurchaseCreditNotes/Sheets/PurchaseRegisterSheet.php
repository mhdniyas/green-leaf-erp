<?php

declare(strict_types=1);

namespace App\Exports\PurchaseCreditNotes\Sheets;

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

class PurchaseRegisterSheet implements FromArray, WithColumnFormatting, WithColumnWidths, WithEvents, WithHeadings, WithStyles, WithTitle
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
            'Credit Date',
            'Vendor Code',
            'Vendor Name',
            'Invoice #',
            'Credit Note #',
            'Vendor Ref #',
            'Purchaser',
            'Version',
            'Reason',
            'Money Effect',
            'Inv. Action',
            'Total Amount',
            'Utilized Credit',
            'Available Credit',
            'Utilization Status',
            'Created By',
        ];
    }

    public function array(): array
    {
        $data = [];
        foreach ($this->rows as $row) {
            $data[] = [
                $row['credit_date'] !== '' ? ExcelDate::PHPToExcel(Carbon::parse($row['credit_date'])) : '',
                SpreadsheetSanitizer::sanitizeCell($row['vendor_code']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_name']),
                SpreadsheetSanitizer::sanitizeCell($row['invoice_number']),
                SpreadsheetSanitizer::sanitizeCell($row['credit_note_number']),
                SpreadsheetSanitizer::sanitizeCell($row['vendor_credit_note_ref']),
                SpreadsheetSanitizer::sanitizeCell($row['purchaser']),
                SpreadsheetSanitizer::sanitizeCell($row['accounting_version']),
                SpreadsheetSanitizer::sanitizeCell($row['reason']),
                SpreadsheetSanitizer::sanitizeCell($row['money_effect_label']),
                SpreadsheetSanitizer::sanitizeCell($row['inventory_action_label']),
                (float) $row['total_amount'],
                (float) $row['utilized_credit'],
                (float) $row['available_credit'],
                SpreadsheetSanitizer::sanitizeCell($row['utilization_status']),
                SpreadsheetSanitizer::sanitizeCell($row['created_by']),
            ];
        }

        $last = count($data) + 1;
        $data[] = [
            'Grand Total', '', '', '', count($this->rows).' Notes', '', '', '', '', '', '',
            $last >= 2 ? "=SUM(L2:L{$last})" : 0.00,
            $last >= 2 ? "=SUM(M2:M{$last})" : 0.00,
            $last >= 2 ? "=SUM(N2:N{$last})" : 0.00,
            '', '',
        ];

        return $data;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 13, 'B' => 12, 'C' => 24, 'D' => 18, 'E' => 18, 'F' => 16, 'G' => 18, 'H' => 9,
            'I' => 18, 'J' => 16, 'K' => 14, 'L' => 15, 'M' => 15, 'N' => 15, 'O' => 18, 'P' => 16,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_DATE_YYYYMMDD,
            'B' => NumberFormat::FORMAT_TEXT,
            'D' => NumberFormat::FORMAT_TEXT,
            'E' => NumberFormat::FORMAT_TEXT,
            'F' => NumberFormat::FORMAT_TEXT,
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
                $sheet->setAutoFilter("A1:P{$lastDataRow}");
            },
        ];
    }
}
