<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Exports\Inventory\StockLevelsExport;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StockPageOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::firstOrCreate(['name' => 'inventory.product.view', 'guard_name' => 'web']);
        Permission::firstOrCreate(['name' => 'inventory.stock.adjust', 'guard_name' => 'web']);
        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $adminRole->givePermissionTo(['inventory.product.view', 'inventory.stock.adjust']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole($adminRole);

        $this->warehouseA = Warehouse::factory()->create(['name' => 'Alpha WH', 'code' => 'WH-A', 'is_active' => true]);
        $this->warehouseB = Warehouse::factory()->create(['name' => 'Beta WH', 'code' => 'WH-B', 'is_active' => true]);
        $this->category = Category::factory()->create(['name' => 'Vegetables', 'is_active' => true]);
    }

    public function test_stock_page_renders_and_invalidates_cache_on_movement(): void
    {
        $product = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'Tomatoes',
            'sku' => '101',
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['date' => '2026-12-01']))
            ->assertOk()
            ->assertSee('Tomatoes');

        $batch = StockBatch::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouseA->id,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'total_kg' => 42.5,
        ]);

        StockMovement::create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouseA->id,
            'batch_id' => $batch->id,
            'grade' => ProductGrade::GradeA->value,
            'type' => StockMovementType::In->value,
            'quantity' => 42.5,
            'cost_per_unit' => 10.0,
            'created_by' => $this->admin->id,
            'created_at' => '2026-12-01 08:00:00',
        ]);

        $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['date' => '2026-12-01']))
            ->assertOk()
            ->assertSee('42.50');
    }

    public function test_invalid_date_returns_422(): void
    {
        $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['date' => 'not-a-date']))
            ->assertStatus(422);
    }

    public function test_warehouse_access_restriction_blocks_unauthorized_warehouse(): void
    {
        $staffRole = Role::firstOrCreate(['name' => 'warehouse_staff', 'guard_name' => 'web']);
        $staffRole->givePermissionTo(['inventory.product.view']);

        $staff = User::factory()->create();
        $staff->assignRole($staffRole);
        $staff->warehouses()->attach($this->warehouseA->id);

        $this->actingAs($staff)
            ->get(route('inventory.stock.index', ['date' => '2026-12-01', 'warehouse_id' => $this->warehouseA->id]))
            ->assertOk();

        $this->actingAs($staff)
            ->getJson(route('inventory.stock.index', ['date' => '2026-12-01', 'warehouse_id' => $this->warehouseB->id]))
            ->assertForbidden();
    }

    public function test_partial_endpoint_and_exports_work_with_csv_formula_protection(): void
    {
        $product = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => '=SUM(A1:A2)',
            'sku' => '102',
            'is_active' => true,
        ]);

        $batch = StockBatch::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouseA->id,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'total_kg' => 15.0,
        ]);

        StockMovement::create([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouseA->id,
            'batch_id' => $batch->id,
            'grade' => ProductGrade::GradeA->value,
            'type' => StockMovementType::In->value,
            'quantity' => 15.0,
            'cost_per_unit' => 10.0,
            'created_by' => $this->admin->id,
            'created_at' => '2026-12-01 08:00:00',
        ]);

        $this->actingAs($this->admin)
            ->get(route('inventory.stock.index', ['date' => '2026-12-01', 'partial' => 1]))
            ->assertOk()
            ->assertJsonStructure(['summary_html', 'results_html', 'date', 'total']);

        $csvResponse = $this->actingAs($this->admin)
            ->get(route('inventory.stock.export.csv', ['date' => '2026-12-01']));
        $csvResponse->assertOk();
        $csvContent = $csvResponse->streamedContent();
        $this->assertStringContainsString("'=SUM(A1:A2)", $csvContent);

        $this->actingAs($this->admin)
            ->get(route('inventory.stock.export.excel', ['date' => '2026-12-01']))
            ->assertOk();

        $this->actingAs($this->admin)
            ->get(route('inventory.stock.export.pdf', ['date' => '2026-12-01']))
            ->assertOk();

        $this->assertSame("'=1+1", StockLevelsExport::sanitizeCell('=1+1'));
        $this->assertSame("'+cmd", StockLevelsExport::sanitizeCell('+cmd'));
    }
}
