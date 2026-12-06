<?php

declare(strict_types=1);

namespace Tests\Feature\Warehouse;

use App\DTOs\Inventory\WastageEntryData;
use App\Enums\Inventory\BatchStatus;
use App\Enums\Inventory\ProductGrade;
use App\Enums\Inventory\StockMovementType;
use App\Enums\Inventory\WastageReason;
use App\Enums\Warehouse\WarehouseCreditReason;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCreditNote;
use App\Models\WastageEntry;
use App\Repositories\Inventory\StockMovementRepository;
use App\Services\Finance\JournalService;
use App\Services\Inventory\StockAdjustmentService;
use App\Services\Inventory\StockLedgerService;
use App\Services\Purchasing\DamageLossReportService;
use App\Services\Warehouse\WarehouseCreditNoteReportService;
use App\Services\Warehouse\WarehouseCreditNoteService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WarehouseCreditNoteDailyDamageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $warehouse;

    private Warehouse $otherWarehouse;

    private Product $product;

    private WarehouseCreditNoteService $notes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-03 09:00:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->warehouse = Warehouse::factory()->create();
        $this->otherWarehouse = Warehouse::factory()->create();
        $this->product = Product::factory()->create(['unit' => 'kg', 'default_warehouse_id' => $this->warehouse->id]);
        $this->notes = app(WarehouseCreditNoteService::class);
    }

    /** @return array<string, array{string, bool}> */
    public static function gradesAndBatchStates(): array
    {
        $cases = [];
        foreach (['A', 'B', 'C', 'U'] as $grade) {
            foreach ([false, true] as $pending) {
                $cases[$grade.($pending ? ' pending' : ' sorted')] = [$grade, $pending];
            }
        }

        return $cases;
    }

    /** @return array<string, array{bool}> */
    public static function receiptStates(): array
    {
        return ['ledger receipt' => [true], 'legacy receipt' => [false]];
    }

    private function standaloneDamage(StockBatch $batch, float $quantity, bool $entryOnly = false): void
    {
        $data = new WastageEntryData(
            productId: $this->product->id, batchId: $batch->id, grade: 'U', quantity: $quantity,
            costPerKg: 20, reason: WastageReason::Rotten, wastageDate: now()->toDateString(),
            notes: 'Existing standalone physical damage',
        );
        if ($entryOnly) {
            WastageEntry::create([...$data->toArray(), 'recorded_by' => $this->admin->id]);

            return;
        }

        $entry = WastageEntry::factory()->create([...$data->toArray(), 'recorded_by' => $this->admin->id]);
        if ($batch->status === BatchStatus::Pending && $batch->stockMovements()->where('type', StockMovementType::In->value)->exists()) {
            StockMovement::factory()->create([
                'batch_id' => $batch->id, 'product_id' => $batch->product_id, 'warehouse_id' => $batch->warehouse_id,
                'created_by' => $this->admin->id, 'grade' => 'U', 'type' => StockMovementType::Wastage,
                'quantity' => $quantity, 'cost_per_unit' => 20, 'notes' => "Standalone wastage [backfill:wastage:entry:{$entry->id}]",
            ]);
        }
        app(JournalService::class)->recordWastage($entry);
    }

    private function seedStock(string $grade, bool $pending, float $quantity = 100.0, float $cost = 20.0, bool $ledger = true): StockBatch
    {
        $batch = StockBatch::factory()->create([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'created_by' => $this->admin->id, 'purchase_grade' => $grade,
            'status' => $pending ? BatchStatus::Pending : BatchStatus::Sorted,
            'grading_mode' => $pending ? 'sort_required' : 'fixed_purchase_grade',
            'warehouse_receive_pending' => false, 'warehouse_confirmed_at' => now(),
            'received_at' => now()->toDateString(), 'total_kg' => $quantity, 'cost_per_kg' => $cost,
        ]);
        if ($ledger) {
            StockMovement::create([
                'batch_id' => $batch->id, 'product_id' => $this->product->id,
                'warehouse_id' => $this->warehouse->id, 'created_by' => $this->admin->id,
                'type' => StockMovementType::In, 'grade' => $grade,
                'quantity' => $quantity, 'cost_per_unit' => $cost,
            ]);
        }

        return $batch;
    }

    private function damageNote(string $grade, float $quantity, string $date = '2026-12-04'): WarehouseCreditNote
    {
        return $this->notes->createDraft([
            'warehouse_id' => $this->warehouse->id, 'business_date' => $date,
            'reason' => WarehouseCreditReason::DamageWastage->value,
            'items' => [[
                'product_id' => $this->product->id, 'grade' => $grade, 'inventory_action' => 'damage',
                'unit' => 'kg', 'quantity' => $quantity, 'valuation_rate' => 999,
            ]],
        ], $this->admin);
    }

    private function assertGradeStock(string $grade, float $expected): void
    {
        $this->actingAs($this->admin)->get(route('inventory.grade-stock.index', [
            'warehouse_id' => $this->warehouse->id,
        ]))->assertOk()->assertViewHas('stockMap', fn (array $map): bool => abs((float) ($map[$this->product->id][$grade] ?? 0.0) - $expected) < 0.001
        );
        $this->assertEqualsWithDelta($expected, app(StockLedgerService::class)->availableStockForProduct(
            $this->product->id, $this->warehouse->id, ProductGrade::from($grade),
        ), 0.001);
    }

    private function assertDailyDamage(string $date, float $value, int $count, ?float $quantity = null): void
    {
        $service = app(WarehouseCreditNoteReportService::class);
        $filters = $service->resolveFilters([
            'timeframe' => 'custom', 'from_date' => $date, 'to_date' => $date,
            'warehouse_id' => $this->warehouse->id, 'inventory_action' => 'damage',
        ], $this->admin);
        $summary = $service->buildSummaryReport($filters);
        $this->assertEqualsWithDelta($value, $summary['overview']['damage_value'], 0.01);
        $this->assertSame($count, $summary['overview']['total_credit_notes']);
        $this->assertEqualsWithDelta($value, $summary['daily_summary'][0]['damage_value'], 0.01);
        $detail = $service->buildDetailedReport($filters, null);
        $this->assertCount($count, $detail['product_adjustment_rows']);
        if ($quantity !== null) {
            $this->assertEqualsWithDelta($quantity, collect($detail['product_adjustment_rows'])->sum('base_qty'), 0.001);
        }
        $loss = app(DamageLossReportService::class)->getReportData([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'start_date' => $date, 'end_date' => $date,
        ]);
        $this->assertEqualsWithDelta($value, (float) $loss['summary']->total_damaged_cost, 0.01);
        if ($quantity !== null) {
            $this->assertEqualsWithDelta($quantity, (float) $loss['summary']->total_damaged_kg, 0.001);
        }
        $this->actingAs($this->admin)->get(route('admin.cashbook.reports.warehouse.credit-notes', [
            'timeframe' => 'custom', 'from_date' => $date, 'to_date' => $date,
            'warehouse_id' => $this->warehouse->id, 'inventory_action' => 'damage', 'report_type' => 'summary',
        ]))->assertOk()->assertViewHas('report', fn (array $report): bool => abs((float) $report['overview']['damage_value'] - $value) < 0.01
        );
    }

    #[DataProvider('gradesAndBatchStates')]
    public function test_daily_damage_updates_grade_stock_and_report_exactly_once(string $grade, bool $pending): void
    {
        $this->seedStock($grade, $pending);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $first = $this->damageNote($grade, 10);
        $this->assertGradeStock($grade, 100);
        $this->assertDailyDamage('2026-12-04', 0, 0);
        $this->notes->finalize($first, $this->admin);
        $this->assertGradeStock($grade, 90);
        $this->assertDailyDamage('2026-12-04', 200, 1, 10);
        $this->assertSame(1, WastageEntry::count());
        $this->assertSame(1, JournalEntry::count());

        try {
            $this->notes->finalize($first, $this->admin);
            $this->fail('A finalized damage note must not deduct twice.');
        } catch (ValidationException) {
            $this->assertGradeStock($grade, 90);
            $this->assertSame(1, WastageEntry::count());
            $this->assertSame(1, JournalEntry::count());
        }

        $second = $this->notes->finalize($this->damageNote($grade, 85), $this->admin);
        $this->assertGradeStock($grade, 5);
        $this->assertDailyDamage('2026-12-04', 1900, 2, 95);
        $this->notes->void($second, 'Correct second damage entry', $this->admin);
        $this->assertGradeStock($grade, 90);
        $this->assertDailyDamage('2026-12-04', 200, 1, 10);
        $this->assertEqualsWithDelta(0, app(StockMovementRepository::class)->currentStockForProduct(
            $this->product->id, $this->otherWarehouse->id,
        ), 0.001);
    }

    public function test_legacy_pending_damage_void_restores_stock_without_changing_yesterday(): void
    {
        $this->seedStock('U', true, ledger: false);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $note = $this->notes->finalize($this->damageNote('U', 10), $this->admin);
        $this->assertGradeStock('U', 90);
        $this->notes->void($note, 'Reverse mistaken daily damage', $this->admin);
        $this->assertGradeStock('U', 100);
        $this->assertDailyDamage('2026-12-04', 0, 0);
        $this->assertEqualsWithDelta(100, app(StockMovementRepository::class)->currentStockForProduct(
            $this->product->id, $this->warehouse->id, '2026-12-03',
        ), 0.001);
        try {
            $this->notes->void($note->fresh(), 'Duplicate void', $this->admin);
            $this->fail('A repeated void must be rejected.');
        } catch (ValidationException) {
            $this->assertGradeStock('U', 100);
        }
    }

    public function test_fifo_split_damage_is_reported_once_and_survives_backfill(): void
    {
        $this->seedStock('U', true, 10, 20);
        $this->seedStock('U', true, 10, 40);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $note = $this->notes->finalize($this->damageNote('U', 15), $this->admin);
        $this->assertGradeStock('U', 5);
        $this->assertDailyDamage('2026-12-04', 400, 1, 15);
        $this->assertSame(2, $note->itemMovements()->count());
        $this->assertSame(1, WastageEntry::count());
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertGradeStock('U', 5);
        $count = StockMovement::count();
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($count, StockMovement::count());
        $this->assertGradeStock('U', 5);
        $this->notes->void($note, 'Reverse FIFO damage', $this->admin);
        $this->assertGradeStock('U', 20);
        $this->assertDailyDamage('2026-12-04', 0, 0);
    }

    public function test_damage_shortage_rolls_back_stock_report_and_accounting(): void
    {
        $this->seedStock('U', true, 10);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        try {
            $this->notes->finalize($this->damageNote('U', 11), $this->admin);
            $this->fail('Damage exceeding stock must be rejected.');
        } catch (ValidationException) {
            $this->assertGradeStock('U', 10);
            $this->assertDailyDamage('2026-12-04', 0, 0);
            $this->assertSame(0, WastageEntry::count());
            $this->assertSame(0, JournalEntry::count());
        }
    }

    public function test_cumulative_damage_shortage_rolls_back_the_first_line_too(): void
    {
        $this->seedStock('U', true, 10);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $note = $this->damageNote('U', 6);
        $duplicateLine = $note->items->first()->replicate();
        $duplicateLine->save();
        try {
            $this->notes->finalize($note, $this->admin);
            $this->fail('Cumulative damage exceeding stock must be rejected.');
        } catch (ValidationException) {
            $this->assertGradeStock('U', 10);
            $this->assertDailyDamage('2026-12-04', 0, 0);
            $this->assertSame(0, WastageEntry::count());
            $this->assertSame(0, JournalEntry::count());
            $this->assertSame(0, $note->itemMovements()->count());
        }
    }

    public function test_later_void_preserves_historical_stock_and_original_damage_movement(): void
    {
        $this->seedStock('U', true);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $note = $this->notes->finalize($this->damageNote('U', 10), $this->admin);
        $movement = $note->itemMovements()->first()->stockMovement;
        $original = $movement->getRawOriginal();
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        $this->notes->void($note, 'Later correction', $this->admin);
        $this->assertGradeStock('U', 100);
        $this->assertSame($original, $movement->fresh()->getRawOriginal());
        $this->assertEqualsWithDelta(90, app(StockMovementRepository::class)->currentStockForProduct(
            $this->product->id, $this->warehouse->id, '2026-12-04',
        ), 0.001);
    }

    #[DataProvider('gradesAndBatchStates')]
    public function test_admin_empty_after_daily_damage_clears_only_remaining_stock(string $grade, bool $pending): void
    {
        $batch = $this->seedStock($grade, $pending);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->notes->finalize($this->damageNote($grade, 10), $this->admin);
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00'));
        app(StockAdjustmentService::class)->emptyWarehouse($this->warehouse, today()->toDateString(), $this->admin->id);
        $this->assertGradeStock($grade, 0);
        $this->assertEqualsWithDelta(90, (float) StockMovement::query()
            ->where('batch_id', $batch->id)->where('notes', 'like', 'Warehouse reset adjustment #%')
            ->sum('quantity'), 0.001);
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertGradeStock($grade, 0);
        $this->assertDailyDamage('2026-12-04', 200, 1, 10);
        $this->travelTo(Carbon::parse('2026-12-06 10:00:00'));
        $this->seedStock($grade, $pending, 40);
        $this->notes->finalize($this->damageNote($grade, 5, '2026-12-06'), $this->admin);
        $this->assertGradeStock($grade, 35);
        $this->assertDailyDamage('2026-12-06', 100, 1, 5);
    }

    public function test_backdated_report_uses_business_date_without_backdating_inventory(): void
    {
        $this->seedStock('A', false);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->notes->finalize($this->damageNote('A', 5, '2026-12-03'), $this->admin);
        $this->assertGradeStock('A', 95);
        $this->assertDailyDamage('2026-12-03', 100, 1, 5);
        $this->assertDailyDamage('2026-12-04', 0, 0);
        $this->assertEqualsWithDelta(100, app(StockMovementRepository::class)->currentStockForProduct(
            $this->product->id, $this->warehouse->id, '2026-12-03',
        ), 0.001);
    }

    #[DataProvider('receiptStates')]
    public function test_prior_standalone_damage_is_preserved_without_reposting_its_expense(bool $ledger): void
    {
        $batch = $this->seedStock('U', true, ledger: $ledger);
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));
        $this->standaloneDamage($batch, 10);
        $this->assertGradeStock('U', 90);
        $this->assertEqualsWithDelta(100, app(StockMovementRepository::class)->currentStockForProduct(
            $this->product->id, $this->warehouse->id, '2026-12-03',
        ), 0.001);
        $journalsBefore = JournalEntry::count();
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $note = $this->notes->finalize($this->damageNote('U', 5), $this->admin);
        $this->assertGradeStock('U', 85);
        $this->assertSame($journalsBefore + 1, JournalEntry::count());
        $this->assertEqualsWithDelta(15, (float) $batch->stockMovements()->where('type', StockMovementType::Wastage)->sum('quantity'), 0.001);
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertGradeStock('U', 85);
        $this->notes->void($note, 'Reverse only credit-note damage', $this->admin);
        $this->assertGradeStock('U', 90);
        $report = app(DamageLossReportService::class)->getReportData([
            'product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id,
            'start_date' => '2026-12-04', 'end_date' => '2026-12-04',
        ]);
        $this->assertEqualsWithDelta(10, (float) $report['summary']->total_damaged_kg, 0.001);
        $this->assertEqualsWithDelta(200, (float) $report['summary']->total_damaged_cost, 0.01);
    }

    public function test_backfill_does_not_let_credit_note_movements_hide_missing_standalone_damage(): void
    {
        $batch = $this->seedStock('U', true);
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));
        $this->notes->finalize($this->damageNote('U', 10), $this->admin);
        $this->travelTo(Carbon::parse('2026-12-04 10:00:00'));
        $this->standaloneDamage($batch, 5, entryOnly: true);
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertGradeStock('U', 90);
        $count = StockMovement::count();
        $this->artisan('inventory:backfill-historical-ledger', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame($count, StockMovement::count());
        $this->assertGradeStock('U', 90);
    }

    public function test_ambiguous_legacy_wastage_requires_reconciliation_and_rolls_back(): void
    {
        $batch = $this->seedStock('U', true);
        StockMovement::create([
            'batch_id' => $batch->id, 'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id, 'created_by' => $this->admin->id,
            'type' => StockMovementType::Wastage, 'grade' => 'U', 'quantity' => 5,
            'cost_per_unit' => 20, 'notes' => 'Unlinked legacy movement',
        ]);
        $this->travelTo(Carbon::parse('2026-12-04 09:00:00'));
        $this->standaloneDamage($batch, 10, entryOnly: true);
        $note = $this->damageNote('U', 5);
        $count = StockMovement::count();
        $journals = JournalEntry::count();
        try {
            $this->notes->finalize($note, $this->admin);
            $this->fail('Ambiguous historical losses must not be guessed.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('stock', $exception->errors());
            $this->assertSame($count, StockMovement::count());
            $this->assertSame($journals, JournalEntry::count());
            $this->assertSame(0, $note->itemMovements()->count());
        }
    }
}
