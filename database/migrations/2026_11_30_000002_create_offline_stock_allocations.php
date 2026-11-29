<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offline_stock_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pos_device_id')->constrained('pos_devices')->restrictOnDelete();
            $table->foreignId('location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->unsignedInteger('allocated_quantity');
            $table->unsignedInteger('consumed_quantity')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamp('expires_at');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['location_id', 'product_id', 'status', 'expires_at'], 'offline_alloc_location_product_status_idx');
            $table->index(['pos_device_id', 'status', 'expires_at'], 'offline_alloc_device_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offline_stock_allocations');
    }
};
