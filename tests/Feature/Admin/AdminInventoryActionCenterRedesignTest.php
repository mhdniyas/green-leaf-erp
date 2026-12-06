<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\GoodsReceived;
use App\Models\GoodsReceivedItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Shop;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AdminInventoryActionCenterRedesignTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Product $productA;

    private Product $productB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->warehouse = Warehouse::factory()->create([
            'name' => 'Main Vegetable Hub',
            'code' => 'MAIN-HUB',
            'is_active' => true,
        ]);

        $this->productA = Product::factory()->create([
            'name' => 'Tomato Local',
            'sku' => 'TOM-LOC',
            'unit' => 'KG',
            'default_warehouse_id' => $this->warehouse->id,
        ]);

        $this->productB = Product::factory()->create([
            'name' => 'Onion Red',
            'sku' => 'ONI-RED',
            'unit' => 'KG',
            'default_warehouse_id' => $this->warehouse->id,
        ]);
    }

    public function test_top_summary_renders_exactly_four_cards(): void
    {
        $this->receipt($this->productA, 7, 'kg', 'warehouse_advance');
        $this->receipt($this->productA, 5, 'kg', 'normal_purchase');
        $response = $this->report();
        $this->assertSame(7.0, $response->viewData('summary')['total_advance_qty']);
        $this->assertSame(5.0, $response->viewData('summary')['total_bill_qty']);
        $this->assertSame(0.0, $response->viewData('summary')['total_matched_qty']);
        foreach (['Purchase Bills', 'Advance Receives', 'Pending Bills After Match', 'Unit Fix Required'] as $label) {
            $response->assertSee($label);
        }
        $manager = $response->viewData('managerSummary');
        $this->assertSame(1, $manager['purchase_bills']['count']);
        $this->assertSame(1, $manager['advance_receives']['count']);
        $this->assertSame(1, $manager['pending_bills_after_match']['pending_products_count']);
        $this->assertSame(0, $manager['unit_fix_required']['count']);
    }

    public function test_manager_report_has_current_cards_without_legacy_tabs(): void
    {
        $response = $this->report();
        foreach (['Daily Inventory Comparison', 'Purchase Bills', 'Advance Receives', 'Pending Bills After Match', 'Unit Fix Required'] as $label) {
            $response->assertSee($label);
        }
        $data = $response->viewData('managerSummary');
        $this->assertSame([], $data['purchase_bills']['items']);
        $this->assertSame([], $data['advance_receives']['items']);
        foreach (['shop_returns', 'damage', 'unit_differences', 'physical_check'] as $tab) {
            $response->assertDontSee('data-tab="'.$tab.'"', false);
        }
    }

    public function test_advance_receipts_show_unmatched_quantity_and_receipt_identity(): void
    {
        $item = $this->receipt($this->productA, 120, 'KG', 'warehouse_advance');
        $response = $this->report(['tab' => 'advance_pending']);
        $row = $response->viewData('rows')->sole();
        $this->assertSame($this->productA->id, $row['product_id']);
        $this->assertSame(120.0, $row['advance_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame('none', $row['action_type']);
        $this->assertSame($item->goods_received_id, $response->viewData('managerSummary')['advance_receives']['items'][0]['id']);
    }

    public function test_bills_match_tab_renders_pending_bills_and_ready_to_match(): void
    {
        $po = PurchaseOrder::factory()->create([
            'status' => 'approved',
            'po_number' => 'PO-TEST-101',
        ]);

        PurchaseOrderItem::factory()->create([
            'purchase_order_id' => $po->id,
            'product_id' => $this->productB->id,
            'quantity' => 50,
            'unit_price' => 20,
        ]);

        $billGrn = GoodsReceived::factory()->create([
            'warehouse_id' => $this->warehouse->id,
            'purchase_order_id' => $po->id,
            'receipt_type' => 'standard',
            'status' => 'approved',
            'bill_status' => 'bill_pending',
            'grn_number' => 'GRN-BILL-101',
            'received_at' => now()->toDateString().' 09:00:00',
        ]);

        GoodsReceivedItem::factory()->create([
            'goods_received_id' => $billGrn->id,
            'product_id' => $this->productB->id,
            'received_qty' => 50.0,
            'received_unit' => 'KG',
        ]);

        $response = $this->actingAs($this->admin)->get('/admin/cashbook/inventory?tab=bills_match');

        $response->assertOk();
        $content = $response->getContent();

        // Verify NO_ADVANCE is not rendered in error badges or skipped items
        $this->assertStringNotContainsString('NO_ADVANCE', $content);
    }

    public function test_loadouts_do_not_replace_manager_receipt_quantities(): void
    {
        $shop = Shop::factory()->create(['name' => 'Outlet Downtown']);
        $order = ShopOrder::factory()->create(['shop_id' => $shop->id, 'business_date' => today()]);
        ShopOrderItem::query()->create(['shop_order_id' => $order->id, 'product_id' => $this->productA->id, 'requested_qty' => 45, 'approved_qty' => 45, 'loaded_qty' => 45, 'unit' => 'kg', 'sorting_status' => 'loaded']);
        $this->receipt($this->productA, 20, 'kg', 'warehouse_advance');
        $response = $this->report(['tab' => 'loadout_without_bill']);
        $row = $response->viewData('rows')->sole();
        $this->assertSame(20.0, $row['advance_qty']);
        $this->assertSame(0.0, $row['bill_qty']);
        $this->assertSame(1, $response->viewData('managerSummary')['advance_receives']['count']);
        $this->assertArrayNotHasKey('unbilledLoadoutsGrouped', $response->original->getData());
    }

    public function test_advance_receipts_keep_document_counts_and_product_totals(): void
    {
        $first = $this->receipt($this->productA, 10, 'kg', 'warehouse_advance');
        $second = $this->receipt($this->productB, 20, 'kg', 'warehouse_advance');
        $response = $this->report();
        $summary = $response->viewData('managerSummary')['advance_receives'];
        $this->assertSame(2, $summary['count']);
        $this->assertSame(2, $summary['products_count']);
        $this->assertSame(['kg' => 30.0], $summary['unit_totals']);
        $this->assertEqualsCanonicalizing([$first->goods_received_id, $second->goods_received_id], array_column($summary['items'], 'id'));
    }

    public function test_same_normalized_unit_stays_one_to_one_for_kg_piece_and_box(): void
    {
        foreach (['kg', 'piece', 'box'] as $unit) {
            $product = Product::factory()->create(['unit' => $unit, 'default_warehouse_id' => $this->warehouse->id]);
            $this->receipt($product, 4, strtoupper($unit), 'warehouse_advance');
            $this->receipt($product, 4, $unit, 'normal_purchase');
        }
        $response = $this->report();
        $this->assertCount(3, $response->viewData('rows'));
        foreach ($response->viewData('rows') as $row) {
            $this->assertFalse($row['unit_mismatch']);
            $this->assertSame(4.0, $row['advance_qty']);
            $this->assertSame(4.0, $row['bill_qty']);
            $this->assertSame('match', $row['action_type']);
        }
    }

    public function test_configured_conversion_still_requires_explicit_unit_fix(): void
    {
        ProductUnit::create(['product_id' => $this->productA->id, 'unit' => 'box', 'label' => 'Box', 'conversion_to_base' => 15, 'is_base' => false, 'is_orderable' => true]);
        $this->receipt($this->productA, 1, 'box', 'warehouse_advance');
        $this->receipt($this->productA, 15, 'kg', 'normal_purchase');
        $response = $this->report();
        $row = $response->viewData('rows')->sole();
        $this->assertTrue($row['unit_mismatch']);
        $this->assertSame('fix_unit', $row['action_type']);
        $this->assertSame('1 box', $row['formatted_advance']);
        $this->assertSame('15 kg', $row['formatted_bill']);
        $this->assertNull($row['diff']);
        $this->assertSame(1, $response->viewData('managerSummary')['unit_fix_required']['count']);
    }

    public function test_incompatible_units_preserve_original_quantities_for_explicit_fix(): void
    {
        $this->receipt($this->productA, 2, 'crate', 'warehouse_advance');
        $this->receipt($this->productA, 17, 'kg', 'normal_purchase');
        $row = $this->report()->viewData('rows')->sole();
        $this->assertTrue($row['unit_mismatch']);
        $this->assertSame('2 crate', $row['formatted_advance']);
        $this->assertSame('17 kg', $row['formatted_bill']);
        $this->assertSame('Unit Mismatch', $row['formatted_diff']);
        $this->assertSame('fix_unit', $row['action_type']);
        $this->assertSame(0.0, $row['matched_bill_qty']);
    }

    public function test_unlike_units_are_never_summed_together_in_card_totals(): void
    {
        $this->receipt($this->productA, 5, 'kg', 'warehouse_advance');
        $this->receipt($this->productB, 9, 'piece', 'warehouse_advance');
        $summary = $this->report()->viewData('managerSummary');
        $this->assertEquals(['kg' => 5.0, 'piece' => 9.0], $summary['advance_receives']['unit_totals']);
        $this->assertEquals(['kg' => 5.0, 'piece' => 9.0], $summary['pending_bills_after_match']['unit_totals']);
        $this->assertSame(2, $summary['pending_bills_after_match']['pending_products_count']);
        $this->assertStringContainsString('5 kg', $summary['advance_receives']['formatted_totals']);
        $this->assertStringContainsString('9 piece', $summary['advance_receives']['formatted_totals']);
    }

    public function test_client_search_and_sort_preserve_export_filters(): void
    {
        $this->receipt($this->productA, 10, 'kg', 'warehouse_advance');
        $this->receipt($this->productB, 20, 'kg', 'warehouse_advance');
        $response = $this->report(['tab' => 'current_inventory']);
        $this->assertCount(2, $response->viewData('rows'));
        $state = $this->clientRows($response, ['search' => 'Tomato', 'sortColumn' => 'advance_qty', 'sortDirection' => 'desc']);
        $this->assertSame([$this->productA->id], array_column($state['rows'], 'product_id'));
        parse_str(parse_url($state['exportUrl'], PHP_URL_QUERY), $query);
        $this->assertSame('Tomato', $query['search']);
        $this->assertSame('advance_qty', $query['sort_by']);
        $this->assertSame((string) $this->warehouse->id, $query['warehouse_id']);
    }

    public function test_legacy_physical_check_tab_resolves_to_current_comparison_report(): void
    {
        $this->receipt($this->productA, 10, 'kg', 'warehouse_advance');
        $this->receipt($this->productA, 6, 'kg', 'normal_purchase');
        $response = $this->report(['tab' => 'physical_check']);
        $row = $response->viewData('rows')->sole();
        $this->assertSame('match', $row['action_type']);
        $this->assertSame(10.0, $row['advance_qty']);
        $this->assertSame(6.0, $row['bill_qty']);
        $response->assertSee('Daily Inventory Comparison');
        $this->assertArrayNotHasKey('currentInventory', $response->original->getData());
    }

    private function receipt(Product $product, float $quantity, string $unit, string $type): GoodsReceivedItem
    {
        $receipt = GoodsReceived::factory()->create([
            'purchase_order_id' => null, 'warehouse_id' => $this->warehouse->id,
            'receipt_type' => $type, 'status' => 'approved', 'received_at' => today(),
        ]);

        return GoodsReceivedItem::factory()->create([
            'goods_received_id' => $receipt->id, 'purchase_order_item_id' => null,
            'product_id' => $product->id, 'received_qty' => $quantity, 'received_unit' => $unit,
        ]);
    }

    private function report(array $filters = []): TestResponse
    {
        return $this->actingAs($this->admin)->get(route('admin.cashbook.inventory', [
            'date' => today()->toDateString(), 'warehouse_id' => $this->warehouse->id, ...$filters,
        ]))->assertOk();
    }

    private function clientRows(TestResponse $response, array $overrides = []): array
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
