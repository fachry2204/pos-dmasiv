<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Money-moving actions by cashiers/sales staff need a supervisor who holds the
 * given permission. Owners and Admins holding it approve their own actions.
 */
final class SupervisorApproval
{
    public static function resolve(User $actor, array $data, string $permission): User
    {
        if ($actor->can($permission)) {
            return $actor;
        }
        $approver = User::query()->where('email', (string) ($data['approver_email'] ?? ''))->first();
        if (! $approver || ! Hash::check((string) ($data['approver_password'] ?? ''), $approver->password) || ! $approver->is_active) {
            throw ValidationException::withMessages(['approver_email' => 'Email atau password supervisor tidak sesuai.']);
        }
        if ($approver->id === $actor->id || ! $approver->can($permission)) {
            throw ValidationException::withMessages(['approver_email' => 'Akun ini tidak berwenang menyetujui tindakan tersebut.']);
        }
        return $approver;
    }
}
