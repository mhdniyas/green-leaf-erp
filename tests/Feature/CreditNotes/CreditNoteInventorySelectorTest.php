<?php

declare(strict_types=1);

namespace Tests\Feature\CreditNotes;

use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\StockMovementType;
use App\Enums\ShopInvoice\ShopCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\Category;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopCreditNote;
use App\Models\ShopDailyProductPrice;
use App\Models\ShopPriceGroup;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CreditNoteInventorySelectorTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private Shop $shop;

    private Supplier $supplier;

    private Category $catVeg;

    private Category $catFruit;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'accounts', 'guard_name' => 'web']);

        foreach ([
            'cashbook.reports.view',
            'cashbook.warehouse-credit-notes.view',
            'cashbook.warehouse-credit-notes.manage',
            'cashbook.reconciliation.view',
            'cashbook.reconciliation.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->warehouseA = Warehouse::factory()->create(['name' => 'Main Warehouse', 'code' => 'WH-A', 'is_active' => true]);
        $this->warehouseB = Warehouse::factory()->create(['name' => 'Secondary Warehouse', 'code' => 'WH-B', 'is_active' => true]);

        $priceGroup = ShopPriceGroup::create([
            'name' => 'Retail Group',
            'is_active' => true,
        ]);

        $this->shop = Shop::factory()->create([
            'name' => 'Green Mart',
            'code' => 'SHP-01',
            'shop_price_group_id' => $priceGroup->id,
        ]);

        $this->supplier = Supplier::factory()->create(['name' => 'Fresh Farms']);

        $this->catVeg = Category::factory()->create(['name' => 'Vegetables', 'is_active' => true]);
        $this->catFruit = Category::factory()->create(['name' => 'Fruits', 'is_active' => true]);
    }

    public function test_all_three_credit_note_forms_show_optional_add_from_inventory_button(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.cashbook.reports.shops.credit-notes.drafts.create'))
            ->assertOk()
            ->assertSee('Add from Inventory');

        $this->actingAs($this->admin)
            ->get(route('admin.cashbook.warehouse-credit-notes.create'))
            ->assertOk()
            ->assertSee('Add from Inventory');

        $this->actingAs($this->admin)
            ->get(route('admin.cashbook.finance.purchase.vendors.credit-notes.create', $this->supplier))
            ->assertOk()
            ->assertSee('Add from Inventory');
    }

    public function test_default_product_code_natural_sorting_and_sortable_headers(): void
    {
        foreach (['010', '002', '100', '001', '009', '011', 'A-01'] as $idx => $sku) {
            Product::factory()->create([
                'category_id' => $idx % 2 === 0 ? $this->catVeg->id : $this->catFruit->id,
                'name' => "Item {$sku}",
                'sku' => $sku,
                'unit' => 'kg',
                'is_active' => true,
            ]);
        }

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'shop',
                'return_url' => route('admin.cashbook.reports.shops.credit-notes.drafts.create', [], false),
                'context' => ['shop_id' => $this->shop->id],
                'form_state' => ['shop_id' => $this->shop->id, 'lines' => []],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        $this->actingAs($this->admin)
            ->get(route('admin.cashbook.credit-notes.inventory-selector.show', ['token' => $token]))
            ->assertOk()
            ->assertSee('Add from Inventory')
            ->assertSee('Shop Credit Note')
            ->assertSee('Green Mart');

        $asc = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token])
        )->assertOk();

        $this->assertSame(
            ['001', '002', '009', '010', '011', '100', 'A-01'],
            array_column($asc->json('items'), 'sku')
        );

        $desc = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', [
                'token' => $token,
                'sort_by' => 'sku',
                'sort_dir' => 'desc',
            ])
        )->assertOk();

        $this->assertSame(
            ['A-01', '100', '011', '010', '009', '002', '001'],
            array_column($desc->json('items'), 'sku')
        );

        // SQL injection / invalid sort parameter must be rejected
        $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', [
                'token' => $token,
                'sort_by' => 'sku; DROP TABLE products;--',
            ])
        )->assertStatus(422);
    }

    public function test_shop_credit_note_commit_and_cancel_preserve_draft_state_and_resolve_daily_price(): void
    {
        $p1 = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Tomato', 'sku' => '001', 'unit' => 'kg', 'is_active' => true]);
        $p2 = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Onion', 'sku' => '002', 'unit' => 'kg', 'is_active' => true]);

        ShopDailyProductPrice::create([
            'shop_id' => $this->shop->id,
            'product_id' => $p2->id,
            'product_grade' => 'A',
            'business_date' => today()->toDateString(),
            'selling_price' => 45.50,
            'status' => 'approved',
        ]);

        $existingLine = [
            'product_id' => $p1->id,
            'product_name' => 'Tomato',
            'product_grade' => 'A',
            'unit' => 'kg',
            'credit_quantity' => 5,
            'credit_rate' => 30,
            'line_credit_amount' => 150,
        ];

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'shop',
                'return_url' => route('admin.cashbook.reports.shops.credit-notes.drafts.create', [], false),
                'context' => [
                    'shop_id' => $this->shop->id,
                    'credit_note_date' => today()->toDateString(),
                ],
                'form_state' => [
                    'shop_id' => $this->shop->id,
                    'credit_note_date' => today()->toDateString(),
                    'notes' => 'Unsaved shop note',
                    'lines' => [$existingLine],
                    'discounts' => [],
                ],
                'existing_product_ids' => [$p1->id],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        $commit = $this->actingAs($this->admin)->post(
            route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            ['product_ids' => [$p2->id]]
        );
        $commit->assertRedirect();

        $redirectUrl = $commit->headers->get('Location');
        $this->actingAs($this->admin)->get($redirectUrl)->assertOk();

        $restored = session("credit_note_inventory_restore.{$this->admin->id}.{$token}");
        $this->assertNotNull($restored);
        $this->assertSame('Unsaved shop note', $restored['form_state']['notes']);
        $this->assertCount(2, $restored['form_state']['lines']);
        $this->assertSame(30, $restored['form_state']['lines'][0]['credit_rate']);
        $this->assertSame($p2->id, $restored['form_state']['lines'][1]['product_id']);
        $this->assertSame(45.50, $restored['form_state']['lines'][1]['credit_rate']);

        // Cancel preserves exact original state without adding products
        $prepare2 = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'shop',
                'return_url' => route('admin.cashbook.reports.shops.credit-notes.drafts.create', [], false),
                'context' => ['shop_id' => $this->shop->id],
                'form_state' => [
                    'shop_id' => $this->shop->id,
                    'notes' => 'Keep me intact',
                    'lines' => [$existingLine],
                ],
            ]
        )->assertOk();

        $token2 = $prepare2->json('token');
        $this->actingAs($this->admin)
            ->post(route('admin.cashbook.credit-notes.inventory-selector.cancel', ['token' => $token2]))
            ->assertRedirect();

        $restoredCancel = session("credit_note_inventory_restore.{$this->admin->id}.{$token2}");
        $this->assertSame(0, $restoredCancel['added_count']);
        $this->assertCount(1, $restoredCancel['form_state']['lines']);
        $this->assertSame('Keep me intact', $restoredCancel['form_state']['notes']);
    }

    public function test_catalog_warehouse_filter_scopes_stock_without_changing_the_credit_note(): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 4)->setTime(10, 0));
        $this->admin->givePermissionTo(Permission::findOrCreate('inventory.product.view'));
        $inStock = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Carrot', 'sku' => '001', 'is_active' => true]);
        $zeroStock = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Beetroot', 'sku' => '002', 'is_active' => true]);

        // Put stock in warehouse A for $inStock, and in warehouse B for $zeroStock
        $batchA = StockBatch::factory()->create([
            'product_id' => $inStock->id,
            'warehouse_id' => $this->warehouseA->id,
            'status' => BatchStatus::Sorted,
            'warehouse_receive_pending' => false,
            'total_kg' => 25,
            'purchase_grade' => 'A',
        ]);
        StockMovement::create([
            'product_id' => $inStock->id,
            'batch_id' => $batchA->id,
            'warehouse_id' => $this->warehouseA->id,
            'type' => StockMovementType::In,
            'grade' => 'A',
            'quantity' => 25,
            'cost_per_unit' => 20,
            'created_by' => $this->admin->id,
        ]);

        $batchB = StockBatch::factory()->create([
            'product_id' => $zeroStock->id,
            'warehouse_id' => $this->warehouseB->id,
            'status' => BatchStatus::Sorted,
            'warehouse_receive_pending' => false,
            'total_kg' => 99,
            'purchase_grade' => 'A',
        ]);
        StockMovement::create([
            'product_id' => $zeroStock->id,
            'batch_id' => $batchB->id,
            'warehouse_id' => $this->warehouseB->id,
            'type' => StockMovementType::In,
            'grade' => 'A',
            'quantity' => 99,
            'cost_per_unit' => 15,
            'created_by' => $this->admin->id,
        ]);

        $this->travel(1)->day();
        StockMovement::create([
            'product_id' => $inStock->id,
            'batch_id' => $batchA->id,
            'warehouse_id' => $this->warehouseA->id,
            'type' => StockMovementType::In,
            'grade' => 'A',
            'quantity' => 10,
            'cost_per_unit' => 20,
            'created_by' => $this->admin->id,
        ]);

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'warehouse',
                'return_url' => route('admin.cashbook.warehouse-credit-notes.create', [], false),
                'context' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'movement_direction' => 'out',
                    'reason' => 'return',
                ],
                'form_state' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'movement_direction' => 'out',
                    'reason' => 'return',
                    'rows' => [],
                ],
            ]
        )->assertOk();

        $token = $prepare->json('token');
        $productsUrl = route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token]);

        $this->get(route('admin.cashbook.credit-notes.inventory-selector.show', ['token' => $token]))
            ->assertOk()
            ->assertSee('Filter by warehouse')
            ->assertDontSee('Warehouse: '.$this->warehouseA->name)
            ->assertDontSee('Default Warehouse');

        $all = $this->getJson($productsUrl)->assertOk();
        $this->assertEquals(99.0, collect($all->json('items'))->keyBy('id')[$zeroStock->id]['available_stock']);

        $filtered = $this->getJson($productsUrl.'?warehouse_id='.$this->warehouseA->id)->assertOk();
        $items = collect($filtered->json('items'))->keyBy('id');
        $this->assertEquals(35.0, (float) $items[$inStock->id]['available_stock']);
        $this->assertSame($this->warehouseA->name, $items[$inStock->id]['warehouse_stocks'][0]['warehouse_name']);

        $this->assertEquals(0.0, (float) $items[$zeroStock->id]['available_stock']);
        $this->assertSame([], $items[$zeroStock->id]['warehouse_stocks']);

        $sorted = $this->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', [
            'token' => $token,
            'warehouse_id' => $this->warehouseA->id,
            'sort_by' => 'stock',
            'sort_dir' => 'desc',
        ]))->assertOk();
        $this->assertSame([$inStock->id, $zeroStock->id], array_column($sorted->json('items'), 'id'));

        $inStockRes = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', [
                'token' => $token,
                'warehouse_id' => $this->warehouseA->id,
                'stock_filter' => 'in_stock',
            ])
        )->assertOk();
        $this->assertSame([$inStock->id], array_column($inStockRes->json('items'), 'id'));

        $report = $this->get(route('inventory.stock.index', [
            'date' => '2026-12-04',
            'warehouse_id' => $this->warehouseA->id,
        ]))->assertOk()->assertSee('Stock as of 04 Dec 2026');
        $reportStock = $report->viewData('stock')->getCollection();
        $this->assertEquals(25.0, $reportStock[$inStock->id]->sum('current_stock'));
        $this->assertFalse($reportStock->has($zeroStock->id));

        $this->getJson($productsUrl.'?warehouse_id='.$this->warehouseB->id.'&stock_filter=in_stock')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $zeroStock->id)
            ->assertJsonPath('items.0.available_stock', 99);

        $this->post(route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]), [
            'product_ids' => [$zeroStock->id],
            'warehouse_id' => $this->warehouseB->id,
        ])->assertRedirect();
        $form = session("credit_note_inventory_restore.{$this->admin->id}.{$token}.form_state");
        $this->assertSame($this->warehouseA->id, $form['warehouse_id']);
        $this->assertEquals(0.0, $form['rows'][0]['available_qty']);
        $this->assertSame(3, StockMovement::count());
    }

    public function test_purchase_credit_note_restricts_to_vendor_related_products_and_rejects_unrelated(): void
    {
        $vendorProduct = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Vendor Potato', 'sku' => '001', 'is_active' => true]);
        $unrelatedProduct = Product::factory()->create(['category_id' => $this->catVeg->id, 'name' => 'Unrelated Apple', 'sku' => '002', 'is_active' => true]);

        DB::table('product_supplier')->insert([
            'product_id' => $vendorProduct->id,
            'supplier_id' => $this->supplier->id,
        ]);

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'purchase',
                'return_url' => route('admin.cashbook.finance.purchase.vendors.credit-notes.create', $this->supplier, false),
                'context' => [
                    'supplier_id' => $this->supplier->id,
                    'inventory_action' => 'none',
                ],
                'form_state' => [
                    'reason' => 'return',
                    'money_effect' => 'vendor_credit',
                    'inventory_action' => 'none',
                    'items' => [],
                ],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        $res = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token])
        )->assertOk();

        $this->assertCount(1, $res->json('items'));
        $this->assertSame($vendorProduct->id, $res->json('items.0.id'));

        // Attempting to commit an unrelated product ID must fail validation
        $this->actingAs($this->admin)->post(
            route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            ['product_ids' => [$unrelatedProduct->id]]
        )->assertSessionHasErrors('product_ids');
    }

    public function test_purchase_credit_note_damage_shows_stock_only_in_an_authorized_warehouse(): void
    {
        $buyer = User::factory()->create();
        $buyer->assignRole('accounts');
        $buyer->givePermissionTo('cashbook.reconciliation.manage');
        $buyer->warehouses()->attach($this->warehouseA);
        $product = Product::factory()->create(['is_active' => true]);
        DB::table('product_supplier')->insert([
            'product_id' => $product->id,
            'supplier_id' => $this->supplier->id,
        ]);

        foreach ([[$this->warehouseA, 10], [$this->warehouseB, 90]] as [$warehouse, $quantity]) {
            $batch = StockBatch::factory()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'status' => BatchStatus::Sorted,
                'warehouse_receive_pending' => false,
            ]);
            StockMovement::factory()->create([
                'batch_id' => $batch->id,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'type' => StockMovementType::In,
                'grade' => 'B',
                'quantity' => $quantity,
            ]);
        }

        $prepareUrl = route('admin.cashbook.credit-notes.inventory-selector.prepare');
        $payload = [
            'module' => 'purchase',
            'return_url' => route('admin.cashbook.finance.purchase.vendors.credit-notes.create', $this->supplier, false),
            'context' => [
                'supplier_id' => $this->supplier->id,
                'inventory_action' => 'damage',
                'deduct_stock_for_damage' => true,
                'warehouse_id' => $this->warehouseB->id,
            ],
            'form_state' => ['items' => []],
        ];
        $this->actingAs($buyer)->postJson($prepareUrl, $payload)->assertForbidden();

        $payload['context']['warehouse_id'] = $this->warehouseA->id;
        $token = $this->postJson($prepareUrl, $payload)->assertOk()->json('token');
        $this->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token]))
            ->assertOk()
            ->assertJsonPath('items.0.available_stock', 10)
            ->assertJsonPath('items.0.grade_stock.B', 10)
            ->assertJsonPath('items.0.warehouse_stocks.0.warehouse_id', $this->warehouseA->id);
        $this->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', [
            'token' => $token,
            'warehouse_id' => $this->warehouseB->id,
        ]))->assertForbidden();
    }

    public function test_cross_user_token_isolation_and_finalized_credit_note_protection(): void
    {
        $otherUser = User::factory()->create();
        $otherUser->assignRole('admin');

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'shop',
                'return_url' => route('admin.cashbook.reports.shops.credit-notes.drafts.create', [], false),
                'context' => ['shop_id' => $this->shop->id],
                'form_state' => ['shop_id' => $this->shop->id, 'lines' => []],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        // Other user cannot access or query admin's token
        $this->actingAs($otherUser)
            ->getJson(route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token]))
            ->assertStatus(410);

        // Finalized warehouse credit note cannot open selector
        $finalizedWcn = WarehouseCreditNote::create([
            'credit_note_number' => 'WCN-2026-0001',
            'warehouse_id' => $this->warehouseA->id,
            'business_date' => today(),
            'reason' => WarehouseCreditReason::Shortage,
            'status' => WarehouseCreditNoteStatus::Active,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'warehouse',
                'return_url' => route('admin.cashbook.warehouse-credit-notes.index', [], false),
                'context' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'credit_note_uuid' => $finalizedWcn->public_uuid,
                ],
                'form_state' => ['rows' => []],
            ]
        )->assertStatus(422);

        // Finalized shop credit note cannot open selector
        $finalizedScn = ShopCreditNote::create([
            'credit_note_number' => 'SCN-2026-0001',
            'shop_id' => $this->shop->id,
            'credit_note_date' => today(),
            'status' => ShopCreditNoteStatus::Approved,
            'is_shop_level' => true,
            'total_credit_amount' => 100,
            'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'shop',
                'return_url' => route('admin.cashbook.reports.shops.credit-notes', [], false),
                'context' => [
                    'shop_id' => $this->shop->id,
                    'credit_note_id' => $finalizedScn->id,
                ],
                'form_state' => ['lines' => []],
            ]
        )->assertStatus(422);
    }

    public function test_large_catalog_pagination_and_query_count_are_bounded(): void
    {
        $now = now();
        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = [
                'category_id' => $this->catVeg->id,
                'name' => "Bulk Product {$i}",
                'sku' => str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'unit' => 'kg',
                'base_price' => 50,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        Product::insert($rows);

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'warehouse',
                'return_url' => route('admin.cashbook.warehouse-credit-notes.create', [], false),
                'context' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'movement_direction' => 'out',
                ],
                'form_state' => ['rows' => []],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', [
                'token' => $token,
                'per_page' => 50,
                'page' => 2,
            ])
        )->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(50, $res->json('items'));
        $this->assertSame(120, $res->json('pagination.total'));
        $this->assertSame('051', $res->json('items.0.sku'));
        // Bounded query count (no N+1 across 50 products)
        $this->assertLessThan(15, count($queries));
    }

    public function test_negative_sorted_batch_is_not_clamped_to_zero_and_grade_b_is_auto_selected(): void
    {
        $productNeg = Product::factory()->create([
            'category_id' => $this->catVeg->id,
            'name' => 'Radish Reconciliation Test',
            'sku' => '701',
            'unit' => 'kg',
            'is_active' => true,
        ]);
        $productGradeB = Product::factory()->create([
            'category_id' => $this->catVeg->id,
            'name' => 'Grade B Only Product',
            'sku' => '702',
            'unit' => 'kg',
            'is_active' => true,
        ]);

        // Batch 1: sorted with -4 kg deficit (in=0, out=4)
        $negBatch = StockBatch::create([
            'product_id' => $productNeg->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'reference' => 'NEG-1',
            'received_at' => today()->toDateString(),
            'total_kg' => 0,
            'cost_per_kg' => 20,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => 'A',
        ]);
        StockMovement::create([
            'batch_id' => $negBatch->id,
            'product_id' => $productNeg->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'grade' => 'A',
            'type' => StockMovementType::Out->value,
            'quantity' => 4,
            'cost_per_unit' => 20,
        ]);

        // Batch 2: sorted with +4 kg surplus (in=5, out=1) -> net should be 0, NOT 4
        $posBatch = StockBatch::create([
            'product_id' => $productNeg->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'reference' => 'POS-1',
            'received_at' => today()->toDateString(),
            'total_kg' => 5,
            'cost_per_kg' => 20,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => 'A',
        ]);
        StockMovement::create([
            'batch_id' => $posBatch->id,
            'product_id' => $productNeg->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'grade' => 'A',
            'type' => StockMovementType::In->value,
            'quantity' => 5,
            'cost_per_unit' => 20,
        ]);
        StockMovement::create([
            'batch_id' => $posBatch->id,
            'product_id' => $productNeg->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'grade' => 'A',
            'type' => StockMovementType::Out->value,
            'quantity' => 1,
            'cost_per_unit' => 20,
        ]);

        // Product with stock ONLY in Grade B
        $gradeBBatch = StockBatch::create([
            'product_id' => $productGradeB->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'reference' => 'GB-1',
            'received_at' => today()->toDateString(),
            'total_kg' => 12,
            'cost_per_kg' => 30,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => 'B',
        ]);
        StockMovement::create([
            'batch_id' => $gradeBBatch->id,
            'product_id' => $productGradeB->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'grade' => 'B',
            'type' => StockMovementType::In->value,
            'quantity' => 12,
            'cost_per_unit' => 30,
        ]);

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'warehouse',
                'return_url' => route('admin.cashbook.warehouse-credit-notes.create', [], false),
                'context' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'movement_direction' => 'out',
                ],
                'form_state' => ['rows' => []],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        $res = $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', [
                'token' => $token,
                'sort_by' => 'sku',
                'sort_dir' => 'asc',
            ])
        )->assertOk();

        $itemsById = collect($res->json('items'))->keyBy('id');
        $this->assertEquals(0.0, $itemsById[$productNeg->id]['available_stock']);
        $this->assertSame('zero', $itemsById[$productNeg->id]['stock_status']);
        $this->assertEquals(12.0, $itemsById[$productGradeB->id]['available_stock']);
        $this->assertSame('in_stock', $itemsById[$productGradeB->id]['stock_status']);
        $this->assertEquals(12.0, $itemsById[$productGradeB->id]['grade_stock']['B']);

        // Commit Grade B product and verify Grade B is auto-selected instead of Grade A
        $commitRes = $this->actingAs($this->admin)->post(
            route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            ['product_ids' => [$productGradeB->id]]
        );
        $commitRes->assertRedirect();

        $restored = session("credit_note_inventory_restore.{$this->admin->id}.{$token}");
        $this->assertSame('B', $restored['form_state']['rows'][0]['grade']);
        $this->assertEquals(12.0, $restored['form_state']['rows'][0]['available_qty']);

        // Consumed token: /products returns 410 with consumed=true and return_url
        $this->actingAs($this->admin)->getJson(
            route('admin.cashbook.credit-notes.inventory-selector.products', ['token' => $token])
        )->assertStatus(410)
            ->assertJsonPath('consumed', true);

        // Consumed token: idempotent commit redirects back without duplicating
        $this->actingAs($this->admin)->post(
            route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            ['product_ids' => [$productGradeB->id]]
        )->assertRedirect();
        $this->assertCount(1, session("credit_note_inventory_restore.{$this->admin->id}.{$token}")['form_state']['rows']);
    }

    public function test_duplicate_products_are_rejected_and_bulk_stock_endpoint_works(): void
    {
        $p1 = Product::factory()->create([
            'category_id' => $this->catVeg->id,
            'name' => 'Duplicate Guard Product',
            'sku' => '801',
            'unit' => 'kg',
            'is_active' => true,
        ]);
        $batch = StockBatch::create([
            'product_id' => $p1->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'reference' => 'DUP-1',
            'received_at' => today()->toDateString(),
            'total_kg' => 8,
            'cost_per_kg' => 25,
            'status' => BatchStatus::Sorted->value,
            'warehouse_receive_pending' => false,
            'purchase_grade' => 'A',
        ]);
        StockMovement::create([
            'batch_id' => $batch->id,
            'product_id' => $p1->id,
            'warehouse_id' => $this->warehouseA->id,
            'created_by' => $this->admin->id,
            'grade' => 'A',
            'type' => StockMovementType::In->value,
            'quantity' => 8,
            'cost_per_unit' => 25,
        ]);

        $prepare = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.prepare'),
            [
                'module' => 'warehouse',
                'return_url' => route('admin.cashbook.warehouse-credit-notes.create', [], false),
                'context' => [
                    'warehouse_id' => $this->warehouseA->id,
                    'movement_direction' => 'out',
                ],
                'form_state' => ['rows' => [['product_id' => $p1->id, 'grade' => 'A']]],
                'existing_product_ids' => [$p1->id],
            ]
        )->assertOk();

        $token = $prepare->json('token');

        // Re-committing already-added product should fail validation
        $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.credit-notes.inventory-selector.commit', ['token' => $token]),
            ['product_ids' => [$p1->id]]
        )->assertStatus(422);

        // Bulk stock availability endpoint returns deduplicated grade-wise stock
        $bulkRes = $this->actingAs($this->admin)->postJson(
            route('admin.cashbook.warehouse-credit-notes.stock-availability.bulk'),
            [
                'warehouse_id' => $this->warehouseA->id,
                'items' => [
                    ['product_id' => $p1->id, 'grade' => 'A'],
                    ['product_id' => $p1->id, 'grade' => 'A'],
                    ['product_id' => $p1->id, 'grade' => 'B'],
                ],
            ]
        )->assertOk();

        $this->assertEquals(8.0, $bulkRes->json("items.{$p1->id}:A.available_qty"));
        $this->assertEquals(0.0, $bulkRes->json("items.{$p1->id}:B.available_qty"));
    }
}
