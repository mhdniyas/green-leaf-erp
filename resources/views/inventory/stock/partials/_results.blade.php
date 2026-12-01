@if($stock->isEmpty())
    <div class="bg-white rounded-2xl border border-gray-200 py-20 text-center">
        <div class="w-14 h-14 rounded-2xl bg-gray-100 flex items-center justify-center mx-auto mb-4">
            <svg class="w-7 h-7 text-gray-400" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 3v11.25A2.25 2.25 0 006 16.5h2.25M3.75 3h-1.5m1.5 0h16.5m0 0h1.5m-1.5 0v11.25A2.25 2.25 0 0118 16.5h-2.25m-7.5 0h7.5m-7.5 0l-1 3m8.5-3l1 3m0 0l.5 1.5m-.5-1.5h-9.5m0 0l-.5 1.5" />
            </svg>
        </div>
        <p class="text-sm font-semibold text-gray-900">No stock levels found</p>
        <p class="text-xs text-gray-500 mt-1">Receive stock batches or adjust your date filter for {{ \Carbon\Carbon::parse($date)->format('d M Y') }}.</p>
    </div>
@else
    @php
        $byProduct = $stock->getCollection();
    @endphp

    <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-4">
        @foreach($byProduct as $productId => $grades)
            @php
                $prodAllocations = ($allocations->get($productId) ?? collect())->sortBy('order.shop.name');
            @endphp
            @include('inventory.stock.partials._product_card', [
                'grades' => $grades,
                'prodAllocations' => $prodAllocations,
                'selectedWarehouseId' => $selectedWarehouseId,
                'allowInventoryActions' => true,
            ])
        @endforeach
    </div>
    @if($stock->hasPages())
        <div class="mt-6" data-stock-pagination>{{ $stock->withQueryString()->links() }}</div>
    @endif
@endif
