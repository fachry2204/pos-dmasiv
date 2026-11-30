<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Each row is an endpoint and the roles allowed to reach it. Everything else
 * must get 403, so a new route that forgets its permission check fails here.
 */
final class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const ROLES = ['Owner', 'Admin', 'Event Manager', 'Cashier', 'Sales'];

    private const MATRIX = [
        'GET /api/users' => ['Owner'],
        'GET /api/roles' => ['Owner'],
        'GET /api/settings' => ['Owner', 'Admin'],
        'GET /api/audit-logs' => ['Owner', 'Admin'],
        'GET /api/stock-counts' => ['Owner', 'Admin'],
        'GET /api/purchases' => ['Owner', 'Admin'],
        'GET /api/supplier-payables' => ['Owner', 'Admin'],
        'GET /api/expenses' => ['Owner', 'Admin', 'Event Manager'],
        'GET /api/reports/profit' => ['Owner', 'Admin', 'Event Manager'],
        'GET /api/products' => ['Owner', 'Admin', 'Event Manager', 'Cashier', 'Sales'],
        'GET /api/notifications' => ['Owner', 'Admin', 'Event Manager', 'Cashier', 'Sales'],
        'GET /api/store-profile' => ['Owner', 'Admin', 'Event Manager', 'Cashier', 'Sales'],
    ];

    public function test_each_role_reaches_exactly_the_endpoints_it_is_meant_to(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $users = [];
        foreach (self::ROLES as $role) {
            $user = User::query()->create(['name' => $role, 'email' => strtolower(str_replace(' ', '-', $role)).'@pos-dmasiv.test', 'password' => 'Strong-Matrix-Password-2026!', 'is_active' => true]);
            $user->assignRole($role);
            $users[$role] = $user;
        }

        $failures = [];
        foreach (self::MATRIX as $route => $allowed) {
            [$method, $uri] = explode(' ', $route, 2);
            foreach ($users as $role => $user) {
                Sanctum::actingAs($user);
                $status = $this->json($method, $uri)->getStatusCode();
                $expected = in_array($role, $allowed, true) ? 200 : 403;
                if ($status !== $expected) {
                    $failures[] = "{$role} {$route}: expected {$expected}, got {$status}";
                }
                $this->app['auth']->forgetGuards();
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }
}
