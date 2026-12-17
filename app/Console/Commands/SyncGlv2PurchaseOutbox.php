<?php

namespace App\Console\Commands;

use App\Services\Purchasing\Glv2PurchaseDelivery;
use App\Services\Purchasing\Glv2PurchaseOutbox;
use Illuminate\Console\Command;

class SyncGlv2PurchaseOutbox extends Command
{
    protected $signature = 'glv2:purchases-sync {--retry= : Retry a failed outbox ID} {--status : Show reconciliation counts without sending}';

    protected $description = 'Deliver purchaser snapshots to the local V2 accounting preview';

    public function handle(Glv2PurchaseDelivery $delivery): int
    {
        if (! app()->environment(['local', 'testing'])) {
            return self::FAILURE;
        }

        if ($this->option('status')) {
            $summary = Glv2PurchaseOutbox::query()->selectRaw('status, result, COUNT(*) AS events')
                ->groupBy('status', 'result')->orderBy('status')->orderBy('result')->get();
            $this->table(['Status', 'Result', 'Events'], $summary->map(fn (object $row): array => (array) $row)->all());

            return self::SUCCESS;
        }

        if (! config('glv2_purchases.sync')) {
            return self::SUCCESS;
        }

        if ($this->option('retry') !== null) {
            $id = (string) $this->option('retry');
            if (! ctype_digit($id) || ! Glv2PurchaseOutbox::query()->where('id', $id)
                ->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'available_at' => now(), 'updated_at' => now()])) {
                $this->error('No failed event was eligible for retry.');

                return self::FAILURE;
            }
        }

        $this->info(sprintf('Purchase events processed: %d', $delivery->run()));

        return self::SUCCESS;
    }
}
