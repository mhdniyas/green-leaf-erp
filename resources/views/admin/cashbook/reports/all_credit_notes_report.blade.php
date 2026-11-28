@extends('admin.cashbook.layouts.app')

@section('title', 'All Credit Notes Report — Green Leaf Cashbook')

@section('header_title')
    <i data-lucide="layers" class="w-5 h-5 text-emerald-600"></i> All Credit Notes Report
@endsection

@section('header_subtitle')
    Consolidated cross-module overview across Shop, Warehouse (FIFO) &amp; Purchase (V1/V2) credit notes.
@endsection

@section('content')
@php
    $o = $report['overview'];
    $access = $filters['access'];
    $active = $filters['active_modules'];
    $exportParams = array_filter([
        'timeframe' => $filters['timeframe'],
        'from_date' => $filters['from_date'],
        'to_date' => $filters['to_date'],
        'module' => $filters['module'],
        'shop_id' => $filters['shop_id'],
        'warehouse_id' => $filters['warehouse_id'],
        'supplier_id' => $filters['supplier_id'],
        'purchaser_id' => $filters['purchaser_id'],
    ], fn ($v): bool => $v !== null && $v !== '');
    $breakdownBaseUrl = route('admin.cashbook.reports.all-credit-notes.daily-breakdown');
@endphp

