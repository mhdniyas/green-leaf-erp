<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Complete Tray Holding Report</title>
    <style>
        @page { size: A4 portrait; margin: 12mm 12mm; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 10px;
            color: #0f172a;
            line-height: 1.4;
            margin: 0;
            padding: 0;
            background: #ffffff;
        }
        .top-bar {
            border-top: 4px solid #0d9488;
            border-bottom: 2px dashed #cbd5e1;
            padding: 12px 0 10px 0;
            margin-bottom: 14px;
        }
        .header-table { width: 100%; border-collapse: collapse; }
        .brand-tag {
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            color: #0d9488;
            margin: 0 0 2px 0;
        }
        .doc-title {
            font-size: 18px;
            font-weight: 900;
            color: #020617;
            margin: 0;
        }
        .meta-right { text-align: right; font-size: 9.5px; color: #475569; }
        .section-title {
            font-size: 10px;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #334155;
            margin: 12px 0 6px 0;
        }
        table.report-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        table.report-table thead { display: table-header-group; }
        table.report-table th {
            background: #f1f5f9;
            border-top: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            padding: 6px 8px;
            font-size: 8.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #334155;
            text-align: left;
        }
        table.report-table th.num, table.report-table td.num { text-align: right; }
        table.report-table td {
            padding: 6px 8px;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 9.5px;
            color: #1e293b;
        }
        table.report-table tr.total-row td {
            background: #0f172a;
            color: #ffffff;
            font-weight: 900;
            border-bottom: none;
            padding: 8px;
        }
        table.report-table tr.total-row td.highlight { color: #2dd4bf; }
        .neg { color: #be123c; font-weight: 700; }
        .muted { color: #64748b; }
        .footer-note {
            margin-top: 10px;
            border-top: 1px dashed #cbd5e1;
            padding-top: 8px;
            font-size: 8.5px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="top-bar">
        <table class="header-table">
            <tr>
                <td>
                    <p class="brand-tag">GREEN LEAF</p>
                    <h1 class="doc-title">COMPLETE TRAY HOLDING REPORT</h1>
                </td>
                <td class="meta-right">
                    <div><strong>Report Date:</strong> {{ $generatedAt }}</div>
                    <div><strong>Scope:</strong> {{ $filters['scope'] === 'all' ? 'All Shops' : 'Shops with Holdings' }} ({{ $filteredShops->count() }} shops)</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="section-title">Tray Master Summary</div>
    <table class="report-table">
        <thead>
            <tr>
                <th>Tray Type</th>
                <th class="num">Total Owned</th>
                <th class="num">Sent</th>
                <th class="num">Returned</th>
                <th class="num">Net Adj.</th>
                <th class="num">With Shops</th>
                <th class="num">In Warehouse</th>
            </tr>
        </thead>
        <tbody>
            @foreach($dashboard['trays'] as $t)
            <tr>
                <td style="font-weight:700;">{{ $t['name'] }}{{ $t['is_active'] ? '' : ' (Inactive)' }}</td>
                <td class="num">{{ $t['total_owned'] > 0 ? number_format($t['total_owned']) : 'Not Configured' }}</td>
                <td class="num">{{ number_format($t['sent_total']) }}</td>
                <td class="num">{{ number_format($t['returned_total']) }}</td>
                <td class="num">{{ $t['adjustments_total'] > 0 ? '+'.number_format($t['adjustments_total']) : number_format($t['adjustments_total']) }}</td>
                <td class="num {{ $t['with_shops'] < 0 ? 'neg' : '' }}" style="font-weight:700;">{{ number_format($t['with_shops']) }}</td>
                <td class="num {{ ($t['in_warehouse'] ?? 0) < 0 ? 'neg' : '' }}">
                    {{ $t['in_warehouse'] === null ? 'Not Configured' : number_format($t['in_warehouse']) }}
                </td>
            </tr>
            @endforeach
            <tr class="total-row">
                <td>TOTAL</td>
                <td class="num">{{ $dashboard['hasConfiguredOwned'] ? number_format($dashboard['totalOwned']) : 'Not Configured' }}</td>
                <td class="num">{{ number_format($dashboard['totalSent']) }}</td>
                <td class="num">{{ number_format($dashboard['totalReturned']) }}</td>
                <td class="num">{{ $dashboard['totalAdjustments'] > 0 ? '+'.number_format($dashboard['totalAdjustments']) : number_format($dashboard['totalAdjustments']) }}</td>
                <td class="num highlight">{{ number_format($dashboard['totalWithShops']) }}</td>
                <td class="num">
                    {{ $dashboard['hasConfiguredOwned'] ? number_format($dashboard['totalOwned'] - $dashboard['totalWithShops']) : 'Not Configured' }}
                </td>
            </tr>
        </tbody>
    </table>

    @php
        $activeTypes = collect($dashboard['trays'])->where('is_active', true)->values();
        $grandSent = 0;
        $grandReturned = 0;
        $grandAdj = 0;
        $grandHolding = 0;
        $grandByType = [];
    @endphp

    <div class="section-title">Shop-Wise Tray Breakdown</div>
    <table class="report-table">
        <thead>
            <tr>
                <th>Shop Name</th>
                @foreach($activeTypes as $at)
                    <th class="num">{{ $at['name'] }}</th>
                @endforeach
                <th class="num">Sent</th>
                <th class="num">Ret.</th>
                <th class="num">Adj.</th>
                <th class="num">Total Holding</th>
            </tr>
        </thead>
        <tbody>
            @forelse($filteredShops as $shopCard)
                @php
                    $byType = collect($shopCard['breakdown'])->keyBy('tray_type_id');
                    $grandSent += $shopCard['total_sent'];
                    $grandReturned += $shopCard['total_returned'];
                    $grandAdj += $shopCard['total_adjustments'];
                    $grandHolding += $shopCard['total_holding'];
                @endphp
                <tr>
                    <td style="font-weight:700;">
                        {{ $shopCard['shop_name'] }}
                        @if($shopCard['shop_status'] !== 'active')
                            <span class="muted">({{ $shopCard['shop_status'] }})</span>
                        @endif
                    </td>
                    @foreach($activeTypes as $at)
                        @php
                            $val = (int) ($byType->get($at['id'])['holding'] ?? 0);
                            $grandByType[$at['id']] = ($grandByType[$at['id']] ?? 0) + $val;
                        @endphp
                        <td class="num {{ $val < 0 ? 'neg' : ($val === 0 ? 'muted' : '') }}">{{ number_format($val) }}</td>
                    @endforeach
                    <td class="num">{{ number_format($shopCard['total_sent']) }}</td>
                    <td class="num">{{ number_format($shopCard['total_returned']) }}</td>
                    <td class="num">{{ $shopCard['total_adjustments'] > 0 ? '+'.number_format($shopCard['total_adjustments']) : number_format($shopCard['total_adjustments']) }}</td>
                    <td class="num {{ $shopCard['total_holding'] < 0 ? 'neg' : '' }}" style="font-weight:800;">{{ number_format($shopCard['total_holding']) }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ 5 + $activeTypes->count() }}" style="text-align:center; padding:14px;" class="muted">No shops match the selected filters.</td>
                </tr>
            @endforelse
            @if($filteredShops->isNotEmpty())
            <tr class="total-row">
                <td>GRAND TOTAL ({{ $filteredShops->count() }} Shops)</td>
                @foreach($activeTypes as $at)
                    <td class="num">{{ number_format($grandByType[$at['id']] ?? 0) }}</td>
                @endforeach
                <td class="num">{{ number_format($grandSent) }}</td>
                <td class="num">{{ number_format($grandReturned) }}</td>
                <td class="num">{{ $grandAdj > 0 ? '+'.number_format($grandAdj) : number_format($grandAdj) }}</td>
                <td class="num highlight">{{ number_format($grandHolding) }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    <div class="footer-note">
        Green Leaf ERP · Complete Tray Holding Report (Quantities only, no monetary value)
    </div>
</body>
</html>
