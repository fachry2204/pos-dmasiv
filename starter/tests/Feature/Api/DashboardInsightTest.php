<?php

namespace Tests\Feature\Api;

use App\Models\Event;
use App\Models\EventAssignment;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class DashboardInsightTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Product $shirt;
    private Product $cap;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Insight', 'email' => 'owner-insight@pos-dmasiv.test', 'password' => 'Strong-Insight-Password-2026!', 'is_active' => true]);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
        $store = Location::query()->create(['code' => 'TOKO-IN', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $eventLocation = Location::query()->create(['code' => 'EVT-IN', 'name' => 'Stok Event', 'type' => 'event', 'is_active' => true]);
        $this->event = Event::query()->create(['location_id' => $eventLocation->id, 'event_code' => 'KONSER-1', 'name' => 'Konser Jakarta', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(), 'status' => 'active', 'manager_id' => $this->owner->id]);
        EventAssignment::query()->create(['event_id' => $this->event->id, 'user_id' => $this->owner->id, 'assignment_role' => 'manager']);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-IN', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        $this->cap = Product::query()->create(['sku' => 'TOPI-IN', 'name' => 'Topi', 'unit' => 'pcs', 'cost_price' => 10000, 'selling_price' => 50000, 'is_active' => true]);
        foreach ([$store->id, $eventLocation->id] as $loc) {
            foreach ([$this->shirt, $this->cap] as $p) {
                DB::table('stock_balances')->insert(['product_id' => $p->id, 'location_id' => $loc, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function test_insights_compare_periods_and_rank_products_events_and_payments(): void
    {
        $old = $this->sale('IN-OLD', 'store', [[$this->shirt, 1]], [['cash', 100000]]);
        DB::table('sales')->where('id', $old)->update(['completed_at' => now()->subDays(8)]); // previous 7-day window

        $this->sale('IN-1', 'store', [[$this->shirt, 2]], [['qris', 200000]]);
        $this->sale('IN-2', 'event', [[$this->cap, 2]], [['cash', 120000]]); // 100k + 20k change

        $data = $this->getJson('/api/dashboard/insights?range=week')->assertOk()->json();
        $this->assertEquals(300000, $data['summary']['revenue']);
        $this->assertSame(2, $data['summary']['transactions']);
        $this->assertEquals(200.0, $data['summary']['revenue_change']);
        $this->assertEquals(200000, $data['summary']['gross_profit']);
        $this->assertEquals(66.7, $data['channels']['store']['share']);

        $payments = collect($data['payments'])->keyBy('method');
        $this->assertEquals(200000, $payments['qris']['amount']);
        $this->assertEquals(100000, $payments['cash']['amount']); // change excluded

        $this->assertSame('Kaos', $data['top_products'][0]['name']);
        $this->assertSame('Konser Jakarta', $data['events'][0]['name']);
        $this->assertEquals(100000, $data['events'][0]['revenue']);
        $this->assertSame('event', $data['insights'][2]['type']);
        $this->assertStringContainsString('Konser Jakarta', $data['insights'][2]['title']);
    }

    public function test_cashier_sees_insights_without_profit_figures(): void
    {
        $this->sale('IN-3', 'store', [[$this->shirt, 1]], [['cash', 100000]]);
        $cashier = User::query()->create(['name' => 'Kasir Insight', 'email' => 'kasir-insight@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!', 'is_active' => true]);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $data = $this->getJson('/api/dashboard/insights?range=today')->assertOk()->json();
        $this->assertNull($data['summary']['gross_profit']);
        $this->assertNull($data['top_products'][0]['margin_percent']);
    }

    private function sale(string $key, string $channel, array $lines, array $payments): int
    {
        $payload = [
            'idempotency_key' => $key, 'channel' => $channel,
            'items' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'quantity' => $l[1]], $lines),
            'payments' => array_map(fn ($p) => ['method' => $p[0], 'amount' => $p[1]], $payments),
        ];
        if ($channel === 'event') $payload['event_id'] = $this->event->id;
        return $this->postJson('/api/sales', $payload)->assertCreated()->json('id');
    }
}
