<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use Database\Factories\StockBatchFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class StockBatch extends Model
{
    /** @use HasFactory<StockBatchFactory> */
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'product_id',
        'warehouse_id',
        'goods_received_id',
        'goods_received_item_id',
        'parent_batch_id',
        'purchase_grade',
        'grading_mode',
        'created_by',
        'updated_by',
        'reference',
        'received_at',
        'total_kg',
        'cost_per_kg',
        'transport_cost',
        'labour_cost',
        'status',
        'warehouse_receive_pending',
        'warehouse_confirmed_at',
        'warehouse_confirmed_by',
        'notes',
        'sorted_at',
    ];

    protected $attributes = [
        'purchase_grade' => 'A',
        'grading_mode' => 'sort_required',
    ];

    protected $casts = [
        'warehouse_id' => 'integer',
        'goods_received_id' => 'integer',
        'goods_received_item_id' => 'integer',
        'parent_batch_id' => 'integer',
        'received_at' => 'date',
        'total_kg' => 'decimal:3',
        'cost_per_kg' => 'decimal:4',
        'transport_cost' => 'decimal:2',
        'labour_cost' => 'decimal:2',
        'status' => BatchStatus::class,
        'warehouse_receive_pending' => 'boolean',
        'warehouse_confirmed_at' => 'datetime',
        'sorted_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleted(function (StockBatch $batch): void {
            if ($batch->isForceDeleting()) {
                return;
            }

            $gradeBalances = StockMovement::query()
                ->where('batch_id', $batch->id)
                ->selectRaw(
                    'grade, SUM(CASE WHEN type IN (?, ?) THEN quantity ELSE -quantity END) as net_qty',
                    [StockMovementType::In->value, StockMovementType::SaleReversal->value]
                )
                ->groupBy('grade')
                ->get();

            foreach ($gradeBalances as $gb) {
                $netQty = round((float) $gb->net_qty, 3);
                if ($netQty > 0.0001) {
                    StockMovement::query()->create([
                        'batch_id' => $batch->id,
                        'product_id' => $batch->product_id,
                        'warehouse_id' => $batch->warehouse_id,
                        'created_by' => $batch->updated_by ?? $batch->created_by,
                        'grade' => $gb->grade instanceof ProductGrade ? $gb->grade->value : (string) $gb->grade,
                        'type' => StockMovementType::Out->value,
                        'quantity' => $netQty,
                        'cost_per_unit' => (float) $batch->cost_per_kg,
                        'notes' => "Batch {$batch->reference} deleted/reversed",
                    ]);
                }
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    // Relationships
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function goodsReceived(): BelongsTo
    {
        return $this->belongsTo(GoodsReceived::class, 'goods_received_id');
    }

    public function goodsReceivedItem(): BelongsTo
    {
        return $this->belongsTo(GoodsReceivedItem::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function warehouseConfirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'warehouse_confirmed_by');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'batch_id');
    }

    public function wastageEntries(): HasMany
    {
        return $this->hasMany(WastageEntry::class, 'batch_id');
    }

    public function advanceMatches(): HasMany
    {
        return $this->hasMany(AdvanceReceiveMatch::class, 'advance_stock_batch_id');
    }

    public function parentBatch(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_batch_id');
    }

    public function segregatedBatches(): HasMany
    {
        return $this->hasMany(self::class, 'parent_batch_id');
    }

    // Scopes
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', BatchStatus::Pending);
    }

    public function scopeSorted(Builder $query): Builder
    {
        return $query->where('status', BatchStatus::Sorted);
    }

    public function scopeConfirmed(Builder $query): Builder
    {
        return $query->where('warehouse_receive_pending', false);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('warehouse_receive_pending', false)
            ->where('status', '!=', BatchStatus::Closed);
    }

    // Computed
    public function getTotalLandedCostAttribute(): float
    {
        return (float) $this->total_kg * (float) $this->cost_per_kg
            + (float) $this->transport_cost
            + (float) $this->labour_cost;
    }

    /**
     * Get the allocated quantity for this specific batch based on daily shop order allocations.
     */
    public function getAllocatedQtyAttribute(): float
    {
        if ($this->warehouse_receive_pending) {
            return 0.0;
        }

        $date = $this->received_at->format('Y-m-d');

        // Find the total allocated quantity of this product for this business date
        $totalAllocated = (float) ShopOrderItem::where('product_id', $this->product_id)
            ->whereHas('order', function ($query) use ($date) {
                $query->whereDate('business_date', $date)
                    ->where('state', 'approved');
            })
            ->where('sorting_status', 'allocated')
            ->sum('approved_qty');

        if ($totalAllocated <= 0) {
            return 0.0;
        }

        // Fetch all confirmed batches of this product received on this date, ordered by ID (FIFO)
        $batches = self::where('product_id', $this->product_id)
            ->whereDate('received_at', $date)
            ->where('warehouse_receive_pending', false)
            ->orderBy('id', 'asc')
            ->get();

        $allocatedForThisBatch = 0.0;
        $remainingAllocated = $totalAllocated;

        foreach ($batches as $b) {
            $wasted = (float) $b->wastageEntries()->sum('quantity');
            $maxAllocatable = max(0.0, (float) $b->total_kg - $wasted);
            $allocated = min($maxAllocatable, $remainingAllocated);

            if ($b->id === $this->id) {
                $allocatedForThisBatch = $allocated;
                break;
            }

            $remainingAllocated -= $allocated;
            if ($remainingAllocated <= 0) {
                break;
            }
        }

        return $allocatedForThisBatch;
    }

    /**
     * Get the remaining quantity of this batch.
     */
    public function getRemainingQtyAttribute(): float
    {
        if ($this->warehouse_receive_pending) {
            return 0.0;
        }

        $wasted = (float) $this->wastageEntries()->sum('quantity');
        $allocated = $this->allocated_qty;

        return max(0.0, (float) $this->total_kg - $wasted - $allocated);
    }

    /**
     * Original batch quantity prior to any partial segregation.
     */
    public function getOriginalTotalKgAttribute(): float
    {
        if ($this->relationLoaded('segregatedBatches')) {
            $segregatedBatches = $this->segregatedBatches;
            if ($segregatedBatches->isEmpty()) {
                return round((float) $this->total_kg, 3);
            }

            $segregatedQty = (float) $segregatedBatches->sum('total_kg');

            return round((float) $this->total_kg + $segregatedQty, 3);
        }

        $segregatedBatchIds = $this->segregatedBatches()->pluck('id');
        if ($segregatedBatchIds->isEmpty()) {
            return round((float) $this->total_kg, 3);
        }

        $segregatedQty = (float) StockMovement::query()
            ->whereIn('batch_id', $segregatedBatchIds)
            ->where('type', StockMovementType::In->value)
            ->sum('quantity');

        if ($segregatedQty <= 0.0001) {
            $segregatedQty = (float) $this->segregatedBatches()->sum('total_kg');
        }

        return round((float) $this->total_kg + $segregatedQty, 3);
    }

    /**
     * Current physical available Mixed quantity unallocated and unconsumed.
     */
    public function getAvailableMixedQtyAttribute(): float
    {
        if ($this->warehouse_receive_pending || $this->status !== BatchStatus::Pending) {
            return 0.0;
        }

        $inQuantity = (float) $this->stockMovements()
            ->where('type', StockMovementType::In->value)
            ->sum('quantity');

        $writeOffQuantity = (float) $this->stockMovements()
            ->whereIn('type', [
                StockMovementType::Out->value,
                StockMovementType::Sale->value,
                StockMovementType::Wastage->value,
                StockMovementType::Adjustment->value,
            ])
            ->sum('quantity');

        $reversalQuantity = (float) $this->stockMovements()
            ->where('type', StockMovementType::SaleReversal->value)
            ->sum('quantity');

        if ($inQuantity > 0.0001) {
            $ledgerAvailable = max(0.0, $inQuantity + $reversalQuantity - $writeOffQuantity - $this->allocated_qty);

            return round($ledgerAvailable, 3);
        }

        $netWriteOff = max(0.0, $writeOffQuantity - $reversalQuantity);

        return round(max(0.0, (float) $this->remaining_qty - $netWriteOff), 3);
    }

    public function canBeSorted(): bool
    {
        return ! $this->warehouse_receive_pending
            && $this->grading_mode !== 'fixed_purchase_grade'
            && $this->status->canBeSorted();
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    /**
     * Retrieve the model for a bound value, matching by reference or numeric ID.
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        $field ??= $this->getRouteKeyName();

        return $query->where(function ($q) use ($field, $value): void {
            $q->where($field, $value);
            if (is_numeric($value)) {
                $q->orWhere($this->getKeyName(), (int) $value);
            }
        });
    }
}
