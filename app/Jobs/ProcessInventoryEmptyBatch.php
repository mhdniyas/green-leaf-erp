<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\InventoryEmptyProcess;
use App\Services\Inventory\LegacyStockMutationGuard;
use App\Services\Inventory\StockAdjustmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessInventoryEmptyBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public function backoff(): array
    {
        return [1, 5, 10];
    }

    public function __construct(public int $processId) {}

    public function handle(StockAdjustmentService $stock): void
    {
        $process = InventoryEmptyProcess::find($this->processId);
        if (! $process || ! in_array($process->status, ['pending', 'running'], true)) {
            return;
        }

        // When running in console (queue worker or artisan command), loop sequentially until finished
        // to avoid recursive self-dispatch causing stack overflow or memory issues when queue is sync.
        if (app()->runningInConsole()) {
            while (true) {
                $process = InventoryEmptyProcess::find($this->processId);
                if (! $process || ! in_array($process->status, ['pending', 'running'], true)) {
                    return;
                }

                $hasMore = $this->processSingleBatch($process, $stock);
                if (! $hasMore) {
                    break;
                }
            }

            return;
        }

        // In web request context, process a batch:
        $hasMore = $this->processSingleBatch($process, $stock);
        if ($hasMore && config('queue.default') !== 'sync') {
            self::dispatch($process->id);
        }
    }

    /**
     * Process up to specified number of items for the process.
     * Returns true if there are more pending items remaining.
     */
    public function processSingleBatch(InventoryEmptyProcess $process, StockAdjustmentService $stock, int $limit = 10): bool
    {
        LegacyStockMutationGuard::reject();
    }

    public function failed(\Throwable $exception): void
    {
        InventoryEmptyProcess::whereKey($this->processId)->update([
            'status' => 'failed',
            'error_message' => $exception->getMessage(),
            'completed_at' => now(),
        ]);
    }
}
