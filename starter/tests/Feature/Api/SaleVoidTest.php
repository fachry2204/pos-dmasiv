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

final class SaleVoidTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $cashier;
    private Location $store;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Void', 'email' => 'owner-void@pos-dmasiv.test', 'password' => 'Strong-Owner-Password-2026!']);
        $this->owner->assignRole('Owner');
        $this->cashier = User::query()->create(['name' => 'Kasir Void', 'email' => 'kasir-void@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!']);
        $this->cashier->assignRole('Cashier');
        $this->store = Location::query()->create(['code' => 'TOKO-VOID', 'name' => 'Toko Void', 'type' => 'main_store', 'is_active' => true]);
        $this->product = Product::query()->create(['sku' => 'SKU-VOID-001', 'name' => 'Produk Void', 'unit' => 'pcs', 'cost_price' => 5000, 'selling_price' => 10000, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_cashier_void_requires_supervisor_approval_and_fully_reverses_the_sale(): void
    {
        $tier = MembershipTier::query()->create(['name' => 'Silver', 'code' => 'SILVER', 'minimum_points' => 0, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true]);
        $customer = Customer::query()->create(['customer_code' => 'CUST-VOID', 'name' => 'Member Void', 'is_member' => true, 'membership_tier_id' => $tier->id, 'points_balance' => 0, 'is_active' => true]);
        $promotion = Promotion::query()->create(['code' => 'VOID10', 'name' => 'Promo', 'discount_type' => 'fixed', 'applies_to' => 'order', 'discount_value' => 1000, 'is_active' => true]);

        Sanctum::actingAs($this->cashier);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'POS-VOID-001', 'channel' => 'store', 'customer_id' => $customer->id, 'promotion_code' => 'VOID10',
            'items' => [['product_id' => $this->product->id, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 29000]],
        ])->assertCreated()->json();
        $this->assertSame(2, $sale['points_earned']);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_count' => 1]);

        $this->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Salah input barang'])
            ->assertUnprocessable()->assertJsonValidationErrors(['approver_email']);
        $this->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Salah input barang', 'approver_email' => 'owner-void@pos-dmasiv.test', 'approver_password' => 'salah'])
            ->assertUnprocessable()->assertJsonValidationErrors(['approver_email']);
        $this->assertDatabaseHas('sales', ['id' => $sale['id'], 'status' => 'completed']);

        $this->postJson("/api/sales/{$sale['id']}/void", [
            'reason' => 'Salah input barang', 'approver_email' => 'owner-void@pos-dmasiv.test', 'approver_password' => 'Strong-Owner-Password-2026!',
        ])->assertOk()->assertJsonPath('status', 'void')->assertJsonPath('void_approved_by', $this->owner->id);

        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'sale_void', 'quantity' => 3, 'reference_number' => $sale['sale_number']]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'points_balance' => 0]);
        $this->assertDatabaseHas('customer_points_ledger', ['customer_id' => $customer->id, 'points_change' => -2, 'balance_after' => 0]);
        $this->assertDatabaseHas('promotions', ['id' => $promotion->id, 'usage_count' => 0]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.voided', 'subject_id' => $sale['id'], 'user_id' => $this->cashier->id]);
    }

    public function test_sale_cannot_be_voided_twice_and_owner_can_void_without_extra_approval(): void
    {
        Sanctum::actingAs($this->owner);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'POS-VOID-002', 'channel' => 'store',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 20000]],
        ])->assertCreated()->json();

        $this->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Pelanggan batal beli'])->assertOk();
        $this->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Pelanggan batal beli'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('stats.transactions', 0);
    }

    public function test_cashier_cannot_void_another_cashiers_sale(): void
    {
        Sanctum::actingAs($this->owner);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'POS-VOID-003', 'channel' => 'store',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 10000]],
        ])->assertCreated()->json();

        Sanctum::actingAs($this->cashier);
        $this->postJson("/api/sales/{$sale['id']}/void", ['reason' => 'Coba batalkan', 'approver_email' => 'owner-void@pos-dmasiv.test', 'approver_password' => 'Strong-Owner-Password-2026!'])
            ->assertForbidden();
    }
}
