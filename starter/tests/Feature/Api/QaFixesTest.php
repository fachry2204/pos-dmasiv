<?php

namespace Tests\Feature\Api;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Event;
use App\Models\Location;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Voucher;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Regression tests for the issues found in the full QA pass (messages, tokens, headers, delete rules, ...). */
final class QaFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Strong-Qa-Password-2026!';

    private Location $store;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        // The SPA page uses @vite(); CI has no built assets, so these tests do not need the manifest.
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->store = Location::query()->create(['code' => 'TOKO-QA', 'name' => 'Toko QA', 'type' => 'main_store', 'is_active' => true]);
        $this->product = Product::query()->create(['sku' => 'QA-001', 'name' => 'Produk QA', 'unit' => 'pcs', 'cost_price' => 5000, 'selling_price' => 10000, 'is_active' => true]);
    }

    private function user(string $role, string $name = null): User
    {
        $name ??= strtolower(str_replace(' ', '', $role));
        $user = User::query()->create(['name' => ucfirst($name), 'username' => $name, 'email' => "{$name}@qa.test", 'password' => self::PASSWORD, 'is_active' => true]);
        $user->assignRole($role);
        return $user;
    }

    private function stock(Product $product, int $quantity): void
    {
        DB::table('stock_balances')->insert(['product_id' => $product->id, 'location_id' => $this->store->id, 'quantity' => $quantity, 'reserved_quantity' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---------- messages & errors
    public function test_validation_messages_are_indonesian_not_translation_keys(): void
    {
        Sanctum::actingAs($this->user('Owner'));
        $response = $this->postJson('/api/products', [])->assertUnprocessable();
        $this->assertSame('SKU wajib diisi.', $response->json('errors.sku.0'));
        $this->assertSame('Harga jual wajib diisi.', $response->json('errors.selling_price.0'));
        $this->postJson('/api/customers', ['name' => 'x', 'email' => 'bukan-email'])->assertJsonPath('errors.email.0', 'Email harus berupa alamat email yang valid.');
        $this->postJson('/api/products', ['sku' => 'QA-001', 'name' => 'x', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2])->assertJsonPath('errors.sku.0', 'SKU sudah dipakai. Gunakan yang lain.');
        $promo = Promotion::query()->create(['code' => 'MSG-1', 'name' => 'Pesan', 'discount_type' => 'fixed', 'applies_to' => 'order', 'discount_value' => 1000, 'is_active' => true]);
        $this->postJson('/api/vouchers', ['promotion_id' => $promo->id, 'expires_at' => now()->subHour()->toDateTimeString()])->assertJsonPath('errors.expires_at.0', 'Masa berlaku harus di masa depan (setelah waktu sekarang).');
        $this->assertStringNotContainsString('validation.', json_encode($this->postJson('/api/events', ['event_code' => 'a b', 'starts_at' => 'x'])->json()));
    }

    public function test_api_errors_are_friendly_json_and_unknown_api_paths_are_404(): void
    {
        Sanctum::actingAs($this->user('Cashier'));
        $this->getJson('/api/users')->assertForbidden()->assertJsonPath('message', 'Anda tidak memiliki akses untuk tindakan ini.');
        $this->getJson('/api/sales/99999')->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.');
        $this->getJson('/api/tidak-ada')->assertNotFound()->assertJsonPath('message', 'Data tidak ditemukan.');
        $this->get('/api/tidak-ada')->assertNotFound();
        $this->get('/dashboard')->assertOk()->assertSee('id="app"', false);
    }

    // ---------- users & auth
    public function test_user_list_and_me_include_username(): void
    {
        $owner = $this->user('Owner');
        $this->user('Cashier', 'kasir9');
        Sanctum::actingAs($owner);
        $names = collect($this->getJson('/api/users')->assertOk()->json())->pluck('username')->all();
        $this->assertContains('kasir9', $names);
        $this->getJson('/api/me')->assertJsonPath('user.username', 'owner');
    }

    public function test_login_token_expires_after_twelve_hours(): void
    {
        $this->user('Cashier', 'kasir');
        $login = $this->postJson('/api/login', ['username' => 'kasir', 'password' => self::PASSWORD])->assertOk();
        $this->assertNotNull($login->json('expires_at'));
        $row = DB::table('personal_access_tokens')->first();
        $this->assertEqualsWithDelta(now()->addHours(12)->timestamp, strtotime((string) $row->expires_at), 120);
        $token = $login->json('token');
        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->travel(11)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->travel(2)->hours();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_user_can_change_own_password_and_other_sessions_are_signed_out(): void
    {
        $user = $this->user('Cashier', 'kasir');
        $a = $this->postJson('/api/login', ['username' => 'kasir', 'password' => self::PASSWORD])->json('token');
        $b = $this->postJson('/api/login', ['username' => 'kasir', 'password' => self::PASSWORD])->json('token');
        $this->withToken($a)->postJson('/api/me/password', ['current_password' => 'salah-banget', 'password' => 'Password-Baru-2026', 'password_confirmation' => 'Password-Baru-2026'])
            ->assertUnprocessable()->assertJsonPath('errors.current_password.0', 'Password saat ini tidak sesuai.');
        $this->withToken($a)->postJson('/api/me/password', ['current_password' => self::PASSWORD, 'password' => 'pendek', 'password_confirmation' => 'pendek'])->assertUnprocessable()->assertJsonValidationErrors(['password']);
        $this->withToken($a)->postJson('/api/me/password', ['current_password' => self::PASSWORD, 'password' => 'Password-Baru-2026', 'password_confirmation' => 'beda'])->assertUnprocessable();
        $this->withToken($a)->postJson('/api/me/password', ['current_password' => self::PASSWORD, 'password' => 'Password-Baru-2026', 'password_confirmation' => 'Password-Baru-2026'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($a)->getJson('/api/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($b)->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/login', ['username' => 'kasir', 'password' => self::PASSWORD])->assertUnprocessable();
        $this->postJson('/api/login', ['username' => 'kasir', 'password' => 'Password-Baru-2026'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_changed', 'user_id' => $user->id]);
    }

    public function test_resetting_a_users_password_signs_that_user_out(): void
    {
        $owner = $this->user('Owner');
        $cashier = $this->user('Cashier', 'kasir');
        $cashier->createToken('x');
        Sanctum::actingAs($owner);
        $this->patchJson("/api/users/{$cashier->id}", ['password' => 'Password-Reset-2026'])->assertOk();
        $this->assertSame(0, $cashier->tokens()->count());
    }

    // ---------- headers
    public function test_security_headers_are_sent_and_php_version_is_hidden(): void
    {
        $response = $this->getJson('/api/health')->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('camera=(self)', $response->headers->get('Permissions-Policy'));
        $this->assertFalse($response->headers->has('X-Powered-By'));
        $this->assertFalse($response->headers->has('Strict-Transport-Security'));
        $secure = $this->withServerVariables(['HTTPS' => 'on'])->getJson('https://localhost/api/health');
        $this->assertStringContainsString('max-age=', (string) $secure->headers->get('Strict-Transport-Security'));
        $this->get('/dashboard')->assertHeader('X-Frame-Options', 'DENY');
    }

    // ---------- supervisor approval
    private function cashierSale(User $cashier): int
    {
        $this->stock($this->product, 10);
        Sanctum::actingAs($cashier);
        return (int) $this->postJson('/api/sales', ['idempotency_key' => 'K-'.uniqid(), 'channel' => 'store', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 10000]]])->assertCreated()->json('id');
    }

    public function test_supervisor_approval_failures_look_the_same_and_lock_after_repeated_attempts(): void
    {
        $this->user('Admin', 'admin');
        $this->user('Sales', 'sales');
        $cashier = $this->user('Cashier', 'kasir');
        $saleId = $this->cashierSale($cashier);
        RateLimiter::clear('supervisor-approval:'.sha1('admin@qa.test'));
        $void = fn (string $email, string $password) => $this->postJson("/api/sales/{$saleId}/void", ['reason' => 'uji persetujuan', 'approver_email' => $email, 'approver_password' => $password]);
        $wrong = $void('admin@qa.test', 'salah')->assertUnprocessable()->json('errors.approver_email.0');
        $unknown = $void('tidak-ada@qa.test', 'x')->json('errors.approver_email.0');
        $notAllowed = $void('sales@qa.test', self::PASSWORD)->json('errors.approver_email.0');
        $this->assertSame($wrong, $unknown);
        $this->assertSame($wrong, $notAllowed, 'a correct password for a non-supervisor must not be distinguishable');
        for ($i = 0; $i < 4; $i++) $void('admin@qa.test', 'salah-'.$i);
        $locked = $void('admin@qa.test', self::PASSWORD)->assertUnprocessable()->json('errors.approver_email.0');
        $this->assertStringContainsString('Terlalu banyak percobaan', $locked);
        RateLimiter::clear('supervisor-approval:'.sha1('admin@qa.test'));
        $void('admin@qa.test', self::PASSWORD)->assertOk();
    }

    public function test_deactivated_supervisor_cannot_approve_a_void(): void
    {
        $admin = $this->user('Admin', 'admin');
        $saleId = $this->cashierSale($this->user('Cashier', 'kasir'));
        $admin->update(['is_active' => false]);
        $this->postJson("/api/sales/{$saleId}/void", ['reason' => 'uji nonaktif', 'approver_email' => 'admin@qa.test', 'approver_password' => self::PASSWORD])->assertUnprocessable();
        $this->assertDatabaseHas('sales', ['id' => $saleId, 'status' => 'completed']);
    }

    // ---------- customer privacy
    public function test_customer_contact_details_are_hidden_from_staff_who_only_look_customers_up(): void
    {
        Customer::query()->create(['customer_code' => 'C-1', 'name' => 'Andi Pratama', 'phone' => '0812', 'email' => 'andi@x.test', 'address' => 'Jl. A', 'birth_date' => '1990-01-01', 'notes' => 'rahasia', 'is_active' => true]);
        Sanctum::actingAs($this->user('Sales'));
        $row = $this->getJson('/api/customers')->assertOk()->json('data.0');
        $this->assertSame('Andi Pratama', $row['name']);
        foreach (['phone', 'email', 'address', 'birth_date', 'notes'] as $field) $this->assertArrayNotHasKey($field, $row);
        $this->getJson('/api/customers?search=0812')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->user('Cashier'));
        $full = $this->getJson('/api/customers?search=0812')->assertOk()->json('data.0');
        $this->assertSame('andi@x.test', $full['email']);
    }

    // ---------- idempotency
    public function test_purchase_idempotency_key_cannot_be_reused_by_another_user_or_with_other_contents(): void
    {
        $owner = $this->user('Owner');
        $admin = $this->user('Admin');
        $supplier = Supplier::query()->create(['code' => 'S1', 'name' => 'Supplier 1', 'is_active' => true]);
        $other = Supplier::query()->create(['code' => 'S2', 'name' => 'Supplier 2', 'is_active' => true]);
        $payload = fn (int $supplierId, int $qty = 1) => ['idempotency_key' => 'PUR-KEY-1', 'supplier_id' => $supplierId, 'location_id' => $this->store->id, 'purchase_date' => now()->toDateString(), 'items' => [['product_id' => $this->product->id, 'quantity' => $qty, 'unit_cost' => 3000]]];
        Sanctum::actingAs($owner);
        $id = $this->postJson('/api/purchases', $payload($supplier->id))->assertCreated()->json('id');
        $this->postJson('/api/purchases', $payload($supplier->id))->assertSuccessful()->assertJsonPath('id', $id);
        $this->postJson('/api/purchases', $payload($supplier->id, 5))->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        Sanctum::actingAs($admin);
        $this->postJson('/api/purchases', $payload($other->id))->assertUnprocessable()->assertJsonValidationErrors(['idempotency_key']);
        $this->assertDatabaseCount('purchases', 1);
    }

    // ---------- limits
    public function test_prices_and_discounts_have_sensible_limits(): void
    {
        Sanctum::actingAs($this->user('Owner'));
        $this->postJson('/api/products', ['sku' => 'HUGE', 'name' => 'x', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 99999999999999999999])->assertUnprocessable()->assertJsonValidationErrors(['selling_price']);
        $this->patchJson("/api/products/{$this->product->id}", ['selling_price' => 1e15])->assertUnprocessable();
        $this->postJson('/api/promotions', ['name' => 'Bad', 'discount_type' => 'percent', 'applies_to' => 'order', 'discount_value' => 500])->assertUnprocessable()->assertJsonPath('errors.discount_value.0', 'Diskon persen tidak boleh lebih dari 100.');
        $this->postJson('/api/promotions', ['name' => 'Ok', 'discount_type' => 'percent', 'applies_to' => 'order', 'discount_value' => 100])->assertCreated();
        $this->postJson('/api/promotions', ['name' => 'Fixed', 'discount_type' => 'fixed', 'applies_to' => 'order', 'discount_value' => 50000])->assertCreated();
    }

    // ---------- closing an empty event
    public function test_event_with_no_stock_left_can_still_be_closed(): void
    {
        $owner = $this->user('Owner');
        Sanctum::actingAs($owner);
        $event = $this->postJson('/api/events', ['event_code' => 'EV-EMPTY', 'name' => 'Event Habis', 'starts_at' => now()->subHour()->toDateTimeString(), 'ends_at' => now()->addDay()->toDateTimeString()])->assertCreated()->json('id');
        $closing = $this->postJson("/api/events/{$event}/closing", ['notes' => 'Semua terjual', 'items' => []])->assertSuccessful()->json('id');
        $this->postJson("/api/event-closings/{$closing}/approve")->assertOk();
        $this->assertSame('closed', Event::query()->find($event)->status);
    }

    // ---------- event edit / delete
    public function test_event_can_be_edited_and_deleted_only_while_untouched(): void
    {
        Sanctum::actingAs($this->user('Owner'));
        $event = $this->postJson('/api/events', ['event_code' => 'EV-EDIT', 'name' => 'Event Lama', 'starts_at' => now()->addDay()->toDateTimeString(), 'ends_at' => now()->addDays(2)->toDateTimeString()])->assertCreated();
        $id = $event->json('id');
        $locationId = $event->json('location_id');
        $this->patchJson("/api/events/{$id}", ['name' => 'Event Baru', 'venue' => 'GBK'])->assertOk()->assertJsonPath('name', 'Event Baru');
        $this->assertSame('Stok Event - Event Baru', Location::query()->find($locationId)->name);
        $this->patchJson("/api/events/{$id}", ['ends_at' => now()->toDateTimeString()])->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);
        $this->deleteJson("/api/events/{$id}")->assertOk();
        $this->assertDatabaseMissing('events', ['id' => $id]);
        $this->assertDatabaseMissing('locations', ['id' => $locationId]);

        $busy = $this->postJson('/api/events', ['event_code' => 'EV-BUSY', 'name' => 'Event Sibuk', 'starts_at' => now()->addDay()->toDateTimeString(), 'ends_at' => now()->addDays(2)->toDateTimeString()])->json();
        DB::table('stock_movements')->insert(['product_id' => $this->product->id, 'location_id' => $busy['location_id'], 'movement_type' => 'purchase_in', 'quantity' => 1, 'created_at' => now()]);
        $this->deleteJson("/api/events/{$busy['id']}")->assertUnprocessable()->assertJsonPath('errors.delete.0', fn ($m) => str_contains($m, 'tidak dapat dihapus'));
        Event::query()->whereKey($busy['id'])->update(['status' => 'closed']);
        $this->patchJson("/api/events/{$busy['id']}", ['name' => 'x'])->assertUnprocessable();
    }

    // ---------- safe delete
    public function test_unused_master_data_can_be_deleted_but_used_data_is_protected(): void
    {
        Sanctum::actingAs($this->user('Owner'));
        $free = Product::query()->create(['sku' => 'FREE-1', 'name' => 'Bebas', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);
        $this->deleteJson("/api/products/{$free->id}")->assertOk();
        $this->assertDatabaseMissing('products', ['id' => $free->id]);
        $this->stock($this->product, 5);
        DB::table('stock_movements')->insert(['product_id' => $this->product->id, 'location_id' => $this->store->id, 'movement_type' => 'purchase_in', 'quantity' => 5, 'created_at' => now()]);
        $this->deleteJson("/api/products/{$this->product->id}")->assertUnprocessable()->assertJsonPath('errors.delete.0', fn ($m) => str_contains($m, 'Produk tidak dapat dihapus') && str_contains($m, 'Nonaktifkan'));
        $this->assertDatabaseHas('products', ['id' => $this->product->id]);

        $emptyCat = Category::query()->create(['name' => 'Kosong', 'is_active' => true]);
        $usedCat = Category::query()->create(['name' => 'Terpakai', 'is_active' => true]);
        $this->product->update(['category_id' => $usedCat->id]);
        $this->deleteJson("/api/categories/{$usedCat->id}")->assertUnprocessable();
        $this->deleteJson("/api/categories/{$emptyCat->id}")->assertOk();

        $supplier = Supplier::query()->create(['code' => 'SDEL', 'name' => 'Hapus Aku', 'is_active' => true]);
        $this->deleteJson("/api/suppliers/{$supplier->id}")->assertOk();
        $customer = Customer::query()->create(['customer_code' => 'C-DEL', 'name' => 'Pelanggan Hapus', 'is_active' => true]);
        $this->deleteJson("/api/customers/{$customer->id}")->assertOk();
        $promo = Promotion::query()->create(['code' => 'DELPROMO', 'name' => 'Promo Hapus', 'discount_type' => 'percent', 'applies_to' => 'order', 'discount_value' => 10, 'is_active' => true]);
        $voucher = Voucher::query()->create(['code' => 'DELVCH', 'promotion_id' => $promo->id, 'is_active' => true]);
        $this->deleteJson("/api/promotions/{$promo->id}")->assertUnprocessable();
        $this->deleteJson("/api/vouchers/{$voucher->id}")->assertOk();
        $this->deleteJson("/api/promotions/{$promo->id}")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.deleted']);
    }

    public function test_delete_requires_the_matching_permission(): void
    {
        $free = Product::query()->create(['sku' => 'FREE-2', 'name' => 'Bebas 2', 'unit' => 'pcs', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true]);
        $customer = Customer::query()->create(['customer_code' => 'C-X', 'name' => 'X', 'is_active' => true]);
        Sanctum::actingAs($this->user('Sales'));
        $this->deleteJson("/api/products/{$free->id}")->assertForbidden();
        $this->deleteJson("/api/customers/{$customer->id}")->assertForbidden();
        Sanctum::actingAs($this->user('Cashier'));
        $this->deleteJson("/api/products/{$free->id}")->assertForbidden();
        $this->deleteJson("/api/customers/{$customer->id}")->assertOk();
    }
}
