<?php

declare(strict_types=1);

namespace App\Exports\Inventory;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockLevelsExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStyles
{
    /**
     * @param  Collection<int|string, Collection<int, object>>  $productGroups
     */
    public function __construct(
        private readonly Collection $productGroups,
    ) {}

    public function collection(): Collection
    {
        return $this->productGroups->values();
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'SKU',
            'Product Name',
            'Category',
            'Unit',
            'Buffer Target',
            'Total Stock',
            'Sorted Stock',
            'Mixed / Unsorted',
            'Grade Breakdown',
            'Status',
        ];
    }

    /**
     * @param  Collection<int, object>  $grades
     * @return array<int, string|float>
     */
    public function map($grades): array
    {
        $first = $grades->first();
        $totalStock = round((float) $grades->sum(fn (object $e): float => (float) $e->current_stock), 3);
        $sortedStock = round((float) $grades->reject(fn (object $e): bool => in_array($e->grade, ['Unsorted', 'U'], true))->sum('current_stock'), 3);
        $unsortedStock = round((float) $grades->filter(fn (object $e): bool => in_array($e->grade, ['Unsorted', 'U'], true))->sum('current_stock'), 3);
        $bufferQty = round((float) ($first->buffer_qty ?? 0), 3);

        $status = 'Normal';
        if ($totalStock < -0.001) {
            $status = 'Negative Stock';
        } elseif ($bufferQty > 0 && $totalStock < $bufferQty) {
            $status = 'Below Buffer';
        }

        $breakdown = $grades->map(function (object $entry): string {
            $label = in_array($entry->grade, ['Unsorted', 'U', 'MIXED'], true) ? 'Mixed' : 'Grade '.$entry->grade;

            return $label.': '.number_format((float) $entry->current_stock, 3);
        })->implode(' | ');

        return [
            self::sanitizeCell((string) ($first->product_sku ?? '')),
            self::sanitizeCell((string) $first->product_name),
            self::sanitizeCell((string) ($first->category_name ?? 'Other')),
            self::sanitizeCell((string) ($first->product_unit ?: 'kg')),
            $bufferQty,
            $totalStock,
            $sortedStock,
            $unsortedStock,
            self::sanitizeCell($breakdown),
            $status,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public static function sanitizeCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
