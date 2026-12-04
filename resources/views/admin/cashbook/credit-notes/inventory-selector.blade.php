@extends('admin.cashbook.layouts.app')

@section('title', 'Add from Inventory — ' . ($context['module_label'] ?? 'Credit Note'))

@section('header_title')
    <i data-lucide="boxes" class="h-5 w-5 text-emerald-600"></i>
    <span>Add from Inventory</span>
@endsection

@section('header_subtitle')
    Browse eligible products, sort by product code, and select multiple items to add to your {{ $context['module_label'] ?? 'Credit Note' }}.
@endsection

@section('content')
<div class="mx-auto max-w-[96rem] space-y-4 pb-24"
     x-data="creditNoteInventorySelector({
         token: @js($token),
         module: @js($module),
         showStock: {{ !empty($context['show_stock']) ? 'true' : 'false' }},
         existingProductIds: @js($existingProductIds),
         productsUrl: @js($productsUrl),
         commitUrl: @js($commitUrl),
         cancelUrl: @js($cancelUrl),
     })"
     @pageshow.window="onPageShow($event)">

    {{-- Top Context & Navigation Header --}}
    <div class="flex flex-col gap-3 rounded-2xl border border-slate-200/80 bg-white p-4 shadow-2xs sm:flex-row sm:items-center sm:justify-between">
        <div class="flex flex-wrap items-center gap-2.5">
            <form method="POST" action="{{ $cancelUrl }}" class="inline">
                @csrf
                <button type="submit"
                        class="inline-flex h-9 items-center gap-1.5 rounded-xl border border-slate-200 bg-white px-3 text-xs font-bold text-slate-700 shadow-2xs hover:bg-slate-50">
                    <i data-lucide="arrow-left" class="h-3.5 w-3.5 text-slate-400"></i>
                    <span>Back to Credit Note</span>
                </button>
            </form>

            <span class="inline-flex items-center rounded-lg bg-slate-900 px-2.5 py-1 text-[11px] font-black uppercase tracking-wider text-white">
                {{ $context['module_label'] ?? 'Credit Note' }}
            </span>

            <span class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800">
                <i data-lucide="building-2" class="h-3.5 w-3.5 text-emerald-600"></i>
                <span>{{ $context['context_label'] ?? '' }}</span>
            </span>

            @if (! empty($context['direction_label']))
                <span class="inline-flex items-center rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-bold text-amber-900">
                    {{ $context['direction_label'] }}
                </span>
            @endif
        </div>

        <div class="flex items-center gap-2 text-xs text-slate-500">
            <span class="font-semibold" x-text="totalLabel()"></span>
        </div>
    </div>

    {{-- Toolbar --}}
    <div class="rounded-2xl border border-slate-200/80 bg-white p-4 shadow-2xs space-y-3">
        <div class="grid grid-cols-1 gap-3 md:grid-cols-12 md:items-center">
            {{-- Search --}}
            <div class="relative md:col-span-5">
                <i data-lucide="search" class="pointer-events-none absolute left-3 top-2.5 h-4 w-4 text-slate-400"></i>
                <input type="text"
                       x-model="search"
                       @input.debounce.250ms="onFilterChange()"
                       placeholder="Search by product code (SKU) or product name..."
                       aria-label="Search by product code or name"
                       class="h-9 w-full rounded-xl border border-slate-200 bg-white pl-9 pr-8 text-xs font-semibold text-slate-900 focus:border-emerald-500 focus:outline-none">
                <button type="button"
                        x-show="search.length > 0"
                        @click="search = ''; onFilterChange()"
                        class="absolute right-2.5 top-2 text-slate-400 hover:text-slate-600"
                        aria-label="Clear search">
                    <i data-lucide="x" class="h-4 w-4"></i>
                </button>
            </div>

            {{-- Category Filter --}}
            <div class="md:col-span-3">
                <select x-model="categoryId"
                        @change="onFilterChange()"
                        aria-label="Filter by category"
                        class="h-9 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-800 focus:border-emerald-500 focus:outline-none">
                    <option value="">All Categories</option>
                    @foreach ($categories as $cat)
                        <option value="{{ $cat['id'] }}">{{ $cat['name'] }}</option>
                    @endforeach
                </select>
            </div>

            {{-- Stock Filter (when applicable) --}}
            <div class="md:col-span-2" x-show="showStock" x-cloak>
                <select x-model="stockFilter"
                        @change="onFilterChange()"
                        aria-label="Stock availability filter"
                        class="h-9 w-full rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-800 focus:border-emerald-500 focus:outline-none">
                    <option value="all">All Eligible</option>
                    <option value="in_stock">In-Stock Only</option>
                </select>
            </div>

            {{-- Per Page --}}
            <div :class="showStock ? 'md:col-span-2' : 'md:col-span-4 flex justify-end'">
                <select x-model.number="perPage"
                        @change="onFilterChange()"
                        aria-label="Rows per page"
                        class="h-9 w-full md:w-auto rounded-xl border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-800 focus:border-emerald-500 focus:outline-none">
                    <option value="25">25 / page</option>
                    <option value="50">50 / page</option>
                    <option value="100">100 / page</option>
                </select>
            </div>
        </div>

        {{-- Quick Selection Filter Chips --}}
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 pt-2.5 text-xs">
            <div class="flex flex-wrap items-center gap-2">
                <button type="button"
                        @click="selectedOnly = false; onFilterChange()"
                        :class="!selectedOnly ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                        class="inline-flex h-8 items-center rounded-lg border px-3 font-bold transition">
                    All Eligible Products
                </button>

                <button type="button"
                        @click="selectedOnly = true; onFilterChange()"
                        :class="selectedOnly ? 'bg-emerald-700 text-white border-emerald-700' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'"
                        class="inline-flex h-8 items-center gap-1.5 rounded-lg border px-3 font-bold transition">
                    <span>Selected Only</span>
                    <span class="rounded-full bg-emerald-100 px-1.5 py-0.2 text-[10px] font-black text-emerald-900"
                          x-text="selectedIds.length"></span>
                </button>

                <button type="button"
                        x-show="selectedIds.length > 0"
                        @click="clearSelection()"
                        class="inline-flex h-8 items-center gap-1 rounded-lg border border-rose-200 bg-rose-50 px-3 font-bold text-rose-700 hover:bg-rose-100 transition">
                    <i data-lucide="trash-2" class="h-3.5 w-3.5"></i>
                    <span>Clear Selection</span>
                </button>
            </div>

            <div class="text-[11px] font-semibold text-slate-500">
                Sorted by:
                <span class="font-bold text-slate-800" x-text="sortLabel()"></span>
            </div>
        </div>
    </div>

    {{-- Error State --}}
    <div x-show="errorMessage !== ''" x-cloak
         class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-rose-200 bg-rose-50 p-4 text-xs text-rose-800">
        <div class="flex items-center gap-2 font-bold">
            <i data-lucide="alert-circle" class="h-4 w-4 text-rose-600"></i>
            <span x-text="errorMessage"></span>
        </div>
        <div class="flex items-center gap-2">
            <template x-if="returnUrl !== ''">
                <a :href="returnUrl"
                   class="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-bold text-white hover:bg-slate-800">
                    Return to Credit Note
                </a>
            </template>
            <template x-if="!sessionExpired">
                <button type="button" @click="fetchProducts()"
                        class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-700">
                    Retry
                </button>
            </template>
            <template x-if="sessionExpired && returnUrl === ''">
                <button type="button" @click="window.location.reload()"
                        class="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-rose-700">
                    Refresh Page
                </button>
            </template>
        </div>
    </div>

    {{-- Compact Product Table --}}
    <div class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-2xs">
        <div class="max-h-[65vh] overflow-auto">
            <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                <thead class="sticky top-0 z-10 bg-slate-50 text-[11px] font-black uppercase tracking-wider text-slate-600 shadow-2xs">
                    <tr>
                        <th class="w-10 px-3 py-2.5 text-center">
                            <input type="checkbox"
                                   :checked="allPageSelected()"
                                   :indeterminate.prop="somePageSelected()"
                                   @change="toggleSelectPage($event.target.checked)"
                                   aria-label="Select all products on this page"
                                   class="h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500">
                        </th>
                        <th class="w-32 px-3 py-2.5">
                            <button type="button" @click="toggleSort('sku')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>Code</span>
                                <span class="text-[10px]" x-text="sortIndicator('sku')"></span>
                            </button>
                        </th>
                        <th class="px-3 py-2.5">
                            <button type="button" @click="toggleSort('name')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>Product Name</span>
                                <span class="text-[10px]" x-text="sortIndicator('name')"></span>
                            </button>
                        </th>
                        <th class="w-24 px-3 py-2.5">
                            <button type="button" @click="toggleSort('unit')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>Unit</span>
                                <span class="text-[10px]" x-text="sortIndicator('unit')"></span>
                            </button>
                        </th>
                        <th class="w-40 px-3 py-2.5">
                            <button type="button" @click="toggleSort('category')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>Category</span>
                                <span class="text-[10px]" x-text="sortIndicator('category')"></span>
                            </button>
                        </th>
                        <th class="w-44 px-3 py-2.5">
                            <button type="button" @click="toggleSort('warehouse')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>Default Warehouse</span>
                                <span class="text-[10px]" x-text="sortIndicator('warehouse')"></span>
                            </button>
                        </th>
                        <th class="w-44 px-3 py-2.5 text-right" x-show="showStock" x-cloak>
                            <button type="button" @click="toggleSort('stock')" class="inline-flex items-center gap-1 hover:text-slate-900">
                                <span>
                                    Available now
                                    @if (! empty($context['warehouse_name']) && ($context['movement_direction'] ?? null) !== 'in')
                                        in {{ $context['warehouse_name'] }}
                                    @endif
                                </span>
                                <span class="text-[10px]" x-text="sortIndicator('stock')"></span>
                            </button>
                        </th>
                        <th class="w-36 px-3 py-2.5 text-right">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 bg-white">
                    {{-- Loading State --}}
                    <template x-if="isLoading">
                        <tr>
                            <td :colspan="showStock ? 8 : 7" class="px-4 py-10 text-center text-xs font-semibold text-slate-500">
                                <i data-lucide="loader-2" class="mr-1.5 inline h-4 w-4 animate-spin text-emerald-600"></i>
                                Loading inventory products...
                            </td>
                        </tr>
                    </template>

                    {{-- Empty State --}}
                    <template x-if="!isLoading && items.length === 0">
                        <tr>
                            <td :colspan="showStock ? 8 : 7" class="px-4 py-10 text-center text-xs text-slate-500">
                                <p class="font-bold text-slate-700">No matching products found.</p>
                                <p class="mt-1 text-[11px] text-slate-400">Try clearing your search or category filter.</p>
                            </td>
                        </tr>
                    </template>

                    {{-- Rows --}}
                    <template x-for="item in items" :key="item.id">
                        <tr @click="!isAlreadyAdded(item.id) && toggleRow(item.id)"
                            @keydown.space.prevent="!isAlreadyAdded(item.id) && toggleRow(item.id)"
                            tabindex="0"
                            :class="isAlreadyAdded(item.id)
                                ? 'bg-slate-50/70 opacity-75 cursor-not-allowed'
                                : (isSelected(item.id)
                                    ? 'bg-emerald-50/80 hover:bg-emerald-50 cursor-pointer'
                                    : 'hover:bg-slate-50/80 cursor-pointer')"
                            class="transition-colors focus:outline-none focus:ring-2 focus:ring-inset focus:ring-emerald-500">
                            <td class="px-3 py-2 text-center" @click.stop>
                                <input type="checkbox"
                                       :checked="isSelected(item.id)"
                                       :disabled="isAlreadyAdded(item.id)"
                                       @change="setRowSelected(item.id, $event.target.checked)"
                                       :aria-label="'Select ' + item.name"
                                       class="h-4 w-4 rounded border-slate-300 text-emerald-600 focus:ring-emerald-500 disabled:cursor-not-allowed disabled:opacity-50">
                            </td>
                            <td class="px-3 py-2 font-mono text-xs font-bold text-slate-800" x-text="item.sku || '—'"></td>
                            <td class="px-3 py-2">
                                <span class="font-bold text-slate-900" x-text="item.name"></span>
                            </td>
                            <td class="px-3 py-2">
                                <span class="inline-flex rounded-md bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-bold text-slate-700"
                                      x-text="item.unit"></span>
                            </td>
                            <td class="px-3 py-2 text-slate-600" x-text="item.category_name"></td>
                            <td class="px-3 py-2">
                                <span class="inline-flex rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 text-[11px] font-semibold text-slate-700"
                                      x-text="item.warehouse_name || '—'"></span>
                            </td>
                            <td class="px-3 py-2 text-right font-mono" x-show="showStock" x-cloak>
                                <template x-if="item.stock_status === 'error' || item.available_stock === null">
                                    <span class="inline-flex items-center gap-1 rounded-md bg-amber-50 px-2 py-0.5 text-[11px] font-bold text-amber-800 border border-amber-200">
                                        Unavailable
                                    </span>
                                </template>
                                <template x-if="item.stock_status !== 'error' && item.available_stock !== null">
                                    <div>
                                        <span class="font-bold"
                                              :class="item.stock_status === 'in_stock' ? 'text-emerald-700' : 'text-rose-600'"
                                              x-text="formatStock(item.available_stock, item.unit)"></span>
                                        <div class="text-[10px] font-normal text-slate-500"
                                             x-show="formatGradeBreakdown(item.grade_stock) !== ''"
                                             x-text="formatGradeBreakdown(item.grade_stock)"></div>
                                        <div class="text-[10px] font-sans font-semibold text-emerald-700"
                                             x-show="(item.warehouse_stocks || []).length > 0"
                                             x-text="formatWarehouseStocks(item.warehouse_stocks, item.unit)"></div>
                                    </div>
                                </template>
                            </td>
                            <td class="px-3 py-2 text-right">
                                <div class="inline-flex items-center justify-end gap-1">
                                    <template x-if="isAlreadyAdded(item.id)">
                                        <span class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-800">
                                            Already Added
                                        </span>
                                    </template>
                                    <template x-if="isSelected(item.id)">
                                        <span class="inline-flex items-center rounded-full bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-800">
                                            Selected
                                        </span>
                                    </template>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>

        {{-- Pagination Footer --}}
        <div class="flex flex-col gap-2 border-t border-slate-200 bg-slate-50/70 px-4 py-3 text-xs sm:flex-row sm:items-center sm:justify-between">
            <div class="font-semibold text-slate-600" x-text="paginationSummary()"></div>
            <div class="flex items-center gap-1.5">
                <button type="button"
                        :disabled="pagination.current_page <= 1 || isLoading"
                        @click="goToPage(pagination.current_page - 1)"
                        class="inline-flex h-8 items-center rounded-lg border border-slate-200 bg-white px-3 font-bold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50">
                    Previous
                </button>
                <span class="px-2 font-mono text-xs font-bold text-slate-700"
                      x-text="'Page ' + pagination.current_page + ' of ' + pagination.last_page"></span>
                <button type="button"
                        :disabled="pagination.current_page >= pagination.last_page || isLoading"
                        @click="goToPage(pagination.current_page + 1)"
                        class="inline-flex h-8 items-center rounded-lg border border-slate-200 bg-white px-3 font-bold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50">
                    Next
                </button>
            </div>
        </div>
    </div>

    {{-- Sticky Bottom Action Bar --}}
    <div class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 px-4 py-3 shadow-lg backdrop-blur">
        <div class="mx-auto flex max-w-[96rem] flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 text-xs">
                <span class="inline-flex h-7 items-center rounded-full bg-emerald-100 px-3 font-black text-emerald-900">
                    <span x-text="selectedIds.length"></span>&nbsp;selected
                </span>
                <span class="hidden text-slate-500 sm:inline">
                    Selections persist across search, sorting, and pages.
                </span>
            </div>

            <div class="flex items-center gap-2.5">
                <form method="POST" action="{{ $cancelUrl }}" class="inline">
                    @csrf
                    <button type="submit"
                            class="inline-flex h-10 items-center rounded-xl border border-slate-200 bg-white px-4 text-xs font-bold text-slate-700 hover:bg-slate-50">
                        Cancel
                    </button>
                </form>

                <form method="POST" action="{{ $commitUrl }}" @submit="onCommitSubmit($event)" class="inline">
                    @csrf
                    <template x-for="id in selectedIds" :key="id">
                        <input type="hidden" name="product_ids[]" :value="id">
                    </template>
                    <button type="submit"
                            :disabled="selectedIds.length === 0 || isSubmitting"
                            class="inline-flex h-10 items-center gap-2 rounded-xl bg-emerald-600 px-5 text-xs font-black text-white shadow-sm hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50">
                        <i data-lucide="plus-circle" class="h-4 w-4"></i>
                        <span x-text="selectedIds.length === 1 ? 'Add 1 Product to Credit Note' : `Add ${selectedIds.length} Products to Credit Note`"></span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
    function creditNoteInventorySelector(config) {
        const storageKey = `gl_cn_selector_${config.token}`;

        return {
            token: config.token,
            module: config.module,
            showStock: Boolean(config.showStock),
            existingProductIds: (config.existingProductIds || []).map(Number),
            productsUrl: config.productsUrl,

            search: '',
            categoryId: '',
            stockFilter: 'all',
            selectedOnly: false,
            sortBy: 'sku',
            sortDir: 'asc',
            perPage: 50,
            page: 1,

            items: [],
            pagination: {
                current_page: 1,
                last_page: 1,
                per_page: 50,
                total: 0,
                from: null,
                to: null,
            },

            selectedIds: [],
            isLoading: false,
            isSubmitting: false,
            errorMessage: '',
            sessionExpired: false,
            returnUrl: '',
            abortController: null,

            init() {
                try {
                    const saved = sessionStorage.getItem(storageKey);
                    if (saved) {
                        const parsed = JSON.parse(saved);
                        if (Array.isArray(parsed)) {
                            const existingSet = new Set(this.existingProductIds);
                            this.selectedIds = parsed
                                .map(Number)
                                .filter(n => n > 0 && !existingSet.has(n));
                        }
                    }
                } catch (e) {}

                this.fetchProducts();
            },

            onPageShow(event) {
                if (event && event.persisted) {
                    this.isSubmitting = false;
                    this.fetchProducts();
                }
            },

            persistSelection() {
                try {
                    sessionStorage.setItem(storageKey, JSON.stringify(this.selectedIds));
                } catch (e) {}
            },

            onCommitSubmit(event) {
                if (this.isSubmitting || this.selectedIds.length === 0) {
                    event?.preventDefault();
                    return;
                }
                this.isSubmitting = true;
                try {
                    sessionStorage.removeItem(storageKey);
                } catch (e) {}
            },

            onFilterChange() {
                this.page = 1;
                this.fetchProducts();
            },

            goToPage(targetPage) {
                if (targetPage < 1 || targetPage > this.pagination.last_page) return;
                this.page = targetPage;
                this.fetchProducts();
            },

            toggleSort(column) {
                if (this.sortBy === column) {
                    this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
                } else {
                    this.sortBy = column;
                    this.sortDir = 'asc';
                }
                this.page = 1;
                this.fetchProducts();
            },

            sortIndicator(column) {
                if (this.sortBy !== column) return '↕';
                return this.sortDir === 'asc' ? '▲' : '▼';
            },

            sortLabel() {
                const labels = {
                    sku: 'Product Code',
                    name: 'Product Name',
                    unit: 'Unit',
                    category: 'Category',
                    warehouse: 'Default Warehouse',
                    stock: 'Available now',
                };
                return `${labels[this.sortBy] || 'Product Code'} (${this.sortDir.toUpperCase()})`;
            },

            async fetchProducts() {
                if (this.abortController) {
                    this.abortController.abort();
                }
                this.abortController = new AbortController();

                this.isLoading = true;
                this.errorMessage = '';
                this.sessionExpired = false;
                this.returnUrl = '';

                try {
                    const url = new URL(this.productsUrl, window.location.origin);
                    url.searchParams.set('page', String(this.page));
                    url.searchParams.set('per_page', String(this.perPage));
                    url.searchParams.set('sort_by', this.sortBy);
                    url.searchParams.set('sort_dir', this.sortDir);
                    url.searchParams.set('stock_filter', this.stockFilter);

                    if (this.search.trim() !== '') {
                        url.searchParams.set('q', this.search.trim());
                    }
                    if (this.categoryId !== '') {
                        url.searchParams.set('category_id', String(this.categoryId));
                    }
                    if (this.selectedOnly) {
                        url.searchParams.set('selected_only', '1');
                        url.searchParams.set('selected_ids', this.selectedIds.join(','));
                    }

                    const res = await fetch(url.toString(), {
                        signal: this.abortController.signal,
                        headers: { 'Accept': 'application/json' },
                    });

                    if (!res.ok) {
                        let payload = null;
                        try {
                            payload = await res.json();
                        } catch (_) {}

                        if (res.status === 410) {
                            this.sessionExpired = true;
                            this.returnUrl = payload?.return_url || '';
                            throw new Error(payload?.message || 'Inventory selector session expired. Please return to the credit note and open Add from Inventory again.');
                        }
                        if (res.status === 419) {
                            this.sessionExpired = true;
                            throw new Error('Your session has expired. Please refresh the page or sign in again.');
                        }
                        if (res.status === 403) {
                            throw new Error('You do not have permission to view these inventory products.');
                        }
                        if (res.status === 422) {
                            throw new Error(payload?.message || 'Invalid filter or selection parameters.');
                        }
                        if (res.status === 504) {
                            throw new Error('The server timed out while loading inventory products. Please retry.');
                        }
                        throw new Error('Unexpected server error while loading inventory products. Please retry.');
                    }

                    const data = await res.json();
                    this.items = data.items || [];
                    this.pagination = data.pagination || this.pagination;
                    if (data.stock_lookup_failed) {
                        this.errorMessage = 'Live warehouse stock could not be verified right now. Stock values are marked as Unavailable.';
                    }
                } catch (err) {
                    if (err && err.name === 'AbortError') return;
                    this.errorMessage = err?.message || 'Failed to load inventory products. Please retry.';
                } finally {
                    this.isLoading = false;
                    this.$nextTick(() => window.lucide?.createIcons());
                }
            },

            isSelected(id) {
                return this.selectedIds.includes(Number(id));
            },

            isAlreadyAdded(id) {
                return this.existingProductIds.includes(Number(id));
            },

            setRowSelected(id, checked) {
                const numId = Number(id);
                if (this.isAlreadyAdded(numId)) {
                    return;
                }
                if (checked) {
                    if (!this.selectedIds.includes(numId)) {
                        this.selectedIds.push(numId);
                    }
                } else {
                    this.selectedIds = this.selectedIds.filter(x => x !== numId);
                }
                this.persistSelection();
                if (this.selectedOnly && !checked) {
                    this.fetchProducts();
                }
            },

            toggleRow(id) {
                this.setRowSelected(id, !this.isSelected(id));
            },

            allPageSelected() {
                const selectable = this.items.filter(it => !this.isAlreadyAdded(it.id));
                if (selectable.length === 0) return false;
                return selectable.every(it => this.isSelected(it.id));
            },

            somePageSelected() {
                const selectable = this.items.filter(it => !this.isAlreadyAdded(it.id));
                if (selectable.length === 0) return false;
                const selectedOnPage = selectable.filter(it => this.isSelected(it.id)).length;
                return selectedOnPage > 0 && selectedOnPage < selectable.length;
            },

            toggleSelectPage(checked) {
                const pageIds = this.items
                    .filter(it => !this.isAlreadyAdded(it.id))
                    .map(it => Number(it.id));
                if (checked) {
                    const merged = new Set([...this.selectedIds, ...pageIds]);
                    this.selectedIds = Array.from(merged);
                } else {
                    const pageSet = new Set(pageIds);
                    this.selectedIds = this.selectedIds.filter(id => !pageSet.has(id));
                }
                this.persistSelection();
                if (this.selectedOnly && !checked) {
                    this.fetchProducts();
                }
            },

            clearSelection() {
                this.selectedIds = [];
                this.persistSelection();
                if (this.selectedOnly) {
                    this.fetchProducts();
                }
            },

            formatStock(val, unit) {
                const num = parseFloat(val ?? 0);
                return `${num.toLocaleString('en-IN', { minimumFractionDigits: 0, maximumFractionDigits: 3 })} ${unit || 'kg'}`;
            },

            formatGradeBreakdown(gradeStock) {
                if (!gradeStock || typeof gradeStock !== 'object') return '';
                const parts = [];
                ['A', 'B', 'C', 'U'].forEach((g) => {
                    const v = parseFloat(gradeStock[g] ?? 0);
                    if (v > 0.0001) {
                        parts.push(`${g}:${v.toLocaleString('en-IN', { maximumFractionDigits: 3 })}`);
                    }
                });
                return parts.join(' · ');
            },

            formatWarehouseStocks(warehouseStocks, unit) {
                if (!Array.isArray(warehouseStocks) || warehouseStocks.length === 0) return '';
                return warehouseStocks
                    .map(ws => `${ws.warehouse_name}: ${parseFloat(ws.stock || 0).toLocaleString('en-IN', { maximumFractionDigits: 3 })} ${unit || 'kg'}`)
                    .join(' | ');
            },

            totalLabel() {
                return `${this.pagination.total || 0} eligible products`;
            },

            paginationSummary() {
                const total = this.pagination.total || 0;
                if (total === 0) return 'Showing 0 products';
                return `Showing ${this.pagination.from || 0}–${this.pagination.to || 0} of ${total} products`;
            },
        };
    }
</script>
@endsection
