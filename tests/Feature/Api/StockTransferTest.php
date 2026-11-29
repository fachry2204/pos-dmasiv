<?php

namespace Tests\Feature\Api;

use App\Models\Event;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class StockTransferTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Location $store;
    private Location $eventLocation;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Transfer Test', 'email' => 'owner-transfer@pos-dmasiv.test', 'password' => 'Strong-Test-Password-2026!']);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
        $this->store = Location::query()->create(['code' => 'TOKO-TRF-TEST', 'name' => 'Toko Utama Test', 'type' => 'main_store', 'is_active' => true]);
        $this->eventLocation = Location::query()->create(['code' => 'EVT-TRF-TEST', 'name' => 'Lokasi Event Test', 'type' => 'event', 'is_active' => true]);
        Event::query()->create(['location_id' => $this->eventLocation->id, 'event_code' => 'EVENT-TRF-TEST', 'name' => 'Event Transfer Test', 'venue' => 'Jakarta', 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(), 'status' => 'prepared', 'manager_id' => $this->owner->id]);
        $this->product = Product::query()->create(['sku' => 'SKU-TRF-TEST', 'name' => 'Produk Transfer', 'unit' => 'pcs', 'cost_price' => 4000, 'selling_price' => 9000, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 12, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_event_transfer_only_adds_destination_stock_after_receipt_confirmation(): void
    {
        $payload = $this->transferPayload('TRF-TEST-IDEMPOTENT-001', 5);
        $dispatch = $this->postJson('/api/transfers', $payload)->assertCreated()->assertJsonPath('status', 'shipped');
        $transferId = $dispatch->json('id');
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 7]);
        $this->assertDatabaseMissing('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->eventLocation->id, 'quantity' => 5]);
        $this->postJson('/api/transfers', $payload)->assertOk()->assertJsonPath('id', $transferId);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->postJson('/api/transfers/'.$transferId.'/receive')->assertOk()->assertJsonPath('status', 'received');
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->eventLocation->id, 'quantity' => 5]);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_transfer_idempotency_key_cannot_be_reused_for_a_different_quantity(): void
    {
        $this->postJson('/api/transfers', $this->transferPayload('TRF-TEST-IDEMPOTENT-002', 3))->assertCreated();
        $this->postJson('/api/transfers', $this->transferPayload('TRF-TEST-IDEMPOTENT-002', 4))->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertDatabaseCount('stock_transfers', 1);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 9]);
    }

    private function transferPayload(string $key, int $quantity): array
    {
        return [
            'idempotency_key' => $key, 'from_location_id' => $this->store->id, 'to_location_id' => $this->eventLocation->id,
            'notes' => 'Pengiriman stok untuk event test', 'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
        ];
    }
}
