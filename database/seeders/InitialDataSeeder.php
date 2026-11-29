<?php

namespace Database\Seeders;

use App\Models\Location;
use App\Models\MembershipTier;
use Illuminate\Database\Seeder;

final class InitialDataSeeder extends Seeder
{
    public function run(): void
    {
        Location::firstOrCreate(
            ['code' => 'TOKO-UTAMA'],
            ['name' => 'Gudang Utama / Toko', 'type' => 'main_store', 'is_active' => true],
        );

        MembershipTier::firstOrCreate(
            ['code' => 'MEMBER'],
            ['name' => 'Member', 'minimum_points' => 0, 'discount_percent' => 0, 'can_earn_points' => true, 'is_active' => true],
        );
    }
}
