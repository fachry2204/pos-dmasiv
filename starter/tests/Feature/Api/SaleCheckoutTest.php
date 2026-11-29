<?php

namespace Tests\Feature\Api;

use App\Models\Location;
use App\Models\Product;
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

    private function checkoutPayload(string $idempotencyKey, int $quantity): array
    {
        return [
            'idempotency_key' => $idempotencyKey, 'channel' => 'store',
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity]],
            'payments' => [['method' => 'cash', 'amount' => $quantity * 10000]],
        ];
    }
}
