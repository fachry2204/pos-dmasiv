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

    public function test_owner_can_issue_device_bound_offline_grant_and_bootstrap_only_allocated_catalog(): void
    {
        $deviceToken = Str::random(64);
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', $deviceToken),
            'name' => 'Kasir Offline Bootstrap',
            'registered_by' => $this->owner->id,
        ]);
        $location = Location::query()->create([
            'code' => 'STORE-GRANT-TEST',
            'name' => 'Gudang Grant Test',
            'type' => 'main_store',
            'is_active' => true,
        ]);
        $product = Product::query()->create([
            'sku' => 'OFFLINE-GRANT-001',
            'name' => 'Produk Grant',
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
            'reserved_quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('offline_stock_allocations')->insert([
            'pos_device_id' => $device->id,
            'location_id' => $location->id,
            'product_id' => $product->id,
            'allocated_quantity' => 6,
            'consumed_quantity' => 0,
            'status' => 'active',
            'expires_at' => now()->addHours(12),
            'created_by' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $grantResponse = $this->postJson('/api/offline/devices/'.$device->id.'/grants', [
            'confirm_no_pending_transactions' => true,
            'user_id' => $this->owner->id,
            'location_id' => $location->id,
            'expires_at' => now()->addHours(6)->toISOString(),
        ])->assertCreated()->assertJsonPath('offline_payment_methods.0', 'cash');

        $grantToken = $grantResponse->json('grant_token');
        $this->assertNotEmpty($grantToken);

        $this->withHeader('X-POS-Device-Token', $deviceToken)
            ->postJson('/api/offline/bootstrap', [
                'device_uuid' => $device->uuid,
                'grant_token' => $grantToken,
            ])
            ->assertOk()
            ->assertJsonPath('grant.location.id', $location->id)
            ->assertJsonPath('catalog.0.id', $product->id)
            ->assertJsonPath('catalog.0.offline_quantity', 6)
            ->assertJsonPath('offline_payment_methods.0', 'cash');

        $device->update(['pending_transactions_count' => 1]);
        $localTransactionId = (string) Str::uuid();
        $syncPayload = [
            'device_uuid' => $device->uuid,
            'local_transaction_id' => $localTransactionId,
            'local_created_at' => now()->addSeconds(5)->toIso8601String(),
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'unit_price' => 2000]],
            'payments' => [['method' => 'cash', 'amount' => 2000]],
        ];

        $this->withHeaders([
            'X-POS-Device-Token' => $deviceToken,
            'X-POS-Offline-Grant' => $grantToken,
        ])->postJson('/api/offline/sync', $syncPayload)
            ->assertCreated()
            ->assertJsonPath('sale.source', 'offline')
            ->assertJsonPath('sale.local_transaction_id', $localTransactionId);

        $this->assertDatabaseHas('sales', [
            'local_transaction_id' => $localTransactionId,
            'pos_device_id' => $device->id,
            'source' => 'offline',
        ]);
        $this->assertDatabaseHas('offline_stock_allocations', [
            'pos_device_id' => $device->id,
            'product_id' => $product->id,
            'consumed_quantity' => 1,
        ]);
        $this->assertDatabaseHas('pos_devices', ['id' => $device->id, 'pending_transactions_count' => 0]);

        $this->withHeaders([
            'X-POS-Device-Token' => $deviceToken,
            'X-POS-Offline-Grant' => $grantToken,
        ])->postJson('/api/offline/sync', $syncPayload)
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('sales', 1);

        $changedPayload = $syncPayload;
        $changedPayload['items'][0]['quantity'] = 2;
        $changedPayload['payments'][0]['amount'] = 4000;
        $this->withHeaders([
            'X-POS-Device-Token' => $deviceToken,
            'X-POS-Offline-Grant' => $grantToken,
        ])->postJson('/api/offline/sync', $changedPayload)
            ->assertUnprocessable();
        $this->assertDatabaseCount('sales', 1);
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
            'last_pending_report_at' => now(),
        ]);

        $this->patchJson('/api/offline/devices/'.$device->id.'/revoke', ['confirm_no_pending_transactions' => true])
            ->assertOk()
            ->assertJsonPath('device.id', $device->id);

        $this->assertDatabaseMissing('pos_devices', ['id' => $device->id, 'revoked_at' => null]);
    }
    public function test_revoking_device_keeps_unused_quota_reserved_until_admin_reconciles_it(): void
    {
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', Str::random(64)),
            'name' => 'Kasir Perangkat Hilang',
            'registered_by' => $this->owner->id,
            'pending_transactions_count' => 0,
            'last_pending_report_at' => now()->subHour(),
        ]);
        $location = Location::query()->create([
            'code' => 'STORE-RECONCILE-TEST',
            'name' => 'Gudang Rekonsiliasi',
            'type' => 'main_store',
            'is_active' => true,
        ]);
        $product = Product::query()->create([
            'sku' => 'OFFLINE-RECONCILE-001',
            'name' => 'Produk Rekonsiliasi',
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
            'reserved_quantity' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $allocation = DB::table('offline_stock_allocations')->insertGetId([
            'pos_device_id' => $device->id,
            'location_id' => $location->id,
            'product_id' => $product->id,
            'allocated_quantity' => 4,
            'consumed_quantity' => 1,
            'status' => 'active',
            'expires_at' => now()->addHours(12),
            'created_by' => $this->owner->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->patchJson('/api/offline/devices/'.$device->id.'/revoke', [
            'force_lost_device' => true,
            'confirm_pending_transactions_reconciled' => true,
            'reason' => 'Perangkat hilang dan antrean telah diperiksa admin.',
        ])->assertOk();

        $this->assertDatabaseHas('pos_devices', [
            'id' => $device->id,
            'revoked_by' => $this->owner->id,
            'revocation_reason' => 'Perangkat hilang dan antrean telah diperiksa admin.',
        ]);
        $this->assertDatabaseHas('offline_stock_allocations', [
            'id' => $allocation,
            'status' => 'active',
            'consumed_quantity' => 1,
        ]);

        $this->postJson('/api/offline/devices/'.$device->id.'/reconcile-allocations', [
            'confirm_pending_transactions_reconciled' => true,
            'reason' => 'Perangkat hilang, antrean telah diperiksa admin.',
        ])->assertOk()->assertJsonPath('released_quantity', 3);

        $this->assertDatabaseHas('offline_stock_allocations', [
            'id' => $allocation,
            'status' => 'released',
        ]);
        $this->assertDatabaseHas('offline_allocation_reconciliations', [
            'pos_device_id' => $device->id,
            'performed_by' => $this->owner->id,
            'released_quantity' => 3,
        ]);
    }


    public function test_device_with_stale_zero_pending_report_cannot_be_revoked_normally(): void
    {
        $device = PosDevice::query()->create([
            'uuid' => (string) Str::uuid(),
            'device_token_hash' => hash('sha256', Str::random(64)),
            'name' => 'Kasir Lama Tidak Aktif',
            'registered_by' => $this->owner->id,
            'pending_transactions_count' => 0,
            'last_pending_report_at' => now()->subMinutes(16),
        ]);

        $this->patchJson('/api/offline/devices/'.$device->id.'/revoke')
            ->assertStatus(409)
            ->assertJsonPath('pending_transactions_count', 0);

        $this->assertDatabaseHas('pos_devices', [
            'id' => $device->id,
            'revoked_at' => null,
        ]);
    }

}
