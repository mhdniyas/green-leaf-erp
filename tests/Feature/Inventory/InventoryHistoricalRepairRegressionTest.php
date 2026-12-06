<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ProcessBatchSortingAction;
use App\DTOs\Inventory\SortingData;
use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\WastageReason;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WastageEntry;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockLedgerService;
use App\Services\Pricing\PriceBoardService;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InventoryHistoricalRepairRegressionTest extends TestCase
{
    use AssertsRetiredStockWrites;
    use RefreshDatabase;

    private Product $product;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new DateTimeImmutable('2026-12-03 09:00:00'));
        $this->user = User::factory()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->product = Product::factory()->create(['default_warehouse_id' => $this->warehouse->id]);
        $this->mock(PriceBoardService::class)->shouldReceive('refreshWholesalePricesForProducts')->andReturnNull();
    }

    private function batch(array $attributes = []): StockBatch
    {
        return StockBatch::factory()->create(array_merge([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id, 'purchase_grade' => 'U', 'grading_mode' => 'sort_required',
            'status' => BatchStatus::Pending, 'warehouse_receive_pending' => false,
            'warehouse_confirmed_at' => now(), 'received_at' => '2026-12-03', 'total_kg' => 100,
        ], $attributes));
    }

    private function movement(StockBatch $batch, string $type, string $grade, float $quantity): void
    {
        StockMovement::create([
            'batch_id' => $batch->id, 'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id, 'created_by' => $this->user->id,
            'type' => $type, 'grade' => $grade, 'quantity' => $quantity, 'cost_per_unit' => 10,
        ]);
    }

    private function stock(string $date): float
    {
        return app(StockMovementRepository::class)->currentStockForProduct($this->product->id, $this->warehouse->id, $date);
    }

    private function backfill(): void
    {
        $before = $this->stockWriteEvidence();
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $this->assertEquals($before, $this->stockWriteEvidence());
        $this->assertRetiredStockCommand('inventory:backfill-historical-ledger');
    }

    public function test_backfill_does_not_double_subtract_new_sorting(): void
    {
        $batch = $this->batch();
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($batch, $this->user->id, now());
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        app(ProcessBatchSortingAction::class)->execute($batch, new SortingData($batch->id,
            [['grade' => ProductGrade::GradeA, 'quantity' => 100.0]], null), $this->user->id);
        $this->assertEquals(100, $this->stock('2026-12-04'));
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_backfill_repairs_legacy_graded_to_mixed_transfer(): void
    {
        $parent = $this->batch(['status' => BatchStatus::Sorted, 'purchase_grade' => 'A', 'grading_mode' => 'fixed_purchase_grade', 'total_kg' => 70]);
        $this->movement($parent, 'in', 'A', 100);
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $this->movement($parent, 'out', 'A', 30);
        $this->batch(['parent_batch_id' => $parent->id, 'total_kg' => 30]);
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_backfill_excludes_post_sort_sale_from_original_receipt(): void
    {
        $batch = $this->batch();
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $batch->update(['status' => BatchStatus::Sorted, 'sorted_at' => now()]);
        $this->movement($batch, 'in', 'A', 100);
        $this->travelTo(new DateTimeImmutable('2026-12-05 10:00:00'));
        $this->movement($batch, 'sale', 'A', 20);
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_backfill_does_not_double_count_full_sort_damage(): void
    {
        $batch = $this->batch();
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $batch->update(['status' => BatchStatus::Sorted, 'sorted_at' => now()]);
        $this->movement($batch, 'in', 'A', 95);
        WastageEntry::create([
            'batch_id' => $batch->id, 'product_id' => $this->product->id,
            'recorded_by' => $this->user->id, 'grade' => ProductGrade::Damage->value,
            'quantity' => 5, 'cost_per_kg' => 10, 'reason' => WastageReason::SortingDamage,
            'wastage_date' => '2026-12-04', 'notes' => "Auto-recorded from sorting batch {$batch->reference}",
        ]);
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_legacy_sorting_backfills_receipt_when_source_and_destination_grades_match(): void
    {
        $batch = $this->batch(['purchase_grade' => 'A']);
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $batch->update(['status' => BatchStatus::Sorted, 'sorted_at' => now()]);
        $this->movement($batch, 'in', 'A', 100);
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_backfill_preserves_legacy_fully_segregated_parent_closed_at_child_creation(): void
    {
        $parent = $this->batch(['total_kg' => 0]);
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $child = $this->batch([
            'parent_batch_id' => $parent->id, 'purchase_grade' => 'A',
            'grading_mode' => 'fixed_purchase_grade', 'status' => BatchStatus::Sorted,
        ]);
        $this->movement($child, 'in', 'A', 100);
        $parent->update(['status' => BatchStatus::Closed, 'sorted_at' => now()]);
        $beforeReports = [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')];
        $this->backfill();
        $this->assertSame($beforeReports, [$this->stock('2026-12-03'), $this->stock('2026-12-04'), $this->stock('2026-12-05')]);

    }

    public function test_later_not_available_status_preserves_old_allocation(): void
    {
        $batch = $this->batch();
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($batch, $this->user->id, now());
        $order = ShopOrder::factory()->approved()->create(['business_date' => '2026-12-03']);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id, 'product_id' => $this->product->id,
            'product_grade' => 'U', 'requested_qty' => 20, 'approved_qty' => 20,
            'unit' => 'KG', 'sorting_status' => 'allocated', 'locked_selling_price' => 50,
        ]);
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $item->update(['sorting_status' => 'not_available']);
        $this->assertEquals(80, $this->stock('2026-12-03'));
    }

    public function test_allocation_quantity_order_changes_and_deletion_preserve_history(): void
    {
        $batch = $this->batch();
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($batch, $this->user->id, now());
        $order = ShopOrder::factory()->approved()->create(['business_date' => '2026-12-03']);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id, 'product_id' => $this->product->id,
            'requested_qty' => 20, 'approved_qty' => 20, 'unit' => 'KG', 'sorting_status' => 'allocated',
        ]);
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $item->update(['approved_qty' => 10]);
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $item->delete();
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $item->restore();
        $order->update(['state' => 'rejected', 'business_date' => '2026-12-04']);
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $order->delete();
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $this->assertEquals(100, $this->stock('2026-12-04'));
    }

    public function test_later_allocation_does_not_deduct_stock_before_allocation(): void
    {
        $batch = $this->batch();
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($batch, $this->user->id, now());
        $order = ShopOrder::factory()->approved()->create(['business_date' => '2026-12-03']);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id, 'product_id' => $this->product->id,
            'requested_qty' => 20, 'approved_qty' => 20, 'unit' => 'KG', 'sorting_status' => 'pending',
        ]);
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $item->update(['sorting_status' => 'allocated']);
        $this->assertEquals(100, $this->stock('2026-12-03'));
    }

    public function test_first_change_to_a_legacy_allocation_preserves_its_last_known_state(): void
    {
        $batch = $this->batch();
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($batch, $this->user->id, now());
        $order = ShopOrder::factory()->approved()->create(['business_date' => '2026-12-03']);
        $item = ShopOrderItem::withoutEvents(fn () => ShopOrderItem::create([
            'shop_order_id' => $order->id, 'product_id' => $this->product->id,
            'requested_qty' => 20, 'approved_qty' => 20, 'unit' => 'KG', 'sorting_status' => 'allocated',
        ]));
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        $item->update(['sorting_status' => 'not_available', 'approved_qty' => 10]);
        $this->assertEquals(80, $this->stock('2026-12-03'));
        $this->assertDatabaseHas('stock_allocation_history', [
            'shop_order_item_id' => $item->id, 'quantity' => 20, 'source' => 'legacy_baseline',
            'created_at' => '2026-12-03 09:00:00', 'recorded_at' => '2026-12-04 10:00:00',
        ]);
    }

    public function test_repeated_admin_empty_and_backfill_do_not_resurrect_old_stock(): void
    {
        Role::findOrCreate('admin', 'web');
        $this->user->assignRole('admin');
        $this->batch();
        $this->assertEquals(100, $this->stock('2026-12-03'));
        $this->travelTo(new DateTimeImmutable('2026-12-04 10:00:00'));
        app(StockAdjustmentService::class)->emptyWarehouse($this->warehouse, today()->toDateString(), $this->user->id);
        $this->assertEquals(0, $this->stock('2026-12-04'));
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $this->assertEquals(0, $this->stock('2026-12-04'));
        $this->assertEquals(100, $this->stock('2026-12-03'));

        $this->travelTo(new DateTimeImmutable('2026-12-05 10:00:00'));
        $newBatch = $this->batch(['received_at' => '2026-12-05', 'total_kg' => 40]);
        app(StockLedgerService::class)->recordBatchReceiptIfMissing($newBatch, $this->user->id, now());
        $this->assertEquals(40, $this->stock('2026-12-05'));
        $this->travelTo(new DateTimeImmutable('2026-12-06 10:00:00'));
        app(StockAdjustmentService::class)->emptyWarehouse($this->warehouse, today()->toDateString(), $this->user->id);
        $this->assertEquals(0, $this->stock('2026-12-06'));
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $count = StockMovement::count();
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $this->assertSame($count, StockMovement::count());
        $this->assertEquals(0, $this->stock('2026-12-06'));
        $this->assertEquals(40, $this->stock('2026-12-05'));
        $this->assertEquals(0, $this->stock('2026-12-04'));
        $this->assertEquals(100, $this->stock('2026-12-03'));
    }
}
