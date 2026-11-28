@extends('admin.cashbook.layouts.app')

@section('title', 'Purchase Credit Note Report — Green Leaf Cashbook')

@section('header_title')
    <i data-lucide="shopping-bag" class="w-5 h-5 text-emerald-600"></i> Purchase Credit Note Report
@endsection

@section('header_subtitle')
    Vendor returns, shortages, price adjustments, cash refunds &amp; V1/V2 vendor credit utilization.
@endsection

@section('content')
@php
    $o = $report['overview'];
    $exportParams = array_filter([
        'timeframe' => $filters['timeframe'],
        'from_date' => $filters['from_date'],
        'to_date' => $filters['to_date'],
        'supplier_id' => $filters['supplier_id'],
        'purchaser_id' => $filters['purchaser_id'],
        'money_effect' => $filters['money_effect'],
        'inventory_action' => $filters['inventory_action'],
    ], fn ($v): bool => $v !== null && $v !== '');
@endphp

<div x-data="{ exporting: false }" class="mx-auto max-w-[96rem] space-y-5">

    <!-- Credit Note Reports Module Switcher -->
    @include('admin.cashbook.reports.partials.credit_note_reports_nav', ['activeReport' => 'purchase'])

    @if (session('error'))
        <div class="rounded-2xl border border-rose-200 bg-rose-50/80 p-4 shadow-xs flex items-center gap-3">
            <i data-lucide="alert-circle" class="w-5 h-5 text-rose-600 shrink-0"></i>
            <span class="text-xs font-bold text-rose-800">{{ session('error') }}</span>
        </div>
    @endif

    <!-- Overview Cards (7 Period + All-Time Open Balance) -->
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
        <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-slate-500">Active Notes</span>
            <span class="mt-1 block font-mono text-xl font-bold text-slate-900">{{ number_format((int) $o['total_credit_notes']) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-slate-500">{{ $o['total_affected_vendors'] }} vendors &bull; {{ $o['total_affected_invoices'] }} bills</span>
        </div>

        <div class="rounded-2xl border border-emerald-200/80 bg-emerald-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-emerald-800">Vendor Credit (Period)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-emerald-700">₹{{ number_format((float) $o['vendor_credit_total'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-emerald-600">Issued in range</span>
        </div>

        <div class="rounded-2xl border border-blue-200/80 bg-blue-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-blue-800">Money IN (Period)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-blue-700">₹{{ number_format((float) $o['money_in_total'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-blue-600">Vendor cash refunds</span>
        </div>

        <div class="rounded-2xl border border-amber-200/80 bg-amber-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-amber-800">Money OUT (Period)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-amber-700">₹{{ number_format((float) $o['money_out_total'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-amber-600">Vendor payouts</span>
        </div>

        <div class="rounded-2xl border border-slate-200/80 bg-slate-50/70 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-slate-600">Utilized (Period Notes)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-slate-900">₹{{ number_format((float) $o['period_utilized_credit'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-slate-500">Settled / applied</span>
        </div>

        <div class="rounded-2xl border border-indigo-200/80 bg-indigo-50/40 p-4 shadow-xs">
            <span class="block text-[10px] font-black uppercase tracking-wider text-indigo-800">Avail. (Period Notes)</span>
            <span class="mt-1 block font-mono text-xl font-bold text-indigo-700">₹{{ number_format((float) $o['period_available_credit'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-indigo-600">Unapplied from range</span>
        </div>

        <div class="rounded-2xl border border-teal-200/80 bg-teal-50/40 p-4 shadow-xs col-span-2 sm:col-span-1">
            <span class="block text-[10px] font-black uppercase tracking-wider text-teal-800">All-Time Open Credit</span>
            <span class="mt-1 block font-mono text-xl font-bold text-teal-700">₹{{ number_format((float) $o['all_time_available_credit'], 2) }}</span>
            <span class="mt-0.5 block text-[10px] font-semibold text-teal-600">Current vendor balance</span>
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
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes', array_merge($exportParams, ['timeframe' => $presetKey, 'report_type' => $filters['report_type'], 'from_date' => $presetKey === 'custom' ? $filters['from_date'] : null, 'to_date' => $presetKey === 'custom' ? $filters['to_date'] : null])) }}"
                        class="rounded-xl px-3 py-1.5 text-xs font-bold transition {{ $filters['timeframe'] === $presetKey ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
                        {{ $presetLabel }}
                    </a>
                @endforeach
            </div>

            <div class="flex items-center gap-2 text-xs font-semibold text-slate-500">
                <span>Scope: <strong class="text-slate-800">{{ $o['supplier_name'] }}</strong></span>
                <span>&bull;</span>
                <span>Period: <strong class="text-slate-800">{{ $o['period_label'] }}</strong></span>
            </div>
        </div>

        <form method="GET" action="{{ route('admin.cashbook.reports.purchase.credit-notes') }}" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-7 items-end">
            <input type="hidden" name="timeframe" value="custom">
            <input type="hidden" name="report_type" value="{{ $filters['report_type'] }}">

            <div>
                <label for="from_date" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">From Date</label>
                <input id="from_date" type="date" name="from_date" value="{{ $filters['from_date'] }}" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
            </div>

            <div>
                <label for="to_date" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">To Date</label>
                <input id="to_date" type="date" name="to_date" value="{{ $filters['to_date'] }}" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
            </div>

            <div>
                <label for="supplier_id" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Vendor</label>
                <select id="supplier_id" name="supplier_id" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="">All Authorized Vendors</option>
                    @foreach ($suppliers as $sup)
                        <option value="{{ $sup->id }}" @selected((int) ($filters['supplier_id'] ?? 0) === (int) $sup->id)>{{ $sup->name }} (SUP-{{ $sup->id }})</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="purchaser_id" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Purchaser</label>
                <select id="purchaser_id" name="purchaser_id" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="">All Purchasers</option>
                    <option value="unassigned" @selected($filters['purchaser_id'] === 'unassigned')>Unassigned</option>
                    @foreach ($purchasers as $pur)
                        <option value="{{ $pur->id }}" @selected((string) ($filters['purchaser_id'] ?? '') === (string) $pur->id)>{{ $pur->name }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label for="money_effect" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Money Effect</label>
                <select id="money_effect" name="money_effect" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="all">All Effects</option>
                    <option value="vendor_credit" @selected($filters['money_effect'] === 'vendor_credit')>Vendor Credit</option>
                    <option value="in" @selected($filters['money_effect'] === 'in')>Money IN (Refund)</option>
                    <option value="out" @selected($filters['money_effect'] === 'out')>Money OUT (Payout)</option>
                </select>
            </div>

            <div>
                <label for="inventory_action" class="block text-[10px] font-black uppercase tracking-wider text-slate-500 mb-1">Inv. Action</label>
                <select id="inventory_action" name="inventory_action" class="h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-800">
                    <option value="all">All Actions</option>
                    <option value="out" @selected($filters['inventory_action'] === 'out')>Stock OUT</option>
                    <option value="in" @selected($filters['inventory_action'] === 'in')>Stock IN</option>
                    <option value="damage" @selected($filters['inventory_action'] === 'damage')>Damage</option>
                    <option value="none" @selected($filters['inventory_action'] === 'none')>Financial Only</option>
                </select>
            </div>

            <div class="flex items-center gap-2">
                <button type="submit" class="h-10 flex-1 inline-flex items-center justify-center gap-1.5 rounded-xl bg-slate-900 px-3 text-xs font-bold text-white hover:bg-slate-800 transition cursor-pointer">
                    <i data-lucide="filter" class="w-3.5 h-3.5"></i>
                    <span>Apply</span>
                </button>
                <a href="{{ route('admin.cashbook.reports.purchase.credit-notes') }}" class="h-10 inline-flex items-center justify-center rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-600 hover:bg-slate-50 transition" title="Reset">
                    <i data-lucide="rotate-ccw" class="w-3.5 h-3.5"></i>
                </a>
            </div>
        </form>

        <!-- Export Controls Bar -->
        <div class="grid gap-3 pt-2 border-t border-slate-100 lg:grid-cols-2">
            <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="block text-[10px] font-black uppercase tracking-wider text-slate-700">Detailed Report Exports</span>
                    <span class="block text-[10px] font-medium text-slate-500">Vendor, Invoice, Product &amp; V1/V2 Utilization</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.detailed.pdf', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-rose-600 px-2.5 text-[11px] font-bold text-white hover:bg-rose-700 transition"><i data-lucide="file-text" class="w-3.5 h-3.5"></i><span>PDF</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.detailed.excel', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-bold text-white hover:bg-emerald-700 transition"><i data-lucide="sheet" class="w-3.5 h-3.5"></i><span>Excel (.xlsx)</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.detailed.csv', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 text-[11px] font-bold text-slate-700 hover:bg-slate-100 transition"><i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i><span>CSV</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.detailed.csv', array_merge($exportParams, ['dataset' => 'bundle'])) }}" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-semibold text-slate-600 hover:bg-slate-100 transition"><span>All CSVs (ZIP)</span></a>
                </div>
            </div>

            <div class="rounded-2xl border border-slate-200 bg-slate-50/70 p-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="block text-[10px] font-black uppercase tracking-wider text-slate-700">Summary Report Exports</span>
                    <span class="block text-[10px] font-medium text-slate-500">Daily, Vendor, Daily Vendor &amp; Purchaser</span>
                </div>
                <div class="flex flex-wrap items-center gap-1.5">
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.summary.pdf', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-rose-600 px-2.5 text-[11px] font-bold text-white hover:bg-rose-700 transition"><i data-lucide="file-text" class="w-3.5 h-3.5"></i><span>PDF</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.summary.excel', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg bg-emerald-600 px-2.5 text-[11px] font-bold text-white hover:bg-emerald-700 transition"><i data-lucide="sheet" class="w-3.5 h-3.5"></i><span>Excel (.xlsx)</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.summary.csv', $exportParams) }}" @click="exporting = true; setTimeout(() => exporting = false, 2000)" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 text-[11px] font-bold text-slate-700 hover:bg-slate-100 transition"><i data-lucide="file-spreadsheet" class="w-3.5 h-3.5"></i><span>CSV</span></a>
                    <a href="{{ route('admin.cashbook.reports.purchase.credit-notes.export.summary.csv', array_merge($exportParams, ['dataset' => 'bundle'])) }}" class="inline-flex h-8 items-center gap-1 rounded-lg border border-slate-200 bg-white px-2 text-[11px] font-semibold text-slate-600 hover:bg-slate-100 transition"><span>All CSVs (ZIP)</span></a>
                </div>
            </div>
        </div>
    </div>

    <!-- Report Type Switcher -->
    <div class="inline-flex items-center gap-1 rounded-2xl bg-slate-200/80 p-1">
        <a href="{{ route('admin.cashbook.reports.purchase.credit-notes', array_merge($exportParams, ['report_type' => 'detailed'])) }}"
            class="rounded-xl px-4 py-2 text-xs font-extrabold transition {{ $filters['report_type'] === 'detailed' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
            Detailed Report — Vendor &amp; Bill Wise
        </a>
        <a href="{{ route('admin.cashbook.reports.purchase.credit-notes', array_merge($exportParams, ['report_type' => 'summary'])) }}"
            class="rounded-xl px-4 py-2 text-xs font-extrabold transition {{ $filters['report_type'] === 'summary' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}">
            Summary Report — Daily, Vendor &amp; Purchaser
        </a>
    </div>

    @if ($filters['report_type'] === 'summary')
        <div class="space-y-5">
            <!-- A. Daily Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section A — Daily Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3 text-right">Vendors</th>
                                <th class="px-4 py-3 text-right">Bills</th>
                                <th class="px-4 py-3 text-right">Notes</th>
                                <th class="px-4 py-3 text-right">Vendor Credit</th>
                                <th class="px-4 py-3 text-right">Money IN</th>
                                <th class="px-4 py-3 text-right">Money OUT</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($report['daily_summary'] as $row)
                                <tr class="hover:bg-slate-50/70 {{ $row['credit_notes_count'] === 0 ? 'text-slate-400' : 'text-slate-800' }}">
                                    <td class="px-4 py-2.5 font-semibold">{{ $row['formatted_date'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['vendors_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['invoices_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-blue-700">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-emerald-50/70 border-t-2 border-emerald-200 font-black text-emerald-900">
                            <tr>
                                <td class="px-4 py-3">Grand Total</td>
                                <td class="px-4 py-3 text-right">—</td>
                                <td class="px-4 py-3 text-right">—</td>
                                <td class="px-4 py-3 text-right font-mono">{{ $o['total_credit_notes'] }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['vendor_credit_total'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['money_in_total'], 2) }}</td>
                                <td class="px-4 py-3 text-right font-mono">₹{{ number_format((float) $o['money_out_total'], 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <!-- B. Vendor-wise Period Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section B — Vendor-wise Period Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Code</th>
                                <th class="px-4 py-3">Vendor Name</th>
                                <th class="px-4 py-3 text-right">Bills</th>
                                <th class="px-4 py-3 text-right">Notes</th>
                                <th class="px-4 py-3 text-right">Vendor Credit</th>
                                <th class="px-4 py-3 text-right">Money IN</th>
                                <th class="px-4 py-3 text-right">Money OUT</th>
                                <th class="px-4 py-3 text-right">Utilized</th>
                                <th class="px-4 py-3 text-right">Available</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['vendor_summary'] as $row)
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-2.5 font-mono font-bold text-slate-600">{{ $row['vendor_code'] }}</td>
                                    <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['vendor_name'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['invoices_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-blue-700">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">₹{{ number_format((float) $row['utilized_credit'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono font-bold text-indigo-700">₹{{ number_format((float) $row['available_credit'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="9" class="px-4 py-8 text-center text-slate-500 font-semibold">No active purchase credit notes found.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- C. Daily Vendor-wise Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section C — Daily Vendor-wise Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Date</th>
                                <th class="px-4 py-3">Vendor</th>
                                <th class="px-4 py-3 text-right">Bills</th>
                                <th class="px-4 py-3 text-right">Notes</th>
                                <th class="px-4 py-3 text-right">Vendor Credit</th>
                                <th class="px-4 py-3 text-right">Money IN</th>
                                <th class="px-4 py-3 text-right">Money OUT</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['daily_vendor_grouped'] as $group)
                                @foreach ($group['rows'] as $row)
                                    <tr class="hover:bg-slate-50/70">
                                        <td class="px-4 py-2.5 font-semibold text-slate-700">{{ $row['formatted_date'] }}</td>
                                        <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['vendor_name'] }} <span class="font-mono text-slate-500">({{ $row['vendor_code'] }})</span></td>
                                        <td class="px-4 py-2.5 text-right font-mono">{{ $row['invoices_count'] }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-blue-700">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="bg-slate-100/80 font-bold text-slate-800">
                                    <td colspan="2" class="px-4 py-2">Daily Subtotal — {{ $group['formatted_date'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono">{{ $group['subtotal_invoices'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono">{{ $group['subtotal_notes'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_vendor_credit'], 2) }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_money_in'], 2) }}</td>
                                    <td class="px-4 py-2 text-right font-mono">₹{{ number_format((float) $group['subtotal_money_out'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500 font-semibold">No daily vendor-wise records.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- D. Purchaser-wise Summary -->
            <div class="white-card rounded-3xl overflow-hidden">
                <div class="border-b border-slate-100 px-5 py-3.5">
                    <h2 class="text-sm font-black text-slate-900">Section D — Purchaser-wise Summary</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                            <tr>
                                <th class="px-4 py-3">Purchaser</th>
                                <th class="px-4 py-3 text-right">Vendors</th>
                                <th class="px-4 py-3 text-right">Bills</th>
                                <th class="px-4 py-3 text-right">Notes</th>
                                <th class="px-4 py-3 text-right">Vendor Credit</th>
                                <th class="px-4 py-3 text-right">Money IN</th>
                                <th class="px-4 py-3 text-right">Money OUT</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($report['purchaser_summary'] as $row)
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['purchaser_name'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['vendors_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['invoices_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono">{{ $row['credit_notes_count'] }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-emerald-700">₹{{ number_format((float) $row['vendor_credit_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-blue-700">₹{{ number_format((float) $row['money_in_total'], 2) }}</td>
                                    <td class="px-4 py-2.5 text-right font-mono text-amber-700">₹{{ number_format((float) $row['money_out_total'], 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500 font-semibold">No purchaser records.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- E. Inventory Adjustment Summary -->
            @if (! empty($report['inventory_summary']))
                <div class="white-card rounded-3xl overflow-hidden">
                    <div class="border-b border-slate-100 px-5 py-3.5">
                        <h2 class="text-sm font-black text-slate-900">Section E — Inventory Adjustment Summary</h2>
                        <p class="text-[11px] font-medium text-slate-500">Stock valuation kept separate from vendor financial credit totals.</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-slate-50 border-b border-slate-200 text-[10px] font-black uppercase tracking-wider text-slate-500">
                                <tr>
                                    <th class="px-4 py-3">SKU</th>
                                    <th class="px-4 py-3">Product</th>
                                    <th class="px-4 py-3">Grade</th>
                                    <th class="px-4 py-3">Action</th>
                                    <th class="px-4 py-3 text-right">Quantity</th>
                                    <th class="px-4 py-3 text-right">Stock Valuation</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                @foreach ($report['inventory_summary'] as $row)
                                    <tr class="hover:bg-slate-50/70">
                                        <td class="px-4 py-2.5 font-mono text-slate-600">{{ $row['product_code'] }}</td>
                                        <td class="px-4 py-2.5 font-semibold text-slate-900">{{ $row['product_name'] }}</td>
                                        <td class="px-4 py-2.5">{{ $row['grade'] }}</td>
                                        <td class="px-4 py-2.5 font-bold">{{ $row['inventory_action_label'] }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono">{{ number_format((float) $row['quantity'], 2) }} {{ $row['unit'] }}</td>
                                        <td class="px-4 py-2.5 text-right font-mono font-bold">₹{{ number_format((float) $row['stock_valuation'], 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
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
                            &bull; VC: <span class="font-mono text-emerald-300">₹{{ number_format((float) $dateGroup['subtotal_vendor_credit'], 2) }}</span>
                            &bull; IN: <span class="font-mono text-blue-300">₹{{ number_format((float) $dateGroup['subtotal_money_in'], 2) }}</span>
                            &bull; OUT: <span class="font-mono text-amber-300">₹{{ number_format((float) $dateGroup['subtotal_money_out'], 2) }}</span>
                        </div>
                    </div>

                    <div class="p-4 sm:p-5 space-y-4">
                        @foreach ($dateGroup['vendors'] as $vendorGroup)
                            <div class="rounded-2xl border border-slate-200 overflow-hidden">
                                <div class="bg-emerald-50/70 border-b border-emerald-200 px-4 py-2.5 flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono text-xs font-black text-emerald-900 bg-white border border-emerald-200 px-2 py-0.5 rounded-lg">{{ $vendorGroup['vendor_code'] }}</span>
                                        <span class="text-sm font-black text-emerald-950">{{ $vendorGroup['vendor_name'] }}</span>
                                    </div>
                                    <div class="text-xs font-bold text-emerald-800">
                                        Notes: <span class="font-mono">{{ $vendorGroup['subtotal_notes'] }}</span>
                                        &bull; VC: <span class="font-mono">₹{{ number_format((float) $vendorGroup['subtotal_vendor_credit'], 2) }}</span>
                                        &bull; IN: <span class="font-mono">₹{{ number_format((float) $vendorGroup['subtotal_money_in'], 2) }}</span>
                                        &bull; OUT: <span class="font-mono">₹{{ number_format((float) $vendorGroup['subtotal_money_out'], 2) }}</span>
                                    </div>
                                </div>

                                <div class="p-4 space-y-4 bg-white">
                                    @foreach ($vendorGroup['invoices'] as $invGroup)
                                        <div class="rounded-xl border border-slate-200 p-3 space-y-3">
                                            <div class="text-xs font-bold text-slate-700 border-b border-slate-100 pb-2">
                                                Purchase Invoice: <span class="font-mono text-slate-900">{{ $invGroup['invoice_number'] }}</span>
                                                @if ($invGroup['formatted_invoice_date'] !== '—')
                                                    <span class="text-slate-400 font-normal ml-2">({{ $invGroup['formatted_invoice_date'] }})</span>
                                                @endif
                                            </div>

                                            @foreach ($invGroup['notes'] as $note)
                                                <div class="rounded-xl bg-slate-50/70 border border-slate-200/80 p-3 space-y-2">
                                                    <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                                                        <div class="flex flex-wrap items-center gap-2">
                                                            <span class="font-mono font-black text-slate-900">{{ $note['credit_note_number'] }}</span>
                                                            <span class="rounded-md bg-slate-200/80 px-1.5 py-0.5 text-[10px] font-black text-slate-700">{{ $note['accounting_version'] }}</span>
                                                            <span class="rounded-full bg-emerald-100 text-emerald-800 px-2 py-0.5 text-[10px] font-black uppercase">{{ $note['status'] }}</span>
                                                            <span class="text-slate-500">Purchaser: <strong class="text-slate-800">{{ $note['purchaser'] }}</strong></span>
                                                            <span class="text-slate-500">Reason: <strong class="text-slate-800">{{ $note['reason'] }}</strong></span>
                                                            @if ($note['vendor_credit_note_ref'] !== '—')
                                                                <span class="text-slate-500">Ref: <strong class="font-mono text-slate-800">{{ $note['vendor_credit_note_ref'] }}</strong></span>
                                                            @endif
                                                        </div>
                                                        <div class="flex items-center gap-3">
                                                            <span class="text-slate-500">{{ $note['money_effect_label'] }}: <strong class="font-mono text-emerald-700">₹{{ number_format((float) $note['total_amount'], 2) }}</strong></span>
                                                            @if ($note['money_effect'] === 'vendor_credit')
                                                                <span class="text-slate-500">Utilized: <strong class="font-mono text-slate-800">₹{{ number_format((float) $note['utilized_credit'], 2) }}</strong></span>
                                                                <span class="text-slate-500">Avail: <strong class="font-mono text-indigo-700">₹{{ number_format((float) $note['available_credit'], 2) }}</strong></span>
                                                            @endif
                                                        </div>
                                                    </div>

                                                    @if ($note['notes'] !== '')
                                                        <p class="text-[11px] text-slate-600 italic">Notes: {{ $note['notes'] }}</p>
                                                    @endif

                                                    @if (! empty($note['items']))
                                                        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
                                                            <table class="w-full text-left text-[11px]">
                                                                <thead class="bg-slate-100 text-[10px] font-black uppercase tracking-wider text-slate-600">
                                                                    <tr>
                                                                        <th class="px-3 py-2">SKU</th>
                                                                        <th class="px-3 py-2">Product</th>
                                                                        <th class="px-3 py-2">Grade</th>
                                                                        <th class="px-3 py-2 text-right">Qty</th>
                                                                        <th class="px-3 py-2 text-right">Base Qty</th>
                                                                        <th class="px-3 py-2 text-right">Unit Price</th>
                                                                        <th class="px-3 py-2 text-right">Line Total</th>
                                                                        <th class="px-3 py-2">Action</th>
                                                                        <th class="px-3 py-2">Refs</th>
                                                                    </tr>
                                                                </thead>
                                                                <tbody class="divide-y divide-slate-100">
                                                                    @foreach ($note['items'] as $item)
                                                                        <tr>
                                                                            <td class="px-3 py-1.5 font-mono text-slate-600">{{ $item['product_code'] }}</td>
                                                                            <td class="px-3 py-1.5 font-semibold text-slate-800">{{ $item['product_name'] }}</td>
                                                                            <td class="px-3 py-1.5">{{ $item['grade'] }}</td>
                                                                            <td class="px-3 py-1.5 text-right font-mono">{{ number_format((float) $item['quantity'], 2) }} {{ $item['unit'] }}</td>
                                                                            <td class="px-3 py-1.5 text-right font-mono">{{ number_format((float) $item['base_qty'], 2) }}</td>
                                                                            <td class="px-3 py-1.5 text-right font-mono">₹{{ number_format((float) $item['unit_price'], 2) }}</td>
                                                                            <td class="px-3 py-1.5 text-right font-mono font-bold">₹{{ number_format((float) $item['line_total'], 2) }}</td>
                                                                            <td class="px-3 py-1.5">{{ $item['inventory_action_label'] }}</td>
                                                                            <td class="px-3 py-1.5 font-mono text-slate-500">{{ $item['stock_movement_ref'] }} / {{ $item['wastage_ref'] }}</td>
                                                                        </tr>
                                                                    @endforeach
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @empty
                <div class="white-card rounded-3xl p-10 text-center space-y-2">
                    <i data-lucide="shopping-bag" class="w-10 h-10 text-slate-300 mx-auto"></i>
                    <h3 class="text-sm font-black text-slate-800">No Active Purchase Credit Notes Found</h3>
                    <p class="text-xs font-medium text-slate-500">There are no active purchase credit notes matching your selected filters.</p>
                </div>
            @endforelse

            @if ($report['paginator'])
                <div class="pt-2">{{ $report['paginator']->links() }}</div>
            @endif
        </div>
    @endif
</div>
@endsection
