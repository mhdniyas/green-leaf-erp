<?php

declare(strict_types=1);

namespace App\Repositories\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Models\Product;
use App\Models\ShopOrderItem;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\WarehouseCreditNoteItem;
use App\Models\WarehouseCreditNoteItemMovement;
use App\Models\WastageEntry;
use App\Repositories\BaseRepository;
use App\Services\Inventory\StockAllocationHistory;
use App\Services\Purchasing\PurchaserReadCacheService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class StockMovementRepository extends BaseRepository
{
    protected function getModel(): string
    {
        return StockMovement::class;
    }

    public function paginateFiltered(int $perPage = 15, ?int $productId = null): LengthAwarePaginator
    {
        return $this->query()
            ->with(['product', 'batch', 'createdBy'])
            ->when($productId, fn ($q) => $q->where('product_id', $productId))
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Get current stock levels grouped by product_id and grade.
     * Uses toBase() so results are plain stdClass objects — prevents the
     * Eloquent 'grade' enum cast from being applied, keeping grade as a
     * raw string value safe for array-key lookup.
     */
    /** @param array<int, int>|null $categoryIds */
    /** @param array<int, int>|null $productIds */
    public function currentStockByProductAndGrade(?string $date = null, ?int $warehouseId = null, ?array $categoryIds = null, string $search = '', ?int $productId = null, ?array $productIds = null): Collection
    {
        $positiveMovementTypes = [
            StockMovementType::In->value,
            StockMovementType::SaleReversal->value,
        ];
        $negativeMovementTypes = [
            StockMovementType::Out->value,
            StockMovementType::Wastage->value,
            StockMovementType::Sale->value,
            StockMovementType::Adjustment->value,
        ];

        $targetDate = $date ? Carbon::parse($date)->toDateString() : null;
        $targetEndOfDay = $date ? Carbon::parse($date)->endOfDay() : null;

        $productMap = $this->getProductMetadataMap();
        $hasProductFilter = $productId !== null || $productIds !== null || $categoryIds !== null || $search !== '';
        $scopedProductIds = null;

        if ($hasProductFilter) {
            $searchLower = $search !== '' ? mb_strtolower($search) : '';
            $scopedProductIds = [];

            foreach ($productMap as $id => $meta) {
                if ($productId !== null && $id !== $productId) {
                    continue;
                }
                if ($productIds !== null && ! in_array($id, $productIds, true)) {
                    continue;
                }
                if ($categoryIds !== null && ! in_array((int) ($meta['category_id'] ?? 0), $categoryIds, true)) {
                    continue;
                }
                if ($searchLower !== '') {
                    $haystack = mb_strtolower(
                        ($meta['product_name'] ?? '').' '.($meta['product_sku'] ?? '').' '.($meta['category_name'] ?? '')
                    );
                    if (! str_contains($haystack, $searchLower)) {
                        continue;
                    }
                }
                $scopedProductIds[] = $id;
            }

            if ($scopedProductIds === []) {
                return collect();
            }
        }

        // Fetch latest authoritative stock adjustments on or before the queried date
        $adjustments = StockAdjustment::query()
            ->when($scopedProductIds !== null, fn ($q) => $q->whereIn('product_id', $scopedProductIds))
            ->when($warehouseId !== null, fn ($q) => $q->where(fn ($sub) => $sub->where('warehouse_id', $warehouseId)->orWhereNull('warehouse_id')))
            ->when($targetDate, fn ($q) => $q->where('business_date', '<', Carbon::parse($targetDate)->addDay()->toDateString()))
            ->when($targetEndOfDay, fn ($q) => $q->where('created_at', '<=', $targetEndOfDay))
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->toBase()
            ->get(['id', 'product_id', 'warehouse_id', 'grade', 'counted_qty', 'business_date', 'created_at', 'movement_cutoff_id']);

        $latestAdjustments = collect();
        foreach ($adjustments->groupBy('product_id') as $pAdjustments) {
            foreach ($pAdjustments->groupBy(fn ($a) => ProductGrade::tryResolve($a->grade)?->value ?? $a->grade ?? 'all') as $gradeAdjustments) {
                if ($warehouseId !== null) {
                    $whAdj = $gradeAdjustments->first(fn ($a) => (int) $a->warehouse_id === $warehouseId)
                        ?? $gradeAdjustments->first(fn ($a) => $a->warehouse_id === null);
                    if ($whAdj) {
                        $latestAdjustments->push($whAdj);
                    }
                } else {
                    $hasWarehouseSpecific = $gradeAdjustments->contains(fn ($a) => $a->warehouse_id !== null);
                    if ($hasWarehouseSpecific) {
                        foreach ($gradeAdjustments->whereNotNull('warehouse_id')->groupBy('warehouse_id') as $wAdjustments) {
                            $latestAdjustments->push($wAdjustments->first());
                        }
                    } else {
                        $latestAdjustments->push($gradeAdjustments->first());
                    }
                }
            }
        }

        $adjustmentsByProduct = [];
        foreach ($latestAdjustments as $adj) {
            $adjGrade = ProductGrade::tryResolve($adj->grade)?->value ?? $adj->grade;
            $adjustmentsByProduct[(int) $adj->product_id][] = (object) [
                'id' => (int) $adj->id,
                'product_id' => (int) $adj->product_id,
                'warehouse_id' => $adj->warehouse_id !== null ? (int) $adj->warehouse_id : null,
                'grade' => $adjGrade,
                'counted_qty' => (float) $adj->counted_qty,
                'created_at' => (string) $adj->created_at,
                'movement_cutoff_id' => $adj->movement_cutoff_id !== null ? (int) $adj->movement_cutoff_id : null,
            ];
        }

        // 1. Aggregate post-adjustment stock_movements using (product_id, created_at) index
        // Pure dated ledger: no dependence on live stock_batches.status, total_kg, warehouse_receive_pending, or deleted_at.
        $cutoffProducts = [];
        $uncoveredProductIds = [];
        $allTargetProductIds = $scopedProductIds ?? array_keys($productMap);

        foreach ($allTargetProductIds as $pid) {
            $pAdjs = $adjustmentsByProduct[$pid] ?? [];
            if (collect($pAdjs)->contains(fn (object $adjustment): bool => $adjustment->movement_cutoff_id !== null)) {
                $uncoveredProductIds[] = $pid;

                continue;
            }

            $fullCoverageCutoff = null;

            foreach ($pAdjs as $adj) {
                if ($adj->grade === null && ($warehouseId !== null || $adj->warehouse_id === null)) {
                    if ($fullCoverageCutoff === null || $adj->created_at > $fullCoverageCutoff) {
                        $fullCoverageCutoff = $adj->created_at;
                    }
                }
            }

            if ($fullCoverageCutoff !== null) {
                $cutoffProducts[$pid] = $fullCoverageCutoff;
            } else {
                $uncoveredProductIds[] = $pid;
            }
        }

        // Identify any grade/warehouse-specific adjustments newer than the product's min_created_at
        $extraCutoffsByProduct = [];
        foreach ($cutoffProducts as $pid => $minAt) {
            foreach ($adjustmentsByProduct[$pid] ?? [] as $adj) {
                if ($adj->created_at > $minAt) {
                    $extraCutoffsByProduct[$pid][] = $adj;
                }
            }
        }

        $movementsAggRows = collect();

        $runMovementsQuery = function ($baseQuery) use (
            $positiveMovementTypes,
            $negativeMovementTypes,
            $targetEndOfDay,
            $warehouseId
        ): Collection {
            return $baseQuery
                ->leftJoin('stock_batches', 'stock_movements.batch_id', '=', 'stock_batches.id')
                ->where(function ($q) use ($targetEndOfDay): void {
                    $q->whereNull('stock_batches.id')
                        ->orWhere(function ($confirmed) use ($targetEndOfDay): void {
                            $confirmed->where('stock_batches.warehouse_receive_pending', 0)
                                ->when($targetEndOfDay, function ($dt) use ($targetEndOfDay): void {
                                    $dt->where(function ($inner) use ($targetEndOfDay): void {
                                        $inner->whereNull('stock_batches.warehouse_confirmed_at')
                                            ->orWhere('stock_batches.warehouse_confirmed_at', '<=', $targetEndOfDay);
                                    });
                                });
                        });
                })
                ->when($targetEndOfDay, fn ($q) => $q->where('stock_movements.created_at', '<=', $targetEndOfDay))
                ->when($warehouseId, fn ($q) => $q->where('stock_movements.warehouse_id', $warehouseId))
                ->selectRaw(
                    'stock_movements.product_id, stock_movements.grade, '.
                    'SUM(CASE '.
                    'WHEN stock_movements.type IN (?, ?) THEN stock_movements.quantity '.
                    'WHEN stock_movements.type IN (?, ?, ?, ?) THEN -stock_movements.quantity '.
                    'ELSE 0 END) as current_stock',
                    [
                        $positiveMovementTypes[0],
                        $positiveMovementTypes[1],
                        $negativeMovementTypes[0],
                        $negativeMovementTypes[1],
                        $negativeMovementTypes[2],
                        $negativeMovementTypes[3],
                    ]
                )
                ->groupBy('stock_movements.product_id', 'stock_movements.grade')
                ->get();
        };

        // 2a. Covered products: INNER JOIN derived cutoff table in chunks of 250 (SQLite compound select safe)
        if ($cutoffProducts !== []) {
            foreach (array_chunk($cutoffProducts, 250, true) as $chunk) {
                $parts = [];
                $bindings = [];
                foreach ($chunk as $pid => $minAt) {
                    $parts[] = 'SELECT ? AS pid, ? AS min_at';
                    $bindings[] = $pid;
                    $bindings[] = $minAt;
                }
                $derivedSql = '('.implode(' UNION ALL ', $parts).') as adj_cut';

                $q = DB::table('stock_movements')
                    ->join(DB::raw($derivedSql), function ($join): void {
                        $join->on('stock_movements.product_id', '=', 'adj_cut.pid')
                            ->on('stock_movements.created_at', '>', 'adj_cut.min_at');
                    })
                    ->addBinding($bindings, 'join');

                if ($extraCutoffsByProduct !== []) {
                    $q->where(function ($outer) use ($chunk, $extraCutoffsByProduct): void {
                        foreach (array_keys($chunk) as $pid) {
                            foreach ($extraCutoffsByProduct[$pid] ?? [] as $adj) {
                                $outer->where(function ($sub) use ($adj): void {
                                    $sub->where('stock_movements.product_id', '!=', $adj->product_id)
                                        ->when($adj->warehouse_id !== null, fn ($w) => $w->orWhere('stock_movements.warehouse_id', '!=', $adj->warehouse_id))
                                        ->when($adj->grade !== null, fn ($g) => $g->orWhere('stock_movements.grade', '!=', $adj->grade))
                                        ->orWhere(fn (Builder $after) => $this->whereAfterAdjustment($after, $adj));
                                });
                            }
                        }
                    });
                }

                $movementsAggRows = $movementsAggRows->concat($runMovementsQuery($q));
            }
        }

        // 2b. Uncovered products (no grade=null adjustment covering all warehouses)
        // Bound grade and warehouse cutoff predicates per query for SQLite expression depth.
        foreach (array_chunk($uncoveredProductIds, 25) as $productChunk) {
            $q = DB::table('stock_movements')
                ->whereIn('stock_movements.product_id', $productChunk);

            $uncoveredAdjs = [];
            foreach ($productChunk as $pid) {
                foreach ($adjustmentsByProduct[$pid] ?? [] as $adj) {
                    $uncoveredAdjs[] = $adj;
                }
            }

            if ($uncoveredAdjs !== []) {
                $q->where(function ($outer) use ($uncoveredAdjs): void {
                    foreach ($uncoveredAdjs as $adj) {
                        $outer->where(function ($sub) use ($adj): void {
                            $sub->where('stock_movements.product_id', '!=', $adj->product_id)
                                ->when($adj->warehouse_id !== null, fn ($w) => $w->orWhere('stock_movements.warehouse_id', '!=', $adj->warehouse_id))
                                ->when($adj->grade !== null, fn ($g) => $g->orWhere('stock_movements.grade', '!=', $adj->grade))
                                ->orWhere(fn (Builder $after) => $this->whereAfterAdjustment($after, $adj));
                        });
                    }
                });
            }

            $movementsAggRows = $movementsAggRows->concat($runMovementsQuery($q));
        }

        // 2c. Subtract any movements whose notes contain '#{adj->id}' (tiny set, <= ~300 rows)
        if ($adjustmentsByProduct !== []) {
            $notedMovements = DB::table('stock_movements')
                ->leftJoin('stock_batches', 'stock_movements.batch_id', '=', 'stock_batches.id')
                ->where('stock_movements.notes', 'like', '%#%')
                ->when($scopedProductIds !== null, fn ($q) => $q->whereIn('stock_movements.product_id', $scopedProductIds))
                ->when($targetEndOfDay, fn ($q) => $q->where('stock_movements.created_at', '<=', $targetEndOfDay))
                ->when($warehouseId, fn ($q) => $q->where('stock_movements.warehouse_id', $warehouseId))
                ->where(function ($q) use ($targetEndOfDay): void {
                    $q->whereNull('stock_batches.id')
                        ->orWhere(function ($confirmed) use ($targetEndOfDay): void {
                            $confirmed->where('stock_batches.warehouse_receive_pending', 0)
                                ->when($targetEndOfDay, function ($dt) use ($targetEndOfDay): void {
                                    $dt->where(function ($inner) use ($targetEndOfDay): void {
                                        $inner->whereNull('stock_batches.warehouse_confirmed_at')
                                            ->orWhere('stock_batches.warehouse_confirmed_at', '<=', $targetEndOfDay);
                                    });
                                });
                        });
                })
                ->get([
                    'stock_movements.id',
                    'stock_movements.product_id',
                    'stock_movements.warehouse_id',
                    'stock_movements.grade',
                    'stock_movements.type',
                    'stock_movements.quantity',
                    'stock_movements.created_at',
                    'stock_movements.notes',
                ]);

            $noteAdjustments = [];
            foreach ($notedMovements as $nm) {
                $pAdjs = $adjustmentsByProduct[(int) $nm->product_id] ?? null;
                if ($pAdjs === null) {
                    continue;
                }
                $passesAllCutoffs = true;
                $matchesNote = false;
                foreach ($pAdjs as $adj) {
                    if ($adj->warehouse_id !== null && (int) $nm->warehouse_id !== $adj->warehouse_id) {
                        continue;
                    }
                    if ($adj->grade !== null && (string) $nm->grade !== $adj->grade) {
                        continue;
                    }
                    $beforeCutoff = (string) $nm->created_at < $adj->created_at
                        || ((string) $nm->created_at === $adj->created_at
                            && ($adj->movement_cutoff_id === null || (int) $nm->id <= $adj->movement_cutoff_id));
                    if ($beforeCutoff) {
                        $passesAllCutoffs = false;
                        break;
                    }
                    if (str_contains((string) $nm->notes, '#'.$adj->id)) {
                        $matchesNote = true;
                    }
                }
                if ($passesAllCutoffs && $matchesNote) {
                    $delta = in_array($nm->type, $positiveMovementTypes, true)
                        ? (float) $nm->quantity
                        : -(float) $nm->quantity;
                    $key = $nm->product_id.'|'.$nm->grade;
                    $noteAdjustments[$key] = ($noteAdjustments[$key] ?? 0.0) - $delta;
                }
            }

            if ($noteAdjustments !== []) {
                foreach ($movementsAggRows as $row) {
                    $key = $row->product_id.'|'.$row->grade;
                    if (isset($noteAdjustments[$key])) {
                        $row->current_stock = (float) $row->current_stock + $noteAdjustments[$key];
                    }
                }
            }
        }

        $movementsStock = $movementsAggRows
            ->filter(fn ($row): bool => abs((float) $row->current_stock) > 0.0001 && isset($productMap[(int) $row->product_id]))
            ->map(function ($row) use ($productMap): object {
                $meta = $productMap[(int) $row->product_id];

                return (object) [
                    'product_id' => (int) $row->product_id,
                    'product_route_key' => $meta['product_route_key'],
                    'product_name' => $meta['product_name'],
                    'product_sku' => $meta['product_sku'],
                    'product_unit' => $meta['product_unit'],
                    'product_image' => $meta['product_image'],
                    'category_name' => $meta['category_name'] ?? 'Other',
                    'buffer_qty' => $meta['buffer_qty'],
                    'carryover_enabled' => $meta['carryover_enabled'],
                    'grade' => $row->grade,
                    'current_stock' => (float) $row->current_stock,
                ];
            })
            ->values();

        // 3. Build baseline rows from authoritative adjustments
        $baselineRows = [];
        foreach ($latestAdjustments as $adj) {
            $meta = $productMap[(int) $adj->product_id] ?? null;
            if ($meta === null) {
                continue;
            }

            $baselineRows[] = (object) [
                'product_id' => (int) $adj->product_id,
                'product_route_key' => $meta['product_route_key'],
                'product_name' => $meta['product_name'],
                'product_sku' => $meta['product_sku'],
                'product_unit' => $meta['product_unit'],
                'product_image' => $meta['product_image'],
                'category_name' => $meta['category_name'] ?? 'Other',
                'buffer_qty' => $meta['buffer_qty'],
                'carryover_enabled' => $meta['carryover_enabled'],
                'grade' => ProductGrade::tryResolve($adj->grade)?->value ?? $adj->grade ?? ProductGrade::GradeA->value,
                'current_stock' => (float) $adj->counted_qty,
            ];
        }
        $baselineCollection = collect($baselineRows);

        // 4. Fallback for un-backfilled / factory-created Pending batches that have no IN movement yet
        $legacyPendingRows = DB::table('stock_batches')
            ->where('status', BatchStatus::Pending->value)
            ->where('warehouse_receive_pending', false)
            ->whereNull('deleted_at')
            ->when($scopedProductIds !== null, fn ($q) => $q->whereIn('product_id', $scopedProductIds))
            ->when($targetEndOfDay, fn ($q) => $q->where('received_at', '<=', $targetEndOfDay))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->whereNotExists(function ($sub): void {
                $sub->select(DB::raw(1))
                    ->from('stock_movements')
                    ->whereColumn('stock_movements.batch_id', 'stock_batches.id')
                    ->where('stock_movements.type', StockMovementType::In->value);
            })
            ->get(['id', 'product_id', 'total_kg', 'warehouse_id', 'purchase_grade', 'created_at']);

        $legacyPendingCollection = collect();
        if ($legacyPendingRows->isNotEmpty()) {
            $legacyBatchIds = $legacyPendingRows->pluck('id');
            $wastageEntries = WastageEntry::query()
                ->whereIn('batch_id', $legacyBatchIds)
                ->when($targetEndOfDay, fn ($q) => $q->where('created_at', '<=', $targetEndOfDay))
                ->when($targetDate, fn ($q) => $q->whereDate('wastage_date', '<=', $targetDate))
                ->whereNotIn('id', WarehouseCreditNoteItem::query()->whereNotNull('wastage_entry_id')->select('wastage_entry_id'))
                ->selectRaw('batch_id, SUM(quantity) as quantity')
                ->groupBy('batch_id')->pluck('quantity', 'batch_id');
            $postedWastage = StockMovement::query()
                ->whereIn('batch_id', $legacyBatchIds)
                ->where('type', StockMovementType::Wastage->value)
                ->when($targetEndOfDay, fn ($q) => $q->where('created_at', '<=', $targetEndOfDay))
                ->whereNotIn('id', WarehouseCreditNoteItemMovement::query()->whereNotNull('stock_movement_id')->select('stock_movement_id'))
                ->selectRaw('batch_id, SUM(quantity) as quantity')
                ->groupBy('batch_id')->pluck('quantity', 'batch_id');

            $legacyItems = [];
            foreach ($legacyPendingRows as $batch) {
                $meta = $productMap[(int) $batch->product_id] ?? null;
                if ($meta === null || (float) $batch->total_kg <= 0.0001) {
                    continue;
                }
                $superseded = false;
                foreach ($adjustmentsByProduct[(int) $batch->product_id] ?? [] as $adj) {
                    if ($adj->warehouse_id !== null && (int) $batch->warehouse_id !== $adj->warehouse_id) {
                        continue;
                    }
                    if ((string) $batch->created_at <= $adj->created_at) {
                        $superseded = true;
                        break;
                    }
                }
                if ($superseded) {
                    continue;
                }
                $batchGrade = ($batch->purchase_grade === null || trim((string) $batch->purchase_grade) === '')
                    ? ProductGrade::Unsorted->value
                    : (ProductGrade::tryResolve((string) $batch->purchase_grade)?->value ?? trim((string) $batch->purchase_grade));
                $legacyItems[] = (object) [
                    'product_id' => (int) $batch->product_id,
                    'product_route_key' => $meta['product_route_key'],
                    'product_name' => $meta['product_name'],
                    'product_sku' => $meta['product_sku'],
                    'product_unit' => $meta['product_unit'],
                    'product_image' => $meta['product_image'],
                    'category_name' => $meta['category_name'] ?? 'Other',
                    'buffer_qty' => $meta['buffer_qty'],
                    'carryover_enabled' => $meta['carryover_enabled'],
                    'grade' => $batchGrade,
                    'current_stock' => (float) $batch->total_kg - max(0.0,
                        (float) ($wastageEntries[$batch->id] ?? 0) - (float) ($postedWastage[$batch->id] ?? 0)),
                ];
            }
            $legacyPendingCollection = collect($legacyItems);
        }

        // 5. Merge movements, legacy pending fallback, and baseline rows, grouped by product_id and grade
        $merged = $movementsStock->concat($legacyPendingCollection)->concat($baselineCollection);

        $grouped = $merged->groupBy(fn ($item) => $item->product_id.'|'.(ProductGrade::tryResolve($item->grade)?->value ?? $item->grade))->map(function ($items) {
            $first = clone $items->first();
            $first->grade = ProductGrade::tryResolve($first->grade)?->value ?? $first->grade;
            $first->current_stock = round((float) $items->sum('current_stock'), 3);

            return $first;
        });

        // 5. Reconstruct dated order allocations for Unsorted stock that had not yet been loaded (OUT) as of $targetEndOfDay
        $unsortedProductIds = $grouped
            ->filter(fn ($item): bool => $item->grade === ProductGrade::Unsorted->value && (float) $item->current_stock > 0.0001)
            ->pluck('product_id')
            ->unique()
            ->values();

        if ($unsortedProductIds->isNotEmpty()) {
            $allocDate = $targetDate ?? now()->toDateString();
            $allocatedByProduct = ShopOrderItem::query()
                ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_items.shop_order_id')
                ->when($warehouseId !== null, function ($q) use ($warehouseId): void {
                    $q->join('products', 'products.id', '=', 'shop_order_items.product_id')
                        ->where(fn ($w) => $w->where('products.default_warehouse_id', $warehouseId)->orWhereNull('products.default_warehouse_id'));
                })
                ->whereIn('shop_order_items.product_id', $unsortedProductIds)
                ->whereNotExists(function ($sub): void {
                    $sub->selectRaw('1')->from('stock_allocation_history')
                        ->whereColumn('stock_allocation_history.shop_order_item_id', 'shop_order_items.id');
                })
                ->whereDate('shop_orders.business_date', $allocDate)
                ->where('shop_orders.state', 'approved')
                ->whereIn('shop_order_items.sorting_status', ['allocated', 'loaded'])
                ->when($targetEndOfDay, fn ($q) => $q->where('shop_order_items.created_at', '<=', $targetEndOfDay))
                ->whereNotExists(function ($sub) use ($targetEndOfDay): void {
                    $sub->select(DB::raw(1))
                        ->from('stock_movements')
                        ->whereColumn('stock_movements.shop_order_item_id', 'shop_order_items.id')
                        ->where('stock_movements.type', StockMovementType::Out->value)
                        ->when($targetEndOfDay, fn ($q) => $q->where('stock_movements.created_at', '<=', $targetEndOfDay));
                })
                ->selectRaw('shop_order_items.product_id, SUM(shop_order_items.approved_qty) as approved_qty')
                ->groupBy('shop_order_items.product_id')
                ->pluck('approved_qty', 'shop_order_items.product_id');

            foreach (app(StockAllocationHistory::class)->quantities($unsortedProductIds, $allocDate, $targetEndOfDay, $warehouseId) as $id => $quantity) {
                $allocatedByProduct[$id] = (float) ($allocatedByProduct[$id] ?? 0.0) + $quantity;
            }

            if ($allocatedByProduct->isNotEmpty()) {
                $grouped = $grouped->map(function ($item) use ($allocatedByProduct) {
                    if ($item->grade === ProductGrade::Unsorted->value) {
                        $allocQty = (float) ($allocatedByProduct[$item->product_id] ?? 0.0);
                        if ($allocQty > 0.0001 && (float) $item->current_stock > 0.0001) {
                            $deduct = min((float) $item->current_stock, $allocQty);
                            $item->current_stock = round((float) $item->current_stock - $deduct, 3);
                        }
                    }

                    return $item;
                });
            }
        }

        $grouped = $grouped->filter(fn ($item) => abs((float) $item->current_stock) > 0.0001)->values();

        return $grouped->sortBy(
            fn ($item): string => Product::sortableSku((string) ($item->product_sku ?? ''))
        );
    }

    private function whereAfterAdjustment(Builder $query, object $adjustment): void
    {
        $query->where('stock_movements.created_at', '>', $adjustment->created_at);
        if ($adjustment->movement_cutoff_id !== null) {
            $query->orWhere(fn (Builder $sameSecond) => $sameSecond
                ->where('stock_movements.created_at', $adjustment->created_at)
                ->where('stock_movements.id', '>', $adjustment->movement_cutoff_id));
        }
    }

    /**
     * Load product metadata indexed by product_id, cached under the 'products' scope.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getProductMetadataMap(): array
    {
        return app(PurchaserReadCacheService::class)->remember(
            scopes: ['products'],
            dataset: 'inventory_product_metadata_map_v2',
            ttlSeconds: 300,
            callback: static function (): array {
                $rows = DB::table('products')
                    ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
                    ->get([
                        'products.id',
                        'products.category_id',
                        'products.public_uuid as product_route_key',
                        'products.name as product_name',
                        'products.sku as product_sku',
                        'products.unit as product_unit',
                        'products.image as product_image',
                        'products.buffer_qty',
                        'products.carryover_enabled',
                        'categories.name as category_name',
                    ]);

                $map = [];
                foreach ($rows as $row) {
                    $map[(int) $row->id] = [
                        'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
                        'product_route_key' => $row->product_route_key,
                        'product_name' => $row->product_name,
                        'product_sku' => $row->product_sku,
                        'product_unit' => $row->product_unit,
                        'product_image' => $row->product_image,
                        'buffer_qty' => $row->buffer_qty,
                        'carryover_enabled' => (bool) $row->carryover_enabled,
                        'category_name' => $row->category_name,
                    ];
                }

                return $map;
            }
        );
    }

    public function currentStockForProduct(int $productId, ?int $warehouseId = null, ?string $date = null): float
    {
        return round((float) $this->currentStockByProductAndGrade($date, $warehouseId, null, '', $productId)
            ->where('product_id', $productId)
            ->sum('current_stock'), 3);
    }

    /**
     * Get stock for a specific product and grade.
     */
    public function stockForProductAndGrade(int $productId, ProductGrade $grade, ?int $warehouseId = null, ?string $date = null): float
    {
        $grades = $grade === ProductGrade::Unsorted ? ['Unsorted', 'U'] : [$grade->value];

        return round((float) $this->currentStockByProductAndGrade($date, $warehouseId, null, '', $productId)
            ->where('product_id', $productId)
            ->whereIn('grade', $grades)
            ->sum('current_stock'), 3);
    }
}
