<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Purchasing\POStatus;
use App\Models\AdvanceReceiveMatch;
use App\Models\BillReconciliation;
use App\Models\BillReconciliationLine;
use App\Models\Category;
use App\Models\GoodsReceived;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\Shop;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Purchasing\AutoAdvanceClearPlanningService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminCashbookInventoryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private User $adminUser;

    private User $unauthorizedUser;

    private Warehouse $warehouseA;

    private Warehouse $warehouseB;

    private Category $category;

    private Product $tomato;

    private Product $onion;

    private Product $potato;

    private Supplier $supplier;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->adminUser = User::factory()->create();
        $this->adminUser->assignRole('admin');

        $this->unauthorizedUser = User::factory()->create();

        $this->warehouseA = Warehouse::create([
            'name' => 'Main Warehouse Alpha',
            'code' => 'WH-A',
            'is_active' => true,
        ]);

        $this->warehouseB = Warehouse::create([
            'name' => 'Secondary Warehouse Beta',
            'code' => 'WH-B',
            'is_active' => true,
        ]);

        $this->shop = Shop::factory()->create([
            'name' => 'Alpha Direct Shop',
            'code' => 'SH-01',
        ]);

        $this->category = Category::factory()->create();

        $this->tomato = Product::factory()->create([
            'name' => 'Tomato Hybrid',
            'sku' => 'TOM-001',
            'unit' => 'kg',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'base_price' => 20.0,
            'is_active' => true,
        ]);

        $this->onion = Product::factory()->create([
            'name' => 'Red Onion',
            'sku' => 'ONI-001',
            'unit' => 'kg',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'base_price' => 30.0,
            'is_active' => true,
        ]);

        $this->potato = Product::factory()->create([
            'name' => 'Agra Potato',
            'sku' => 'POT-001',
            'unit' => 'kg',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
            'base_price' => 25.0,
            'is_active' => true,
        ]);

        ProductUnit::create([
            'product_id' => $this->tomato->id,
            'unit' => 'crate',
            'label' => 'Crate (25kg)',
            'conversion_to_base' => 25.0,
            'is_base' => false,
            'is_orderable' => true,
        ]);

        $this->supplier = Supplier::factory()->create(['name' => 'Green Valley Farms']);
    }

    private function createPhysicalBatch(Product $product, Warehouse $warehouse, float $qtyKg, string $date, ?GoodsReceived $grn = null): StockBatch
    {
        return StockBatch::create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'goods_received_id' => $grn?->id,
            'reference' => 'BATCH-TEST-'.Str::upper(Str::random(6)),
            'total_kg' => $qtyKg,
            'available_kg' => $qtyKg,
            'cost_per_kg' => 20.0,
            'received_at' => $date,
            'created_at' => Carbon::parse($date)->setTime(10, 0, 0),
            'created_by' => $this->adminUser->id,
            'warehouse_receive_pending' => false,
            'warehouse_confirmed_at' => Carbon::parse($date)->setTime(10, 0, 0),
            'warehouse_confirmed_by' => $this->adminUser->id,
        ]);
    }

    private function createConfirmedReconciliation(Product $product, ?Warehouse $warehouse, float $billedBaseQty, string $date, ?GoodsReceived $grn = null): BillReconciliation
    {
        $recon = BillReconciliation::create([
            'goods_received_id' => $grn?->id,
            'warehouse_id' => $warehouse?->id,
            'status' => 'confirmed',
            'source_type' => 'purchaser_bill',
            'total_bill_base_qty' => $billedBaseQty,
            'total_matched_base_qty' => $billedBaseQty,
            'total_new_receive_base_qty' => 0.0,
            'confirmed_at' => Carbon::parse($date)->setTime(12, 0, 0),
            'confirmed_by' => $this->adminUser->id,
            'created_at' => Carbon::parse($date)->setTime(12, 0, 0),
        ]);

        BillReconciliationLine::create([
            'bill_reconciliation_id' => $recon->id,
            'product_id' => $product->id,
            'bill_qty' => $billedBaseQty,
            'bill_unit' => $product->unit,
            'bill_base_qty' => $billedBaseQty,
            'matched_base_qty' => $billedBaseQty,
            'new_receive_base_qty' => 0.0,
            'line_status' => 'exact',
            'created_at' => Carbon::parse($date)->setTime(12, 0, 0),
        ]);

        return $recon;
    }

    private function createAdvanceGrn(Warehouse $warehouse, Product $product, float $qty, string $date, string $billStatus = 'bill_pending', ?Carbon $clearedAt = null): GoodsReceived
    {
        $grn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => null,
            'grn_number' => 'GRN-ADV-'.Str::upper(Str::random(6)),
            'status' => 'approved',
            'bill_status' => $billStatus,
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $warehouse->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $date,
            'matched_at' => $clearedAt,
            'updated_at' => $clearedAt ?: Carbon::parse($date)->setTime(10, 0, 0),
            'created_at' => Carbon::parse($date)->setTime(10, 0, 0),
        ]);

        $item = $grn->items()->create([
            'product_id' => $product->id,
            'received_qty' => $qty,
            'received_unit' => $product->unit,
            'variance' => 0,
        ]);

        $batch = $this->createPhysicalBatch($product, $warehouse, $qty, $date, $grn);

        if ($billStatus === 'bill_available') {
            $billGrn = GoodsReceived::create([
                'public_uuid' => (string) Str::uuid(),
                'purchase_order_id' => null,
                'grn_number' => 'GRN-BILL-'.Str::upper(Str::random(6)),
                'status' => 'approved',
                'bill_status' => 'bill_available',
                'receipt_type' => 'normal_purchase',
                'warehouse_id' => $warehouse->id,
                'received_by' => $this->adminUser->id,
                'received_at' => $clearedAt ?: $date,
            ]);
            $billItem = $billGrn->items()->create([
                'product_id' => $product->id,
                'received_qty' => $qty,
                'received_unit' => $product->unit,
                'variance' => 0,
            ]);

            AdvanceReceiveMatch::create([
                'advance_goods_received_id' => $grn->id,
                'advance_goods_received_item_id' => $item->id,
                'advance_stock_batch_id' => $batch->id,
                'bill_goods_received_id' => $billGrn->id,
                'bill_goods_received_item_id' => $billItem->id,
                'product_id' => $product->id,
                'matched_qty' => $qty,
                'matched_unit' => $product->unit,
                'base_qty' => $qty,
                'conversion_to_base' => 1.0,
                'confirmed_by' => $this->adminUser->id,
                'confirmed_at' => $clearedAt ?: Carbon::parse($date),
                'created_at' => $clearedAt ?: Carbon::parse($date),
                'updated_at' => $clearedAt ?: Carbon::parse($date),
            ]);

            if ($clearedAt !== null) {
                DB::table('advance_receive_matches')->where('advance_goods_received_id', $grn->id)->update([
                    'confirmed_at' => $clearedAt,
                    'created_at' => $clearedAt,
                    'updated_at' => $clearedAt,
                ]);
            }
        }

        if ($clearedAt !== null) {
            DB::table('goods_received')->where('id', $grn->id)->update([
                'matched_at' => $clearedAt,
                'updated_at' => $clearedAt,
            ]);
        }

        return $grn;
    }

    private function createBillPendingReceiptForPo(PurchaseOrder $po): GoodsReceived
    {
        $grn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => $po->id,
            'grn_number' => 'GRN-BILL-'.$po->po_number,
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'normal_purchase',
            'warehouse_id' => $po->warehouse_id ?? $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => $po->order_date?->toDateString() ?: '2026-09-02',
            'created_at' => Carbon::parse($po->order_date?->toDateString() ?: '2026-09-02')->setTime(10, 0, 0),
        ]);

        foreach ($po->items as $item) {
            $grn->items()->create([
                'purchase_order_item_id' => $item->id,
                'product_id' => $item->product_id,
                'received_qty' => $item->quantity,
                'received_unit' => $item->purchase_unit ?: $item->unit ?: 'kg',
                'variance' => 0,
            ]);
        }

        return $grn;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 1. DAILY INVENTORY TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_daily_inventory_renders_today_advances_and_summary(): void
    {
        $advTomato = $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-02');
        $advOnion = $this->createAdvanceGrn($this->warehouseA, $this->onion, 60.0, '2026-09-02');

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'today_advances',
            'date' => '2026-09-02',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertSee('Tomato Hybrid');
        $response->assertSee('Red Onion');
        $response->assertSee($advTomato->grn_number);
        $response->assertSee($advOnion->grn_number);
        $rows = $response->viewData('rows')->keyBy('product_id');
        $this->assertCount(2, $rows);
        $this->assertSame(100.0, $rows[$this->tomato->id]['advance_qty']);
        $this->assertSame(60.0, $rows[$this->onion->id]['advance_qty']);
        $this->assertSame(160.0, $response->viewData('summary')['total_advance_qty']);
        $this->assertSame(2, $response->viewData('managerSummary')['advance_receives']['count']);
    }

    public function test_current_comparison_scopes_advance_receipts_to_selected_business_date(): void
    {
        $adv1 = $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-01');
        $adv2 = $this->createAdvanceGrn($this->warehouseA, $this->tomato, 50.0, '2026-09-02');

        $res = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'unbilled_inventory',
            'date' => '2026-09-02',
            'warehouse_id' => $this->warehouseA->id,
        ]));
        $res->assertOk();
        $res->assertDontSee($adv1->grn_number);
        $res->assertSee($adv2->grn_number);
        $row = $res->viewData('rows')->sole();
        $this->assertSame(50.0, $row['advance_qty']);
        $this->assertSame(50.0, $row['unmatched_adv_qty']);
        $this->assertSame($adv2->id, $res->viewData('managerSummary')['advance_receives']['items'][0]['id']);
        $this->assertDatabaseHas('goods_received', ['id' => $adv1->id, 'deleted_at' => null]);
    }

    public function test_daily_inventory_search_and_pagination(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 50.0, '2026-09-02');
        $this->createAdvanceGrn($this->warehouseA, $this->onion, 60.0, '2026-09-02');

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'today_advances',
            'date' => '2026-09-02',
            'search' => 'TOM-001',
        ]));

        $response->assertOk();
        $state = $this->comparisonClient($response, ['search' => 'TOM-001', 'perPage' => 1]);
        $this->assertSame([$this->tomato->id], array_column($state['rows'], 'product_id'));
        $this->assertSame([$this->tomato->id], array_column($state['page'], 'product_id'));
        $this->assertSame(1, $state['pages']);
        $this->assertCount(2, $response->viewData('rows'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 2. PENDING BILLS TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_pending_receipts_include_unreceived_warehouse_purchase_order(): void
    {
        $poPending = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => null,
            'fulfillment_type' => 'warehouse',
            'po_number' => 'PO-PENDING-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $poPending->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 100.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 2000.0,
        ]);

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'pending_bills',
            'date' => '2026-09-02',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertSee('PO-PENDING-001');
        $response->assertSee('Green Valley Farms');
        $this->assertSame(1, $response->viewData('pendingBillsCount'));
        $pending = $response->viewData('pendingBillsList')[0];
        $this->assertSame('po', $pending['type']);
        $this->assertSame($poPending->id, $pending['id']);
        $this->assertSame(100.0, $pending['qty']);
        $this->assertTrue($response->viewData('rows')->isEmpty());
    }

    public function test_fully_received_orders_are_excluded_from_pending_bills(): void
    {
        $poReceived = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-FULL-REC-001',
            'status' => POStatus::Received,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $poReceived->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 50.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1000.0,
        ]);

        $grn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => $poReceived->id,
            'grn_number' => 'GRN-REC-001',
            'status' => 'approved',
            'bill_status' => 'bill_available',
            'receipt_type' => 'normal_purchase',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => '2026-09-02',
        ]);
        $this->createPhysicalBatch($this->tomato, $this->warehouseA, 50.0, '2026-09-02', $grn);

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'pending_bills',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertDontSee('PO-FULL-REC-001');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 3. ADVANCE BILLS & RETENTION TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_historical_comparison_preserves_advance_quantity_on_its_business_date(): void
    {
        // Old open advance received 30 days ago
        $oldAdvance = $this->createAdvanceGrn($this->warehouseA, $this->tomato, 150.0, '2026-08-01', 'bill_pending');

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'unbilled_inventory',
            'date' => '2026-08-01',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertSee($oldAdvance->grn_number);
        $this->assertSame('2026-08-01', $response->viewData('date'));
        $row = $response->viewData('rows')->sole();
        $this->assertSame(150.0, $row['advance_qty']);
        $this->assertSame(150.0, $row['unmatched_adv_qty']);
        $this->assertSame($oldAdvance->id, $response->viewData('managerSummary')['advance_receives']['items'][0]['id']);
    }

    public function test_cleared_advances_are_hidden_from_unbilled_inventory(): void
    {
        // Fully cleared advance has remaining balance = 0
        $clearedAdvance = $this->createAdvanceGrn(
            $this->warehouseA,
            $this->tomato,
            80.0,
            '2026-08-10',
            'bill_available',
            now()->subDay()
        );

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'unbilled_inventory',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertDontSee($clearedAdvance->grn_number);

        // Verify record is NOT deleted from database
        $this->assertDatabaseHas('goods_received', [
            'id' => $clearedAdvance->id,
            'deleted_at' => null,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 4. AUTO MATCH & CLEAR WORKFLOW TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_auto_clear_plan_preview_endpoint_returns_valid_json(): void
    {
        // Create open advance: Tomato 100 KG
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-02', 'bill_pending');

        // Create pending PO: Tomato 60 KG
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-AUTO-TEST-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 60.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1200.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $response = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $response->assertOk();
        $response->assertJsonPath('status', 'success');
        $response->assertJsonPath('data.summary.ready_bills', 1);
        $this->assertEquals(60.0, (float) $response->json('data.summary.matched_base_qty'));
        $this->assertNotEmpty($response->json('data.plan_hash'));
    }

    public function test_auto_clear_execute_endpoint_reconciles_and_is_idempotent(): void
    {
        // 1. Setup open advance and pending PO
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-02', 'bill_pending');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-AUTO-EXEC-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 60.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1200.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $plan = app(AutoAdvanceClearPlanningService::class)->buildAutoClearPlan(
            $this->warehouseA->id,
            $this->adminUser->id
        );

        $clientSubmissionId = (string) Str::uuid();

        // 2. Execute plan
        $executeRes = $this->actingAs($this->adminUser)->postJson(route('admin.cashbook.inventory.auto-clear-execute'), [
            'warehouse_id' => $this->warehouseA->id,
            'plan_hash' => $plan['plan_hash'],
            'client_submission_id' => $clientSubmissionId,
        ]);

        $executeRes->assertOk();
        $executeRes->assertJsonPath('status', 'success');
        $executeRes->assertJsonPath('data.summary.processed', 1);
        $this->assertEquals(60.0, (float) $executeRes->json('data.summary.matched_base_qty'));

        // 3. Idempotency check: Repeat identical submission
        $repeatRes = $this->actingAs($this->adminUser)->postJson(route('admin.cashbook.inventory.auto-clear-execute'), [
            'warehouse_id' => $this->warehouseA->id,
            'plan_hash' => $plan['plan_hash'],
            'client_submission_id' => $clientSubmissionId,
        ]);

        $repeatRes->assertOk();
        $repeatRes->assertJsonPath('status', 'success');
        $repeatRes->assertJsonPath('data.summary.processed', 1);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 5. MANUAL MATCH TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_manual_match_suggestions_and_execution(): void
    {
        $advanceGrn = $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-02', 'bill_pending');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-MANUAL-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $poItem = $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 40.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 800.0,
        ]);

        // 1. Get suggestions
        $sugRes = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.manual-match-suggestions', [
            'order' => $po->id,
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $sugRes->assertOk();
        $sugRes->assertJsonPath('status', 'success');
        $sugRes->assertJsonPath('data.items.0.product_id', $this->tomato->id);

        // 2. Execute manual match
        $execRes = $this->actingAs($this->adminUser)->postJson(route('admin.cashbook.inventory.manual-match', ['order' => $po->id]), [
            'warehouse_id' => $this->warehouseA->id,
            'items' => [
                [
                    'product_id' => $this->tomato->id,
                    'purchase_order_item_id' => $poItem->id,
                    'received_qty' => 40.0,
                    'unit' => 'kg',
                ],
            ],
            'advance_matches' => [
                [
                    'advance_goods_received_id' => $advanceGrn->id,
                    'advance_goods_received_item_id' => $advanceGrn->items->first()->id,
                    'purchase_order_item_id' => $poItem->id,
                    'product_id' => $this->tomato->id,
                    'matched_qty' => 40.0,
                    'unit' => 'kg',
                ],
            ],
        ]);

        $execRes->assertOk();
        $execRes->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('advance_receive_matches', [
            'advance_goods_received_id' => $advanceGrn->id,
            'product_id' => $this->tomato->id,
            'matched_qty' => 40.0,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 6. AUTHORIZATION TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_unauthorized_users_are_forbidden(): void
    {
        $this->unauthorizedUser->assignRole('shop');
        $response = $this->actingAs($this->unauthorizedUser)->getJson(route('admin.cashbook.inventory'));
        $response->assertForbidden();
    }

    public function test_unauthorized_warehouse_request_is_rejected(): void
    {
        $warehouseUser = User::factory()->create();
        $warehouseUser->assignRole('purchase');
        $warehouseUser->warehouses()->attach($this->warehouseA->id);

        $response = $this->actingAs($warehouseUser)->getJson(route('admin.cashbook.inventory', [
            'warehouse_id' => $this->warehouseB->id,
        ]));
        $response->assertForbidden();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 7. PERFORMANCE: BOUNDED QUERY COUNTS
    // ─────────────────────────────────────────────────────────────────────────

    public function test_daily_inventory_query_count_is_bounded(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $p = Product::factory()->create([
                'name' => 'Product '.$i,
                'sku' => 'PROD-'.$i,
                'category_id' => $this->category->id,
                'default_warehouse_id' => $this->warehouseA->id,
            ]);
            $this->createPhysicalBatch($p, $this->warehouseA, 100.0, '2026-09-02');
            $this->createConfirmedReconciliation($p, $this->warehouseA, 80.0, '2026-09-02');
        }

        // Warm up authentication and session caches
        $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'daily_inventory',
            'date' => '2026-09-02',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'tab' => 'daily_inventory',
            'date' => '2026-09-02',
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $queries = DB::getQueryLog();
        $response->assertOk();

        // Must be <= 25 queries total (bounded aggregate queries, zero N+1 per product row)
        $this->assertLessThanOrEqual(25, count($queries), 'Query count for Daily Inventory must be bounded');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // 8. PHASE 2A: AUTO MATCH & CLEAR MODAL TESTS (CASES 1 - 11)
    // ─────────────────────────────────────────────────────────────────────────

    public function test_phase2a_1_full_match_line_renders_in_ready_table_payload(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 50.0, '2026-09-02');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-FULL-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 50.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1000.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('status', 'success');
        $res->assertJsonPath('data.summary.ready_bills', 1);
        $res->assertJsonPath('data.summary.full_bills', 1);
        $res->assertJsonPath('data.summary.partial_bills', 0);

        $line = $res->json('data.ready_bills.0.lines.0');
        $this->assertEquals('FULL_MATCH', $line['classification']);
        $this->assertEquals(50.0, (float) $line['matched_base_qty']);
        $this->assertEquals(0.0, (float) $line['remaining_unmatched_base_qty']);
    }

    public function test_phase2a_2_partial_line_shows_match_qty_and_remaining(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 60.0, '2026-09-02');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-PART-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 100.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 2000.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('data.summary.partial_bills', 1);
        $res->assertJsonPath('data.ready_bills.0.match_type', 'partial_match');

        $line = $res->json('data.ready_bills.0.lines.0');
        $this->assertEquals('PARTIAL_MATCH', $line['classification']);
        $this->assertEquals(60.0, (float) $line['matched_base_qty']);
        $this->assertEquals(40.0, (float) $line['remaining_unmatched_base_qty']);
    }

    public function test_phase2a_3_unit_difference_renders_correct_reason(): void
    {
        // Banana Stem with piece base unit, advance received as kg, bill as piece
        $stem = Product::factory()->create([
            'name' => 'Banana Stem Test',
            'sku' => 'STEM-001',
            'unit' => 'piece',
            'category_id' => $this->category->id,
            'default_warehouse_id' => $this->warehouseA->id,
        ]);

        // Advance in kg
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'grn_number' => 'GRN-ADV-STEM-KG',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => '2026-09-02',
        ]);
        $advGrn->items()->create([
            'product_id' => $stem->id,
            'received_qty' => 142.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        $this->createPhysicalBatch($stem, $this->warehouseA, 142.0, '2026-09-02', $advGrn);

        // Bill in piece
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-DIFF-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $stem->id,
            'quantity' => 20.0,
            'purchase_unit' => 'piece',
            'unit_price' => 10.0,
            'total_price' => 200.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('data.summary.skipped_bills', 1);
        $line = $res->json('data.skipped_bills.0.lines.0');
        $this->assertEquals('UNIT_DIFFERENCE', $line['classification']);
        $this->assertEquals('UNIT_DIFFERENCE', $line['unmatched_reason']);
    }

    public function test_phase2a_4_no_advance_renders_correct_reason(): void
    {
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-NOADV-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->potato->id, // zero potato advances exist
            'quantity' => 30.0,
            'unit' => 'kg',
            'unit_price' => 25.0,
            'total_price' => 750.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('data.summary.skipped_bills', 1);
        $line = $res->json('data.skipped_bills.0.lines.0');
        $this->assertEquals('NO_ADVANCE', $line['classification']);
        $this->assertEquals('NO_ADVANCE', $line['unmatched_reason']);
    }

    public function test_phase2a_5_exhausted_renders_correct_reason(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 50.0, '2026-09-01');

        // Bill 1 consumes the 50 kg
        $po1 = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-FIFO-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-01',
            'created_by' => $this->adminUser->id,
        ]);
        $po1->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 50.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1000.0,
        ]);
        $this->createBillPendingReceiptForPo($po1);

        // Bill 2 arrives on 2026-09-02, advance is exhausted
        $po2 = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-FIFO-002',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-01',
            'created_by' => $this->adminUser->id,
        ]);
        $po2->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 20.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 400.0,
        ]);
        $this->createBillPendingReceiptForPo($po2);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $this->assertCount(1, $res->json('data.ready_bills'));
        $this->assertCount(1, $res->json('data.skipped_bills'));

        $skippedLine = $res->json('data.skipped_bills.0.lines.0');
        $this->assertEquals('ADVANCE_EXHAUSTED', $skippedLine['classification']);
    }

    public function test_phase2a_6_unconfirmed_renders_quantity_but_cannot_execute(): void
    {
        // Unconfirmed physical batch (warehouse_receive_pending = true)
        $advGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'grn_number' => 'GRN-ADV-UNCONF-001',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'warehouse_advance',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => '2026-09-02',
        ]);
        $advGrn->items()->create([
            'product_id' => $this->tomato->id,
            'received_qty' => 50.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        StockBatch::create([
            'product_id' => $this->tomato->id,
            'warehouse_id' => $this->warehouseA->id,
            'goods_received_id' => $advGrn->id,
            'reference' => 'BATCH-UNCONF',
            'total_kg' => 50.0,
            'available_kg' => 50.0,
            'cost_per_kg' => 20.0,
            'received_at' => '2026-09-02',
            'warehouse_receive_pending' => true,
            'created_by' => $this->adminUser->id,
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-UNCONF-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 50.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1000.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('data.summary.ready_bills', 0);
        $res->assertJsonPath('data.summary.skipped_bills', 1);

        $line = $res->json('data.skipped_bills.0.lines.0');
        $this->assertEquals('UNCONFIRMED_ADVANCE', $line['classification']);
        $this->assertEquals(50.0, (float) $line['unconfirmed_advance_qty']);
    }

    public function test_phase2a_7_multiple_advance_allocations_produce_one_bill_item_row(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 60.0, '2026-09-02');
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 40.0, '2026-09-02');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-MULTI-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 100.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 2000.0,
        ]);
        $billGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => $po->id,
            'grn_number' => 'GRN-BILL-P2A-001',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'normal_purchase',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => '2026-09-02',
            'created_at' => Carbon::parse('2026-09-02')->setTime(10, 0, 0),
        ]);
        $billGrn->items()->create([
            'purchase_order_item_id' => $po->items->first()->id,
            'product_id' => $this->tomato->id,
            'received_qty' => 100.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $bill = $res->json('data.ready_bills.0');
        $this->assertCount(1, $bill['lines'], 'Must have exactly ONE line row for the bill item');

        $line = $bill['lines'][0];
        $this->assertEquals(100.0, (float) $line['matched_base_qty']);
        $this->assertCount(2, $line['matches'], 'Must contain 2 advance allocation records');
    }

    public function test_phase2a_8_same_product_on_two_genuine_bill_items_stays_as_two_rows(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 100.0, '2026-09-02');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-TWO-ITEMS',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $poItem1 = $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 25.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 500.0,
        ]);
        $poItem2 = $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 35.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 700.0,
        ]);
        $billGrn = GoodsReceived::create([
            'public_uuid' => (string) Str::uuid(),
            'purchase_order_id' => $po->id,
            'grn_number' => 'GRN-BILL-P2A-TWO',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'receipt_type' => 'normal_purchase',
            'warehouse_id' => $this->warehouseA->id,
            'received_by' => $this->adminUser->id,
            'received_at' => '2026-09-02',
            'created_at' => Carbon::parse('2026-09-02')->setTime(10, 0, 0),
        ]);
        $billGrn->items()->create([
            'purchase_order_item_id' => $poItem1->id,
            'product_id' => $this->tomato->id,
            'received_qty' => 25.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);
        $billGrn->items()->create([
            'purchase_order_item_id' => $poItem2->id,
            'product_id' => $this->tomato->id,
            'received_qty' => 35.0,
            'received_unit' => 'kg',
            'variance' => 0,
        ]);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $bill = $res->json('data.ready_bills.0');
        $this->assertCount(2, $bill['lines'], 'Two genuine separate item lines for same product must stay as two rows');
    }

    public function test_phase2a_9_zero_remaining_item_is_hidden(): void
    {
        // PO with an item that has 0 remaining quantity
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-ZERO-001',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 0.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 0.0,
        ]);

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $res->assertJsonPath('data.summary.ready_bills', 0);
    }

    public function test_phase2a_10_all_warehouses_cannot_silently_execute_warehouse_1(): void
    {
        // 1. Missing warehouse_id in plan request fails validation (422)
        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan'));
        $res->assertUnprocessable();

        // 2. View without warehouse_id initializes Alpine with empty currentWarehouseId
        $viewRes = $this->actingAs($this->adminUser)->get(route('admin.cashbook.inventory', [
            'date' => '2026-09-02',
        ]));
        $viewRes->assertOk();
        $viewRes->assertSee("currentWarehouseId: ''", false);
    }

    public function test_phase2a_11_modal_totals_equal_planner_output(): void
    {
        $this->createAdvanceGrn($this->warehouseA, $this->tomato, 50.0, '2026-09-02');
        $this->createAdvanceGrn($this->warehouseA, $this->onion, 30.0, '2026-09-02');

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouseA->id,
            'destination_shop_id' => $this->shop->id,
            'po_number' => 'PO-P2A-TOTALS',
            'status' => POStatus::Approved,
            'order_date' => '2026-09-02',
            'created_by' => $this->adminUser->id,
        ]);
        $po->items()->create([
            'product_id' => $this->tomato->id,
            'quantity' => 50.0,
            'unit' => 'kg',
            'unit_price' => 20.0,
            'total_price' => 1000.0,
        ]);
        $this->createBillPendingReceiptForPo($po);

        $plannerOutput = app(AutoAdvanceClearPlanningService::class)->buildAutoClearPlan(
            $this->warehouseA->id,
            $this->adminUser->id
        );

        $res = $this->actingAs($this->adminUser)->getJson(route('admin.cashbook.inventory.auto-clear-plan', [
            'warehouse_id' => $this->warehouseA->id,
        ]));

        $res->assertOk();
        $apiSummary = $res->json('data.summary');

        $this->assertEquals($plannerOutput['summary']['ready_bills'], $apiSummary['ready_bills']);
        $this->assertEquals($plannerOutput['summary']['full_bills'], $apiSummary['full_bills']);
        $this->assertEquals($plannerOutput['summary']['partial_bills'], $apiSummary['partial_bills']);
        $this->assertEquals($plannerOutput['summary']['skipped_bills'], $apiSummary['skipped_bills']);
        $this->assertEquals($plannerOutput['summary']['matched_base_qty'], (float) $apiSummary['matched_base_qty']);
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
        $script = 'const state = eval("(" + process.argv[1] + ")"); Object.assign(state, JSON.parse(process.argv[2])); console.log(JSON.stringify({rows: state.filteredRows, page: state.paginatedRows, pages: state.totalPages, printUrl: state.printUrl, exportUrl: state.exportPdfUrl}));';
        $process = new Process(['node', '-e', $script, $node->getAttribute('x-data'), json_encode($overrides, JSON_THROW_ON_ERROR)]);
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }
}
