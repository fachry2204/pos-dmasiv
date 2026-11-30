<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            $table->date('due_date')->nullable()->after('purchase_date');
            $table->decimal('paid_amount', 15, 2)->default(0)->after('grand_total');
            $table->index(['supplier_id', 'status', 'due_date']);
        });

        Schema::create('purchase_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('purchase_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 15, 2);
            $table->enum('method', ['cash', 'transfer', 'debit', 'credit', 'qris', 'other'])->default('transfer');
            $table->string('reference_number', 100)->nullable();
            $table->dateTime('paid_at');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['purchase_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_payments');
        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropIndex(['supplier_id', 'status', 'due_date']);
            $table->dropColumn(['due_date', 'paid_amount']);
        });
    }
};
