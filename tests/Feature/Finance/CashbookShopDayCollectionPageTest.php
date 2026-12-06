<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Models\Account;
use App\Models\Cashbook\CompanyAccount;
use App\Models\Cashbook\CompanyAccountStatementEntry;
use App\Models\Cashbook\LedgerEntryType;
use App\Models\Cashbook\ShopBankSettlementAdjustment;
use App\Models\Cashbook\ShopBankSettlementAdjustmentRule;
use App\Models\Cashbook\ShopLedgerEntrySetting;
use App\Models\Cashbook\ShopLedgerProfile;
use App\Models\Shop;
use App\Models\User;
use App\Services\Cashbook\CompanyMoneyPositionService;
use App\Services\Cashbook\CompanyPaymentReconciliationService;
use App\Services\Cashbook\DailyLedgerService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CashbookShopDayCollectionPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Shop $sana;

    private ShopLedgerProfile $sanaProfile;

    private CompanyAccount $kotakBank;

    private CompanyAccount $hdfcBank;

    private CompanyAccount $cashBox;

    private LedgerEntryType $paytmType;

    private LedgerEntryType $cardType;

    private LedgerEntryType $cashSalesType;

    private LedgerEntryType $rentExpenseType;

    private LedgerEntryType $vehicleExpenseType;

    private DailyLedgerService $dailyLedgerService;

    private CompanyPaymentReconciliationService $reconciliationService;

    private CompanyMoneyPositionService $moneyPositionService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = User::factory()->create(['name' => 'Main Admin', 'email' => 'admin@greenleaf.test']);
        $this->admin->assignRole('admin');

        Account::firstOrCreate(['code' => '1010'], ['name' => 'Cash in Hand', 'type' => 'asset', 'is_active' => true]);
        Account::firstOrCreate(['code' => '1020'], ['name' => 'Bank Account', 'type' => 'asset', 'is_active' => true]);
        Account::firstOrCreate(['code' => '1100'], ['name' => 'Accounts Receivable', 'type' => 'asset', 'is_active' => true]);
        Account::firstOrCreate(['code' => '4100'], ['name' => 'Sales Revenue', 'type' => 'revenue', 'is_active' => true]);

        $this->sana = Shop::factory()->create(['name' => 'Sana', 'code' => 'SANA', 'status' => 'active']);
        $this->sanaProfile = ShopLedgerProfile::query()->create([
            'shop_id' => $this->sana->id,
            'uuid' => (string) str()->uuid(),
            'slug' => 'sana-store',
            'code' => $this->sana->code,
            'name' => $this->sana->name,
            'enabled' => true,
        ]);

        $this->kotakBank = CompanyAccount::create([
            'name' => 'Kotak Bank',
            'bank_name' => 'Kotak Mahindra',
            'account_number' => '9988776655',
            'account_type' => 'bank',
            'current_balance' => 500000.00,
            'enabled' => true,
        ]);

        $this->hdfcBank = CompanyAccount::create([
            'name' => 'HDFC Bank',
            'bank_name' => 'HDFC Bank Ltd',
            'account_number' => '1122334455',
            'account_type' => 'bank',
            'current_balance' => 150000.00,
            'enabled' => true,
        ]);

        $this->cashBox = CompanyAccount::create([
            'name' => 'Main Cash Box',
            'bank_name' => 'Company Vault',
            'account_number' => 'CASH-MAIN',
            'account_type' => 'cash',
            'current_balance' => 30000.00,
            'enabled' => true,
        ]);

        $this->paytmType = LedgerEntryType::firstOrCreate(
            ['code' => 'paytm_sales'],
            ['name' => 'Paytm Collection', 'category' => 'income', 'display_order' => 10, 'active' => true, 'is_system' => true]
        );

        $this->cardType = LedgerEntryType::firstOrCreate(
            ['code' => 'card_sales'],
            ['name' => 'Card Collection', 'category' => 'income', 'display_order' => 11, 'active' => true, 'is_system' => true]
        );

        $this->cashSalesType = LedgerEntryType::firstOrCreate(
            ['code' => 'cash_sales'],
            ['name' => 'Cash Sales', 'category' => 'income', 'display_order' => 1, 'active' => true, 'is_system' => true]
        );

        $this->rentExpenseType = LedgerEntryType::firstOrCreate(
            ['code' => 'rent_expense'],
            ['name' => 'Shop Rent', 'category' => 'expense', 'display_order' => 20, 'active' => true, 'is_system' => false]
        );

        $this->vehicleExpenseType = LedgerEntryType::firstOrCreate(
            ['code' => 'vehicle_expense'],
            ['name' => 'Vehicle Expense', 'category' => 'expense', 'display_order' => 21, 'active' => true, 'is_system' => false]
        );

        $shopPaidCompanyType = LedgerEntryType::firstOrCreate(
            ['code' => 'shop_paid_company'],
            ['name' => 'Shop Remittance to Company', 'category' => 'expense', 'display_order' => 99, 'active' => true, 'is_system' => true]
        );

        ShopLedgerEntrySetting::create([
            'shop_id' => $this->sana->id,
            'entry_type_id' => $this->paytmType->id,
            'company_account_id' => $this->kotakBank->id,
            'version' => 1,
            'effective_from' => '2026-01-01',
            'enabled' => true,
            'default_funding_source' => 'none',
            'include_in_sales' => true,
            'include_in_income' => true,
            'include_in_expense' => false,
            'include_in_pl' => true,
            'settlement_behavior' => 'increase',
            'petty_behavior' => 'none',
            'company_pending_behavior' => 'none',
        ]);

        ShopLedgerEntrySetting::create([
            'shop_id' => $this->sana->id,
            'entry_type_id' => $this->cardType->id,
            'company_account_id' => $this->hdfcBank->id,
            'version' => 1,
            'effective_from' => '2026-01-01',
            'enabled' => true,
            'default_funding_source' => 'none',
            'include_in_sales' => true,
            'include_in_income' => true,
            'include_in_expense' => false,
            'include_in_pl' => true,
            'settlement_behavior' => 'increase',
            'petty_behavior' => 'none',
            'company_pending_behavior' => 'none',
        ]);

        ShopLedgerEntrySetting::create([
            'shop_id' => $this->sana->id,
            'entry_type_id' => $this->cashSalesType->id,
            'company_account_id' => $this->cashBox->id,
            'version' => 1,
            'effective_from' => '2026-01-01',
            'enabled' => true,
            'default_funding_source' => 'none',
            'include_in_sales' => true,
            'include_in_income' => true,
            'include_in_expense' => false,
            'include_in_pl' => true,
            'settlement_behavior' => 'increase',
            'petty_behavior' => 'none',
            'company_pending_behavior' => 'none',
        ]);

        ShopLedgerEntrySetting::create([
            'shop_id' => $this->sana->id,
            'entry_type_id' => $this->rentExpenseType->id,
            'company_account_id' => $this->kotakBank->id,
            'version' => 1,
            'effective_from' => '2026-01-01',
            'enabled' => true,
            'default_funding_source' => 'sales',
            'include_in_sales' => false,
            'include_in_income' => false,
            'include_in_expense' => true,
            'include_in_pl' => true,
            'settlement_behavior' => 'decrease',
            'petty_behavior' => 'none',
            'company_pending_behavior' => 'none',
        ]);

        $this->dailyLedgerService = app(DailyLedgerService::class);
        $this->reconciliationService = app(CompanyPaymentReconciliationService::class);
        $this->moneyPositionService = app(CompanyMoneyPositionService::class);
    }

    public function test_shop_day_page_renders_target_settlement_and_collections(): void
    {
        $businessDate = '2026-08-29';

        // 1. Sana records Paytm ₹48,962, Card ₹2,780, Cash ₹16,550 (Gross Sales = ₹68,292)
        $paytm = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->paytmType->code,
            'amount' => 48962.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($paytm['transaction'], $this->admin->id);

        $card = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cardType->code,
            'amount' => 2780.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($card['transaction'], $this->admin->id);

        $cash = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cashSalesType->code,
            'amount' => 16550.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($cash['transaction'], $this->admin->id);

        // 2. Rent ₹2,000 from sales
        $rent = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->rentExpenseType->code,
            'amount' => 2000.00,
            'funding_source' => 'sales',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($rent['transaction'], $this->admin->id);

        // 3. Vehicle expense ₹500 paid by company
        $vehicle = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->vehicleExpenseType->code,
            'amount' => 500.00,
            'funding_source' => 'company',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($vehicle['transaction'], $this->admin->id);

        // 4. Admin verifies Paytm ₹48,962
        $stmtPaytm = CompanyAccountStatementEntry::where('source_id', $paytm['transaction']->id)->firstOrFail();
        $this->reconciliationService->verifyPendingShopCollection($stmtPaytm, $this->admin->id);

        // Request shop day view
        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'date' => $businessDate,
        ]));

        $response->assertOk()
            ->assertSee('Current Position')
            ->assertSee('Shop Summary')
            ->assertSee('Company Payable &amp; Settlement', false)
            ->assertSee('Adjustments')
            ->assertSee('₹68,292.00')
            ->assertSee('₹48,962.00')
            ->assertSee('Kotak Bank')
            ->assertSee('HDFC Bank');
        $settlement = $response->viewData('dailySettlement');
        $this->assertSame(68292.0, $settlement['gross_sales']);
        $this->assertSame(2000.0, $settlement['total_deductions']);
        $this->assertSame(48962.0, $settlement['company_receipt_status']['verified_received']);
        $this->assertSame(2780.0, $settlement['company_receipt_status']['pending_verification']);
        $this->assertSame(14550.0, $settlement['company_receipt_status']['cash_still_with_shop']);
        $this->assertSame(66292.0, $settlement['settlement_summary']['expected_payable']);
        $this->assertSame(17330.0, $settlement['settlement_summary']['outstanding_to_settle']);
        $collections = collect($settlement['collections'])->keyBy('id');
        $this->assertTrue($collections[$paytm['transaction']->id]['is_received']);
        $this->assertTrue($collections[$card['transaction']->id]['can_verify']);
        $this->assertSame('CASH WITH SHOP', $collections[$cash['transaction']->id]['status']);
    }

    public function test_collection_rows_only_expose_view_and_do_not_expose_verify_or_reconcile(): void
    {
        $businessDate = '2026-08-29';

        $paytm = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->paytmType->code,
            'amount' => 48962.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($paytm['transaction'], $this->admin->id);

        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'date' => $businessDate,
        ]));

        $response->assertOk()
            ->assertSee('View')
            ->assertDontSee('>Verify<', false)
            ->assertDontSee('>Reconcile<', false)
            ->assertDontSee('>Match<', false)
            ->assertDontSee('>Finalize<', false)
            ->assertDontSee('>Verify Cash<', false);
    }

    public function test_query_count_is_bounded_and_creates_zero_mutations(): void
    {
        $businessDate = '2026-08-29';
        $url = route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'date' => $businessDate,
        ]);

        foreach ([['Bank Bonus', 'plus', 75.25], ['Bank Fee', 'minus', 25.00]] as [$label, $direction, $amount]) {
            $rule = ShopBankSettlementAdjustmentRule::query()->create([
                'shop_id' => $this->sana->id,
                'entry_type_id' => $this->paytmType->id,
                'label' => $label,
                'direction' => $direction,
                'enabled' => true,
                'created_by' => $this->admin->id,
            ]);
            ShopBankSettlementAdjustment::query()->create([
                'shop_id' => $this->sana->id,
                'business_date' => $businessDate,
                'entry_type_id' => $this->paytmType->id,
                'rule_id' => $rule->id,
                'label' => $label,
                'direction' => $direction,
                'amount' => $amount,
                'created_by' => $this->admin->id,
            ]);
        }

        $businessTables = ['shop_ledger_transactions', 'journal_entries', 'cashbook_company_account_statement_entries', 'stock_batches', 'stock_movements', 'stock_adjustments'];
        $businessCounts = fn (): array => collect($businessTables)
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
            ->all();
        $loadOverview = function () use ($url, $businessCounts, $businessTables): array {
            $before = $businessCounts();
            DB::flushQueryLog();
            DB::enableQueryLog();

            try {
                $response = $this->actingAs($this->admin)->get($url)->assertOk();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            $this->assertSame($before, $businessCounts());
            foreach ($queries as $query) {
                if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query['query']) !== 1) {
                    continue;
                }
                foreach ($businessTables as $table) {
                    $this->assertStringNotContainsString($table, $query['query']);
                }
            }

            return [$response, count($queries)];
        };

        [$emptyResponse, $emptyQueryCount] = $loadOverview();
        $this->assertCount(0, $emptyResponse->viewData('dailySettlement')['collections']);

        $first = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->paytmType->code,
            'amount' => 1000.25,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ])['transaction'];
        [, $singleQueryCount] = $loadOverview();
        $amounts = [$first->id => 1000.25];

        for ($index = 1; $index < 40; $index++) {
            $amount = 1000.25 + $index;
            $transaction = $this->dailyLedgerService->recordEntry([
                'shop_id' => $this->sana->id,
                'business_date' => $businessDate,
                'entry_type_code' => $this->paytmType->code,
                'amount' => $amount,
                'funding_source' => 'none',
                'entered_by' => $this->admin->id,
            ])['transaction'];
            $amounts[$transaction->id] = $amount;
        }
        $card = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cardType->code,
            'amount' => 2500.75,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ])['transaction'];

        [$populatedResponse, $populatedQueryCount] = $loadOverview();
        $collections = collect($populatedResponse->viewData('dailySettlement')['collections'])->keyBy('id');
        $this->assertCount(41, $collections);
        foreach ($amounts as $id => $amount) {
            $collection = $collections[$id];
            $this->assertSame($amount, $collection['amount']);
            $this->assertSame($amount, $collection['base_collection_amount']);
            $this->assertSame(round($amount + 50.25, 2), $collection['expected_bank_amount']);
            $this->assertSame(75.25, $collection['plus_adjustments']);
            $this->assertSame(25.00, $collection['minus_adjustments']);
            $this->assertSame(50.25, $collection['adjustment_total']);
            $this->assertSame(['Bank Bonus' => 75.25, 'Bank Fee' => 25.00], collect($collection['adjustments_detail'])->pluck('amount', 'label')->all());
        }
        $this->assertSame(2500.75, $collections[$card->id]['expected_bank_amount']);
        $this->assertSame(0.00, $collections[$card->id]['adjustment_total']);
        $this->assertSame([], $collections[$card->id]['adjustments_detail']);

        $this->assertLessThanOrEqual(145, $emptyQueryCount, "Empty overview executed {$emptyQueryCount} queries.");
        $this->assertLessThanOrEqual(160, $populatedQueryCount, "Populated overview executed {$populatedQueryCount} queries.");
        $this->assertLessThanOrEqual(15, $populatedQueryCount - $emptyQueryCount, "Query growth from 0 to 41 rows: {$emptyQueryCount} to {$populatedQueryCount}.");
        $this->assertLessThanOrEqual(3, $populatedQueryCount - $singleQueryCount, "Query growth from 1 to 41 rows: {$singleQueryCount} to {$populatedQueryCount}.");
    }

    public function test_monthly_workspace_preserves_summaries_and_selected_day_navigation(): void
    {
        $month = '2026-08';

        // Day 1: 2026-08-10 (Paytm ₹10,000 unapproved -> Pending Acceptance)
        $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => '2026-08-10',
            'entry_type_code' => $this->paytmType->code,
            'amount' => 10000.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);

        // Day 2: 2026-08-11 (Card ₹15,000 approved -> Pending Verification)
        $txCard = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => '2026-08-11',
            'entry_type_code' => $this->cardType->code,
            'amount' => 15000.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($txCard['transaction'], $this->admin->id);

        // Day 3: 2026-08-12 (Paytm ₹20,000 verified -> Company Received)
        $txPaytm = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => '2026-08-12',
            'entry_type_code' => $this->paytmType->code,
            'amount' => 20000.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $this->dailyLedgerService->approveEntry($txPaytm['transaction'], $this->admin->id);
        $stmtPaytm = CompanyAccountStatementEntry::where('source_id', $txPaytm['transaction']->id)->firstOrFail();
        $this->reconciliationService->verifyPendingShopCollection($stmtPaytm, $this->admin->id);

        // 1. Visit Monthly Shop Page (no date parameter)
        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'month' => $month,
        ]));

        $response->assertOk()
            ->assertViewIs('admin.cashbook.shops.overview')
            ->assertSee('Shop Summary')
            ->assertSee('August 2026')
            ->assertSee('Configured Period Values')
            ->assertSee('₹45,000.00')
            ->assertSee('₹20,000.00')
            ->assertSee('Apply Day');
        $this->assertSame('month', $response->viewData('periodMode'));
        $this->assertSame('2026-08-01', $response->viewData('periodStart'));
        $this->assertSame('2026-08-31', $response->viewData('periodEnd'));
        $monthly = $response->viewData('monthlyData');
        $this->assertSame(45000.0, $monthly['summary']['total_collections']);
        $this->assertSame(20000.0, $monthly['summary']['company_received']);
        $this->assertSame(10000.0, $monthly['summary']['pending_acceptance']);
        $this->assertSame(15000.0, $monthly['summary']['pending_verification']);
        $this->assertSame(['2026-08-12', '2026-08-11', '2026-08-10'], array_column($monthly['days'], 'business_date'));

        $dayResponse = $this->actingAs($this->admin)->get(route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'month' => $month,
            'period_mode' => 'day',
            'date' => '2026-08-12',
        ]));
        $dayResponse->assertOk()
            ->assertSee('Current Position')
            ->assertSee('12 Aug 2026')
            ->assertSee('₹20,000.00');
        $this->assertSame('day', $dayResponse->viewData('periodMode'));
        $this->assertSame('2026-08-12', $dayResponse->viewData('periodStart'));
        $this->assertSame('2026-08-12', $dayResponse->viewData('periodEnd'));
        $this->assertSame(20000.0, $dayResponse->viewData('dailySettlement')['company_receipt_status']['verified_received']);
    }

    public function test_operations_preserve_exact_collection_entries_and_mapping_data(): void
    {
        $businessDate = '2026-08-11';

        $cpType = LedgerEntryType::firstOrCreate(
            ['code' => 'income_cp'],
            ['name' => 'CP', 'category' => 'income', 'is_active' => true]
        );
        $salaryType = LedgerEntryType::firstOrCreate(
            ['code' => 'salary_2'],
            ['name' => 'Salary', 'category' => 'income', 'is_active' => true]
        );

        // Map Paytm to Kotak Bank, leave others unmapped (Destination account not configured)
        ShopLedgerEntrySetting::updateOrCreate(
            ['shop_id' => $this->sana->id, 'entry_type_id' => $this->paytmType->id],
            ['company_account_id' => $this->kotakBank->id, 'is_active' => true, 'effective_from' => '2026-01-01']
        );

        // Create the 5 collection transactions matching reproduction scenario:
        // Paytm ₹26,296, Card ₹7,636, Cash ₹4,300, CP ₹600, Salary ₹350
        $txPaytm = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->paytmType->code,
            'amount' => 26296.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txCard = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cardType->code,
            'amount' => 7636.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txCash = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cashSalesType->code,
            'amount' => 4300.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txCp = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $cpType->code,
            'amount' => 600.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txSalary = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $salaryType->code,
            'amount' => 350.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.shop.overview', [
            'shop' => $this->sanaProfile->slug,
            'date' => $businessDate,
        ]));

        $response->assertOk()
            ->assertSee('Operations')
            ->assertSee('Open Payments')
            ->assertSee('Payments &amp; Allocation', false)
            ->assertSee(route('admin.cashbook.shop.history.payments', ['shop' => $this->sanaProfile->slug, 'month' => '2026-08']));
        $collections = collect($response->viewData('dailySettlement')['collections'])->keyBy('id');
        $this->assertCount(5, $collections);
        foreach ([[$txPaytm, 26296.0], [$txCard, 7636.0], [$txCash, 4300.0], [$txCp, 600.0], [$txSalary, 350.0]] as [$entry, $amount]) {
            $collection = $collections[$entry['transaction']->id];
            $this->assertSame($amount, $collection['amount']);
            $this->assertTrue($collection['can_accept']);
            $this->assertFalse($collection['can_verify']);
            $this->assertFalse($collection['is_received']);
        }
        $this->assertSame('Kotak Bank', $collections[$txPaytm['transaction']->id]['destination_account_name']);
        $this->assertSame($this->kotakBank->id, $collections[$txPaytm['transaction']->id]['destination_account_id']);
        $this->assertSame('Destination account not configured', $collections[$txCp['transaction']->id]['verification_block_reason']);
        $this->assertSame('Destination account not configured', $collections[$txSalary['transaction']->id]['verification_block_reason']);
        $this->assertSame(39182.0, $collections->sum('amount'));
        $this->assertSame(38582.0, $response->viewData('dailySettlement')['gross_sales']);
    }

    public function test_accept_selected_day_entries_submits_only_chosen_ids_and_updates_status(): void
    {
        $businessDate = '2026-08-11';

        // Map Paytm to Kotak Bank
        ShopLedgerEntrySetting::updateOrCreate(
            ['shop_id' => $this->sana->id, 'entry_type_id' => $this->paytmType->id],
            ['company_account_id' => $this->kotakBank->id, 'is_active' => true, 'effective_from' => '2026-01-01']
        );

        $txPaytm = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->paytmType->code,
            'amount' => 26296.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txCard = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cardType->code,
            'amount' => 7636.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);
        $txCash = $this->dailyLedgerService->recordEntry([
            'shop_id' => $this->sana->id,
            'business_date' => $businessDate,
            'entry_type_code' => $this->cashSalesType->code,
            'amount' => 4300.00,
            'funding_source' => 'none',
            'entered_by' => $this->admin->id,
        ]);

        // Submit bulk acceptance for Paytm and Card only (IDs: txPaytm and txCard)
        $response = $this->actingAs($this->admin)->post(route('admin.cashbook.shop.day.accept-selected', $this->sanaProfile->slug), [
            'business_date' => $businessDate,
            'transaction_ids' => [
                $txPaytm['transaction']->id,
                $txCard['transaction']->id,
            ],
        ]);

        $response->assertRedirect(route('admin.cashbook.shop.show', [
            'shop' => $this->sanaProfile->slug,
            'date' => $businessDate,
        ]));
        $response->assertSessionHas('success');

        // Check Paytm and Card are approved
        $this->assertSame('approved', $txPaytm['transaction']->fresh()->status);
        $this->assertSame('approved', $txCard['transaction']->fresh()->status);

        // Cash was NOT selected -> must remain 'posted'
        $this->assertSame('posted', $txCash['transaction']->fresh()->status);
    }
}
