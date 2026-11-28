@extends('admin.cashbook.layouts.app')

@section('title', 'Tray Assets Management')

@section('content')
<div
    x-data="trayDashboard({
        shops: @js($shopCards->values()),
        trayTypes: @js($trayTypesFilter->values()),
        traysMaster: @js($trays->values()),
        summary: {
            totalOwned: {{ (int) $totalOwned }},
            totalWithShops: {{ (int) $totalWithShops }},
            totalSent: {{ (int) $totalSent }},
            totalReturned: {{ (int) $totalReturned }},
            totalAdjustments: {{ (int) $totalAdjustments }},
            shopsHoldingCount: {{ (int) $shopsHoldingCount }}
        },
        completePdfBaseUrl: '{{ route('admin.cashbook.assets.trays.pdf') }}',
        csrfToken: '{{ csrf_token() }}',
        todayDate: '{{ now()->format('Y-m-d') }}',
        canManage: @js(auth()->user()?->can('cashbook.inventory.manage') ?? false)
    })"
    class="space-y-5 min-w-0 max-w-full overflow-x-hidden"
>
    <!-- Live Toast Banner -->
    <div
        x-show="toast.show"
        x-cloak
        x-transition
        class="p-3.5 rounded-xl border text-sm font-bold flex items-center justify-between gap-3"
        :class="toast.type === 'error' ? 'bg-rose-50 border-rose-200 text-rose-800' : 'bg-emerald-50 border-emerald-200 text-emerald-800'"
    >
        <span x-text="toast.message"></span>
        <button type="button" @click="toast.show = false" class="text-xs opacity-70 hover:opacity-100">Dismiss</button>
    </div>

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 min-w-0">
        <div class="min-w-0">
            <div class="flex items-center gap-2 flex-wrap">
                <h1 class="text-2xl font-black text-slate-900 tracking-tight">Tray Assets</h1>
                <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-teal-50 text-teal-700 border border-teal-200">
                    Shop-Wise Ledger
                </span>
            </div>
            <p class="text-xs sm:text-sm text-slate-500 font-medium mt-0.5 break-words">
                Authoritative holdings (<code class="text-[11px] font-mono bg-slate-100 px-1 py-0.5 rounded">Sent − Returned + Adjustments</code>) across Loadout, Returns &amp; Admin Corrections.
            </p>
        </div>

        <div class="flex items-center gap-2 flex-wrap shrink-0">
            <a
                :href="completePdfUrl"
                class="inline-flex items-center gap-1.5 px-3.5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white text-xs sm:text-sm font-bold rounded-xl shadow-sm transition"
            >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                </svg>
                Download PDF
            </a>

            <button
                type="button"
                @click="showTrayMaster = !showTrayMaster"
                class="inline-flex items-center gap-1.5 px-3.5 py-2.5 bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 text-xs sm:text-sm font-bold rounded-xl shadow-sm transition"
            >
                <svg class="w-4 h-4 text-slate-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                </svg>
                <span x-text="showTrayMaster ? 'Hide Tray Master' : 'Tray Master (' + traysMaster.length + ')'">Tray Master ({{ count($trays) }})</span>
            </button>

            @can('cashbook.inventory.manage')
            <button
                type="button"
                onclick="document.getElementById('add-tray-modal').classList.remove('hidden')"
                class="inline-flex items-center gap-1.5 px-3.5 py-2.5 bg-slate-900 hover:bg-slate-800 text-white text-xs sm:text-sm font-bold rounded-xl shadow-sm transition"
            >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15" /></svg>
                Add Tray Type
            </button>
            @endcan
        </div>
    </div>

    <!-- Compact Summary Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4">
        <div class="bg-white p-3.5 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm min-w-0">
            <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-blue-600 truncate">With Shops (Holding)</p>
            <p class="text-2xl sm:text-3xl font-black text-blue-600 mt-1" x-text="formatNum(summary.totalWithShops)">{{ number_format($totalWithShops) }}</p>
            <p class="text-[11px] text-slate-400 font-medium mt-1 truncate">Net adj: <span x-text="formatSigned(summary.totalAdjustments)"></span></p>
        </div>

        <div class="bg-white p-3.5 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm min-w-0">
            <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-500 truncate">Total Trays Sent</p>
            <p class="text-2xl sm:text-3xl font-black text-slate-900 mt-1" x-text="formatNum(summary.totalSent)">{{ number_format($totalSent) }}</p>
            <p class="text-[11px] text-slate-400 font-medium mt-1 truncate">Cumulative Loadout OUT</p>
        </div>

        <div class="bg-white p-3.5 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm min-w-0">
            <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-emerald-600 truncate">Total Trays Returned</p>
            <p class="text-2xl sm:text-3xl font-black text-emerald-600 mt-1" x-text="formatNum(summary.totalReturned)">{{ number_format($totalReturned) }}</p>
            <p class="text-[11px] text-slate-400 font-medium mt-1 truncate">API + Admin returns</p>
        </div>

        <div class="bg-white p-3.5 sm:p-5 rounded-2xl border border-slate-200/80 shadow-sm min-w-0">
            <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-slate-500 truncate">Shops Holding Trays</p>
            <p class="text-2xl sm:text-3xl font-black text-slate-900 mt-1" x-text="formatNum(summary.shopsHoldingCount)">{{ number_format($shopsHoldingCount) }}</p>
            <p class="text-[11px] text-slate-400 font-medium mt-1 truncate">of <span x-text="shops.length">{{ count($shopCards) }}</span> tracked shops</p>
        </div>
    </div>

    <!-- Collapsible Tray-Type Master Summary -->
    <div x-show="showTrayMaster" x-cloak class="bg-white rounded-2xl border border-slate-200/80 shadow-sm overflow-hidden">
        <div class="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3">
            <div>
                <h2 class="text-sm sm:text-base font-extrabold text-slate-900">Tray Types &amp; Master Inventory</h2>
                <p class="text-xs text-slate-500 font-medium">Configure Total Owned counts or inspect per-type history.</p>
            </div>
            <span class="text-xs font-semibold px-2.5 py-1 bg-slate-100 text-slate-600 rounded-lg" x-text="traysMaster.length + ' Types'">{{ count($trays) }} Types</span>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-50 text-slate-700 uppercase font-black text-[11px] tracking-wider border-b border-slate-100">
                    <tr>
                        <th class="py-3 px-4 sm:px-5">Tray Name</th>
                        <th class="py-3 px-4 sm:px-5 text-right">Total Owned</th>
                        <th class="py-3 px-4 sm:px-5 text-right">With Shops</th>
                        <th class="py-3 px-4 sm:px-5 text-right">In Warehouse</th>
                        <th class="py-3 px-4 sm:px-5 text-center">Status</th>
                        <th class="py-3 px-4 sm:px-5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse($trays as $tray)
                    <tr class="hover:bg-slate-50/80 transition">
                        <td class="py-3.5 px-4 sm:px-5 font-bold text-slate-900">{{ $tray['name'] }}</td>
                        <td class="py-3.5 px-4 sm:px-5 text-right font-bold text-slate-700">
                            @if($tray['total_owned'] > 0)
                                {{ number_format($tray['total_owned']) }}
                            @else
                                <span class="text-xs font-semibold text-slate-400">Not Configured</span>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 sm:px-5 text-right font-extrabold {{ $tray['with_shops'] < 0 ? 'text-rose-600' : 'text-blue-600' }}"
                            x-text="formatNum(getTrayMaster({{ $tray['id'] }})?.with_shops ?? {{ $tray['with_shops'] }})">
                            {{ number_format($tray['with_shops']) }}
                        </td>
                        <td class="py-3.5 px-4 sm:px-5 text-right font-extrabold">
                            @if($tray['in_warehouse'] === null)
                                <span class="text-xs font-semibold text-amber-600 bg-amber-50 px-2 py-0.5 rounded-md">Not Configured</span>
                            @else
                                <span
                                    :class="(getTrayMaster({{ $tray['id'] }})?.in_warehouse ?? {{ $tray['in_warehouse'] }}) < 0 ? 'text-rose-600' : 'text-emerald-600'"
                                    x-text="formatNum(getTrayMaster({{ $tray['id'] }})?.in_warehouse ?? {{ $tray['in_warehouse'] }})"
                                >{{ number_format($tray['in_warehouse']) }}</span>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 sm:px-5 text-center">
                            @if($tray['is_active'])
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Active</span>
                            @else
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold bg-slate-100 text-slate-600">Disabled</span>
                            @endif
                        </td>
                        <td class="py-3.5 px-4 sm:px-5 text-right">
                            <div class="inline-flex items-center gap-1.5">
                                <a href="{{ route('admin.cashbook.assets.trays.show', $tray['id']) }}" class="px-2.5 py-1 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-lg transition">View</a>
                                @can('cashbook.inventory.manage')
                                <a href="{{ route('admin.cashbook.assets.trays.edit', $tray['id']) }}" class="px-2.5 py-1 bg-blue-50 hover:bg-blue-100 text-blue-700 text-xs font-bold rounded-lg transition">Edit</a>
                                @endcan
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="6" class="py-6 text-center text-slate-400 font-medium">No tray types configured yet.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Filters Bar -->
    <div class="bg-white p-3.5 sm:p-4 rounded-2xl border border-slate-200/80 shadow-sm space-y-3 min-w-0">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="relative min-w-0">
                <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    type="text"
                    x-model.debounce.150ms="search"
                    placeholder="Search shop name..."
                    class="w-full pl-9 pr-3 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-800 placeholder:text-slate-400 focus:ring-2 focus:ring-slate-900 focus:outline-none"
                >
            </div>

            <div class="min-w-0">
                <select
                    x-model="trayTypeFilter"
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-slate-900 focus:outline-none"
                >
                    <option value="">All Tray Types</option>
                    <template x-for="tt in trayTypes" :key="tt.id">
                        <option :value="String(tt.id)" x-text="tt.name + (tt.is_active ? '' : ' (Inactive)')"></option>
                    </template>
                </select>
            </div>

            <div class="flex rounded-xl bg-slate-100 p-1 min-w-0">
                <button
                    type="button"
                    @click="scope = 'holding'"
                    :class="scope === 'holding' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'"
                    class="flex-1 py-1.5 px-2.5 rounded-lg text-xs font-bold transition"
                >
                    With Holdings
                </button>
                <button
                    type="button"
                    @click="scope = 'all'"
                    :class="scope === 'all' ? 'bg-white text-slate-900 shadow-sm' : 'text-slate-600 hover:text-slate-900'"
                    class="flex-1 py-1.5 px-2.5 rounded-lg text-xs font-bold transition"
                >
                    All Shops
                </button>
            </div>

            <div class="min-w-0">
                <select
                    x-model="sortBy"
                    class="w-full px-3 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-800 focus:ring-2 focus:ring-slate-900 focus:outline-none"
                >
                    <option value="holding_desc">Sort: Highest Holding</option>
                    <option value="name_asc">Sort: Shop Name (A–Z)</option>
                    <option value="last_movement_desc">Sort: Last Movement</option>
                </select>
            </div>
        </div>

        <div class="flex items-center justify-between text-xs text-slate-500 font-semibold pt-0.5">
            <span>Showing <strong class="text-slate-800" x-text="filteredShops.length"></strong> of <span x-text="shops.length"></span> shops</span>
            <button
                type="button"
                x-show="search || trayTypeFilter || scope !== 'holding' || sortBy !== 'holding_desc'"
                @click="resetFilters()"
                class="text-blue-600 hover:text-blue-800 font-bold"
            >
                Reset Filters
            </button>
        </div>
    </div>

    <!-- Shop-Wise Cards Grid -->
    <div x-show="filteredShops.length > 0" class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
        <template x-for="shop in filteredShops" :key="shop.shop_id">
            <div class="bg-white rounded-2xl border shadow-sm p-4 sm:p-5 flex flex-col justify-between gap-3.5 transition min-w-0"
                 :class="shop.has_discrepancy ? 'border-rose-300 ring-1 ring-rose-100' : 'border-slate-200/80 hover:border-slate-300'">

                <!-- Top: Shop Name + Total Holding -->
                <div class="flex items-start justify-between gap-3 min-w-0">
                    <div class="min-w-0">
                        <div class="flex items-center gap-1.5 flex-wrap">
                            <h3 class="text-base font-black text-slate-900 truncate" x-text="shop.shop_name"></h3>
                            <span x-show="shop.shop_status !== 'active'"
                                  class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase bg-amber-50 text-amber-700 border border-amber-200"
                                  x-text="shop.shop_status"></span>
                            <span x-show="shop.is_verified"
                                  class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase bg-teal-50 text-teal-700 border border-teal-200">
                                Verified
                            </span>
                            <span x-show="shop.has_discrepancy"
                                  class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase bg-rose-50 text-rose-700 border border-rose-200">
                                Discrepancy
                            </span>
                        </div>
                        <p class="text-xs text-slate-500 font-medium mt-0.5">
                            Ret: <span class="font-bold text-emerald-700" x-text="shop.total_returned"></span>
                            <span class="mx-1 text-slate-300">•</span>
                            Sent: <span class="font-bold text-slate-700" x-text="shop.total_sent"></span>
                            <template x-if="shop.total_adjustments !== 0">
                                <span>
                                    <span class="mx-1 text-slate-300">•</span>
                                    Adj: <span class="font-bold text-indigo-600" x-text="formatSigned(shop.total_adjustments)"></span>
                                </span>
                            </template>
                        </p>
                    </div>

                    <div class="text-right shrink-0">
                        <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-400">Holding</span>
                        <span class="text-2xl font-black leading-none"
                              :class="shop.total_holding < 0 ? 'text-rose-600' : (shop.total_holding > 0 ? 'text-blue-600' : 'text-slate-400')"
                              x-text="shop.total_holding"></span>
                    </div>
                </div>

                <!-- Individual Tray-Type Holdings -->
                <div class="grid grid-cols-2 gap-2">
                    <template x-for="item in shop.breakdown" :key="item.tray_type_id">
                        <div class="px-2.5 py-2 rounded-xl border text-xs flex items-center justify-between gap-1.5 min-w-0"
                             :class="item.holding < 0 ? 'bg-rose-50/70 border-rose-200' : 'bg-slate-50/80 border-slate-200/70'">
                            <span class="font-bold text-slate-700 truncate">
                                <span x-text="item.name"></span>
                                <span x-show="!item.is_active" class="text-[10px] text-amber-600 font-semibold">(Inactive)</span>
                            </span>
                            <span class="font-black shrink-0"
                                  :class="item.holding < 0 ? 'text-rose-600' : (item.holding > 0 ? 'text-slate-900' : 'text-slate-400')"
                                  x-text="item.holding"></span>
                        </div>
                    </template>
                </div>

                <!-- Last Actual Movement -->
                <div class="px-3 py-2.5 rounded-xl bg-slate-50 border border-slate-100 text-xs">
                    <div class="flex items-center justify-between gap-2 mb-1">
                        <span class="font-bold uppercase tracking-wider text-[10px] text-slate-400">Last Movement</span>
                        <span class="font-bold text-slate-700" x-text="shop.last_movement_date ? shop.last_movement_date : 'No movements'"></span>
                    </div>

                    <template x-if="shop.last_movement_items.length > 0">
                        <div class="flex flex-wrap gap-1.5">
                            <template x-for="lm in shop.last_movement_items" :key="lm.tray_type_id">
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-white border border-slate-200 text-[11px] font-semibold text-slate-700">
                                    <span class="font-bold text-slate-900" x-text="lm.tray_name + ':'"></span>
                                    <span x-show="lm.sent_qty > 0" class="text-blue-600 font-bold" x-text="'+' + lm.sent_qty + ' OUT'"></span>
                                    <span x-show="lm.returned_qty > 0" class="text-emerald-600 font-bold" x-text="'-' + lm.returned_qty + ' RET'"></span>
                                    <span x-show="lm.returned_qty < 0" class="text-rose-600 font-bold" x-text="'+' + Math.abs(lm.returned_qty) + ' REV'"></span>
                                    <span x-show="lm.adjustment_qty !== 0" class="text-indigo-600 font-bold" x-text="formatSigned(lm.adjustment_qty) + ' ADJ'"></span>
                                </span>
                            </template>
                        </div>
                    </template>
                    <template x-if="shop.last_movement_items.length === 0">
                        <p class="text-[11px] text-slate-400 font-medium">No non-zero tray movements recorded.</p>
                    </template>
                </div>

                <!-- Card Actions -->
                <div class="flex flex-wrap items-center gap-1.5 pt-2 border-t border-slate-100">
                    <button
                        type="button"
                        @click="openHistory(shop)"
                        class="px-2.5 py-2 bg-slate-900 hover:bg-slate-800 text-white text-xs font-bold rounded-xl transition"
                    >
                        History
                    </button>

                    <a
                        :href="shop.pdf_url"
                        class="px-2.5 py-2 bg-teal-50 hover:bg-teal-100 text-teal-700 border border-teal-200/80 text-xs font-bold rounded-xl transition"
                    >
                        PDF
                    </a>

                    <template x-if="canManage">
                        <div class="flex flex-wrap items-center gap-1.5 ml-auto">
                            <button
                                type="button"
                                @click="openReceiveModal(shop)"
                                :disabled="shop.total_holding <= 0"
                                :class="shop.total_holding <= 0 ? 'bg-slate-100 text-slate-400 cursor-not-allowed' : 'bg-emerald-600 hover:bg-emerald-700 text-white'"
                                class="px-2.5 py-2 text-xs font-bold rounded-xl transition"
                            >
                                Receive Trays
                            </button>

                            <button
                                type="button"
                                @click="openAdjustModal(shop)"
                                class="px-2.5 py-2 bg-blue-50 hover:bg-blue-100 text-blue-700 border border-blue-200/80 text-xs font-bold rounded-xl transition"
                            >
                                Edit Balance
                            </button>
                        </div>
                    </template>
                </div>
            </div>
        </template>
    </div>

    <!-- Empty State -->
    <div x-show="filteredShops.length === 0" x-cloak class="bg-white rounded-2xl border border-slate-200/80 p-10 text-center space-y-2">
        <p class="text-base font-extrabold text-slate-800">No shops match the selected filters</p>
        <p class="text-sm text-slate-500">Try clearing your search or switching to "All Shops".</p>
        <div class="pt-2">
            <button type="button" @click="resetFilters()" class="px-4 py-2 bg-slate-900 text-white text-xs font-bold rounded-xl">
                Reset Filters
            </button>
        </div>
    </div>

    <!-- Receive Trays Modal -->
    <div
        x-show="receiveModal.open"
        x-cloak
        @keydown.escape.window="receiveModal.open = false"
        class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-end sm:items-center justify-center p-0 sm:p-4"
    >
        <div @click.outside="receiveModal.open = false" class="bg-white w-full sm:max-w-lg rounded-t-2xl sm:rounded-2xl shadow-2xl max-h-[90vh] flex flex-col overflow-hidden">
            <div class="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-lg font-black text-slate-900">Receive Trays</h3>
                    <p class="text-xs text-slate-500 font-semibold" x-text="receiveModal.shopName"></p>
                </div>
                <button type="button" @click="receiveModal.open = false" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <form @submit.prevent="submitReceive()" class="p-4 sm:p-5 space-y-4 overflow-y-auto custom-scrollbar">
                <div x-show="receiveModal.error" x-cloak class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-bold text-rose-700" x-text="receiveModal.error"></div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Return Date</label>
                    <input type="date" x-model="receiveModal.returnDate" required class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
                </div>

                <div class="space-y-2.5">
                    <div class="grid grid-cols-12 text-[10px] font-black uppercase tracking-wider text-slate-400 px-2">
                        <div class="col-span-5">Tray Type</div>
                        <div class="col-span-2 text-right">Held</div>
                        <div class="col-span-3 text-center">Receive</div>
                        <div class="col-span-2 text-right">Rem.</div>
                    </div>

                    <template x-for="row in receiveModal.rows" :key="row.tray_type_id">
                        <div class="grid grid-cols-12 items-center gap-2 p-2.5 rounded-xl bg-slate-50 border border-slate-200/70">
                            <div class="col-span-5 min-w-0">
                                <p class="text-xs font-bold text-slate-900 truncate" x-text="row.name"></p>
                                <span x-show="!row.is_active" class="text-[10px] text-amber-600 font-semibold">(Inactive)</span>
                            </div>
                            <div class="col-span-2 text-right text-xs font-extrabold text-blue-600" x-text="row.holding"></div>
                            <div class="col-span-3">
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    :max="Math.max(0, row.holding)"
                                    x-model.number="row.quantity"
                                    class="w-full px-2 py-1.5 rounded-lg border border-slate-200 text-xs font-bold text-center bg-white focus:ring-2 focus:ring-emerald-600 focus:outline-none"
                                >
                            </div>
                            <div class="col-span-2 text-right text-xs font-black"
                                 :class="(row.holding - (Number(row.quantity) || 0)) < 0 ? 'text-rose-600' : 'text-slate-700'"
                                 x-text="row.holding - (Number(row.quantity) || 0)"></div>
                        </div>
                    </template>
                </div>

                <div class="flex items-center justify-between px-3 py-2.5 rounded-xl bg-emerald-50 border border-emerald-200/80 text-xs font-bold text-emerald-900">
                    <span>Total Received Quantity</span>
                    <span class="text-base font-black text-emerald-700" x-text="receiveTotalQty"></span>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Remarks (Optional)</label>
                    <input type="text" x-model="receiveModal.remarks" maxlength="500" placeholder="e.g. Returned via afternoon van" class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                    <button type="button" @click="receiveModal.open = false" class="px-4 py-2 text-xs sm:text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-xl transition">Cancel</button>
                    <button
                        type="submit"
                        :disabled="receiveModal.submitting || receiveTotalQty <= 0"
                        class="px-5 py-2 bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-xs sm:text-sm font-bold rounded-xl shadow-sm transition"
                    >
                        <span x-text="receiveModal.submitting ? 'Saving...' : 'Confirm Return'"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Edit Balance Modal -->
    <div
        x-show="adjustModal.open"
        x-cloak
        @keydown.escape.window="adjustModal.open = false"
        class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-end sm:items-center justify-center p-0 sm:p-4"
    >
        <div @click.outside="adjustModal.open = false" class="bg-white w-full sm:max-w-xl rounded-t-2xl sm:rounded-2xl shadow-2xl max-h-[90vh] flex flex-col overflow-hidden">
            <div class="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-lg font-black text-slate-900">Edit Physical Balance</h3>
                    <p class="text-xs text-slate-500 font-semibold" x-text="adjustModal.shopName + ' · Audited Correction'"></p>
                </div>
                <button type="button" @click="adjustModal.open = false" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <form @submit.prevent="submitAdjust()" class="p-4 sm:p-5 space-y-4 overflow-y-auto custom-scrollbar">
                <div x-show="adjustModal.error" x-cloak class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-bold text-rose-700" x-text="adjustModal.error"></div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Adjustment Date</label>
                    <input type="date" x-model="adjustModal.effectiveDate" required class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
                </div>

                <div class="space-y-2.5">
                    <div class="grid grid-cols-12 text-[10px] font-black uppercase tracking-wider text-slate-400 px-2">
                        <div class="col-span-5">Tray Type</div>
                        <div class="col-span-2 text-right">Recorded</div>
                        <div class="col-span-3 text-center">Actual</div>
                        <div class="col-span-2 text-right">Adj.</div>
                    </div>

                    <template x-for="row in adjustModal.rows" :key="row.tray_type_id">
                        <div class="grid grid-cols-12 items-center gap-2 p-2.5 rounded-xl bg-slate-50 border border-slate-200/70">
                            <div class="col-span-5 min-w-0">
                                <p class="text-xs font-bold text-slate-900 truncate" x-text="row.name"></p>
                                <span x-show="!row.is_active" class="text-[10px] text-amber-600 font-semibold">(Inactive)</span>
                            </div>
                            <div class="col-span-2 text-right text-xs font-extrabold text-slate-700" x-text="row.recorded"></div>
                            <div class="col-span-3">
                                <input
                                    type="number"
                                    step="1"
                                    x-model.number="row.actual_holding"
                                    class="w-full px-2 py-1.5 rounded-lg border border-slate-200 text-xs font-bold text-center bg-white focus:ring-2 focus:ring-blue-600 focus:outline-none"
                                >
                            </div>
                            <div class="col-span-2 text-right text-xs font-black"
                                 :class="(Number(row.actual_holding) - row.recorded) === 0 ? 'text-slate-400' : ((Number(row.actual_holding) - row.recorded) > 0 ? 'text-blue-600' : 'text-rose-600')"
                                 x-text="formatSigned((Number(row.actual_holding) || 0) - row.recorded)"></div>
                        </div>
                    </template>
                </div>

                <div>
                    <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Reason for Correction <span class="text-rose-500">*</span></label>
                    <input type="text" x-model="adjustModal.reason" required minlength="3" maxlength="500" placeholder="e.g. Physical count verified / historical missing return" class="w-full px-3.5 py-2 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
                </div>

                <label class="flex items-start gap-2.5 p-3 rounded-xl bg-amber-50 border border-amber-200/70 cursor-pointer">
                    <input type="checkbox" x-model="adjustModal.confirm" class="mt-0.5 rounded text-slate-900 focus:ring-slate-900">
                    <span class="text-xs font-bold text-amber-900">I confirm these physical tray counts and understand this correction will be logged in the permanent audit trail.</span>
                </label>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                    <button type="button" @click="adjustModal.open = false" class="px-4 py-2 text-xs sm:text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-xl transition">Cancel</button>
                    <button
                        type="submit"
                        :disabled="adjustModal.submitting || !adjustModal.confirm"
                        class="px-5 py-2 bg-slate-900 hover:bg-slate-800 disabled:opacity-50 text-white text-xs sm:text-sm font-bold rounded-xl shadow-sm transition"
                    >
                        <span x-text="adjustModal.submitting ? 'Saving...' : 'Save Adjustment'"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Shop History Modal (Progressive Loading) -->
    <div
        x-show="historyModal.open"
        x-cloak
        @keydown.escape.window="closeHistory()"
        class="fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-end sm:items-center justify-center p-0 sm:p-4"
    >
        <div @click.outside="closeHistory()" class="bg-white w-full sm:max-w-4xl rounded-t-2xl sm:rounded-2xl shadow-2xl max-h-[88vh] flex flex-col overflow-hidden">
            <div class="p-4 sm:p-5 border-b border-slate-100 flex items-center justify-between gap-3">
                <div>
                    <h3 class="text-lg font-black text-slate-900" x-text="historyModal.shopName + ' — Tray History'"></h3>
                    <p class="text-xs text-slate-500 font-medium">
                        Chronological ledger · Current Holding:
                        <strong class="text-blue-600" x-text="historyModal.currentHolding"></strong>
                    </p>
                </div>
                <button type="button" @click="closeHistory()" class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100">
                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto overflow-x-auto custom-scrollbar">
                <table class="w-full text-left text-xs">
                    <thead class="bg-slate-50 text-slate-600 uppercase font-black text-[10px] tracking-wider border-b border-slate-100 sticky top-0">
                        <tr>
                            <th class="py-3 px-3">Date</th>
                            <th class="py-3 px-3">Tray Type</th>
                            <th class="py-3 px-3">Type</th>
                            <th class="py-3 px-3 text-right">OUT</th>
                            <th class="py-3 px-3 text-right">Ret.</th>
                            <th class="py-3 px-3 text-right">Adj.</th>
                            <th class="py-3 px-3 text-right">Running</th>
                            <th class="py-3 px-3">Admin / Remarks</th>
                            <th class="py-3 px-3 text-right">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="row in historyModal.items" :key="row.uid">
                            <tr class="hover:bg-slate-50/70">
                                <td class="py-2.5 px-3 font-mono font-semibold text-slate-700 whitespace-nowrap" x-text="row.date"></td>
                                <td class="py-2.5 px-3 font-bold text-slate-900 whitespace-nowrap">
                                    <span x-text="row.tray_name"></span>
                                    <span x-show="!row.is_active" class="text-[10px] text-amber-600">(Inactive)</span>
                                </td>
                                <td class="py-2.5 px-3 whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-slate-100 text-slate-700" x-text="row.source_label"></span>
                                </td>
                                <td class="py-2.5 px-3 text-right font-bold" :class="row.out > 0 ? 'text-blue-600' : 'text-slate-300'" x-text="row.out"></td>
                                <td class="py-2.5 px-3 text-right font-bold" :class="row.returned !== 0 ? 'text-emerald-600' : 'text-slate-300'" x-text="row.returned"></td>
                                <td class="py-2.5 px-3 text-right font-bold" :class="row.adjustment !== 0 ? 'text-indigo-600' : 'text-slate-300'" x-text="row.adjustment !== 0 ? formatSigned(row.adjustment) : 0"></td>
                                <td class="py-2.5 px-3 text-right font-black" :class="row.running_holding < 0 ? 'text-rose-600' : 'text-slate-900'" x-text="row.running_holding"></td>
                                <td class="py-2.5 px-3 text-[11px] text-slate-500 max-w-[180px] truncate" :title="row.remarks || ''">
                                    <span x-show="row.responsible_user" class="font-bold text-slate-700" x-text="row.responsible_user + ': '"></span>
                                    <span x-text="row.remarks || '—'"></span>
                                </td>
                                <td class="py-2.5 px-3 text-right whitespace-nowrap">
                                    <template x-if="canManage && row.can_reverse">
                                        <button type="button" @click="reverseEntry(row)" class="px-2 py-1 bg-rose-50 hover:bg-rose-100 text-rose-700 text-[10px] font-bold rounded-lg">
                                            Reverse
                                        </button>
                                    </template>
                                    <template x-if="row.is_reversed">
                                        <span class="text-[10px] font-semibold text-slate-400">Reversed</span>
                                    </template>
                                </td>
                            </tr>
                        </template>

                        <tr x-show="!historyModal.loading && historyModal.items.length === 0">
                            <td colspan="9" class="py-8 text-center text-slate-400 font-medium">No non-zero movements recorded for this shop.</td>
                        </tr>
                    </tbody>
                </table>

                <div x-show="historyModal.loading" class="py-5 text-center text-xs font-bold text-slate-500">
                    Loading movements...
                </div>

                <div x-show="!historyModal.loading && historyModal.hasMore" class="p-4 text-center border-t border-slate-100">
                    <button
                        type="button"
                        @click="loadMoreHistory()"
                        class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-xl transition"
                    >
                        Load More (<span x-text="historyModal.items.length"></span> of <span x-text="historyModal.total"></span>)
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

