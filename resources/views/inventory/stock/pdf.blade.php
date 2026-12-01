<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Stock Levels — {{ $date }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f172a; }
        h1 { font-size: 16px; margin: 0 0 4px 0; }
        .meta { font-size: 10px; color: #475569; margin-bottom: 12px; }
        .summary { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .summary td { border: 1px solid #cbd5e1; padding: 6px 8px; font-weight: bold; }
        table.stock { width: 100%; border-collapse: collapse; }
        table.stock th, table.stock td { border: 1px solid #cbd5e1; padding: 5px 6px; text-align: left; }
        table.stock th { background: #f1f5f9; font-size: 9px; text-transform: uppercase; }
        .num { text-align: right; font-family: DejaVu Sans Mono, monospace; }
        .neg { color: #be123c; font-weight: bold; }
        .low { color: #b45309; font-weight: bold; }
    </style>
</head>
<body>
    <h1>Green Leaf ERP — Stock Levels</h1>
    <div class="meta">
        Date: <strong>{{ $date }}</strong>
        @if($warehouseName) | Warehouse: <strong>{{ $warehouseName }}</strong> @else | Warehouse: <strong>All Warehouses</strong> @endif
        @if($categoryName) | Category: <strong>{{ $categoryName }}</strong> @endif
        @if($search !== '') | Search: <strong>{{ $search }}</strong> @endif
        | Stock Filter: <strong>{{ ($nonZeroOnly ?? true) ? 'Non-Zero Stock Only' : 'All Products (Including Zero)' }}</strong>
        @if(!empty($sort)) | Sort: <strong>{{ $sort }}</strong> @endif
        | Products: <strong>{{ $productGroups->count() }}</strong>
    </div>

    <table class="summary">
        <tr>
            <td>Negative Stock: {{ $negativeProductCount }}</td>
            <td>Below Buffer: {{ $belowBufferProductCount }}</td>
            <td>Carryover Enabled: {{ $carryoverProductCount }}</td>
            <td>Counted Wastage: {{ number_format((float) $adjustmentTotals->wastage_qty, 3) }} kg</td>
            <td>Old Stock Added: {{ number_format((float) $adjustmentTotals->old_stock_qty, 3) }} kg</td>
        </tr>
    </table>

    <table class="stock">
        <thead>
            <tr>
                <th>SKU</th>
                <th>Product</th>
                <th>Category</th>
                <th class="num">Buffer</th>
                <th class="num">Sorted</th>
                <th class="num">Mixed</th>
                <th class="num">Total</th>
                <th>Grades</th>
            </tr>
        </thead>
        <tbody>
            @foreach($productGroups as $grades)
                @php
                    $first = $grades->first();
                    $total = (float) $grades->sum('current_stock');
                    $sorted = (float) $grades->reject(fn ($e) => in_array($e->grade, ['Unsorted', 'U'], true))->sum('current_stock');
                    $unsorted = (float) $grades->filter(fn ($e) => in_array($e->grade, ['Unsorted', 'U'], true))->sum('current_stock');
                    $buffer = (float) ($first->buffer_qty ?? 0);
                    $unit = $first->product_unit ?: 'kg';
                    $cls = $total < -0.001 ? 'neg' : ($buffer > 0 && $total < $buffer ? 'low' : '');
                    $breakdown = $grades->map(fn ($e) => (in_array($e->grade, ['Unsorted', 'U', 'MIXED'], true) ? 'Mixed' : $e->grade).': '.number_format((float) $e->current_stock, 2))->implode(', ');
                @endphp
                <tr>
                    <td>{{ $first->product_sku }}</td>
                    <td>{{ $first->product_name }}</td>
                    <td>{{ $first->category_name ?? 'Other' }}</td>
                    <td class="num">{{ $buffer > 0 ? number_format($buffer, 2).' '.$unit : '-' }}</td>
                    <td class="num">{{ number_format($sorted, 2) }}</td>
                    <td class="num">{{ number_format($unsorted, 2) }}</td>
                    <td class="num {{ $cls }}">{{ number_format($total, 2) }} {{ $unit }}</td>
                    <td>{{ $breakdown }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
