<?php

namespace Tests\Feature\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\InventoryEmptyProcess;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Inventory\StockLedgerService;
use App\Services\Warehouse\WarehouseCreditNoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhysicalCountAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_then_grade_counts_match_report_selector_and_credit_note(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setTime(10, 0));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        $product = Product::factory()->create(['is_active' => true, 'unit' => 'kg']);
        $oldBatch = StockBatch::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'status' => BatchStatus::Pending,
            'warehouse_receive_pending' => false,
            'total_kg' => 50,
            'cost_per_kg' => 20,
        ]);
        $date = today()->toDateString();
        $this->actingAs($user)->post(route('inventory.stock.warehouses.empty', $warehouse), [
            'business_date' => $date,
            'confirmation_code' => today()->format('dmy'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(BatchStatus::Closed, $oldBatch->fresh()->status);
        $this->travel(1)->seconds();
        $this->actingAs($user);
        foreach (['A' => 600, 'U' => 225] as $grade => $quantity) {
            $this->post(route('inventory.stock.adjustments.store', $product), [
                'warehouse_id' => $warehouse->id, 'grade' => $grade,
                'business_date' => $date, 'system_qty' => 0, 'counted_qty' => $quantity,
            ])->assertSessionHasNoErrors()->assertRedirect();
        }
        $report = $this->get(route('inventory.stock.index', ['date' => $date, 'warehouse_id' => $warehouse->id]))->assertOk();
        $grades = $report->viewData('stock')->getCollection()[$product->id]->pluck('current_stock', 'grade');
        $this->assertEquals(600, $grades['A']);
        $this->assertEquals(225, $grades['U']);

        $token = $this->postJson(route('admin.cashbook.credit-notes.inventory-selector.prepare'), [
            'module' => 'warehouse',
            'return_url' => route('admin.cashbook.warehouse-credit-notes.create', [], false),
            'context' => ['warehouse_id' => $warehouse->id, 'movement_direction' => 'out'],
            'form_state' => ['rows' => []],
        ])->assertOk()->json('token');
        $this->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token, 'warehouse_id' => $warehouse->id]))
            ->assertOk()->assertJsonPath('items.0.available_stock', 825)
            ->assertJsonPath('items.0.grade_stock.A', 600)->assertJsonPath('items.0.grade_stock.U', 225);
        $this->postJson(route('admin.cashbook.warehouse-credit-notes.stock-availability.bulk'), [
            'warehouse_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'grade' => 'A'], ['product_id' => $product->id, 'grade' => 'U']],
        ])->assertOk()->assertJsonPath("items.{$product->id}:A.available_qty", 600)
            ->assertJsonPath("items.{$product->id}:U.available_qty", 225);
        $this->assertSame(BatchStatus::Closed, $oldBatch->fresh()->status);
        $this->travel(1)->seconds();
        $payload = [
            'warehouse_id' => $warehouse->id, 'grade' => 'A',
            'business_date' => $date, 'system_qty' => 600, 'counted_qty' => 500,
        ];
        $this->post(route('inventory.stock.adjustments.store', $product), $payload)->assertSessionHasNoErrors();
        $this->postJson(route('inventory.stock.adjustments.store', $product), $payload)->assertUnprocessable();
        $this->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token]))
            ->assertOk()->assertJsonPath('items.0.available_stock', 725)
            ->assertJsonPath('items.0.grade_stock.A', 500)->assertJsonPath('items.0.grade_stock.U', 225);
        $report = $this->get(route('inventory.stock.index', ['date' => $date, 'warehouse_id' => $warehouse->id]))->assertOk();
        $this->assertEquals(725, $report->viewData('stock')->getCollection()[$product->id]->sum('current_stock'));

        $adjustmentsBeforeRetry = StockAdjustment::count();
        $movementsBeforeRetry = StockMovement::count();
        $payload['system_qty'] = 500;
        $this->post(route('inventory.stock.adjustments.store', $product), $payload)->assertSessionHasNoErrors();
        $this->assertSame($adjustmentsBeforeRetry, StockAdjustment::count());
        $this->assertSame($movementsBeforeRetry, StockMovement::count());

        $this->travel(1)->day();
        $service = app(WarehouseCreditNoteService::class);
        $note = $service->createDraft([
            'warehouse_id' => $warehouse->id,
            'business_date' => today()->toDateString(),
            'reason' => WarehouseCreditReason::StockReturn->value,
            'items' => [[
                'product_id' => $product->id, 'grade' => 'A', 'inventory_action' => 'out',
                'unit' => 'kg', 'quantity' => 100, 'valuation_rate' => 0,
            ]],
        ], $user);
        $finalized = $service->finalize($note, $user);
        $repo = app(StockMovementRepository::class);
        $ledger = app(StockLedgerService::class);
        $this->assertEquals(625, $repo->currentStockForProduct($product->id, $warehouse->id, today()->toDateString()));
        $this->assertEquals(400, $ledger->availableStockForProduct($product->id, $warehouse->id, ProductGrade::GradeA));
        $this->assertEquals(225, $ledger->availableStockForProduct($product->id, $warehouse->id, ProductGrade::Unsorted));
        $this->assertEquals(725, $repo->currentStockForProduct($product->id, $warehouse->id, $date));

        $this->travel(1)->day();
        $service->void($finalized, 'Physical count flow reversal test', $user);
        $this->assertEquals(725, $repo->currentStockForProduct($product->id, $warehouse->id, today()->toDateString()));
        $this->assertEquals(500, $ledger->availableStockForProduct($product->id, $warehouse->id, ProductGrade::GradeA));
        $this->assertEquals(225, $ledger->availableStockForProduct($product->id, $warehouse->id, ProductGrade::Unsorted));
        $this->assertEquals(725, $repo->currentStockForProduct($product->id, $warehouse->id, $date));
    }

    public function test_count_requires_warehouse_and_grade(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));
        $product = Product::factory()->create();
        $this->actingAs($user)->postJson(route('inventory.stock.adjustments.store', $product), [
            'business_date' => today()->toDateString(), 'system_qty' => 0, 'counted_qty' => 25,
        ])->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id', 'grade']);
    }

    public function test_count_rejects_a_warehouse_outside_the_actors_scope(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('inventory.product.view'));
        $user->givePermissionTo(Permission::findOrCreate('inventory.stock.adjust'));
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        $product = Product::factory()->create();
        $this->actingAs($user)->postJson(route('inventory.stock.adjustments.store', $product), [
            'warehouse_id' => $warehouse->id, 'grade' => 'U',
            'business_date' => today()->toDateString(), 'system_qty' => 0, 'counted_qty' => 25,
        ])->assertForbidden();
        $this->assertDatabaseCount('stock_adjustments', 0);
    }

    public function test_counts_wait_until_global_reset_finishes(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));
        $warehouse = Warehouse::factory()->create(['is_active' => true]);
        $product = Product::factory()->create();
        InventoryEmptyProcess::create(['status' => 'running', 'total_records' => 1, 'started_by' => $user->id]);
        $this->actingAs($user)->postJson(route('inventory.stock.adjustments.store', $product), [
            'warehouse_id' => $warehouse->id, 'grade' => 'U',
            'business_date' => today()->toDateString(), 'system_qty' => 0, 'counted_qty' => 25,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_count_rejects_an_inactive_warehouse(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('admin'));
        $warehouse = Warehouse::factory()->create(['is_active' => false]);
        $product = Product::factory()->create();
        $this->actingAs($user)->postJson(route('inventory.stock.adjustments.store', $product), [
            'warehouse_id' => $warehouse->id, 'grade' => 'U',
            'business_date' => today()->toDateString(), 'system_qty' => 0, 'counted_qty' => 25,
        ])->assertUnprocessable();
        $this->assertDatabaseCount('stock_adjustments', 0);
    }

    public function test_physical_count_audit_reports_legacy_mismatch_without_mutating_records(): void
    {
        $user = User::factory()->create();
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $batch = StockBatch::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'status' => BatchStatus::Closed,
            'warehouse_receive_pending' => false,
        ]);
        $count = StockAdjustment::create([
            'product_id' => $product->id,
            'warehouse_id' => null,
            'grade' => null,
            'created_by' => $user->id,
            'business_date' => today()->toDateString(),
            'system_qty' => 0,
            'counted_qty' => 825,
            'variance_qty' => 825,
            'category' => 'old_stock',
            'notes' => 'Legacy count fixture',
        ]);
        $movement = StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_id' => $batch->id,
            'grade' => 'A',
            'type' => StockMovementType::In,
            'quantity' => 825,
            'notes' => 'Old stock adjustment #'.$count->id.': Legacy count fixture',
        ]);
        $before = [$count->fresh()->getRawOriginal(), $movement->fresh()->getRawOriginal(), $batch->fresh()->getRawOriginal()];

        $this->artisan('inventory:audit-physical-counts')
            ->expectsOutput('Count #'.$count->id.' product #'.$product->id.' missing warehouse or grade, batch unavailable')
            ->expectsOutput('1 counts require reconciliation review. Read-only audit completed.')
            ->assertSuccessful();

        $this->assertSame($before, [$count->fresh()->getRawOriginal(), $movement->fresh()->getRawOriginal(), $batch->fresh()->getRawOriginal()]);
        $this->assertDatabaseCount('stock_adjustments', 1);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseCount('stock_batches', 1);
    }
}
