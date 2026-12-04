<?php

declare(strict_types=1);

namespace App\Services\Requisition;

use App\Enums\Inventory\ProductGrade;
use App\Enums\Purchasing\POStatus;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopOrderRevision;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\PurchaseOrderCreatedNotification;
use App\Services\Pricing\PriceBoardService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class ShopOrderRevisionService
{
    public function __construct(
        private readonly PriceBoardService $priceBoardService,
    ) {}

    /**
     * @param  array<int, array{product: Product, quantity: float}>  $items
     */
    public function createApprovedOrderRevision(
        ShopOrder $order,
        array $items,
        User $requester,
        ?string $reason = null
    ): ?ShopOrderRevision {
        if ($order->isFinanciallyLocked()) {
            throw ValidationException::withMessages([
                'items' => 'This order is linked to a finalized shop invoice. Create an adjustment request instead of changing the original order.',
            ]);
        }

        // $baselineQuantities uses approved_qty (falling back to requested_qty), so
        // old_requested_qty on revision items stores the previously *approved* baseline quantity.
        $baselineQuantities = $order->items()
            ->get()
            ->groupBy(fn (ShopOrderItem $item): string => (string) $item->product_id.'|'.($item->product_grade?->value ?? (string) ($item->product_grade ?? 'A')))
            ->map(fn ($items): float => (float) $items->sum(fn (ShopOrderItem $item): float => (float) ($item->approved_qty ?? $item->requested_qty ?? 0.00)));
        $incomingQuantities = collect($items)
            ->groupBy(fn (array $item): string => (string) $item['product']->id.'|'.(string) ($item['grade'] ?? 'A'))
            ->map(fn ($productItems): float => (float) $productItems->sum(fn (array $item): float => (float) $item['quantity']));

        // Iterate ONLY over products the shop explicitly included in this payload.
        // Products absent from $incomingQuantities are treated as UNCHANGED.
        // This prevents an accidentally incomplete payload from zeroing out entire categories
        // (the Casio/Leaf incident: Leaf was omitted → all Leaf items were silently set to 0).
        $changedProducts = collect($incomingQuantities->keys())
            ->unique()
            ->values()
            ->map(function (string $key) use ($baselineQuantities, $incomingQuantities): ?array {
                [$productIdStr, $grade] = explode('|', $key);
                $productId = (int) $productIdStr;
                $oldQuantity = (float) ($baselineQuantities->get($key) ?? 0.00);
                $newQuantity = (float) ($incomingQuantities->get($key) ?? 0.00);

                if (abs($oldQuantity - $newQuantity) < 0.0001) {
                    return null;
                }

                return [
                    'product_id' => $productId,
                    'product_grade' => $grade,
                    'old_requested_qty' => round($oldQuantity, 2),
                    'new_requested_qty' => round($newQuantity, 2),
                    'delta_qty' => round($newQuantity - $oldQuantity, 2),
                ];
            })
            ->filter()
            ->values();

        if ($changedProducts->isEmpty()) {
            return null;
        }

        if ($this->linkedPurchaseOrdersQuery($order, $changedProducts->pluck('product_id')->unique()->all())->whereHas('goodsReceiveds')->exists()) {
            throw ValidationException::withMessages([
                'items' => 'This order can no longer be updated because goods receipt has already started for its purchase order.',
            ]);
        }

        $order->revisions()
            ->where('status', 'pending')
            ->update(['status' => 'superseded']);

        $revision = $order->revisions()->create([
            'revision_no' => $order->nextRevisionNumber(),
            'status' => 'pending',
            'reason' => $reason !== null && trim($reason) !== '' ? trim($reason) : 'Shop incharge requested quantity changes.',
            'requested_by' => $requester->id,
        ]);

        $revision->items()->createMany($changedProducts->all());

        $order->update([
            'state' => 'update_requested',
            'update_reason' => $revision->reason,
            'latest_revision_no' => $revision->revision_no,
            'has_pending_revision' => true,
            'submitted_at' => now(),
        ]);

        return $revision->load(['items.product', 'requestedBy']);
    }

    /**
     * @param  array<int|string, mixed>  $shopQuantities
     * @param  array<int|string, mixed>  $fulfillmentTypes
     * @param  array<int|string, mixed>  $suppliers
     */
    public function applyPendingRevision(
        ShopOrder $order,
        User $reviewer,
        array $shopQuantities = [],
        array $fulfillmentTypes = [],
        array $suppliers = [],
        ?string $managerNote = null
    ): ?ShopOrderRevision {
        /** @var ShopOrderRevision|null $revision */
        $revision = $order->latestPendingRevision()
            ->with(['items.product', 'shopOrder.items'])
            ->first();

        if (! $revision) {
            return null;
        }

        if ($order->isFinanciallyLocked()) {
            $revision->update([
                'status' => 'blocked',
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'manager_note' => $managerNote,
            ]);

            $order->update([
                'state' => 'approved',
                'update_reason' => null,
                'has_pending_revision' => false,
                'manager_note' => $managerNote,
            ]);

            return $revision->fresh(['items.product', 'shopOrder']);
        }

        $changedProductIds = $revision->items->pluck('product_id')->all();

        if ($this->linkedPurchaseOrdersQuery($order, $changedProductIds)->whereHas('goodsReceiveds')->exists()) {
            $revision->update([
                'status' => 'blocked',
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'manager_note' => $managerNote,
            ]);

            $order->update([
                'state' => 'approved',
                'update_reason' => null,
                'has_pending_revision' => false,
                'manager_note' => $managerNote,
            ]);

            return $revision->fresh(['items.product', 'shopOrder']);
        }

        $existingItems = $order->items()->with('product')->get()->groupBy(
            fn (ShopOrderItem $item): string => (string) $item->product_id.'|'.($item->product_grade?->value ?? (string) ($item->product_grade ?? 'A'))
        );
        $wasApplied = false;

        foreach ($revision->items as $revisionItem) {
            $productId = (int) $revisionItem->product_id;
            $grade = (string) ($revisionItem->product_grade ?? 'A');
            $key = $productId.'|'.$grade;

            $finalQuantity = array_key_exists($key, $shopQuantities)
                ? (float) $shopQuantities[$key]
                : (array_key_exists($productId, $shopQuantities)
                    ? (float) $shopQuantities[$productId]
                    : (float) $revisionItem->new_requested_qty);
            $finalQuantity = round(max(0.0, $finalQuantity), 2);

            $existingProductItems = $existingItems->get($key, collect());
            /** @var ShopOrderItem|null $existingItem */
            $existingItem = $existingProductItems->first();
            $fulfillmentType = (string) ($fulfillmentTypes[$key] ?? $fulfillmentTypes[$productId] ?? $existingItem?->fulfillment_type ?? 'warehouse');
            $product = $revisionItem->product ?? Product::findOrFail($productId);

            if ($finalQuantity > 0) {
                $payload = $this->lockedPricePayload($order, $product, $finalQuantity, $grade);

                if ($existingItem) {
                    // Update approved_qty to the new effective quantity.
                    // Do NOT touch requested_qty — it records the shop's original request.
                    $existingItem->update([
                        'approved_qty' => $finalQuantity,
                        'unit' => $product->unit,
                        'fulfillment_type' => $fulfillmentType,
                        ...$payload,
                    ]);
                    // Remove genuine duplicate rows for the same product and grade (not the baseline).
                    $extraItemIds = $existingProductItems->skip(1)->pluck('id')->all();
                    if ($extraItemIds !== []) {
                        $order->items()->whereIn('id', $extraItemIds)->get()->each->delete();
                    }
                } else {
                    // New product-grade added via late revision — create the item.
                    $existingItem = $order->items()->create([
                        'product_id' => $product->id,
                        'product_grade' => $grade,
                        'requested_qty' => $finalQuantity,
                        'approved_qty' => $finalQuantity,
                        'unit' => $product->unit,
                        'requested_unit' => $product->unit,
                        'requested_unit_label' => strtoupper((string) $product->unit),
                        'requested_unit_quantity' => $finalQuantity,
                        'requested_unit_conversion_to_base' => 1,
                        'fulfillment_type' => $fulfillmentType,
                        ...$payload,
                    ]);
                }
            } elseif ($existingItem) {
                // Explicit approved removal — zero out the effective approved quantity.
                // NEVER delete the baseline row: it must remain for audit history,
                // and downstream modules (purchaser demand, loadout, invoice) read approved_qty.
                $existingItem->update(['approved_qty' => 0.0]);
                // Remove genuine duplicate rows for this product and grade only.
                $extraItemIds = $existingProductItems->skip(1)->pluck('id')->all();
                if ($extraItemIds !== []) {
                    $order->items()->whereIn('id', $extraItemIds)->get()->each->delete();
                }
            }

            if (abs((float) $revisionItem->old_requested_qty - $finalQuantity) > 0.0001) {
                $wasApplied = true;
            }

            $revisionItem->update([
                'final_approved_qty' => $finalQuantity,
            ]);
        }

        $order->update([
            'state' => 'approved',
            'update_reason' => null,
            'has_pending_revision' => false,
            'manager_note' => $managerNote,
        ]);

        $revision->update([
            'status' => $wasApplied ? 'applied' : 'rejected',
            'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(),
            'manager_note' => $managerNote,
        ]);

        if ($this->linkedPurchaseOrdersQuery($order, $changedProductIds)->exists()) {
            $this->syncChangedProductsToPurchaseOrders($order, $changedProductIds, $fulfillmentTypes, $suppliers, $reviewer);
        }

        return $revision->fresh(['items.product', 'shopOrder']);
    }

    /**
     * @param  array<int>  $productIds
     * @param  array<int|string, mixed>  $fulfillmentTypes
     * @param  array<int|string, mixed>  $suppliers
     */
    public function syncChangedProductsToPurchaseOrders(
        ShopOrder $order,
        array $productIds,
        array $fulfillmentTypes,
        array $suppliers,
        User $reviewer
    ): void {
        foreach (array_unique($productIds) as $productId) {
            $this->syncSingleProductToPurchaseOrders($order, (int) $productId, $fulfillmentTypes, $suppliers, $reviewer);
        }

        $this->deleteEmptyGeneratedPurchaseOrders($order);
    }

    /**
     * @param  array<int|string, mixed>  $fulfillmentTypes
     * @param  array<int|string, mixed>  $suppliers
     */
    private function syncSingleProductToPurchaseOrders(
        ShopOrder $order,
        int $productId,
        array $fulfillmentTypes,
        array $suppliers,
        User $reviewer
    ): void {
        $linkedGeneratedPos = $this->linkedPurchaseOrdersQuery($order, [$productId])->get();
        $existingPoItem = PurchaseOrderItem::query()
            ->where('product_id', $productId)
            ->whereHas('purchaseOrder', function (Builder $query) use ($order): void {
                $query->whereDate('order_date', $order->business_date)
                    ->where(function (Builder $subQuery): void {
                        $subQuery->where('notes', 'Auto-generated from Approved Requisitions Board')
                            ->orWhere('notes', 'Auto-generated from Requisitions System');
                    });
            })
            ->with('purchaseOrder')
            ->latest('id')
            ->first();

        PurchaseOrderItem::query()
            ->where('product_id', $productId)
            ->whereHas('purchaseOrder', function (Builder $query) use ($order): void {
                $query->whereDate('order_date', $order->business_date)
                    ->where(function (Builder $subQuery): void {
                        $subQuery->where('notes', 'Auto-generated from Approved Requisitions Board')
                            ->orWhere('notes', 'Auto-generated from Requisitions System');
                    });
            })
            ->delete();

        $finalQuantity = (float) ShopOrderItem::query()
            ->where('product_id', $productId)
            ->whereHas('order', function (Builder $query) use ($order): void {
                $query->whereDate('business_date', $order->business_date)
                    ->where('state', 'approved');
            })
            ->sum('approved_qty');

        if ($finalQuantity <= 0.0) {
            return;
        }

        $supplierId = isset($suppliers[$productId]) && (int) $suppliers[$productId] > 0
            ? (int) $suppliers[$productId]
            : ($existingPoItem?->purchaseOrder?->supplier_id ?? null);

        if (! $supplierId) {
            $supplierId = Supplier::defaultPurchase()->value('id');
        }

        if (! $supplierId) {
            $supplierId = PurchaseOrderItem::query()
                ->where('product_id', $productId)
                ->with('purchaseOrder')
                ->latest('id')
                ->get()
                ->first(fn (PurchaseOrderItem $item) => $item->purchaseOrder !== null)
                ?->purchaseOrder
                ?->supplier_id;
        }

        if (! $supplierId) {
            $supplierId = Supplier::query()->where('category', 'own_purchase')->value('id') ?? Supplier::query()->value('id');
        }

        $fulfillmentType = (string) ($fulfillmentTypes[$productId]
            ?? ShopOrderItem::query()
                ->where('product_id', $productId)
                ->whereHas('order', function (Builder $query) use ($order): void {
                    $query->whereDate('business_date', $order->business_date)
                        ->where('state', 'approved');
                })
                ->value('fulfillment_type')
            ?? $existingPoItem?->purchaseOrder?->fulfillment_type
            ?? 'warehouse');

        /** @var PurchaseOrder|null $purchaseOrder */
        $purchaseOrder = PurchaseOrder::query()
            ->whereDate('order_date', $order->business_date)
            ->where('supplier_id', $supplierId)
            ->where('fulfillment_type', $fulfillmentType)
            ->first();

        $createdPurchaseOrder = false;
        if (! $purchaseOrder) {
            $purchaseOrder = PurchaseOrder::create([
                'supplier_id' => $supplierId,
                'po_number' => $this->generatePurchaseOrderNumber($order),
                'status' => POStatus::Approved,
                'order_date' => $order->business_date,
                'created_by' => $reviewer->id,
                'fulfillment_type' => $fulfillmentType,
                'notes' => 'Auto-generated from Requisitions System',
            ]);
            $createdPurchaseOrder = true;
        }

        $lastPrice = PurchaseOrderItem::query()
            ->where('product_id', $productId)
            ->latest('id')
            ->value('unit_price') ?? 1.00;

        $purchaseOrder->items()->create([
            'product_id' => $productId,
            'quantity' => round($finalQuantity, 2),
            'unit_price' => $lastPrice,
        ]);

        if ($createdPurchaseOrder) {
            $this->notifyPurchaseManagers(new PurchaseOrderCreatedNotification($purchaseOrder));
        }
    }

    /**
     * @param  array<int>  $productIds
     * @return Builder<PurchaseOrder>
     */
    public function linkedPurchaseOrdersQuery(ShopOrder $order, array $productIds): Builder
    {
        return PurchaseOrder::query()
            ->whereDate('order_date', $order->business_date)
            ->where(function (Builder $query): void {
                $query->where('notes', 'Auto-generated from Approved Requisitions Board')
                    ->orWhere('notes', 'Auto-generated from Requisitions System');
            })
            ->whereHas('items', function (Builder $query) use ($productIds): void {
                $query->whereIn('product_id', $productIds);
            });
    }

    public function notifyPurchaseManagers(object $notification): void
    {
        User::query()
            ->role('purchase')
            ->get()
            ->each(fn (User $user): User => tap($user)->notify($notification));
    }

    private function deleteEmptyGeneratedPurchaseOrders(ShopOrder $order): void
    {
        PurchaseOrder::query()
            ->whereDate('order_date', $order->business_date)
            ->where(function (Builder $query): void {
                $query->where('notes', 'Auto-generated from Approved Requisitions Board')
                    ->orWhere('notes', 'Auto-generated from Requisitions System');
            })
            ->get()
            ->each(function (PurchaseOrder $purchaseOrder): void {
                if (! $purchaseOrder->items()->exists() && ! $purchaseOrder->goodsReceiveds()->exists()) {
                    $purchaseOrder->forceDelete();
                }
            });
    }

    private function generatePurchaseOrderNumber(ShopOrder $order): string
    {
        $dateString = $order->business_date->format('Ymd');

        do {
            $suffix = strtoupper(bin2hex(random_bytes(2)));
            $poNumber = "PO-{$dateString}-{$suffix}";
        } while (PurchaseOrder::where('po_number', $poNumber)->exists());

        return $poNumber;
    }

    /**
     * @return array<string, mixed>
     */
    private function lockedPricePayload(ShopOrder $order, Product $product, float $quantity, ProductGrade|string $grade = ProductGrade::GradeA): array
    {
        $resolvedGrade = is_string($grade)
            ? (ProductGrade::tryFrom($grade) ?? ProductGrade::GradeA)
            : $grade;

        $price = $this->priceBoardService->sellingPriceFor($product, $order->shop, $resolvedGrade);
        $sellingPrice = (float) ($price['price'] ?? 0.0);
        $hasResolvedPrice = $sellingPrice > 0.0;

        return [
            'product_grade' => $resolvedGrade->value,
            'locked_price_group_id' => $price['group']->id,
            'locked_selling_price' => $hasResolvedPrice ? $sellingPrice : 0.0,
            'locked_price_source' => $hasResolvedPrice ? (string) ($price['source'] ?? 'margin') : 'unresolved',
            'line_total' => $hasResolvedPrice ? round($quantity * $sellingPrice, 2) : 0.0,
        ];
    }
}