<div x-data="{
        popupOpen: false,
        popupLoading: false,
        popupError: null,
        popupData: null,
        csvDataset: 'bundle',
        openBreakdown(date) {
            this.popupOpen = true;
            this.popupLoading = true;
            this.popupError = null;
            this.popupData = null;
            const params = new URLSearchParams(@js($exportParams));
            params.set('date', date);
            fetch(@js($breakdownBaseUrl) + '?' + params.toString(), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            })
            .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(data => { this.popupData = data; this.popupLoading = false; })
            .catch(() => { this.popupError = 'Unable to load breakdown for ' + date; this.popupLoading = false; });
        }
    }"
    class="mx-auto max-w-[96rem] space-y-5">

    @include('admin.cashbook.reports.partials.credit_note_reports_nav', ['activeReport' => 'all'])

    @if (session('error'))
        <div class="rounded-2xl border border-rose-200 bg-rose-50/80 p-4 shadow-xs flex items-center gap-3">
            <i data-lucide="alert-circle" class="w-5 h-5 text-rose-600 shrink-0"></i>
            <span class="text-xs font-bold text-rose-800">{{ session('error') }}</span>
        </div>
    @endif

    <!-- Overview Cards (Separate per Module — Never Combined into One Monetary Total) -->
    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
        <!-- Overall -->
        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-black uppercase tracking-wider text-slate-500">Overall Authorized Notes</span>
                <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-bold text-slate-700">{{ $o['period_label'] }}</span>
            </div>
            <div class="mt-2 font-mono text-2xl font-black text-slate-900">{{ number_format((int) $o['total_credit_notes']) }}</div>
            <p class="mt-1 text-[11px] text-slate-500">Sum of authorized document counts across active modules. Monetary &amp; inventory valuations are kept separate.</p>
        </div>

        <!-- Shop -->
        <div class="rounded-2xl border {{ $access['shop'] ? 'border-emerald-200 bg-emerald-50/30' : 'border-slate-200 bg-slate-50' }} p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-black uppercase tracking-wider text-emerald-800">Shop Credit Notes</span>
                @if (! $access['shop'])
                    <span class="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">Restricted</span>
                @elseif (! $active['shop'])
                    <span class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">Filtered Out</span>
                @endif
            </div>
            @if ($active['shop'] && $o['shop'])
                <div class="mt-2 font-mono text-xl font-bold text-emerald-700">₹{{ number_format((float) $o['shop']['total_credit_amount'], 2) }}</div>
                <div class="mt-1 text-[11px] font-semibold text-slate-600">
                    {{ (int) $o['shop']['total_credit_notes'] }} approved &bull; {{ (int) $o['shop']['total_affected_shops'] }} shops &bull; {{ (int) $o['shop']['total_affected_invoices'] }} bills
                </div>
            @else
                <div class="mt-2 text-xs font-semibold text-slate-400">No data exposed for this module.</div>
            @endif
        </div>

        <!-- Warehouse -->
        <div class="rounded-2xl border {{ $access['warehouse'] ? 'border-amber-200 bg-amber-50/30' : 'border-slate-200 bg-slate-50' }} p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-black uppercase tracking-wider text-amber-800">Warehouse Stock (FIFO)</span>
                @if (! $access['warehouse'])
                    <span class="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">Restricted</span>
                @elseif (! $active['warehouse'])
                    <span class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">Filtered Out</span>
                @endif
            </div>
            @if ($active['warehouse'] && $o['warehouse'])
                <div class="mt-2 font-mono text-xl font-bold text-amber-700">Gross ₹{{ number_format((float) $o['warehouse']['gross_adjustment_value'], 2) }}</div>
                <div class="mt-1 text-[11px] font-semibold text-slate-600">
                    {{ (int) $o['warehouse']['total_credit_notes'] }} active &bull; IN ₹{{ number_format((float) $o['warehouse']['stock_in_value'], 2) }} &bull; OUT ₹{{ number_format((float) $o['warehouse']['stock_out_value'], 2) }} &bull; Dmg ₹{{ number_format((float) $o['warehouse']['damage_value'], 2) }} &bull; Net ₹{{ number_format((float) $o['warehouse']['net_movement_value'], 2) }}
                </div>
            @else
                <div class="mt-2 text-xs font-semibold text-slate-400">No data exposed for this module.</div>
            @endif
        </div>

        <!-- Purchase -->
        <div class="rounded-2xl border {{ $access['purchase'] ? 'border-indigo-200 bg-indigo-50/30' : 'border-slate-200 bg-slate-50' }} p-4 shadow-xs">
            <div class="flex items-center justify-between">
                <span class="text-[10px] font-black uppercase tracking-wider text-indigo-800">Purchase Credit Notes (V1 + V2)</span>
                @if (! $access['purchase'])
                    <span class="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-bold text-rose-700">Restricted</span>
                @elseif (! $active['purchase'])
                    <span class="rounded-full bg-slate-200 px-2 py-0.5 text-[10px] font-bold text-slate-600">Filtered Out</span>
                @endif
            </div>
            @if ($active['purchase'] && $o['purchase'])
                <div class="mt-2 font-mono text-xl font-bold text-indigo-700">VC ₹{{ number_format((float) $o['purchase']['vendor_credit_total'], 2) }}</div>
                <div class="mt-1 text-[11px] font-semibold text-slate-600">
                    {{ (int) $o['purchase']['total_credit_notes'] }} active &bull; {{ (int) $o['purchase']['total_affected_vendors'] }} vendors &bull; {{ (int) $o['purchase']['total_affected_invoices'] }} bills &bull; IN ₹{{ number_format((float) $o['purchase']['money_in_total'], 2) }} &bull; OUT ₹{{ number_format((float) $o['purchase']['money_out_total'], 2) }}
                </div>
                <div class="mt-1 text-[10px] font-bold text-indigo-700">
                    Period Notes: Utilized ₹{{ number_format((float) $o['purchase']['period_utilized_credit'], 2) }} / Avail. ₹{{ number_format((float) $o['purchase']['period_available_credit'], 2) }}
                    &bull; Current All-Time Open Balance: ₹{{ number_format((float) $o['purchase']['all_time_available_credit'], 2) }}
                </div>
            @else
                <div class="mt-2 text-xs font-semibold text-slate-400">No data exposed for this module.</div>
            @endif
        </div>
    </div>

    <!-- Filter & Export Bar -->
    <form method="GET" action="{{ route('admin.cashbook.reports.all-credit-notes') }}" class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs space-y-3">
        <div class="flex flex-wrap items-end gap-3">
            <div>
                <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Timeframe</label>
                <select name="timeframe" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                    @foreach (['today' => 'Today', 'yesterday' => 'Yesterday', 'this_week' => 'This Week', 'this_month' => 'This Month', 'custom' => 'Custom Range'] as $tk => $tl)
                        <option value="{{ $tk }}" @selected($filters['timeframe'] === $tk)>{{ $tl }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">From Date</label>
                <input type="date" name="from_date" value="{{ $filters['from_date'] }}" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
            </div>
            <div>
                <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">To Date</label>
                <input type="date" name="to_date" value="{{ $filters['to_date'] }}" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
            </div>
            <div>
                <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Module</label>
                <select name="module" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                    <option value="all" @selected($filters['module'] === 'all')>All Authorized Modules</option>
                    @if ($access['shop'])<option value="shop" @selected($filters['module'] === 'shop')>Shop Only</option>@endif
                    @if ($access['warehouse'])<option value="warehouse" @selected($filters['module'] === 'warehouse')>Warehouse Only</option>@endif
                    @if ($access['purchase'])<option value="purchase" @selected($filters['module'] === 'purchase')>Purchase Only</option>@endif
                </select>
            </div>
            <div>
                <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Report View</label>
                <select name="report_type" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                    <option value="summary" @selected($filters['report_type'] === 'summary')>Summary Report</option>
                    <option value="detailed" @selected($filters['report_type'] === 'detailed')>Detailed Report</option>
                </select>
            </div>

            @if ($active['shop'] && $options['shops']->isNotEmpty())
                <div>
                    <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Shop</label>
                    <select name="shop_id" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                        <option value="">All Authorized Shops</option>
                        @foreach ($options['shops'] as $s)
                            <option value="{{ $s->id }}" @selected((int) $filters['shop_id'] === (int) $s->id)>{{ $s->code }} — {{ $s->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($active['warehouse'] && $options['warehouses']->isNotEmpty())
                <div>
                    <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Warehouse</label>
                    <select name="warehouse_id" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                        <option value="">All Authorized Warehouses</option>
                        @foreach ($options['warehouses'] as $w)
                            <option value="{{ $w->id }}" @selected((int) $filters['warehouse_id'] === (int) $w->id)>{{ $w->code }} — {{ $w->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if ($active['purchase'] && $options['suppliers']->isNotEmpty())
                <div>
                    <label class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Vendor</label>
                    <select name="supplier_id" class="rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-bold text-slate-800">
                        <option value="">All Authorized Vendors</option>
                        @foreach ($options['suppliers'] as $v)
                            <option value="{{ $v->id }}" @selected((int) $filters['supplier_id'] === (int) $v->id)>{{ $v->code }} — {{ $v->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            <button type="submit" class="rounded-xl bg-emerald-600 px-4 py-2 text-xs font-extrabold text-white hover:bg-emerald-700">Apply Filters</button>
        </div>

        <!-- Exports -->
        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-[10px] font-black uppercase tracking-wider text-slate-500">Summary Exports:</span>
                <a href="{{ route('admin.cashbook.reports.all-credit-notes.export.summary.pdf', $exportParams) }}" class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100">Summary PDF</a>
                <a href="{{ route('admin.cashbook.reports.all-credit-notes.export.summary.excel', $exportParams) }}" class="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-bold text-emerald-700 hover:bg-emerald-100">Summary Excel</a>
                <a href="{{ route('admin.cashbook.reports.all-credit-notes.export.summary.csv', $exportParams) }}" class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100">Summary CSV</a>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-[10px] font-black uppercase tracking-wider text-slate-500">Detailed Exports:</span>
                <a href="{{ route('admin.cashbook.reports.all-credit-notes.export.detailed.pdf', $exportParams) }}" class="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-xs font-bold text-rose-700 hover:bg-rose-100">Detailed PDF</a>
                <a href="{{ route('admin.cashbook.reports.all-credit-notes.export.detailed.excel', $exportParams) }}" class="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-bold text-emerald-700 hover:bg-emerald-100">Detailed Excel</a>
                <select x-model="csvDataset" class="rounded-lg border border-slate-200 bg-white px-2 py-1 text-xs font-semibold text-slate-700">
                    <option value="bundle">All CSVs (ZIP Bundle)</option>
                    <option value="daily_consolidated">Daily Consolidated CSV</option>
                    @if ($active['shop'])<option value="shop_register">Shop Register CSV</option><option value="shop_adjustments">Shop Adjustments CSV</option>@endif
                    @if ($active['warehouse'])<option value="warehouse_register">Warehouse Register CSV</option><option value="warehouse_adjustments">Warehouse Adjustments CSV</option>@endif
                    @if ($active['purchase'])<option value="purchase_register">Purchase Register CSV</option><option value="purchase_adjustments">Purchase Adjustments CSV</option>@endif
                </select>
                <a :href="@js(route('admin.cashbook.reports.all-credit-notes.export.detailed.csv', $exportParams)) + '&dataset=' + encodeURIComponent(csvDataset)" class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-100">Download CSV</a>
            </div>
        </div>
    </form>

    @if ($filters['report_type'] === 'summary')
        <!-- Section B: Daily Consolidated Summary -->
        <div class="rounded-2xl border border-slate-200 bg-white shadow-xs overflow-hidden">
            <div class="border-b border-slate-100 px-4 py-3 flex items-center justify-between">
                <h2 class="text-sm font-black text-slate-900">Daily Consolidated Summary <span class="text-xs font-semibold text-slate-500">(Click any date for popup breakdown)</span></h2>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-900 text-white">
                        <tr>
                            <th rowspan="2" class="px-3 py-2 text-left font-bold">Date</th>
                            <th colspan="2" class="px-3 py-1 text-center font-bold border-l border-slate-700">Shop</th>
                            <th colspan="5" class="px-3 py-1 text-center font-bold border-l border-slate-700">Warehouse (FIFO)</th>
                            <th colspan="4" class="px-3 py-1 text-center font-bold border-l border-slate-700">Purchase (V1 + V2)</th>
                            <th rowspan="2" class="px-3 py-2 text-right font-bold border-l border-slate-700">Total #</th>
                        </tr>
                        <tr class="bg-slate-800 text-[10px]">
                            <th class="px-2 py-1 text-right border-l border-slate-700">#</th>
                            <th class="px-2 py-1 text-right">Credit</th>
                            <th class="px-2 py-1 text-right border-l border-slate-700">#</th>
                            <th class="px-2 py-1 text-right">IN</th>
                            <th class="px-2 py-1 text-right">OUT</th>
                            <th class="px-2 py-1 text-right">Dmg</th>
                            <th class="px-2 py-1 text-right">Gross</th>
                            <th class="px-2 py-1 text-right border-l border-slate-700">#</th>
                            <th class="px-2 py-1 text-right">Vendor Cr.</th>
                            <th class="px-2 py-1 text-right">IN</th>
                            <th class="px-2 py-1 text-right">OUT</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($report['daily_consolidated'] as $row)
                            <tr class="hover:bg-emerald-50/40">
                                <td class="px-3 py-2 font-bold">
                                    <button type="button" @click="openBreakdown('{{ $row['date'] }}')" class="text-emerald-700 hover:underline">{{ $row['formatted_date'] }}</button>
                                </td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['shop'] ? $row['shop_count'] : 'Restricted' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['shop'] ? '₹'.number_format((float) $row['shop_amount'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? $row['warehouse_count'] : 'Restricted' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_in'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_out'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_damage'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $row['warehouse_gross'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? $row['purchase_count'] : 'Restricted' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_vendor_credit'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_money_in'], 2) : '—' }}</td>
                                <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $row['purchase_money_out'], 2) : '—' }}</td>
                                <td class="px-3 py-2 text-right font-mono font-bold">{{ $row['total_count'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @php $t = $report['daily_totals']; @endphp
                    <tfoot class="bg-emerald-50 font-bold text-emerald-900">
                        <tr>
                            <td class="px-3 py-2">Period Total</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['shop'] ? $t['shop_count'] : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['shop'] ? '₹'.number_format((float) $t['shop_amount'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? $t['warehouse_count'] : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_in'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_out'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_damage'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['warehouse'] ? '₹'.number_format((float) $t['warehouse_gross'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? $t['purchase_count'] : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_vendor_credit'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_money_in'], 2) : '—' }}</td>
                            <td class="px-2 py-2 text-right font-mono">{{ $active['purchase'] ? '₹'.number_format((float) $t['purchase_money_out'], 2) : '—' }}</td>
                            <td class="px-3 py-2 text-right font-mono">{{ $t['total_count'] }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        <!-- Sections C-F -->
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-2">
            @if ($active['shop'] && $report['shop_report'])
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h3 class="text-xs font-black uppercase tracking-wider text-emerald-800 mb-3">Shop-wise Period Summary</h3>
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead><tr class="text-slate-500"><th class="py-1.5 text-left">Shop</th><th class="py-1.5 text-right">Bills</th><th class="py-1.5 text-right">Notes</th><th class="py-1.5 text-right">Credit</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['shop_report']['shop_summary'] ?? [] as $sr)
                                <tr><td class="py-1.5 font-semibold">{{ $sr['shop_code'] }} — {{ $sr['shop_name'] }}</td><td class="py-1.5 text-right font-mono">{{ $sr['bills_count'] }}</td><td class="py-1.5 text-right font-mono">{{ $sr['credit_notes_count'] }}</td><td class="py-1.5 text-right font-mono font-bold">₹{{ number_format((float) $sr['credit_amount'], 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="py-3 text-center text-slate-400">No shop credit notes in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($active['warehouse'] && $report['warehouse_report'])
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h3 class="text-xs font-black uppercase tracking-wider text-amber-800 mb-3">Warehouse-wise Period Summary</h3>
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead><tr class="text-slate-500"><th class="py-1.5 text-left">Warehouse</th><th class="py-1.5 text-right">Notes</th><th class="py-1.5 text-right">Gross Adj.</th><th class="py-1.5 text-right">Net Movement</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['warehouse_report']['warehouse_summary'] ?? [] as $wr)
                                <tr><td class="py-1.5 font-semibold">{{ $wr['warehouse_code'] }} — {{ $wr['warehouse_name'] }}</td><td class="py-1.5 text-right font-mono">{{ $wr['credit_notes_count'] }}</td><td class="py-1.5 text-right font-mono">₹{{ number_format((float) $wr['gross_adjustment_value'], 2) }}</td><td class="py-1.5 text-right font-mono font-bold">₹{{ number_format((float) $wr['net_movement_value'], 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="py-3 text-center text-slate-400">No warehouse credit notes in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif

            @if ($active['purchase'] && $report['purchase_report'])
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h3 class="text-xs font-black uppercase tracking-wider text-indigo-800 mb-3">Vendor-wise Period Summary</h3>
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead><tr class="text-slate-500"><th class="py-1.5 text-left">Vendor</th><th class="py-1.5 text-right">Notes</th><th class="py-1.5 text-right">Vendor Cr.</th><th class="py-1.5 text-right">Avail. (Period)</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['purchase_report']['vendor_summary'] ?? [] as $vr)
                                <tr><td class="py-1.5 font-semibold">{{ $vr['vendor_code'] }} — {{ $vr['vendor_name'] }}</td><td class="py-1.5 text-right font-mono">{{ $vr['credit_notes_count'] }}</td><td class="py-1.5 text-right font-mono">₹{{ number_format((float) $vr['vendor_credit_total'], 2) }}</td><td class="py-1.5 text-right font-mono font-bold">₹{{ number_format((float) $vr['available_credit'], 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="py-3 text-center text-slate-400">No purchase credit notes in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
                    <h3 class="text-xs font-black uppercase tracking-wider text-indigo-800 mb-3">Purchaser-wise Summary</h3>
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead><tr class="text-slate-500"><th class="py-1.5 text-left">Purchaser</th><th class="py-1.5 text-right">Notes</th><th class="py-1.5 text-right">Vendor Cr.</th><th class="py-1.5 text-right">Money IN/OUT</th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['purchase_report']['purchaser_summary'] ?? [] as $pr)
                                <tr><td class="py-1.5 font-semibold">{{ $pr['purchaser_name'] }}</td><td class="py-1.5 text-right font-mono">{{ $pr['credit_notes_count'] }}</td><td class="py-1.5 text-right font-mono">₹{{ number_format((float) $pr['vendor_credit_total'], 2) }}</td><td class="py-1.5 text-right font-mono">₹{{ number_format((float) $pr['money_in_total'], 2) }} / ₹{{ number_format((float) $pr['money_out_total'], 2) }}</td></tr>
                            @empty
                                <tr><td colspan="4" class="py-3 text-center text-slate-400">No purchaser rows in this period.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @else
        <!-- Detailed Report: Date -> Module -> Entity -> Credit Note -->
        <div class="space-y-4">
            @forelse ($report['date_groups'] as $dGroup)
                <div class="rounded-2xl border border-slate-200 bg-white shadow-xs overflow-hidden">
                    <div class="bg-slate-900 px-4 py-2.5 text-white flex items-center justify-between">
                        <span class="text-xs font-black">{{ $dGroup['formatted_date'] }}</span>
                        <span class="text-xs font-mono">{{ $dGroup['total_notes'] }} Credit Notes</span>
                    </div>
                    <div class="p-4 space-y-4">
                        @if (!empty($dGroup['shop']))
                            <div>
                                <div class="text-xs font-black text-emerald-800 mb-2">Shop Credit Notes (Subtotal: ₹{{ number_format((float) $dGroup['shop']['subtotal_amount'], 2) }})</div>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                                        <thead class="bg-emerald-50"><tr><th class="px-2 py-1.5 text-left">Shop</th><th class="px-2 py-1.5 text-left">Invoice</th><th class="px-2 py-1.5 text-left">Credit Note #</th><th class="px-2 py-1.5 text-left">Reason</th><th class="px-2 py-1.5 text-right">Amount</th></tr></thead>
                                        <tbody class="divide-y divide-slate-100">
                                            @foreach ($dGroup['shop']['shops'] as $sGroup)
                                                @foreach ($sGroup['invoices'] as $invGroup)
                                                    @foreach ($invGroup['credit_notes'] ?? [] as $cn)
                                                        <tr><td class="px-2 py-1.5">{{ $sGroup['shop_code'] }} — {{ $sGroup['shop_name'] }}</td><td class="px-2 py-1.5">{{ $invGroup['invoice_number'] }}</td><td class="px-2 py-1.5 font-mono font-bold">{{ $cn['credit_note_number'] }}</td><td class="px-2 py-1.5">{{ $cn['reason'] }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $cn['amount'], 2) }}</td></tr>
                                                    @endforeach
                                                @endforeach
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        @if (!empty($dGroup['warehouse']))
                            <div>
                                <div class="text-xs font-black text-amber-800 mb-2">Warehouse Credit Notes (Gross Adj: ₹{{ number_format((float) $dGroup['warehouse']['subtotal_gross'], 2) }})</div>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                                        <thead class="bg-amber-50"><tr><th class="px-2 py-1.5 text-left">Warehouse</th><th class="px-2 py-1.5 text-left">Credit Note #</th><th class="px-2 py-1.5 text-left">Journal</th><th class="px-2 py-1.5 text-right">Stock IN</th><th class="px-2 py-1.5 text-right">Stock OUT</th><th class="px-2 py-1.5 text-right">Damage</th></tr></thead>
                                        <tbody class="divide-y divide-slate-100">
                                            @foreach ($dGroup['warehouse']['warehouses'] as $wGroup)
                                                @foreach ($wGroup['notes'] as $wn)
                                                    <tr><td class="px-2 py-1.5">{{ $wGroup['warehouse_code'] }} — {{ $wGroup['warehouse_name'] }}</td><td class="px-2 py-1.5 font-mono font-bold">{{ $wn['credit_note_number'] }}</td><td class="px-2 py-1.5 font-mono">{{ $wn['journal_entry_ref'] ?? '—' }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $wn['stock_in_value'], 2) }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $wn['stock_out_value'], 2) }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $wn['damage_value'], 2) }}</td></tr>
                                                @endforeach
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif

                        @if (!empty($dGroup['purchase']))
                            <div>
                                <div class="text-xs font-black text-indigo-800 mb-2">Purchase Credit Notes ({{ $dGroup['purchase']['subtotal_notes'] }} notes)</div>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                                        <thead class="bg-indigo-50"><tr><th class="px-2 py-1.5 text-left">Vendor</th><th class="px-2 py-1.5 text-left">Credit Note #</th><th class="px-2 py-1.5 text-left">Invoice #</th><th class="px-2 py-1.5 text-left">Purchaser</th><th class="px-2 py-1.5 text-left">Effect</th><th class="px-2 py-1.5 text-right">Total</th><th class="px-2 py-1.5 text-right">Utilized</th><th class="px-2 py-1.5 text-right">Avail.</th></tr></thead>
                                        <tbody class="divide-y divide-slate-100">
                                            @foreach ($dGroup['purchase']['vendors'] as $vGroup)
                                                @foreach ($vGroup['invoices'] as $invGroup)
                                                    @foreach ($invGroup['notes'] as $pn)
                                                        <tr><td class="px-2 py-1.5">{{ $vGroup['vendor_code'] }} — {{ $vGroup['vendor_name'] }}</td><td class="px-2 py-1.5 font-mono font-bold">{{ $pn['credit_note_number'] }}</td><td class="px-2 py-1.5 font-mono">{{ $pn['invoice_number'] }}</td><td class="px-2 py-1.5">{{ $pn['purchaser'] ?? '—' }}</td><td class="px-2 py-1.5">{{ strtoupper((string) $pn['accounting_version']) }} / {{ $pn['money_effect_label'] }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $pn['total_amount'], 2) }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $pn['utilized_credit'], 2) }}</td><td class="px-2 py-1.5 text-right font-mono">₹{{ number_format((float) $pn['available_credit'], 2) }}</td></tr>
                                                    @endforeach
                                                @endforeach
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @empty
                <div class="rounded-2xl border border-slate-200 bg-white p-8 text-center text-xs font-semibold text-slate-400">No credit notes found for the selected filters.</div>
            @endforelse
        </div>
    @endif

    <!-- Daily Breakdown Popup Modal -->
    <div x-show="popupOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
        <div @click.away="popupOpen = false" class="max-h-[85vh] w-full max-w-4xl overflow-y-auto rounded-2xl bg-white p-5 shadow-xl space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 pb-3">
                <h3 class="text-sm font-black text-slate-900">Daily Breakdown <span x-text="popupData ? '— ' + popupData.formatted_date : ''"></span></h3>
                <button type="button" @click="popupOpen = false" class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs font-bold text-slate-700 hover:bg-slate-200">Close</button>
            </div>
            <div x-show="popupLoading" class="py-8 text-center text-xs font-semibold text-slate-500">Loading credit notes...</div>
            <div x-show="popupError" class="rounded-xl bg-rose-50 p-3 text-xs font-bold text-rose-700" x-text="popupError"></div>
            <template x-if="popupData && !popupLoading">
                <div class="space-y-4">
                    <template x-for="sec in [{key:'shop', label:'Shop Credit Notes'}, {key:'warehouse', label:'Warehouse Credit Notes'}, {key:'purchase', label:'Purchase Credit Notes'}]" :key="sec.key">
                        <div x-show="popupData.active_modules[sec.key]">
                            <h4 class="text-xs font-black uppercase tracking-wider text-slate-700 mb-2" x-text="sec.label"></h4>
                            <table class="min-w-full divide-y divide-slate-200 text-xs">
                                <thead class="bg-slate-50"><tr><th class="px-2 py-1 text-left">Credit Note #</th><th class="px-2 py-1 text-left">Entity</th><th class="px-2 py-1 text-left">Document</th><th class="px-2 py-1 text-left">Reason</th><th class="px-2 py-1 text-left">Type</th><th class="px-2 py-1 text-right">Amount / Val.</th><th class="px-2 py-1 text-left">Status</th></tr></thead>
                                <tbody class="divide-y divide-slate-100">
                                    <template x-for="n in popupData[sec.key]" :key="n.credit_note_number + n.entity">
                                        <tr>
                                            <td class="px-2 py-1 font-mono font-bold"><a x-show="n.url" :href="n.url" class="text-emerald-700 hover:underline" x-text="n.credit_note_number"></a><span x-show="!n.url" x-text="n.credit_note_number"></span></td>
                                            <td class="px-2 py-1" x-text="n.entity"></td>
                                            <td class="px-2 py-1 font-mono" x-text="n.document"></td>
                                            <td class="px-2 py-1" x-text="n.reason"></td>
                                            <td class="px-2 py-1" x-text="n.adjustment_type"></td>
                                            <td class="px-2 py-1 text-right font-mono" x-text="n.amount_display"></td>
                                            <td class="px-2 py-1" x-text="n.status"></td>
                                        </tr>
                                    </template>
                                    <tr x-show="popupData[sec.key].length === 0"><td colspan="7" class="px-2 py-2 text-center text-slate-400">No notes on this date.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </div>
</div>
@endsection
