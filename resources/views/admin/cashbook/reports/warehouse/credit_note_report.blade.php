@extends('admin.cashbook.layouts.app')

@section('title', 'Warehouse Credit Note Report — Green Leaf Cashbook')

@section('header_title')
    <i data-lucide="warehouse" class="w-5 h-5 text-emerald-600"></i> Warehouse Credit Note Report
@endsection

@section('header_subtitle')
    Stock valuation &amp; journal adjustment reporting (Stock IN, Stock OUT FIFO, Damage FIFO). Not customer/vendor cash credits.
@endsection

@section('content')
@php
    $o = $report['overview'];
    $exportParams = array_filter([
        'timeframe' => $filters['timeframe'],
        'from_date' => $filters['from_date'],
        'to_date' => $filters['to_date'],
        'warehouse_id' => $filters['warehouse_id'],
        'inventory_action' => $filters['inventory_action'],
        'product_id' => $filters['product_id'],
        'grade' => $filters['grade'],
    ], fn ($v): bool => $v !== null && $v !== '');
@endphp

<div x-data="{ exporting: false }" class="mx-auto max-w-[96rem] space-y-5">

    <!-- Credit Note Reports Module Switcher -->
    @include('admin.cashbook.reports.partials.credit_note_reports_nav', ['activeReport' => 'warehouse'])

    @if (session('error'))
        <div class="rounded-2xl border border-rose-200 bg-rose-50/80 p-4 shadow-xs flex items-center gap-3">
            <i data-lucide="alert-circle" class="w-5 h-5 text-rose-600 shrink-0"></i>
            <span class="text-xs font-bold text-rose-800">{{ session('error') }}</span>
        </div>
    @endif

    <!-- Overview Cards (6 Cards) -->
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-slate-500">Active Notes</span>
            <span class="mt-1 block font-mono text-xl font-bold text-slate-900">{{ number_format((int) $o['total_credit_notes']) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-slate-500">{{ $o['total_affected_warehouses'] }} {{ Str::plural('warehouse', $o['total_affected_warehouses']) }}</span>
        </div>

        <div class="rounded-2xl border border-emerald-200/80 bg-emerald-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-emerald-800">Stock IN Valuation</span>
            <span class="mt-1 block font-mono text-xl font-bold text-emerald-700">₹{{ number_format((float) $o['stock_in_value'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-emerald-600">Inventory Debit (+)</span>
        </div>

        <div class="rounded-2xl border border-amber-200/80 bg-amber-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-amber-800">Stock OUT (FIFO)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-amber-700">₹{{ number_format((float) $o['stock_out_value'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-amber-600">Inventory Credit (−)</span>
        </div>

        <div class="rounded-2xl border border-rose-200/80 bg-rose-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-rose-800">Damage (FIFO)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-rose-700">₹{{ number_format((float) $o['damage_value'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-rose-600">Wastage Write-off (−)</span>
        </div>

        <div class="rounded-2xl border border-slate-200/80 bg-slate-50/70 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-slate-600">Gross Adjustment</span>
            <span class="mt-1 block font-mono text-xl font-bold text-slate-900">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-slate-500">IN + OUT + Damage</span>
        </div>

        <div class="rounded-2xl border border-indigo-200/80 bg-indigo-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-indigo-800">Net Stock Movement</span>
            <span class="mt-1 block font-mono text-xl font-bold {{ $o['net_movement_value'] >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                {{ $o['net_movement_value'] < 0 ? '−' : '' }}₹{{ number_format(abs((float) $o['net_movement_value']), 2) }}
            </span>
            <span class="mt-0.5 block text-[10px] font-semibold text-indigo-600">IN − OUT − Damage</span>
        </div>
    </div>

    <!-- Filters & Exports -->
    <div class="white-card rounded-3xl p-4 sm:p-5 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-3">
            <div class="inline-flex flex-wrap items-center gap-1 rounded-2xl bg-slate-100 p-1" role="group" aria-label="Date preset filters">
                @foreach ([
                    'today' => 'Today',
                    'yesterday' => 'Yesterday',
                    'this_week' => 'This Week',
                    'this_month' => 'This Month',
                    'custom' => 'Custom Period',
                ] as $presetKey => $presetLabel)
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes', array_merge($exportParams, ['timeframe' => $presetKey, 'report_type' => $filters['report_type'], 'from_date' => $presetKey === 'custom' ? $filters['from_date'] : null, 'to_date' => $presetKey === 'custom' ? $filters['to_date'] : null])) }}"
                        class="rounded-xl px-3 py-1.5 text-xs font-bold transition {{ $filters['timeframe'] === $presetKey ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
                        {{ $presetLabel }}
                    </a>
                @endforeach
            </div>

            <div class="flex items-center gap-2 text-xs font-semibold text-slate-500">
                <span>Scope: <strong class="text-slate-800">{{ $o['warehouse_name'] }}</strong></span>
                <span>&bull;</span>
                <span>Period: <strong class="text-slate-800">{{ $o['period_label'] }}</strong></span>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.cashbook.reports.warehouse.credit-notes') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-7 items-end">
            <input type="hidden" name="timeframe" value="custom">
            <input type="hidden" name="report_type" value="{{ $filters['report_type'] }}">

            <div>
                <label for="from_date" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">From Date</label>
                <input id="from_date" type="date" name="from_date" value="{{ $filters['from_date'] }}"
                    class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
            </div>

            <div>
                <label for="to_date" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">To Date</label>
                <input id="to_date" type="date" name="to_date" value="{{ $filters['to_date'] }}"
                    class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
            </div>

            <div>
                <label for="warehouse_id" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Warehouse</label>
                <select id="warehouse_id" name="warehouse_id" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="">All Authorized Warehouses</option>
                    @foreach ($warehouses as $wh)
                        <option value="{{ $wh->id }}" @selected((int) ($filters['warehouse_id'] ?? 0) === (int) $wh->id)>{{ $wh->name }} ({{ $wh->code }})</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="inventory_action" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Action</label>
                <select id="inventory_action" name="inventory_action" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="all">All Actions</option>
                    <option value="in" @selected($filters['inventory_action'] === 'in')>Stock IN</option>
                    <option value="out" @selected($filters['inventory_action'] === 'out')>Stock OUT</option>
                    <option value="damage" @selected($filters['inventory_action'] === 'damage')>Damage</option>
                </select>
            </div>

            <div>
                <label for="product_id" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Product</label>
                <select id="product_id" name="product_id" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="">All Products</option>
                    @foreach ($products as $prod)
                        <option value="{{ $prod->id }}" @selected((int) ($filters['product_id'] ?? 0) === (int) $prod->id)>{{ $prod->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="grade" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Grade</label>
                <select id="grade" name="grade" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="all">All Grades</option>
                    @foreach (['A', 'B', 'C', 'U'] as $g)
                        <option value="{{ $g }}" @selected($filters['grade'] === $g)>Grade {{ $g }}</option>
                    @endforeach
                </select>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="h-10 flex-1 inline-flex items-center justify-center gap-1.5 rounded-xl bg-slate-900 px-3 text-xs font-bold text-white hover:bg-slate-800 transition cursor-pointer">
                    <i data-lucide="filter" class="w-3.5 h-3.5"></i>
                    <span>Apply</span>
                </button>
                <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes') }}" class="h-10 inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-600 hover:bg-slate-50 transition" title="Reset">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                </a>
            </div>
        </form>

        <!-- Export Controls Bar -->
        <div class="grid gap-3 pt-2 border-t border-slate-100 lg:grid-cols-2">
            <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="block text-[10px] font-black uppercase tracking-wider text-slate-700">Detailed Report Exports</span>
                    <span class="block text-[10px] font-medium text-slate-500">Warehouse &amp; Product Stock Valuation</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.pdf', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-rose-600 px-2.5 text-[11px] font-bold text-white hover:bg-rose-700 transition"><i data-lucide="file-text" class="w-3.5 h-3.5"></i><span>PDF</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.excel', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-bold text-white hover:bg-emerald-700 transition"><i data-lucide="sheet" class="w-3.5 h-3.5"></i><span>Excel (.xlsx)</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.csv', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 text-[11px] font-bold text-slate-700 hover:bg-slate-100 transition"><i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i><span>CSV</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.csv', array_merge($exportParams, ['dataset' => 'bundle'])) }}" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-semibold text-slate-600 hover:bg-slate-100 transition"><span>All CSVs (ZIP)</span></a>
                </div>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="block text-[10px] font-black uppercase tracking-wider text-slate-700">Summary Report Exports</span>
                    <span class="block text-[10px] font-medium text-slate-500">Daily, Warehouse-wise &amp; Daily Warehouse-wise</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.summary.pdf', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-rose-600 px-2.5 text-[11px] font-bold text-white hover:bg-rose-700 transition"><i data-lucide="file-text" class="w-3.5 h-3.5"></i><span>PDF</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.summary.excel', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-bold text-white hover:bg-emerald-700 transition"><i data-lucide="sheet" class="w-3.5 h-3.5"></i><span>Excel (.xlsx)</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.summary.csv', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 text-[11px] font-bold text-slate-700 hover:bg-slate-100 transition"><i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i><span>CSV</span></a>
                    <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes.export.summary.csv', array_merge($exportParams, ['dataset' => 'bundle'])) }}" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-semibold text-slate-600 hover:bg-slate-100 transition"><span>All CSVs (ZIP)</span></a>
                </div>
            </div>
        </div>
    </div>

    <!-- Report Type Switcher -->
    <div class="inline-flex items-center gap-1 rounded-2xl bg-slate-200/80 p-1">
        <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes', array_merge($exportParams, ['report_type' => 'detailed'])) }}"
            class="rounded-xl px-4 py-2 text-xs font-extrabold transition {{ $filters['report_type'] === 'detailed' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
            Detailed Report — Warehouse &amp; Product Wise
        </a>
        <a href="{{ route('admin.cashbook.reports.warehouse.credit-notes', array_merge($exportParams, ['report_type' => 'summary'])) }}"
            class="rounded-xl px-4 py-2 text-xs font-extrabold transition {{ $filters['report_type'] === 'summary' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
            Summary Report — Daily &amp; Warehouse Wise
        </a>
    </div>

    @if ($filters['report_type'] === 'summary')
        <div class="space-y-5">
            <!-- A. Daily Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section A — Daily Summary</h2>
                    <p class="text-[11px] font-medium text-slate-500">Every business date in the selected period, including zero-note dates.</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3 text-right">Warehouses</th>
                                <th class="px-4 py-3 text-right">Credit Notes</th>
                                <th class="px-4 py-3 text-right">Stock IN Value</th>
                                <th class="px-4 py-3 text-right">Stock OUT Value</th>
                                <th class="px-4 py-3 text-right">Damage Value</th>
                                <th class="px-4 py-3 text-right">Gross Adjustment</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($report['daily_summary'] as $row)
                                <tr class="hover:bg-slate-50/70 {{ $row['credit_notes_count'] === 0 ? 'text-slate-400' : 'text-slate-800' }}">
                                    <td class="px-4 py-2.5 font-semibold">{{ $row['formatted_date'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['warehouses_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-rose-700">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono font-bold">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-emerald-50/70 border-t-2 border-emerald-200 font-black text-emerald-900">
                            <tr>
                                <td class="px-4 py-3">Grand Total</td>
                                <td class="px-4 py-3 text-right">—</td>
                                <td class="px-4 py-3 text-right font-mono">{{ $o['total_credit_notes'] }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['stock_in_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['stock_out_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['damage_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- B. Warehouse-wise Period Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section B — Warehouse-wise Period Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Warehouse Code</th>
                                <th class="px-4 py-3">Warehouse Name</th>
                                <th class="px-4 py-3 text-right">Credit Notes</th>
                                <th class="px-4 py-3 text-right">Stock IN Value</th>
                                <th class="px-4 py-3 text-right">Stock OUT Value</th>
                                <th class="px-4 py-3 text-right">Damage Value</th>
                                <th class="px-4 py-3 text-right">Gross Adjustment</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['warehouse_summary'] as $row)
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-2.5 font-mono font-bold text-slate-700">{{ $row['warehouse_code'] }}</td>
                                    <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['warehouse_name'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-rose-700">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono font-bold">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500 font-semibold">No active warehouse credit notes found for the selected filters.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- C. Daily Warehouse-wise Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section C — Daily Warehouse-wise Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3">Warehouse</th>
                                <th class="px-4 py-3 text-right">Credit Notes</th>
                                <th class="px-4 py-3 text-right">Stock IN Value</th>
                                <th class="px-4 py-3 text-right">Stock OUT Value</th>
                                <th class="px-4 py-3 text-right">Damage Value</th>
                                <th class="px-4 py-3 text-right">Gross Adjustment</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['daily_warehouse_grouped'] as $group)
                                @foreach ($group['rows'] as $row)
                                    <tr class="hover:bg-slate-50/70">
                                        <td class="px-4 py-2.5 font-semibold text-slate-700">{{ $row['formatted_date'] }}</td>
                                        <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['warehouse_name'] }} <span class="font-mono text-slate-500">({{ $row['warehouse_code'] }})</span></td>
                                        <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['stock_in_value'], 2) }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['stock_out_value'], 2) }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-rose-700">₹{{ number_format((float) $row['damage_value'], 2) }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono font-bold">₹{{ number_format((float) $row['gross_adjustment_value'], 2) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="bg-slate-100/80 font-bold text-slate-800">
                                    <td colspan="2" class="px-4 py-2">Daily Subtotal — {{ $group['formatted_date'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono">{{ $group['subtotal_notes'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_in'], 2) }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_out'], 2) }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_damage'], 2) }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_gross'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500 font-semibold">No daily warehouse-wise credit notes found.</td></tr>
                            @endforelse
                        </tbody>
                        <tfoot class="bg-emerald-50/70 border-t-2 border-emerald-200 font-black text-emerald-900">
                            <tr>
                                <td colspan="2" class="px-4 py-3">Period Grand Total</td>
                                <td class="px-4 py-3 text-right font-mono">{{ $o['total_credit_notes'] }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['stock_in_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['stock_out_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['damage_value'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    @else
        <!-- DETAILED REPORT VIEW -->
        <div class="space-y-5">
            @forelse ($report['date_groups'] as $dateGroup)
                <div class="white-card rounded-3xl overflow-hidden">
                    <div class="bg-slate-900 text-white px-5 py-3 flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-2">
                            <i data-lucide="calendar" class="w-4 h-4 text-emerald-400"></i>
                            <span class="text-sm font-black">{{ $dateGroup['formatted_date'] }}</span>
                        </div>
                        <div class="text-xs font-bold text-slate-200">
                            {{ $dateGroup['subtotal_notes'] }} {{ Str::plural('Note', $dateGroup['subtotal_notes']) }}
                            &bull; IN: <span class="font-mono text-emerald-300">₹{{ number_format((float) $dateGroup['subtotal_in'], 2) }}</span>
                            &bull; OUT: <span class="font-mono text-amber-300">₹{{ number_format((float) $dateGroup['subtotal_out'], 2) }}</span>
                            &bull; Damage: <span class="font-mono text-rose-300">₹{{ number_format((float) $dateGroup['subtotal_damage'], 2) }}</span>
                        </div>
                    </div>

                    <div class="p-4 sm:p-5 space-y-4">
                        @foreach ($dateGroup['warehouses'] as $whGroup)
                            <div class="rounded-2xl border border-slate-200 overflow-hidden">
                                <div class="bg-emerald-50/70 border-b border-emerald-200 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono text-xs font-black text-emerald-900 bg-white border border-emerald-200 px-2 py-0.5 rounded-lg">{{ $whGroup['warehouse_code'] }}</span>
                                        <span class="text-sm font-black text-emerald-950">{{ $whGroup['warehouse_name'] }}</span>
                                    </div>
                                    <div class="text-xs font-bold text-emerald-800">
                                        Notes: <span class="font-mono">{{ $whGroup['subtotal_notes'] }}</span>
                                        &bull; Warehouse Subtotal: <span class="font-mono">₹{{ number_format((float) $whGroup['subtotal_gross'], 2) }}</span>
                                    </div>
                                </div>

                                <div class="p-4 space-y-4 bg-white">
                                    @foreach ($whGroup['notes'] as $note)
                                        <div class="rounded-xl bg-slate-50/70 border border-slate-200/80 p-3 space-y-2.5">
                                            <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <a href="{{ route('admin.cashbook.warehouse-credit-notes.show', $note['public_uuid']) }}" class="font-mono font-black text-indigo-600 hover:underline">
                                                        {{ $note['credit_note_number'] }}
                                                    </a>
                                                    <span class="rounded-full bg-emerald-100 text-emerald-800 px-2 py-0.5 text-[10px] font-black uppercase">{{ $note['status'] }}</span>
                                                    <span class="text-slate-500">Action: <strong class="text-slate-800">{{ $note['inventory_action_label'] }}</strong></span>
                                                    <span class="text-slate-500">Reason: <strong class="text-slate-800">{{ $note['reason'] }}</strong></span>
                                                    <span class="text-slate-500">Journal: <strong class="font-mono text-slate-800">{{ $note['journal_entry_ref'] }}</strong></span>
                                                </div>
                                                <div class="text-slate-500">
                                                    Finalized by <strong class="text-slate-800">{{ $note['finalized_by'] }}</strong> ({{ $note['finalized_at'] }})
                                                </div>
                                            </div>

                                            @if ($note['remarks'] !== '')
                                                <p class="text-[11px] text-slate-600 italic">Remarks: {{ $note['remarks'] }}</p>
                                            @endif

                                            <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                                                <table class="w-full text-left text-[11px]">
                                                    <thead class="bg-slate-100 text-[10px] font-black uppercase tracking-wider text-slate-600">
                                                        <tr>
                                                            <th class="px-3 py-2">Product Code</th>
                                                            <th class="px-3 py-2">Product Name</th>
                                                            <th class="px-3 py-2">Grade</th>
                                                            <th class="px-3 py-2">Action</th>
                                                            <th class="px-3 py-2 text-right">Qty</th>
                                                            <th class="px-3 py-2 text-right">Base Qty</th>
                                                            <th class="px-3 py-2 text-right">Val. Rate</th>
                                                            <th class="px-3 py-2 text-right">Stock IN Value</th>
                                                            <th class="px-3 py-2 text-right">FIFO Cost</th>
                                                            <th class="px-3 py-2">Wastage</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody class="divide-y divide-slate-100">
                                                        @foreach ($note['items'] as $item)
                                                            <tr>
                                                                <td class="px-3 py-1.5 font-mono text-slate-600">{{ $item['product_code'] }}</td>
                                                                <td class="px-3 py-1.5 font-semibold text-slate-800">{{ $item['product_name'] }}</td>
                                                                <td class="px-3 py-1.5">{{ $item['grade'] }}</td>
                                                                <td class="px-3 py-1.5 font-bold">{{ $item['inventory_action_label'] }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono">{{ number_format((float) $item['quantity'], 2) }} {{ $item['unit'] }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono">{{ number_format((float) $item['base_qty'], 2) }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono">₹{{ number_format((float) $item['valuation_rate'], 2) }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $item['stock_in_value'], 2) }}</td>
                                                                <td class="px-3 py-1.5 text-right font-mono text-amber-700">₹{{ number_format((float) $item['fifo_cost'], 2) }}</td>
                                                                <td class="px-3 py-1.5 font-mono text-slate-500">{{ $item['wastage_ref'] }}</td>
                                                            </tr>
                                                        @endforeach
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="white-card rounded-3xl p-10 text-center space-y-2">
                    <i data-lucide="warehouse" class="w-10 h-10 text-slate-300 mx-auto"></i>
                    <h3 class="text-sm font-black text-slate-800">No Active Warehouse Credit Notes Found</h3>
                    <p class="text-xs font-medium text-slate-500">There are no finalized warehouse credit notes matching your selected filters.</p>
                </div>
            @endforelse

            @if ($report['paginator'])
                <div class="pt-2">{{ $report['paginator']->links() }}</div>
            @endif

            <div class="rounded-3xl bg-slate-900 text-white px-6 py-4 flex flex-wrap items-center justify-between gap-3 shadow-sm">
                <div>
                    <span class="block text-[10px] font-black uppercase tracking-wider text-emerald-400">Period Grand Total (Stock Valuation)</span>
                    <span class="text-sm font-bold">{{ $o['period_label'] }} &bull; {{ $o['warehouse_name'] }}</span>
                </div>
                <div class="flex flex-wrap items-center gap-5 text-xs font-bold">
                    <span>Notes: <strong class="font-mono">{{ $o['total_credit_notes'] }}</strong></span>
                    <span>IN: <strong class="font-mono text-emerald-300">₹{{ number_format((float) $o['stock_in_value'], 2) }}</strong></span>
                    <span>OUT: <strong class="font-mono text-amber-300">₹{{ number_format((float) $o['stock_out_value'], 2) }}</strong></span>
                    <span>Damage: <strong class="font-mono text-rose-300">₹{{ number_format((float) $o['damage_value'], 2) }}</strong></span>
                    <span>Gross: <strong class="font-mono text-white">₹{{ number_format((float) $o['gross_adjustment_value'], 2) }}</strong></span>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
