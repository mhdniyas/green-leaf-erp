<?php

namespace App\Console\Commands\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use Illuminate\Console\Command;

class AuditPhysicalStockCounts extends Command
{
    protected $signature = 'inventory:audit-physical-counts {--warehouse= : Limit to a warehouse}';

    protected $description = 'Read-only audit of physical counts with missing scope or unusable stock postings';

    public function handle(): int
    {
        $issues = 0;
        StockAdjustment::query()->where('category', 'old_stock')
            ->when($this->option('warehouse') !== null, fn ($query) => $query->where('warehouse_id', $this->option('warehouse')))
            ->orderBy('id')->chunkById(200, function ($counts) use (&$issues): void {
                foreach ($counts as $count) {
                    $reasons = [];
                    if ($count->warehouse_id === null || $count->grade === null) {
                        $reasons[] = 'missing warehouse or grade';
                    }
                    $movement = StockMovement::query()->with('batch')
                        ->where('product_id', $count->product_id)
                        ->where('notes', 'like', 'Old stock adjustment #'.$count->id.':%')->first();
                    if ($movement === null || $movement->batch === null) {
                        $reasons[] = 'missing posting or batch';
                    } elseif ($movement->batch->status !== BatchStatus::Sorted || $movement->batch->warehouse_receive_pending) {
                        $reasons[] = 'batch unavailable';
                    }
                    if ($reasons !== []) {
                        $issues++;
                        $this->line('Count #'.$count->id.' product #'.$count->product_id.' '.implode(', ', $reasons));
                    }
                }
            });
        $this->info($issues.' counts require reconciliation review. Read-only audit completed.');

        return self::SUCCESS;
    }
}
