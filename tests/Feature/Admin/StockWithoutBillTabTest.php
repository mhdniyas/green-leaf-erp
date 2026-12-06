<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdvanceReceiveMatch;
use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockWithoutBillTabTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse1;

    private Warehouse $warehouse2;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->warehouse1 = Warehouse::factory()->create(['name' => 'Warehouse 1']);
        $this->warehouse2 = Warehouse::factory()->create(['name' => 'Warehouse 2']);

        $this->product = Product::factory()->create([
            'name' => 'Test Product',
            'sku' => 'TP-001',
            'unit' => 'KG',
        ]);
    }

    public function test_legacy_stock_without_bill_query_shows_empty_current_report(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin/cashbook/inventory?tab=stock_without_bill&date=2026-09-09');

        $response->assertOk()->assertViewIs('admin.cashbook.reports.inventory');
        $this->assertTrue($response->viewData('rows')->isEmpty());
        $this->assertSame('2026-09-09', $response->viewData('date'));
        $this->assertSame(0.0, $response->viewData('summary')['total_advance_qty']);
        $this->assertSame(0, $response->viewData('managerSummary')['advance_receives']['count']);
        $this->assertArrayNotHasKey('tab', $response->original->getData());
    }

    public function test_legacy_stock_without_bill_query_shows_current_advance_quantities(): void
    {
        $grn = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse1->id,
            'receipt_type' => 'warehouse_advance',
            'status' => 'received',
            'bill_status' => 'bill_pending',
            'grn_number' => 'GRN-ADV-001',
            'received_at' => '2026-09-09 10:00:00',
        ]);

        GoodsReceivedItem::factory()->create([
            'goods_received_id' => $grn->id,
            'product_id' => $this->product->id,
            'received_qty' => 50,
            'received_unit' => 'KG',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/cashbook/inventory?tab=stock_without_bill&date=2026-09-09');

        $response->assertOk();
        $row = $response->viewData('rows')->sole();
        $this->assertSame($this->product->id, $row['product_id']);
        $this->assertSame(50.0, $row['advance_qty']);
        $this->assertSame(50.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame('none', $row['action_type']);
        $this->assertSame($grn->id, $response->viewData('managerSummary')['advance_receives']['items'][0]['id']);
    }

    public function test_current_report_scopes_advance_to_first_warehouse(): void
    {
        $grn = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse1->id,
            'receipt_type' => 'warehouse_advance',
            'status' => 'received',
            'bill_status' => 'bill_pending',
            'received_at' => '2026-09-09 10:00:00',
        ]);

        GoodsReceivedItem::factory()->create([
            'goods_received_id' => $grn->id,
            'product_id' => $this->product->id,
            'received_qty' => 10,
            'received_unit' => 'KG',
        ]);

        $url = sprintf('/admin/cashbook/inventory?tab=stock_without_bill&date=2026-09-09&warehouse_id=%d', $this->warehouse1->id);
        $response = $this->actingAs($this->admin)->get($url);

        $response->assertOk();
        $this->assertSame($this->warehouse1->id, $response->viewData('selectedWarehouseId'));
        $row = $response->viewData('rows')->sole();
        $this->assertSame($this->product->id, $row['product_id']);
        $this->assertSame(10.0, $row['advance_qty']);
        $this->assertSame(10.0, $row['unmatched_adv_qty']);
        $this->assertSame($grn->id, $response->viewData('managerSummary')['advance_receives']['items'][0]['id']);
        $other = $this->actingAs($this->admin)->get(route('admin.cashbook.inventory', [
            'date' => '2026-09-09',
            'warehouse_id' => $this->warehouse2->id,
        ]))->assertOk();
        $this->assertTrue($other->viewData('rows')->isEmpty());
        $this->assertSame(0, $other->viewData('managerSummary')['advance_receives']['count']);
    }

    public function test_current_report_scopes_advance_to_second_warehouse(): void
    {
        $grn = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse2->id,
            'receipt_type' => 'warehouse_advance',
            'status' => 'received',
            'bill_status' => 'bill_pending',
            'received_at' => '2026-09-09 10:00:00',
        ]);

        GoodsReceivedItem::factory()->create([
            'goods_received_id' => $grn->id,
            'product_id' => $this->product->id,
            'received_qty' => 25,
            'received_unit' => 'KG',
        ]);

        $url = sprintf('/admin/cashbook/inventory?tab=stock_without_bill&date=2026-09-09&warehouse_id=%d', $this->warehouse2->id);
        $response = $this->actingAs($this->admin)->get($url);

        $response->assertOk();
        $this->assertSame($this->warehouse2->id, $response->viewData('selectedWarehouseId'));
        $row = $response->viewData('rows')->sole();
        $this->assertSame($this->product->id, $row['product_id']);
        $this->assertSame(25.0, $row['advance_qty']);
        $this->assertSame(25.0, $row['unmatched_adv_qty']);
        $this->assertSame($grn->id, $response->viewData('managerSummary')['advance_receives']['items'][0]['id']);
        $other = $this->actingAs($this->admin)->get(route('admin.cashbook.inventory', [
            'date' => '2026-09-09',
            'warehouse_id' => $this->warehouse1->id,
        ]))->assertOk();
        $this->assertTrue($other->viewData('rows')->isEmpty());
        $this->assertSame(0, $other->viewData('managerSummary')['advance_receives']['count']);
    }

    public function test_current_report_keeps_historical_advance_and_incomplete_match_evidence(): void
    {
        // Historical advance received on an earlier business date.
        $grn1 = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse1->id,
            'receipt_type' => 'warehouse_advance',
            'status' => 'received',
            'bill_status' => 'bill_pending',
            'received_at' => '2025-01-01 10:00:00',
            'created_at' => '2025-01-01 10:00:00',
        ]);

        // Item quantity and unit remain available at the historical date.
        GoodsReceivedItem::factory()->create([
            'goods_received_id' => $grn1->id,
            'product_id' => $this->product->id,
            'received_qty' => 10,
            'received_unit' => 'KG',
        ]);

        // 3. Historical Advance with zero items
        GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse1->id,
            'receipt_type' => 'warehouse_advance',
            'status' => 'received',
            'bill_status' => 'bill_pending',
            'received_at' => '2025-02-01 10:00:00',
        ]);

        // 4. Historical AdvanceReceiveMatch with null links
        $billGrn = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse1->id,
            'receipt_type' => null,
            'status' => 'approved',
            'bill_status' => 'billed',
        ]);

        AdvanceReceiveMatch::query()->create([
            'advance_goods_received_id' => $grn1->id,
            'advance_goods_received_item_id' => null,
            'bill_goods_received_id' => $billGrn->id,
            'bill_goods_received_item_id' => null,
            'product_id' => $this->product->id,
            'matched_qty' => 2,
            'matched_unit' => 'KG',
            'base_qty' => 2,
            'conversion_to_base' => 1.0,
            'confirmed_at' => '2026-09-09 12:00:00',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/cashbook/inventory?tab=stock_without_bill&date=2026-09-09');

        $response->assertOk();
        $this->assertTrue($response->viewData('rows')->isEmpty());
        $this->assertSame(0.0, $response->viewData('summary')['total_advance_qty']);
        $historical = $this->actingAs($this->admin)->get(route('admin.cashbook.inventory', [
            'date' => '2025-01-01', 'warehouse_id' => $this->warehouse1->id,
        ]))->assertOk();
        $row = $historical->viewData('rows')->sole();
        $this->assertSame(10.0, $row['advance_qty']);
        $this->assertSame(10.0, $row['unmatched_adv_qty']);
        $this->assertSame(0.0, $row['matched_bill_qty']);
        $this->assertDatabaseHas('advance_receive_matches', [
            'advance_goods_received_id' => $grn1->id,
            'advance_goods_received_item_id' => null,
            'bill_goods_received_item_id' => null,
            'base_qty' => 2,
        ]);
    }
}
