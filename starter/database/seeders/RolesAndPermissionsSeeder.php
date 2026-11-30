<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = [
            'dashboard.view', 'products.view', 'products.manage', 'inventory.view', 'inventory.manage',
            'purchases.manage', 'transfers.manage', 'events.manage', 'pos.store', 'pos.event',
            'sales.view', 'sales.void', 'customers.manage', 'memberships.manage', 'promotions.manage', 'events.close',
            'reports.view', 'expenses.manage', 'users.manage', 'settings.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $rolePermissions = [
            'Owner' => $permissions,
            'Admin' => array_values(array_diff($permissions, ['users.manage'])),
            'Cashier' => ['dashboard.view', 'products.view', 'inventory.view', 'pos.store', 'sales.view', 'customers.manage'],
            'Event Manager' => ['dashboard.view', 'products.view', 'inventory.view', 'transfers.manage', 'events.manage', 'pos.event', 'sales.view', 'reports.view', 'expenses.manage'],
            'Sales' => ['dashboard.view', 'products.view', 'inventory.view', 'pos.event', 'sales.view'],
        ];

        foreach ($rolePermissions as $roleName => $grantedPermissions) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($grantedPermissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
