<?php

namespace Tests\Feature\Api;

use App\Models\PosDevice;
use App\Models\Location;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class OfflineDeviceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create([
            'name' => 'Owner Offline Test',
            'email' => 'owner-offline-test@pos-dmasiv.test',
            'password' => 'Strong-Test-Password-2026!',
        ]);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
    }

    public function test_owner_can_register_device_and_monitor_its_last_reported_pending_count(): void
    {
        $uuid = (string) Str::uuid();

        $registration = $this->postJson('/api/offline/devices', [
            'uuid' => $uuid,
            'name' => 'Kasir Utama',
            'platform' => 'Windows 11 / Chrome',
        ])->assertCreated()->assertJsonPath('device.uuid', $uuid);

        $deviceToken = $registration->json('device_token');
        $device = PosDevice::query()->where('uuid', $uuid)->firstOrFail();

        $this->withHeader('X-POS-Device-Token', $deviceToken)
            ->postJson('/api/offline/devices/'.$device->id.'/heartbeat', [
                'pending_transactions_count' => 3,
            ])->assertOk()->assertJsonPath('pending_transactions_count', 3);

        $this->getJson('/api/offline/monitoring')
            ->assertOk()
            ->assertJsonPath('summary.registered_devices', 1)
            ->assertJsonPath('summary.devices_with_pending', 1)
            ->assertJsonPath('summary.pending_transactions_last_reported', 3);
    }

    public function test_offline_stock_quota_cannot_exceed_free_stock_at_a_location(): void
    {
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', Str::random(64)),
            'name' => 'Kasir Kuota',
            'registered_by' => $this->owner->id,
        ]);
        $location = Location::query()->create([
            'code' => 'STORE-OFFLINE-TEST',
            'name' => 'Gudang Offline Test',
            'type' => 'main_store',
            'is_active' => true,
        ]);
        $product = Product::query()->create([
            'sku' => 'OFFLINE-QUOTA-001',
            'name' => 'Produk Kuota',
            'unit' => 'pcs',
            'cost_price' => 1000,
            'selling_price' => 2000,
            'low_stock_threshold' => 1,
            'is_active' => true,
        ]);
        DB::table('stock_balances')->insert([
            'product_id' => $product->id,
            'location_id' => $location->id,
            'quantity' => 10,
            'reserved_quantity' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/offline/devices/'.$device->id.'/allocations', [
            'location_id' => $location->id,
            'product_id' => $product->id,
            'quantity' => 7,
            'expires_at' => now()->addHours(12)->toISOString(),
        ])->assertCreated()->assertJsonPath('allocated_quantity', 7);

        $this->postJson('/api/offline/devices/'.$device->id.'/allocations', [
            'location_id' => $location->id,
            'product_id' => $product->id,
            'quantity' => 3,
            'expires_at' => now()->addHours(12)->toISOString(),
        ])->assertUnprocessable();

        $this->assertDatabaseCount('offline_stock_allocations', 1);
    }

    public function test_device_with_reported_pending_transactions_cannot_be_revoked(): void
    {
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', Str::random(64)),
            'name' => 'Laptop Event',
            'registered_by' => $this->owner->id,
            'pending_transactions_count' => 2,
        ]);

        $this->patchJson('/api/offline/devices/'.$device->id.'/revoke')
            ->assertStatus(409)
            ->assertJsonPath('pending_transactions_count', 2);

        $this->assertDatabaseHas('pos_devices', ['id' => $device->id, 'revoked_at' => null]);
    }

    public function test_device_without_pending_transactions_can_be_revoked(): void
    {
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', Str::random(64)),
            'name' => 'Kasir Cadangan',
            'registered_by' => $this->owner->id,
            'pending_transactions_count' => 0,
        ]);

        $this->patchJson('/api/offline/devices/'.$device->id.'/revoke')
            ->assertOk()
            ->assertJsonPath('device.id', $device->id);

        $this->assertDatabaseMissing('pos_devices', ['id' => $device->id, 'revoked_at' => null]);
    }
}
