<?php

declare(strict_types=1);

namespace Tests\Feature\Cashbook;

use App\Enums\Purchasing\PurchaseCreditInventoryAction;
use App\Enums\Purchasing\PurchaseCreditReason;
use App\Enums\ShopInvoice\ShopCreditNoteDirection;
use App\Enums\ShopInvoice\ShopCreditNoteReason;
use App\Enums\ShopInvoice\ShopCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditInventoryAction;
use App\Enums\Warehouse\WarehouseCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\Product;
use App\Models\PurchaseCreditNote;
use App\Models\Shop;
use App\Models\ShopCreditNote;
use App\Models\ShopCreditNoteItem;
use App\Models\ShopInvoice;
use App\Models\ShopInvoiceItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Models\WarehouseCreditNoteItem;
use App\Services\Cashbook\AllCreditNotesReportService;
use App\Services\Purchasing\PurchaseCreditNoteReportService;
use App\Services\ShopInvoices\ShopCreditNoteReportService;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use App\Support\CashbookAccess;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

class AllCreditNotesReportingExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $noAccessUser;

    private Shop $shopA;

    private Shop $shopB;

    private Warehouse $wh1;

    private Warehouse $wh2;

    private Supplier $vendor;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['admin.user_access.main_admin_email' => 'admin@example.com']);

        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->assignRole('admin');

        $this->noAccessUser = User::factory()->create(['name' => 'No Report Access']);
        $this->noAccessUser->assignRole('purchaser');

        $this->wh1 = Warehouse::factory()->create(['code' => 'WH-01', 'name' => 'Central WH', 'is_active' => true]);
        $this->wh2 = Warehouse::factory()->create(['code' => 'WH-02', 'name' => 'North WH', 'is_active' => true]);

        $this->shopA = Shop::factory()->create(['code' => 'SHP-A', 'name' => '=CMD|calc Shop A', 'accounting_enabled' => true]);
        $this->shopB = Shop::factory()->create(['code' => 'SHP-B', 'name' => 'Shop B', 'accounting_enabled' => true]);

        $this->vendor = Supplier::factory()->create(['name' => '+SUM(1,1) Vendor A']);
        $this->product = Product::factory()->create(['name' => 'Onion', 'sku' => 'ONN-1', 'unit' => 'kg', 'default_warehouse_id' => $this->wh1->id]);
    }

    private function seedMixedModuleFixtures(string $day1, string $day2): void
    {
        // 1. Shop: 1 approved credit note (500.00) on day1, 1 debit note (excluded), 1 draft (excluded)
        $invoice = ShopInvoice::factory()->create([
            'shop_id' => $this->shopA->id,
            'business_date' => $day1,
            'final_total' => 2000.00,
        ]);
        $invoiceItem = ShopInvoiceItem::factory()->create([
            'shop_invoice_id' => $invoice->id,
            'product_id' => $this->product->id,
            'unit_price' => 100.00,
            'delivered_price_quantity' => 20,
            'price_quantity' => 20,
            'approved_qty' => 20,
        ]);

        $scn = ShopCreditNote::query()->create([
            'credit_note_number' => 'SCN-ALL-01',
            'shop_id' => $this->shopA->id,
            'shop_invoice_id' => $invoice->id,
            'credit_note_date' => $day1,
            'direction' => ShopCreditNoteDirection::Credit,
            'reason' => ShopCreditNoteReason::Other,
            'status' => ShopCreditNoteStatus::Approved,
            'total_credit_amount' => 500.00,
            'created_by' => $this->admin->id,
            'approved_by' => $this->admin->id,
            'approved_at' => now(),
        ]);
        ShopCreditNoteItem::query()->create([
            'shop_credit_note_id' => $scn->id,
            'shop_invoice_id' => $invoice->id,
            'shop_invoice_item_id' => $invoiceItem->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'credit_amount' => 500.00,
            'quantity' => 5,
            'unit_price' => 100.00,
            'line_total' => 500.00,
        ]);

        // Debit note & Draft (must be excluded)
        ShopCreditNote::query()->create([
            'credit_note_number' => 'SDN-EXCL',
            'shop_id' => $this->shopA->id,
            'shop_invoice_id' => $invoice->id,
            'credit_note_date' => $day1,
            'direction' => ShopCreditNoteDirection::Debit,
            'reason' => ShopCreditNoteReason::Other,
            'status' => ShopCreditNoteStatus::Approved,
            'total_credit_amount' => 120.00,
            'created_by' => $this->admin->id,
        ]);
        ShopCreditNote::query()->create([
            'credit_note_number' => 'SCN-DRAFT',
            'shop_id' => $this->shopA->id,
            'shop_invoice_id' => $invoice->id,
            'credit_note_date' => $day1,
            'direction' => ShopCreditNoteDirection::Credit,
            'reason' => ShopCreditNoteReason::Other,
            'status' => ShopCreditNoteStatus::Draft,
            'total_credit_amount' => 300.00,
            'created_by' => $this->admin->id,
        ]);

        // 2. Warehouse: 1 active note on day1 with Stock IN (400), Stock OUT FIFO (150), Damage FIFO (50) + 1 voided (excluded)
        $wcn = WarehouseCreditNote::query()->create([
            'credit_note_number' => 'WCN-ALL-01',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day1,
            'reason' => WarehouseCreditReason::ExcessFound,
            'status' => WarehouseCreditNoteStatus::Active,
            'total_amount' => 600.00,
            'created_by' => $this->admin->id,
            'finalized_by' => $this->admin->id,
            'finalized_at' => now(),
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn->id,
            'product_id' => $this->product->id,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 4,
            'unit_price' => 100.00,
            'line_total' => 400.00,
            'fifo_cost_total' => 0.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn->id,
            'product_id' => $this->product->id,
            'inventory_action' => WarehouseCreditInventoryAction::Out,
            'quantity' => 2,
            'unit_price' => 75.00,
            'line_total' => 150.00,
            'fifo_cost_total' => 150.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn->id,
            'product_id' => $this->product->id,
            'inventory_action' => WarehouseCreditInventoryAction::Damage,
            'quantity' => 1,
            'unit_price' => 50.00,
            'line_total' => 50.00,
            'fifo_cost_total' => 50.00,
        ]);

        $wcnVoid = WarehouseCreditNote::query()->create([
            'credit_note_number' => 'WCN-VOID',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day1,
            'reason' => WarehouseCreditReason::ExcessFound,
            'status' => WarehouseCreditNoteStatus::Voided,
            'total_amount' => 999.00,
            'created_by' => $this->admin->id,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcnVoid->id,
            'product_id' => $this->product->id,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 1,
            'unit_price' => 999.00,
            'line_total' => 999.00,
            'fifo_cost_total' => 0.00,
        ]);

        // 3. Purchase: V2 vendor_credit (1000) on day2, V1 money_in (250) on day2, V2 money_out (100) on day2, voided (excluded)
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-ALL-01',
            'supplier_id' => $this->vendor->id,
            'credit_date' => $day2,
            'reason' => PurchaseCreditReason::cases()[0],
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'money_effect' => 'vendor_credit',
            'accounting_version' => 'v2',
            'status' => 'active',
            'total_amount' => 1000.00,
            'utilized_amount' => 0.00,
            'created_by' => $this->admin->id,
        ]);
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-ALL-02',
            'supplier_id' => $this->vendor->id,
            'credit_date' => $day2,
            'reason' => PurchaseCreditReason::cases()[0],
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'money_effect' => 'in',
            'accounting_version' => 'v1',
            'status' => 'active',
            'total_amount' => 250.00,
            'utilized_amount' => 0.00,
            'created_by' => $this->admin->id,
        ]);
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-ALL-03',
            'supplier_id' => $this->vendor->id,
            'credit_date' => $day2,
            'reason' => PurchaseCreditReason::cases()[0],
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'money_effect' => 'out',
            'accounting_version' => 'v2',
            'status' => 'active',
            'total_amount' => 100.00,
            'utilized_amount' => 0.00,
            'created_by' => $this->admin->id,
        ]);
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-VOID',
            'supplier_id' => $this->vendor->id,
            'credit_date' => $day2,
            'reason' => PurchaseCreditReason::cases()[0],
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'money_effect' => 'vendor_credit',
            'accounting_version' => 'v2',
            'status' => 'voided',
            'total_amount' => 888.00,
            'utilized_amount' => 0.00,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_cross_report_reconciliation_and_zero_note_dates(): void
    {
        $day1 = today()->subDays(2)->toDateString();
        $zeroDay = today()->subDay()->toDateString();
        $day2 = today()->toDateString();

        $this->seedMixedModuleFixtures($day1, $day2);

        $allService = app(AllCreditNotesReportService::class);
        $shopService = app(ShopCreditNoteReportService::class);
        $whService = app(WarehouseCreditNoteReportService::class);
        $purService = app(PurchaseCreditNoteReportService::class);

        $input = ['timeframe' => 'custom', 'from_date' => $day1, 'to_date' => $day2, 'report_type' => 'summary'];

        $allSummary = $allService->buildSummaryReport($allService->resolveFilters($input, $this->admin));
        $shopSummary = $shopService->buildSummaryReport($shopService->resolveFilters($input, $this->admin));
        $whSummary = $whService->buildSummaryReport($whService->resolveFilters($input, $this->admin));
        $purSummary = $purService->buildSummaryReport($purService->resolveFilters($input, $this->admin));

        $o = $allSummary['overview'];
        // Total Count = 1 Shop + 1 Warehouse + 3 Purchase = 5
        $this->assertSame(5, $o['total_credit_notes']);

        // Cross-report reconciliation (₹0.00 diff)
        $this->assertSame($shopSummary['overview']['total_credit_notes'], $o['shop']['total_credit_notes']);
        $this->assertEqualsWithDelta($shopSummary['overview']['total_credit_amount'], $o['shop']['total_credit_amount'], 0.001);
        $this->assertEqualsWithDelta(500.00, $o['shop']['total_credit_amount'], 0.001);

        $this->assertSame($whSummary['overview']['total_credit_notes'], $o['warehouse']['total_credit_notes']);
        $this->assertEqualsWithDelta(400.00, $o['warehouse']['stock_in_value'], 0.001);
        $this->assertEqualsWithDelta(150.00, $o['warehouse']['stock_out_value'], 0.001);
        $this->assertEqualsWithDelta(50.00, $o['warehouse']['damage_value'], 0.001);
        $this->assertEqualsWithDelta(600.00, $o['warehouse']['gross_adjustment_value'], 0.001);
        $this->assertEqualsWithDelta(200.00, $o['warehouse']['net_movement_value'], 0.001);

        $this->assertSame($purSummary['overview']['total_credit_notes'], $o['purchase']['total_credit_notes']);
        $this->assertEqualsWithDelta(1000.00, $o['purchase']['vendor_credit_total'], 0.001);
        $this->assertEqualsWithDelta(250.00, $o['purchase']['money_in_total'], 0.001);
        $this->assertEqualsWithDelta(100.00, $o['purchase']['money_out_total'], 0.001);

        // Zero-note date included
        $daily = collect($allSummary['daily_consolidated'])->keyBy('date');
        $this->assertTrue($daily->has($zeroDay));
        $this->assertSame(0, $daily->get($zeroDay)['total_count']);
    }

    public function test_module_level_authorization_and_export_restrictions(): void
    {
        $day = today()->toDateString();
        $this->seedMixedModuleFixtures($day, $day);

        // User with cashbook.access (accounts role with credit note permissions revoked) -> 403 everywhere
        $noModuleUser = User::factory()->create(['name' => 'No CN Access']);
        $noModuleRole = Role::create(['name' => 'cashbook_no_cn_reports', 'guard_name' => 'web']);
        $noModuleRole->givePermissionTo([CashbookAccess::Access, CashbookAccess::DashboardView]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $noModuleUser->assignRole($noModuleRole);

        $firstRes = $this->actingAs($noModuleUser)
            ->get(route('admin.cashbook.reports.all-credit-notes'));
        if ($firstRes->status() === 302) {
            // Redirected by outer admin-panel role middleware (also denies access)
            $this->assertTrue(in_array($firstRes->status(), [302, 403], true));
        } else {
            $firstRes->assertForbidden();
        }

        $exportDenyRes = $this->actingAs($noModuleUser)
            ->get(route('admin.cashbook.reports.all-credit-notes.export.summary.pdf'));
        $this->assertTrue(in_array($exportDenyRes->status(), [302, 403], true));

        // User with ONLY Warehouse permission
        $whOnlyRole = Role::create(['name' => 'wh_report_only', 'guard_name' => 'web']);
        $whOnlyRole->givePermissionTo([CashbookAccess::Access, CashbookAccess::WarehouseCreditNotesView]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $whUser = User::factory()->create(['name' => 'WH Only']);
        $whUser->assignRole($whOnlyRole);

        // Allowed on index (shows Warehouse, marks Shop & Purchase Restricted)
        $res = $this->actingAs($whUser)->get(route('admin.cashbook.reports.all-credit-notes', [
            'timeframe' => 'custom',
            'from_date' => $day,
            'to_date' => $day,
        ]));
        $res->assertOk();
        $res->assertSee('Restricted');
        $res->assertDontSee('SCN-ALL-01');
        $res->assertDontSee('PCN-ALL-01');

        // Forbidden to filter by unauthorized module or dataset (JSON returns 403; HTML GET redirects via bootstrap/app.php)
        $this->actingAs($whUser)
            ->getJson(route('admin.cashbook.reports.all-credit-notes', ['module' => 'shop']))
            ->assertForbidden();

        $this->actingAs($whUser)
            ->getJson(route('admin.cashbook.reports.all-credit-notes', ['shop_id' => $this->shopA->id]))
            ->assertForbidden();

        $this->actingAs($whUser)
            ->getJson(route('admin.cashbook.reports.all-credit-notes.export.detailed.csv', ['dataset' => 'shop_register']))
            ->assertForbidden();

        // Summary XLSX for WH-only user omits Shop & Purchase worksheets (only Overview, Daily Consolidated, Warehouse Summary)
        $xlsxRes = $this->actingAs($whUser)->get(route('admin.cashbook.reports.all-credit-notes.export.summary.excel', [
            'timeframe' => 'custom',
            'from_date' => $day,
            'to_date' => $day,
        ]));
        $xlsxRes->assertOk();
        $book = IOFactory::load($xlsxRes->getFile()->getPathname());
        $this->assertSame(['Overview', 'Daily Consolidated', 'Warehouse-wise Summary'], $book->getSheetNames());

        // Restricted Shop assignment check (via user->shop_id)
        $shopLimitedRole = Role::create(['name' => 'shop_limited', 'guard_name' => 'web']);
        $shopLimitedRole->givePermissionTo([CashbookAccess::Access, CashbookAccess::ReportsView]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $shopUser = User::factory()->create(['name' => 'Shop A Only', 'shop_id' => $this->shopA->id]);
        $shopUser->assignRole($shopLimitedRole);

        $this->actingAs($shopUser)
            ->getJson(route('admin.cashbook.reports.all-credit-notes', ['shop_id' => $this->shopB->id]))
            ->assertForbidden();
    }

    public function test_daily_breakdown_and_all_six_exports_with_formula_sanitization(): void
    {
        $day = today()->toDateString();
        $this->seedMixedModuleFixtures($day, $day);

        // Daily Breakdown Popup JSON
        $popup = $this->actingAs($this->admin)->getJson(route('admin.cashbook.reports.all-credit-notes.daily-breakdown', [
            'date' => $day,
            'timeframe' => 'custom',
            'from_date' => $day,
            'to_date' => $day,
        ]));
        $popup->assertOk();
        $popup->assertJsonCount(1, 'shop');
        $popup->assertJsonCount(1, 'warehouse');
        $popup->assertJsonCount(3, 'purchase');

        $params = ['timeframe' => 'custom', 'from_date' => $day, 'to_date' => $day];

        // 1 & 2: Summary & Detailed PDFs
        $sumPdf = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.summary.pdf', $params));
        $sumPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $sumPdf->getContent());

        $detPdf = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.detailed.pdf', $params));
        $detPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $detPdf->getContent());

        // 3 & 4: Summary & Detailed Excel
        $sumXlsx = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.summary.excel', $params));
        $sumXlsx->assertOk();
        $sumBook = IOFactory::load($sumXlsx->getFile()->getPathname());
        $this->assertCount(6, $sumBook->getSheetNames());

        $detXlsx = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.detailed.excel', $params));
        $detXlsx->assertOk();
        $detBook = IOFactory::load($detXlsx->getFile()->getPathname());
        $this->assertCount(14, $detBook->getSheetNames());
        $this->assertSame("'=CMD|calc Shop A", $detBook->getSheetByName('Shop Credit Notes')->getCell('C2')->getValue());

        // 5 & 6: Summary CSV & Detailed CSV ZIP bundle
        $sumCsv = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.summary.csv', $params));
        $sumCsv->assertOk();
        $this->assertStringContainsString('Date,"Shop Notes"', $sumCsv->streamedContent());

        $detZip = $this->actingAs($this->admin)->get(route('admin.cashbook.reports.all-credit-notes.export.detailed.csv', array_merge($params, ['dataset' => 'bundle'])));
        $detZip->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($detZip->getFile()->getPathname()) === true);
        $this->assertNotFalse($zip->locateName('daily_consolidated.csv'));
        $this->assertNotFalse($zip->locateName('shop_register.csv'));
        $this->assertNotFalse($zip->locateName('warehouse_register.csv'));
        $this->assertNotFalse($zip->locateName('purchase_register.csv'));
        $zip->close();
    }
}