@can('cashbook.inventory.manage')
<!-- Add Tray Modal -->
<div id="add-tray-modal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-sm z-50 flex items-center justify-center hidden p-4">
    <div class="bg-white rounded-2xl max-w-md w-full p-6 shadow-2xl space-y-4">
        <div class="flex items-center justify-between pb-3 border-b border-slate-100">
            <h3 class="text-lg font-black text-slate-900">Add New Tray Type</h3>
            <button type="button" onclick="document.getElementById('add-tray-modal').classList.add('hidden')" class="text-slate-400 hover:text-slate-600">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
        </div>

        <form action="{{ route('admin.cashbook.assets.trays.store') }}" method="POST" class="space-y-4">
            @csrf
            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Tray Name</label>
                <input type="text" name="name" required placeholder="e.g. Small Tray" class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
            </div>

            <div>
                <label class="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1">Total Owned (Company Asset)</label>
                <input type="number" name="total_owned" required min="0" value="0" class="w-full px-3.5 py-2.5 rounded-xl border border-slate-200 text-sm font-semibold focus:ring-2 focus:ring-slate-900 focus:outline-none">
            </div>

            <div class="flex items-center gap-2">
                <input type="checkbox" name="is_active" id="add_is_active" value="1" checked class="rounded text-slate-900 focus:ring-slate-900">
                <label for="add_is_active" class="text-sm font-bold text-slate-700">Active (Visible in Daily Loadout)</label>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100">
                <button type="button" onclick="document.getElementById('add-tray-modal').classList.add('hidden')" class="px-4 py-2 text-sm font-bold text-slate-600 hover:bg-slate-100 rounded-xl transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-slate-900 hover:bg-slate-800 text-white text-sm font-bold rounded-xl shadow-sm transition">
                    Save Tray Type
                </button>
            </div>
        </form>
    </div>
