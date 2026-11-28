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

class AllShopInvoiceReconciliationSheet implements FromArray, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function __construct(private readonly array $rows) {}

    public function title(): string
    {
        return 'Shop Invoice Reconciliation';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Invoice #',
            'Invoice Date',
            'Shop Code',
            'Shop Name',
            'Original Invoice (INR)',
            'Period Credit (INR)',
            'Cumulative Credit (INR)',
            'Cumulative Debit (INR)',
            'Effective Net Bill (INR)',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        return array_map(fn (array $r): array => [
            SpreadsheetSanitizer::sanitizeCell((string) ($r['invoice_number'] ?? '')),
            (string) ($r['invoice_date'] ?? ''),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['shop_code'] ?? '')),
            SpreadsheetSanitizer::sanitizeCell((string) ($r['shop_name'] ?? '')),
            round((float) ($r['original_invoice_amount'] ?? 0), 2),
            round((float) ($r['period_credit_amount'] ?? 0), 2),
            round((float) ($r['cumulative_credit_amount'] ?? 0), 2),
            round((float) ($r['cumulative_debit_amount'] ?? 0), 2),
            round((float) ($r['effective_net_bill'] ?? 0), 2),
        ], $this->rows);
    }

    /**
     * @return array<string, int|float>
     */
    public function columnWidths(): array
    {
        return ['A' => 18, 'B' => 14, 'C' => 14, 'D' => 26, 'E' => 20, 'F' => 18, 'G' => 20, 'H' => 20, 'I' => 20];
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
