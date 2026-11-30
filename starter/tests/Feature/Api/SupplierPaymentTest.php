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

final class SupplierPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Location $store;
    private Product $shirt;
    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner Hutang', 'email' => 'owner-hutang@pos-dmasiv.test', 'password' => 'Strong-Hutang-Password-2026!']);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);
        $this->store = Location::query()->create(['code' => 'TOKO-HT', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-HT', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 0, 'selling_price' => 100000, 'is_active' => true]);
        $this->supplier = Supplier::query()->create(['code' => 'SUP-HT', 'name' => 'Konveksi Hutang', 'is_active' => true]);
    }

    public function test_partial_payments_reduce_payable_and_cannot_overpay(): void
    {
        $purchase = $this->buy('HT-1', 10, 40000, ['due_date' => now()->addDays(7)->toDateString()]); // total 400.000
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 150000, 'method' => 'transfer', 'reference_number' => 'TRX-1'])
            ->assertCreated()->assertJsonPath('amount', '150000.00');
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 250001, 'method' => 'cash'])
            ->assertUnprocessable()->assertJsonValidationErrors(['amount']);

        $this->getJson('/api/supplier-payables')->assertOk()
            ->assertJsonPath('total_outstanding', 250000)->assertJsonPath('total_overdue', 0)
            ->assertJsonPath('by_supplier.0.supplier_name', 'Konveksi Hutang')
            ->assertJsonPath('invoices.0.outstanding', 250000);

        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 250000, 'method' => 'transfer'])->assertCreated();
        $this->getJson('/api/supplier-payables')->assertOk()->assertJsonPath('total_outstanding', 0)->assertJsonCount(0, 'invoices');
        $this->assertDatabaseHas('purchases', ['id' => $purchase['id'], 'paid_amount' => 400000]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase.paid', 'subject_id' => $purchase['id']]);
    }

    public function test_overdue_invoices_are_flagged_and_drafts_cannot_be_paid(): void
    {
        $overdue = $this->buy('HT-2', 5, 20000, ['purchase_date' => now()->subDays(10)->toDateString(), 'due_date' => now()->subDays(3)->toDateString()]); // 100.000
        $this->buy('HT-3', 5, 20000, ['due_date' => now()->addDays(30)->toDateString()]);          // 100.000
        $draft = $this->buy('HT-4', 5, 20000, ['receive_now' => false])->json();

        $this->getJson('/api/supplier-payables')->assertOk()
            ->assertJsonPath('total_outstanding', 200000)->assertJsonPath('total_overdue', 100000)
            ->assertJsonPath('invoices.0.id', $overdue['id'])->assertJsonPath('invoices.0.overdue', true);

        $this->postJson("/api/purchases/{$draft['id']}/payments", ['amount' => 1000, 'method' => 'cash'])->assertUnprocessable();
    }

    public function test_due_date_cannot_be_before_purchase_date_and_cashier_cannot_pay(): void
    {
        $this->buy('HT-5', 1, 1000, ['due_date' => now()->subDays(10)->toDateString()])->assertUnprocessable()->assertJsonValidationErrors(['due_date']);

        $purchase = $this->buy('HT-6', 1, 1000)->json();
        $cashier = User::query()->create(['name' => 'Kasir Hutang', 'email' => 'kasir-hutang@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!']);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->postJson("/api/purchases/{$purchase['id']}/payments", ['amount' => 1000, 'method' => 'cash'])->assertForbidden();
        $this->getJson('/api/supplier-payables')->assertForbidden();
    }

    private function buy(string $key, int $qty, int $unitCost, array $extra = [])
    {
        return $this->postJson('/api/purchases', [
            'idempotency_key' => $key, 'supplier_id' => $this->supplier->id, 'location_id' => $this->store->id,
            'purchase_date' => now()->toDateString(), 'receive_now' => true,
            'update_cost_price' => false,
            'items' => [['product_id' => $this->shirt->id, 'quantity' => $qty, 'unit_cost' => $unitCost]],
            ...array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $v, $extra),
        ]);
    }
}
