<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Key/value store configuration. Missing keys fall back to the defaults below. */
final class StoreSettingsService
{
    public const DEFAULTS = [
        'store_name' => 'POS-DMASIV',
        'store_address' => '',
        'store_phone' => '',
        'receipt_footer' => 'Terima kasih atas kunjungan Anda!',
        'tax_percent' => '0',
        'points_redeem_rate' => '1000',
    ];

    public function all(): array
    {
        $stored = DB::table('store_settings')->pluck('value', 'key')->all();
        return array_merge(self::DEFAULTS, array_intersect_key($stored, self::DEFAULTS));
    }

    public function get(string $key): string
    {
        return (string) (DB::table('store_settings')->where('key', $key)->value('value') ?? self::DEFAULTS[$key] ?? '');
    }

    public function decimal(string $key): float
    {
        return (float) $this->get($key);
    }

    public function put(string $key, string $value): void
    {
        DB::table('store_settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
    }
}
