<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Money-moving actions by cashiers/sales staff need a supervisor who holds the
 * given permission. Owners and Admins holding it approve their own actions.
 *
 * Every failure looks the same (unknown account, wrong password, or an account that may not
 * approve), so the form cannot be used to check whether someone else's password is right,
 * and repeated failures for one supervisor account are locked for a few minutes.
 */
final class SupervisorApproval
{
    private const MAX_FAILURES = 5;
    private const LOCK_SECONDS = 600;
    private const FAILURE_MESSAGE = 'Persetujuan gagal. Periksa email dan password supervisor, atau akun tersebut tidak berwenang menyetujui tindakan ini.';

    public static function resolve(User $actor, array $data, string $permission): User
    {
        if ($actor->can($permission)) {
            return $actor;
        }
        $email = strtolower(trim((string) ($data['approver_email'] ?? '')));
        $key = 'supervisor-approval:'.sha1($email);
        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages(['approver_email' => "Terlalu banyak percobaan persetujuan untuk akun ini. Coba lagi dalam {$minutes} menit."]);
        }
        $approver = $email === '' ? null : User::query()->where('email', $email)->first();
        // Always run a password check so response time does not reveal whether the account exists.
        $passwordOk = Hash::check((string) ($data['approver_password'] ?? ''), $approver?->password ?? '$2y$12$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
        $allowed = $approver && $passwordOk && $approver->is_active && $approver->id !== $actor->id && $approver->can($permission);
        if (! $allowed) {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            throw ValidationException::withMessages(['approver_email' => self::FAILURE_MESSAGE]);
        }
        RateLimiter::clear($key);

        return $approver;
    }
}
