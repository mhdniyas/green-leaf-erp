<?php

namespace App\Services\Inventory;

use App\Enums\Inventory\StockMovementType;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StockAllocationHistory
{
    public function recordItem(ShopOrderItem $item, bool $released = false, ?ShopOrder $order = null, ?Carbon $effectiveAt = null): void
    {
        $order ??= $item->order()->first();
        if ($order === null) {
            return;
        }

        $allocated = ! $released && ! $item->trashed()
            && $order->state === 'approved'
            && in_array($item->sorting_status, ['allocated', 'loaded'], true);

        DB::table('stock_allocation_history')->insert([
            'shop_order_item_id' => $item->id,
            'product_id' => $item->product_id,
            'warehouse_id' => Product::query()->whereKey($item->product_id)->value('default_warehouse_id'),
            'business_date' => $order->business_date->toDateString(),
            'quantity' => $allocated ? (float) $item->approved_qty : 0.0,
            'created_at' => $effectiveAt ?? now(),
            'recorded_at' => now(),
            'source' => $effectiveAt === null ? 'event' : 'legacy_baseline',
        ]);
    }

    /**
     * Preserve the last persisted legacy state only from the latest known persistence time.
     * This does not reconstruct unrecorded changes before that time.
     */
    public function baselineItem(ShopOrderItem $item, ?ShopOrder $order = null): void
    {
        if (DB::table('stock_allocation_history')->where('shop_order_item_id', $item->id)->exists()) {
            return;
        }

        $priorItem = new ShopOrderItem;
        $priorItem->setRawAttributes($item->getRawOriginal(), true);
        $order ??= $priorItem->order()->first();
        if ($order === null) {
            return;
        }
        $priorOrder = new ShopOrder;
        $priorOrder->setRawAttributes($order->getRawOriginal(), true);
        $product = Product::query()->find($priorItem->product_id);
        $knownSince = max(
            (string) $priorItem->getRawOriginal('updated_at'),
            (string) $priorOrder->getRawOriginal('updated_at'),
            (string) $product?->getRawOriginal('updated_at'),
        );
        if ($knownSince !== '') {
            $this->recordItem($priorItem, false, $priorOrder, Carbon::parse($knownSince));
        }
    }

    public function baselineOrder(ShopOrder $order): void
    {
        foreach ($order->items()->get() as $item) {
            $this->baselineItem($item, $order);
        }
    }

    public function recordOrder(ShopOrder $order, bool $released = false): void
    {
        foreach ($order->items()->get() as $item) {
            $this->recordItem($item, $released, $order);
        }
    }

    /**
     * @param  Collection<int, int>  $productIds
     * @return Collection<int, float>
     */
    public function quantities(Collection $productIds, string $date, ?Carbon $cutoff, ?int $warehouseId): Collection
    {
        $cutoff ??= now();
        $latest = DB::table('stock_allocation_history')
            ->where('created_at', '<=', $cutoff)
            ->selectRaw('MAX(id)')
            ->groupBy('shop_order_item_id');

        return DB::table('stock_allocation_history as history')
            ->whereIn('history.id', $latest)
            ->whereIn('history.product_id', $productIds)
            ->whereDate('history.business_date', $date)
            ->when($warehouseId !== null, fn ($q) => $q->where(
                fn ($warehouse) => $warehouse->where('history.warehouse_id', $warehouseId)->orWhereNull('history.warehouse_id')
            ))
            ->whereNotExists(function ($query) use ($cutoff): void {
                $query->selectRaw('1')->from('stock_movements')
                    ->whereColumn('stock_movements.shop_order_item_id', 'history.shop_order_item_id')
                    ->where('stock_movements.type', StockMovementType::Out->value)
                    ->where('stock_movements.created_at', '<=', $cutoff);
            })
            ->selectRaw('history.product_id, SUM(history.quantity) as quantity')
            ->groupBy('history.product_id')
            ->pluck('quantity', 'history.product_id')
            ->map(fn ($quantity): float => (float) $quantity);
    }
}
