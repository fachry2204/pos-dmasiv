<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Location;
use App\Models\MembershipTier;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class AdminFeaturesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Location $store;
    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = $this->makeUser('Owner Admin', 'owner-admin@pos-dmasiv.test', 'Owner');
        Sanctum::actingAs($this->owner);
        $this->store = Location::query()->create(['code' => 'TOKO-ADM', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-ADM', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 4000, 'selling_price' => 10000, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_owner_sets_tax_and_checkout_charges_it_on_the_server(): void
    {
        $this->patchJson('/api/settings', ['tax_percent' => 10, 'store_name' => 'Kaos Masiv'])->assertOk()->assertJsonPath('tax_percent', '10');
        $this->getJson('/api/store-profile')->assertOk()->assertJsonPath('store_name', 'Kaos Masiv');

        $this->postJson('/api/sales', [
            'idempotency_key' => 'ADM-TAX-1', 'channel' => 'store',
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 22000]],
        ])->assertCreated()->assertJsonPath('tax_amount', '2000.00')->assertJsonPath('grand_total', '22000.00');
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.updated']);
    }

    public function test_only_settings_managers_read_or_change_settings(): void
    {
        $cashier = $this->makeUser('Kasir Admin', 'kasir-admin@pos-dmasiv.test', 'Cashier');
        Sanctum::actingAs($cashier);
        $this->getJson('/api/settings')->assertForbidden();
        $this->patchJson('/api/settings', ['tax_percent' => 50])->assertForbidden();
        $this->getJson('/api/store-profile')->assertOk();
        $this->patchJson('/api/settings', ['tax_percent' => 150])->assertForbidden();
    }

    public function test_owner_creates_user_and_deactivating_revokes_access(): void
    {
        $created = $this->postJson('/api/users', ['name' => 'Budi Kasir', 'username' => 'budi', 'email' => 'budi@pos-dmasiv.test', 'password' => 'Password-Budi-2026', 'role' => 'Cashier'])
            ->assertCreated()->assertJsonPath('roles.0.name', 'Cashier')->json();

        $token = $this->postJson('/api/login', ['username' => 'budi', 'password' => 'Password-Budi-2026'])->assertOk()->assertJsonPath('user.username', 'budi')->json('token');
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/me')->assertOk();

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/users/{$created['id']}", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/login', ['username' => 'budi', 'password' => 'Password-Budi-2026'])->assertUnprocessable();
    }

    public function test_owner_cannot_lock_themselves_out_or_remove_the_last_owner(): void
    {
        $this->patchJson("/api/users/{$this->owner->id}", ['role' => 'Cashier'])->assertUnprocessable();
        $this->patchJson("/api/users/{$this->owner->id}", ['is_active' => false])->assertUnprocessable();

        $second = $this->makeUser('Owner Kedua', 'owner-kedua@pos-dmasiv.test', 'Owner');
        $this->patchJson("/api/users/{$second->id}", ['is_active' => false])->assertOk();
        $this->assertSame(1, User::query()->where('is_active', true)->count());
    }

    public function test_admin_cannot_manage_users_and_user_list_is_owner_only(): void
    {
        Sanctum::actingAs($this->makeUser('Admin Toko', 'admin-toko@pos-dmasiv.test', 'Admin'));
        $this->getJson('/api/users')->assertForbidden();
        $this->postJson('/api/users', ['name' => 'X', 'username' => 'xx', 'email' => 'x@pos-dmasiv.test', 'password' => 'Password-X-2026', 'role' => 'Owner'])->assertForbidden();
        $this->getJson('/api/roles')->assertForbidden();
        $this->getJson('/api/audit-logs')->assertOk();
    }

    public function test_customer_can_be_edited_and_points_redeemed_into_a_usable_voucher(): void
    {
        $tier = MembershipTier::query()->create(['name' => 'Silver', 'code' => 'SILVER-ADM', 'minimum_points' => 0, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true]);
        $customer = Customer::query()->create(['customer_code' => 'CUS-ADM', 'name' => 'Ani', 'is_member' => true, 'membership_tier_id' => $tier->id, 'points_balance' => 8, 'is_active' => true]);
        $this->patchJson("/api/customers/{$customer->id}", ['name' => 'Ani Lestari', 'phone' => '0812345'])->assertOk()->assertJsonPath('name', 'Ani Lestari');

        $this->postJson("/api/customers/{$customer->id}/redeem-points", ['points' => 9])->assertUnprocessable()->assertJsonValidationErrors(['points']);
        $redeem = $this->postJson("/api/customers/{$customer->id}/redeem-points", ['points' => 5])->assertCreated()
            ->assertJsonPath('amount', 5000)->assertJsonPath('points_balance', 3)->json();
        $this->assertDatabaseHas('customer_points_ledger', ['customer_id' => $customer->id, 'points_change' => -5, 'balance_after' => 3]);

        $this->postJson('/api/sales', [
            'idempotency_key' => 'ADM-VCH-1', 'channel' => 'store', 'customer_id' => $customer->id, 'voucher_code' => $redeem['voucher_code'],
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 15000]],
        ])->assertCreated()->assertJsonPath('grand_total', '15000.00');
        $this->postJson('/api/sales', [
            'idempotency_key' => 'ADM-VCH-2', 'channel' => 'store', 'customer_id' => $customer->id, 'voucher_code' => $redeem['voucher_code'],
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 10000]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['voucher_code']);
    }

    public function test_promotion_can_be_deactivated_and_date_range_is_validated(): void
    {
        $promo = Promotion::query()->create(['code' => 'ADM-PROMO', 'name' => 'Promo', 'discount_type' => 'percent', 'applies_to' => 'order', 'discount_value' => 10, 'is_active' => true]);
        $this->patchJson("/api/promotions/{$promo->id}", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->patchJson("/api/promotions/{$promo->id}", ['starts_at' => '2026-12-10', 'ends_at' => '2026-12-01'])->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);
        $this->patchJson("/api/promotions/{$promo->id}", ['name' => 'Promo Akhir Tahun'])->assertOk()->assertJsonPath('name', 'Promo Akhir Tahun');
    }

    private function makeUser(string $name, string $email, string $role): User
    {
        $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => 'Strong-Admin-Password-2026!', 'is_active' => true]);
        $user->assignRole($role);
        return $user;
    }
}
