<x-layouts.inventory title="Stock Levels">

    <x-slot:actions>
        <div class="flex flex-wrap items-center gap-2">
            <a id="stock-prev-day" href="{{ route('inventory.stock.index', array_merge(request()->except(['page', 'date']), ['date' => \Carbon\Carbon::parse($date)->subDay()->format('Y-m-d')])) }}" class="p-2 bg-white rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50 hover:text-gray-900 transition-colors shadow-xs" title="Previous Day" data-stock-link>
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" /></svg>
            </a>
            <form id="date-form" method="GET" action="{{ route('inventory.stock.index') }}" class="flex items-center gap-2">
                @if($search !== '') <input type="hidden" name="search" value="{{ $search }}"> @endif
                @if($selectedWarehouseId) <input type="hidden" name="warehouse_id" value="{{ $selectedWarehouseId }}"> @endif
                @if($selectedCategorySlug) <input type="hidden" name="category" value="{{ $selectedCategorySlug }}"> @endif
                <input type="hidden" name="sort" value="{{ $sort }}">
                <input type="hidden" name="per_page" value="{{ $perPage }}">
                <input id="date-select" type="date" name="date" value="{{ $date }}"
                       class="border border-gray-200 rounded-xl px-3 py-1.5 text-xs font-bold focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500 bg-white shadow-xs">
            </form>
            <a id="stock-next-day" href="{{ route('inventory.stock.index', array_merge(request()->except(['page', 'date']), ['date' => \Carbon\Carbon::parse($date)->addDay()->format('Y-m-d')])) }}" class="p-2 bg-white rounded-xl border border-gray-200 text-gray-600 hover:bg-gray-50 hover:text-gray-900 transition-colors shadow-xs" title="Next Day" data-stock-link>
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" /></svg>
            </a>
            <a id="stock-today-btn" href="{{ route('inventory.stock.index', array_merge(request()->except(['page', 'date']), ['date' => \Carbon\Carbon::today()->format('Y-m-d')])) }}" class="px-3 py-1.5 bg-brand-50 text-brand-700 border border-brand-200 rounded-xl text-xs font-bold hover:bg-brand-100 transition-colors shadow-xs" data-stock-link>
                Today
            </a>
            <div class="hidden sm:flex items-center gap-1.5 border-l border-slate-200 pl-2">
                <a data-export-base="{{ route('inventory.stock.export.csv') }}" href="{{ route('inventory.stock.export.csv', request()->except(['page', 'partial'])) }}" class="rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors shadow-xs">CSV</a>
                <a data-export-base="{{ route('inventory.stock.export.excel') }}" href="{{ route('inventory.stock.export.excel', request()->except(['page', 'partial'])) }}" class="rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors shadow-xs">Excel</a>
                <a data-export-base="{{ route('inventory.stock.export.pdf') }}" href="{{ route('inventory.stock.export.pdf', request()->except(['page', 'partial'])) }}" class="rounded-xl border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-bold text-slate-700 hover:bg-slate-50 transition-colors shadow-xs">PDF</a>
            </div>
            <a href="{{ route('inventory.batches.create') }}"
               class="inline-flex items-center gap-2 rounded-xl bg-brand-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-brand-700 transition-colors shadow-sm">
                + Receive Batch
            </a>
            <a id="stock-daily-close-btn" href="{{ route('inventory.daily-close.index', ['date' => $date]) }}"
               class="inline-flex items-center gap-2 rounded-xl bg-slate-950 px-3 py-1.5 text-xs font-bold text-white hover:bg-slate-800 transition-colors shadow-sm">
                Daily Close
            </a>
        </div>
    </x-slot:actions>

    <div id="stock-summary-container">
        @include('inventory.stock.partials._summary_cards')
    </div>


    @php
        $stockTabQuery = request()->except(['page', 'warehouse_id', 'category', 'partial']);
    @endphp
    <div class="mb-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
        <p class="text-[10px] font-black uppercase tracking-[0.14em] text-slate-500">Warehouse</p>
        <div class="mt-2 flex gap-2 overflow-x-auto pb-1" id="stock-warehouse-tabs">
            <a href="{{ route('inventory.stock.index', array_merge($stockTabQuery, ['warehouse_id' => null, 'category' => $selectedCategorySlug])) }}" data-stock-link data-warehouse-id="" @class([
                'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition',
                'bg-slate-950 text-white' => ! $selectedWarehouseId,
                'border border-slate-200 bg-white text-slate-600 hover:bg-slate-50' => $selectedWarehouseId,
            ])>All warehouses</a>
            @foreach($warehouses as $warehouse)
                <a href="{{ route('inventory.stock.index', array_merge($stockTabQuery, ['warehouse_id' => $warehouse->id, 'category' => $selectedCategorySlug])) }}" data-stock-link data-warehouse-id="{{ $warehouse->id }}" @class([
                    'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition',
                    'bg-brand-600 text-white shadow-sm' => $selectedWarehouseId === $warehouse->id,
                    'border border-slate-200 bg-white text-slate-600 hover:border-brand-200 hover:bg-brand-50' => $selectedWarehouseId !== $warehouse->id,
                ])>{{ $warehouse->name }} <span class="opacity-70">{{ $warehouse->code }}</span></a>
            @endforeach
        </div>
    </div>

    <div class="mb-6 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs">
        <p class="text-[10px] font-black uppercase tracking-[0.14em] text-slate-500">Product category</p>
        <div class="mt-2 flex gap-2 overflow-x-auto pb-1" id="stock-category-tabs">
            <a href="{{ route('inventory.stock.index', array_merge($stockTabQuery, ['warehouse_id' => $selectedWarehouseId, 'category' => null])) }}" data-stock-link data-category-slug="" @class([
                'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition',
                'bg-slate-950 text-white' => ! $selectedCategoryId,
                'border border-slate-200 bg-white text-slate-600 hover:bg-slate-50' => $selectedCategoryId,
            ])>All categories</a>
            @foreach($categories as $category)
                <a href="{{ route('inventory.stock.index', array_merge($stockTabQuery, ['warehouse_id' => $selectedWarehouseId, 'category' => $category->slug])) }}" data-stock-link data-category-slug="{{ $category->slug }}" @class([
                    'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition',
                    'bg-emerald-600 text-white shadow-sm' => $selectedCategoryId === $category->id,
                    'border border-slate-200 bg-white text-slate-600 hover:border-emerald-200 hover:bg-emerald-50' => $selectedCategoryId !== $category->id,
                ])>{{ $category->name }}</a>
            @endforeach
        </div>
    </div>

    <div id="stock-empty-banner" @class([
        'mb-6 rounded-2xl border border-cyan-200 bg-cyan-50 p-4 text-sm text-cyan-950 shadow-xs',
        'hidden' => $nonZeroOnly,
    ])>
        <p class="font-black">Zero-stock products</p>
        <p class="mt-1 font-semibold">Products with no current stock are shown as 0.000 kg.</p>
    </div>

    <form id="stock-filter-form" method="GET" action="{{ route('inventory.stock.index') }}" class="mb-6 flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-xs sm:flex-row sm:items-end">
        <input type="hidden" name="date" id="filter-date" value="{{ $date }}">
        <input type="hidden" name="warehouse_id" id="filter-warehouse-id" value="{{ $selectedWarehouseId ?? '' }}">
        <input type="hidden" name="category" id="filter-category" value="{{ $selectedCategorySlug }}">
        <div class="flex h-10 items-center rounded-xl border border-slate-200 bg-slate-50/70 px-3">
            <input type="hidden" name="non_zero" value="0">
            <label for="stock-non-zero-checkbox" class="flex cursor-pointer items-center gap-2 text-xs font-black text-slate-800 select-none">
                <input id="stock-non-zero-checkbox" type="checkbox" name="non_zero" value="1" @checked($nonZeroOnly) class="h-4 w-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                <span>Show only non-zero stock</span>
            </label>
        </div>
        <label class="block flex-1">
            <span class="text-[10px] font-black uppercase tracking-[0.14em] text-slate-500">Search products</span>
            <input id="stock-search-input" type="search" name="search" value="{{ $search }}" placeholder="Name, SKU or category" autocomplete="off" class="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-semibold text-slate-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
        </label>
        <label class="block sm:w-48">
            <span class="text-[10px] font-black uppercase tracking-[0.14em] text-slate-500">Sort by</span>
            <select id="stock-sort-select" name="sort" class="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900 focus:border-brand-500 focus:outline-none">
                <option value="sku_asc" @selected($sort === 'sku_asc')>SKU: low to high</option>
                <option value="name_asc" @selected($sort === 'name_asc')>Product name: A–Z</option>
                <option value="name_desc" @selected($sort === 'name_desc')>Product name: Z–A</option>
                <option value="stock_high" @selected($sort === 'stock_high')>Stock: high to low</option>
                <option value="stock_low" @selected($sort === 'stock_low')>Stock: low to high</option>
                <option value="below_buffer" @selected($sort === 'below_buffer')>Below buffer first</option>
            </select>
        </label>
        <label class="block sm:w-28">
            <span class="text-[10px] font-black uppercase tracking-[0.14em] text-slate-500">Per page</span>
            <select id="stock-per-page-select" name="per_page" class="mt-1.5 h-10 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900 focus:border-brand-500 focus:outline-none">
                @foreach([12, 24, 48] as $option)
                    <option value="{{ $option }}" @selected($perPage === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="h-10 rounded-xl bg-slate-950 px-5 text-sm font-black text-white transition hover:bg-slate-800">Apply</button>
    </form>

    {{-- Grade legend --}}
    <div class="flex flex-wrap gap-3 mb-6 bg-white border border-gray-200 rounded-2xl p-4 shadow-xs">
        @foreach([
            'A' => ['label' => 'Grade A — Premium', 'color' => 'bg-green-100 text-green-700 border-green-200'],
            'B' => ['label' => 'Grade B — Standard', 'color' => 'bg-blue-100 text-blue-700 border-blue-200'],
            'C' => ['label' => 'Grade C — Economy', 'color' => 'bg-amber-100 text-amber-700 border-amber-200'],
            'Damage' => ['label' => 'Damage — Write-off', 'color' => 'bg-red-100 text-red-600 border-red-200'],
            'Unsorted' => ['label' => 'Mixed / Unsegregated', 'color' => 'bg-slate-100 text-slate-700 border-slate-200']
        ] as $grade => $info)
        <span class="inline-flex items-center gap-1.5 text-xs font-medium px-3 py-1.5 rounded-full border {{ $info['color'] }}">
            <span class="w-2 h-2 rounded-full bg-current opacity-60"></span>
            {{ $info['label'] }}
        </span>
        @endforeach
    </div>

    <div id="stock-loading-skeleton" class="hidden" aria-live="polite" aria-label="Loading stock balances">
        <div class="mb-4 flex items-center gap-2 text-xs font-bold text-slate-500">
            <span class="inline-block h-3 w-3 animate-spin rounded-full border-2 border-brand-600 border-t-transparent"></span>
            Retrieving stock balances...
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-4">
            @for($i = 0; $i < 10; $i++)
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-xs animate-pulse space-y-3">
                    <div class="aspect-square w-full rounded-xl bg-slate-100"></div>
                    <div class="h-4 w-3/4 rounded bg-slate-200"></div>
                    <div class="h-3 w-1/2 rounded bg-slate-100"></div>
                    <div class="grid grid-cols-2 gap-2">
                        <div class="h-10 rounded-lg bg-slate-100"></div>
                        <div class="h-10 rounded-lg bg-slate-100"></div>
                    </div>
                </div>
            @endfor
        </div>
    </div>

    <div id="stock-results-container">
        @include('inventory.stock.partials._results')
    </div>

    <div id="stock-adjustment-modal" class="fixed inset-0 z-[70] hidden items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true" aria-labelledby="stock-adjustment-title">
        <div class="w-full max-w-md overflow-hidden rounded-3xl bg-white shadow-2xl">
            <div class="flex items-start justify-between border-b border-slate-100 p-5">
                <div>
                    <p class="text-[10px] font-black uppercase tracking-[0.16em] text-brand-700">Physical stock count</p>
                    <h2 id="stock-adjustment-title" class="mt-1 text-lg font-black text-slate-950"></h2>
                </div>
                <button type="button" onclick="closeStockAdjustmentModal()" class="grid h-9 w-9 place-items-center rounded-xl text-xl font-black text-slate-400 hover:bg-slate-100 hover:text-slate-900" aria-label="Close">×</button>
            </div>
            <form id="stock-adjustment-form" method="POST" action="" class="space-y-4 p-5">
                @csrf
                <input type="hidden" name="system_qty" id="stock-adjustment-system-qty">
                <input type="hidden" name="business_date" id="stock-adjustment-business-date" value="{{ $date }}">
                <label for="stock-adjustment-warehouse-id" class="block text-xs font-black text-slate-700">Warehouse (required)</label>
                <select name="warehouse_id" id="stock-adjustment-warehouse-id" required class="h-11 w-full rounded-xl border border-slate-200 px-3 text-sm" onchange="closeStockAdjustmentModal(); window.location.href = stockIndexRoute + '?' + new URLSearchParams({date: document.getElementById('stock-adjustment-business-date').value, warehouse_id: this.value, non_zero: '0'});">
                    <option value="">Select warehouse</option>
                    @foreach ($warehouses as $warehouse)
                        <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                    @endforeach
                </select>
                <label for="stock-adjustment-grade" class="block text-xs font-black text-slate-700">Grade (required)</label>
                <select name="grade" id="stock-adjustment-grade" required onchange="refreshStockCountGrade()" class="h-11 w-full rounded-xl border border-slate-200 px-3 text-sm">
                    <option value="U">Mixed (U) — not graded</option>
                    <option value="A">Grade A</option>
                    <option value="B">Grade B</option>
                    <option value="C">Grade C</option>
                    <option value="DMG">Damage</option>
                </select>
                <div class="rounded-2xl bg-slate-50 p-4">
                    <div class="flex items-center justify-between text-xs font-bold text-slate-500"><span>System quantity</span><span id="stock-adjustment-system-label" class="font-mono text-base font-black text-slate-950"></span></div>
                    <label for="stock-adjustment-counted-qty" id="stock-adjustment-counted-label" class="mt-4 block text-xs font-black text-slate-700">Physical quantity counted</label>
                    <input id="stock-adjustment-counted-qty" name="counted_qty" type="number" min="0" step="0.001" required oninput="updateStockAdjustmentPreview()" class="mt-1.5 h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-right text-sm font-black text-slate-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20">
                </div>
                <div id="stock-adjustment-preview" class="hidden rounded-2xl border p-3 text-xs font-bold"></div>
                <div id="stock-adjustment-reason-wrap" class="hidden">
                    <label for="stock-adjustment-reason" class="block text-xs font-black text-slate-700">Predefined reason</label>
                    <select id="stock-adjustment-reason" name="preset_reason" class="mt-1.5 h-11 w-full rounded-xl border border-slate-200 bg-white px-3 text-sm font-bold text-slate-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20"></select>
                </div>
                <div>
                    <label for="stock-adjustment-notes" class="block text-xs font-black text-slate-700">Reason / note</label>
                    <textarea id="stock-adjustment-notes" name="notes" rows="3" maxlength="1000" placeholder="Optional extra detail" class="mt-1.5 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm font-semibold text-slate-900 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/20"></textarea>
                </div>
                <p class="text-[11px] font-semibold text-slate-500">More stock is recorded as <strong>Old Stock</strong>. Less stock is recorded as <strong>Wastage</strong>.</p>
                <div class="flex gap-3 pt-1"><button type="button" onclick="closeStockAdjustmentModal()" class="flex-1 rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-black text-slate-700 hover:bg-slate-50">Cancel</button><button type="submit" class="flex-1 rounded-xl bg-slate-950 px-4 py-2.5 text-sm font-black text-white hover:bg-slate-800">Save adjustment</button></div>
            </form>
        </div>
    </div>

    <script>
        const stockAdjustmentRoute = @json(route('inventory.stock.adjustments.store', ['product' => 'PRODUCT_KEY']));
        const stockIndexRoute = @json(route('inventory.stock.index'));
        const stockAdjustmentReasons = {
            old_stock: ['Old stock found during count', 'Previous-day stock not recorded', 'Stock received before system entry', 'Other old stock'],
            wastage: ['Damaged or spoiled stock', 'Expired / unsellable stock', 'Handling or sorting loss', 'Missing stock after count', 'Other wastage'],
        };

        let stockCountGradeQuantities = {};
        function refreshStockCountGrade() {
            const grade = document.getElementById('stock-adjustment-grade').value;
            const quantity = Number(stockCountGradeQuantities[grade] || 0);
            const form = document.getElementById('stock-adjustment-form');
            document.getElementById('stock-adjustment-system-qty').value = quantity.toFixed(3);
            document.getElementById('stock-adjustment-system-label').textContent = quantity.toFixed(3) + ' ' + form.dataset.unit;
            document.getElementById('stock-adjustment-counted-qty').value = quantity.toFixed(3);
            updateStockAdjustmentPreview();
        }
        function openStockAdjustmentModal(productKey, productName, systemQty, warehouseId, unit, grade = 'U', gradeQuantities = {}) {
            stockCountGradeQuantities = gradeQuantities;
            grade = ['Unsorted', 'MIXED', ''].includes(grade) ? 'U' : grade;
            document.querySelector('#stock-adjustment-form button[type="submit"]').disabled = !warehouseId;
            document.getElementById('stock-adjustment-title').textContent = productName + (grade ? ' (' + (['Unsorted', 'U', 'MIXED'].includes(grade) ? 'Mixed / Unsegregated' : 'Grade ' + grade) + ')' : '');
            document.getElementById('stock-adjustment-system-qty').value = systemQty.toFixed(3);
            document.getElementById('stock-adjustment-warehouse-id').value = warehouseId ?? '';
            document.getElementById('stock-adjustment-grade').value = grade ?? '';
            document.getElementById('stock-adjustment-system-label').textContent = systemQty.toFixed(3) + ' ' + unit;
            document.getElementById('stock-adjustment-counted-label').textContent = 'Physical quantity counted (' + unit + ')';
            document.getElementById('stock-adjustment-counted-qty').value = systemQty.toFixed(3);
            document.getElementById('stock-adjustment-notes').value = '';
            document.getElementById('stock-adjustment-form').action = stockAdjustmentRoute.replace('PRODUCT_KEY', productKey);
            document.getElementById('stock-adjustment-form').dataset.unit = unit;
            refreshStockCountGrade();
            document.getElementById('stock-adjustment-modal').classList.remove('hidden');
            document.getElementById('stock-adjustment-modal').classList.add('flex');
            document.getElementById('stock-adjustment-counted-qty').focus();
        }
        function closeStockAdjustmentModal() {
            const modal = document.getElementById('stock-adjustment-modal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
        function updateStockAdjustmentPreview() {
            const systemQty = Number(document.getElementById('stock-adjustment-system-qty').value);
            const countedQty = Number(document.getElementById('stock-adjustment-counted-qty').value);
            const preview = document.getElementById('stock-adjustment-preview');
            if (!Number.isFinite(countedQty)) { preview.classList.add('hidden'); return; }
            const difference = countedQty - systemQty;
            const reasonWrap = document.getElementById('stock-adjustment-reason-wrap');
            if (Math.abs(difference) < 0.001) {
                reasonWrap.classList.add('hidden');
                preview.classList.remove('hidden');
                preview.className = 'rounded-2xl border border-slate-200 bg-slate-50 p-3 text-xs font-bold text-slate-600';
                preview.textContent = 'No adjustment needed — physical and system quantities match.';
                return;
            }
            const isExcess = difference > 0;
            setStockAdjustmentReasons(isExcess ? 'old_stock' : 'wastage');
            reasonWrap.classList.remove('hidden');
            preview.classList.remove('hidden');
            preview.className = 'rounded-2xl border p-3 text-xs font-bold ' + (isExcess ? 'border-cyan-200 bg-cyan-50 text-cyan-800' : 'border-rose-200 bg-rose-50 text-rose-800');
            preview.textContent = (isExcess ? 'Old Stock: +' : 'Wastage: ') + difference.toFixed(3) + ' ' + document.getElementById('stock-adjustment-form').dataset.unit;
        }
        function setStockAdjustmentReasons(category) {
            const select = document.getElementById('stock-adjustment-reason');
            if (select.dataset.category === category && select.options.length > 0) return;
            select.dataset.category = category;
            select.innerHTML = stockAdjustmentReasons[category].map(reason => `<option value="${reason}">${reason}</option>`).join('');
        }

        (() => {
            let activeController = null;
            let searchTimer = null;

            const summaryContainer = document.getElementById('stock-summary-container');
            const resultsContainer = document.getElementById('stock-results-container');
            const skeleton = document.getElementById('stock-loading-skeleton');
            const filterForm = document.getElementById('stock-filter-form');
            const dateInput = document.getElementById('date-select');
            const searchInput = document.getElementById('stock-search-input');
            const sortSelect = document.getElementById('stock-sort-select');
            const perPageSelect = document.getElementById('stock-per-page-select');
            const nonZeroCheckbox = document.getElementById('stock-non-zero-checkbox');
            const emptyBanner = document.getElementById('stock-empty-banner');

            function buildUrlFromForm(page = null) {
                const url = new URL(stockIndexRoute, window.location.origin);
                const formData = new FormData(filterForm);
                for (const [k, v] of formData.entries()) {
                    const str = String(v).trim();
                    if (str !== '') {
                        url.searchParams.set(k, str);
                    }
                }
                url.searchParams.set('non_zero', nonZeroCheckbox.checked ? '1' : '0');
                if (page !== null && Number(page) > 1) {
                    url.searchParams.set('page', String(page));
                } else {
                    url.searchParams.delete('page');
                }
                return url;
            }

            function syncControlsFromUrl(url) {
                const params = url.searchParams;
                const d = params.get('date') || dateInput.value;
                const wh = params.get('warehouse_id') || '';
                const cat = params.get('category') || '';
                const s = params.get('search') || '';
                const sort = params.get('sort') || 'sku_asc';
                const pp = params.get('per_page') || '24';
                const nonZero = params.has('non_zero') ? params.get('non_zero') !== '0' : true;

                document.getElementById('filter-date').value = d;
                dateInput.value = d;
                document.getElementById('stock-adjustment-business-date').value = d;
                document.getElementById('filter-warehouse-id').value = wh;
                document.getElementById('filter-category').value = cat;
                if (searchInput.value !== s) searchInput.value = s;
                sortSelect.value = sort;
                perPageSelect.value = pp;
                nonZeroCheckbox.checked = nonZero;
                if (emptyBanner) {
                    emptyBanner.classList.toggle('hidden', nonZero);
                }

                // Update active tab styles & hrefs
                document.querySelectorAll('#stock-warehouse-tabs a').forEach(a => {
                    const tabWh = a.dataset.warehouseId || '';
                    const tabUrl = new URL(url.toString());
                    tabUrl.searchParams.delete('page');
                    if (tabWh !== '') tabUrl.searchParams.set('warehouse_id', tabWh); else tabUrl.searchParams.delete('warehouse_id');
                    a.href = tabUrl.toString();
                    const isMatch = tabWh === wh;
                    a.className = isMatch
                        ? (wh === '' ? 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition bg-slate-950 text-white' : 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition bg-brand-600 text-white shadow-sm')
                        : 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition border border-slate-200 bg-white text-slate-600 hover:border-brand-200 hover:bg-brand-50';
                });
                document.querySelectorAll('#stock-category-tabs a').forEach(a => {
                    const tabCat = a.dataset.categorySlug || '';
                    const tabUrl = new URL(url.toString());
                    tabUrl.searchParams.delete('page');
                    if (tabCat !== '') tabUrl.searchParams.set('category', tabCat); else tabUrl.searchParams.delete('category');
                    a.href = tabUrl.toString();
                    const isMatch = tabCat === cat;
                    a.className = isMatch
                        ? (cat === '' ? 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition bg-slate-950 text-white' : 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition bg-emerald-600 text-white shadow-sm')
                        : 'shrink-0 rounded-xl px-3 py-2 text-xs font-black transition border border-slate-200 bg-white text-slate-600 hover:border-emerald-200 hover:bg-emerald-50';
                });

                // Update export & date links
                document.querySelectorAll('[data-export-base]').forEach(a => {
                    const exportUrl = new URL(a.dataset.exportBase, window.location.origin);
                    params.forEach((v, k) => {
                        if (k !== 'page' && k !== 'partial') exportUrl.searchParams.set(k, v);
                    });
                    a.href = exportUrl.toString();
                });

                const dailyClose = document.getElementById('stock-daily-close-btn');
                if (dailyClose) {
                    const dcUrl = new URL(dailyClose.href, window.location.origin);
                    dcUrl.searchParams.set('date', d);
                    dailyClose.href = dcUrl.toString();
                }

                const parsedDate = new Date(d + 'T00:00:00');
                if (!isNaN(parsedDate.getTime())) {
                    const prev = new Date(parsedDate); prev.setDate(prev.getDate() - 1);
                    const next = new Date(parsedDate); next.setDate(next.getDate() + 1);
                    const fmt = dt => dt.toISOString().slice(0, 10);
                    const prevEl = document.getElementById('stock-prev-day');
                    const nextEl = document.getElementById('stock-next-day');
                    if (prevEl) {
                        const u = new URL(url.toString()); u.searchParams.delete('page'); u.searchParams.set('date', fmt(prev));
                        prevEl.href = u.toString();
                    }
                    if (nextEl) {
                        const u = new URL(url.toString()); u.searchParams.delete('page'); u.searchParams.set('date', fmt(next));
                        nextEl.href = u.toString();
                    }
                }
            }

            async function loadStockUrl(url, pushHistory = true) {
                if (activeController) {
                    activeController.abort();
                }
                activeController = new AbortController();

                resultsContainer.classList.add('hidden');
                skeleton.classList.remove('hidden');

                const fetchUrl = new URL(url.toString());
                fetchUrl.searchParams.set('partial', '1');

                try {
                    const response = await fetch(fetchUrl.toString(), {
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        signal: activeController.signal,
                    });
                    if (!response.ok) {
                        window.location.href = url.toString();
                        return;
                    }
                    const payload = await response.json();
                    summaryContainer.innerHTML = payload.summary_html;
                    resultsContainer.innerHTML = payload.results_html;
                    if (pushHistory) {
                        window.history.pushState({}, '', url.toString());
                    }
                    syncControlsFromUrl(url);
                } catch (err) {
                    if (err.name === 'AbortError') return;
                    window.location.href = url.toString();
                } finally {
                    skeleton.classList.add('hidden');
                    resultsContainer.classList.remove('hidden');
                }
            }

            filterForm.addEventListener('submit', e => {
                e.preventDefault();
                loadStockUrl(buildUrlFromForm());
            });

            searchInput.addEventListener('input', () => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => {
                    loadStockUrl(buildUrlFromForm());
                }, 250);
            });

            [sortSelect, perPageSelect, nonZeroCheckbox].forEach(el => {
                el.addEventListener('change', () => loadStockUrl(buildUrlFromForm()));
            });

            dateInput.addEventListener('change', () => {
                document.getElementById('filter-date').value = dateInput.value;
                loadStockUrl(buildUrlFromForm());
            });

            document.addEventListener('click', e => {
                const link = e.target.closest('a[data-stock-link], [data-stock-pagination] a');
                if (!link || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                e.preventDefault();
                const targetUrl = new URL(link.href, window.location.origin);
                loadStockUrl(targetUrl);
            });

            window.addEventListener('popstate', () => {
                loadStockUrl(new URL(window.location.href), false);
            });
        })();
    </script>

</x-layouts.inventory>
