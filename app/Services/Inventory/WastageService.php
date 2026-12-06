<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\DTOs\Inventory\WastageEntryData;
use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\WastageEntry;
use App\Repositories\Inventory\WastageEntryRepository;
use App\Services\Finance\JournalService;
use App\Services\Pricing\PriceBoardService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class WastageService
{
    public function __construct(
        private readonly WastageEntryRepository $repository,
        private readonly JournalService $journalService,
        private readonly PriceBoardService $priceBoardService,
    ) {}

    public function paginate(int $perPage = 15, ?int $productId = null, ?string $date = null): LengthAwarePaginator
    {
        return $this->repository->paginateFiltered($perPage, $productId, $date);
    }

    public function record(WastageEntryData $data, int $userId): WastageEntry
    {
        LegacyStockMutationGuard::reject();
    }

    public function recordReceivingDiscrepancy(WastageEntryData $data, int $userId): WastageEntry
    {
        return DB::transaction(function () use ($data, $userId) {
            $batch = StockBatch::query()->where('product_id', $data->productId)
                ->whereKey($data->batchId)->lockForUpdate()->first();

            if ($batch === null || $batch->goods_received_id === null || $batch->warehouse_receive_pending) {
                LegacyStockMutationGuard::reject();
            }

            /** @var WastageEntry $wastage */
            $wastage = $this->repository->create(array_merge(
                $data->toArray(),
                ['recorded_by' => $userId]
            ));

            if ($batch?->status === BatchStatus::Pending && ! $batch->warehouse_receive_pending
                && $batch->stockMovements()->where('type', StockMovementType::In->value)->exists()) {
                StockMovement::create([
                    'batch_id' => $batch->id,
                    'product_id' => $batch->product_id,
                    'warehouse_id' => $batch->warehouse_id,
                    'created_by' => $userId,
                    'grade' => ProductGrade::tryResolve($batch->purchase_grade) ?? ProductGrade::Unsorted,
                    'type' => StockMovementType::Wastage->value,
                    'quantity' => $wastage->quantity,
                    'cost_per_unit' => $wastage->cost_per_kg,
                    'notes' => "Standalone wastage [backfill:wastage:entry:{$wastage->id}]",
                ]);
            }

            // Post General Ledger entries
            $this->journalService->recordWastage($wastage);

            $this->priceBoardService->refreshWholesalePricesForProducts(
                [$wastage->product_id],
                'wastage',
                $wastage->id ? (string) $wastage->id : null
            );

            return $wastage;
        });
    }

    public function todayTotalCost(): float
    {
        return $this->repository->totalCostForPeriod(today()->toDateString(), today()->toDateString());
    }
}
