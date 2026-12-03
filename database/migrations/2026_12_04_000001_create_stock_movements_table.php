<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock movement ledger: one row per change to product_warehouse.qte, written
 * by App\Services\StockService. Answers "who changed this branch's stock,
 * when, by how much, and through which document" when a count is off.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_movements')) {
            return;
        }

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('warehouse_id');
            $table->unsignedInteger('product_id');
            $table->unsignedInteger('product_variant_id')->nullable();
            $table->decimal('quantity', 15, 4);          // signed, base units
            $table->decimal('quantity_after', 15, 4);    // balance after the move
            $table->string('document_type', 40);         // sale, sale_return, purchase, adjustment, ...
            $table->unsignedBigInteger('document_id')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['warehouse_id', 'product_id', 'product_variant_id', 'created_at'], 'stock_movements_item_idx');
            $table->index(['document_type', 'document_id'], 'stock_movements_document_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
