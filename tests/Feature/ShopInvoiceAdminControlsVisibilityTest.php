<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\Cashbook\LedgerEntryType;
use App\Models\DailyPriceApproval;
use App\Models\Product;
use App\Models\Shop;
use App\Models\ShopDailyProductPrice;
use App\Models\ShopInvoice;
use App\Models\ShopInvoiceItem;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Models\ShopPriceGroup;
use App\Models\User;
use App\Services\ShopInvoices\ShopCreditNoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShopInvoiceAdminControlsVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::findOrCreate('admin');
        $adminRole->givePermissionTo([
            Permission::findOrCreate('purchasing.order.view'),
            Permission::findOrCreate('accounting.dashboard.view'),
        ]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    public function test_selected_day_invoice_is_visible_with_review_bill_action(): void
    {
        $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02');

        $this->actingAs($this->admin)
            ->get('/purchasing/shop-invoices?date=2026-08-02')
            ->assertOk()
            ->assertSee('SINV-20260802-DS_QUICK_MART')
            ->assertSee('Review Bill');
    }

    public function test_unsubmitted_invoice_preserves_delivery_review_and_hides_billing_edits(): void
    {
        $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02', shopSubmitted: false);

        $this->actingAs($this->admin)
            ->get('/purchasing/shop-invoices/SINV-20260802-DS_QUICK_MART')
            ->assertOk()
            ->assertSee('Shop Bill')
            ->assertSee('Product')
            ->assertSee('Qty')
            ->assertSee('Price')
            ->assertSee('Amount')
            ->assertSee('Subtotal')
            ->assertSee('Discount')
            ->assertSee('Final Total')
            ->assertSee('Original Qty')
            ->assertSee('Final Qty')
            ->assertSee('Final Price / Special Price')
            ->assertDontSee('data-discount-modal>', false)
            ->assertDontSee('Edit Discount')
            ->assertSee('Original Billing Protected')
            ->assertSee('Add Credit Note')
            ->assertSeeText('Notes & Changes')
            ->assertSee('Shop not submitted')
            ->assertSee('Finalize Invoice')
            ->assertSee('approved_delivered_qty', false)
            ->assertDontSee('Total discount amount')
            ->assertDontSee('Shop Payment Requests')
            ->assertDontSee('Adjustment History');
    }

    public function test_finalized_invoice_hides_billing_edits_and_offers_credit_note_action(): void
    {
        $this->shopInvoice(
            'SINV-20260802-DS_QUICK_MART',
            '2026-08-02',
            finalized: true,
            shopSubmitted: true,
        );

        $this->actingAs($this->admin)
            ->get('/purchasing/shop-invoices/SINV-20260802-DS_QUICK_MART')
            ->assertOk()
            ->assertSee('FINALIZED')
            ->assertDontSee('Edit Discount')
            ->assertDontSee('Finalize Invoice')
            ->assertDontSee('Reopen for Editing')
            ->assertSee('Original Billing Protected')
            ->assertSee('Add Credit Note');
    }

    public function test_finalized_invoice_detail_shows_finalized_bill_metadata(): void
    {
        $invoice = $this->shopInvoice(
            'SINV-20260802-DS_QUICK_MART',
            '2026-08-02',
            finalized: true,
            shopSubmitted: true,
        );

        $this->actingAs($this->admin)
            ->get("/purchasing/shop-invoices/{$invoice->invoice_number}")
            ->assertOk()
            ->assertSee('FINALIZED BILL')
            ->assertSee('Finalized By')
            ->assertSee($this->admin->name)
            ->assertSee('Finalized At')
            ->assertSee($invoice->fresh()->finalized_at->format('d M Y, h:i A'))
            ->assertSee('Final Amount')
            ->assertSee('Rs. 425.00');
    }

    public function test_list_finalized_summary_is_date_scoped_and_excludes_pending(): void
    {
        $this->shopInvoice('SINV-20260802-FINAL-1', '2026-08-02', finalized: true, shopSubmitted: true);
        $this->shopInvoice('SINV-20260802-FINAL-2', '2026-08-02', finalized: true, shopSubmitted: true);
        $this->shopInvoice('SINV-20260802-PENDING', '2026-08-02');
        $this->shopInvoice('SINV-20260803-FINAL', '2026-08-03', finalized: true, shopSubmitted: true);

        $this->actingAs($this->admin)
            ->get('/purchasing/shop-invoices?date=2026-08-02')
            ->assertOk()
            ->assertSee('Total Bills')
            ->assertSee('Pending / Review')
            ->assertSee('Finalized Bills')
            ->assertSee('Total Finalized Amount')
            ->assertSeeInOrder(['Total Bills', '3'])
            ->assertSeeInOrder(['Pending / Review', '1'])
            ->assertSeeInOrder(['Finalized Bills', '2'])
            ->assertSeeInOrder(['Total Finalized Amount', 'Rs. 850.00'])
            ->assertSee('SINV-20260802-FINAL-1')
            ->assertSee('FINALIZED')
            ->assertSee('View Bill')
            ->assertSee('SINV-20260802-PENDING')
            ->assertSee('Review Bill')
            ->assertDontSee('SINV-20260803-FINAL');
    }

    public function test_bill_detail_renders_all_items_and_mobile_modal_markup(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02', productNames: ['Tomato', 'Onion']);

        $this->actingAs($this->admin)
            ->get("/purchasing/shop-invoices/{$invoice->invoice_number}")
            ->assertOk()
            ->assertSee('Tomato')
            ->assertSee('Onion')
            ->assertSee('items-end bg-slate-950/50 p-0 sm:items-center sm:p-4', false)
            ->assertSee('rounded-t-lg bg-white', false);
    }

    public function test_admin_invoice_price_edit_route_rejects_changes_to_protected_original(): void
    {
        BusinessSetting::query()->updateOrCreate(
            ['key' => 'allow_historical_invoice_repricing'],
            ['value' => 'true'],
        );

        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02');
        $item = $invoice->items()->firstOrFail();
        $before = $this->originalInvoiceSnapshot($invoice);

        $this->actingAs($this->admin)
            ->postJson(route('purchasing.bill-prices.invoice-prices.update', $invoice), [
                'prices' => [
                    [
                        'product_id' => $item->product_id,
                        'selling_price' => 30,
                        'price_unit' => 'kg',
                        'reason' => 'Invoice item price edit',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invoice');

        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));
    }

    public function test_admin_discount_route_rejects_changes_to_protected_original(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02');
        $before = $this->originalInvoiceSnapshot($invoice);

        $this->actingAs($this->admin)
            ->from(route('purchasing.shop-invoices.show', $invoice))
            ->patch(route('admin.accounting.shop-invoices.discount', $invoice), [
                'discount_total' => 25,
                'discount_note' => 'Manual discount.',
            ])
            ->assertRedirect(route('purchasing.shop-invoices.show', $invoice))
            ->assertSessionHasErrors('discount_total');

        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));
    }

    public function test_item_qty_and_price_edit_rejects_changes_without_rewriting_totals_or_history(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02');
        $item = $invoice->items()->firstOrFail();
        $before = $this->originalInvoiceSnapshot($invoice);

        $this->actingAs($this->admin)
            ->patchJson(route('purchasing.shop-invoices.items.update', [$invoice, $item]), [
                'final_qty' => 16,
                'final_price' => 30,
                'note' => 'Confirmed shortage with shop.',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('invoice');

        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));

        $this->actingAs($this->admin)
            ->get("/purchasing/shop-invoices/{$invoice->invoice_number}")
            ->assertOk()
            ->assertDontSee('Confirmed shortage with shop.')
            ->assertSee('Final Total')
            ->assertSee('Rs. 425.00');
    }

    public function test_approved_credit_note_adjusts_effective_balance_without_editing_original_discount(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02');
        $item = $invoice->items()->firstOrFail();
        $before = $this->originalInvoiceSnapshot($invoice);

        $service = app(ShopCreditNoteService::class);
        $draft = $service->createDraft($invoice, [
            'reason_type' => 'price_correction',
            'inventory_action' => 'none',
            'notes' => 'Approved billing correction.',
            'items' => [[
                'shop_invoice_item_id' => $item->id,
                'line_credit_amount' => 25,
            ]],
        ], $this->admin->id);
        $approved = $service->approve($draft, $this->admin);

        $this->assertTrue($approved->isApproved());
        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));
        $this->assertSame(425.0, (float) $invoice->fresh()->final_total);
        $this->assertSame(0.0, (float) $invoice->fresh()->discount_total);
        $this->assertSame(400.0, $invoice->fresh()->effectiveFinalTotal());
        $this->assertSame(400.0, $invoice->fresh()->effectiveBalanceAmount());

        $this->actingAs($this->admin)
            ->get("/purchasing/shop-invoices/{$invoice->invoice_number}")
            ->assertOk()
            ->assertSee($approved->credit_note_number)
            ->assertSee('Original Invoice Total')
            ->assertSee('Credit Adjustments')
            ->assertSee('Final Net Bill')
            ->assertSee('Rs. 400.00');
    }

    public function test_rejected_edits_preserve_historical_changes_and_unchanged_row_display(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02', productNames: ['Tomato', 'Onion']);
        $tomato = $invoice->items()->where('product_name', 'Tomato')->firstOrFail();

        foreach (['First historical edit.', 'Second historical edit.'] as $index => $note) {
            Activity::query()->create([
                'log_name' => 'shop_invoice',
                'description' => 'item_adjusted',
                'subject_type' => ShopInvoice::class,
                'subject_id' => $invoice->id,
                'causer_type' => User::class,
                'causer_id' => $this->admin->id,
                'event' => 'item_adjusted',
                'properties' => [
                    'source' => 'admin_item_adjustment',
                    'reason' => $note,
                    'before' => [
                        'item_id' => $tomato->id,
                        'product_id' => $tomato->product_id,
                        'product_name' => 'Tomato',
                        'qty' => 19 - $index,
                        'price' => 25,
                        'amount' => (19 - $index) * 25,
                    ],
                    'after' => [
                        'item_id' => $tomato->id,
                        'product_id' => $tomato->product_id,
                        'product_name' => 'Tomato',
                        'qty' => 18 - $index,
                        'price' => 25,
                        'amount' => (18 - $index) * 25,
                    ],
                ],
            ]);
        }

        $before = $this->originalInvoiceSnapshot($invoice);

        $this->actingAs($this->admin)
            ->patchJson(route('purchasing.shop-invoices.items.update', [$invoice, $tomato]), [
                'final_qty' => 15,
                'final_price' => 31,
                'note' => 'Rejected new edit.',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('invoice');

        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));

        $this->actingAs($this->admin)
            ->get("/purchasing/shop-invoices/{$invoice->invoice_number}")
            ->assertOk()
            ->assertSee('data-change-product="Tomato"', false)
            ->assertDontSee('data-change-product="Onion"', false)
            ->assertSee('First historical edit.')
            ->assertSee('Second historical edit.')
            ->assertDontSee('Rejected new edit.');
    }

    public function test_finalized_admin_item_edit_preserves_original_and_finalization_metadata(): void
    {
        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02', finalized: true, shopSubmitted: true);
        $item = $invoice->items()->firstOrFail();
        $before = $this->originalInvoiceSnapshot($invoice);

        $this->actingAs($this->admin)
            ->patchJson(route('purchasing.shop-invoices.items.update', [$invoice, $item]), [
                'final_qty' => 15,
                'final_price' => 30,
                'note' => 'Post-final admin correction.',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors('invoice');

        $this->assertSame($before, $this->originalInvoiceSnapshot($invoice));
    }

    public function test_admin_finalize_on_behalf_route_still_finalizes_invoice(): void
    {
        LedgerEntryType::query()->firstOrCreate(
            ['code' => 'purchase_bill'],
            ['name' => 'Purchase Bill', 'category' => 'expense', 'active' => true],
        );

        $invoice = $this->shopInvoice('SINV-20260802-DS_QUICK_MART', '2026-08-02', shopSubmitted: false);
        $orderItem = $invoice->order->items()->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('purchasing.shop-invoices.finalize-on-behalf', $invoice), [
                'approved_delivered_qty' => [
                    $orderItem->id => 17,
                ],
                'item_inventory_actions' => [
                    $orderItem->id => 'none',
                ],
                'item_review_notes' => [
                    $orderItem->id => 'Admin corrected.',
                ],
                'review_note' => 'Shop quantity confirmed manually.',
                'invoice_number' => $invoice->invoice_number,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull($invoice->fresh()->finalized_at);
    }

    private function originalInvoiceSnapshot(ShopInvoice $invoice): array
    {
        return [
            'invoice' => $invoice->fresh()->getAttributes(),
            'items' => $invoice->items()->orderBy('id')->get()->map->getAttributes()->all(),
            'order' => $invoice->order()->firstOrFail()->getAttributes(),
            'order_items' => $invoice->order->items()->orderBy('id')->get()->map->getAttributes()->all(),
            'daily_prices' => ShopDailyProductPrice::query()->where('shop_id', $invoice->shop_id)
                ->orderBy('id')->get()->map->getAttributes()->all(),
            'approved_prices' => DailyPriceApproval::query()->whereIn('product_id', $invoice->items()->pluck('product_id'))
                ->orderBy('id')->get()->map->getAttributes()->all(),
            'history' => Activity::query()->where('subject_type', ShopInvoice::class)->where('subject_id', $invoice->id)
                ->orderBy('id')->get()->map->getAttributes()->all(),
        ];
    }

    private function shopInvoice(
        string $invoiceNumber,
        string $businessDate,
        bool $finalized = false,
        bool $shopSubmitted = false,
        array $productNames = ['Tomato'],
    ): ShopInvoice {
        $priceGroup = ShopPriceGroup::query()->firstOrCreate(
            ['name' => 'A'],
            ['default_margin_percent' => 10, 'is_active' => true],
        );
        $shop = Shop::factory()->create([
            'code' => 'SHOP'.$invoiceNumber,
            'name' => 'DS Quick Mart',
            'shop_price_group_id' => $priceGroup->id,
        ]);
        $order = ShopOrder::factory()->approved()->create([
            'shop_id' => $shop->id,
            'business_date' => $businessDate,
            'delivery_status' => $finalized ? 'delivered' : 'in_transit',
            'delivery_review_status' => $finalized ? 'approved' : 'not_started',
            'shop_checked_at' => $shopSubmitted ? now() : null,
            'shop_checked_by' => $shopSubmitted ? $this->admin->id : null,
            'is_delivered' => $finalized,
            'delivered_at' => $finalized ? now() : null,
        ]);
        $invoice = ShopInvoice::factory()->create([
            'shop_id' => $shop->id,
            'shop_order_id' => $order->id,
            'invoice_number' => $invoiceNumber,
            'business_date' => $businessDate,
            'status' => $finalized ? 'payment_pending' : 'generated',
            'delivery_status' => $finalized ? 'received_full' : 'pending',
            'payment_status' => 'unpaid',
            'subtotal' => 425,
            'final_total' => 425,
            'balance_amount' => 425,
            'finalized_by' => $finalized ? $this->admin->id : null,
            'finalized_at' => $finalized ? now() : null,
        ]);

        foreach ($productNames as $index => $productName) {
            $product = Product::factory()->create([
                'name' => $productName,
                'unit' => 'kg',
            ]);
            DailyPriceApproval::query()->create([
                'product_id' => $product->id,
                'business_date' => $businessDate,
                'purchase_price' => 20,
                'price_unit' => 'kg',
                'price_a' => 25 + $index,
                'price_b' => 25 + $index,
                'price_c' => 25 + $index,
                'status' => 'approved',
                'approved_at' => now(),
            ]);
            $orderItem = ShopOrderItem::query()->create([
                'shop_order_id' => $order->id,
                'product_id' => $product->id,
                'product_grade' => 'A',
                'requested_qty' => 20,
                'approved_qty' => 18,
                'loaded_qty' => 17,
                'delivered_qty' => $finalized ? 16 : 17,
                'unit' => 'kg',
                'requested_unit' => 'kg',
                'requested_unit_label' => 'KG',
                'requested_unit_quantity' => 20,
                'requested_unit_conversion_to_base' => 1,
                'locked_price_group_id' => $priceGroup->id,
                'locked_selling_price' => 25 + $index,
                'locked_price_source' => 'manual',
                'unit_cost' => 20,
            ]);
            ShopInvoiceItem::factory()->create([
                'shop_invoice_id' => $invoice->id,
                'shop_order_item_id' => $orderItem->id,
                'product_id' => $product->id,
                'product_name' => $product->name,
                'unit' => 'kg',
                'price_unit' => 'kg',
                'approved_qty' => 17,
                'price_quantity' => 17,
                'delivered_qty' => $finalized ? 16 : 17,
                'delivered_price_quantity' => $finalized ? 16 : 17,
                'unit_price' => 25 + $index,
                'line_subtotal' => 425 + (17 * $index),
                'final_line_total' => $finalized ? 400 + (16 * $index) : 425 + (17 * $index),
            ]);
        }

        return $invoice;
    }
}
