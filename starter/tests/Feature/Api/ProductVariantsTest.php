<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ProductVariantsTest extends TestCase
{
    use RefreshDatabase;

    private Location $store;
    private Category $apparel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner', 'username' => 'owner', 'email' => 'owner@v.test', 'password' => 'Strong-Variant-Password-2026!', 'is_active' => true]);
        $owner->assignRole('Owner');
        Sanctum::actingAs($owner);
        $this->store = Location::query()->create(['code' => 'TOKO-V', 'name' => 'Toko V', 'type' => 'main_store', 'is_active' => true]);
        $this->apparel = Category::query()->create(['name' => 'Apparel', 'is_active' => true]);
    }

    private function payload(array $override = []): array
    {
        return array_replace([
            'has_variants' => true, 'name' => "Kaos D'Masiv Tour", 'sku' => 'KAOS-TOUR', 'category_id' => $this->apparel->id, 'unit' => 'pcs', 'low_stock_threshold' => 5,
            'options' => [['name' => 'Warna', 'values' => ['Hitam', 'Putih']], ['name' => 'Ukuran', 'values' => ['S', 'M']]],
            'variants' => [
                ['values' => ['Warna' => 'Hitam', 'Ukuran' => 'S'], 'sku' => 'KAOS-HTM-S', 'cost_price' => 60000, 'selling_price' => 100000, 'event_price' => 80000],
                ['values' => ['Warna' => 'Hitam', 'Ukuran' => 'M'], 'sku' => 'KAOS-HTM-M', 'cost_price' => 60000, 'selling_price' => 110000],
                ['values' => ['Warna' => 'Putih', 'Ukuran' => 'S'], 'sku' => 'KAOS-PTH-S', 'cost_price' => 58000, 'selling_price' => 95000],
            ],
        ], $override);
    }

    private function create(array $override = []): array
    {
        return $this->postJson('/api/products', $this->payload($override))->assertCreated()->json();
    }

    private function stock(Product|int $product, int $quantity): void
    {
        $id = $product instanceof Product ? $product->id : $product;
        DB::table('stock_balances')->insert(['product_id' => $id, 'location_id' => $this->store->id, 'quantity' => $quantity, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_group_with_variants_is_created_with_own_sku_barcode_prices_and_derived_names(): void
    {
        $group = $this->create();
        $this->assertCount(3, $group['variants']);
        $this->assertSame('0.00', $group['selling_price']);
        $first = Product::query()->where('sku', 'KAOS-HTM-S')->first();
        $this->assertSame("Kaos D'Masiv Tour — Hitam / S", $first->name);
        $this->assertSame('Hitam / S', $first->variant_label);
        $this->assertSame(['Warna' => 'Hitam', 'Ukuran' => 'S'], $first->variant_values);
        $this->assertSame($group['id'], $first->parent_id);
        $this->assertSame('100000.00', $first->selling_price);
        $this->assertSame($this->apparel->id, $first->category_id);
        $this->assertMatchesRegularExpression('/^200\d{9}\d$/', $first->barcode);
        $this->assertSame(3, Product::query()->whereNotNull('barcode')->where('parent_id', $group['id'])->distinct()->count('barcode'));
        $this->assertTrue(Product::query()->find($group['id'])->isGroup());
    }

    public function test_product_list_hides_group_rows_unless_asked_for_them(): void
    {
        $group = $this->create();
        Product::query()->create(['sku' => 'TOPI-1', 'name' => 'Topi', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);
        $plain = collect($this->getJson('/api/products?per_page=100')->assertOk()->json('data'));
        $this->assertNotContains($group['id'], $plain->pluck('id')->all());
        $this->assertCount(4, $plain);
        $this->assertSame($group['id'], $plain->firstWhere('sku', 'KAOS-HTM-S')['parent_id']);
        $this->assertSame("Kaos D'Masiv Tour", $plain->firstWhere('sku', 'KAOS-HTM-S')['parent']['name']);
        $all = collect($this->getJson('/api/products?per_page=100&with_groups=1')->json('data'));
        $this->assertContains($group['id'], $all->pluck('id')->all());
        $this->assertCount(5, $all);
        $this->assertSame(1, collect($this->getJson('/api/dashboard')->json())->get('stats')['active_products'] > 0 ? 1 : 0);
        $this->assertSame(4, $this->getJson('/api/dashboard')->json('stats.active_products'));
        $this->assertCount(1, $this->getJson('/api/products?search=putih')->json('data'));
        $this->assertCount(2, $this->getJson('/api/products?search=kaos+hitam')->json('data'));
    }

    public function test_variant_validation_is_strict_and_in_indonesian(): void
    {
        $this->create();
        $dupInside = $this->payload(['sku' => 'KAOS-2']);
        $dupInside['variants'][1]['sku'] = 'KAOS-HTM-S';
        $this->postJson('/api/products', $dupInside)->assertUnprocessable()->assertJsonValidationErrors(['variants']);
        $taken = $this->payload(['sku' => 'KAOS-3']);
        $message = $this->postJson('/api/products', $taken)->assertUnprocessable()->json('errors.variants.0');
        $this->assertMatchesRegularExpression('/^SKU KAOS-(HTM-S|HTM-M|PTH-S) sudah dipakai produk lain\.$/', $message);
        $badValue = $this->payload(['sku' => 'KAOS-4']);
        foreach ($badValue['variants'] as $i => $v) $badValue['variants'][$i]['sku'] = "X4-{$i}";
        $badValue['variants'][0]['values']['Warna'] = 'Ungu';
        $this->postJson('/api/products', $badValue)->assertUnprocessable()->assertJsonValidationErrors(['variants']);
        $sameCombo = $this->payload(['sku' => 'KAOS-5']);
        foreach ($sameCombo['variants'] as $i => $v) $sameCombo['variants'][$i]['sku'] = "X5-{$i}";
        $sameCombo['variants'][1]['values'] = $sameCombo['variants'][0]['values'];
        $this->postJson('/api/products', $sameCombo)->assertUnprocessable()->assertJsonPath('errors.variants.0', 'Kombinasi Hitam / S muncul lebih dari sekali.');
        $negative = $this->payload(['sku' => 'KAOS-6']);
        foreach ($negative['variants'] as $i => $v) $negative['variants'][$i]['sku'] = "X6-{$i}";
        $negative['variants'][0]['selling_price'] = -5;
        $response = $this->postJson('/api/products', $negative)->assertUnprocessable();
        $this->assertStringNotContainsString('validation.', json_encode($response->json()));
        $this->postJson('/api/products', $this->payload(['sku' => 'KAOS-7', 'options' => []]))->assertUnprocessable()->assertJsonValidationErrors(['options']);
        $this->assertSame(4, Product::query()->count());
    }

    public function test_group_rows_cannot_be_sold_bought_stocked_or_labelled(): void
    {
        $group = $this->create();
        $supplier = Supplier::query()->create(['code' => 'S1', 'name' => 'S', 'is_active' => true]);
        $this->postJson('/api/sales', ['idempotency_key' => 'G1', 'channel' => 'store', 'items' => [['product_id' => $group['id'], 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 1000]]])->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_id']);
        $this->postJson('/api/inventory/adjustments', ['product_id' => $group['id'], 'location_id' => $this->store->id, 'direction' => 'in', 'quantity' => 1, 'movement_type' => 'opening_balance', 'notes' => 'x'])->assertUnprocessable();
        $this->postJson('/api/purchases', ['idempotency_key' => 'GP', 'supplier_id' => $supplier->id, 'location_id' => $this->store->id, 'purchase_date' => now()->toDateString(), 'items' => [['product_id' => $group['id'], 'quantity' => 1, 'unit_cost' => 1]]])->assertUnprocessable();
        $this->postJson('/api/products/generate-barcodes', ['product_ids' => [$group['id']]])->assertOk()->assertJsonCount(0, 'assigned');
        $this->assertNull(Product::query()->find($group['id'])->barcode);
    }

    public function test_each_variant_has_its_own_stock_price_and_report_line(): void
    {
        $this->create();
        $s = Product::query()->where('sku', 'KAOS-HTM-S')->first();
        $m = Product::query()->where('sku', 'KAOS-HTM-M')->first();
        $this->stock($s, 5);
        $this->stock($m, 8);
        $sale = fn (string $key, Product $p, int $qty, int $pay) => $this->postJson('/api/sales', ['idempotency_key' => $key, 'channel' => 'store', 'items' => [['product_id' => $p->id, 'quantity' => $qty]], 'payments' => [['method' => 'cash', 'amount' => $pay]]]);
        $sale('V1', $s, 2, 200000)->assertCreated()->assertJsonPath('grand_total', '200000.00');
        $sale('V2', $m, 1, 110000)->assertCreated()->assertJsonPath('grand_total', '110000.00');
        $this->assertSame(3, (int) DB::table('stock_balances')->where('product_id', $s->id)->value('quantity'));
        $this->assertSame(7, (int) DB::table('stock_balances')->where('product_id', $m->id)->value('quantity'));
        $sale('V3', $s, 4, 400000)->assertUnprocessable();
        $today = now()->toDateString();
        $perVariant = $this->getJson("/api/reports/profit?from={$today}&to={$today}&group_by=product")->assertOk()->json('rows');
        $this->assertCount(2, $perVariant);
        $grouped = $this->getJson("/api/reports/profit?from={$today}&to={$today}&group_by=product_group")->assertOk()->json('rows');
        $this->assertCount(1, $grouped);
        $this->assertSame("Kaos D'Masiv Tour", $grouped[0]['label']);
        $this->assertSame(310000.0, (float) $grouped[0]['revenue']);
        $this->assertSame(3, $grouped[0]['quantity']);
    }

    public function test_group_update_renames_variants_adds_new_ones_and_changes_prices(): void
    {
        $group = $this->create();
        $s = Product::query()->where('sku', 'KAOS-HTM-S')->first();
        $this->patchJson("/api/products/{$group['id']}", ['name' => 'Kaos Festival'])->assertOk();
        $this->assertSame('Kaos Festival — Hitam / S', $s->refresh()->name);
        $payload = $this->payload(['name' => 'Kaos Festival', 'options' => [['name' => 'Warna', 'values' => ['Hitam', 'Putih']], ['name' => 'Ukuran', 'values' => ['S', 'M', 'XL']]]]);
        $payload['variants'] = [
            ['id' => $s->id, 'values' => ['Warna' => 'Hitam', 'Ukuran' => 'S'], 'sku' => 'KAOS-HTM-S', 'cost_price' => 61000, 'selling_price' => 105000],
            ['values' => ['Warna' => 'Hitam', 'Ukuran' => 'XL'], 'sku' => 'KAOS-HTM-XL', 'cost_price' => 65000, 'selling_price' => 120000],
        ];
        $response = $this->patchJson("/api/products/{$group['id']}", $payload)->assertOk();
        $this->assertCount(4, $response->json('variants'));
        $this->assertSame('105000.00', $s->refresh()->selling_price);
        $xl = Product::query()->where('sku', 'KAOS-HTM-XL')->first();
        $this->assertSame('Kaos Festival — Hitam / XL', $xl->name);
        $this->assertNotNull($xl->barcode);
        $again = $payload;
        $again['variants'] = [['values' => ['Warna' => 'Hitam', 'Ukuran' => 'XL'], 'sku' => 'KAOS-DUP-XL', 'cost_price' => 1, 'selling_price' => 2]];
        $this->patchJson("/api/products/{$group['id']}", $again)->assertUnprocessable()->assertJsonPath('errors.variants.0', 'Varian Hitam / XL sudah ada.');
        $foreign = $this->create(['name' => 'Jaket', 'sku' => 'JKT', 'variants' => [['values' => ['Warna' => 'Hitam', 'Ukuran' => 'S'], 'sku' => 'JKT-HTM-S', 'cost_price' => 1, 'selling_price' => 2]]]);
        $steal = $payload;
        $steal['variants'] = [['id' => $foreign['variants'][0]['id'], 'values' => ['Warna' => 'Hitam', 'Ukuran' => 'S'], 'sku' => 'STEAL', 'cost_price' => 1, 'selling_price' => 2]];
        $this->patchJson("/api/products/{$group['id']}", $steal)->assertUnprocessable();
        // deactivating the group switches its variants off; reactivating switches them on
        $this->patchJson("/api/products/{$group['id']}", ['is_active' => false])->assertOk();
        $this->assertSame(0, Product::query()->where('parent_id', $group['id'])->where('is_active', true)->count());
        $this->patchJson("/api/products/{$group['id']}", ['is_active' => true])->assertOk();
        $this->assertSame(4, Product::query()->where('parent_id', $group['id'])->where('is_active', true)->count());
    }

    public function test_existing_product_with_stock_and_sales_becomes_a_variant_without_losing_history(): void
    {
        $product = Product::query()->create(['category_id' => $this->apparel->id, 'sku' => 'KAOS-01', 'barcode' => '2000000000015', 'name' => 'Kaos D Masiv', 'unit' => 'pcs', 'cost_price' => 60000, 'selling_price' => 100000, 'low_stock_threshold' => 5, 'is_active' => true]);
        $this->stock($product, 10);
        $this->postJson('/api/sales', ['idempotency_key' => 'OLD-1', 'channel' => 'store', 'items' => [['product_id' => $product->id, 'quantity' => 2]], 'payments' => [['method' => 'cash', 'amount' => 200000]]])->assertCreated();
        $payload = [
            'has_variants' => true, 'sku' => 'KAOS-GRUP',
            'options' => [['name' => 'Warna', 'values' => ['Hitam', 'Putih']], ['name' => 'Ukuran', 'values' => ['L']]],
            'variants' => [
                ['id' => $product->id, 'values' => ['Warna' => 'Hitam', 'Ukuran' => 'L'], 'sku' => 'KAOS-01', 'barcode' => '2000000000015', 'cost_price' => 60000, 'selling_price' => 100000],
                ['values' => ['Warna' => 'Putih', 'Ukuran' => 'L'], 'sku' => 'KAOS-PTH-L', 'cost_price' => 58000, 'selling_price' => 95000],
            ],
        ];
        $missing = $payload; $missing['variants'] = [$payload['variants'][1]];
        $this->patchJson("/api/products/{$product->id}", $missing)->assertUnprocessable()->assertJsonValidationErrors(['variants']);
        $response = $this->patchJson("/api/products/{$product->id}", $payload)->assertOk();
        $product->refresh();
        $this->assertSame($response->json('id'), $product->parent_id);
        $this->assertSame('Kaos D Masiv — Hitam / L', $product->name);
        $this->assertSame('KAOS-01', $product->sku);
        $this->assertSame('2000000000015', $product->barcode);
        $this->assertSame(8, (int) DB::table('stock_balances')->where('product_id', $product->id)->value('quantity'));
        $this->assertSame(1, DB::table('sale_items')->where('product_id', $product->id)->count());
        $this->assertSame('Kaos D Masiv', Product::query()->find($response->json('id'))->name);
        $this->assertSame(2, Product::query()->where('parent_id', $response->json('id'))->count());
        $this->patchJson("/api/products/{$product->id}", $payload)->assertUnprocessable()->assertJsonPath('errors.variants.0', 'Ubah daftar varian lewat produk induknya, bukan lewat varian ini.');
        $this->patchJson("/api/products/{$product->id}", ['selling_price' => 105000, 'name' => 'diabaikan'])->assertOk()->assertJsonPath('name', 'Kaos D Masiv — Hitam / L');
    }

    public function test_deleting_variants_and_groups_is_protected_when_used(): void
    {
        $free = $this->create(['name' => 'Gelang', 'sku' => 'GLG', 'variants' => [
            ['values' => ['Warna' => 'Hitam', 'Ukuran' => 'S'], 'sku' => 'GLG-1', 'cost_price' => 1, 'selling_price' => 2],
            ['values' => ['Warna' => 'Putih', 'Ukuran' => 'S'], 'sku' => 'GLG-2', 'cost_price' => 1, 'selling_price' => 2],
        ]]);
        $this->deleteJson('/api/products/'.$free['variants'][0]['id'])->assertOk()->assertJsonPath('message', 'Produk dihapus.');
        $this->assertDatabaseHas('products', ['id' => $free['id']]);
        $this->deleteJson('/api/products/'.$free['variants'][1]['id'])->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $free['id']]);

        $used = $this->create();
        $s = Product::query()->where('sku', 'KAOS-HTM-S')->first();
        DB::table('stock_movements')->insert(['product_id' => $s->id, 'location_id' => $this->store->id, 'movement_type' => 'purchase_in', 'quantity' => 1, 'created_at' => now()]);
        $this->deleteJson("/api/products/{$used['id']}")->assertUnprocessable()->assertJsonPath('errors.delete.0', fn ($m) => str_contains($m, 'Varian Hitam / S tidak dapat dihapus'));
        $this->assertSame(3, Product::query()->where('parent_id', $used['id'])->count());
        DB::table('stock_movements')->where('product_id', $s->id)->delete();
        $this->deleteJson("/api/products/{$used['id']}")->assertOk();
        $this->assertSame(0, Product::query()->count());
    }

    public function test_only_product_managers_can_create_or_change_variants(): void
    {
        $group = $this->create();
        $cashier = User::query()->create(['name' => 'Kasir', 'username' => 'kasir', 'email' => 'kasir@v.test', 'password' => 'Strong-Variant-Password-2026!', 'is_active' => true]);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/products', $this->payload(['sku' => 'NOPE']))->assertForbidden();
        $this->patchJson("/api/products/{$group['id']}", ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/api/products/{$group['id']}")->assertForbidden();
        $this->getJson('/api/products?with_groups=1')->assertOk();
    }
}
