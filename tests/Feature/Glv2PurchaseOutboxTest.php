<?php

namespace Tests\Feature;

use App\Services\Purchasing\Glv2PurchaseDelivery;
use App\Services\Purchasing\Glv2PurchaseOutbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class Glv2PurchaseOutboxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['glv2_purchases.sync' => true, 'glv2_purchases.token' => str_repeat('t', 64)]);
        Http::preventStrayRequests();
    }

    public function test_timeout_retries_the_same_source_and_revision_then_recovers(): void
    {
        $source = $this->enqueue();
        Http::fake([Glv2PurchaseDelivery::URL => Http::sequence()->pushFailedConnection()->push([
            'source' => $source, 'revision' => 1, 'rolled_back' => true, 'balanced' => true, 'invoice_totals_match' => true, 'legacy_payment_matches' => true,
        ])]);

        $this->artisan('glv2:purchases-sync')->assertSuccessful();
        $this->assertDatabaseHas('glv2_purchase_outbox', ['source_uuid' => $source, 'status' => 'pending', 'attempts' => 1, 'result' => 'v2_unreachable']);
        $this->artisan('glv2:purchases-sync')->assertSuccessful();
        $this->travel(31)->seconds();
        $this->artisan('glv2:purchases-sync')->assertSuccessful();
        $this->assertDatabaseHas('glv2_purchase_outbox', ['source_uuid' => $source, 'status' => 'verified', 'attempts' => 2, 'result' => 'matched']);
        $this->artisan('glv2:purchases-sync')->assertSuccessful();

        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertInstanceOf(Request::class, $request);
            $this->assertSame($source, $request['source']);
            $this->assertSame(1, $request['revision']);
            $this->assertNull($request['previous']);
            $this->assertSame('25.00', $request['current']['net']);
        }
    }

    public function test_missing_mapping_is_recoverable_and_disabling_sync_preserves_the_event(): void
    {
        $source = $this->enqueue();
        Http::fake([Glv2PurchaseDelivery::URL => Http::sequence()->pushStatus(409)->push([
            'source' => $source, 'revision' => 1, 'rolled_back' => true, 'balanced' => true, 'invoice_totals_match' => true, 'legacy_payment_matches' => false,
        ])]);

        $this->artisan('glv2:purchases-sync')->assertSuccessful();
        $event = Glv2PurchaseOutbox::query()->sole();
        $this->assertSame('failed', $event->status);
        $this->assertSame('v2_rejected_409', $event->result);

        config(['glv2_purchases.sync' => false]);
        $this->artisan('glv2:purchases-sync', ['--retry' => $event->id])->assertSuccessful();
        Http::assertSentCount(1);

        config(['glv2_purchases.sync' => true]);
        $this->artisan('glv2:purchases-sync', ['--retry' => $event->id])->assertSuccessful();
        $this->assertDatabaseHas('glv2_purchase_outbox', ['id' => $event->id, 'status' => 'verified', 'result' => 'legacy_payment_difference']);
    }

    private function enqueue(): string
    {
        $source = (string) Str::uuid();
        Glv2PurchaseOutbox::query()->insert([
            'source_uuid' => $source, 'revision' => 1, 'snapshot' => Crypt::encryptString('{"net":"25.00"}'),
            'available_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $source;
    }
}
