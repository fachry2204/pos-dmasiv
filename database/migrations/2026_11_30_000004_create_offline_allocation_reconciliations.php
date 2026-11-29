<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_allocation_reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->text('reason');
            $table->unsignedBigInteger('released_quantity')->default(0);
            $table->timestamp('reconciled_at');
            $table->timestamps();
            $table->index(['pos_device_id', 'reconciled_at'], 'offline_allocation_reconcile_device_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_allocation_reconciliations');
    }
};
