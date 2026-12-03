<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit price before the product/flash discount, so the Sale created at
 * confirm can record price − discount (+ tax) the way Stocky's invoices
 * read it. online_order_items.price stays the unit price actually charged.
 * NULL on orders placed before this change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('online_order_items', 'list_price')) {
            Schema::table('online_order_items', function (Blueprint $table) {
                $table->decimal('list_price', 15, 2)->nullable()->after('price');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('online_order_items', 'list_price')) {
            Schema::table('online_order_items', fn (Blueprint $table) => $table->dropColumn('list_price'));
        }
    }
};
