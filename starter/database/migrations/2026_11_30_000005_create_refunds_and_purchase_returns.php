<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->decimal('refunded_amount', 15, 2)->default(0)->after('grand_total');
        });
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->unsignedInteger('refunded_quantity')->default(0)->after('quantity');
        });
        Schema::create('sale_refunds', function (Blueprint $table): void {
            $table->id();
            $table->string('refund_number', 60)->unique();
            $table->foreignId('sale_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->enum('method', ['cash', 'transfer', 'debit', 'credit', 'qris', 'other'])->default('cash');
            $table->text('reason');
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('sale_refund_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_refund_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });

        Schema::table('purchase_items', function (Blueprint $table): void {
            $table->unsignedInteger('returned_quantity')->default(0)->after('quantity');
        });
        Schema::table('purchases', function (Blueprint $table): void {
            $table->decimal('returned_amount', 15, 2)->default(0)->after('paid_amount');
        });
        Schema::create('purchase_returns', function (Blueprint $table): void {
            $table->id();
            $table->string('return_number', 60)->unique();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->text('reason');
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('returned_at');
            $table->timestamps();
        });
        Schema::create('purchase_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 15, 2);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
        Schema::table('purchases', fn (Blueprint $t) => $t->dropColumn('returned_amount'));
        Schema::table('purchase_items', fn (Blueprint $t) => $t->dropColumn('returned_quantity'));
        Schema::dropIfExists('sale_refund_items');
        Schema::dropIfExists('sale_refunds');
        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('refunded_quantity'));
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('refunded_amount'));
    }
};
