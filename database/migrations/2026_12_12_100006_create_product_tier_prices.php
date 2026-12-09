<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Price levels (شرائح الأسعار) with prices per item.
 *
 * product_tier_prices: an explicit price of one level for a product
 * (product_variant_id 0) or one of its variants, on the same basis as
 * products.price / product_variants.price. A level without a row for an
 * item keeps its formula (retail or wholesale − %).
 *
 * warehouses.customer_tier_id: the branch's level, used for customers that
 * have no level of their own (the walk-in customer included).
 *
 * Additive: no rows and no branch levels, so nothing changes on deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_tier_prices')) {
            Schema::create('product_tier_prices', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('customer_tier_id');
                $table->unsignedInteger('product_id');
                $table->unsignedInteger('product_variant_id')->default(0);
                $table->decimal('price', 16, 4);
                $table->timestamps();
                $table->unique(['customer_tier_id', 'product_id', 'product_variant_id'], 'ptp_tier_item_unique');
                $table->index(['product_id', 'product_variant_id'], 'ptp_item_idx');
            });
        }
        if (Schema::hasTable('warehouses') && ! Schema::hasColumn('warehouses', 'customer_tier_id')) {
            Schema::table('warehouses', function (Blueprint $table) {
                $table->unsignedInteger('customer_tier_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('warehouses', 'customer_tier_id')) {
            Schema::table('warehouses', fn (Blueprint $table) => $table->dropColumn('customer_tier_id'));
        }
        Schema::dropIfExists('product_tier_prices');
    }
};
