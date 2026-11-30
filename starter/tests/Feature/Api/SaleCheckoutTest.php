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

final class SaleCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Location $store;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Test', 'email' => 'owner-test@pos-dmasiv.test', 'password' => 'Strong-Test-Password-2026!']);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
        $this->store = Location::query()->create(['code' => 'TOKO-TEST', 'name' => 'Toko Test', 'type' => 'main_store', 'is_active' => true]);
        $this->product = Product::query()->create(['sku' => 'SKU-TEST-001', 'name' => 'Produk Uji', 'unit' => 'pcs', 'cost_price' => 5000, 'selling_price' => 10000, 'low_stock_threshold' => 1, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_checkout_is_saved_once_and_deducts_stock_once_for_same_idempotency_key(): void
    {
        $payload = $this->checkoutPayload('POS-TEST-IDEMPOTENT-001', 2);
        $this->postJson('/api/sales', $payload)->assertCreated()->assertJsonPath('grand_total', '20000.00');
        $this->postJson('/api/sales', $payload)->assertOk()->assertJsonPath('sale_number', DB::table('sales')->value('sale_number'));
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 8]);
        $this->assertDatabaseCount('stock_movements', 1);
    }

    public function test_member_tier_discount_and_points_are_applied_on_checkout(): void
    {
        $tier = MembershipTier::query()->create([
            'name' => 'Silver Test', 'code' => 'SILVER-TEST', 'minimum_points' => 0,
            'discount_percent' => 10, 'can_earn_points' => true, 'is_active' => true,
        ]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-MEMBER-TEST', 'name' => 'Pelanggan Member Test',
            'phone' => '081200000001', 'is_member' => true, 'membership_tier_id' => $tier->id,
            'points_balance' => 0, 'is_active' => true,
        ]);

        $payload = $this->checkoutPayload('POS-TEST-MEMBER-001', 2);
        $payload['customer_id'] = $customer->id;

        $this->postJson('/api/sales', $payload)
            ->assertCreated()
            ->assertJsonPath('subtotal', '20000.00')
            ->assertJsonPath('membership_discount_amount', '2000.00')
            ->assertJsonPath('grand_total', '18000.00');

        $this->assertDatabaseHas('sales', [
            'customer_id' => $customer->id,
            'membership_tier_id' => $tier->id,
            'membership_discount_amount' => 2000,
            'grand_total' => 18000,
            'points_earned' => 1,
        ]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'points_balance' => 1]);
        $this->assertDatabaseHas('customer_points_ledger', [
            'customer_id' => $customer->id, 'points_change' => 1, 'balance_after' => 1,
        ]);
    }

    public function test_client_cannot_override_tax_amount_from_checkout_request(): void
    {
        $payload = $this->checkoutPayload('POS-TEST-TAX-OVERRIDE-001', 2);
        $payload['tax_amount'] = 5000;

        $this->postJson('/api/sales', $payload)
            ->assertCreated()
            ->assertJsonPath('tax_amount', '0.00')
            ->assertJsonPath('grand_total', '20000.00');

        $this->assertDatabaseHas('sales', [
            'idempotency_key' => 'POS-TEST-TAX-OVERRIDE-001',
            'tax_amount' => 0,
            'grand_total' => 20000,
        ]);
    }

    public function test_non_cash_overpayment_is_rejected_without_stock_mutation(): void
    {
        $payload = $this->checkoutPayload('POS-TEST-NONCASH-OVERPAY-001', 2);
        $payload['payments'] = [['method' => 'qris', 'amount' => 21000]];

        $this->postJson('/api/sales', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['payments']);

        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_balances', [
            'product_id' => $this->product->id,
            'location_id' => $this->store->id,
            'quantity' => 10,
        ]);
    }

    public function test_cash_can_cover_change_while_non_cash_payment_cannot_exceed_invoice_total(): void
    {
        $payload = $this->checkoutPayload('POS-TEST-MIXED-PAYMENT-001', 2);
        $payload['payments'] = [
            ['method' => 'qris', 'amount' => 12000],
            ['method' => 'cash', 'amount' => 10000],
        ];

        $this->postJson('/api/sales', $payload)
            ->assertCreated()
            ->assertJsonPath('paid_amount', '22000.00')
            ->assertJsonPath('change_amount', '2000.00');

        $this->assertDatabaseHas('sales', [
            'idempotency_key' => 'POS-TEST-MIXED-PAYMENT-001',
            'paid_amount' => 22000,
            'change_amount' => 2000,
        ]);
    }

    public function test_same_idempotency_key_cannot_be_reused_for_a_different_cart(): void
    {
        $this->postJson('/api/sales', $this->checkoutPayload('POS-TEST-IDEMPOTENT-002', 1))->assertCreated();
        $this->postJson('/api/sales', $this->checkoutPayload('POS-TEST-IDEMPOTENT-002', 2))->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertDatabaseCount('sales', 1);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 9]);
    }

    public function test_checkout_rejects_quantity_above_available_stock_without_partial_mutation(): void
    {
        $this->postJson('/api/sales', $this->checkoutPayload('POS-TEST-INSUFFICIENT-001', 11))->assertUnprocessable()->assertJsonValidationErrors(['items']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10]);
    }

    public function test_quote_returns_server_total_with_promotion_so_non_cash_checkout_succeeds(): void
    {
        Promotion::query()->create([
            'code' => 'HEMAT5K', 'name' => 'Hemat 5 ribu', 'discount_type' => 'fixed', 'applies_to' => 'order',
            'discount_value' => 5000, 'minimum_purchase' => 0, 'is_active' => true,
        ]);
        $cart = ['channel' => 'store', 'promotion_code' => 'hemat5k', 'items' => [['product_id' => $this->product->id, 'quantity' => 2]]];

        $this->postJson('/api/sales/quote', $cart)->assertOk()
            ->assertJsonPath('subtotal', '20000.00')->assertJsonPath('promotion_discount_amount', '5000.00')
            ->assertJsonPath('grand_total', '15000.00');
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->product->id, 'location_id' => $this->store->id, 'quantity' => 10]);

        $this->postJson('/api/sales', [...$cart, 'idempotency_key' => 'POS-TEST-QUOTE-QRIS-001', 'payments' => [['method' => 'qris', 'amount' => 15000]]])
            ->assertCreated()->assertJsonPath('grand_total', '15000.00');
    }

    public function test_points_never_downgrade_a_manually_assigned_higher_tier(): void
    {
        MembershipTier::query()->create(['name' => 'Basic', 'code' => 'BASIC', 'minimum_points' => 0, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true]);
        $gold = MembershipTier::query()->create(['name' => 'Gold', 'code' => 'GOLD', 'minimum_points' => 500, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true]);
        $customer = Customer::query()->create([
            'customer_code' => 'CUST-GOLD-TEST', 'name' => 'Member Gold', 'is_member' => true,
            'membership_tier_id' => $gold->id, 'points_balance' => 0, 'is_active' => true,
        ]);
        $payload = $this->checkoutPayload('POS-TEST-NO-DOWNGRADE-001', 2);
        $payload['customer_id'] = $customer->id;

        $this->postJson('/api/sales', $payload)->assertCreated()->assertJsonPath('points_earned', 2);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'membership_tier_id' => $gold->id, 'points_balance' => 2]);
    }

    public function test_product_low_stock_threshold_can_be_updated(): void
    {
        $this->patchJson('/api/products/'.$this->product->id, ['low_stock_threshold' => 7])
            ->assertOk()->assertJsonPath('low_stock_threshold', 7);
    }

    public function test_promotion_code_must_be_unique_case_insensitively(): void
    {
        $promo = ['name' => 'Promo', 'discount_type' => 'percent', 'applies_to' => 'order', 'discount_value' => 10];
        $this->postJson('/api/promotions', [...$promo, 'code' => 'akhirtahun'])->assertCreated()->assertJsonPath('code', 'AKHIRTAHUN');
        $this->postJson('/api/promotions', [...$promo, 'code' => 'AkhirTahun'])->assertUnprocessable()->assertJsonValidationErrors(['code']);
    }

    private function checkoutPayload(string $idempotencyKey, int $quantity): array
    {
        return [
            'idempotency_key' => $idempotencyKey, 'channel' => 'store',
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
            'payments' => [['method' => 'cash', 'amount' => $quantity * 10000]],
        ];
    }
}
