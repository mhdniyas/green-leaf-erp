<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\Inventory\ProductGrade;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PhysicalCountMovementCutoffTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    private User $user;

    private Warehouse $warehouse;

    private StockAdjustmentService $counts;

    private StockLedgerService $ledger;

    private StockMovementRepository $report;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(10, 0, 0));
        $this->product = Product::factory()->create();
        $this->user = User::factory()->create();
        $this->warehouse = Warehouse::factory()->create(['is_active' => true]);
        $this->counts = app(StockAdjustmentService::class);
        $this->ledger = app(StockLedgerService::class);
        $this->report = app(StockMovementRepository::class);
    }

    public function test_same_second_receipt_after_count_is_included_once(): void
    {
        $adjustment = $this->recordCount(0, 10);
        $this->assertNotNull($adjustment->movement_cutoff_id);
        $this->assertEquals(10, $this->reported());
        $this->receive(1);
        $this->assertMatches(11);
    }

    public function test_same_second_deduction_after_count_is_included_once(): void
    {
        $this->recordCount(0, 10);
        $this->ledger->recordWarehouseCreditOut(
            $this->product->id, $this->warehouse->id, ProductGrade::Unsorted, 2, $this->user->id, 'Same-second deduction',
        );
        $this->assertMatches(8);
    }

    public function test_repeated_counts_exclude_their_own_movements_and_allow_later_same_second_receipts(): void
    {
        $first = $this->recordCount(0, 10);
        $second = $this->recordCount(10, 15);
        $this->assertGreaterThan($first->movement_cutoff_id, $second->movement_cutoff_id);
        $this->assertMatches(15);
        $this->receive(2);
        $this->assertMatches(17);
    }

    public function test_legacy_null_cutoff_retains_timestamp_behavior(): void
    {
        StockAdjustment::create([
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'grade' => 'U',
            'created_by' => $this->user->id,
            'business_date' => today(),
            'system_qty' => 0,
            'counted_qty' => 10,
            'variance_qty' => 10,
            'category' => 'old_stock',
            'notes' => 'Legacy count without movement ordering evidence',
        ]);
        $this->receive(1);
        $this->assertEquals(10, $this->reported());
    }

    public function test_later_inserted_backdated_movement_remains_before_the_count_cutoff(): void
    {
        $adjustment = $this->recordCount(0, 10);
        $batch = StockMovement::findOrFail($adjustment->movement_cutoff_id)->batch;
        $older = new StockMovement([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'batch_id' => $batch->id, 'grade' => 'U', 'type' => 'in', 'quantity' => 2,
            'cost_per_unit' => 0, 'created_by' => $this->user->id, 'notes' => 'Older evidenced receipt',
        ]);
        $older->created_at = now()->subDay();
        $older->updated_at = now()->subDay();
        $older->save();
        $this->assertGreaterThan($adjustment->movement_cutoff_id, $older->id);
        $this->assertEquals(10, $this->reported());
    }

    public function test_second_reset_supersedes_prior_grade_counts_and_accepts_same_second_recount(): void
    {
        $this->recordCount(0, 10, 'A');
        $this->recordCount(0, 5, 'U');
        $this->assertEquals(15, $this->report->currentStockForProduct($this->product->id, $this->warehouse->id));
        $this->counts->emptyWarehouse($this->warehouse, today()->toDateString(), $this->user->id);
        $this->assertEquals(0, $this->report->currentStockForProduct($this->product->id, $this->warehouse->id));
        foreach ([ProductGrade::GradeA, ProductGrade::Unsorted] as $grade) {
            $this->assertEquals(0, $this->ledger->availableStockForProduct($this->product->id, $this->warehouse->id, $grade));
        }
        $this->recordCount(0, 12);
        $this->assertMatches(12);
        $this->receive(1);
        $this->assertMatches(13);
    }

    public function test_catalog_report_bounds_durable_cutoff_queries_across_191_products(): void
    {
        $secondWarehouse = Warehouse::factory()->create(['is_active' => true]);
        $productIds = [$this->product->id];
        for ($index = 1; $index < 191; $index++) {
            $product = $this->product->replicate(['public_uuid']);
            $product->name = 'Cutoff product '.$index;
            $product->sku = 'CUTOFF-'.$index;
            $product->save();
            $productIds[] = $product->id;
        }

        $baselines = [];
        foreach ($productIds as $productId) {
            foreach ([$this->warehouse->id, $secondWarehouse->id] as $warehouseId) {
                foreach ([null, 'A', 'B', 'C', 'U', 'DMG'] as $grade) {
                    $baselines[] = [
                        'product_id' => $productId,
                        'warehouse_id' => $warehouseId,
                        'grade' => $grade,
                        'created_by' => $this->user->id,
                        'business_date' => today()->toDateString(),
                        'system_qty' => 0,
                        'counted_qty' => $warehouseId === $this->warehouse->id && $grade === 'U' ? 1 : 0,
                        'variance_qty' => 0,
                        'category' => 'old_stock',
                        'notes' => 'Durable baseline fixture',
                        'movement_cutoff_id' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
        }
        foreach (array_chunk($baselines, 100) as $chunk) {
            DB::table('stock_adjustments')->insert($chunk);
        }

        $all = $this->report->currentStockByProductAndGrade(today()->toDateString(), productIds: $productIds);
        $this->assertCount(191, $all);
        $this->assertEquals(191, $all->sum('current_stock'));
        $this->assertSame(['U'], $all->pluck('grade')->unique()->values()->all());
        $selected = $this->report->currentStockByProductAndGrade(today()->toDateString(), $this->warehouse->id, productIds: $productIds);
        $this->assertEquals(191, $selected->sum('current_stock'));
        $this->assertEmpty($this->report->currentStockByProductAndGrade(today()->toDateString(), $secondWarehouse->id, productIds: $productIds));
    }

    public function test_reset_clears_offsetting_grade_balances_even_when_product_total_is_zero(): void
    {
        foreach (['A' => 10, 'U' => -10] as $grade => $quantity) {
            StockAdjustment::create([
                'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
                'grade' => $grade, 'created_by' => $this->user->id, 'business_date' => today(),
                'system_qty' => 0, 'counted_qty' => $quantity, 'variance_qty' => $quantity,
                'category' => 'old_stock', 'notes' => 'Legacy offsetting grade baseline',
            ]);
        }
        $before = $this->report->currentStockByProductAndGrade(today()->toDateString(), $this->warehouse->id);
        $this->assertCount(2, $before);
        $this->assertEquals(0, $before->sum('current_stock'));
        $this->counts->emptyWarehouse($this->warehouse, today()->toDateString(), $this->user->id);
        $this->assertEmpty($this->report->currentStockByProductAndGrade(today()->toDateString(), $this->warehouse->id));
    }

    private function recordCount(float $system, float $physical, string $grade = 'U'): StockAdjustment
    {
        return $this->counts->reconcile(
            $this->product, $system, $physical, today()->toDateString(), 'Physical count fixture', $this->user->id, $this->warehouse->id, $grade,
        );
    }

    private function receive(float $quantity): void
    {
        $this->ledger->recordWarehouseCreditIn(
            $this->product->id, $this->warehouse->id, ProductGrade::Unsorted, $quantity, 20, $this->user->id, 'Independent receipt',
        );
    }

    private function reported(): float
    {
        return $this->report->stockForProductAndGrade($this->product->id, ProductGrade::Unsorted, $this->warehouse->id, today()->toDateString());
    }

    private function assertMatches(float $quantity): void
    {
        $this->assertEquals($quantity, $this->reported());
        $this->assertEquals($quantity, $this->ledger->availableStockForProduct($this->product->id, $this->warehouse->id, ProductGrade::Unsorted));
    }
}
