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

final class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_notifications_show_low_stock_and_open_counts_by_permission(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::query()->create(['name' => 'Owner Notif', 'email' => 'owner-notif@pos-dmasiv.test', 'password' => 'Strong-Notif-Password-2026!', 'is_active' => true]);
        $owner->assignRole('Owner');
        $store = Location::query()->create(['code' => 'TOKO-NT', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $low = Product::query()->create(['sku' => 'LOW-NT', 'name' => 'Stiker', 'unit' => 'pcs', 'cost_price' => 1000, 'selling_price' => 3000, 'low_stock_threshold' => 5, 'is_active' => true]);
        $ok = Product::query()->create(['sku' => 'OK-NT', 'name' => 'Gantungan', 'unit' => 'pcs', 'cost_price' => 1000, 'selling_price' => 3000, 'low_stock_threshold' => 5, 'is_active' => true]);
        DB::table('stock_balances')->insert([
            ['product_id' => $low->id, 'location_id' => $store->id, 'quantity' => 3, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $ok->id, 'location_id' => $store->id, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('sections.low_stock.count', 1)
            ->assertJsonPath('sections.low_stock.items.0.sku', 'LOW-NT')
            ->assertJsonPath('total', 1);

        $cashier = User::query()->create(['name' => 'Kasir Notif', 'email' => 'kasir-notif@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!', 'is_active' => true]);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->getJson('/api/notifications')->assertOk()->assertJsonMissingPath('sections.overdue_payables')->assertJsonMissingPath('sections.open_stock_counts');
    }
}
