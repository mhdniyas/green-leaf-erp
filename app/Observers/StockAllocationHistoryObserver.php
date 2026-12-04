<?php

namespace App\Observers;

use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Services\Inventory\StockAllocationHistory;
use Illuminate\Database\Eloquent\Model;

class StockAllocationHistoryObserver
{
    public function __construct(private readonly StockAllocationHistory $history) {}

    public function saved(Model $model): void
    {
        if ($model instanceof ShopOrderItem && ($model->wasRecentlyCreated || $model->wasChanged([
            'approved_qty', 'sorting_status', 'product_id', 'shop_order_id',
        ]))) {
            $this->history->recordItem($model);
        } elseif ($model instanceof ShopOrder && $model->wasChanged(['state', 'business_date'])) {
            $this->history->recordOrder($model);
        }
    }

    public function updating(Model $model): void
    {
        if ($model instanceof ShopOrderItem && $model->isDirty(['approved_qty', 'sorting_status', 'product_id', 'shop_order_id'])) {
            $this->history->baselineItem($model);
        } elseif ($model instanceof ShopOrder && $model->isDirty(['state', 'business_date'])) {
            $this->history->baselineOrder($model);
        }
    }

    public function deleting(Model $model): void
    {
        if ($model instanceof ShopOrder) {
            $this->history->baselineOrder($model);
            $this->history->recordOrder($model, true);
        } elseif ($model instanceof ShopOrderItem) {
            $this->history->baselineItem($model);
        }
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof ShopOrderItem) {
            $this->history->recordItem($model, true);
        }
    }

    public function restored(ShopOrderItem $item): void
    {
        $this->history->recordItem($item);
    }
}
