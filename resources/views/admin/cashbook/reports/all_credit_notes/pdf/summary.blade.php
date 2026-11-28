<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>All Credit Notes Report — Summary</title>
    <style>
        @page { margin: 18px 20px 26px 20px; size: a4 landscape; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 8px; line-height: 1.3; margin: 0; padding: 0; }
        .w-full { width: 100%; border-collapse: collapse; }
        .text-right { text-align: right; }
        .mono { font-family: DejaVu Sans Mono, DejaVu Sans, monospace; }
        .report-header { border-bottom: 2px solid #059669; padding-bottom: 6px; margin-bottom: 8px; }
        .brand-title { font-size: 12px; font-weight: bold; color: #059669; text-transform: uppercase; letter-spacing: 0.05em; }
        .report-title { font-size: 10px; font-weight: bold; color: #0f172a; text-transform: uppercase; margin-top: 2px; }
        .meta-bar { margin-top: 4px; font-size: 7.5px; color: #475569; }
        .kpi-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .kpi-table td { background: #f8fafc; border: 1px solid #cbd5e1; padding: 5px; vertical-align: top; }
        .kpi-label { font-size: 6.5px; text-transform: uppercase; color: #64748b; font-weight: bold; }
        .kpi-value { font-size: 9px; font-weight: bold; color: #0f172a; margin-top: 2px; }
        .section-title { font-size: 8.5px; font-weight: bold; color: #065f46; text-transform: uppercase; border-bottom: 1px solid #a7f3d0; padding-bottom: 2px; margin-top: 10px; margin-bottom: 5px; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background-color: #065f46; color: #ffffff; font-size: 6.5px; text-transform: uppercase; padding: 3.5px 4px; border: 1px solid #065f46; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 3px 4px; border: 1px solid #cbd5e1; font-size: 7px; }
        .grand-total-row td { background-color: #ecfdf5; font-weight: bold; color: #065f46; border-top: 2px solid #059669; }
    </style>
</head>
<body>
    @php
        $o = $report['overview'];
        $active = $report['filters']['active_modules'];
        $t = $report['daily_totals'];
    @endphp

    <div class="report-header">
        <table class="w-full">
            <tr>
                <td style="width: 70%; vertical-align: middle;">
                    <div class="brand-title">Green Leaf ERP</div>
                    <div class="report-title">All Credit Notes Report — Consolidated Summary</div>
                    <div class="meta-bar">
                        <strong>Period:</strong> {{ $o['period_label'] }} ({{ $o['from_date'] }} to {{ $o['to_date'] }})
                        &nbsp;&bull;&nbsp;
                        <strong>Total Authorized Notes:</strong> {{ number_format((int) $o['total_credit_notes']) }}
                    </div>
                </td>
                <td class="text-right" style="width: 30%; font-size: 7px; color: #64748b;">
                    <div><strong>Generated:</strong> {{ now()->format('d M Y, h:i A') }}</div>
                    <div><strong>Timezone:</strong> {{ config('app.timezone') }}</div>
                </td>
            </tr>
        </table>
    </div>

    <table class="kpi-table">
        <tr>
            <td style="width: 16%;">
                <div class="kpi-label">Overall Active Notes</div>
                <div class="kpi-value">{{ number_format((int) $o['total_credit_notes']) }}</div>
            </td>
            <td style="width: 24%;">
                <div class="kpi-label">Shop Credit Notes</div>
                @if ($active['shop'] && $o['shop'])
                    <div class="kpi-value">{{ (int) $o['shop']['total_credit_notes'] }} notes &bull; ₹{{ number_format((float) $o['shop']['total_credit_amount'], 2) }}</div>
                @else
                    <div class="kpi-value" style="color:#94a3b8;">{{ $report['filters']['access']['shop'] ? 'Filtered Out' : 'Restricted' }}</div>
                @endif
            </td>
            <td style="width: 30%;">
                <div class="kpi-label">Warehouse Stock Adjustments (FIFO)</div>
                @if ($active['warehouse'] && $o['warehouse'])
                    <div class="kpi-value">{{ (int) $o['warehouse']['total_credit_notes'] }} notes &bull; Gross ₹{{ number_format((float) $o['warehouse']['gross_adjustment_value'], 2) }}</div>
                    <div style="font-size:6.5px;color:#475569;">IN ₹{{ number_format((float) $o['warehouse']['stock_in_value'], 2) }} | OUT ₹{{ number_format((float) $o['warehouse']['stock_out_value'], 2) }} | Dmg ₹{{ number_format((float) $o['warehouse']['damage_value'], 2) }}</div>
                @else
                    <div class="kpi-value" style="color:#94a3b8;">{{ $report['filters']['access']['warehouse'] ? 'Filtered Out' : 'Restricted' }}</div>
                @endif
            </td>
            <td style="width: 30%;">
                <div class="kpi-label">Purchase Credit Notes (V1 + V2)</div>
                @if ($active['purchase'] && $o['purchase'])
                    <div class="kpi-value">{{ (int) $o['purchase']['total_credit_notes'] }} notes &bull; VC ₹{{ number_format((float) $o['purchase']['vendor_credit_total'], 2) }}</div>
                    <div style="font-size:6.5px;color:#475569;">IN ₹{{ number_format((float) $o['purchase']['money_in_total'], 2) }} | OUT ₹{{ number_format((float) $o['purchase']['money_out_total'], 2) }} | All-Time Open ₹{{ number_format((float) $o['purchase']['all_time_available_credit'], 2) }}</div>
                @else
                    <div class="kpi-value" style="color:#94a3b8;">{{ $report['filters']['access']['purchase'] ? 'Filtered Out' : 'Restricted' }}</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="section-title">Daily Consolidated Summary</div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Date</th>
                <th class="text-right">Shop #</th>
                <th class="text-right">Shop Credit</th>
                <th class="text-right">WH #</th>
                <th class="text-right">Stock IN</th>
                <th class="text-right">Stock OUT</th>
                <th class="text-right">Damage</th>
                <th class="text-right">WH Gross</th>
                <th class="text-right">Pur #</th>
                <th class="text-right">Vendor Cr.</th>
                <th class="text-right">Money IN</th>
                <th class="text-right">Money OUT</th>
                <th class="text-right">Total #</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report['daily_consolidated'] as $row)
                <tr>
                    <td>{{ $row['formatted_date'] }}</td>
                    <td class="text-right mono">{{ $active['shop'] ? $row['shop_count'] : '—' }}</td>
                    <td class="text-right mono">{{ $active['shop'] ? '₹'.number_format((float) $row['shop_amount'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['warehouse'] ? $row['warehouse_count'] : '—' }}</td>
                    <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_in'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_out'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_damage'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_gross'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['purchase'] ? $row['purchase_count'] : '—' }}</td>
                    <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_vendor_credit'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_money_in'], 2) : '—' }}</td>
                    <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_money_out'], 2) : '—' }}</td>
                    <td class="text-right mono"><strong>{{ $row['total_count'] }}</strong></td>
                </tr>
            @endforeach
            <tr class="grand-total-row">
                <td>Period Total</td>
                <td class="text-right mono">{{ $active['shop'] ? $t['shop_count'] : '—' }}</td>
                <td class="text-right mono">{{ $active['shop'] ? '₹'.number_format((float) $t['shop_amount'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['warehouse'] ? $t['warehouse_count'] : '—' }}</td>
                <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_in'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_out'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_damage'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_gross'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['purchase'] ? $t['purchase_count'] : '—' }}</td>
                <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_vendor_credit'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_money_in'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_money_out'], 2) : '—' }}</td>
                <td class="text-right mono">{{ $t['total_count'] }}</td>
            </tr>
        </tbody>
    </table>

    @if ($active['shop'] && $report['shop_report'])
        <div class="section-title">Shop-wise Summary</div>
        <table class="data-table">
            <thead><tr><th>Shop</th><th class="text-right">Affected Bills</th><th class="text-right">Notes</th><th class="text-right">Credit Amount</th></tr></thead>
            <tbody>
                @forelse ($report['shop_report']['shop_summary'] ?? [] as $sr)
                    <tr><td>{{ $sr['shop_code'] }} — {{ $sr['shop_name'] }}</td><td class="text-right mono">{{ $sr['bills_count'] }}</td><td class="text-right mono">{{ $sr['credit_notes_count'] }}</td><td class="text-right mono">₹{{ number_format((float) $sr['credit_amount'], 2) }}</td></tr>
                @empty
                    <tr><td colspan="4">No shop credit notes in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endif

    @if ($active['warehouse'] && $report['warehouse_report'])
        <div class="section-title">Warehouse-wise Summary</div>
        <table class="data-table">
            <thead><tr><th>Warehouse</th><th class="text-right">Notes</th><th class="text-right">Stock IN</th><th class="text-right">Stock OUT FIFO</th><th class="text-right">Damage FIFO</th><th class="text-right">Gross Adj.</th><th class="text-right">Net Movement</th></tr></thead>
            <tbody>
                @forelse ($report['warehouse_report']['warehouse_summary'] ?? [] as $wr)
                    <tr><td>{{ $wr['warehouse_code'] }} — {{ $wr['warehouse_name'] }}</td><td class="text-right mono">{{ $wr['credit_notes_count'] }}</td><td class="text-right mono">₹{{ number_format((float) $wr['stock_in_value'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $wr['stock_out_value'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $wr['damage_value'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $wr['gross_adjustment_value'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $wr['net_movement_value'], 2) }}</td></tr>
                @empty
                    <tr><td colspan="7">No warehouse credit notes in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endif

    @if ($active['purchase'] && $report['purchase_report'])
        <div class="section-title">Vendor-wise &amp; Purchaser-wise Summary</div>
        <table class="data-table">
            <thead><tr><th>Vendor</th><th class="text-right">Notes</th><th class="text-right">Vendor Credit</th><th class="text-right">Money IN</th><th class="text-right">Money OUT</th><th class="text-right">Utilized</th><th class="text-right">Available</th></tr></thead>
            <tbody>
                @forelse ($report['purchase_report']['vendor_summary'] ?? [] as $vr)
                    <tr><td>{{ $vr['vendor_code'] }} — {{ $vr['vendor_name'] }}</td><td class="text-right mono">{{ $vr['credit_notes_count'] }}</td><td class="text-right mono">₹{{ number_format((float) $vr['vendor_credit_total'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $vr['money_in_total'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $vr['money_out_total'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $vr['utilized_credit'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $vr['available_credit'], 2) }}</td></tr>
                @empty
                    <tr><td colspan="7">No purchase credit notes in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
        <table class="data-table">
            <thead><tr><th>Purchaser</th><th class="text-right">Notes</th><th class="text-right">Vendor Credit</th><th class="text-right">Money IN</th><th class="text-right">Money OUT</th></tr></thead>
            <tbody>
                @forelse ($report['purchase_report']['purchaser_summary'] ?? [] as $pr)
                    <tr><td>{{ $pr['purchaser_name'] }}</td><td class="text-right mono">{{ $pr['credit_notes_count'] }}</td><td class="text-right mono">₹{{ number_format((float) $pr['vendor_credit_total'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $pr['money_in_total'], 2) }}</td><td class="text-right mono">₹{{ number_format((float) $pr['money_out_total'], 2) }}</td></tr>
                @empty
                    <tr><td colspan="5">No purchaser attribution rows in this period.</td></tr>
                @endforelse
            </tbody>
        </table>
    @endif
</body>
</html>
