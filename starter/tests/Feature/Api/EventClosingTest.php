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

final class EventClosingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Event $event;
    private Location $store;
    private Location $eventLocation;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->owner = User::query()->create([
            'name' => 'Owner Event Closing Test',
            'email' => 'owner-closing@pos-dmasiv.test',
            'password' => 'Strong-Test-Password-2026!',
        ]);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);

        $this->store = Location::query()->create([
            'code' => 'TOKO-CLOSE-TEST', 'name' => 'Toko Utama Closing Test',
            'type' => 'main_store', 'is_active' => true,
        ]);
        $this->eventLocation = Location::query()->create([
            'code' => 'EVT-CLOSE-TEST', 'name' => 'Lokasi Event Closing Test',
            'type' => 'event', 'is_active' => true,
        ]);
        $this->event = Event::query()->create([
            'location_id' => $this->eventLocation->id,
            'event_code' => 'EVENT-CLOSE-TEST',
            'name' => 'Event Closing Test',
            'venue' => 'Jakarta',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addHour(),
            'status' => 'active',
            'manager_id' => $this->owner->id,
        ]);
        $this->product = Product::query()->create([
            'sku' => 'SKU-CLOSE-TEST', 'name' => 'Produk Closing Test', 'unit' => 'pcs',
            'cost_price' => 4000, 'selling_price' => 9000, 'is_active' => true,
        ]);
        DB::table('stock_balances')->insert([
            'product_id' => $this->product->id,
            'location_id' => $this->eventLocation->id,
            'quantity' => 10,
            'reserved_quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_approved_event_closing_returns_sellable_stock_and_logs_damaged_and_missing_units(): void
    {
        $submit = $this->postJson('/api/events/'.$this->event->id.'/closing', [
            'notes' => 'Penutupan event dan pemeriksaan fisik.',
            'items' => [[
                'product_id' => $this->product->id,
                'counted_quantity' => 8,
                'return_quantity' => 6,
                'damaged_quantity' => 2,
                'notes' => 'Dua unit rusak dan dua unit tidak ditemukan.',
            ]],
        ])->assertCreated()->assertJsonPath('status', 'submitted');

        $closingId = $submit->json('id');

        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id, 'location_id' => $this->eventLocation->id, 'quantity' => 10,
        ]);
        $this->assertDatabaseHas('event_closing_items', [
            'event_closing_id' => $closingId,
            'system_quantity' => 10,
            'counted_quantity' => 8,
            'return_quantity' => 6,
            'damaged_quantity' => 2,
            'missing_quantity' => 2,
        ]);

        $this->postJson('/api/event-closings/'.$closingId.'/approve')
            ->assertOk()
            ->assertJsonPath('status', 'approved');

        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id, 'location_id' => $this->eventLocation->id, 'quantity' => 0,
        ]);
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 6,
        ]);
        $this->assertDatabaseHas('events', ['id' => $this->event->id, 'status' => 'closed']);
        $this->assertDatabaseHas('locations', ['id' => $this->eventLocation->id, 'is_active' => false]);

        $this->assertDatabaseHas('stock_movements', [
            'movement_type' => 'event_return_in', 'quantity' => 6, 'reference_number' => 'EVENT-CLOSE-TEST',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'movement_type' => 'damaged_out', 'quantity' => -2, 'reference_number' => 'EVENT-CLOSE-TEST',
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'movement_type' => 'loss_out', 'quantity' => -2, 'reference_number' => 'EVENT-CLOSE-TEST',
        ]);

        // Re-approving is idempotent and must not create duplicate stock movements.
        $this->postJson('/api/event-closings/'.$closingId.'/approve')->assertOk();
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 6,
        ]);
    }

    public function test_event_closing_rejects_inconsistent_physical_count(): void
    {
        $this->postJson('/api/events/'.$this->event->id.'/closing', [
            'items' => [[
                'product_id' => $this->product->id,
                'counted_quantity' => 8,
                'return_quantity' => 5,
                'damaged_quantity' => 2,
                'notes' => 'Jumlah retur dan rusak tidak cocok.',
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        $this->assertDatabaseCount('event_closings', 0);
        $this->assertDatabaseHas('events', ['id' => $this->event->id, 'status' => 'active']);
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id, 'location_id' => $this->eventLocation->id, 'quantity' => 10,
        ]);
    }

    public function test_event_cannot_be_closed_while_a_transfer_to_it_is_still_in_transit(): void
    {
        DB::table('stock_balances')->insert([
            'product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 5,
            'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $transfer = $this->postJson('/api/transfers', [
            'idempotency_key' => 'TRF-TEST-IN-TRANSIT-001', 'from_location_id' => $this->store->id,
            'to_location_id' => $this->eventLocation->id, 'items' => [['product_id' => $this->product->id, 'quantity' => 3]],
        ])->assertCreated();

        $this->postJson('/api/events/'.$this->event->id.'/closing', [
            'items' => [['product_id' => $this->product->id, 'counted_quantity' => 10, 'return_quantity' => 10, 'damaged_quantity' => 0]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['transfers']);
        $this->assertDatabaseCount('event_closings', 0);

        $this->postJson('/api/transfers/'.$transfer->json('id').'/receive')->assertOk();
        $this->postJson('/api/events/'.$this->event->id.'/closing', [
            'items' => [['product_id' => $this->product->id, 'counted_quantity' => 13, 'return_quantity' => 13, 'damaged_quantity' => 0]],
        ])->assertCreated();
    }
}
