<?php

declare(strict_types=1);

namespace App\Exports\AllCreditNotes\Sheets;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AllDailyConsolidatedSheet implements FromArray, WithColumnWidths, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $totals
     */
    public function __construct(
        private readonly array $rows,
        private readonly array $totals,
    ) {}

    public function title(): string
    {
        return 'Daily Consolidated';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Date',
            'Shop Notes',
            'Shop Credit (INR)',
            'Warehouse Notes',
            'Stock IN (INR)',
            'Stock OUT (INR)',
            'Damage (INR)',
            'Gross WH Adj. (INR)',
            'Purchase Notes',
            'Vendor Credit (INR)',
            'Money IN (INR)',
            'Money OUT (INR)',
            'Total Notes',
        ];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public function array(): array
    {
        $out = [];
        foreach ($this->rows as $r) {
            $out[] = [
                $r['date'],
                (int) $r['shop_count'],
                (float) $r['shop_amount'],
                (int) $r['warehouse_count'],
                (float) $r['warehouse_in'],
                (float) $r['warehouse_out'],
                (float) $r['warehouse_damage'],
                (float) $r['warehouse_gross'],
                (int) $r['purchase_count'],
                (float) $r['purchase_vendor_credit'],
                (float) $r['purchase_money_in'],
                (float) $r['purchase_money_out'],
                (int) $r['total_count'],
            ];
        }

        $out[] = [
            'Period Total',
            (int) $this->totals['shop_count'],
            (float) $this->totals['shop_amount'],
            (int) $this->totals['warehouse_count'],
            (float) $this->totals['warehouse_in'],
            (float) $this->totals['warehouse_out'],
            (float) $this->totals['warehouse_damage'],
            (float) $this->totals['warehouse_gross'],
            (int) $this->totals['purchase_count'],
            (float) $this->totals['purchase_vendor_credit'],
            (float) $this->totals['purchase_money_in'],
            (float) $this->totals['purchase_money_out'],
            (int) $this->totals['total_count'],
        ];

        return $out;
    }

    /**
     * @return array<string, int|float>
     */
    public function columnWidths(): array
    {
        return [
            'A' => 14, 'B' => 12, 'C' => 18, 'D' => 16, 'E' => 16, 'F' => 16,
            'G' => 15, 'H' => 19, 'I' => 15, 'J' => 19, 'K' => 16, 'L' => 16, 'M' => 13,
        ];
    }

    /**
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:M1');
        $lastRow = count($this->rows) + 2;

        return [
            1 => ['font' => ['bold' => true]],
            $lastRow => ['font' => ['bold' => true]],
        ];
    }
}
