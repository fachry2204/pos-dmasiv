<?php

namespace Tests\Feature\Api;

use App\Models\Event;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class ExpenseReportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private Product $shirt;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::query()->create(['name' => 'Owner Expense', 'email' => 'owner-expense@pos-dmasiv.test', 'password' => 'Strong-Expense-Password-2026!']);
        $this->owner->assignRole('Owner');
        Sanctum::actingAs($this->owner);
        $store = Location::query()->create(['code' => 'TOKO-EXP', 'name' => 'Toko Utama', 'type' => 'main_store', 'is_active' => true]);
        $eventLocation = Location::query()->create(['code' => 'EVT-EXP', 'name' => 'Stok Event Expo', 'type' => 'event', 'is_active' => true]);
        $this->event = Event::query()->create([
            'location_id' => $eventLocation->id, 'event_code' => 'EXPO-1', 'name' => 'Expo Bandung', 'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(), 'status' => 'active', 'manager_id' => $this->owner->id,
        ]);
        \App\Models\EventAssignment::query()->create(['event_id' => $this->event->id, 'user_id' => $this->owner->id, 'assignment_role' => 'manager']);
        $this->shirt = Product::query()->create(['sku' => 'KAOS-EXP', 'name' => 'Kaos', 'unit' => 'pcs', 'cost_price' => 40000, 'selling_price' => 100000, 'is_active' => true]);
        DB::table('stock_balances')->insert(['product_id' => $this->shirt->id, 'location_id' => $store->id, 'quantity' => 50, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_balances')->insert(['product_id' => $this->shirt->id, 'location_id' => $eventLocation->id, 'quantity' => 20, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_net_profit_subtracts_store_and_event_expenses_by_scope(): void
    {
        $this->sale('EXP-S1', 'store', 2);   // revenue 200.000, cost 80.000, gross 120.000
        $this->sale('EXP-E1', 'event', 1);   // revenue 100.000, cost 40.000, gross 60.000

        $this->postJson('/api/expenses', ['category' => 'Sewa', 'description' => 'Sewa booth', 'amount' => 50000, 'expense_date' => now()->toDateString(), 'event_id' => $this->event->id])
            ->assertCreated()->assertJsonPath('event.event_code', 'EXPO-1');
        $this->postJson('/api/expenses', ['category' => 'Listrik', 'description' => 'Listrik toko', 'amount' => 30000, 'expense_date' => now()->toDateString()])
            ->assertCreated();

        $this->getJson('/api/reports/profit')->assertOk()
            ->assertJsonPath('summary.operating_expenses', 80000)
            ->assertJsonPath('summary.gross_profit', 180000)
            ->assertJsonPath('summary.net_profit', 100000);

        $this->getJson('/api/reports/profit?channel=event')->assertOk()
            ->assertJsonPath('summary.operating_expenses', 50000)->assertJsonPath('summary.net_profit', 10000);
        $this->getJson('/api/reports/profit?channel=store')->assertOk()
            ->assertJsonPath('summary.operating_expenses', 30000)->assertJsonPath('summary.net_profit', 90000);

        $rows = collect($this->getJson('/api/reports/profit?group_by=event')->assertOk()->json('rows'))->keyBy('label');
        $this->assertEquals(50000, $rows['Expo Bandung']['operating_expenses']);
        $this->assertEquals(10000, $rows['Expo Bandung']['net_profit']);
        $this->assertEquals(90000, $rows['Toko Utama']['net_profit']);
    }

    public function test_expense_can_be_deleted_and_cashier_cannot_record_it(): void
    {
        $expense = $this->postJson('/api/expenses', ['category' => 'Transport', 'description' => 'Ojek', 'amount' => 20000, 'expense_date' => now()->toDateString()])->json();
        $this->deleteJson('/api/expenses/'.$expense['id'])->assertOk();
        $this->assertDatabaseMissing('expenses', ['id' => $expense['id']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'expense.deleted']);

        $cashier = User::query()->create(['name' => 'Kasir Expense', 'email' => 'kasir-expense@pos-dmasiv.test', 'password' => 'Strong-Cashier-Password-2026!']);
        $cashier->assignRole('Cashier');
        Sanctum::actingAs($cashier);
        $this->postJson('/api/expenses', ['category' => 'Lain', 'description' => 'Coba', 'amount' => 1000, 'expense_date' => now()->toDateString()])->assertForbidden();
        $this->getJson('/api/expenses')->assertForbidden();
    }

    private function sale(string $key, string $channel, int $qty): void
    {
        $payload = [
            'idempotency_key' => $key, 'channel' => $channel,
            'items' => [['product_id' => $this->shirt->id, 'quantity' => $qty]],
            'payments' => [['method' => 'cash', 'amount' => $qty * 100000]],
        ];
        if ($channel === 'event') $payload['event_id'] = $this->event->id;
        $this->postJson('/api/sales', $payload)->assertCreated();
    }
}
