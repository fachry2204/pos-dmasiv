<?php

namespace Tests\Feature\Api;

use App\Models\Location;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PurchaseReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Location $store;
    private Product $shirt;
    private Supplier $supplierA;
    private Supplier $supplierB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner Purchase', 'email' => 'owner-purchase@pos-dmasiv.test', 'password' => 'Strong-Purchase-Password-2026!']);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);
        $this->store = Location::query()->create(['code' => 'TOKO-PB', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-PB', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 0, 'selling_price' => 100000, 'is_active' => true]);
        $this->supplierA = Supplier::query()->create(['code' => 'SUP-A', 'name' => 'Konveksi A', 'is_active' => true]);
        $this->supplierB = Supplier::query()->create(['code' => 'SUP-B', 'name' => 'Konveksi B', 'is_active' => true]);
    }

    public function test_two_suppliers_with_different_prices_produce_a_weighted_average_cost_used_by_the_profit_report(): void
    {
        $this->buy('PB-A', $this->supplierA, 10, 40000)->assertCreated()->assertJsonPath('status', 'received');
        $this->assertDatabaseHas('products', ['id' => $this->shirt->id, 'cost_price' => 40000]);

        $this->buy('PB-B', $this->supplierB, 10, 50000)->assertCreated();
        // (10 x 40.000 + 10 x 50.000) / 20 = 45.000
        $this->assertDatabaseHas('products', ['id' => $this->shirt->id, 'cost_price' => 45000]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 20]);
        $this->assertDatabaseHas('stock_movements', ['product_id' => $this->shirt->id, 'movement_type' => 'purchase_in', 'quantity' => 10, 'reference_type' => 'purchase']);

        $this->postJson('/api/sales', [
            'idempotency_key' => 'POS-PB-1', 'channel' => 'store',
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 200000]],
        ])->assertCreated();
        $this->getJson('/api/reports/profit')->assertOk()
            ->assertJsonPath('summary.cost', 90000)->assertJsonPath('summary.gross_profit', 110000);

        $history = $this->getJson('/api/products/'.$this->shirt->id.'/purchase-prices')->assertOk()->json('by_supplier');
        $bySupplier = collect($history)->keyBy('supplier_name');
        $this->assertEquals(40000, $bySupplier['Konveksi A']['last_unit_cost']);
        $this->assertEquals(50000, $bySupplier['Konveksi B']['last_unit_cost']);
    }

    public function test_invoice_discount_lowers_the_cost_and_draft_does_not_touch_stock_until_received(): void
    {
        $draft = $this->buy('PB-DRAFT', $this->supplierA, 10, 50000, ['receive_now' => false, 'discount_amount' => 50000])
            ->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('grand_total', '450000.00')->json();
        $this->assertDatabaseMissing('stock_balances', ['product_id' => $this->shirt->id, 'quantity' => 10]);
        $this->assertDatabaseCount('stock_movements', 0);

        $this->postJson("/api/purchases/{$draft['id']}/receive")->assertOk()->assertJsonPath('status', 'received');
        $this->postJson("/api/purchases/{$draft['id']}/receive")->assertOk();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 10]);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('products', ['id' => $this->shirt->id, 'cost_price' => 45000]);
        $this->postJson("/api/purchases/{$draft['id']}/cancel")->assertUnprocessable();
    }

    public function test_same_idempotency_key_does_not_double_the_stock_and_cancelled_draft_cannot_be_received(): void
    {
        $this->buy('PB-SAME', $this->supplierA, 5, 40000)->assertCreated();
        $this->buy('PB-SAME', $this->supplierA, 5, 40000)->assertOk();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 5]);

        $draft = $this->buy('PB-CANCEL', $this->supplierB, 3, 30000, ['receive_now' => false])->json();
        $this->postJson("/api/purchases/{$draft['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson("/api/purchases/{$draft['id']}/receive")->assertUnprocessable();
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 5]);
    }

    public function test_cashier_cannot_record_purchases(): void
    {
        $cashier = User::query()->create(['name' => 'Kasir', 'email' => 'kasir-pb@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!']);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->buy('PB-X', $this->supplierA, 1, 1000)->assertForbidden();
        $this->postJson('/api/suppliers', ['name' => 'Supplier Liar'])->assertForbidden();
    }

    private function buy(string $key, Supplier $supplier, int $qty, int $unitCost, array $extra = [])
    {
        return $this->postJson('/api/purchases', [
            'idempotency_key' => $key, 'supplier_id' => $supplier->id, 'location_id' => $this->store->id,
            'supplier_invoice_number' => 'INV-'.$key, 'purchase_date' => now()->toDateString(), 'receive_now' => true,
            'items' => [['product_id' => $this->shirt->id, 'quantity' => $qty, 'unit_cost' => $unitCost]],
            ...$extra,
        ]);
    }
}
