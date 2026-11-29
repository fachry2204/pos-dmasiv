<?php

namespace Tests\Feature\Api;

use App\Models\PosDevice;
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
