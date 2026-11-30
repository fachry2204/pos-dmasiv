<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Models\Role;

/**
 * Creates or resets a login account from the server shell. Use it for the first
 * admin on a fresh install, and change the password afterwards.
 */
final class CreateAdminUser extends Command
{
    protected $signature = 'pos:create-admin {username : Login username (letters, digits, dot, dash, underscore)} {password : Initial password, at least 8 characters} {--role=Admin : Role to assign} {--name= : Display name}';
    protected $description = 'Create or reset a user account that signs in with a username.';

    public function handle(): int
    {
        $username = strtolower(trim((string) $this->argument('username')));
        $password = (string) $this->argument('password');
        $role = (string) $this->option('role');

        if (! preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
            $this->error('Username harus 3-60 karakter: huruf kecil, angka, titik, strip, atau garis bawah.');
            return self::FAILURE;
        }
        if (strlen($password) < 8) {
            $this->error('Password minimal 8 karakter.');
            return self::FAILURE;
        }
        if (! Role::query()->where('name', $role)->where('guard_name', 'web')->exists()) {
            $this->error("Role \"{$role}\" tidak ditemukan. Jalankan seeder RolesAndPermissionsSeeder terlebih dahulu.");
            return self::FAILURE;
        }

        $user = User::query()->where('username', $username)->first();
        if (! $user) {
            $email = $username.'@local.invalid';
            $user = User::query()->create([
                'name' => (string) ($this->option('name') ?: Str::headline($username)),
                'username' => $username, 'email' => $email, 'password' => $password, 'is_active' => true,
            ]);
            $this->info("Akun {$username} dibuat.");
        } else {
            $user->update(['password' => $password, 'is_active' => true]);
            $this->info("Akun {$username} sudah ada: password direset dan akun diaktifkan.");
        }
        $user->syncRoles([$role]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->line("Role: {$role}. Segera ganti password setelah login pertama.");
        return self::SUCCESS;
    }
}
