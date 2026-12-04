<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Actions\Inventory\ProcessBatchSortingAction;
use App\Actions\Inventory\ProcessPartialSegregationAction;
use App\Actions\Inventory\TransferGradeStockAction;
use App\DTOs\Inventory\SortingData;
use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Models\Category;
use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\StockLedgerService;
use App\Services\Purchasing\GoodsReceivedService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HistoricalStockInvarianceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $warehouse;

    private Warehouse $warehouse2;

    private Product $product;

    private Supplier $supplier;

    private StockMovementRepository $stockRepo;

    private StockLedgerService $ledgerService;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'inventory.stock.view', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'inventory.stock.adjust', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'warehouse.receive', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $role->givePermissionTo(['inventory.stock.view', 'inventory.stock.adjust', 'warehouse.receive']);

        $this->user = User::factory()->create();
        $this->user->assignRole($role);

        $this->warehouse = Warehouse::factory()->create(['name' => 'Central WH', 'code' => 'WH-C', 'is_active' => true]);
        $this->warehouse2 = Warehouse::factory()->create(['name' => 'North WH', 'code' => 'WH-N', 'is_active' => true]);
        $category = Category::factory()->create(['name' => 'Fruits', 'is_active' => true]);

        $this->product = Product::factory()->create([
            'category_id' => $category->id,
            'default_warehouse_id' => $this->warehouse->id,
            'name' => 'Thai Guava',
            'sku' => 'FRU-GUA-01',
            'unit' => 'kg',
            'is_active' => true,
        ]);

        $this->supplier = Supplier::factory()->create();
        $this->stockRepo = app(StockMovementRepository::class);
        $this->ledgerService = app(StockLedgerService::class);
    }

    private function createConfirmedPendingBatch(float $kg, string $receivedDate = '2026-12-03', ?Warehouse $wh = null): StockBatch
    {
        $wh ??= $this->warehouse;
        $batch = StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $wh->id,
            'created_by' => $this->user->id,
            'status' => BatchStatus::Pending->value,
            'warehouse_receive_pending' => false,
            'warehouse_confirmed_at' => now(),
            'warehouse_confirmed_by' => $this->user->id,
            'purchase_grade' => ProductGrade::Unsorted->value,
            'grading_mode' => 'sort_required',
            'total_kg' => $kg,
            'received_at' => $receivedDate,
        ]);

        $this->ledgerService->recordBatchReceiptIfMissing($batch, $this->user->id, now(), 'Confirmed test receipt');

        return $batch;
    }

    public function test_1_full_sorting_on_dec_4_preserves_dec_3_stock(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $batch = $this->createConfirmedPendingBatch(100.0, '2026-12-03');
        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));

        Carbon::setTestNow('2026-12-04 16:00:00');
        app(ProcessBatchSortingAction::class)->execute($batch, new SortingData(
            batchId: $batch->id,
            grades: [
                ['grade' => ProductGrade::GradeA, 'quantity' => 75.0],
                ['grade' => ProductGrade::GradeB, 'quantity' => 20.0],
                ['grade' => ProductGrade::Damage, 'quantity' => 5.0],
            ],
            notes: null,
        ), $this->user->id);

        // Dec 3 remains 100 kg Unsorted; Dec 4 reflects 75 A + 20 B = 95 kg
        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(100.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(95.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(75.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(20.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeB, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(0.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-04'));
    }

    public function test_2_partial_segregation_on_dec_4_preserves_dec_3_stock(): void
    {
        Carbon::setTestNow('2026-12-03 09:30:00');
        $batch = $this->createConfirmedPendingBatch(100.0, '2026-12-03');

        Carbon::setTestNow('2026-12-04 07:15:00');
        app(ProcessPartialSegregationAction::class)->execute(
            $batch,
            ProductGrade::GradeA,
            30.0,
            $this->user->id,
            'Partial seg on Dec 4',
            'seg-sub-001'
        );

        // Duplicate submission idempotency check
        app(ProcessPartialSegregationAction::class)->execute(
            $batch->fresh(),
            ProductGrade::GradeA,
            30.0,
            $this->user->id,
            'Partial seg on Dec 4',
            'seg-sub-001'
        );

        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(100.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-03'));

        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(70.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(30.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));
    }

    public function test_3_pending_batch_with_dec_3_sale_and_dec_4_sorting_remains_80_kg(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $batch = $this->createConfirmedPendingBatch(100.0, '2026-12-03');

        Carbon::setTestNow('2026-12-03 14:00:00');
        StockMovement::create([
            'batch_id' => $batch->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'grade' => ProductGrade::Unsorted->value,
            'type' => StockMovementType::Sale->value,
            'quantity' => 20.0,
            'cost_per_unit' => 10.0,
        ]);

        $this->assertEquals(80.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));

        Carbon::setTestNow('2026-12-04 15:00:00');
        app(ProcessBatchSortingAction::class)->execute($batch->fresh(), new SortingData(
            batchId: $batch->id,
            grades: [
                ['grade' => ProductGrade::GradeA, 'quantity' => 80.0],
            ],
            notes: null,
        ), $this->user->id);

        $this->assertEquals(80.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(80.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(80.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));
    }

    public function test_4_graded_to_mixed_transfer_on_dec_4_preserves_dec_3_stock(): void
    {
        Carbon::setTestNow('2026-12-03 08:00:00');
        $batch = StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'warehouse_confirmed_at' => now(),
            'purchase_grade' => ProductGrade::GradeA->value,
            'grading_mode' => 'fixed_purchase_grade',
            'total_kg' => 100.0,
            'received_at' => '2026-12-03',
        ]);
        StockMovement::create([
            'batch_id' => $batch->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'grade' => ProductGrade::GradeA->value,
            'type' => StockMovementType::In->value,
            'quantity' => 100.0,
            'cost_per_unit' => 10.0,
        ]);

        Carbon::setTestNow('2026-12-04 17:00:00');
        app(TransferGradeStockAction::class)->execute(
            $this->product,
            $this->warehouse,
            ProductGrade::GradeA,
            ProductGrade::Unsorted,
            30.0,
            $this->user->id,
            $batch,
            'Regrade to mixed',
            'tx-sub-001'
        );

        // Dec 3 remains 100 kg Grade A (no phantom +30 kg)
        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(100.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-03'));

        // Dec 4 shows 70 A + 30 Unsorted = 100 kg
        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(70.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(30.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-04'));
    }

    public function test_5_unconfirmed_receipt_confirmed_on_dec_4_does_not_alter_dec_3(): void
    {
        Carbon::setTestNow('2026-12-03 20:00:00');
        $batch = StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'status' => BatchStatus::Pending->value,
            'warehouse_receive_pending' => true,
            'purchase_grade' => ProductGrade::Unsorted->value,
            'grading_mode' => 'sort_required',
            'total_kg' => 75.0,
            'received_at' => '2026-12-03',
        ]);

        $this->assertEquals(0.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->actingAs($this->user)->post(route('warehouse.receiver.confirm', $batch), [
            'warehouse_id' => $this->warehouse->id,
        ])->assertRedirect();

        // Dec 3 remains 0 kg; Dec 4 gets +75 kg
        $this->assertEquals(0.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(75.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
    }

    public function test_6_allocated_to_loaded_order_transition_on_dec_4_preserves_dec_3_available_stock(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $batch = $this->createConfirmedPendingBatch(100.0, '2026-12-03');

        $shop = Shop::factory()->create();
        $order = ShopOrder::factory()->create([
            'shop_id' => $shop->id,
            'business_date' => '2026-12-03',
            'state' => 'approved',
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->product->id,
            'requested_qty' => 25.0,
            'approved_qty' => 25.0,
            'unit' => 'kg',
            'sorting_status' => 'allocated',
        ]);

        // Dec 3 shows 100 - 25 allocated = 75 kg
        $this->assertEquals(75.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));

        // On Dec 4, order item is loaded (OUT movement created on Dec 4 + status -> loaded)
        Carbon::setTestNow('2026-12-04 11:00:00');
        StockMovement::create([
            'batch_id' => $batch->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'shop_order_item_id' => $item->id,
            'created_by' => $this->user->id,
            'grade' => ProductGrade::Unsorted->value,
            'type' => StockMovementType::Out->value,
            'quantity' => 25.0,
            'cost_per_unit' => 10.0,
        ]);
        $item->update(['sorting_status' => 'loaded', 'loaded_qty' => 25.0]);

        // Dec 3 remains 75 kg; Dec 4 is also 75 kg (no double deduction)
        $this->assertEquals(75.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(75.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
    }

    public function test_7_later_reversals_and_deletions_preserve_earlier_history(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00');
        $grn = GoodsReceived::create([
            'grn_number' => 'GRN-ADV-HIST-1',
            'warehouse_id' => $this->warehouse->id,
            'supplier_id' => $this->supplier->id,
            'received_by' => $this->user->id,
            'received_at' => '2026-12-03',
            'status' => 'received',
            'is_advance_receive' => true,
            'receipt_type' => 'warehouse_advance',
            'advance_cleared' => false,
            'advance_balance_kg' => 100.0,
        ]);
        $grnItem = GoodsReceivedItem::create([
            'goods_received_id' => $grn->id,
            'product_id' => $this->product->id,
            'received_qty' => 100.0,
            'purchased_qty' => 100.0,
            'variance' => 0.0,
            'grade' => 'U',
            'grading_mode' => 'sort_required',
            'received_unit' => 'kg',
        ]);
        $batch = $this->createConfirmedPendingBatch(100.0, '2026-12-03');
        $batch->update(['goods_received_id' => $grn->id, 'goods_received_item_id' => $grnItem->id]);

        Carbon::setTestNow('2026-12-03 15:00:00');
        $seg = app(ProcessPartialSegregationAction::class)->execute($batch, ProductGrade::GradeA, 40.0, $this->user->id);
        $childBatch = $seg['child'];

        // On Dec 3: 60 U + 40 A = 100 kg
        $this->assertEquals(60.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(40.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-03'));

        // On Dec 4: reverse partial segregation, then delete advance receipt
        Carbon::setTestNow('2026-12-04 10:00:00');
        app(ProcessPartialSegregationAction::class)->reverse($childBatch, 40.0, $this->user->id);

        $this->assertEquals(100.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(0.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));

        Carbon::setTestNow('2026-12-04 12:00:00');
        app(GoodsReceivedService::class)->deleteAdvanceReceive($grn->fresh(), $this->user->id);

        // Dec 3 historical breakdown is completely preserved!
        $this->assertEquals(60.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(40.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-03'));
        // Dec 4 shows 0 after cancellation
        $this->assertEquals(0.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-04'));
    }

    public function test_8_advancing_clock_alone_changes_nothing_and_warehouses_stay_isolated(): void
    {
        Carbon::setTestNow('2026-12-03 08:00:00');
        $this->createConfirmedPendingBatch(50.0, '2026-12-03', $this->warehouse);
        $this->createConfirmedPendingBatch(25.0, '2026-12-03', $this->warehouse2);

        foreach (['2026-12-03 09:00:00', '2026-12-03 18:00:00', '2026-12-03 23:59:00', '2026-12-04 09:00:00', '2026-12-04 20:00:00'] as $t) {
            Carbon::setTestNow($t);
            $this->assertEquals(50.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
            $this->assertEquals(25.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse2->id, '2026-12-03'));
        }
    }

    public function test_backfill_command_is_idempotent_and_repairs_legacy_partial_segregation(): void
    {
        // Simulate legacy data: Dec 3 pending batch created without IN movement, partially segregated on Dec 4
        Carbon::setTestNow('2026-12-03 09:00:00');
        $legacyParent = StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'status' => BatchStatus::Pending->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => ProductGrade::Unsorted->value,
            'grading_mode' => 'sort_required',
            'total_kg' => 60.0, // mutated down from 100.0
            'received_at' => '2026-12-03',
        ]);

        Carbon::setTestNow('2026-12-04 08:00:00');
        $legacyChild = StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'parent_batch_id' => $legacyParent->id,
            'created_by' => $this->user->id,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => ProductGrade::GradeA->value,
            'grading_mode' => 'fixed_purchase_grade',
            'total_kg' => 40.0,
            'received_at' => '2026-12-03',
        ]);
        StockMovement::create([
            'batch_id' => $legacyChild->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->user->id,
            'grade' => ProductGrade::GradeA->value,
            'type' => StockMovementType::In->value,
            'quantity' => 40.0,
            'cost_per_unit' => 10.0,
        ]);

        // Dry run creates 0 movements
        $this->artisan('inventory:backfill-historical-ledger --dry-run')->assertSuccessful();
        $this->assertEquals(1, StockMovement::count());

        // Real run repairs Dec 3 (100 kg) and Dec 4 (60 U + 40 A = 100 kg)
        $this->artisan('inventory:backfill-historical-ledger')->assertSuccessful();
        $this->assertEquals(100.0, $this->stockRepo->currentStockForProduct($this->product->id, $this->warehouse->id, '2026-12-03'));
        $this->assertEquals(60.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, '2026-12-04'));
        $this->assertEquals(40.0, $this->stockRepo->stockForProductAndGrade($this->product->id, ProductGrade::GradeA, $this->warehouse->id, '2026-12-04'));

        // Re-run creates 0 duplicates
        $countAfterFirst = StockMovement::count();
        $this->artisan('inventory:backfill-historical-ledger')->assertSuccessful();
        $this->assertEquals($countAfterFirst, StockMovement::count());
    }
}
