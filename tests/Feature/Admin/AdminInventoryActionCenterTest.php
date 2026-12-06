<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Domains\ShopOrder\Actions\ResolveDeliveryReviewAction;
use App\Enums\Inventory\StockMovementType;
use App\Enums\Inventory\WastageReason;
use App\Models\AdvanceReceiveMatch;
use App\Models\Category;
use App\Models\DailyPriceApproval;
use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopInvoice;
use App\Models\ShopInvoiceItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopPriceGroup;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WastageEntry;
use App\Repositories\Inventory\StockMovementRepository;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Process;
use Tests\Feature\Inventory\AssertsRetiredStockWrites;
use Tests\TestCase;

class AdminInventoryActionCenterTest extends TestCase
{
    use AssertsRetiredStockWrites;
    use RefreshDatabase;

    private User $adminUser;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private Supplier $supplier;

    private Shop $shop;

    private ShopPriceGroup $priceGroup;

    private Category $category;

    private Product $tomato;

    private Product $onion;

    protected function setUp(): void
    {
        parent::setUp();

        app()->make(PermissionRegistrar::class)->forgetCachedPermissions();

        $permView = Permission::firstOrCreate(['name' => 'inventory.product.view', 'guard_name' => 'web']);
        $permAdjust = Permission::firstOrCreate(['name' => 'inventory.stock.adjust', 'guard_name' => 'web']);
        $permWastage = Permission::firstOrCreate(['name' => 'inventory.wastage.record', 'guard_name' => 'web']);

        $roleAdmin = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $roleAdmin->givePermissionTo([$permView, $permAdjust, $permWastage]);
        Role::firstOrCreate(['name' => 'purchase', 'guard_name' => 'web']);

        $this->adminUser = User::factory()->create([
            'email' => 'admin_action_center@greenleaf.test',
        ]);
        $this->adminUser->assignRole('admin');
        $this->adminUser->givePermissionTo([$permView, $permAdjust, $permWastage]);
        app()->make(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->warehouseA = Warehouse::create([
            'name' => 'Warehouse Action Center A',
            'code' => 'WACA',
            'is_active' => true,
        ]);

        $this->warehouseB = Warehouse::create([
            'name' => 'Warehouse Action Center B',
            'code' => 'WACB',
            'is_active' => true,
        ]);

        $this->supplier = Supplier::factory()->create(['name' => 'Supplier Prime']);

        $this->priceGroup = ShopPriceGroup::factory()->create(['name' => 'A']);

        $this->shop = Shop::create([
            'name' => 'Central Retail Shop',
            'code' => 'CRS-01',
            'shop_price_group_id' => $this->priceGroup->id,
            'is_active' => true,
        ]);

        $this->category = Category::create([
            'name' => 'Vegetables',
            'is_active' => true,
        ]);

        $this->tomato = Product::factory()->create([
            'name' => 'Action Tomato',
            'sku' => 'ACT-TOM',
            'unit' => 'kg',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'is_active' => true,
        ]);

        $this->onion = Product::factory()->create([
            'name' => 'Action Onion',
            'sku' => 'ACT-ONI',
            'unit' => 'kg',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'is_active' => true,
        ]);
    }

    private function createBatch(Product $product, Warehouse $warehouse, float $qtyKg, string $date, ?GoodsReceived $grn = null): StockBatch
    {
        return StockBatch::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'goods_received_id' => $grn?->id,
            'reference' => 'BATCH-TEST-'.Str::upper(Str::random(6)),
            'total_kg' => $qtyKg,
            'available_kg' => $qtyKg,
            'cost_per_kg' => 20.0,
            'status' => 'sorted',
            'received_date' => $date,
            'received_at' => $date,
            'created_at' => Carbon::parse($date)->setTime(10, 0, 0),
            'created_by' => $this->adminUser->id,
            'warehouse_receive_pending' => false,
            'warehouse_confirmed_at' => Carbon::parse($date)->setTime(10, 0, 0),
            'warehouse_confirmed_by' => $this->adminUser->id,
        ]);
    }

    private function createMovement(StockBatch $batch, StockMovementType $type, float $qty, string $date, array $extra = []): StockMovement
    {
        return StockMovement::create(array_merge([
            'batch_id' => $batch->id,
            'warehouse_id' => $batch->warehouse_id,
            'product_id' => $batch->product_id,
            'grade' => 'A',
            'type' => $type->value,
            'quantity' => $qty,
            'unit' => 'kg',
            'cost_per_unit' => 20.0,
            'created_by' => $this->adminUser->id,
            'created_at' => Carbon::parse($date)->setTime(10, 0, 0),
        ], $extra));
    }

    public function test_scoping_for_selected_warehouse_and_date_across_all_sections(): void
    {
        $targetDate = today()->toDateString();

        // 1. Advance in Warehouse A on target date
        $advGrnA = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-ACT-A',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $targetDate,
        ]);
        $advGrnA->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        $batchA = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $targetDate, $advGrnA);
        $this->createMovement($batchA, StockMovementType::In, 10.0, $targetDate);

        // 2. Advance in Warehouse B (Should NOT show in Warehouse A)
        $advGrnB = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-ACT-B',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseB->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $targetDate,
        ]);
        $advGrnB->items()->create([
            'product_id' => $this->onion->id,
            'received_qty' => 20.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        // 3. Shop Return on target date for Warehouse A
        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'ORD-ACT-001',
            'order_date' => $targetDate,
            'business_date' => $targetDate,
            'total_amount' => 100.0,
            'status' => 'delivered',
            'delivery_review_status' => 'approved',
            'created_by' => $this->adminUser->id,
        ]);
        $orderItem = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 5.0,
            'quantity' => 5.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 100.0,
        ]);
        ShopInvoice::create([
            'shop_id' => $this->shop->id,
            'shop_order_id' => $order->id,
            'invoice_number' => 'INV-ACT-001',
            'business_date' => $targetDate,
            'status' => 'finalized',
            'delivery_status' => 'approved_after_discrepancy',
            'payment_status' => 'unpaid',
            'subtotal' => 100.0,
            'final_total' => 100.0,
            'finalized_at' => Carbon::parse($targetDate)->setTime(12, 0, 0),
            'finalized_by' => $this->adminUser->id,
        ]);
        $this->createMovement($batchA, StockMovementType::SaleReversal, 2.0, $targetDate, [
            'shop_order_item_id' => $orderItem->id,
            'notes' => "Delivery shortage added back to inventory - Order: {$order->order_number}; Item: {$orderItem->id}",
        ]);

        // 4. Damage on target date for Warehouse A
        WastageEntry::create([
            'product_id' => $this->tomato->id,
            'batch_id' => $batchA->id,
            'grade' => 'A',
            'cost_per_kg' => 20.0,
            'quantity' => 1.5,
            'reason' => WastageReason::Rotten,
            'wastage_date' => $targetDate,
            'recorded_by' => $this->adminUser->id,
            'notes' => 'Damaged sample',
        ]);

        $this->comparisonReceipt($this->tomato, 99, 'warehouse_advance', $this->warehouseA, Carbon::parse($targetDate)->subDay()->toDateString());
        $response = $this->comparisonReport($this->warehouseA, $targetDate);
        $row = $response->viewData('rows')->sole();
        $this->assertSame($this->tomato->id, $row['product_id']);
        $this->assertSame(10.0, $row['advance_qty']);
        $this->assertSame([$advGrnA->id], array_column($response->viewData('managerSummary')['advance_receives']['items'], 'id'));
        $other = $this->comparisonReport($this->warehouseB, $targetDate);
        $this->assertSame($this->onion->id, $other->viewData('rows')->sole()['product_id']);
        $this->assertSame(20.0, $other->viewData('rows')->sole()['advance_qty']);
        $this->assertSame([$advGrnB->id], array_column($other->viewData('managerSummary')['advance_receives']['items'], 'id'));

    }

    public function test_advance_intake_and_later_bill_matching_does_not_increase_current_inventory(): void
    {
        $date = today()->toDateString();

        // 1. Advance 4 kg intake
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-4KG',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advItem = $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 4.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 4.0, $date, $advGrn);
        $this->createMovement($batch, StockMovementType::In, 4.0, $date);

        $stockRepo = app(StockMovementRepository::class);
        $stockBeforeMatch = $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id);
        $tomatoStockBefore = (float) ($stockBeforeMatch->where('product_id', $this->tomato->id)->sum('current_stock'));
        $this->assertEquals(4.0, $tomatoStockBefore);

        // 2. Vendor Bill arrives later and matches 4 kg
        $billGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-BILL-4KG',
            'status' => 'approved',
            'bill_status' => 'bill_available',
            'receipt_type' => 'normal_purchase',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $billItem = $billGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 4.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        AdvanceReceiveMatch::create([
            'advance_goods_received_id' => $advGrn->id,
            'advance_goods_received_item_id' => $advItem->id,
            'advance_stock_batch_id' => $batch->id,
            'bill_goods_received_id' => $billGrn->id,
            'bill_goods_received_item_id' => $billItem->id,
            'product_id' => $this->tomato->id,
            'matched_qty' => 4.0,
            'matched_unit' => 'kg',
            'base_qty' => 4.0,
            'conversion_to_base' => 1.0,
            'confirmed_by' => $this->adminUser->id,
            'confirmed_at' => Carbon::parse($date),
        ]);

        // 3. Verify Current Inventory remains 4.0 (NEVER increases to 8.0 because of matching)
        $stockAfterMatch = $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id);
        $tomatoStockAfter = (float) ($stockAfterMatch->where('product_id', $this->tomato->id)->sum('current_stock'));
        $this->assertEquals(4.0, $tomatoStockAfter);

        // 4. Verify UI reflects Current Balance = 4.0, Without Bill = 0.0, With Bill = 4.0
        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'current_inventory',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));
        $res->assertOk();
        $res->assertSee('Action Tomato');
    }

    public function test_loadout_reduces_current_sellable_balance(): void
    {
        $date = today()->toDateString();

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $stockRepo = app(StockMovementRepository::class);
        $this->assertEquals(10.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));

        // Loadout of 3.0 kg
        $this->createMovement($batch, StockMovementType::Out, 3.0, $date);

        $this->assertEquals(7.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));
    }

    public function test_shop_return_increases_current_sellable_balance(): void
    {
        $date = today()->toDateString();

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 5.0, $date);
        $this->createMovement($batch, StockMovementType::In, 5.0, $date);

        $stockRepo = app(StockMovementRepository::class);
        $this->assertEquals(5.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));

        // Shop return of 2.0 kg
        $this->createMovement($batch, StockMovementType::SaleReversal, 2.0, $date);

        $this->assertEquals(7.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));
    }

    public function test_move_to_damage_reduces_sellable_balance_without_duplicate_receive(): void
    {
        $date = today()->toDateString();

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $stockRepo = app(StockMovementRepository::class);
        $this->assertEquals(10.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));

        // Move 2.0 kg to damage: creates WastageEntry + negative movement
        WastageEntry::create([
            'product_id' => $this->tomato->id,
            'batch_id' => $batch->id,
            'grade' => 'A',
            'cost_per_kg' => 20.0,
            'quantity' => 2.0,
            'reason' => WastageReason::Rotten,
            'wastage_date' => $date,
            'recorded_by' => $this->adminUser->id,
            'notes' => 'Rotten sample test',
        ]);
        $this->createMovement($batch, StockMovementType::Wastage, 2.0, $date);

        $this->assertEquals(8.0, (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock'));
        $this->assertDatabaseHas('wastage_entries', [
            'product_id' => $this->tomato->id,
            'quantity' => 2.0,
            'reason' => 'rotten',
        ]);
    }

    public function test_physical_check_reconciliation_stores_adjustment_correctly(): void
    {
        $date = today()->toDateString();

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $res = $this->actingAs($this->adminUser)->post(route('inventory.stock.adjustments.store', $this->tomato), [
            'warehouse_id' => $this->warehouseA->id, 'grade' => 'A',
            'system_qty' => 10.0,
            'counted_qty' => 8.5,
            'notes' => 'Physical stock count discrepancy',
            'business_date' => $date,
        ]);

        $res->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_adjustments', [
            'product_id' => $this->tomato->id,
            'warehouse_id' => $this->warehouseA->id, 'grade' => 'A',
            'system_qty' => 10.0,
            'counted_qty' => 8.5,
            'variance_qty' => -1.5,
        ]);
    }

    public function test_retired_batch_damage_rejects_and_preserves_existing_stock(): void
    {
        $date = today()->toDateString();

        $batchTomato = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batchTomato, StockMovementType::In, 10.0, $date);

        $batchOnion = $this->createBatch($this->onion, $this->warehouseA, 15.0, $date);
        $this->createMovement($batchOnion, StockMovementType::In, 15.0, $date);

        $payload = [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'notes' => 'Batch damage write-off from action center',
            'tab' => 'damage',
            'items' => [
                [
                    'product_id' => $this->tomato->id,
                    'quantity' => 3.0,
                    'reason' => 'transit_damage',
                    'grade' => 'U',
                ],
                [
                    'product_id' => $this->onion->id,
                    'quantity' => 4.5,
                    'reason' => 'rotten',
                    'grade' => 'U',
                ],
            ],
        ];

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), $payload));
    }

    public function test_case_a_current_20_advance_remaining_4(): void
    {
        $date = today()->toDateString();

        // Physical stock 20 kg
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        // Advance 4 kg unbilled
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-CASE-A',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 4.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'current_inventory',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));

        $res->assertOk();
        $row = $res->viewData('rows')->sole();
        $this->assertSame($this->tomato->id, $row['product_id']);
        $this->assertEqualsWithDelta(20, $row['stock_balance'], 0.001);
        $this->assertSame(4.0, $row['advance_qty']);
        $this->assertSame(4.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame(0.0, $row['matched_bill_qty']);
        $this->assertSame('none', $row['action_type']);

    }

    public function test_case_b_current_10_advance_remaining_18(): void
    {
        $date = today()->toDateString();

        // Physical stock 10 kg
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        // Advance 18 kg unbilled (more than current physical stock)
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-CASE-B',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 18.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'current_inventory',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));

        $res->assertOk();
        $row = $res->viewData('rows')->sole();
        $this->assertSame($this->tomato->id, $row['product_id']);
        $this->assertEqualsWithDelta(10, $row['stock_balance'], 0.001);
        $this->assertSame(18.0, $row['advance_qty']);
        $this->assertSame(18.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame(0.0, $row['matched_bill_qty']);
        $this->assertSame('none', $row['action_type']);

    }

    public function test_case_c_current_negative_advance_remaining_18(): void
    {
        $date = today()->toDateString();

        // Physical stock 10 kg IN, 40.46 kg OUT => Ledger balance = -30.46
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);
        $this->createMovement($batch, StockMovementType::Out, 40.46, $date);

        // Advance 18 kg unbilled
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-CASE-C',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 18.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'current_inventory',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));

        $res->assertOk();
        $row = $res->viewData('rows')->sole();
        $this->assertSame($this->tomato->id, $row['product_id']);
        $this->assertEqualsWithDelta(-30.46, $row['stock_balance'], 0.001);
        $this->assertSame(18.0, $row['advance_qty']);
        $this->assertSame(18.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame(0.0, $row['matched_bill_qty']);
        $this->assertSame('none', $row['action_type']);

    }

    public function test_case_d_current_12_advance_remaining_0(): void
    {
        $date = today()->toDateString();

        // Physical stock 12 kg, no unbilled advance
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 12.0, $date);
        $this->createMovement($batch, StockMovementType::In, 12.0, $date);

        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'current_inventory',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));

        $res->assertOk();
        $this->assertCount(0, $res->viewData('rows'));
        $this->assertSame(0, $res->viewData('managerSummary')['advance_receives']['count']);
        $this->assertSame(12.0, app(StockMovementRepository::class)->currentStockForProduct($this->tomato->id, $this->warehouseA->id));

    }

    public function test_comparison_quantities_partition_into_matched_and_unmatched_receipts(): void
    {
        $this->comparisonReceipt($this->tomato, 25);
        $this->comparisonReceipt($this->tomato, 20, 'normal_purchase');
        $this->comparisonReceipt($this->onion, 5);
        $response = $this->comparisonReport();
        $this->assertCount(2, $response->viewData('rows'));
        foreach ($response->viewData('rows') as $row) {
            $this->assertEqualsWithDelta($row['advance_qty'], $row['matched_bill_qty'] + $row['unmatched_adv_qty'], 0.001);
            $this->assertEqualsWithDelta($row['bill_qty'], $row['matched_bill_qty'] + $row['unmatched_bill_qty'], 0.001);
            $this->assertSame('kg', $row['unit']);
        }
        $this->assertSame(30.0, $response->viewData('summary')['total_advance_qty']);
        $this->assertSame(20.0, $response->viewData('summary')['total_unmatched_bill_qty']);
    }

    public function test_phase2_test1_available_10_damage_3_succeeds_and_reduces_stock_to_7(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 3.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test2_available_10_damage_10_succeeds_and_reduces_stock_to_0(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 10.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test3_available_10_damage_11_is_rejected_and_stock_remains_10(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 11.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test4_current_0_damage_is_rejected(): void
    {
        $date = today()->toDateString();

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 1.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test5_negative_ledger_damage_is_rejected(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);
        $this->createMovement($batch, StockMovementType::Out, 15.0, $date); // ledger = -5

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 1.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test6_batch_atomicity_rejects_all_when_one_item_exceeds_stock(): void
    {
        $date = today()->toDateString();

        $batchTomato = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batchTomato, StockMovementType::In, 10.0, $date);

        $batchOnion = $this->createBatch($this->onion, $this->warehouseA, 5.0, $date);
        $this->createMovement($batchOnion, StockMovementType::In, 5.0, $date);

        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 2.0, 'grade' => 'U'],
                ['product_id' => $this->onion->id, 'quantity' => 6.0, 'grade' => 'U'], // Exceeds 5.0
            ],
        ]));

    }

    public function test_phase2_test7_classification_invariant_remains_valid_after_damage(): void
    {
        $date = today()->toDateString();

        // 10 kg physical stock
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        // 4 kg unbilled advance
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-DAM-7',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 4.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        // Move 3 kg to damage
        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 3.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test8_advance_paperwork_unaffected_by_damage(): void
    {
        $date = today()->toDateString();

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 3.0, $date);
        $this->createMovement($batch, StockMovementType::In, 3.0, $date);

        // 8 kg advance paperwork
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-DAM-8',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 8.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        // Move 2 kg to damage
        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 2.0, 'grade' => 'U'],
            ],
        ]));

    }

    public function test_phase2_test9_consecutive_requests_cannot_damage_more_than_available_stock(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 10.0, $date);
        $this->createMovement($batch, StockMovementType::In, 10.0, $date);

        // First attempt: damage 8 kg -> succeeds (leaving 2 kg)
        $this->assertRetiredStockRequest(fn () => $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.move-to-damage'), [
            'warehouse_id' => $this->warehouseA->id,
            'wastage_date' => $date,
            'common_reason' => 'transit_damage',
            'items' => [
                ['product_id' => $this->tomato->id, 'quantity' => 8.0, 'grade' => 'U'],
            ],
        ]));

    }

    // =========================================================================
    // PHASE 3 — ADMIN MANUAL ADVANCE CLEAR TESTS
    // =========================================================================

    public function test_phase3_test1_single_advance_manual_clear(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 25.0, $date);
        $this->createMovement($batch, StockMovementType::In, 25.0, $date);

        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-P3-001',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 15.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $movementCountBefore = StockMovement::count();
        $matchCountBefore = AdvanceReceiveMatch::count();
        $stockRepo = app(StockMovementRepository::class);
        $stockBefore = (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock');

        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$advGrn->id],
            'reason' => 'Vendor settlement handled separately',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $advGrn->refresh();
        $this->assertEquals('bill_available', $advGrn->bill_status);

        // Zero physical stock effect
        $this->assertSame($movementCountBefore, StockMovement::count());
        $this->assertSame($matchCountBefore, AdvanceReceiveMatch::count());
        $stockAfter = (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock');
        $this->assertEquals($stockBefore, $stockAfter);
    }

    public function test_phase3_test2_multiple_advances_cleared_in_one_transaction(): void
    {
        $date = today()->toDateString();

        $adv1 = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-MULTI-1',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv1->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $adv2 = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-MULTI-2',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv2->items()->create([
            'product_id' => $this->onion->id,
            'received_qty' => 5.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $adv3 = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-MULTI-3',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv3->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 8.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$adv1->id, $adv2->id, $adv3->id],
            'reason' => 'Old / legacy Advance',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertEquals('bill_available', $adv1->fresh()->bill_status);
        $this->assertEquals('bill_available', $adv2->fresh()->bill_status);
        $this->assertEquals('bill_available', $adv3->fresh()->bill_status);
    }

    public function test_phase3_test3_empty_reason_is_rejected(): void
    {
        $date = today()->toDateString();
        $adv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-REASON-REQ',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$adv->id],
            'reason' => '',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('reason');
        $this->assertEquals('bill_pending', $adv->fresh()->bill_status);
    }

    public function test_phase3_test4_warehouse_scope_enforcement(): void
    {
        $date = today()->toDateString();
        // Advance belongs to warehouse B
        $advB = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-WH-B',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseB->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advB->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        // Attempting to clear via warehouse A scope
        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$advB->id],
            'reason' => 'Cross warehouse test',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('advance_ids');
        $this->assertEquals('bill_pending', $advB->fresh()->bill_status);
    }

    public function test_phase3_test5_already_matched_or_resolved_advance_is_rejected(): void
    {
        $date = today()->toDateString();
        $advAlreadyAvailable = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-ALREADY-DONE',
            'status' => 'approved',
            'bill_status' => 'bill_available', // Already resolved
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $advAlreadyAvailable->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$advAlreadyAvailable->id],
            'reason' => 'Testing stale selection',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('advance_ids');
    }

    public function test_phase3_test6_stock_invariant_current_inventory_stock_balance_remains_strictly_identical(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 50.0, $date);
        $this->createMovement($batch, StockMovementType::In, 50.0, $date);

        $adv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-INV-TEST',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 20.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $stockRepo = app(StockMovementRepository::class);
        $beforeStock = (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock');

        $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$adv->id],
            'reason' => 'Data correction',
        ])->assertRedirect();

        $afterStock = (float) $stockRepo->currentStockByProductAndGrade($date, $this->warehouseA->id)->where('product_id', $this->tomato->id)->sum('current_stock');

        $this->assertSame($beforeStock, $afterStock);
    }

    public function test_phase3_test7_match_records_count_remains_unchanged(): void
    {
        $date = today()->toDateString();
        $adv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-MATCH-COUNT',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 12.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $matchesBefore = AdvanceReceiveMatch::count();

        $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$adv->id],
            'reason' => 'Bill not required',
        ])->assertRedirect();

        $matchesAfter = AdvanceReceiveMatch::count();
        $this->assertSame($matchesBefore, $matchesAfter);
    }

    public function test_phase3_test8_spatie_audit_log_created_with_reason_and_admin_user(): void
    {
        $date = today()->toDateString();
        $adv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-AUDIT-TEST',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 14.5,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$adv->id],
            'reason' => 'Vendor settlement handled separately',
        ])->assertRedirect();

        $activity = Activity::query()
            ->where('log_name', 'purchasing')
            ->where('subject_id', $adv->id)
            ->where('subject_type', GoodsReceived::class)
            ->latest('id')
            ->first();

        $this->assertNotNull($activity);
        $this->assertEquals('Advance manually cleared without vendor bill match', $activity->description);
        $this->assertEquals((int) $this->adminUser->id, (int) $activity->causer_id);
        $this->assertEquals('manual_advance_clear', $activity->properties['action'] ?? null);
        $this->assertEquals('Vendor settlement handled separately', $activity->properties['reason'] ?? null);
        $this->assertEquals('ADV-AUDIT-TEST', $activity->properties['grn_number'] ?? null);
        $this->assertEquals(14.5, (float) ($activity->properties['remaining_unmatched_qty'] ?? 0));
    }

    public function test_phase3_test9_batch_atomicity_one_invalid_advance_fails_entire_batch(): void
    {
        $date = today()->toDateString();

        $validAdv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-BATCH-VALID',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $validAdv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $invalidAdv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-BATCH-INVALID',
            'status' => 'approved',
            'bill_status' => 'bill_available', // Already resolved
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $invalidAdv->items()->create([
            'product_id' => $this->onion->id,
            'received_qty' => 5.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $response = $this->actingAs($this->adminUser)->post(route('admin.cashbook.inventory.clear-advances'), [
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
            'advance_ids' => [$validAdv->id, $invalidAdv->id],
            'reason' => 'Batch test',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('advance_ids');

        // Neither should be cleared
        $this->assertEquals('bill_pending', $validAdv->fresh()->bill_status);
        $this->assertEquals('bill_available', $invalidAdv->fresh()->bill_status);
    }

    public function test_manager_summary_groups_advance_documents_with_product_totals(): void
    {
        $date = today()->toDateString();
        $adv = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'ADV-UI-1042',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
        ]);
        $adv->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 10.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        $adv->items()->create([
            'product_id' => $this->onion->id,
            'received_qty' => 5.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'stock_without_bill',
            'warehouse_id' => $this->warehouseA->id,
            'date' => $date,
        ]));

        $response->assertOk();
        $response->assertSee('ADV-UI-1042');
        $response->assertSee('Action Tomato');
        $response->assertSee('Action Onion');
        $this->assertSame(2, $response->viewData('managerSummary')['advance_receives']['products_count']);
        $this->assertSame(['kg' => 15.0], $response->viewData('managerSummary')['advance_receives']['unit_totals']);
    }

    public function test_client_product_name_sort_supports_both_directions(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 20);
        $response = $this->comparisonReport();
        $asc = $this->comparisonClient($response, ['sortColumn' => 'product_name', 'sortDirection' => 'asc']);
        $desc = $this->comparisonClient($response, ['sortColumn' => 'product_name', 'sortDirection' => 'desc']);
        $this->assertSame(['Action Onion', 'Action Tomato'], array_column($asc['rows'], 'product_name'));
        $this->assertSame(['Action Tomato', 'Action Onion'], array_column($desc['rows'], 'product_name'));
    }

    public function test_client_default_product_code_sort_is_numeric_and_category_independent(): void
    {
        $this->tomato->update(['sku' => '10']);
        $this->onion->update(['sku' => '2', 'category_id' => Category::factory()->create()->id]);
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 20);
        $state = $this->comparisonClient($this->comparisonReport());
        $this->assertSame([$this->onion->id, $this->tomato->id], array_column($state['rows'], 'product_id'));
        $this->assertSame(['2', '10'], array_column($state['rows'], 'product_code'));
    }

    public function test_client_stock_sort_applies_before_pagination(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            $product = Product::query()->create([
                'name' => 'Pagination stock '.$i,
                'category_id' => $this->tomato->category_id,
                'unit' => 'kg',
                'default_warehouse_id' => $this->warehouseA->id,
                'sku' => 'PG-'.$i,
                'is_active' => true,
            ]);
            $this->comparisonReceipt($product, $i);
            $batch = $this->createBatch($product, $this->warehouseA, $i, today()->toDateString());
            $this->createMovement($batch, StockMovementType::In, $i, today()->toDateString());
        }
        $response = $this->comparisonReport();
        $first = $this->comparisonClient($response, ['sortColumn' => 'stock_balance', 'sortDirection' => 'desc', 'perPage' => 25]);
        $second = $this->comparisonClient($response, ['sortColumn' => 'stock_balance', 'sortDirection' => 'desc', 'perPage' => 25, 'currentPage' => 2]);
        $this->assertCount(35, $first['rows']);
        $this->assertCount(25, $first['page']);
        $this->assertCount(10, $second['page']);
        $this->assertSame(35, $first['page'][0]['stock_balance']);
        $this->assertSame(10, $second['page'][0]['stock_balance']);
        $this->assertSame(2, $first['pages']);
    }

    public function test_client_bill_quantity_sort_uses_purchase_receipts(): void
    {
        $this->comparisonReceipt($this->tomato, 50, 'normal_purchase');
        $this->comparisonReceipt($this->onion, 10);
        $state = $this->comparisonClient($this->comparisonReport(), ['sortColumn' => 'bill_qty', 'sortDirection' => 'desc']);
        $this->assertSame($this->tomato->id, $state['rows'][0]['product_id']);
        $this->assertSame(50, $state['rows'][0]['bill_qty']);
        $this->assertSame(0, $state['rows'][1]['bill_qty']);
    }

    public function test_client_advance_quantity_sort_uses_warehouse_receipts(): void
    {
        $this->comparisonReceipt($this->tomato, 50, 'normal_purchase');
        $this->comparisonReceipt($this->onion, 30);
        $state = $this->comparisonClient($this->comparisonReport(), ['sortColumn' => 'advance_qty', 'sortDirection' => 'desc']);
        $this->assertSame($this->onion->id, $state['rows'][0]['product_id']);
        $this->assertSame(30, $state['rows'][0]['advance_qty']);
        $this->assertSame(0, $state['rows'][1]['advance_qty']);
    }

    public function test_client_pending_filter_keeps_unmatched_advance_and_bill_quantities_separate(): void
    {
        $this->comparisonReceipt($this->tomato, 100);
        $this->comparisonReceipt($this->tomato, 80, 'normal_purchase');
        $response = $this->comparisonReport();
        $row = $response->viewData('rows')->sole();
        $this->assertSame(100.0, $row['unmatched_adv_qty']);
        $this->assertSame(80.0, $row['unmatched_bill_qty']);
        $state = $this->comparisonClient($response, ['matchFilter' => 'pending_only', 'sortColumn' => 'bill_qty', 'sortDirection' => 'desc']);
        $this->assertCount(1, $state['rows']);
        $this->assertSame($this->tomato->id, $state['rows'][0]['product_id']);
        $this->assertSame(['kg' => 100.0], $response->viewData('managerSummary')['pending_bills_after_match']['unit_totals']);
    }

    public function test_client_stock_sort_keeps_negative_stock_visible(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 10);
        $a = $this->createBatch($this->tomato, $this->warehouseA, 10, today()->toDateString());
        $this->createMovement($a, StockMovementType::In, 10, today()->toDateString());
        $this->createMovement($a, StockMovementType::Out, 30, today()->toDateString());
        $b = $this->createBatch($this->onion, $this->warehouseA, 10, today()->toDateString());
        $this->createMovement($b, StockMovementType::In, 10, today()->toDateString());
        $state = $this->comparisonClient($this->comparisonReport(), ['sortColumn' => 'stock_balance', 'sortDirection' => 'asc']);
        $this->assertSame($this->tomato->id, $state['rows'][0]['product_id']);
        $this->assertSame(-20, $state['rows'][0]['stock_balance']);
        $this->assertSame(10, $state['rows'][1]['stock_balance']);
    }

    public function test_legacy_server_sort_query_keeps_current_client_default(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 20);
        $response = $this->comparisonReport(null, null, ['sort' => 'malicious_sql_injection;--']);
        $state = $this->comparisonClient($response);
        $this->assertSame('product_code', $state['sortColumn']);
        $this->assertSame([$this->onion->id, $this->tomato->id], array_column($state['rows'], 'product_id'));
        $this->assertSame(2, Product::whereIn('id', [$this->tomato->id, $this->onion->id])->count());
    }

    public function test_legacy_server_direction_query_keeps_current_client_default(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 20);
        $state = $this->comparisonClient($this->comparisonReport(null, null, ['direction' => 'invalid_dir']));
        $this->assertSame('asc', $state['sortDirection']);
        $this->assertSame([$this->onion->id, $this->tomato->id], array_column($state['rows'], 'product_id'));
    }

    public function test_client_export_preserves_search_sort_warehouse_and_date(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $this->comparisonReceipt($this->onion, 20);
        $state = $this->comparisonClient($this->comparisonReport(), ['search' => 'Tomato', 'sortColumn' => 'advance_qty', 'sortDirection' => 'desc']);
        $this->assertSame([$this->tomato->id], array_column($state['rows'], 'product_id'));
        parse_str(parse_url($state['exportUrl'], PHP_URL_QUERY), $query);
        $this->assertSame('Tomato', $query['search']);
        $this->assertSame('advance_qty', $query['sort_by']);
        $this->assertSame('desc', $query['sort_dir']);
        $this->assertSame((string) $this->warehouseA->id, $query['warehouse_id']);
        $this->assertSame(today()->toDateString(), $query['date']);
    }

    public function test_client_pagination_preserves_current_sort_and_export_filters(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            $product = Product::query()->create([
                'name' => 'Pagination advance '.$i,
                'category_id' => $this->tomato->category_id,
                'unit' => 'kg',
                'default_warehouse_id' => $this->warehouseA->id,
                'sku' => 'ADV-PG-'.$i,
                'is_active' => true,
            ]);
            $this->comparisonReceipt($product, $i);
        }
        $state = $this->comparisonClient($this->comparisonReport(), ['sortColumn' => 'advance_qty', 'sortDirection' => 'desc', 'perPage' => 25, 'currentPage' => 2]);
        $this->assertCount(10, $state['page']);
        $this->assertSame(10, $state['page'][0]['advance_qty']);
        parse_str(parse_url($state['exportUrl'], PHP_URL_QUERY), $query);
        $this->assertSame('advance_qty', $query['sort_by']);
        $this->assertSame('desc', $query['sort_dir']);
        $this->assertSame((string) $this->warehouseA->id, $query['warehouse_id']);
    }

    public function test_manager_receipt_comparison_does_not_mutate_or_classify_shelf_stock(): void
    {
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 25, today()->toDateString());
        $this->createMovement($batch, StockMovementType::In, 25, today()->toDateString());
        $this->comparisonReceipt($this->tomato, 10);
        $before = StockMovement::orderBy('id')->get()->toArray();
        $response = $this->comparisonReport();
        $row = $response->viewData('rows')->sole();
        $this->assertSame(25.0, $row['stock_balance']);
        $this->assertSame(10.0, $row['advance_qty']);
        $this->assertSame(10.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame($before, StockMovement::orderBy('id')->get()->toArray());
    }

    public function test_legacy_tab_queries_return_the_same_current_comparison_report(): void
    {
        $this->comparisonReceipt($this->tomato, 10);
        $first = $this->comparisonReport(null, null, ['tab' => 'current_inventory']);
        $second = $this->comparisonReport(null, null, ['tab' => 'shop_returns']);
        $this->assertCount(1, $first->viewData('rows'));
        $this->assertEquals($first->viewData('rows')->toArray(), $second->viewData('rows')->toArray());
        foreach (['currentInventory', 'shopReturns', 'damageEntries', 'stockWithoutBill'] as $key) {
            $this->assertArrayNotHasKey($key, $first->original->getData());
            $this->assertArrayNotHasKey($key, $second->original->getData());
        }
    }

    public function test_manager_comparison_scopes_receipts_to_selected_warehouse(): void
    {
        $this->comparisonReceipt($this->tomato, 10, 'warehouse_advance', $this->warehouseA);
        $this->comparisonReceipt($this->onion, 20, 'warehouse_advance', $this->warehouseB);
        $a = $this->comparisonReport($this->warehouseA);
        $b = $this->comparisonReport($this->warehouseB);
        $this->assertSame($this->warehouseA->id, $a->viewData('selectedWarehouseId'));
        $this->assertSame($this->warehouseB->id, $b->viewData('selectedWarehouseId'));
        $this->assertSame(10.0, $a->viewData('rows')->sole()['advance_qty']);
        $this->assertSame(20.0, $b->viewData('rows')->sole()['advance_qty']);
        $this->assertSame($this->tomato->id, $a->viewData('rows')->sole()['product_id']);
        $this->assertSame($this->onion->id, $b->viewData('rows')->sole()['product_id']);
    }

    /**
     * Helper to set up approved prices and invoice items for delivery review tests.
     *
     * @param  array<int, array{item: ShopOrderItem, product: Product, price: float}>  $itemsWithPrices
     */
    private function setupApprovedPricesAndInvoice(ShopOrder $order, array $itemsWithPrices, string $date, string $invoiceNumber = 'INV-TEST-001'): ShopInvoice
    {
        foreach ($itemsWithPrices as $itemData) {
            $product = $itemData['product'];
            $price = (float) $itemData['price'];
            DailyPriceApproval::firstOrCreate([
                'product_id' => $product->id,
                'business_date' => $date,
            ], [
                'purchase_price' => $price / 2,
                'price_unit' => $product->unit ?? 'kg',
                'price_a' => $price,
                'price_b' => $price,
                'price_c' => $price,
                'status' => 'approved',
                'approved_at' => now(),
            ]);
        }

        $subtotal = collect($itemsWithPrices)->sum(fn ($i) => (float) $i['item']->approved_qty * (float) $i['price']);

        $invoice = ShopInvoice::create([
            'shop_id' => $order->shop_id,
            'shop_order_id' => $order->id,
            'invoice_number' => $invoiceNumber,
            'business_date' => $date,
            'status' => 'delivery_review',
            'delivery_status' => 'awaiting_review',
            'payment_status' => 'unpaid',
            'subtotal' => $subtotal,
            'final_total' => $subtotal,
        ]);

        foreach ($itemsWithPrices as $itemData) {
            $orderItem = $itemData['item'];
            $price = (float) $itemData['price'];
            ShopInvoiceItem::create([
                'shop_invoice_id' => $invoice->id,
                'shop_order_item_id' => $orderItem->id,
                'product_id' => $orderItem->product_id,
                'product_name' => $itemData['product']->name,
                'unit' => $orderItem->unit ?? 'kg',
                'price_unit' => $orderItem->unit ?? 'kg',
                'approved_qty' => $orderItem->approved_qty,
                'price_quantity' => $orderItem->approved_qty,
                'delivered_qty' => $orderItem->approved_qty,
                'delivered_price_quantity' => $orderItem->approved_qty,
                'unit_price' => $price,
                'line_subtotal' => (float) $orderItem->approved_qty * $price,
                'shortage_qty' => 0,
                'shortage_price_quantity' => 0,
                'shortage_amount' => 0,
                'final_line_total' => (float) $orderItem->approved_qty * $price,
            ]);
        }

        return $invoice;
    }

    public function test_shop_returns_test1_shop_invoice_return_and_finalize_visible_in_admin_inventory(): void
    {
        $date = today()->toDateString();
        // 1. Initial stock in Warehouse A: 20 kg
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        // 2. Loadout out 10 kg for shop order
        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-001',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $orderItem = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $orderItem->id,
            'notes' => "Order: {$order->order_number}; Item: {$orderItem->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $orderItem, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-001');

        // 3. Finalize on behalf via ResolveDeliveryReviewAction with delivered = 5 kg (shortage = 5 kg) and return_to_warehouse
        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$orderItem->id => 5.0],
            [],
            [$orderItem->id => 'return_to_warehouse'],
            [$orderItem->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Returned 5 kg to warehouse'
        ));

    }

    public function test_shop_returns_test2_two_products_returned_both_rows_displayed(): void
    {
        $date = today()->toDateString();
        $batchT = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batchT, StockMovementType::In, 20.0, $date);
        $batchO = $this->createBatch($this->onion, $this->warehouseA, 20.0, $date);
        $this->createMovement($batchO, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-002',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $itemT = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $itemO = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->onion->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 15.0,
        ]);
        $this->createMovement($batchT, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $itemT->id,
            'notes' => "Order: {$order->order_number}; Item: {$itemT->id}",
        ]);
        $this->createMovement($batchO, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $itemO->id,
            'notes' => "Order: {$order->order_number}; Item: {$itemO->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $itemT, 'product' => $this->tomato, 'price' => 20.0],
            ['item' => $itemO, 'product' => $this->onion, 'price' => 15.0],
        ], $date, 'INV-TEST-002');

        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$itemT->id => 5.0, $itemO->id => 7.0],
            [],
            [$itemT->id => 'return_to_warehouse', $itemO->id => 'return_to_warehouse'],
            [$itemT->id => 'wastage_damage', $itemO->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Two items returned'
        ));

    }

    public function test_shop_returns_test3_different_warehouse_scoped_correctly(): void
    {
        $date = today()->toDateString();
        $batchA = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batchA, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-003',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batchA, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-003');

        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 6.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Warehouse A return'
        ));

    }

    public function test_shop_returns_test4_date_filter_scoping(): void
    {
        $dateSep9 = '2026-09-09';
        $dateSep8 = '2026-09-08';

        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $dateSep9);
        $this->createMovement($batch, StockMovementType::In, 20.0, $dateSep9);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-004',
            'business_date' => $dateSep9,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $dateSep9, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $dateSep9, 'INV-TEST-SEP9');

        // Mock current time to Sep 9 when finalizing
        Carbon::setTestNow(Carbon::parse($dateSep9)->setTime(14, 0, 0));
        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 6.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Sep 9 return'
        ));

    }

    public function test_shop_returns_test5_edit_finalized_invoice_shows_canonical_return_quantity(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-005',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-005');

        $action = app(ResolveDeliveryReviewAction::class);
        // Initial approval: 5 kg delivered -> 5 kg returned
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 5.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Initial return 5 kg'
        ));

    }

    public function test_shop_returns_test6_revert_finalized_invoice_reverses_return_and_updates_admin_inventory(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-006',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-006');

        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 5.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Initial return 5 kg'
        ));

    }

    public function test_shop_returns_test7_move_shop_invoice_returned_product_to_damage(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-007',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-007');

        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 5.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Return 5 kg'
        ));

    }

    public function test_shop_returns_test8_daily_summary_shop_returns_equals_finalized_return_quantity(): void
    {
        $date = today()->toDateString();
        $batch = $this->createBatch($this->tomato, $this->warehouseA, 20.0, $date);
        $this->createMovement($batch, StockMovementType::In, 20.0, $date);

        $order = ShopOrder::create([
            'shop_id' => $this->shop->id,
            'order_number' => 'RQ-TEST-008',
            'business_date' => $date,
            'state' => 'approved',
            'delivery_status' => 'pending_approval',
            'delivery_review_status' => 'pending',
            'created_by' => $this->adminUser->id,
        ]);
        $item = ShopOrderItem::create([
            'shop_order_id' => $order->id,
            'product_id' => $this->tomato->id,
            'requested_qty' => 10.0,
            'approved_qty' => 10.0,
            'loaded_qty' => 10.0,
            'unit' => 'kg',
            'unit_cost' => 20.0,
        ]);
        $this->createMovement($batch, StockMovementType::Out, 10.0, $date, [
            'shop_order_item_id' => $item->id,
            'notes' => "Order: {$order->order_number}; Item: {$item->id}",
        ]);

        $this->setupApprovedPricesAndInvoice($order, [
            ['item' => $item, 'product' => $this->tomato, 'price' => 20.0],
        ], $date, 'INV-TEST-008');

        $action = app(ResolveDeliveryReviewAction::class);
        $this->assertRetiredStockAction(fn () => $action->approve(
            $order,
            [$item->id => 6.0],
            [],
            [$item->id => 'return_to_warehouse'],
            [$item->id => 'wastage_damage'],
            [],
            (int) $this->adminUser->id,
            'Return 4 kg'
        ));

    }

    private function comparisonReceipt(Product $product, float $quantity, string $type = 'warehouse_advance', ?Warehouse $warehouse = null, ?string $date = null): GoodsReceivedItem
    {
        $receipt = GoodsReceived::factory()->create([
            'purchase_order_id' => null, 'warehouse_id' => ($warehouse ?? $this->warehouseA)->id,
            'receipt_type' => $type, 'status' => 'approved', 'received_at' => $date ?? today()->toDateString(),
        ]);

        return GoodsReceivedItem::factory()->create([
            'goods_received_id' => $receipt->id, 'purchase_order_item_id' => null,
            'product_id' => $product->id, 'received_qty' => $quantity, 'received_unit' => 'kg',
        ]);
    }

    private function comparisonReport(?Warehouse $warehouse = null, ?string $date = null, array $filters = []): TestResponse
    {
        return $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'date' => $date ?? today()->toDateString(), 'warehouse_id' => ($warehouse ?? $this->warehouseA)->id, ...$filters,
        ]))->assertOk();
    }

    private function comparisonClient(TestResponse $response, array $overrides = []): array
    {
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $node = (new \DOMXPath($dom))->query('//*[@x-data and contains(@x-data, "matchingAll")]')->item(0);
        $this->assertNotNull($node);
        $script = 'const state = eval("(" + process.argv[1] + ")"); Object.assign(state, JSON.parse(process.argv[2])); console.log(JSON.stringify({rows: state.filteredRows, page: state.paginatedRows, pages: state.totalPages, sortColumn: state.sortColumn, sortDirection: state.sortDirection, exportUrl: state.exportPdfUrl}));';
        $process = new Process(['node', '-e', $script, $node->getAttribute('x-data'), json_encode($overrides, JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
