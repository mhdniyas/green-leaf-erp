<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Warehouse Credit Note Report — Summary</title>
    <style>
        @page { margin: 22px 24px 32px 24px; size: a4 portrait; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 8.5px; line-height: 1.35; margin: 0; padding: 0; }
        .w-full { width: 100%; border-collapse: collapse; }
        .text-right { text-align: right; }
        .mono { font-family: DejaVu Sans Mono, DejaVu Sans, monospace; }
        .report-header { border-bottom: 2px solid #059669; padding-bottom: 8px; margin-bottom: 10px; }
        .brand-title { font-size: 13px; font-weight: bold; color: #059669; text-transform: uppercase; letter-spacing: 0.06em; }
        .report-title { font-size: 11px; font-weight: bold; color: #0f172a; text-transform: uppercase; margin-top: 2px; }
        .meta-bar { margin-top: 6px; padding-top: 5px; border-top: 1px solid #e2e8f0; font-size: 7.5px; color: #475569; }
        .meta-bar span { margin-right: 12px; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .kpi-table td { width: 20%; background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px; text-align: center; }
        .kpi-label { font-size: 6.8px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .kpi-value { font-size: 10px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .section-title { font-size: 9.5px; font-weight: bold; color: #065f46; text-transform: uppercase; border-bottom: 1px solid #a7f3d0; padding-bottom: 3px; margin-top: 12px; margin-bottom: 6px; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background-color: #065f46; color: #ffffff; font-size: 7.2px; text-transform: uppercase; padding: 5px; border: 1px solid #065f46; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 4px 5px; border: 1px solid #cbd5e1; font-size: 7.8px; }
        .subtotal-row td { background-color: #f1f5f9; font-weight: bold; }
        .grand-total-row td { background-color: #ecfdf5; font-weight: bold; color: #065f46; border-top: 2px solid #059669; }
    </style>
</head>
<body>
    @php
        $logoPath = public_path('images/greenleaf-logo.png');
        $logoDataUri = file_exists($logoPath) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath)) : null;
        $o = $report['overview'];
    @endphp

    <div class="report-header">
        <table class="w-full">
            <tr>
                <td style="width: 65%; vertical-align: middle;">
                    <table>
                        <tr>
                            @if ($logoDataUri)
                                <td style="padding-right: 8px; vertical-align: middle;">
                                    <img src="{{ $logoDataUri }}" alt="Green Leaf" style="height: 28px;">
                                </td>
                            @endif
                            <td style="vertical-align: middle;">
                                <div class="brand-title">Green Leaf ERP</div>
                                <div class="report-title">Warehouse Credit Note Report — Summary (Stock Valuation)</div>
                            </td>
                        </tr>
                    </table>
                </td>
                <td class="text-right" style="width: 35%; vertical-align: middle; font-size: 7.5px; color: #64748b;">
                    <div><strong>Generated:</strong> {{ now()->format('d M Y, h:i A') }}</div>
                    <div><strong>Timezone:</strong> {{ config('app.timezone') }}</div>
                </td>
            </tr>
        </table>
        <div class="meta-bar">
            <span><strong>Period:</strong> {{ $o['period_label'] }}</span>
            <span><strong>Warehouse:</strong> {{ $o['warehouse_name'] }}</span>
            <span><strong>Note:</strong> Stock valuation &amp; journal adjustments (not cash credit)</span>
        </div>
    </div>

    <table class="kpi-table">
        <tr>
            <td><div class="kpi-label">Active Notes</div><div class="kpi-value">{{ $o['total_credit_notes'] }} ({{ $o['total_affected_warehouses'] }} WH)</div></td>
            <td><div class="kpi-label">Stock IN Value</div><div class="kpi-value" style="color: #059669;">₹{{ number_format((float) $o['stock_in_value'], 2) }}</div></td>
            <td><div class="kpi-label">Stock OUT (FIFO)</div><div class="kpi-value" style="color: #b45309;">₹{{ number_format((float) $o['stock_out_value'], 2) }}</div></td>
            <td><div class="kpi-label">Damage (FIFO)</div><div class="kpi-value" style="color: #be123c;">₹{{ number_format((float) $o['damage_value'], 2) }}</div></td>
            <td><div class="kpi-label">Net Stock Movement</div><div class="kpi-value">₹{{ number_format((float) $o['net_movement_value'], 2) }}</div></td>
        </tr>
    </table>

    <div class="section-title">Section A — Daily Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th class="text-right">Warehouses</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Stock IN</th>
                <th class="text-right">Stock OUT</th>
                <th class="text-right">Damage</th>
                <th class="text-right">Gross Adj.</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['daily_summary'] as $row)
                <tr>
                    <td>{{ $row['formatted_date'] }}</td>
                    <td class="text-right">{{ $row['warehouses_count'] }}</td>
                    <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td>Grand Total</td>
                <td class="text-right">—</td>
                <td class="text-right">{{ $o['total_credit_notes'] }}</td>
                <td class="text-right">₹{{ number_format((float) $o['stock_in_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['stock_out_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['damage_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="section-title">Section B — Warehouse-wise Period Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Code</th>
                <th>Warehouse Name</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Stock IN</th>
                <th class="text-right">Stock OUT</th>
                <th class="text-right">Damage</th>
                <th class="text-right">Gross Adj.</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['warehouse_summary'] as $row)
                <tr>
                    <td class="mono">{{ $row['warehouse_code'] }}</td>
                    <td>{{ $row['warehouse_name'] }}</td>
                    <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align: center; color: #64748b;">No active warehouse credit notes in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Section C — Daily Warehouse-wise Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th>Warehouse</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Stock IN</th>
                <th class="text-right">Stock OUT</th>
                <th class="text-right">Damage</th>
                <th class="text-right">Gross Adj.</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['daily_warehouse_grouped'] as $group)
                @foreach ($group['rows'] as $row)
                    <tr>
                        <td>{{ $row['formatted_date'] }}</td>
                        <td>{{ $row['warehouse_name'] }} ({{ $row['warehouse_code'] }})</td>
                        <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                    </tr>
                @endforeach
                <tr class="subtotal-row">
                    <td colspan="2">Daily Subtotal — {{ $group['formatted_date'] }}</td>
                    <td class="text-right">{{ $group['subtotal_notes'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_in'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_out'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_damage'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_gross'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align: center; color: #64748b;">No daily warehouse-wise credit notes in this period.</td></tr>
            @endforelse
            <tr class="grand-total-row">
                <td colspan="2">Period Grand Total</td>
                <td class="text-right">{{ $o['total_credit_notes'] }}</td>
                <td class="text-right">₹{{ number_format((float) $o['stock_in_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['stock_out_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['damage_value'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <script type="text/php">
        if (isset($pdf)) {
            $text = "Page " . $PAGE_NUM . " of " . $PAGE_COUNT;
            $font = $fontMetrics->get_font("DejaVu Sans", "normal");
            $size = 7.5;
            $color = array(0.45, 0.5, 0.55);
            $y = $pdf->get_height() - 20;
            $pdf->page_text($pdf->get_width() - 85, $y, $text, $font, $size, $color);
            $pdf->page_text(24, $y, "Green Leaf ERP — Warehouse Credit Note Summary Report", $font, $size, $color);
        }
    </script>
</body>
</html>
