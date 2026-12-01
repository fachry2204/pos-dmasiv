<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A variant is a product row of its own (own SKU, barcode, prices and stock) that points to a
 * "group" row through parent_id. The group row only holds the shared name/category/unit and the
 * attribute options (variant_options); it never has stock and is never sold.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->unsignedBigInteger('parent_id')->nullable()->after('id')->index();
            $table->string('variant_label', 160)->nullable()->after('name');
            $table->json('variant_values')->nullable()->after('variant_label');
            $table->json('variant_options')->nullable()->after('variant_values');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex(['parent_id']);
            $table->dropColumn(['parent_id', 'variant_label', 'variant_values', 'variant_options']);
        });
    }
};
