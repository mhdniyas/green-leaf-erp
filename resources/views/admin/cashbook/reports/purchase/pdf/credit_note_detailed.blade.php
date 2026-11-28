<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Purchase Credit Note Report — Detailed</title>
    <style>
        @page { margin: 22px 24px 32px 24px; size: a4 portrait; }
        body { font-family: DejaVu Sans, sans-serif; color: #0f172a; font-size: 8px; line-height: 1.35; margin: 0; padding: 0; }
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
        .date-banner { background-color: #065f46; color: #ffffff; padding: 5px 8px; font-size: 8.5px; font-weight: bold; margin-top: 10px; margin-bottom: 6px; }
        .vendor-banner { background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; padding: 4px 8px; font-size: 8px; font-weight: bold; margin-top: 6px; margin-bottom: 4px; }
        .invoice-block { border: 1px solid #cbd5e1; margin-bottom: 8px; padding: 6px; }
        .note-card { border: 1px solid #e2e8f0; background: #f8fafc; padding: 5px; margin-top: 4px; }
        .data-table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .data-table thead { display: table-header-group; }
        .data-table th { background-color: #0f172a; color: #ffffff; font-size: 6.6px; text-transform: uppercase; padding: 3.5px 4px; border: 1px solid #0f172a; text-align: left; }
        .data-table th.text-right { text-align: right; }
        .data-table td { padding: 3px 4px; border: 1px solid #cbd5e1; font-size: 7px; vertical-align: top; }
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
                                <div class="report-title">Purchase Credit Note Report — Detailed (V1 + V2)</div>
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
            <span><strong>Scope:</strong> Active Notes Only</span>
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

    @forelse ($report['date_groups'] as $dateGroup)
        <div class="date-banner">
            <table class="w-full" style="color: #ffffff;">
                <tr>
                    <td>Credit Date: {{ $dateGroup['formatted_date'] }}</td>
                    <td class="text-right">{{ $dateGroup['subtotal_notes'] }} Notes &bull; VC: ₹{{ number_format((float) $dateGroup['subtotal_vendor_credit'], 2) }} &bull; IN: ₹{{ number_format((float) $dateGroup['subtotal_money_in'], 2) }} &bull; OUT: ₹{{ number_format((float) $dateGroup['subtotal_money_out'], 2) }}</td>
                </tr>
            </table>
        </div>

        @foreach ($dateGroup['vendors'] as $vendorGroup)
            <div class="vendor-banner">
                <table class="w-full" style="color: #065f46;">
                    <tr>
                        <td>Vendor: {{ $vendorGroup['vendor_name'] }} ({{ $vendorGroup['vendor_code'] }})</td>
                        <td class="text-right">{{ $vendorGroup['subtotal_notes'] }} Notes &bull; VC: ₹{{ number_format((float) $vendorGroup['subtotal_vendor_credit'], 2) }} &bull; IN: ₹{{ number_format((float) $vendorGroup['subtotal_money_in'], 2) }} &bull; OUT: ₹{{ number_format((float) $vendorGroup['subtotal_money_out'], 2) }}</td>
                    </tr>
                </table>
            </div>

            @foreach ($vendorGroup['invoices'] as $invGroup)
                <div class="invoice-block">
                    <div style="font-size: 7.8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px; margin-bottom: 4px;">
                        <strong>Purchase Invoice:</strong> <span class="mono">{{ $invGroup['invoice_number'] }}</span>
                        @if ($invGroup['formatted_invoice_date'] !== '—')
                            &nbsp;|&nbsp; <strong>Invoice Date:</strong> {{ $invGroup['formatted_invoice_date'] }}
                        @endif
                    </div>

                    @foreach ($invGroup['notes'] as $note)
                        <div class="note-card">
                            <table class="w-full" style="font-size: 7.2px;">
                                <tr>
                                    <td>
                                        <strong>CN #:</strong> <span class="mono">{{ $note['credit_note_number'] }}</span>
                                        ({{ $note['accounting_version'] }})
                                        @if ($note['vendor_credit_note_ref'] !== '—')
                                            &bull; <strong>Vendor Ref:</strong> {{ $note['vendor_credit_note_ref'] }}
                                        @endif
                                        &bull; <strong>Purchaser:</strong> {{ $note['purchaser'] }}
                                        &bull; <strong>Reason:</strong> {{ $note['reason'] }}
                                    </td>
                                    <td class="text-right">
                                        <strong>{{ $note['money_effect_label'] }}:</strong> ₹{{ number_format((float) $note['total_amount'], 2) }}
                                        @if ($note['money_effect'] === 'vendor_credit')
                                            | <strong>Utilized:</strong> ₹{{ number_format((float) $note['utilized_credit'], 2) }}
                                            | <strong>Avail:</strong> ₹{{ number_format((float) $note['available_credit'], 2) }}
                                        @endif
                                    </td>
                                </tr>
                                @if ($note['notes'] !== '')
                                    <tr><td colspan="2" style="color: #475569; font-style: italic;">Notes: {{ $note['notes'] }}</td></tr>
                                @endif
                            </table>

                            @if (! empty($note['items']))
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>SKU</th>
                                            <th>Product</th>
                                            <th>Grade</th>
                                            <th class="text-right">Qty</th>
                                            <th class="text-right">Base Qty</th>
                                            <th class="text-right">Unit Price</th>
                                            <th class="text-right">Line Total</th>
                                            <th>Action</th>
                                            <th>Movement / Wastage</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($note['items'] as $item)
                                            <tr>
                                                <td class="mono">{{ $item['product_code'] }}</td>
                                                <td>{{ $item['product_name'] }}</td>
                                                <td>{{ $item['grade'] }}</td>
                                                <td class="text-right">{{ number_format((float) $item['quantity'], 2) }} {{ $item['unit'] }}</td>
                                                <td class="text-right">{{ number_format((float) $item['base_qty'], 2) }}</td>
                                                <td class="text-right">₹{{ number_format((float) $item['unit_price'], 2) }}</td>
                                                <td class="text-right">₹{{ number_format((float) $item['line_total'], 2) }}</td>
                                                <td>{{ $item['inventory_action_label'] }}</td>
                                                <td class="mono">{{ $item['stock_movement_ref'] }} / {{ $item['wastage_ref'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endforeach
        @endforeach
    @empty
        <div style="padding: 20px; text-align: center; border: 1px solid #cbd5e1; color: #64748b;">
            No active purchase credit notes found for the selected reporting period and filters.
        </div>
    @endforelse

    <div class="grand-total-bar">
        <table class="w-full" style="color: #ffffff;">
            <tr>
                <td>PERIOD TOTALS ({{ $o['period_label'] }})</td>
                <td class="text-right">
                    {{ $o['total_credit_notes'] }} Notes &bull; Vendor Credit: ₹{{ number_format((float) $o['vendor_credit_total'], 2) }} &bull; Money IN: ₹{{ number_format((float) $o['money_in_total'], 2) }} &bull; Money OUT: ₹{{ number_format((float) $o['money_out_total'], 2) }}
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
            $pdf->page_text(24, $y, "Green Leaf ERP — Purchase Credit Note Detailed Report", $font, $size, $color);
        }
    </script>
</body>
</html>