</div>
@endcan

<script>
function trayDashboard({ shops, trayTypes, traysMaster, summary, completePdfBaseUrl, csrfToken, todayDate, canManage }) {
    return {
        shops,
        trayTypes,
        traysMaster,
        summary,
        completePdfBaseUrl,
        csrfToken,
        todayDate,
        canManage,
        search: '',
        trayTypeFilter: '',
        scope: 'holding',
        sortBy: 'holding_desc',
        showTrayMaster: false,
        toast: { show: false, type: 'success', message: '' },

        receiveModal: {
            open: false,
            shopId: null,
            shopName: '',
            receiveUrl: '',
            returnDate: todayDate,
            remarks: '',
            idempotencyKey: '',
            submitting: false,
            error: '',
            rows: [],
        },

        adjustModal: {
            open: false,
            shopId: null,
            shopName: '',
            adjustUrl: '',
            effectiveDate: todayDate,
            reason: '',
            confirm: false,
            idempotencyKey: '',
            submitting: false,
            error: '',
            rows: [],
        },

        historyModal: {
            open: false,
            shopId: null,
            shopName: '',
            currentHolding: 0,
            historyUrl: '',
            page: 1,
            total: 0,
            hasMore: false,
            loading: false,
            items: [],
        },

        get completePdfUrl() {
            const params = new URLSearchParams();
            if (this.search.trim()) params.set('search', this.search.trim());
            if (this.trayTypeFilter) params.set('tray_type_id', this.trayTypeFilter);
            params.set('scope', this.scope);
            params.set('sort', this.sortBy);
            return `${this.completePdfBaseUrl}?${params.toString()}`;
        },

        get receiveTotalQty() {
            return this.receiveModal.rows.reduce((sum, r) => sum + (Number(r.quantity) || 0), 0);
        },

        get filteredShops() {
            const q = this.search.trim().toLowerCase();
            const ttId = this.trayTypeFilter ? parseInt(this.trayTypeFilter, 10) : null;

            let list = this.shops.filter((s) => {
                if (q && !s.shop_name.toLowerCase().includes(q)) return false;
                if (this.scope === 'holding' && s.total_holding === 0 && !s.has_discrepancy) return false;
                if (ttId !== null) {
                    const match = s.breakdown.find((b) => b.tray_type_id === ttId);
                    if (!match || match.holding === 0) return false;
                }
                return true;
            });

            if (this.sortBy === 'name_asc') {
                list.sort((a, b) => a.shop_name.localeCompare(b.shop_name));
            } else if (this.sortBy === 'last_movement_desc') {
                list.sort((a, b) => (b.last_movement_date || '').localeCompare(a.last_movement_date || ''));
            } else {
                list.sort((a, b) => b.total_holding - a.total_holding || a.shop_name.localeCompare(b.shop_name));
            }

            return list;
        },

        getTrayMaster(id) {
            return this.traysMaster.find((t) => t.id === id);
        },

        formatNum(n) {
            return new Intl.NumberFormat('en-IN').format(Number(n) || 0);
        },

        formatSigned(n) {
            const val = Number(n) || 0;
            return val > 0 ? `+${val}` : String(val);
        },

        showToast(message, type = 'success') {
            this.toast = { show: true, type, message };
            setTimeout(() => { this.toast.show = false; }, 5000);
        },

        applyServerUpdate(data) {
            if (data.shop_card) {
                const idx = this.shops.findIndex((s) => s.shop_id === data.shop_card.shop_id);
                if (idx >= 0) {
                    this.shops.splice(idx, 1, data.shop_card);
                } else {
                    this.shops.push(data.shop_card);
                }
            }
            if (data.summary) {
                this.summary.totalOwned = data.summary.totalOwned;
                this.summary.totalWithShops = data.summary.totalWithShops;
                this.summary.totalSent = data.summary.totalSent;
                this.summary.totalReturned = data.summary.totalReturned;
                this.summary.totalAdjustments = data.summary.totalAdjustments;
                this.summary.shopsHoldingCount = data.summary.shopsHoldingCount;
                if (data.summary.trays) {
                    this.traysMaster = data.summary.trays;
                }
            }
        },

        newIdempotencyKey() {
            return (window.crypto && crypto.randomUUID)
                ? crypto.randomUUID()
                : `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        },

        resetFilters() {
            this.search = '';
            this.trayTypeFilter = '';
            this.scope = 'holding';
            this.sortBy = 'holding_desc';
        },

        openReceiveModal(shop) {
            this.receiveModal = {
                open: true,
                shopId: shop.shop_id,
                shopName: shop.shop_name,
                receiveUrl: shop.receive_url,
                returnDate: this.todayDate,
                remarks: '',
                idempotencyKey: this.newIdempotencyKey(),
                submitting: false,
                error: '',
                rows: shop.breakdown.map((b) => ({
                    tray_type_id: b.tray_type_id,
                    name: b.name,
                    is_active: b.is_active,
                    holding: b.holding,
                    quantity: 0,
                })),
            };
        },

        async submitReceive() {
            if (this.receiveModal.submitting) return;
            this.receiveModal.submitting = true;
            this.receiveModal.error = '';

            try {
                const res = await fetch(this.receiveModal.receiveUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify({
                        return_date: this.receiveModal.returnDate,
                        remarks: this.receiveModal.remarks,
                        idempotency_key: this.receiveModal.idempotencyKey,
                        trays: this.receiveModal.rows.map((r) => ({
                            tray_type_id: r.tray_type_id,
                            quantity: Number(r.quantity) || 0,
                        })),
                    }),
                });
                const data = await res.json();
                if (!res.ok) {
                    const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                    this.receiveModal.error = firstErr || data.message || 'Failed to record return.';
                    return;
                }
                this.applyServerUpdate(data);
                this.receiveModal.open = false;
                this.showToast(data.message);
            } catch (e) {
                this.receiveModal.error = 'Network error while saving return.';
            } finally {
                this.receiveModal.submitting = false;
            }
        },

        openAdjustModal(shop) {
            this.adjustModal = {
                open: true,
                shopId: shop.shop_id,
                shopName: shop.shop_name,
                adjustUrl: shop.adjust_url,
                effectiveDate: this.todayDate,
                reason: '',
                confirm: false,
                idempotencyKey: this.newIdempotencyKey(),
                submitting: false,
                error: '',
                rows: shop.breakdown.map((b) => ({
                    tray_type_id: b.tray_type_id,
                    name: b.name,
                    is_active: b.is_active,
                    recorded: b.holding,
                    actual_holding: b.holding,
                })),
            };
        },

        async submitAdjust() {
            if (this.adjustModal.submitting) return;
            this.adjustModal.submitting = true;
            this.adjustModal.error = '';

            try {
                const res = await fetch(this.adjustModal.adjustUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify({
                        effective_date: this.adjustModal.effectiveDate,
                        reason: this.adjustModal.reason,
                        confirm: this.adjustModal.confirm ? 1 : 0,
                        idempotency_key: this.adjustModal.idempotencyKey,
                        trays: this.adjustModal.rows.map((r) => ({
                            tray_type_id: r.tray_type_id,
                            actual_holding: Number(r.actual_holding) || 0,
                        })),
                    }),
                });
                const data = await res.json();
                if (!res.ok) {
                    const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                    this.adjustModal.error = firstErr || data.message || 'Failed to save adjustment.';
                    return;
                }
                this.applyServerUpdate(data);
                this.adjustModal.open = false;
                this.showToast(data.message);
            } catch (e) {
                this.adjustModal.error = 'Network error while saving adjustment.';
            } finally {
                this.adjustModal.submitting = false;
            }
        },

        openHistory(shop) {
            this.historyModal = {
                open: true,
                shopId: shop.shop_id,
                shopName: shop.shop_name,
                currentHolding: shop.total_holding,
                historyUrl: shop.history_url,
                page: 1,
                total: 0,
                hasMore: false,
                loading: true,
                items: [],
            };
            this.fetchHistoryPage(1, false);
        },

        loadMoreHistory() {
            if (this.historyModal.loading || !this.historyModal.hasMore) return;
            this.fetchHistoryPage(this.historyModal.page + 1, true);
        },

        async fetchHistoryPage(page, append) {
            this.historyModal.loading = true;
            try {
                const res = await fetch(`${this.historyModal.historyUrl}?page=${page}&per_page=30`, {
                    headers: { 'Accept': 'application/json' },
                });
                const data = await res.json();
                this.historyModal.items = append ? [...this.historyModal.items, ...data.items] : data.items;
                this.historyModal.page = data.pagination.page;
                this.historyModal.total = data.pagination.total;
                this.historyModal.hasMore = data.pagination.has_more;
            } finally {
                this.historyModal.loading = false;
            }
        },

        async reverseEntry(row) {
            const reason = window.prompt(`Reason for reversing ${row.source_label} (${row.tray_name}):`);
            if (!reason || reason.trim().length < 3) return;

            try {
                const res = await fetch(row.reverse_url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrfToken,
                    },
                    body: JSON.stringify({ reason: reason.trim() }),
                });
                const data = await res.json();
                if (!res.ok) {
                    const firstErr = data.errors ? Object.values(data.errors).flat()[0] : null;
                    this.showToast(firstErr || data.message || 'Reversal failed.', 'error');
                    return;
                }
                this.applyServerUpdate(data);
                if (data.shop_card) {
                    this.historyModal.currentHolding = data.shop_card.total_holding;
                }
                this.fetchHistoryPage(1, false);
                this.showToast(data.message);
            } catch (e) {
                this.showToast('Network error while reversing entry.', 'error');
            }
        },

        closeHistory() {
            this.historyModal.open = false;
        },
    };
}
</script>
@endsection
