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

final class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private Location $store;
    private Product $shirt;
    private Product $cap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner Opname', 'email' => 'owner-opname@pos-dmasiv.test', 'password' => 'Strong-Opname-Password-2026!', 'is_active' => true]);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);
        $this->store = Location::query()->create(['code' => 'TOKO-SO', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-SO', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        $this->cap = Product::query()->create(['sku' => 'TOPI-SO', 'name' => 'Topi', 'unit' => 'pcs', 'cost_price' => 10000, 'selling_price' => 50000, 'is_active' => true]);
        DB::table('stock_balances')->insert([
            ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 10, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $this->cap->id, 'location_id' => $this->store->id, 'quantity' => 5, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    public function test_finalize_applies_only_the_counted_differences_and_records_movements(): void
    {
        $count = $this->postJson('/api/stock-counts', ['location_id' => $this->store->id, 'notes' => 'Opname akhir bulan'])->assertCreated()
            ->assertJsonCount(2, 'items')->json();
        $this->postJson("/api/stock-counts/{$count['id']}/items", ['items' => [
            ['product_id' => $this->shirt->id, 'counted_quantity' => 8, 'notes' => 'Dua hilang'],
            ['product_id' => $this->cap->id, 'counted_quantity' => 5],
        ]])->assertOk();

        $this->postJson("/api/stock-counts/{$count['id']}/finalize")->assertOk()->assertJsonPath('status', 'finalized');
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 8]);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->cap->id, 'location_id' => $this->store->id, 'quantity' => 5]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'stock_count', 'product_id' => $this->shirt->id, 'quantity' => -2]);
        $this->assertDatabaseMissing('stock_movements', ['movement_type' => 'stock_count', 'product_id' => $this->cap->id]);
        $this->assertDatabaseHas('stock_count_items', ['product_id' => $this->shirt->id, 'difference' => -2]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'stock.counted']);

        $this->postJson("/api/stock-counts/{$count['id']}/finalize")->assertUnprocessable();
    }

    public function test_every_product_must_be_counted_before_finalizing(): void
    {
        $count = $this->postJson('/api/stock-counts', ['location_id' => $this->store->id])->assertCreated()->json();
        $this->postJson("/api/stock-counts/{$count['id']}/items", ['items' => [['product_id' => $this->shirt->id, 'counted_quantity' => 10]]])->assertOk();
        $this->postJson("/api/stock-counts/{$count['id']}/finalize")->assertUnprocessable()->assertJsonValidationErrors(['items']);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $this->shirt->id, 'location_id' => $this->store->id, 'quantity' => 10]);
    }

    public function test_stock_changed_during_count_blocks_finalize_and_only_one_open_count_per_location(): void
    {
        $count = $this->postJson('/api/stock-counts', ['location_id' => $this->store->id])->assertCreated()->json();
        $this->postJson('/api/stock-counts', ['location_id' => $this->store->id])->assertUnprocessable()->assertJsonValidationErrors(['location_id']);

        DB::table('stock_balances')->where('product_id', $this->shirt->id)->where('location_id', $this->store->id)->decrement('quantity', 1); // a sale during counting
        $this->postJson("/api/stock-counts/{$count['id']}/items", ['items' => [
            ['product_id' => $this->shirt->id, 'counted_quantity' => 10], ['product_id' => $this->cap->id, 'counted_quantity' => 5],
        ]])->assertOk();
        $this->postJson("/api/stock-counts/{$count['id']}/finalize")->assertUnprocessable()->assertJsonValidationErrors(['stock']);

        $this->postJson("/api/stock-counts/{$count['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson('/api/stock-counts', ['location_id' => $this->store->id])->assertCreated();
    }

    public function test_cashier_cannot_run_stock_counts(): void
    {
        $cashier = User::query()->create(['name' => 'Kasir SO', 'email' => 'kasir-so@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!', 'is_active' => true]);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/stock-counts', ['location_id' => $this->store->id])->assertForbidden();
        $this->getJson('/api/stock-counts')->assertForbidden();
    }
}
