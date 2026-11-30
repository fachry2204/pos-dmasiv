<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('username', 60)->nullable()->unique()->after('email');
        });

        // Existing accounts get a username from the part of their email before "@".
        $taken = [];
        foreach (DB::table('users')->orderBy('id')->get(['id', 'email']) as $user) {
            $base = trim(preg_replace('/[^a-z0-9._-]+/', '.', strtolower(strstr($user->email, '@', true) ?: 'user')), '.');
            $candidate = $base !== '' ? substr($base, 0, 50) : 'user';
            if (in_array($candidate, $taken, true)) {
                $candidate .= '.'.$user->id;
            }
            $taken[] = $candidate;
            DB::table('users')->where('id', $user->id)->update(['username' => $candidate]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
