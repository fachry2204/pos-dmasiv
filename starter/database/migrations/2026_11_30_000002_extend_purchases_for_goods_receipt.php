<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->string('contact_person', 120)->nullable()->after('name');
        });
        Schema::table('purchases', function (Blueprint $table): void {
            $table->string('idempotency_key', 100)->nullable()->unique()->after('purchase_number');
            $table->string('supplier_invoice_number', 80)->nullable()->after('supplier_id');
            $table->dateTime('received_at')->nullable()->after('status');
            $table->foreignId('received_by')->nullable()->after('received_at')->constrained('users')->nullOnDelete();
            $table->index(['status', 'purchase_date']);
        });
    }

    public function down(): void
    {
        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropIndex(['status', 'purchase_date']);
            $table->dropConstrainedForeignId('received_by');
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['idempotency_key', 'supplier_invoice_number', 'received_at']);
        });
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropColumn('contact_person');
        });
    }
};
