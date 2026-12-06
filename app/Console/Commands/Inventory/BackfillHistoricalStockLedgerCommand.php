<?php

declare(strict_types=1);

namespace App\Console\Commands\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\WarehouseCreditNoteItem;
use App\Models\WastageEntry;
use App\Services\Inventory\LegacyStockMutationGuard;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BackfillHistoricalStockLedgerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'inventory:backfill-historical-ledger
                            {--dry-run : Preview backfill counts without writing to the database}
                            {--chunk=200 : Number of batches to process per chunk}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Idempotently backfill dated StockMovement entries for legacy confirmed batches, partial segregations, sorting transitions, and wastage.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! (bool) $this->option('dry-run')) {
            $this->error(LegacyStockMutationGuard::MESSAGE);

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(1, (int) $this->option('chunk'));

        $stats = [
            'batches_scanned' => 0,
            'receipts_created' => 0,
            'segregation_outs_created' => 0,
            'sort_outs_created' => 0,
            'wastage_movements_created' => 0,
            'skipped_already_complete' => 0,
        ];

        $this->info($dryRun ? 'Running in DRY-RUN mode (no database writes)...' : 'Running historical stock ledger backfill...');

        StockBatch::query()
            ->where('warehouse_receive_pending', false)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->chunkById($chunkSize, function ($batches) use ($dryRun, &$stats): void {
                foreach ($batches as $batch) {
                    $stats['batches_scanned']++;
                    if ($dryRun) {
                        $this->processBatch($batch, true, $stats);
                    } else {
                        DB::transaction(function () use ($batch, &$stats): void {
                            $lockedBatch = StockBatch::query()->lockForUpdate()->findOrFail($batch->id);
                            $this->processBatch($lockedBatch, false, $stats);
                        });
                    }
                }
            });

        $this->table(
            ['Metric', 'Count'],
            [
                ['Batches scanned', $stats['batches_scanned']],
                ['Receipt IN movements', $stats['receipts_created']],
                ['Partial segregation OUT movements', $stats['segregation_outs_created']],
                ['Full sort OUT movements', $stats['sort_outs_created']],
                ['Wastage movements', $stats['wastage_movements_created']],
                ['Batches already complete / skipped', $stats['skipped_already_complete']],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $stats
     */
    private function processBatch(StockBatch $batch, bool $dryRun, array &$stats): void
    {
        $sourceGrade = ProductGrade::tryResolve($batch->purchase_grade)?->value ?? ProductGrade::Unsorted->value;
        $receiptMarker = "[backfill:receipt:batch:{$batch->id}]";
        $receiptAt = $batch->parent_batch_id !== null
            ? $batch->created_at
            : ($batch->warehouse_confirmed_at ?? $batch->created_at);

        $hasAnyInOnSource = StockMovement::query()
            ->where('batch_id', $batch->id)
            ->where('type', StockMovementType::In->value)
            ->where('grade', $sourceGrade)
            ->where('created_at', '<=', $receiptAt)
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', '!=', "Sorted from batch {$batch->reference}"))
            ->exists();

        // If fixed_purchase_grade already has its IN movement on purchase_grade, skip receipt creation
        $isFixedGraded = $batch->grading_mode === 'fixed_purchase_grade' && $batch->status === BatchStatus::Sorted;

        $childBatches = StockBatch::withTrashed()
            ->where('parent_batch_id', $batch->id)
            ->orderBy('id')
            ->get();

        $segregatedTotal = 0.0;
        $childOutPlans = [];
        foreach ($childBatches as $child) {
            $childInQty = (float) StockMovement::query()
                ->where('batch_id', $child->id)
                ->where('type', StockMovementType::In->value)
                ->sum('quantity');
            $qty = $childInQty > 0.0001 ? $childInQty : (float) $child->total_kg;
            if ($batch->status !== BatchStatus::Sorted || $batch->sorted_at === null || $child->created_at->lt($batch->sorted_at)) {
                $segregatedTotal += $qty;
            }

            $segMarker = "[backfill:seg_out:batch:{$batch->id}:child:{$child->id}]";
            $hasChildOut = StockMovement::query()
                ->where('batch_id', $batch->id)
                ->where('type', StockMovementType::Out->value)
                ->where(function ($q) use ($child, $segMarker): void {
                    $q->where('notes', 'like', "%{$child->reference}%")
                        ->orWhere('notes', 'like', "%{$segMarker}%");
                })
                ->exists();

            if (! $hasChildOut && $qty > 0.0001 && ! $isFixedGraded) {
                $childOutPlans[] = [
                    'qty' => round($qty, 3),
                    'at' => $child->created_at ?? now(),
                    'marker' => $segMarker,
                    'child_ref' => $child->reference,
                ];
            }
        }

        $wastageEntries = WastageEntry::query()
            ->where('batch_id', $batch->id)
            ->whereNull('deleted_at')
            ->whereNotIn('id', WarehouseCreditNoteItem::query()
                ->whereNotNull('wastage_entry_id')
                ->select('wastage_entry_id'))
            ->get();

        $sortingDamage = $wastageEntries->filter(
            fn (WastageEntry $entry): bool => $entry->notes === "Auto-recorded from sorting batch {$batch->reference}"
        );

        $sortQuantity = (float) $batch->total_kg;
        if ($batch->sorted_at !== null && ! $isFixedGraded) {
            $sortedInQuantity = (float) StockMovement::query()
                ->where('batch_id', $batch->id)
                ->where('type', StockMovementType::In->value)
                ->where('created_at', $batch->sorted_at)
                ->sum('quantity');
            if ($sortedInQuantity > 0.0001) {
                $sortQuantity = $sortedInQuantity + (float) $sortingDamage->sum('quantity');
            }
        }

        $wastagePlans = [];
        foreach (app(StockLedgerService::class)->missingWastageMovements($batch) as $wastage) {
            if ((float) $wastage->quantity > 0.0001) {
                $wastagePlans[] = [
                    'qty' => round((float) $wastage->quantity, 3),
                    'at' => $wastage->created_at,
                    'marker' => "[backfill:wastage:entry:{$wastage->id}]",
                    'grade' => ProductGrade::tryResolve($wastage->getRawOriginal('grade'))?->value ?? $sourceGrade,
                    'recorded_by' => $wastage->recorded_by,
                ];
            }
        }

        $preSortWriteOffs = (float) StockMovement::query()
            ->where('batch_id', $batch->id)
            ->when($batch->sorted_at !== null, fn ($q) => $q->where('created_at', '<', $batch->sorted_at))
            ->where(function ($q): void {
                $q->whereNull('notes')->orWhere(function ($notes): void {
                    $notes->where('notes', 'not like', 'Partially segregated%')
                        ->where('notes', 'not like', 'Regraded%')
                        ->where('notes', 'not like', '%[backfill:seg_out:%');
                });
            })
            ->whereIn('type', [
                StockMovementType::Out->value,
                StockMovementType::Sale->value,
                StockMovementType::Adjustment->value,
            ])
            ->sum('quantity');

        $needsReceipt = ! $hasAnyInOnSource && ! $isFixedGraded;
        $needsSortOut = $batch->status === BatchStatus::Sorted
            && ! $isFixedGraded
            && ! StockMovement::query()
                ->where('batch_id', $batch->id)
                ->where('type', StockMovementType::Out->value)
                ->where('grade', $sourceGrade)
                ->where(function ($q) use ($batch): void {
                    $q->where('notes', 'like', '%[backfill:sort_out:%')
                        ->orWhere('notes', "Sorted batch {$batch->reference} from ".(ProductGrade::tryResolve($batch->purchase_grade)?->value ?? ProductGrade::Unsorted->value));
                })
                ->exists()
            && $sortQuantity > 0.0001;

        if (! $needsReceipt && $childOutPlans === [] && $wastagePlans === [] && ! $needsSortOut) {
            $stats['skipped_already_complete']++;

            return;
        }

        $apply = function () use (
            $batch,
            $sourceGrade,
            $receiptMarker,
            $receiptAt,
            $needsReceipt,
            $segregatedTotal,
            $preSortWriteOffs,
            $sortQuantity,
            $childOutPlans,
            $wastagePlans,
            $needsSortOut,
            $dryRun,
            &$stats
        ): void {
            if ($needsReceipt) {
                $originalQty = round(
                    ($batch->status === BatchStatus::Sorted ? $sortQuantity + $preSortWriteOffs : (float) $batch->total_kg) + $segregatedTotal,
                    3,
                );
                if ($originalQty > 0.0001) {
                    $stats['receipts_created']++;
                    if (! $dryRun) {
                        $at = Carbon::parse($receiptAt);
                        $mv = new StockMovement([
                            'batch_id' => $batch->id,
                            'product_id' => $batch->product_id,
                            'warehouse_id' => $batch->warehouse_id,
                            'created_by' => $batch->warehouse_confirmed_by ?? $batch->created_by,
                            'grade' => $sourceGrade,
                            'type' => StockMovementType::In->value,
                            'quantity' => $originalQty,
                            'cost_per_unit' => (float) $batch->cost_per_kg,
                            'notes' => "Legacy receipt backfill for {$batch->reference} {$receiptMarker}",
                        ]);
                        $mv->created_at = $at;
                        $mv->updated_at = $at;
                        $mv->save();
                    }
                }
            }

            foreach ($childOutPlans as $plan) {
                $stats['segregation_outs_created']++;
                if (! $dryRun) {
                    $at = Carbon::parse($plan['at']);
                    $mv = new StockMovement([
                        'batch_id' => $batch->id,
                        'product_id' => $batch->product_id,
                        'warehouse_id' => $batch->warehouse_id,
                        'created_by' => $batch->created_by,
                        'grade' => $sourceGrade,
                        'type' => StockMovementType::Out->value,
                        'quantity' => $plan['qty'],
                        'cost_per_unit' => (float) $batch->cost_per_kg,
                        'notes' => "Legacy partial segregation to {$plan['child_ref']} {$plan['marker']}",
                    ]);
                    $mv->created_at = $at;
                    $mv->updated_at = $at;
                    $mv->save();
                }
            }

            foreach ($wastagePlans as $plan) {
                $stats['wastage_movements_created']++;
                if (! $dryRun) {
                    $at = Carbon::parse($plan['at']);
                    $mv = new StockMovement([
                        'batch_id' => $batch->id,
                        'product_id' => $batch->product_id,
                        'warehouse_id' => $batch->warehouse_id,
                        'created_by' => $plan['recorded_by'],
                        'grade' => $plan['grade'],
                        'type' => StockMovementType::Wastage->value,
                        'quantity' => $plan['qty'],
                        'cost_per_unit' => (float) $batch->cost_per_kg,
                        'notes' => "Legacy wastage backfill {$plan['marker']}",
                    ]);
                    $mv->created_at = $at;
                    $mv->updated_at = $at;
                    $mv->save();
                }
            }

            if ($needsSortOut) {
                $sortMarker = "[backfill:sort_out:batch:{$batch->id}]";
                $stats['sort_outs_created']++;
                if (! $dryRun) {
                    $at = Carbon::parse($batch->sorted_at ?? $batch->updated_at ?? now());
                    $mv = new StockMovement([
                        'batch_id' => $batch->id,
                        'product_id' => $batch->product_id,
                        'warehouse_id' => $batch->warehouse_id,
                        'created_by' => $batch->created_by,
                        'grade' => $sourceGrade,
                        'type' => StockMovementType::Out->value,
                        'quantity' => round($sortQuantity, 3),
                        'cost_per_unit' => (float) $batch->cost_per_kg,
                        'notes' => "Legacy full sort transition for {$batch->reference} {$sortMarker}",
                    ]);
                    $mv->created_at = $at;
                    $mv->updated_at = $at;
                    $mv->save();
                }
            }
        };

        if ($dryRun) {
            $apply();
        } else {
            DB::transaction($apply);
        }
    }
}
