<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Warehouse Credit Note Report — Detailed</title>
    <style>
        @page { margin: 22px 24px 32px 24px; size: a4 portrait; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 8px; line-height: 1.35; margin: 0; padding: 0; }
        .w-full { width: 100%; border-collapse: collapse; }
        .text-right { text-align: right; }
        .font-bold { font-weight: bold; }
        .mono { font-family: DejaVu Sans Mono, DejaVu Sans, monospace; }
        .report-header { border-bottom: 2px solid #059669; padding-bottom: 8px; margin-bottom: 10px; }
        .brand-title { font-size: 13px; font-weight: bold; color: #059669; text-transform: uppercase; letter-spacing: 0.06em; }
        .report-title { font-size: 11px; font-weight: bold; color: #0f172a; text-transform: uppercase; margin-top: 2px; }
        .meta-bar { margin-top: 6px; padding-top: 5px; border-top: 1px solid #e2e8f0; font-size: 7.5px; color: #475569; }
        .meta-bar span { margin-right: 12px; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .kpi-table td { width: 20%; background: #f8fafc; border: 1px solid #cbd5e1; padding: 6px 6px; text-align: center; }
        .kpi-label { font-size: 6.8px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .kpi-value { font-size: 10px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .date-banner { background-color: #065f46; color: #ffffff; padding: 5px 8px; font-size: 8.5px; font-weight: bold; margin-top: 10px; margin-bottom: 6px; }
        .wh-banner { background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 4px 8px; font-size: 8px; font-weight: bold; margin-top: 6px; margin-bottom: 4px; }
        .note-block { border: 1px solid #cbd5e1; margin-bottom: 8px; padding: 6px; }
        .data-table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background-color: #0f172a; color: #ffffff; font-size: 6.8px; text-transform: uppercase; padding: 4px 4px; border: 1px solid #0f172a; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 3.5px 4px; border: 1px solid #cbd5e1; font-size: 7.2px; vertical-align: top; }
        .subtotal-bar { background-color: #f1f5f9; border: 1px solid #cbd5e1; padding: 4px 8px; font-size: 7.8px; font-weight: bold; margin-top: 4px; margin-bottom: 6px; page-break-inside: avoid; }
        .grand-total-bar { background-color: #0f172a; color: #ffffff; padding: 7px 10px; font-size: 8.5px; font-weight: bold; margin-top: 12px; page-break-inside: avoid; }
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
                                <div class="report-title">Warehouse Credit Note Report — Detailed (Stock Valuation)</div>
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
            <span><strong>Scope:</strong> Active Stock Adjustments Only</span>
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

    @forelse ($report['date_groups'] as $dateGroup)
        <div class="date-banner">
            <table class="w-full" style="color: #ffffff;">
                <tr>
                    <td>Business Date: {{ $dateGroup['formatted_date'] }}</td>
                    <td class="text-right">{{ $dateGroup['subtotal_notes'] }} Notes &bull; IN: ₹{{ number_format((float) $dateGroup['subtotal_in'], 2) }} &bull; OUT: ₹{{ number_format((float) $dateGroup['subtotal_out'], 2) }} &bull; Damage: ₹{{ number_format((float) $dateGroup['subtotal_damage'], 2) }}</td>
                </tr>
            </table>
        </div>

        @foreach ($dateGroup['warehouses'] as $whGroup)
            <div class="wh-banner">
                <table class="w-full" style="color: #065f46;">
                    <tr>
                        <td>Warehouse: {{ $whGroup['warehouse_name'] }} ({{ $whGroup['warehouse_code'] }})</td>
                        <td class="text-right">{{ $whGroup['subtotal_notes'] }} Notes &bull; Gross Adjustment: ₹{{ number_format((float) $whGroup['subtotal_gross'], 2) }}</td>
                    </tr>
                </table>
            </div>

            @foreach ($whGroup['notes'] as $note)
                <div class="note-block">
                    <table class="w-full" style="font-size: 7.5px; margin-bottom: 3px;">
                        <tr>
                            <td>
                                <strong>CN #:</strong> <span class="mono">{{ $note['credit_note_number'] }}</span>
                                &nbsp;|&nbsp; <strong>Action:</strong> {{ $note['inventory_action_label'] }}
                                &nbsp;|&nbsp; <strong>Reason:</strong> {{ $note['reason'] }}
                                &nbsp;|&nbsp; <strong>Journal:</strong> <span class="mono">{{ $note['journal_entry_ref'] }}</span>
                            </td>
                            <td class="text-right">
                                <strong>Finalized:</strong> {{ $note['finalized_by'] }} ({{ $note['finalized_at'] }})
                            </td>
                        </tr>
                        @if ($note['remarks'] !== '')
                            <tr><td colspan="2" style="color: #475569; font-style: italic;">Remarks: {{ $note['remarks'] }}</td></tr>
                        @endif
                    </table>

                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Product</th>
                                <th>Grade</th>
                                <th>Action</th>
                                <th class="text-right">Qty</th>
                                <th class="text-right">Base Qty</th>
                                <th class="text-right">Val. Rate</th>
                                <th class="text-right">Stock IN</th>
                                <th class="text-right">FIFO Cost</th>
                                <th>Wastage</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($note['items'] as $item)
                                <tr>
                                    <td class="mono">{{ $item['product_code'] }}</td>
                                    <td>{{ $item['product_name'] }}</td>
                                    <td>{{ $item['grade'] }}</td>
                                    <td>{{ $item['inventory_action_label'] }}</td>
                                    <td class="text-right">{{ number_format((float) $item['quantity'], 2) }} {{ $item['unit'] }}</td>
                                    <td class="text-right">{{ number_format((float) $item['base_qty'], 2) }}</td>
                                    <td class="text-right">₹{{ number_format((float) $item['valuation_rate'], 2) }}</td>
                                    <td class="text-right">₹{{ number_format((float) $item['stock_in_value'], 2) }}</td>
                                    <td class="text-right">₹{{ number_format((float) $item['fifo_cost'], 2) }}</td>
                                    <td class="mono">{{ $item['wastage_ref'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endforeach
    @empty
        <div style="padding: 20px; text-align: center; border: 1px solid #cbd5e1; color: #64748b;">
            No active warehouse credit notes found for the selected reporting period and filters.
        </div>
    @endforelse

    <div class="grand-total-bar">
        <table class="w-full" style="color: #ffffff;">
            <tr>
                <td>PERIOD GRAND TOTAL ({{ $o['period_label'] }})</td>
                <td class="text-right">
                    {{ $o['total_credit_notes'] }} Notes &bull; IN: ₹{{ number_format((float) $o['stock_in_value'], 2) }} &bull; OUT: ₹{{ number_format((float) $o['stock_out_value'], 2) }} &bull; Damage: ₹{{ number_format((float) $o['damage_value'], 2) }} &bull; Gross: ₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}
                </td>
            </tr>
        </table>
    </div>

    <script type="text/php">
        if (isset($pdf)) {
            $text = "Page " . $PAGE_NUM . " of " . $PAGE_COUNT;
            $font = $fontMetrics->get_font("DejaVu Sans", "normal");
            $size = 7.5;
            $color = array(0.45, 0.5, 0.55);
            $y = $pdf->get_height() - 20;
            $pdf->page_text($pdf->get_width() - 85, $y, $text, $font, $size, $color);
            $pdf->page_text(24, $y, "Green Leaf ERP — Warehouse Credit Note Detailed Report", $font, $size, $color);
        }
    </script>
</body>
</html>
