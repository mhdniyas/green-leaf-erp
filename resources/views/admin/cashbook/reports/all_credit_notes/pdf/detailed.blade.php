<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>All Credit Notes Report — Detailed</title>
    <style>
        @page { margin: 20px 22px 28px 22px; size: a4 portrait; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 8px; line-height: 1.32; margin: 0; padding: 0; }
        .w-full { width: 100%; border-collapse: collapse; }
        .text-right { text-align: right; }
        .mono { font-family: DejaVu Sans Mono, DejaVu Sans, monospace; }
        .report-header { border-bottom: 2px solid #059669; padding-bottom: 6px; margin-bottom: 10px; }
        .brand-title { font-size: 12px; font-weight: bold; color: #059669; text-transform: uppercase; }
        .report-title { font-size: 10px; font-weight: bold; color: #0f172a; text-transform: uppercase; margin-top: 2px; }
        .date-banner { background: #0f172a; color: #ffffff; padding: 4px 8px; font-weight: bold; font-size: 8.5px; margin-top: 10px; margin-bottom: 6px; }
        .mod-banner { background: #ecfdf5; color: #065f46; border-left: 3px solid #059669; padding: 3px 6px; font-weight: bold; font-size: 8px; margin: 6px 0 4px 0; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background: #334155; color: #ffffff; font-size: 6.5px; text-transform: uppercase; padding: 3px 4px; border: 1px solid #334155; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 3px 4px; border: 1px solid #cbd5e1; font-size: 7px; vertical-align: top; }
        .subtotal-row td { background: #f1f5f9; font-weight: bold; }
    </style>
</head>
<body>
    @php
        $o = $report['overview'];
    @endphp

    <div class="report-header">
        <table class="w-full">
            <tr>
                <td style="width: 70%;">
                    <div class="brand-title">Green Leaf ERP</div>
                    <div class="report-title">All Credit Notes Report — Detailed Register</div>
                    <div style="font-size: 7.5px; color: #475569; margin-top: 2px;">
                        Period: <strong>{{ $o['period_label'] }}</strong> &bull; Total Authorized Notes: <strong>{{ number_format((int) $o['total_credit_notes']) }}</strong>
                    </div>
                </td>
                <td class="text-right" style="width: 30%; font-size: 7px; color: #64748b;">
                    <div><strong>Generated:</strong> {{ now()->format('d M Y, h:i A') }}</div>
                    <div><strong>Timezone:</strong> {{ config('app.timezone') }}</div>
                </td>
            </tr>
        </table>
    </div>

    @forelse ($report['date_groups'] as $dGroup)
        <div class="date-banner">{{ $dGroup['formatted_date'] }} ({{ $dGroup['total_notes'] }} Credit Notes)</div>

        @if (!empty($dGroup['shop']))
            <div class="mod-banner">Shop Credit Notes — Subtotal: ₹{{ number_format((float) $dGroup['shop']['subtotal_amount'], 2) }} ({{ $dGroup['shop']['total_credit_notes'] }} notes)</div>
            <table class="data-table">
                <thead><tr><th>Shop</th><th>Invoice</th><th>Credit Note #</th><th>Reason</th><th>Items</th><th class="text-right">Credit Amount</th></tr></thead>
                <tbody>
                    @foreach ($dGroup['shop']['shops'] as $sGroup)
                        @foreach ($sGroup['invoices'] as $invGroup)
                            @foreach ($invGroup['credit_notes'] ?? [] as $cn)
                                <tr>
                                    <td>{{ $sGroup['shop_code'] }} — {{ $sGroup['shop_name'] }}</td>
                                    <td>{{ $invGroup['invoice_number'] }}</td>
                                    <td class="mono">{{ $cn['credit_note_number'] }}</td>
                                    <td>{{ $cn['reason'] }}</td>
                                    <td>{{ count($cn['items'] ?? []) }} item(s)</td>
                                    <td class="text-right mono">₹{{ number_format((float) $cn['amount'], 2) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        @endif

        @if (!empty($dGroup['warehouse']))
            <div class="mod-banner">Warehouse Credit Notes — Gross Adj: ₹{{ number_format((float) $dGroup['warehouse']['subtotal_gross'], 2) }} ({{ $dGroup['warehouse']['subtotal_notes'] }} notes)</div>
            <table class="data-table">
                <thead><tr><th>Warehouse</th><th>Credit Note #</th><th>Journal Ref</th><th>Items</th><th class="text-right">Stock IN</th><th class="text-right">Stock OUT</th><th class="text-right">Damage</th></tr></thead>
                <tbody>
                    @foreach ($dGroup['warehouse']['warehouses'] as $wGroup)
                        @foreach ($wGroup['notes'] as $wn)
                            <tr>
                                <td>{{ $wGroup['warehouse_code'] }} — {{ $wGroup['warehouse_name'] }}</td>
                                <td class="mono">{{ $wn['credit_note_number'] }}</td>
                                <td class="mono">{{ $wn['journal_entry_ref'] ?? '—' }}</td>
                                <td>{{ $wn['items_count'] ?? count($wn['items'] ?? []) }} item(s)</td>
                                <td class="text-right mono">₹{{ number_format((float) $wn['stock_in_value'], 2) }}</td>
                                <td class="text-right mono">₹{{ number_format((float) $wn['stock_out_value'], 2) }}</td>
                                <td class="text-right mono">₹{{ number_format((float) $wn['damage_value'], 2) }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        @endif

        @if (!empty($dGroup['purchase']))
            <div class="mod-banner">Purchase Credit Notes — {{ $dGroup['purchase']['subtotal_notes'] }} notes</div>
            <table class="data-table">
                <thead><tr><th>Vendor</th><th>Credit Note #</th><th>Invoice #</th><th>Purchaser</th><th>Ver / Effect</th><th class="text-right">Amount</th><th class="text-right">Utilized</th><th class="text-right">Available</th></tr></thead>
                <tbody>
                    @foreach ($dGroup['purchase']['vendors'] as $vGroup)
                        @foreach ($vGroup['invoices'] as $invGroup)
                            @foreach ($invGroup['notes'] as $pn)
                                <tr>
                                    <td>{{ $vGroup['vendor_code'] }} — {{ $vGroup['vendor_name'] }}</td>
                                    <td class="mono">{{ $pn['credit_note_number'] }}</td>
                                    <td class="mono">{{ $pn['invoice_number'] }}</td>
                                    <td>{{ $pn['purchaser'] ?? '—' }}</td>
                                    <td>{{ strtoupper((string) $pn['accounting_version']) }} / {{ $pn['money_effect_label'] }}</td>
                                    <td class="text-right mono">₹{{ number_format((float) $pn['total_amount'], 2) }}</td>
                                    <td class="text-right mono">₹{{ number_format((float) $pn['utilized_credit'], 2) }}</td>
                                    <td class="text-right mono">₹{{ number_format((float) $pn['available_credit'], 2) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        @endif
    @empty
        <p>No credit notes found for the selected period and authorized modules.</p>
    @endforelse

    <script type="text/php">
        if (isset($pdf)) {
            $pdf->page_text(500, 818, "Page {PAGE_NUM} of {PAGE_COUNT}", null, 7, [0.39, 0.45, 0.55]);
        }
    </script>
</body>
</html>
