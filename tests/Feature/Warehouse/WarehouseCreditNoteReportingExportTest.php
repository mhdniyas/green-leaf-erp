<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouse;

use App\Enums\Inventory\ProductGrade;
use App\Enums\Warehouse\WarehouseCreditInventoryAction;
use App\Enums\Warehouse\WarehouseCreditNoteStatus;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Models\WarehouseCreditNoteItem;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

class WarehouseCreditNoteReportingExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $unauthorizedUser;

    private Warehouse $wh1;

    private Warehouse $wh2;

    private Product $productOnion;

    private Product $productTomato;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        config(['admin.user_access.main_admin_email' => 'admin@example.com']);

        $this->admin = User::factory()->create(['email' => 'admin@example.com']);
        $this->admin->assignRole('admin');

        $this->unauthorizedUser = User::factory()->create(['name' => 'Purchaser']);
        $this->unauthorizedUser->assignRole('purchaser');

        $this->wh1 = Warehouse::factory()->create(['code' => 'WH-01', 'name' => 'Central Warehouse', 'is_active' => true]);
        $this->wh2 = Warehouse::factory()->create(['code' => 'WH-02', 'name' => 'North Warehouse', 'is_active' => true]);

        $this->productOnion = Product::factory()->create(['name' => 'Big Onion', 'sku' => 'SKU-ONN', 'unit' => 'kg', 'default_warehouse_id' => $this->wh1->id]);
        $this->productTomato = Product::factory()->create(['name' => 'Tomato', 'sku' => 'SKU-TOM', 'unit' => 'kg', 'default_warehouse_id' => $this->wh2->id]);
    }

    private function createWarehouseNote(array $attributes): WarehouseCreditNote
    {
        return WarehouseCreditNote::query()->create(array_merge([
            'warehouse_id' => $this->wh1->id,
            'business_date' => today()->toDateString(),
            'reason' => WarehouseCreditReason::ExcessFound,
            'status' => WarehouseCreditNoteStatus::Draft,
            'total_amount' => 0.00,
            'created_by' => $this->admin->id,
        ], $attributes));
    }

    public function test_unauthorized_users_and_warehouse_scoped_accounts_are_enforced(): void
    {
        $day = today()->toDateString();
        $this->createWarehouseNote([
            'credit_note_number' => 'WCN-WH1-01',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day,
            'status' => WarehouseCreditNoteStatus::Active,
            'total_amount' => 100.00,
        ]);
        $this->createWarehouseNote([
            'credit_note_number' => 'WCN-WH2-01',
            'warehouse_id' => $this->wh2->id,
            'business_date' => $day,
            'status' => WarehouseCreditNoteStatus::Active,
            'total_amount' => 200.00,
        ]);

        // 1. Purchaser cannot access
        $this->actingAs($this->unauthorizedUser);
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes'))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.pdf'))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.excel'))->assertForbidden();

        // 2. Accounts user assigned ONLY to WH1
        $accountsWh1 = User::factory()->create();
        $accountsWh1->assignRole('accounts');
        $accountsWh1->givePermissionTo('cashbook.warehouse-credit-notes.view');
        $accountsWh1->warehouses()->attach($this->wh1->id);

        $this->actingAs($accountsWh1);
        $resp = $this->get(route('admin.cashbook.reports.warehouse.credit-notes'));
        $resp->assertOk();
        $resp->assertSee('WCN-WH1-01');
        $resp->assertDontSee('WCN-WH2-01');

        // Selecting WH2 is rejected across page & all 6 exports
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.pdf', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.excel', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.csv', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.pdf', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.excel', ['warehouse_id' => $this->wh2->id]))->assertForbidden();
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.csv', ['warehouse_id' => $this->wh2->id]))->assertForbidden();

        // 3. Unassigned accounts user without all_warehouse_access gets 0 records
        $unassigned = User::factory()->create();
        $unassigned->assignRole('accounts');
        $unassigned->givePermissionTo('cashbook.warehouse-credit-notes.view');

        $this->actingAs($unassigned);
        $emptyResp = $this->get(route('admin.cashbook.reports.warehouse.credit-notes'));
        $emptyResp->assertOk();
        $emptyResp->assertDontSee('WCN-WH1-01');
        $emptyResp->assertDontSee('WCN-WH2-01');
        $this->getJson(route('admin.cashbook.reports.warehouse.credit-notes', ['warehouse_id' => $this->wh1->id]))->assertForbidden();
    }

    public function test_warehouse_report_reconciles_in_out_damage_and_all_six_exports(): void
    {
        $day1 = today()->subDays(2)->toDateString();
        $day2 = today()->subDay()->toDateString(); // Zero-note date
        $day3 = today()->toDateString();

        // Note 1 (WH1, Day 1): Mixed Stock IN (₹500) + Stock OUT FIFO (₹300)
        $wcn1 = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-TEST-001',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day1,
            'reason' => WarehouseCreditReason::ExcessFound,
            'status' => WarehouseCreditNoteStatus::Active,
            'total_amount' => 800.00,
            'remarks' => '=SUM(1,2) Stock count adjustment', // Formula injection test
            'created_by' => $this->admin->id,
            'finalized_by' => $this->admin->id,
            'finalized_at' => now(),
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn1->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'unit' => 'kg',
            'conversion_to_base' => 1,
            'quantity' => 10,
            'base_qty' => 10,
            'valuation_rate' => 50,
            'line_total' => 500.00,
            'fifo_cost_total' => 0.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn1->id,
            'product_id' => $this->productTomato->id,
            'grade' => ProductGrade::GradeB,
            'inventory_action' => WarehouseCreditInventoryAction::Out,
            'unit' => 'kg',
            'conversion_to_base' => 1,
            'quantity' => 5,
            'base_qty' => 5,
            'valuation_rate' => 60,
            'line_total' => 0.00,
            'fifo_cost_total' => 300.00, // Historical FIFO cost
        ]);

        // Note 2 (WH2, Day 3): Damage FIFO (₹150)
        $wcn2 = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-TEST-002',
            'warehouse_id' => $this->wh2->id,
            'business_date' => $day3,
            'reason' => WarehouseCreditReason::DamageWastage,
            'status' => WarehouseCreditNoteStatus::Active,
            'total_amount' => 150.00,
            'created_by' => $this->admin->id,
            'finalized_by' => $this->admin->id,
            'finalized_at' => now(),
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $wcn2->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::Damage,
            'unit' => 'kg',
            'conversion_to_base' => 1,
            'quantity' => 3,
            'base_qty' => 3,
            'valuation_rate' => 50,
            'line_total' => 0.00,
            'fifo_cost_total' => 150.00,
        ]);

        // Excluded: Draft, Voided, Soft-deleted
        $draft = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-DRAFT-99',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day3,
            'status' => WarehouseCreditNoteStatus::Draft,
            'total_amount' => 999.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $draft->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 10,
            'base_qty' => 10,
            'valuation_rate' => 99.90,
            'line_total' => 999.00,
            'fifo_cost_total' => 0.00,
        ]);

        $voided = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-VOID-88',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day3,
            'status' => WarehouseCreditNoteStatus::Voided,
            'total_amount' => 888.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $voided->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 10,
            'base_qty' => 10,
            'valuation_rate' => 88.80,
            'line_total' => 888.00,
            'fifo_cost_total' => 0.00,
        ]);

        $deleted = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-DEL-77',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day3,
            'status' => WarehouseCreditNoteStatus::Draft,
            'total_amount' => 777.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $deleted->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 10,
            'base_qty' => 10,
            'valuation_rate' => 77.70,
            'line_total' => 777.00,
            'fifo_cost_total' => 0.00,
        ]);
        DB::table('warehouse_credit_notes')
            ->where('id', $deleted->id)
            ->update(['status' => WarehouseCreditNoteStatus::Active->value, 'deleted_at' => now()]);

        $this->actingAs($this->admin);
        $params = ['timeframe' => 'custom', 'from_date' => $day1, 'to_date' => $day3];

        // On-screen Detailed & Summary
        $detResp = $this->get(route('admin.cashbook.reports.warehouse.credit-notes', $params));
        $detResp->assertOk();
        $detResp->assertSee('500.00'); // IN
        $detResp->assertSee('300.00'); // OUT
        $detResp->assertSee('150.00'); // Damage
        $detResp->assertSee('950.00'); // Gross
        $detResp->assertSee('WCN-TEST-001');
        $detResp->assertSee('WCN-TEST-002');
        $detResp->assertDontSee('WCN-DRAFT-99');
        $detResp->assertDontSee('WCN-VOID-88');
        $detResp->assertDontSee('WCN-DEL-77');

        $sumResp = $this->get(route('admin.cashbook.reports.warehouse.credit-notes', array_merge($params, ['report_type' => 'summary'])));
        $sumResp->assertOk();
        $sumResp->assertSee(Carbon::parse($day2)->format('d M Y')); // Zero-note date

        // Action filter ('out') -> 1 note, ₹300.00 OUT, ₹0 IN/Damage
        $service = app(WarehouseCreditNoteReportService::class);
        $outFilters = $service->resolveFilters(array_merge($params, ['inventory_action' => 'out']), $this->admin);
        $outSummary = $service->buildSummaryReport($outFilters);
        $this->assertSame(1, $outSummary['overview']['total_credit_notes']);
        $this->assertSame(0.00, $outSummary['overview']['stock_in_value']);
        $this->assertSame(300.00, $outSummary['overview']['stock_out_value']);
        $this->assertSame(0.00, $outSummary['overview']['damage_value']);

        // PDFs
        $detPdf = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.pdf', $params));
        $detPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $detPdf->getContent());

        $sumPdf = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.pdf', $params));
        $sumPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $sumPdf->getContent());

        // Detailed Excel (6 sheets) & Summary Excel (4 sheets)
        $detXlsx = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.excel', $params));
        $detXlsx->assertOk();
        $detBook = IOFactory::load($detXlsx->getFile()->getPathname());
        $this->assertSame([
            'Overview',
            'Credit Note Register',
            'Product Adjustments',
            'Daily Summary',
            'Warehouse-wise Summary',
            'Daily Warehouse-wise',
        ], $detBook->getSheetNames());

        $sumXlsx = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.excel', $params));
        $sumXlsx->assertOk();
        $sumBook = IOFactory::load($sumXlsx->getFile()->getPathname());
        $this->assertSame([
            'Overview',
            'Daily Summary',
            'Warehouse-wise Summary',
            'Daily Warehouse-wise',
        ], $sumBook->getSheetNames());

        // Streamed CSVs & formula injection check
        $regCsv = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.csv', $params));
        $regCsv->assertOk();
        $csvContent = $regCsv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString("'=SUM(1,2) Stock count adjustment", $csvContent);
        $this->assertStringContainsString('500.00', $csvContent);
        $this->assertStringContainsString('300.00', $csvContent);
        $this->assertStringContainsString('150.00', $csvContent);

        $sumBundle = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.summary.csv', array_merge($params, ['dataset' => 'bundle'])));
        $sumBundle->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($sumBundle->getFile()->getPathname()) === true);
        $this->assertSame(3, $zip->numFiles);
        $zip->close();
    }

    public function test_warehouse_credit_notes_with_and_without_linked_journal_entries_render_correctly(): void
    {
        $this->actingAs($this->admin);

        $day = '2026-11-15';

        // 1. Note with linked JournalEntry
        $journalEntry = JournalEntry::query()->create([
            'reference' => 'JE-2026-TEST-001',
            'entry_date' => $day,
            'source_type' => WarehouseCreditNote::class,
            'source_id' => 99999,
            'source_event' => 'warehouse_credit_note',
            'description' => 'Test journal entry',
            'created_by' => $this->admin->id,
        ]);

        $noteWithJournal = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-WITH-JE',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day,
            'status' => WarehouseCreditNoteStatus::Active,
            'journal_entry_id' => $journalEntry->id,
            'total_amount' => 500.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $noteWithJournal->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeA,
            'inventory_action' => WarehouseCreditInventoryAction::In,
            'quantity' => 10,
            'unit_cost' => 50.00,
            'line_total' => 500.00,
            'fifo_cost_total' => 0.00,
        ]);

        // 2. Note without journal entry (null journal_entry_id)
        $noteWithoutJournal = $this->createWarehouseNote([
            'credit_note_number' => 'WCN-WITHOUT-JE',
            'warehouse_id' => $this->wh1->id,
            'business_date' => $day,
            'status' => WarehouseCreditNoteStatus::Active,
            'journal_entry_id' => null,
            'total_amount' => 300.00,
        ]);
        WarehouseCreditNoteItem::query()->create([
            'warehouse_credit_note_id' => $noteWithoutJournal->id,
            'product_id' => $this->productOnion->id,
            'grade' => ProductGrade::GradeB,
            'inventory_action' => WarehouseCreditInventoryAction::Out,
            'quantity' => 6,
            'unit_cost' => 50.00,
            'line_total' => 0.00,
            'fifo_cost_total' => 300.00,
        ]);

        $params = [
            'from_date' => '2026-11-01',
            'to_date' => '2026-11-30',
        ];

        // Detailed Report Web View
        $response = $this->get(route('admin.cashbook.reports.warehouse.credit-notes', $params));
        $response->assertOk();
        $response->assertSee('WCN-WITH-JE');
        $response->assertSee('JE-2026-TEST-001');
        $response->assertSee('WCN-WITHOUT-JE');

        // Detailed Report Service Data
        $service = app(WarehouseCreditNoteReportService::class);
        $detailed = $service->buildDetailedReport(array_merge($params, [
            'period_label' => 'Custom',
            'warehouse_id' => null,
            'authorized_warehouse_ids' => null,
            'reason' => null,
            'inventory_action' => null,
            'product_id' => null,
            'grade' => null,
            'status' => null,
            'search' => null,
            'warehouse_name' => 'All Warehouses',
        ]));

        $this->assertCount(2, $detailed['register_rows']);
        $rowsByNumber = collect($detailed['register_rows'])->keyBy('credit_note_number');

        $this->assertSame('JE-2026-TEST-001', $rowsByNumber['WCN-WITH-JE']['journal_entry_ref']);
        $this->assertSame('—', $rowsByNumber['WCN-WITHOUT-JE']['journal_entry_ref']);

        // Check exports with both notes
        $csvRes = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.csv', $params));
        $csvRes->assertOk();
        $csv = $csvRes->streamedContent();
        $this->assertStringContainsString('JE-2026-TEST-001', $csv);
        $this->assertStringContainsString('WCN-WITHOUT-JE', $csv);

        $pdfRes = $this->get(route('admin.cashbook.reports.warehouse.credit-notes.export.detailed.pdf', $params));
        $pdfRes->assertOk();
    }
}
