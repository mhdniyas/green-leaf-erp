<div class="mb-6 grid gap-4 md:grid-cols-3">
    <a href="{{ route('inventory.daily-close.index', ['date' => $date]) }}" class="rounded-3xl border border-rose-200 bg-rose-50 p-5 shadow-sm">
        <p class="text-[10px] font-black uppercase tracking-[0.18em] text-rose-700">Negative Stock</p>
        <p class="mt-2 text-3xl font-black text-rose-950">{{ $negativeProductCount }}</p>
        <p class="mt-1 text-xs font-bold text-rose-700">products need discrepancy notes or replenishment.</p>
    </a>
    <a href="{{ route('inventory.daily-close.index', ['date' => $date]) }}" class="rounded-3xl border border-amber-200 bg-amber-50 p-5 shadow-sm">
        <p class="text-[10px] font-black uppercase tracking-[0.18em] text-amber-700">Below Buffer</p>
        <p class="mt-2 text-3xl font-black text-amber-950">{{ $belowBufferProductCount }}</p>
        <p class="mt-1 text-xs font-bold text-amber-700">products are below configured buffer level.</p>
    </a>
    <a href="{{ route('inventory.daily-close.index', ['date' => $date]) }}" class="rounded-3xl border border-cyan-200 bg-cyan-50 p-5 shadow-sm">
        <p class="text-[10px] font-black uppercase tracking-[0.18em] text-cyan-700">Carryover Enabled</p>
        <p class="mt-2 text-3xl font-black text-cyan-950">{{ $carryoverProductCount }}</p>
        <p class="mt-1 text-xs font-bold text-cyan-700">products can be retained during daily close.</p>
    </a>
</div>

@if($showAdjustmentTotals)
<div class="mb-6 grid gap-4 sm:grid-cols-2">
    <div class="rounded-2xl border border-rose-200 bg-rose-50 px-5 py-4 shadow-sm">
        <p class="text-[10px] font-black uppercase tracking-[0.16em] text-rose-700">Counted wastage</p>
        <p class="mt-1 text-2xl font-black text-rose-950">{{ number_format((float) $adjustmentTotals->wastage_qty, 3) }} <span class="text-sm">kg</span></p>
    </div>
    <div class="rounded-2xl border border-cyan-200 bg-cyan-50 px-5 py-4 shadow-sm">
        <p class="text-[10px] font-black uppercase tracking-[0.16em] text-cyan-700">Old stock added</p>
        <p class="mt-1 text-2xl font-black text-cyan-950">{{ number_format((float) $adjustmentTotals->old_stock_qty, 3) }} <span class="text-sm">kg</span></p>
    </div>
</div>
@endif
