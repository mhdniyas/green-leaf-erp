<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Purchase Credit Note Report — Summary</title>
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
        .kpi-table td { width: 20%; background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px 5px; text-align: center; }
        .kpi-label { font-size: 6.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .kpi-value { font-size: 9.5px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .section-title { font-size: 9.5px; font-weight: bold; color: #065f46; text-transform: uppercase; border-bottom: 1px solid #a7f3d0; padding-bottom: 3px; margin-top: 12px; margin-bottom: 6px; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background-color: #065f46; color: #ffffff; font-size: 7px; text-transform: uppercase; padding: 4px 5px; border: 1px solid #065f46; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 3.5px 5px; border: 1px solid #cbd5e1; font-size: 7.5px; }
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
                                <div class="report-title">Purchase Credit Note Report — Summary (V1 + V2)</div>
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
            <span><strong>Vendor:</strong> {{ $o['supplier_name'] }}</span>
            <span><strong>All-Time Open Vendor Credit:</strong> ₹{{ number_format((float) $o['all_time_available_credit'], 2) }}</span>
        </div>
    </div>

    <table class="kpi-table">
        <tr>
            <td><div class="kpi-label">Active Notes</div><div class="kpi-value">{{ $o['total_credit_notes'] }} ({{ $o['total_affected_vendors'] }} Vendors)</div></td>
            <td><div class="kpi-label">Vendor Credit</div><div class="kpi-value" style="color: #059669;">₹{{ number_format((float) $o['vendor_credit_total'], 2) }}</div></td>
            <td><div class="kpi-label">Money IN</div><div class="kpi-value" style="color: #1d4ed8;">₹{{ number_format((float) $o['money_in_total'], 2) }}</div></td>
            <td><div class="kpi-label">Money OUT</div><div class="kpi-value" style="color: #b45309;">₹{{ number_format((float) $o['money_out_total'], 2) }}</div></td>
            <td><div class="kpi-label">Period Avail. Credit</div><div class="kpi-value">₹{{ number_format((float) $o['period_available_credit'], 2) }}</div></td>
        </tr>
    </table>

    <div class="section-title">Section A — Daily Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th class="text-right">Vendors</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Vendor Credit</th>
                <th class="text-right">Money IN</th>
                <th class="text-right">Money OUT</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['daily_summary'] as $row)
                <tr>
                    <td>{{ $row['formatted_date'] }}</td>
                    <td class="text-right">{{ $row['vendors_count'] }}</td>
                    <td class="text-right">{{ $row['invoices_count'] }}</td>
                    <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td>Grand Total</td>
                <td class="text-right">—</td>
                <td class="text-right">—</td>
                <td class="text-right">{{ $o['total_credit_notes'] }}</td>
                <td class="text-right">₹{{ number_format((float) $o['vendor_credit_total'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['money_in_total'], 2) }}</td>
                <td class="text-right">₹{{ number_format((float) $o['money_out_total'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="section-title">Section B — Vendor-wise Period Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Code</th>
                <th>Vendor Name</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Vendor Credit</th>
                <th class="text-right">Money IN</th>
                <th class="text-right">Money OUT</th>
                <th class="text-right">Utilized</th>
                <th class="text-right">Available</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['vendor_summary'] as $row)
                <tr>
                    <td class="mono">{{ $row['vendor_code'] }}</td>
                    <td>{{ $row['vendor_name'] }}</td>
                    <td class="text-right">{{ $row['invoices_count'] }}</td>
                    <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['utilized_credit'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['available_credit'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align: center; color: #64748b;">No active purchase credit notes in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Section C — Daily Vendor-wise Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th>Vendor</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Vendor Credit</th>
                <th class="text-right">Money IN</th>
                <th class="text-right">Money OUT</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['daily_vendor_grouped'] as $group)
                @foreach ($group['rows'] as $row)
                    <tr>
                        <td>{{ $row['formatted_date'] }}</td>
                        <td>{{ $row['vendor_name'] }} ({{ $row['vendor_code'] }})</td>
                        <td class="text-right">{{ $row['invoices_count'] }}</td>
                        <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                    </tr>
                @endforeach
                <tr class="subtotal-row">
                    <td colspan="2">Daily Subtotal — {{ $group['formatted_date'] }}</td>
                    <td class="text-right">{{ $group['subtotal_invoices'] }}</td>
                    <td class="text-right">{{ $group['subtotal_notes'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_vendor_credit'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_money_in'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $group['subtotal_money_out'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align: center; color: #64748b;">No daily vendor-wise records.</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Section D — Purchaser-wise Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Purchaser</th>
                <th class="text-right">Vendors</th>
                <th class="text-right">Bills</th>
                <th class="text-right">Notes</th>
                <th class="text-right">Vendor Credit</th>
                <th class="text-right">Money IN</th>
                <th class="text-right">Money OUT</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($report['purchaser_summary'] as $row)
                <tr>
                    <td>{{ $row['purchaser_name'] }}</td>
                    <td class="text-right">{{ $row['vendors_count'] }}</td>
                    <td class="text-right">{{ $row['invoices_count'] }}</td>
                    <td class="text-right">{{ $row['credit_notes_count'] }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                    <td class="text-right">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="7" style="text-align: center; color: #64748b;">No purchaser records in this period.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if (! empty($report['inventory_summary']))
        <div class="section-title">Section E — Inventory Adjustment Summary (Separate from Cash/Vendor Credit)</div>
        <table class="data-table">
            <thead>
                <tr>
                    <th>SKU</th>
                    <th>Product</th>
                    <th>Grade</th>
                    <th>Action</th>
                    <th class="text-right">Qty</th>
                    <th class="text-right">Stock Valuation</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['inventory_summary'] as $row)
                    <tr>
                        <td class="mono">{{ $row['product_code'] }}</td>
                        <td>{{ $row['product_name'] }}</td>
                        <td>{{ $row['grade'] }}</td>
                        <td>{{ $row['inventory_action_label'] }}</td>
                        <td class="text-right">{{ number_format((float) $row['quantity'], 2) }} {{ $row['unit'] }}</td>
                        <td class="text-right">₹{{ number_format((float) $row['stock_valuation'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <script type="text/php">
        if (isset($pdf)) {
            $text = "Page " . $PAGE_NUM . " of " . $PAGE_COUNT;
            $font = $fontMetrics->get_font("DejaVu Sans", "normal");
            $size = 7.5;
            $color = array(0.45, 0.5, 0.55);
            $y = $pdf->get_height() - 20;
            $pdf->page_text($pdf->get_width() - 85, $y, $text, $font, $size, $color);
            $pdf->page_text(24, $y, "Green Leaf ERP — Purchase Credit Note Summary Report", $font, $size, $color);
        }
    </script>
</body>
</html>
