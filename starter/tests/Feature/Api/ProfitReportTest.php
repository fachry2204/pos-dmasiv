<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProfitReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Product $shirt;
    private Product $cap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Report', 'email' => 'owner-report@pos-dmasiv.test', 'password' => 'Strong-Report-Password-2026!']);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
        $store = Location::query()->create(['code' => 'TOKO-RPT', 'name' => 'Toko Report', 'type' => 'main_store', 'is_active' => true]);
        $apparel = Category::query()->create(['name' => 'Apparel']);
        $this->shirt = Product::query()->create(['category_id' => $apparel->id, 'sku' => 'KAOS-01', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        $this->cap = Product::query()->create(['sku' => 'TOPI-01', 'name' => '=Topi', 'unit' => 'pcs', 'cost_price' => 15000, 'selling_price' => 25000, 'is_active' => true]);
        foreach ([$this->shirt, $this->cap] as $product) {
            DB::table('stock_balances')->insert(['product_id' => $product->id, 'location_id' => $store->id, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function test_profit_uses_cost_snapshot_and_excludes_voided_sales(): void
    {
        $this->sell('RPT-1', [[$this->shirt, 2], [$this->cap, 4]], 300000);   // revenue 300k, cost 140k
        $voided = $this->sell('RPT-2', [[$this->shirt, 1]], 100000);
        $this->postJson("/api/sales/{$voided['id']}/void", ['reason' => 'Uji pembatalan'])->assertOk();

        // Changing the cost price later must not rewrite historical profit.
        $this->shirt->update(['cost_price' => 90000]);

        $response = $this->getJson('/api/reports/profit')->assertOk()
            ->assertJsonPath('summary.revenue', 300000)->assertJsonPath('summary.cost', 140000)
            ->assertJsonPath('summary.gross_profit', 160000)->assertJsonPath('summary.transactions', 1)
            ->assertJsonPath('summary.voided_count', 1)->assertJsonPath('summary.voided_amount', 100000);
        $this->assertEqualsWithDelta(53.33, $response->json('summary.margin_percent'), 0.01);

        $rows = collect($response->json('rows'))->keyBy('code');
        $this->assertSame(120000, (int) $rows['KAOS-01']['gross_profit']);
        $this->assertSame(40000, (int) $rows['TOPI-01']['gross_profit']);

        $this->getJson('/api/reports/profit?group_by=category')->assertOk()
            ->assertJsonFragment(['label' => 'Apparel'])->assertJsonFragment(['label' => 'Tanpa kategori']);
        $this->getJson('/api/reports/profit?group_by=sales_person')->assertOk()->assertJsonPath('rows.0.label', 'Owner Report');
        $this->getJson('/api/reports/profit?group_by=day')->assertOk()->assertJsonPath('rows.0.label', now()->toDateString());
        $this->getJson('/api/reports/profit?group_by=event')->assertOk()->assertJsonPath('rows.0.label', 'Toko Utama');
    }

    public function test_csv_export_neutralizes_formula_cells(): void
    {
        $this->sell('RPT-3', [[$this->cap, 1]], 25000);
        $csv = $this->get('/api/reports/profit?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=Topi", $csv);
        $this->assertStringContainsString('Laba Kotor', $csv);
    }

    public function test_cashier_cannot_view_profit_report(): void
    {
        $cashier = User::query()->create(['name' => 'Kasir', 'email' => 'kasir-report@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!']);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->getJson('/api/reports/profit')->assertForbidden();
    }

    private function sell(string $key, array $lines, int $amount): array
    {
        return $this->postJson('/api/sales', [
            'idempotency_key' => $key, 'channel' => 'store',
            'items' => array_map(fn ($line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
            'payments' => [['method' => 'cash', 'amount' => $amount]],
        ])->assertCreated()->json();
    }
}
