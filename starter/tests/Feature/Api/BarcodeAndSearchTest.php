<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\InternalBarcode;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class BarcodeAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Barcode', 'email' => 'owner-barcode@pos-dmasiv.test', 'password' => 'Strong-Barcode-Password-2026!', 'is_active' => true]);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
    }

    public function test_generates_valid_internal_ean13_only_for_products_without_barcode(): void
    {
        $plain = Product::query()->create(['sku' => 'STK-01', 'name' => 'Stiker', 'unit' => 'pcs', 'cost_price' => 1000, 'selling_price' => 3000, 'is_active' => true]);
        $factory = Product::query()->create(['sku' => 'TOPI-01', 'name' => 'Topi', 'barcode' => '8991234567890', 'unit' => 'pcs', 'cost_price' => 1000, 'selling_price' => 3000, 'is_active' => true]);

        $assigned = $this->postJson('/api/products/generate-barcodes', ['product_ids' => [$plain->id, $factory->id]])->assertOk()->json('assigned');
        $this->assertCount(1, $assigned);
        $code = $assigned[0]['barcode'];
        $this->assertStringStartsWith('200', $code);
        $this->assertTrue(InternalBarcode::isValidEan13($code));
        $this->assertDatabaseHas('products', ['id' => $plain->id, 'barcode' => $code]);
        $this->assertDatabaseHas('products', ['id' => $factory->id, 'barcode' => '8991234567890']);

        $this->postJson('/api/products/generate-barcodes', ['product_ids' => [$plain->id]])->assertOk()->assertJsonCount(0, 'assigned');
    }

    public function test_cashier_cannot_generate_barcodes(): void
    {
        $product = Product::query()->create(['sku' => 'X-1', 'name' => 'X', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);
        $cashier = User::query()->create(['name' => 'Kasir', 'email' => 'kasir-barcode@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!', 'is_active' => true]);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/products/generate-barcodes', ['product_ids' => [$product->id]])->assertForbidden();
    }

    public function test_product_search_matches_every_word_in_any_order_including_category(): void
    {
        $apparel = Category::query()->create(['name' => 'Apparel']);
        Product::query()->create(['category_id' => $apparel->id, 'sku' => 'KAOS-HTM-L', 'name' => "Kaos D'MASIV Hitam L", 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);
        Product::query()->create(['sku' => 'KAOS-PTH', 'name' => 'Kaos Putih', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);

        $this->getJson('/api/products?search=hitam%20kaos')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', 'KAOS-HTM-L');
        $this->getJson('/api/products?search=apparel')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/products?search=kaos')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_check_digit_matches_known_ean13(): void
    {
        $this->assertTrue(InternalBarcode::isValidEan13('4006381333931'));
        $this->assertFalse(InternalBarcode::isValidEan13('4006381333932'));
        $this->assertSame('2000000000077', InternalBarcode::forProduct(7));
    }
}
