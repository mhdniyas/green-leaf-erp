<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Shop;
use App\Models\TrayLedgerEntry;
use App\Models\TrayMovement;
use App\Models\TrayType;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminTrayAssetTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Shop $shop1;

    private Shop $shop2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->shop1 = Shop::factory()->create(['name' => 'Casio']);
        $this->shop2 = Shop::factory()->create(['name' => 'Grandcity']);
    }

    public function test_can_view_tray_assets_index_and_calculations(): void
    {
        $trayA = TrayType::create(['name' => 'Small Tray', 'total_owned' => 100, 'is_active' => true]);
        $trayB = TrayType::create(['name' => 'Large Tray', 'total_owned' => 50, 'is_active' => true]);

        // Shop 1: Sent 20, Returned 5 (Held 15)
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-09-21',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 20,
            'returned_qty' => 5,
        ]);

        // Shop 2: Sent 15, Returned 8 (Held 7)
        TrayMovement::create([
            'shop_id' => $this->shop2->id,
            'date' => '2026-09-21',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 15,
            'returned_qty' => 8,
        ]);

        // Total With Shops for Tray A = 15 + 7 = 22
        // In Warehouse for Tray A = 100 - 22 = 78

        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.assets.trays.index'));
        $response->assertStatus(200)
            ->assertSee('Small Tray')
            ->assertSee('100') // total owned
            ->assertSee('22')  // with shops
            ->assertSee('78'); // in warehouse
    }

    public function test_can_store_and_update_tray_type(): void
    {
        $response = $this->actingAs($this->admin)->post(route('admin.cashbook.assets.trays.store'), [
            'name' => 'Medium Blue Tray',
            'total_owned' => 80,
            'is_active' => 1,
        ]);

        $response->assertRedirect(route('admin.cashbook.assets.trays.index'));
        $this->assertDatabaseHas('tray_types', [
            'name' => 'Medium Blue Tray',
            'total_owned' => 80,
            'is_active' => true,
        ]);

        $tray = TrayType::where('name', 'Medium Blue Tray')->first();

        // Update
        $updateResponse = $this->actingAs($this->admin)->put(route('admin.cashbook.assets.trays.update', $tray->id), [
            'name' => 'Medium Red Tray',
            'total_owned' => 85,
            'is_active' => 1,
        ]);

        $updateResponse->assertRedirect(route('admin.cashbook.assets.trays.index'));
        $this->assertDatabaseHas('tray_types', [
            'id' => $tray->id,
            'name' => 'Medium Red Tray',
            'total_owned' => 85,
        ]);
    }

    public function test_admin_can_edit_shop_daily_tray_data_and_recalculates_net(): void
    {
        $trayA = TrayType::create(['name' => 'Small', 'total_owned' => 100]);

        // Create initial movement (sent 10, returned 3)
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-09-21',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 10,
            'returned_qty' => 3,
        ]);

        // Edit via Admin Shop Date Edit
        $response = $this->actingAs($this->admin)->put(route('admin.cashbook.assets.trays.shop-date.update', [
            'shop' => $this->shop1->id,
            'date' => '2026-09-21',
        ]), [
            'trays' => [
                [
                    'tray_type_id' => $trayA->id,
                    'sent_qty' => 12,
                    'returned_qty' => 4,
                ],
            ],
        ]);

        $response->assertRedirect(route('admin.cashbook.assets.trays.index'));

        $this->assertDatabaseHas('tray_movements', [
            'shop_id' => $this->shop1->id,
            'date' => '2026-09-21',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 12,
            'returned_qty' => 4,
        ]);
    }

    public function test_phase2_shop_cards_handle_zero_rows_inactive_types_and_negative_discrepancy(): void
    {
        $activeTray = TrayType::create(['name' => 'BANANA', 'total_owned' => 0, 'is_active' => true]);
        $inactiveWithBal = TrayType::create(['name' => 'OLD CRATE', 'total_owned' => 0, 'is_active' => false]);
        $inactiveZero = TrayType::create(['name' => 'DEAD CRATE', 'total_owned' => 0, 'is_active' => false]);

        $inactiveShopWithBal = Shop::factory()->create(['name' => 'Closed Shop With Bal', 'status' => 'inactive']);
        $inactiveShopZero = Shop::factory()->create(['name' => 'Closed Shop Zero', 'status' => 'inactive']);

        // Shop 1: actual movement on 2026-10-10 (BANANA 10 OUT, 2 RET) + OLD CRATE 3 OUT
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-10',
            'tray_type_id' => $activeTray->id,
            'sent_qty' => 10,
            'returned_qty' => 2,
        ]);
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-10',
            'tray_type_id' => $inactiveWithBal->id,
            'sent_qty' => 3,
            'returned_qty' => 0,
        ]);
        // Newer 0/0 row on 2026-10-20 must NOT override last_movement_date
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-20',
            'tray_type_id' => $activeTray->id,
            'sent_qty' => 0,
            'returned_qty' => 0,
        ]);

        // Shop 2: negative discrepancy (sent 2, returned 5 => -3)
        TrayMovement::create([
            'shop_id' => $this->shop2->id,
            'date' => '2026-10-12',
            'tray_type_id' => $activeTray->id,
            'sent_qty' => 2,
            'returned_qty' => 5,
        ]);

        // Inactive shop with outstanding balance => must be included
        TrayMovement::create([
            'shop_id' => $inactiveShopWithBal->id,
            'date' => '2026-10-05',
            'tray_type_id' => $activeTray->id,
            'sent_qty' => 4,
            'returned_qty' => 0,
        ]);

        // Inactive shop with 0/0 => must be excluded
        TrayMovement::create([
            'shop_id' => $inactiveShopZero->id,
            'date' => '2026-10-05',
            'tray_type_id' => $inactiveZero->id,
            'sent_qty' => 0,
            'returned_qty' => 0,
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.cashbook.assets.trays.index'));
        $response->assertStatus(200)
            ->assertSee('Not Configured')
            ->assertSee('Closed Shop With Bal')
            ->assertDontSee('Closed Shop Zero');

        $shopCards = $response->viewData('shopCards')->keyBy('shop_id');

        $s1 = $shopCards->get($this->shop1->id);
        $this->assertSame(11, $s1['total_holding']); // (10-2) + 3
        $this->assertSame('2026-10-10', $s1['last_movement_date']); // 2026-10-20 0/0 ignored
        $this->assertCount(2, $s1['last_movement_items']);
        $this->assertCount(2, $s1['breakdown']); // BANANA + OLD CRATE (inactive with balance)

        $s2 = $shopCards->get($this->shop2->id);
        $this->assertSame(-3, $s2['total_holding']); // NOT clamped to 0
        $this->assertTrue($s2['has_discrepancy']);
    }

    public function test_phase2_shop_history_filters_zero_rows_and_reconciles_running_holding(): void
    {
        $trayA = TrayType::create(['name' => 'CRATE', 'total_owned' => 100, 'is_active' => true]);

        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-01',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 10,
            'returned_qty' => 0,
        ]);
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-02',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 0,
            'returned_qty' => 0,
        ]);
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-10-03',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 5,
            'returned_qty' => 3,
        ]);

        $res = $this->actingAs($this->admin)->getJson(route('admin.cashbook.assets.trays.shop-history', $this->shop1->id));
        $res->assertStatus(200)
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.date', '2026-10-01')
            ->assertJsonPath('items.0.running_holding', 10)
            ->assertJsonPath('items.1.date', '2026-10-03')
            ->assertJsonPath('items.1.running_holding', 12)
            ->assertJsonPath('pagination.total', 2);
    }

    public function test_phase2_requires_cashbook_inventory_view_permission(): void
    {
        $unprivileged = User::factory()->create();

        $webRes = $this->actingAs($unprivileged)
            ->get(route('admin.cashbook.assets.trays.index'));
        $this->assertContains($webRes->getStatusCode(), [302, 403]);

        $this->actingAs($unprivileged)
            ->getJson(route('admin.cashbook.assets.trays.shop-history', $this->shop1->id))
            ->assertStatus(403);

        $this->actingAs($unprivileged)
            ->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [])
            ->assertStatus(403);

        $this->actingAs($unprivileged)
            ->postJson(route('admin.cashbook.assets.trays.shop-adjust', $this->shop1->id), [])
            ->assertStatus(403);

        $shopPdfRes = $this->actingAs($unprivileged)
            ->get(route('admin.cashbook.assets.trays.shop-pdf', $this->shop1->id));
        $this->assertContains($shopPdfRes->getStatusCode(), [302, 403]);

        $completePdfRes = $this->actingAs($unprivileged)
            ->get(route('admin.cashbook.assets.trays.pdf'));
        $this->assertContains($completePdfRes->getStatusCode(), [302, 403]);
    }

    public function test_phase3_receive_trays_single_multiple_same_day_full_over_return_and_idempotency(): void
    {
        $trayA = TrayType::create(['name' => 'BANANA', 'total_owned' => 100, 'is_active' => true]);
        $trayB = TrayType::create(['name' => 'OLD CRATE', 'total_owned' => 50, 'is_active' => false]);

        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-20',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 10,
            'returned_qty' => 0,
        ]);
        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-20',
            'tray_type_id' => $trayB->id,
            'sent_qty' => 4,
            'returned_qty' => 0,
        ]);

        // 1. Single tray-type partial return
        $r1 = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'remarks' => 'Morning van',
            'idempotency_key' => 'idem-r1',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'quantity' => 3],
                ['tray_type_id' => $trayB->id, 'quantity' => 0],
            ],
        ]);
        $r1->assertStatus(200)
            ->assertJsonPath('duplicate', false)
            ->assertJsonPath('shop_card.total_holding', 11)
            ->assertJsonPath('shop_card.total_returned', 3);

        // 2. Duplicate submission prevented via idempotency_key
        $rDup = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'remarks' => 'Morning van',
            'idempotency_key' => 'idem-r1',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'quantity' => 3],
            ],
        ]);
        $rDup->assertStatus(200)->assertJsonPath('duplicate', true);
        // Wait - let's verify same-day multiple returns for multiple tray types (BANANA + inactive OLD CRATE)
        $r2 = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'remarks' => 'Afternoon van',
            'idempotency_key' => 'idem-r2',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'quantity' => 4],
                ['tray_type_id' => $trayB->id, 'quantity' => 4], // Full return of inactive tray type
            ],
        ]);
        $r2->assertStatus(200)
            ->assertJsonPath('shop_card.total_holding', 3)
            ->assertJsonPath('shop_card.total_returned', 11);

        // 3. Over-return rejection (remaining BANANA is 3; requesting 5 must fail)
        $rOver = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'quantity' => 5],
            ],
        ]);
        $rOver->assertStatus(422);

        // 4. Existing API return validation respects admin returns (remaining is 3; API return of 4 must fail)
        $apiOver = $this->actingAs($this->admin)->postJson('/api/v1/trays/return', [
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-28',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'quantity' => 4],
            ],
        ]);
        $apiOver->assertStatus(422);

        // 5. Existing API balance endpoint matches authoritative holding (3)
        $apiBal = $this->actingAs($this->admin)->getJson('/api/v1/trays/balance?shop_id='.$this->shop1->id);
        $apiBal->assertStatus(200)->assertJsonPath('total_held', 3);

        // 6. Original Loadout sent_qty in tray_movements was NEVER overwritten
        $this->assertDatabaseHas('tray_movements', [
            'shop_id' => $this->shop1->id,
            'tray_type_id' => $trayA->id,
            'sent_qty' => 10,
        ]);
    }

    public function test_phase3_edit_balance_audit_trail_reversal_and_pdfs(): void
    {
        $trayA = TrayType::create(['name' => 'CRATE', 'total_owned' => 100, 'is_active' => true]);

        TrayMovement::create([
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-20',
            'tray_type_id' => $trayA->id,
            'sent_qty' => 20,
            'returned_qty' => 0,
        ]);

        // Negative physical adjustment (20 -> 12 => -8)
        $adjNeg = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-adjust', $this->shop1->id), [
            'effective_date' => '2026-11-28',
            'reason' => 'Physical count verified',
            'confirm' => 1,
            'idempotency_key' => 'adj-1',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'actual_holding' => 12],
            ],
        ]);
        $adjNeg->assertStatus(200)
            ->assertJsonPath('shop_card.total_holding', 12)
            ->assertJsonPath('shop_card.total_adjustments', -8)
            ->assertJsonPath('shop_card.is_verified', true);

        // Duplicate adjustment prevented
        $adjDup = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-adjust', $this->shop1->id), [
            'effective_date' => '2026-11-28',
            'reason' => 'Physical count verified',
            'confirm' => 1,
            'idempotency_key' => 'adj-1',
            'trays' => [
                ['tray_type_id' => $trayA->id, 'actual_holding' => 12],
            ],
        ]);
        $adjDup->assertStatus(200)->assertJsonPath('duplicate', true);

        $this->assertDatabaseHas('tray_ledger_entries', [
            'shop_id' => $this->shop1->id,
            'tray_type_id' => $trayA->id,
            'entry_type' => 'balance_adjustment',
            'previous_balance' => 20,
            'new_balance' => 12,
            'adjustment_qty' => -8,
            'reason' => 'Physical count verified',
            'created_by' => $this->admin->id,
        ]);

        // Positive physical adjustment (12 -> 15 => +3)
        $adjPos = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-adjust', $this->shop1->id), [
            'effective_date' => '2026-11-28',
            'reason' => 'Found 3 extra crates',
            'confirm' => 1,
            'trays' => [
                ['tray_type_id' => $trayA->id, 'actual_holding' => 15],
            ],
        ]);
        $adjPos->assertStatus(200)->assertJsonPath('shop_card.total_holding', 15);

        // Reverse the +3 entry -> holding returns to 12
        $entryId = TrayLedgerEntry::where('adjustment_qty', 3)->value('id');
        $rev = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.ledger-reverse', $entryId), [
            'reason' => 'Counted twice',
        ]);
        $rev->assertStatus(200)->assertJsonPath('shop_card.total_holding', 12);

        // Double reversal rejected
        $rev2 = $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.ledger-reverse', $entryId), [
            'reason' => 'Retry reversal',
        ]);
        $rev2->assertStatus(422);

        // Combined history final running holding reconciles with 12
        $hist = $this->actingAs($this->admin)->getJson(route('admin.cashbook.assets.trays.shop-history', $this->shop1->id));
        $hist->assertStatus(200)->assertJsonPath('final_running_holding', 12);

        // Individual shop PDF
        $shopPdf = $this->actingAs($this->admin)->get(route('admin.cashbook.assets.trays.shop-pdf', $this->shop1->id));
        $shopPdf->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');

        // Complete PDF
        $completePdf = $this->actingAs($this->admin)->get(route('admin.cashbook.assets.trays.pdf', ['scope' => 'holding']));
        $completePdf->assertStatus(200)
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_release_gate_idempotency_mismatch_legacy_edit_validation_and_combined_api_admin_flow(): void
    {
        $trayA = TrayType::create(['name' => 'BANANA', 'total_owned' => 100, 'is_active' => true]);

        // Initial Loadout on 2026-11-20: 15 OUT
        $this->actingAs($this->admin)->postJson('/api/v1/trays/loadout', [
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-20',
            'trays' => [['tray_type_id' => $trayA->id, 'quantity' => 15]],
        ])->assertStatus(200);

        // API return on 2026-11-28: 4 returned (holding = 11)
        $this->actingAs($this->admin)->postJson('/api/v1/trays/return', [
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-28',
            'trays' => [['tray_type_id' => $trayA->id, 'quantity' => 4]],
        ])->assertStatus(200);

        // Admin return on same date 2026-11-28: 3 returned (holding = 8)
        $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'idempotency_key' => 'rg-key-1',
            'trays' => [['tray_type_id' => $trayA->id, 'quantity' => 3]],
        ])->assertStatus(200)->assertJsonPath('shop_card.total_holding', 8);

        // Mismatched payload with same idempotency_key must be rejected (422)
        $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-receive', $this->shop1->id), [
            'return_date' => '2026-11-28',
            'idempotency_key' => 'rg-key-1',
            'trays' => [['tray_type_id' => $trayA->id, 'quantity' => 2]],
        ])->assertStatus(422);

        // Backdated adjustment on 2026-11-18: +2 (8 -> 10)
        $this->actingAs($this->admin)->postJson(route('admin.cashbook.assets.trays.shop-adjust', $this->shop1->id), [
            'effective_date' => '2026-11-18',
            'reason' => 'Opening balance',
            'confirm' => 1,
            'trays' => [['tray_type_id' => $trayA->id, 'actual_holding' => 10]],
        ])->assertStatus(200)->assertJsonPath('shop_card.total_holding', 10);

        // Later Loadout update on 2026-11-20: 15 -> 18 (+3) => holding must be 13
        $this->actingAs($this->admin)->postJson('/api/v1/trays/loadout', [
            'shop_id' => $this->shop1->id,
            'date' => '2026-11-20',
            'trays' => [['tray_type_id' => $trayA->id, 'quantity' => 18]],
        ])->assertStatus(200);

        $this->actingAs($this->admin)
            ->getJson('/api/v1/trays/balance?shop_id='.$this->shop1->id)
            ->assertStatus(200)
            ->assertJsonPath('total_held', 13);

        // Legacy Edit Day over-return must be rejected
        $this->actingAs($this->admin)->put(route('admin.cashbook.assets.trays.shop-date.update', [
            'shop' => $this->shop1->id,
            'date' => '2026-11-28',
        ]), [
            'trays' => [
                ['tray_type_id' => $trayA->id, 'sent_qty' => 0, 'returned_qty' => 99],
            ],
        ])->assertSessionHasErrors('trays');
    }
}
