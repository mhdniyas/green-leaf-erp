<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>Tray Holding Report - {{ $shop->name }}</title>
    <style>
        @page { size: A4 portrait; margin: 12mm 14mm; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
            font-size: 11px;
            color: #0f172a;
            line-height: 1.45;
            margin: 0;
            padding: 0;
            background: #ffffff;
        }
        .bill-card {
            border: 1px solid #e2e8f0;
            border-top: 4px solid #0d9488;
            border-radius: 6px;
            padding: 20px 24px;
            background: #ffffff;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px dashed #cbd5e1;
            margin-bottom: 14px;
        }
        .header-table td { padding-bottom: 12px; vertical-align: top; }
        .brand-tag {
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            color: #0d9488;
            margin: 0 0 3px 0;
        }
        .doc-title {
            font-size: 18px;
            font-weight: 900;
            color: #020617;
            margin: 0 0 4px 0;
            letter-spacing: 0.4px;
        }
        .shop-name {
            font-size: 14px;
            font-weight: 700;
            color: #1e293b;
            margin: 0;
        }
        .meta-right { text-align: right; font-size: 10px; color: #475569; }
        .meta-right strong { color: #0f172a; }
        .status-pill {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            margin-top: 4px;
        }
        .status-verified { background: #ccfbf1; color: #0f766e; border: 1px solid #99f6e4; }
        .status-unverified { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }
        .items-table th {
            background: #f8fafc;
            border-top: 1px solid #e2e8f0;
            border-bottom: 1px solid #e2e8f0;
            padding: 8px 10px;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #475569;
            text-align: left;
        }
        .items-table th.num, .items-table td.num { text-align: right; }
        .items-table td {
            padding: 9px 10px;
            border-bottom: 1px dashed #e2e8f0;
            font-size: 11px;
            color: #1e293b;
        }
        .items-table td.bold { font-weight: 700; color: #0f172a; }
        .items-table td.neg { color: #be123c; font-weight: 700; }
        .summary-box {
            background: #0f172a;
            color: #ffffff;
            border-radius: 6px;
            padding: 14px 18px;
            margin-top: 8px;
        }
        .summary-table { width: 100%; border-collapse: collapse; }
        .summary-table td { padding: 3px 0; font-size: 11px; color: #cbd5e1; }
        .summary-table td.num { text-align: right; font-weight: 700; color: #ffffff; }
        .summary-table tr.grand td {
            padding-top: 8px;
            border-top: 1px dashed #334155;
            font-size: 14px;
            font-weight: 900;
            color: #ffffff;
        }
        .summary-table tr.grand td.num { color: #2dd4bf; font-size: 16px; }
        .footer-note {
            margin-top: 14px;
            padding-top: 10px;
            border-top: 1px dashed #cbd5e1;
            font-size: 9px;
            color: #64748b;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="bill-card">
        <table class="header-table">
            <tr>
                <td>
                    <p class="brand-tag">GREEN LEAF</p>
                    <h1 class="doc-title">TRAY HOLDING REPORT</h1>
                    <p class="shop-name">{{ $shop->name }}</p>
                </td>
                <td class="meta-right">
                    <div><strong>Generated:</strong> {{ $generatedAt }}</div>
                    <div><strong>Last Movement:</strong> {{ $card['last_movement_date'] ?? 'No movements' }}</div>
                    <div>
                        @if($card['is_verified'])
                            <span class="status-pill status-verified">Admin Verified / Adjusted</span>
                        @else
                            <span class="status-pill status-unverified">Recorded Log Balance</span>
                        @endif
                    </div>
                </td>
            </tr>
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th>Tray Type</th>
                    <th class="num">Total Sent</th>
                    <th class="num">Total Returned</th>
                    <th class="num">Net Adj.</th>
                    <th class="num">Current Holding</th>
                </tr>
            </thead>
            <tbody>
                @forelse($card['breakdown'] as $row)
                <tr>
                    <td class="bold">
                        {{ $row['name'] }}
                        @if(!$row['is_active'])
                            <span style="font-size:9px; color:#b45309;">(Inactive)</span>
                        @endif
                    </td>
                    <td class="num">{{ number_format($row['sent']) }}</td>
                    <td class="num">{{ number_format($row['returned']) }}</td>
                    <td class="num">{{ $row['adjustments'] > 0 ? '+'.number_format($row['adjustments']) : number_format($row['adjustments']) }}</td>
                    <td class="num {{ $row['holding'] < 0 ? 'neg' : 'bold' }}">{{ number_format($row['holding']) }}</td>
                </tr>
                @empty
                <tr>
                    <td colspan="5" style="text-align:center; color:#64748b; padding:16px;">No tray types recorded.</td>
                </tr>
                @endforelse
            </tbody>
        </table>

        <div class="summary-box">
            <table class="summary-table">
                <tr>
                    <td>Total Trays Sent</td>
                    <td class="num">{{ number_format($card['total_sent']) }}</td>
                </tr>
                <tr>
                    <td>Total Trays Returned</td>
                    <td class="num">{{ number_format($card['total_returned']) }}</td>
                </tr>
                <tr>
                    <td>Net Balance Adjustments</td>
                    <td class="num">{{ $card['total_adjustments'] > 0 ? '+'.number_format($card['total_adjustments']) : number_format($card['total_adjustments']) }}</td>
                </tr>
                <tr class="grand">
                    <td>TOTAL CURRENT SHOP HOLDING</td>
                    <td class="num">{{ number_format($card['total_holding']) }} Trays</td>
                </tr>
            </table>
        </div>

        <div class="footer-note">
            Green Leaf ERP · Tray Asset Statement (Quantities only, no monetary value) · Formula: Sent − Returned + Adjustments
        </div>
    </div>
</body>
</html>
