<?php

declare(strict_types=1);

namespace Tests\Feature\Purchasing;

use App\Enums\Purchasing\PurchaseCreditInventoryAction;
use App\Enums\Purchasing\PurchaseCreditMoneyEffect;
use App\Enums\Purchasing\PurchaseCreditReason;
use App\Enums\Purchasing\PurchaseCreditStatus;
use App\Models\Product;
use App\Models\PurchaseCreditNote;
use App\Models\PurchaseCreditNoteItem;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\VendorAdvance;
use App\Models\VendorSettlement;
use App\Models\VendorSettlementCreditAllocation;
use App\Models\Warehouse;
use App\Services\Purchasing\PurchaseCreditNoteReportService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class PurchaseCreditNoteReportingExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $unauthorizedPurchaser;

    private Supplier $vendor1;

    private Supplier $vendor2;

    private Warehouse $warehouse;

    private Product $productOnion;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['admin.user_access.main_admin_email' => 'admin@example.com']);

        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->assignRole('admin');

        $this->unauthorizedPurchaser = User::factory()->create(['name' => 'Purchaser']);
        $this->unauthorizedPurchaser->assignRole('purchaser');

        $this->warehouse = Warehouse::factory()->create(['code' => 'WH-PUR', 'name' => 'Purchase WH', 'is_active' => true]);
        $this->vendor1 = Supplier::factory()->create(['name' => 'Kochi Agro Farms']);
        $this->vendor2 = Supplier::factory()->create(['name' => 'Calicut Traders']);
        $this->productOnion = Product::factory()->create(['name' => 'Big Onion', 'sku' => 'SKU-P-ONN', 'unit' => 'kg', 'default_warehouse_id' => $this->warehouse->id]);
    }

    public function test_unauthorized_and_vendor_scoped_access_are_enforced(): void
    {
        $day = today()->toDateString();

        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-AUTH-V1',
            'supplier_id' => $this->vendor1->id,
            'credit_date' => $day,
            'reason' => PurchaseCreditReason::PriceAdjustment,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v1',
            'total_amount' => 100.00,
            'created_by' => $this->admin->id,
        ]);

        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-AUTH-V2',
            'supplier_id' => $this->vendor2->id,
            'credit_date' => $day,
            'reason' => PurchaseCreditReason::PriceAdjustment,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v2',
            'total_amount' => 200.00,
            'created_by' => $this->admin->id,
        ]);

        // Plain purchaser without cashbook.reconciliation.view -> 403
        $this->actingAs($this->unauthorizedPurchaser);
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes'))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.pdf'))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.summary.excel'))->assertForbidden();

        // Related-vendor-only user with reconciliation.view -> sees vendor1 only, 403 on vendor2
        $scopedUser = User::factory()->create(['vendor_visibility' => 'related']);
        $scopedUser->assignRole('purchaser');
        $scopedUser->givePermissionTo(['cashbook.access', 'cashbook.reconciliation.view']);
        PurchaseInvoice::factory()->create([
            'supplier_id' => $this->vendor1->id,
            'purchaser_submitted_by' => $scopedUser->id,
        ]);

        $this->actingAs($scopedUser);
        $resp = $this->get(route('admin.cashbook.reports.purchase.credit-notes'));
        $resp->assertOk();
        $resp->assertSee('PCN-AUTH-V1');
        $resp->assertDontSee('PCN-AUTH-V2');

        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.pdf', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.excel', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.csv', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.summary.pdf', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.summary.excel', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.purchase.credit-notes.export.summary.csv', ['supplier_id' => $this->vendor2->id]))->assertForbidden();
    }

    public function test_purchase_report_reconciles_v1_v2_reversals_and_all_six_exports(): void
    {
        $day1 = today()->subDays(2)->toDateString();
        $day2 = today()->subDay()->toDateString(); // Zero-note date
        $day3 = today()->toDateString();

        $inv1 = PurchaseInvoice::factory()->create([
            'supplier_id' => $this->vendor1->id,
            'invoice_number' => 'PINV-RPT-101',
        ]);

        // 1. V1 Vendor Credit (₹500 total, ₹200 remaining in VendorAdvance -> ₹300 utilized)
        $va1 = VendorAdvance::query()->create([
            'supplier_id' => $this->vendor1->id,
            'amount_original' => 200.00,
            'amount_remaining' => 200.00,
            'business_date' => $day1,
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        $pcnV1 = PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-V1-001',
            'supplier_id' => $this->vendor1->id,
            'purchase_invoice_id' => $inv1->id,
            'credit_date' => $day1,
            'reason' => PurchaseCreditReason::Return,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::Out,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v1',
            'total_amount' => 500.00,
            'applied_to_invoice_amount' => 300.00,
            'vendor_advance_id' => $va1->id,
            'notes' => '@SUM(A1) V1 physical return', // Formula injection test
            'created_by' => $this->admin->id,
        ]);
        PurchaseCreditNoteItem::query()->create([
            'purchase_credit_note_id' => $pcnV1->id,
            'product_id' => $this->productOnion->id,
            'grade' => 'A',
            'quantity' => 10,
            'unit' => 'kg',
            'conversion_to_base' => 1,
            'base_qty' => 10,
            'unit_price' => 50.00,
            'line_total' => 500.00,
            'inventory_action' => PurchaseCreditInventoryAction::Out,
        ]);

        // 2. V2 Vendor Credit (₹400 total, ₹150 utilized via active allocation, ₹100 reversed allocation ignored)
        $pcnV2 = PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-V2-002',
            'supplier_id' => $this->vendor2->id,
            'purchase_invoice_id' => null, // Missing invoice reference
            'credit_date' => $day3,
            'reason' => PurchaseCreditReason::PriceAdjustment,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v2',
            'total_amount' => 400.00,
            'utilized_amount' => 150.00,
            'created_by' => $this->admin->id,
        ]);

        $settlement = VendorSettlement::query()->create([
            'reference' => 'SET-RPT-1',
            'supplier_id' => $this->vendor2->id,
            'payment_date' => $day3,
            'actual_payment_amount' => 0.00,
            'purchase_credit_used_amount' => 150.00,
            'payment_method' => 'credit_note',
            'status' => 'finalized',
            'created_by' => $this->admin->id,
        ]);
        VendorSettlementCreditAllocation::query()->create([
            'vendor_settlement_id' => $settlement->id,
            'purchase_credit_note_id' => $pcnV2->id,
            'purchase_invoice_id' => $inv1->id,
            'amount' => 150.00,
            'is_reversed' => false,
        ]);
        VendorSettlementCreditAllocation::query()->create([
            'vendor_settlement_id' => $settlement->id,
            'purchase_credit_note_id' => $pcnV2->id,
            'purchase_invoice_id' => $inv1->id,
            'amount' => 100.00,
            'is_reversed' => true,
            'reversed_at' => now(),
            'reversed_by' => $this->admin->id,
            'reversal_reason' => 'Test reversal',
        ]);

        // 3. Money IN refund (₹250) & Money OUT (₹100) on Day 3
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-IN-003',
            'supplier_id' => $this->vendor1->id,
            'credit_date' => $day3,
            'reason' => PurchaseCreditReason::Other,
            'money_effect' => PurchaseCreditMoneyEffect::MoneyIn,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v2',
            'total_amount' => 250.00,
            'created_by' => $this->admin->id,
        ]);
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-OUT-004',
            'supplier_id' => $this->vendor2->id,
            'credit_date' => $day3,
            'reason' => PurchaseCreditReason::Other,
            'money_effect' => PurchaseCreditMoneyEffect::MoneyOut,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'accounting_version' => 'v2',
            'total_amount' => 100.00,
            'created_by' => $this->admin->id,
        ]);

        // Excluded: Voided & Soft-deleted
        PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-VOID-99',
            'supplier_id' => $this->vendor1->id,
            'credit_date' => $day3,
            'reason' => PurchaseCreditReason::Other,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Voided,
            'total_amount' => 999.00,
            'created_by' => $this->admin->id,
        ]);
        $deleted = PurchaseCreditNote::query()->create([
            'credit_note_number' => 'PCN-DEL-88',
            'supplier_id' => $this->vendor1->id,
            'credit_date' => $day3,
            'reason' => PurchaseCreditReason::Other,
            'money_effect' => PurchaseCreditMoneyEffect::VendorCredit,
            'inventory_action' => PurchaseCreditInventoryAction::None,
            'status' => PurchaseCreditStatus::Active,
            'total_amount' => 888.00,
            'created_by' => $this->admin->id,
        ]);
        DB::table('purchase_credit_notes')->where('id', $deleted->id)->update(['deleted_at' => now()]);

        // Expected totals: 4 active notes, Vendor Credit = 900.00, Money IN = 250.00, Money OUT = 100.00, Utilized = 450.00, Available = 450.00
        $this->actingAs($this->admin);
        $params = ['timeframe' => 'custom', 'from_date' => $day1, 'to_date' => $day3];

        $detResp = $this->get(route('admin.cashbook.reports.purchase.credit-notes', $params));
        $detResp->assertOk();
        $detResp->assertSee('900.00');
        $detResp->assertSee('250.00');
        $detResp->assertSee('100.00');
        $detResp->assertSee('450.00');
        $detResp->assertSee('PCN-V1-001');
        $detResp->assertSee('PCN-V2-002');
        $detResp->assertDontSee('PCN-VOID-99');
        $detResp->assertDontSee('PCN-DEL-88');

        $sumResp = $this->get(route('admin.cashbook.reports.purchase.credit-notes', array_merge($params, ['report_type' => 'summary'])));
        $sumResp->assertOk();
        $sumResp->assertSee(Carbon::parse($day2)->format('d M Y')); // Zero-note date

        // Reconcile Service totals
        $service = app(PurchaseCreditNoteReportService::class);
        $filters = $service->resolveFilters($params, $this->admin);
        $summaryData = $service->buildSummaryReport($filters);
        $detailedData = $service->buildDetailedReport($filters, null);

        $this->assertSame(4, $summaryData['overview']['total_credit_notes']);
        $this->assertSame(900.00, $summaryData['overview']['vendor_credit_total']);
        $this->assertSame(250.00, $summaryData['overview']['money_in_total']);
        $this->assertSame(100.00, $summaryData['overview']['money_out_total']);
        $this->assertSame(450.00, $summaryData['overview']['period_utilized_credit']);
        $this->assertSame(450.00, $summaryData['overview']['period_available_credit']);
        $this->assertCount(1, $detailedData['credit_application_rows']); // Only non-reversed allocation!

        // All 6 exports
        $detPdf = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.pdf', $params));
        $detPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $detPdf->getContent());

        $sumPdf = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.summary.pdf', $params));
        $sumPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $sumPdf->getContent());

        $detXlsx = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.excel', $params));
        $detXlsx->assertOk();
        $detBook = IOFactory::load($detXlsx->getFile()->getPathname());
        $this->assertSame([
            'Overview', 'Credit Note Register', 'Product Adjustments', 'Credit Applications',
            'Daily Summary', 'Vendor-wise Summary', 'Daily Vendor-wise', 'Purchaser-wise Summary',
        ], $detBook->getSheetNames());

        $sumXlsx = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.summary.excel', $params));
        $sumXlsx->assertOk();
        $sumBook = IOFactory::load($sumXlsx->getFile()->getPathname());
        $this->assertSame([
            'Overview', 'Daily Summary', 'Vendor-wise Summary', 'Daily Vendor-wise',
            'Purchaser-wise Summary', 'Inventory Summary',
        ], $sumBook->getSheetNames());

        $regCsv = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.detailed.csv', $params));
        $regCsv->assertOk();
        $csvContent = $regCsv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString("'@SUM(A1) V1 physical return", $csvContent);
        $this->assertStringContainsString('500.00', $csvContent);
        $this->assertStringContainsString('400.00', $csvContent);

        $sumBundle = $this->get(route('admin.cashbook.reports.purchase.credit-notes.export.summary.csv', array_merge($params, ['dataset' => 'bundle'])));
        $sumBundle->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($sumBundle->getFile()->getPathname()) === true);
        $this->assertSame(4, $zip->numFiles);
        $zip->close();
    }
}
