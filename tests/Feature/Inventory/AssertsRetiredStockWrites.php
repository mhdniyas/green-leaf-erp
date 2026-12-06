<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Services\Inventory\LegacyStockMutationGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

trait AssertsRetiredStockWrites
{
    private function assertRetiredStockRequest(callable $request): void
    {
        $before = $this->stockWriteEvidence();
        try {
            $response = $request();
            if ($response->getStatusCode() === 422) {
                $response->assertJsonValidationErrors('inventory');
            } else {
                $response->assertRedirect()->assertSessionHasErrors('inventory');
            }
        } catch (ValidationException $exception) {
            $this->assertSame([LegacyStockMutationGuard::MESSAGE], $exception->errors()['inventory']);
        }
        $this->assertEquals($before, $this->stockWriteEvidence());
    }

    private function assertRetiredStockAction(callable $action): void
    {
        $before = $this->stockWriteEvidence();
        try {
            $action();
            $this->fail('Expected the retired stock action to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame([LegacyStockMutationGuard::MESSAGE], $exception->errors()['inventory']);
        }
        $this->assertEquals($before, $this->stockWriteEvidence());
    }

    /** @param array<string, mixed> $options */
    private function assertRetiredStockCommand(string $command, array $options = []): void
    {
        $before = $this->stockWriteEvidence();
        $this->artisan($command, $options)->expectsOutput(LegacyStockMutationGuard::MESSAGE)->assertFailed();

        $this->assertEquals($before, $this->stockWriteEvidence());
    }

    /** @return array<string, array<int, object>> */
    private function stockWriteEvidence(): array
    {
        $evidence = [];
        foreach (['stock_movements', 'stock_batches', 'stock_adjustments', 'wastage_entries', 'goods_received', 'goods_received_items', 'advance_receive_matches', 'daily_inventory_close_lines', 'shop_credit_notes', 'shop_invoices', 'journal_entries'] as $table) {
            $evidence[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }

        return $evidence;
    }
}
