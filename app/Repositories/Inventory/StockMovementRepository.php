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
use App\Models\WastageEntry;
use App\Repositories\BaseRepository;
use App\Services\Purchasing\PurchaserReadCacheService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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
            ->when($targetDate, fn ($q) => $q->where('business_date', '<=', $targetDate))
            ->when($targetEndOfDay, fn ($q) => $q->where('created_at', '<=', $targetEndOfDay))
            ->orderByDesc('business_date')
            ->orderByDesc('id')
            ->toBase()
            ->get(['id', 'product_id', 'warehouse_id', 'grade', 'counted_qty', 'business_date', 'created_at']);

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
            ];
        }

        // 1. Fetch pending batches (confirmed, not yet sorted) and filter superseded adjustments in PHP
        $pendingBatches = DB::table('stock_batches')
            ->where('status', BatchStatus::Pending->value)
            ->where('warehouse_receive_pending', false)
            ->whereNull('deleted_at')
            ->when($scopedProductIds !== null, fn ($q) => $q->whereIn('product_id', $scopedProductIds))
            ->when($targetEndOfDay, fn ($q) => $q->where('received_at', '<=', $targetEndOfDay))
            ->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->get(['id', 'product_id', 'total_kg', 'received_at', 'warehouse_id', 'purchase_grade', 'created_at']);

        if ($adjustmentsByProduct !== []) {
            $pendingBatches = $pendingBatches->filter(function (object $batch) use ($adjustmentsByProduct): bool {
                $pAdjs = $adjustmentsByProduct[(int) $batch->product_id] ?? null;
                if ($pAdjs === null) {
                    return true;
                }

                $batchPurchaseGrade = $batch->purchase_grade;
                $isUnsortedBatch = $batchPurchaseGrade === null
                    || $batchPurchaseGrade === ''
                    || in_array($batchPurchaseGrade, ['U', 'MIXED', 'Unsorted', 'UNSORTED'], true);

                foreach ($pAdjs as $adj) {
                    if ($adj->warehouse_id !== null && (int) $batch->warehouse_id !== $adj->warehouse_id) {
                        continue;
                    }
                    if ($adj->grade === ProductGrade::Unsorted->value) {
                        if (! $isUnsortedBatch) {
                            continue;
                        }
                    } elseif ($adj->grade !== null) {
                        if ($batchPurchaseGrade !== $adj->grade) {
                            continue;
                        }
                    }
                    if ((string) $batch->created_at <= $adj->created_at) {
                        return false;
                    }
                }

                return true;
            })->values();
        }

        $pendingBatchIds = $pendingBatches->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();

        // 2. Aggregate post-adjustment stock_movements using (product_id, created_at) index
        $cutoffProducts = [];
        $uncoveredProductIds = [];
        $allTargetProductIds = $scopedProductIds ?? array_keys($productMap);

        foreach ($allTargetProductIds as $pid) {
            $pAdjs = $adjustmentsByProduct[$pid] ?? [];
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
            $warehouseId,
            $pendingBatchIds
        ): Collection {
            return $baseQuery
                ->leftJoin('stock_batches', 'stock_movements.batch_id', '=', 'stock_batches.id')
                ->where(function ($q): void {
                    $q->whereNull('stock_batches.id')
                        ->orWhereNotNull('stock_batches.deleted_at')
                        ->orWhere('stock_batches.warehouse_receive_pending', 0);
                })
                ->when(! empty($pendingBatchIds), function ($q) use ($pendingBatchIds): void {
                    $q->where(function ($sub) use ($pendingBatchIds): void {
                        $sub->whereNull('stock_movements.batch_id')
                            ->orWhereNotIn('stock_movements.batch_id', $pendingBatchIds);
                    });
                })
                ->where(function ($q): void {
                    $q->whereIn('stock_movements.type', [
                        StockMovementType::Out->value,
                        StockMovementType::Sale->value,
                        StockMovementType::Adjustment->value,
                        StockMovementType::SaleReversal->value,
                    ])->orWhere(function ($sub): void {
                        $sub->whereIn('stock_movements.type', [
                            StockMovementType::In->value,
                            StockMovementType::Wastage->value,
                        ])->where(function ($b): void {
                            $b->whereNull('stock_batches.id')
                                ->orWhereNotNull('stock_batches.deleted_at')
                                ->orWhere('stock_batches.status', '!=', BatchStatus::Pending->value);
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
                                        ->orWhere('stock_movements.created_at', '>', $adj->created_at);
                                });
                            }
                        }
                    });
                }

                $movementsAggRows = $movementsAggRows->concat($runMovementsQuery($q));
            }
        }

        // 2b. Uncovered products (no grade=null adjustment covering all warehouses)
        if ($uncoveredProductIds !== []) {
            $q = DB::table('stock_movements')
                ->whereIn('stock_movements.product_id', $uncoveredProductIds);

            $uncoveredAdjs = [];
            foreach ($uncoveredProductIds as $pid) {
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
                                ->orWhere('stock_movements.created_at', '>', $adj->created_at);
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
                ->where(function ($q): void {
                    $q->whereNull('stock_batches.id')
                        ->orWhereNotNull('stock_batches.deleted_at')
                        ->orWhere('stock_batches.warehouse_receive_pending', 0);
                })
                ->when(! empty($pendingBatchIds), function ($q) use ($pendingBatchIds): void {
                    $q->where(function ($sub) use ($pendingBatchIds): void {
                        $sub->whereNull('stock_movements.batch_id')
                            ->orWhereNotIn('stock_movements.batch_id', $pendingBatchIds);
                    });
                })
                ->where(function ($q): void {
                    $q->whereIn('stock_movements.type', [
                        StockMovementType::Out->value,
                        StockMovementType::Sale->value,
                        StockMovementType::Adjustment->value,
                        StockMovementType::SaleReversal->value,
                    ])->orWhere(function ($sub): void {
                        $sub->whereIn('stock_movements.type', [
                            StockMovementType::In->value,
                            StockMovementType::Wastage->value,
                        ])->where(function ($b): void {
                            $b->whereNull('stock_batches.id')
                                ->orWhereNotNull('stock_batches.deleted_at')
                                ->orWhere('stock_batches.status', '!=', BatchStatus::Pending->value);
                        });
                    });
                })
                ->get([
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
                    if ((string) $nm->created_at <= $adj->created_at) {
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

        $pendingProductDateKeys = $pendingBatches
            ->map(fn ($batch): string => $batch->product_id.'|'.substr((string) $batch->received_at, 0, 10))
            ->unique()
            ->values();
        $pendingProductIds = $pendingBatches->pluck('product_id')->unique()->values();
        $pendingDates = $pendingBatches->map(fn ($batch): string => substr((string) $batch->received_at, 0, 10))->unique()->values();

        $allocatedByProductDate = collect();
        if ($pendingProductIds->isNotEmpty() && $pendingDates->isNotEmpty()) {
            $allocatedByProductDate = ShopOrderItem::query()
                ->join('shop_orders', 'shop_orders.id', '=', 'shop_order_items.shop_order_id')
                ->whereIn('shop_order_items.product_id', $pendingProductIds)
                ->whereIn('shop_orders.business_date', $pendingDates)
                ->where('shop_orders.state', 'approved')
                ->where('shop_order_items.sorting_status', 'allocated')
                ->selectRaw('shop_order_items.product_id, DATE(shop_orders.business_date) as business_date, SUM(shop_order_items.approved_qty) as approved_qty')
                ->groupBy('shop_order_items.product_id', DB::raw('DATE(shop_orders.business_date)'))
                ->get()
                ->mapWithKeys(fn ($row): array => [$row->product_id.'|'.$row->business_date => (float) $row->approved_qty]);
        }

        $wastageByBatch = collect();
        $movementNetByBatch = collect();
        if (! empty($pendingBatchIds)) {
            $wastageByBatch = WastageEntry::query()
                ->when($targetDate, fn ($q) => $q->where('wastage_date', '<=', $targetDate))
                ->whereIn('batch_id', $pendingBatchIds)
                ->selectRaw('batch_id, SUM(quantity) as quantity')
                ->groupBy('batch_id')
                ->pluck('quantity', 'batch_id');

            $movementNetByBatch = StockMovement::query()
                ->when($targetEndOfDay, fn ($q) => $q->where('created_at', '<=', $targetEndOfDay))
                ->whereIn('batch_id', $pendingBatchIds)
                ->selectRaw(
                    'batch_id, '.
                    'SUM(CASE WHEN type IN (?, ?, ?) THEN quantity ELSE 0 END) as write_off_qty, '.
                    'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as wastage_mv_qty, '.
                    'SUM(CASE WHEN type = ? THEN quantity ELSE 0 END) as reversal_qty',
                    [
                        StockMovementType::Out->value,
                        StockMovementType::Sale->value,
                        StockMovementType::Adjustment->value,
                        StockMovementType::Wastage->value,
                        StockMovementType::SaleReversal->value,
                    ]
                )
                ->groupBy('batch_id')
                ->get()
                ->keyBy('batch_id');
        }

        $pendingStock = [];
        $allocatedConsumedByProductDate = $pendingProductDateKeys->mapWithKeys(fn (string $key): array => [$key => 0.0]);
        foreach ($pendingBatches as $batch) {
            $productIdKey = (int) $batch->product_id;
            $meta = $productMap[$productIdKey] ?? null;
            if ($meta === null) {
                continue;
            }

            $mvAgg = $movementNetByBatch->get($batch->id);
            $wastedQty = max((float) ($wastageByBatch[$batch->id] ?? 0), (float) ($mvAgg?->wastage_mv_qty ?? 0.0));
            $netWriteOff = max(0.0, (float) ($mvAgg?->write_off_qty ?? 0.0) - (float) ($mvAgg?->reversal_qty ?? 0.0));
            $rDate = substr((string) $batch->received_at, 0, 10);
            $productDateKey = $batch->product_id.'|'.$rDate;
            $remainingAllocated = max(
                0.0,
                (float) ($allocatedByProductDate[$productDateKey] ?? 0.0) - (float) ($allocatedConsumedByProductDate[$productDateKey] ?? 0.0)
            );
            $maxAllocatable = max(0.0, (float) $batch->total_kg - $wastedQty - $netWriteOff);
            $allocatedQty = min($maxAllocatable, $remainingAllocated);
            $allocatedConsumedByProductDate[$productDateKey] = (float) ($allocatedConsumedByProductDate[$productDateKey] ?? 0.0) + $allocatedQty;
            $qty = max(0.0, (float) $batch->total_kg - $wastedQty - $allocatedQty - $netWriteOff);
            if ($qty <= 0.0001) {
                continue;
            }

            $batchGrade = ($batch->purchase_grade === null || trim((string) $batch->purchase_grade) === '')
                ? ProductGrade::Unsorted->value
                : (ProductGrade::tryResolve((string) $batch->purchase_grade)?->value ?? trim((string) $batch->purchase_grade));
            $stockKey = $productIdKey.'|'.$batchGrade;

            if (! isset($pendingStock[$stockKey])) {
                $pendingStock[$stockKey] = [
                    'product_id' => $productIdKey,
                    'product_route_key' => $meta['product_route_key'],
                    'product_name' => $meta['product_name'],
                    'product_sku' => $meta['product_sku'],
                    'product_unit' => $meta['product_unit'],
                    'product_image' => $meta['product_image'],
                    'category_name' => $meta['category_name'] ?? 'Other',
                    'buffer_qty' => $meta['buffer_qty'],
                    'carryover_enabled' => $meta['carryover_enabled'],
                    'grade' => $batchGrade,
                    'current_stock' => 0.0,
                ];
            }

            $pendingStock[$stockKey]['current_stock'] += $qty;
        }

        $unsortedCollection = collect(array_values($pendingStock))->map(static fn (array $item): object => (object) $item);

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

        // 4. Merge all collections and group by product_id and grade
        $merged = $movementsStock->concat($unsortedCollection)->concat($baselineCollection);

        $grouped = $merged->groupBy(fn ($item) => $item->product_id.'|'.(ProductGrade::tryResolve($item->grade)?->value ?? $item->grade))->map(function ($items) {
            $first = clone $items->first();
            $first->grade = ProductGrade::tryResolve($first->grade)?->value ?? $first->grade;
            $first->current_stock = round((float) $items->sum('current_stock'), 3);

            return $first;
        })->filter(fn ($item) => abs((float) $item->current_stock) > 0.0001)->values();

        return $grouped->sortBy(
            fn ($item): string => Product::sortableSku((string) ($item->product_sku ?? ''))
        );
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
