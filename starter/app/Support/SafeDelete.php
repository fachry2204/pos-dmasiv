<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master data (products, suppliers, customers, ...) can only be deleted while nothing refers to it.
 * Otherwise the user gets a clear reason and is pointed to "nonaktifkan" instead of a database error.
 */
final class SafeDelete
{
    /** @param array<string, int|bool> $blockers description of the usage => how many records use it */
    public static function guard(string $what, array $blockers): void
    {
        $used = array_keys(array_filter($blockers, fn ($count) => (int) $count > 0));
        if ($used) {
            throw ValidationException::withMessages(['delete' => "{$what} tidak dapat dihapus karena sudah dipakai di ".implode(', ', $used).'. Nonaktifkan saja agar tidak muncul lagi, riwayat tetap aman.']);
        }
    }

    public static function count(string $table, string $column, mixed $value): int
    {
        return DB::table($table)->where($column, $value)->count();
    }

    public static function audit(Request $request, string $action, string $subjectType, int $subjectId, array $before): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $request->user()->id, 'action' => $action, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
            'before_data' => json_encode($before), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'created_at' => now(),
        ]);
    }
}
