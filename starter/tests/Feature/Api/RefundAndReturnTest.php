<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Location;
use App\Models\MembershipTier;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class RefundAndReturnTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $cashier;
    private Location $store;
    private Product $shirt;
    private Product $cap;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Refund', 'email' => 'owner-refund@pos-dmasiv.test', 'password' => 'Strong-Refund-Password-2026!', 'is_active' => true]);
        $this->owner->assignRole('Owner');
        $this->cashier = User::query()->create(['name' => 'Kasir Refund', 'email' => 'kasir-refund@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!', 'is_active' => true]);
        $this->cashier->assignRole('Cashier');
        $this->store = Location::query()->create(['code' => 'TOKO-RF', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-RF', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        $this->cap = Product::query()->create(['sku' => 'TOPI-RF', 'name' => 'Topi', 'unit' => 'pcs', 'cost_price' => 10000, 'selling_price' => 50000, 'is_active' => true]);
        $this->supplier = Supplier::query()->create(['code' => 'SUP-RF', 'name' => 'Konveksi Retur', 'is_active' => true]);
        foreach ([$this->shirt, $this->cap] as $p) {
            DB::table('stock_balances')->insert(['product_id' => $p->id, 'location_id' => $this->store->id, 'quantity' => 20, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_partial_refund_restores_stock_refunds_pro_rata_and_withdraws_points(): void
    {
        Sanctum::actingAs($this->owner);
        $tier = MembershipTier::query()->create(['name' => 'Basic', 'code' => 'BASIC-RF', 'minimum_points' => 0, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true]);
        $customer = Customer::query()->create(['customer_code' => 'CUS-RF', 'name' => 'Member', 'is_member' => true, 'membership_tier_id' => $tier->id, 'points_balance' => 0, 'is_active' => true]);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'RF-SALE-1', 'channel' => 'store', 'customer_id' => $customer->id,
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 2], ['product_id' => $this->cap->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 250000]],
        ])->assertCreated()->json(); // 2 x 100k + 1 x 50k = 250k, 25 points
        $this->assertSame(25, $sale['points_earned']);
        $shirtLine = collect($sale['items'])->firstWhere('product_id', $this->shirt->id);

        $refund = $this->postJson("/api/sales/{$sale['id']}/refunds", [
            'reason' => 'Satu kaos cacat', 'method' => 'cash', 'items' => [['sale_item_id' => $shirtLine['id'], 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('amount', 100000)->assertJsonPath('sale_status', 'completed')->json();
        $this->assertSame(10, $refund['points_withdrawn']);

        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 19]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'sale_refund', 'quantity' => 1]);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'points_balance' => 15]);
        $this->assertDatabaseHas('sales', ['id' => $sale['id'], 'status' => 'completed', 'refunded_amount' => 100000]);
        $this->assertDatabaseHas('sale_items', ['id' => $shirtLine['id'], 'refunded_quantity' => 1]);

        // Cannot refund more than the remaining unit.
        $this->postJson("/api/sales/{$sale['id']}/refunds", [
            'reason' => 'Coba lagi', 'method' => 'cash', 'items' => [['sale_item_id' => $shirtLine['id'], 'quantity' => 2]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['items']);

        // Refunding the rest closes the sale as refunded.
        $capLine = collect($sale['items'])->firstWhere('product_id', $this->cap->id);
        $this->postJson("/api/sales/{$sale['id']}/refunds", [
            'reason' => 'Sisa barang dikembalikan', 'method' => 'cash',
            'items' => [['sale_item_id' => $shirtLine['id'], 'quantity' => 1], ['sale_item_id' => $capLine['id'], 'quantity' => 1]],
        ])->assertCreated()->assertJsonPath('sale_status', 'refunded')->assertJsonPath('amount', 150000);
        $this->assertDatabaseHas('sales', ['id' => $sale['id'], 'status' => 'refunded', 'refunded_amount' => 250000]);
        $this->assertDatabaseCount('sale_refunds', 2);
    }

    public function test_cashier_refund_needs_supervisor_and_tax_is_refunded_proportionally(): void
    {
        DB::table('store_settings')->insert(['key' => 'tax_percent', 'value' => '10', 'created_at' => now(), 'updated_at' => now()]);
        Sanctum::actingAs($this->cashier);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'RF-SALE-2', 'channel' => 'store',
            'items' => [['product_id' => $this->cap->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 110000]],
        ])->assertCreated()->json(); // 100k + 10% tax = 110k
        $line = $sale['items'][0];

        $body = ['reason' => 'Topi tidak jadi dibeli', 'method' => 'cash', 'items' => [['sale_item_id' => $line['id'], 'quantity' => 1]]];
        $this->postJson("/api/sales/{$sale['id']}/refunds", $body)->assertUnprocessable()->assertJsonValidationErrors(['approver_email']);
        $this->postJson("/api/sales/{$sale['id']}/refunds", $body + ['approver_email' => 'owner-refund@pos-dmasiv.test', 'approver_password' => 'salah'])->assertUnprocessable();

        $this->postJson("/api/sales/{$sale['id']}/refunds", $body + ['approver_email' => 'owner-refund@pos-dmasiv.test', 'approver_password' => 'Strong-Refund-Password-2026!'])
            ->assertCreated()->assertJsonPath('amount', 55000);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sale.refunded', 'user_id' => $this->cashier->id]);
    }

    public function test_purchase_return_reduces_stock_and_supplier_debt_at_net_cost(): void
    {
        Sanctum::actingAs($this->owner);
        $purchase = $this->postJson('/api/purchases', [
            'idempotency_key' => 'RT-PB-1', 'supplier_id' => $this->supplier->id, 'location_id' => $this->store->id,
            'purchase_date' => now()->toDateString(), 'receive_now' => true, 'update_cost_price' => false, 'discount_amount' => 100000,
            'items' => [['product_id' => $this->shirt->id, 'quantity' => 10, 'unit_cost' => 40000]],
        ])->assertCreated()->json(); // 400k - 100k discount = 300k debt; net unit cost 30k
        $item = $purchase['items'][0];

        $this->postJson("/api/purchases/{$purchase['id']}/returns", ['reason' => 'Jahitan rusak', 'items' => [['purchase_item_id' => $item['id'], 'quantity' => 4]]])
            ->assertCreated()->assertJsonPath('amount', 120000);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 26]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'purchase_return', 'quantity' => -4]);
        $this->assertDatabaseHas('products', ['id' => $this->shirt->id, 'cost_price' => 40000]);

        $this->getJson('/api/supplier-payables')->assertOk()->assertJsonPath('total_outstanding', 180000);

        $this->postJson("/api/purchases/{$purchase['id']}/returns", ['reason' => 'Lebih dari sisa', 'items' => [['purchase_item_id' => $item['id'], 'quantity' => 7]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['items']);
    }

    public function test_purchase_return_respects_current_stock_and_draft_cannot_be_returned(): void
    {
        Sanctum::actingAs($this->owner);
        $purchase = $this->postJson('/api/purchases', [
            'idempotency_key' => 'RT-PB-2', 'supplier_id' => $this->supplier->id, 'location_id' => $this->store->id,
            'purchase_date' => now()->toDateString(), 'receive_now' => false,
            'items' => [['product_id' => $this->cap->id, 'quantity' => 3, 'unit_cost' => 10000]],
        ])->assertCreated()->json();
        $this->postJson("/api/purchases/{$purchase['id']}/returns", ['reason' => 'Masih draft', 'items' => [['purchase_item_id' => $purchase['items'][0]['id'], 'quantity' => 1]]])
            ->assertUnprocessable();
    }
}
