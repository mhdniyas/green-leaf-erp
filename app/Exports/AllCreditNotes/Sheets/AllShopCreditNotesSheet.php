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

class AllShopCreditNotesSheet implements FromArray, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Shop Credit Notes';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Credit Note Date',
            'Shop Code',
            'Shop Name',
            'Invoice #',
            'Credit Note #',
            'Reason',
            'Credit Amount (INR)',
            'Status',
            'Approved By',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        return array_map(fn (array $r): array => [
            (string) ($r['credit_note_date'] ?? ''),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['shop_code'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['shop_name'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['invoice_number'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['credit_note_number'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['reason'] ?? '')),
            round((float) ($r['credit_amount'] ?? 0), 2),
            ucfirst((string) ($r['status'] ?? 'approved')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['applied_by'] ?? 'System')),
        ], $this->rows);
    }

    /**
     * @return array<string, int|float>
     */
    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 14, 'C' => 26, 'D' => 22, 'E' => 18, 'F' => 22, 'G' => 18, 'H' => 14, 'I' => 20];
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
