<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\DTOs\Inventory\StockBatchData;
use App\DTOs\Inventory\WastageEntryData;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Enums\Inventory\WastageReason;
use App\Jobs\ProcessInventoryEmptyBatch;
use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\InventoryEmptyProcess;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\LegacyStockMutationGuard;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockBatchService;
use App\Services\Inventory\WastageService;
use App\Services\Purchasing\GoodsReceivedService;
use App\Services\Purchasing\PurchaserBusinessDayService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyStockMutationGuardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->warehouse = Warehouse::factory()->create();
        $this->admin->warehouses()->attach($this->warehouse);
        $this->product = Product::factory()->create(['unit' => 'kg', 'default_warehouse_id' => $this->warehouse->id]);
    }

    /** @return array<string, array{string}> */
    public static function legacyRoutes(): array
    {
        return [
            'daily close' => ['/inventory/daily-close'],
            'global reset' => ['/admin/inventory/empty'],
            'admin damage' => ['/admin/cashbook/inventory/move-to-damage'],
            'manual batch web' => ['/inventory/batches'],
            'manual batch API' => ['/api/v1/inventory/batches'],
            'standalone wastage web' => ['/inventory/wastage'],
            'standalone wastage API' => ['/api/v1/inventory/wastage'],
        ];
    }

    #[DataProvider('legacyRoutes')]
    public function test_even_admin_legacy_requests_cannot_change_stock(string $path): void
    {
        [, , $batch] = $this->receipt();
        $before = $this->inventoryEvidence();

        $this->actingAs($this->admin)->postJson($path, [
            'product_id' => $this->product->id,
            'received_at' => today()->toDateString(),
            'total_kg' => 50,
            'cost_per_kg' => 10,
            'confirmation' => 'EMPTY WAREHOUSE',
            'batch_id' => $batch->id,
            'grade' => 'A',
            'quantity' => 5,
            'cost_per_kg' => 10,
            'reason' => WastageReason::Unsold->value,
            'wastage_date' => today()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors('inventory');

        $this->assertSame($before, $this->inventoryEvidence());
        $this->assertDatabaseCount('inventory_empty_processes', 0);
    }

    public function test_direct_legacy_services_reject_before_writing(): void
    {
        [, , $batch] = $this->receipt();
        $before = $this->inventoryEvidence();
        $calls = [
            fn () => app(StockBatchService::class)->create(new StockBatchData($this->product->id, today()->toDateString(), 50, 10, 0, 0, null), $this->admin->id),
            fn () => app(StockBatchService::class)->delete($batch),
            fn () => app(StockAdjustmentService::class)->emptyProductInventory($this->product->id, $this->admin->id),
            fn () => app(WastageService::class)->record(new WastageEntryData($this->product->id, $batch->id, 'U', 5, 10, WastageReason::Unsold, today()->toDateString(), null), $this->admin->id),
        ];

        foreach ($calls as $call) {
            $this->assertRejected($call);
            $this->assertSame($before, $this->inventoryEvidence());
        }
    }

    public function test_web_and_api_batch_deletion_preserve_posted_history(): void
    {
        [, , $batch] = $this->receipt();
        $before = $this->inventoryEvidence();

        foreach (['/inventory/batches/', '/api/v1/inventory/batches/'] as $prefix) {
            $this->actingAs($this->admin)->deleteJson($prefix.$batch->id)
                ->assertUnprocessable()->assertJsonValidationErrors('inventory');
            $this->assertSame($before, $this->inventoryEvidence());
        }
    }

    public function test_retired_deletion_authorizes_before_looking_up_any_batch(): void
    {
        foreach (['/inventory/batches/', '/api/v1/inventory/batches/'] as $prefix) {
            $this->actingAs(User::factory()->create())->deleteJson($prefix.'999999')->assertForbidden();
            $this->actingAs($this->admin)->deleteJson($prefix.'999999')
                ->assertUnprocessable()->assertJsonValidationErrors('inventory');
        }
    }

    public function test_malformed_received_bill_edits_are_rejected_without_history_changes(): void
    {
        [$receipt, $item] = $this->receipt();
        $before = $this->inventoryEvidence();
        foreach ([['received_qty' => 50], ['product_id' => $this->product->id], ['product_id' => $this->product->id, 'received_qty' => NAN]] as $input) {
            $this->assertRejected(fn () => app(PurchaserBusinessDayService::class)->updateBusinessDayBill(
                $receipt, ['items' => [['id' => $item->id, ...$input]]], $this->admin->id,
            ));
            $this->assertSame($before, $this->inventoryEvidence());
        }
    }

    public function test_previously_queued_global_reset_cannot_resume_or_write(): void
    {
        $this->receipt();
        $process = InventoryEmptyProcess::create(['status' => 'pending', 'total_records' => 1, 'started_by' => $this->admin->id]);
        $process->items()->create(['product_id' => $this->product->id, 'status' => 'pending']);
        $before = $this->inventoryEvidence();

        $this->assertRejected(fn () => (new ProcessInventoryEmptyBatch($process->id))->handle(app(StockAdjustmentService::class)));
        $this->assertSame('pending', $process->fresh()->status);
        $this->assertSame('pending', $process->items()->first()->status);
        $this->assertSame($before, $this->inventoryEvidence());

        foreach (['retry', 'step'] as $action) {
            $this->actingAs($this->admin)->postJson('/admin/inventory/empty/'.$process->id.'/'.$action)
                ->assertUnprocessable()->assertJsonValidationErrors('inventory');
            $this->assertSame($before, $this->inventoryEvidence());
        }
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function writeCommands(): array
    {
        return [
            'backfill' => ['inventory:backfill-historical-ledger', []],
            'confirmation repair' => ['purchasing:repair-warehouse-advance-confirmation', ['--warehouse' => 1, '--execute' => true]],
            'stale reconciliation repair' => ['inventory:repair-stale-reconciliations', ['--apply' => true]],
            'cross-date repair' => ['purchasing:repair-cross-date-matches', ['--apply' => true]],
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('writeCommands')]
    public function test_legacy_repair_write_modes_are_blocked(string $command, array $options): void
    {
        $this->receipt();
        $before = $this->inventoryEvidence();

        $this->artisan($command, $options)->expectsOutput(LegacyStockMutationGuard::MESSAGE)->assertFailed();
        $this->assertSame($before, $this->inventoryEvidence());
    }

    public function test_read_only_historical_backfill_remains_available(): void
    {
        $this->receipt();
        $before = $this->inventoryEvidence();
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($before, $this->inventoryEvidence());
    }

    public function test_received_bill_quantity_cannot_rewrite_inventory_or_receipt_history(): void
    {
        [$receipt, $item] = $this->receipt();
        $before = $this->inventoryEvidence();

        $this->assertRejected(fn () => app(GoodsReceivedService::class)->updateItems($receipt, [['id' => $item->id, 'received_qty' => 70]], $this->admin->id));
        $this->assertSame(50.0, (float) $item->fresh()->received_qty);
        $this->assertSame($before, $this->inventoryEvidence());

        $this->assertRejected(fn () => app(PurchaserBusinessDayService::class)->updateBusinessDayBill($receipt, ['notes' => 'Must roll back', 'items' => [['id' => $item->id, 'product_id' => $this->product->id, 'received_qty' => 70]]], $this->admin->id));
        $this->assertNotSame('Must roll back', $receipt->fresh()->notes);
        $this->assertSame($before, $this->inventoryEvidence());
    }

    public function test_received_bill_financial_edits_preserve_physical_evidence(): void
    {
        [$receipt, $item] = $this->receipt();
        $before = $this->inventoryEvidence();

        app(PurchaserBusinessDayService::class)->updateBusinessDayBill($receipt, [
            'notes' => 'Billing metadata only',
            'items' => [['id' => $item->id, 'product_id' => $this->product->id, 'received_qty' => 50, 'received_unit' => 'kg', 'unit_price' => 12]],
        ], $this->admin->id);

        $this->assertSame('Billing metadata only', $receipt->fresh()->notes);
        $this->assertSame($before, $this->inventoryEvidence());
    }

    public function test_pending_receipt_quantity_edit_does_not_create_shelf_stock(): void
    {
        [$receipt, $item, $batch] = $this->receipt(true);
        app(GoodsReceivedService::class)->updateItems($receipt, [['id' => $item->id, 'received_qty' => 70]], $this->admin->id);

        $this->assertSame(70.0, (float) $item->fresh()->received_qty);
        $this->assertSame(70.0, (float) $batch->fresh()->total_kg);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_receipt_edit_cannot_delete_a_previously_posted_receipt_movement(): void
    {
        [$receipt, $item] = $this->receipt();
        $receipt->update(['purchase_order_id' => null, 'receipt_type' => 'warehouse_advance', 'bill_status' => 'bill_pending']);
        $otherProduct = Product::factory()->create(['unit' => 'kg']);
        $otherItem = GoodsReceivedItem::factory()->create(['goods_received_id' => $receipt->id, 'product_id' => $otherProduct->id, 'received_qty' => 20, 'received_unit' => 'kg']);
        $otherBatch = StockBatch::factory()->sorted()->warehouseConfirmed()->create([
            'goods_received_id' => $receipt->id, 'goods_received_item_id' => $otherItem->id,
            'product_id' => $otherProduct->id, 'warehouse_id' => $this->warehouse->id,
            'purchase_grade' => 'U', 'grading_mode' => 'fixed_purchase_grade', 'total_kg' => 20,
        ]);
        StockMovement::factory()->create(['product_id' => $otherProduct->id, 'batch_id' => $otherBatch->id, 'warehouse_id' => $this->warehouse->id, 'grade' => 'U', 'type' => StockMovementType::In, 'quantity' => 20]);
        $before = $this->inventoryEvidence();

        $this->assertRejected(fn () => app(GoodsReceivedService::class)->updateAdvanceReceive($receipt, [
            'items' => [['id' => $item->id, 'product_id' => $this->product->id, 'received_qty' => 50, 'received_unit' => 'kg']],
        ], $this->admin->id));

        $this->assertSame($before, $this->inventoryEvidence());
        $this->assertNotNull($otherItem->fresh());
    }

    /** @return array{GoodsReceived, GoodsReceivedItem, StockBatch} */
    private function receipt(bool $pending = false): array
    {
        $receipt = GoodsReceived::factory()->create(['status' => 'approved', 'warehouse_id' => $this->warehouse->id, 'received_at' => today()]);
        $item = GoodsReceivedItem::factory()->create(['goods_received_id' => $receipt->id, 'product_id' => $this->product->id, 'received_qty' => 50, 'received_unit' => 'kg']);
        $batch = StockBatch::factory()->create([
            'goods_received_id' => $receipt->id, 'goods_received_item_id' => $item->id,
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'total_kg' => 50, 'purchase_grade' => 'U', 'grading_mode' => 'fixed_purchase_grade',
            'status' => $pending ? 'pending' : 'sorted', 'warehouse_receive_pending' => $pending,
        ]);
        if (! $pending) {
            StockMovement::factory()->create(['product_id' => $this->product->id, 'batch_id' => $batch->id, 'warehouse_id' => $this->warehouse->id, 'grade' => ProductGrade::Unsorted, 'type' => StockMovementType::In, 'quantity' => 50]);
        }

        return [$receipt, $item, $batch];
    }

    private function assertRejected(callable $call): void
    {
        try {
            $call();
            $this->fail('Expected legacy stock mutation to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertSame([LegacyStockMutationGuard::MESSAGE], $exception->errors()['inventory']);
        }
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function inventoryEvidence(): array
    {
        $evidence = [];
        foreach (['stock_movements', 'stock_batches', 'stock_adjustments', 'wastage_entries', 'daily_inventory_close_lines'] as $table) {
            $evidence[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        }

        return $evidence;
    }
}
