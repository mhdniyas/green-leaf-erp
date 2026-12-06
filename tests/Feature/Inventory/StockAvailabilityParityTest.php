<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Models\Product;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StockAvailabilityParityTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private Warehouse $warehouse;

    private User $user;

    private StockLedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->product = Product::factory()->create();
        $this->warehouse = Warehouse::factory()->create();
        $this->user = User::factory()->create();
        $this->ledger = app(StockLedgerService::class);
    }

    public function test_sorted_bulk_preserves_positive_fifo_lots_when_another_lot_is_negative(): void
    {
        $positive = $this->batch(BatchStatus::Sorted);
        $negative = $this->batch(BatchStatus::Sorted);
        $this->movement($positive, StockMovementType::In, 10);
        $this->movement($negative, StockMovementType::Out, 6);

        $this->assertExactAvailability(10, ProductGrade::GradeA, $this->warehouse);

        $movements = $this->ledger->recordWarehouseCreditOut(
            $this->product->id,
            $this->warehouse->id,
            ProductGrade::GradeA,
            10,
            $this->user->id,
            'Consume the positive FIFO lot',
        );
        $this->assertEquals(10, $movements->sum('quantity'));
        $this->assertExactAvailability(0, ProductGrade::GradeA, $this->warehouse);
    }

    public function test_pending_reversals_can_restore_more_than_the_original_receipt(): void
    {
        $batch = $this->batch(BatchStatus::Pending);
        $this->movement($batch, StockMovementType::In, 10);
        $this->movement($batch, StockMovementType::Out, 2);
        $this->movement($batch, StockMovementType::SaleReversal, 5);

        $this->assertExactAvailability(13, ProductGrade::GradeA, $this->warehouse);

        $movements = $this->ledger->recordWarehouseCreditOut(
            $this->product->id,
            $this->warehouse->id,
            ProductGrade::GradeA,
            13,
            $this->user->id,
            'Consume receipt and excess reversal balance',
        );
        $this->assertEquals(13, $movements->sum('quantity'));
        $this->assertExactAvailability(0, ProductGrade::GradeA, $this->warehouse);
    }

    public function test_bulk_uses_the_same_allocation_fifo_across_confirmed_batches_as_single_lookup(): void
    {
        $this->batch(BatchStatus::Sorted, 100);
        $pending = $this->batch(BatchStatus::Pending, 100);
        $this->movement($pending, StockMovementType::In, 100);
        $order = ShopOrder::factory()->approved()->create(['business_date' => today()]);
        ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_grade' => 'A',
            'approved_qty' => 20,
            'requested_qty' => 20,
            'sorting_status' => 'allocated',
            'unit' => 'kg',
        ]);

        $this->assertExactAvailability(100, ProductGrade::GradeA, $this->warehouse);
    }

    public function test_bulk_preserves_single_lookup_allocation_distribution_across_warehouses(): void
    {
        $otherWarehouse = Warehouse::factory()->create();
        $first = $this->batch(BatchStatus::Pending, 100);
        $second = $this->batch(BatchStatus::Pending, 100, $otherWarehouse);
        $this->movement($first, StockMovementType::In, 100);
        $this->movement($second, StockMovementType::In, 100);
        $order = ShopOrder::factory()->approved()->create(['business_date' => today()]);
        ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->product->id,
            'product_grade' => 'A',
            'approved_qty' => 20,
            'requested_qty' => 20,
            'sorting_status' => 'allocated',
            'unit' => 'kg',
        ]);

        $this->assertExactAvailability(80, ProductGrade::GradeA, $this->warehouse);
        $this->assertExactAvailability(100, ProductGrade::GradeA, $otherWarehouse);
    }

    public function test_legacy_mixed_aliases_have_the_same_exact_grade_availability(): void
    {
        $batch = $this->batch(BatchStatus::Sorted);
        foreach (['U', 'MIXED'] as $grade) {
            DB::table('stock_movements')->insert([
                'product_id' => $this->product->id,
                'batch_id' => $batch->id,
                'warehouse_id' => $this->warehouse->id,
                'created_by' => $this->user->id,
                'grade' => $grade,
                'type' => 'in',
                'quantity' => 6,
                'cost_per_unit' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertExactAvailability(12, ProductGrade::Unsorted, $this->warehouse);
        $this->assertExactAvailability(0, ProductGrade::GradeA, $this->warehouse);
        $this->ledger->recordWarehouseCreditOut(
            $this->product->id,
            $this->warehouse->id,
            ProductGrade::Unsorted,
            12,
            $this->user->id,
            'Consume legacy Mixed aliases',
        );
        $this->assertExactAvailability(0, ProductGrade::Unsorted, $this->warehouse);
    }

    public function test_closed_unconfirmed_and_deleted_batches_never_supply_availability(): void
    {
        $closed = $this->batch(BatchStatus::Closed);
        $unconfirmed = $this->batch(BatchStatus::Sorted);
        $unconfirmed->update(['warehouse_receive_pending' => true]);
        $deleted = $this->batch(BatchStatus::Sorted);
        foreach ([$closed, $unconfirmed, $deleted] as $batch) {
            $this->movement($batch, StockMovementType::In, 10);
        }
        DB::table('stock_batches')->where('id', $deleted->id)->update(['deleted_at' => now()]);

        $this->assertExactAvailability(0, ProductGrade::GradeA, $this->warehouse);
    }

    public function test_legacy_blank_pending_grade_is_mixed_in_both_lookups_and_deduction(): void
    {
        $batch = $this->batch(BatchStatus::Pending, 12);
        DB::table('stock_batches')->where('id', $batch->id)->update(['purchase_grade' => '']);

        $this->assertExactAvailability(12, ProductGrade::Unsorted, $this->warehouse);
        $this->assertExactAvailability(0, ProductGrade::GradeA, $this->warehouse);
        $movements = $this->ledger->recordWarehouseCreditOut(
            $this->product->id,
            $this->warehouse->id,
            ProductGrade::Unsorted,
            12,
            $this->user->id,
            'Consume legacy ungraded stock',
        );
        $this->assertEquals(12, $movements->sum('quantity'));
        $this->assertSame(['U'], $movements->pluck('grade')->map(fn (ProductGrade $grade): string => $grade->value)->unique()->all());
        $this->assertExactAvailability(0, ProductGrade::Unsorted, $this->warehouse);
    }

    public function test_bulk_pending_availability_uses_a_bounded_number_of_queries(): void
    {
        $products = Product::factory()->recycle($this->product->category)->count(10)->create();
        foreach ($products as $product) {
            StockBatch::factory()->count(2)->create([
                'product_id' => $product->id,
                'warehouse_id' => $this->warehouse->id,
                'created_by' => $this->user->id,
                'status' => BatchStatus::Pending,
                'warehouse_receive_pending' => false,
                'purchase_grade' => 'U',
                'total_kg' => 10,
                'received_at' => today(),
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $available = $this->ledger->availableLoadoutStockBreakdownsForProducts($products->modelKeys(), $this->warehouse->id);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(10, $available);
        foreach ($products as $product) {
            $this->assertEquals(20, $available[$product->id]['U']['grade_stock']);
        }
        $this->assertLessThan(15, count($queries), 'Bulk availability must avoid per-batch queries');
    }

    private function batch(BatchStatus $status, float $quantity = 0, ?Warehouse $warehouse = null): StockBatch
    {
        return StockBatch::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => ($warehouse ?? $this->warehouse)->id,
            'created_by' => $this->user->id,
            'status' => $status,
            'warehouse_receive_pending' => false,
            'purchase_grade' => 'A',
            'total_kg' => $quantity,
            'received_at' => today(),
        ]);
    }

    private function movement(StockBatch $batch, StockMovementType $type, float $quantity): void
    {
        StockMovement::factory()->create([
            'product_id' => $this->product->id,
            'warehouse_id' => $batch->warehouse_id,
            'batch_id' => $batch->id,
            'created_by' => $this->user->id,
            'type' => $type,
            'grade' => 'A',
            'quantity' => $quantity,
        ]);
    }

    private function assertExactAvailability(float $expected, ProductGrade $grade, Warehouse $warehouse): void
    {
        $single = $this->ledger->availableStockForProduct($this->product->id, $warehouse->id, $grade);
        $bulk = $this->ledger->availableLoadoutStockBreakdownsForProducts([$this->product->id], $warehouse->id);
        $this->assertEqualsWithDelta($expected, $single, 0.0005, 'Single lookup must preserve FIFO stock availability');
        $this->assertEqualsWithDelta($single, $bulk[$this->product->id][$grade->value]['grade_stock'], 0.0005, 'Bulk exact-grade availability must equal single lookup');
    }
}
