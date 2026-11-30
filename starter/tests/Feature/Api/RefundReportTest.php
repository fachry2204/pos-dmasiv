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

final class RefundReportTest extends TestCase
{
    use RefreshDatabase;

    private Product $shirt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner Laporan', 'email' => 'owner-laporan@pos-dmasiv.test', 'password' => 'Strong-Laporan-Password-2026!', 'is_active' => true]);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);
        $store = Location::query()->create(['code' => 'TOKO-RRP', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-RRP', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->shirt->id, 'location_id' => $store->id, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_partial_refund_reduces_revenue_cost_and_quantity_in_the_profit_report(): void
    {
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'RRP-1', 'channel' => 'store', 'items' => [['product_id' => $this->shirt->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 200000]],
        ])->assertCreated()->json();
        $line = $sale['items'][0];
        $this->postJson("/api/sales/{$sale['id']}/refunds", ['reason' => 'Satu kaos cacat', 'method' => 'cash', 'items' => [['sale_item_id' => $line['id'], 'quantity' => 1]]])->assertCreated();

        $this->getJson('/api/reports/profit')->assertOk()
            ->assertJsonPath('summary.revenue', 100000)->assertJsonPath('summary.cost', 40000)
            ->assertJsonPath('summary.gross_profit', 60000)->assertJsonPath('summary.quantity', 1);
        $this->getJson('/api/dashboard?range=month')->assertOk()->assertJsonPath('stats.revenue', 100000);
    }

    public function test_fully_refunded_sale_counts_zero_and_tax_is_reported_net_of_refunds(): void
    {
        DB::table('store_settings')->insert(['key' => 'tax_percent', 'value' => '10', 'created_at' => now(), 'updated_at' => now()]);
        $sale = $this->postJson('/api/sales', [
            'idempotency_key' => 'RRP-2', 'channel' => 'store', 'items' => [['product_id' => $this->shirt->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 110000]],
        ])->assertCreated()->json(); // 100k + 10k tax
        $this->getJson('/api/reports/profit')->assertOk()->assertJsonPath('summary.tax_collected', 10000);

        $line = $sale['items'][0];
        $this->postJson("/api/sales/{$sale['id']}/refunds", ['reason' => 'Batal beli penuh', 'method' => 'cash', 'items' => [['sale_item_id' => $line['id'], 'quantity' => 1]]])
            ->assertCreated()->assertJsonPath('sale_status', 'refunded');

        $this->getJson('/api/reports/profit')->assertOk()
            ->assertJsonPath('summary.revenue', 0)->assertJsonPath('summary.cost', 0)
            ->assertJsonPath('summary.gross_profit', 0)->assertJsonPath('summary.tax_collected', 0);
        $this->getJson('/api/dashboard?range=month')->assertOk()->assertJsonPath('stats.revenue', 0);
    }
}
