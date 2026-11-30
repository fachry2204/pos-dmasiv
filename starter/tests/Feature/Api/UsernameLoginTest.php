<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class UsernameLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_user_signs_in_with_username_and_legacy_email_still_works(): void
    {
        $user = User::query()->create(['name' => 'Kasir Satu', 'username' => 'kasir1', 'email' => 'kasir1@pos-dmasiv.test', 'password' => 'Password-Kasir-2026', 'is_active' => true]);
        $user->assignRole('Cashier');

        $this->postJson('/api/login', ['username' => 'KASIR1', 'password' => 'Password-Kasir-2026'])
            ->assertOk()->assertJsonPath('user.username', 'kasir1');
        $this->postJson('/api/login', ['email' => 'kasir1@pos-dmasiv.test', 'password' => 'Password-Kasir-2026'])->assertOk();
        $this->postJson('/api/login', ['username' => 'kasir1', 'password' => 'salah-sekali'])->assertUnprocessable()->assertJsonValidationErrors(['username']);
        $this->postJson('/api/login', ['password' => 'Password-Kasir-2026'])->assertUnprocessable();
    }

    public function test_usernames_must_be_unique_and_well_formed(): void
    {
        $owner = User::query()->create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@pos-dmasiv.test', 'password' => 'Password-Owner-2026', 'is_active' => true]);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);

        $this->postJson('/api/users', ['name' => 'Dobel', 'username' => 'owner', 'email' => 'dobel@pos-dmasiv.test', 'password' => 'Password-Dobel-2026', 'role' => 'Cashier'])
            ->assertUnprocessable()->assertJsonValidationErrors(['username']);
        $this->postJson('/api/users', ['name' => 'Spasi', 'username' => 'ada spasi', 'email' => 'spasi@pos-dmasiv.test', 'password' => 'Password-Spasi-2026', 'role' => 'Cashier'])
            ->assertUnprocessable()->assertJsonValidationErrors(['username']);
        $this->postJson('/api/users', ['name' => 'Baru', 'username' => 'Kasir.Baru', 'email' => 'baru@pos-dmasiv.test', 'password' => 'Password-Baru-2026', 'role' => 'Cashier'])
            ->assertCreated()->assertJsonPath('username', 'kasir.baru');
    }

    public function test_create_admin_command_makes_a_working_admin_login(): void
    {
        $this->artisan('pos:create-admin', ['username' => 'admin', 'password' => 'admin123'])->assertSuccessful();
        $this->postJson('/api/login', ['username' => 'admin', 'password' => 'admin123'])
            ->assertOk()->assertJsonPath('roles.0', 'Admin');

        // Running it again resets the password instead of failing.
        $this->artisan('pos:create-admin', ['username' => 'admin', 'password' => 'admin12345'])->assertSuccessful();
        $this->postJson('/api/login', ['username' => 'admin', 'password' => 'admin12345'])->assertOk();
        $this->postJson('/api/login', ['username' => 'admin', 'password' => 'admin123'])->assertUnprocessable();
    }
}
