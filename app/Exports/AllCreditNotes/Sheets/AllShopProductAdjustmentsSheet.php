<?php

declare(strict_types=1);

namespace App\Exports\AllCreditNotes\Sheets;

use App\Support\SpreadsheetSanitizer;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AllShopProductAdjustmentsSheet implements FromArray, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Shop Product Adjustments';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Credit Note Date',
            'Shop Name',
            'Credit Note #',
            'Invoice #',
            'Product',
            'SKU',
            'Qty / Mode',
            'Unit Price (INR)',
            'Line Credit (INR)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        return array_map(fn (array $r): array => [
            (string) ($r['reporting_date'] ?? ''),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['shop_name'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['credit_note_number'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['invoice_number'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['product_name'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['product_code'] ?? '')),
            (float) ($r['quantity'] ?? 0),
            round((float) ($r['corrected_rate'] ?? 0), 2),
            round((float) ($r['credit_amount'] ?? 0), 2),
        ], $this->rows);
    }

    /**
     * @return array<string, int|float>
     */
    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 24, 'C' => 18, 'D' => 18, 'E' => 28, 'F' => 16, 'G' => 14, 'H' => 16, 'I' => 18];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:I1');

        return [1 => ['font' => ['bold' => true]]];
    }
}
