<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock held by pending online orders (base units). Store availability is
 * product_warehouse.qte minus the active rows here; a row is deleted when
 * its order is confirmed (stock really deducted) or cancelled, or when it
 * expires (unpaid gateway orders — see store:release-expired-reservations).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_reservations')) {
            return;
        }

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('online_order_id');
            $table->integer('warehouse_id');
            $table->integer('product_id');
            $table->integer('product_variant_id')->nullable();
            $table->decimal('qty', 12, 3);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'product_variant_id'], 'stock_reservations_product_index');
            $table->index('online_order_id');
            $table->index('expires_at');
            $table->foreign('online_order_id')->references('id')->on('online_orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
    }
};
