<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('device_token_hash', 64);
            $table->string('name', 120);
            $table->string('platform', 80)->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('pending_transactions_count')->default(0);
            $table->timestamp('last_pending_report_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['revoked_at', 'last_seen_at']);
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('pos_device_id')->nullable()->after('cashier_id')
                ->constrained('pos_devices')->nullOnDelete();
            $table->uuid('local_transaction_id')->nullable()->unique()->after('idempotency_key');
            $table->string('source', 16)->default('online')->after('channel');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropUnique(['local_transaction_id']);
            $table->dropConstrainedForeignId('pos_device_id');
            $table->dropColumn(['local_transaction_id', 'source']);
        });
        Schema::dropIfExists('pos_devices');
    }
};
