<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS exchange (استبدال): one row links the sale return and the new sale
 * created together, with the money that actually changed hands.
 *
 * - return_total / sale_total: GrandTotal of the return and of the new sale.
 * - offset_amount: min(return_total, sale_total) — settled between the two
 *   documents (paid_amount on both), no cash moves for it.
 * - difference: sale_total − return_total (> 0 customer pays, < 0 shop owes).
 * - settlement: even | customer_paid | refund_cash | credit.
 *
 * request_uuid makes a double submit return the first exchange. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sale_exchanges')) {
            return;
        }
        Schema::create('sale_exchanges', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('request_uuid', 64)->unique();
            $table->integer('original_sale_id')->index();
            $table->integer('sale_return_id')->index();
            $table->integer('new_sale_id')->index();
            $table->integer('warehouse_id')->index();
            $table->integer('client_id')->nullable();
            $table->integer('user_id');
            $table->decimal('return_total', 15, 2)->default(0);
            $table->decimal('sale_total', 15, 2)->default(0);
            $table->decimal('offset_amount', 15, 2)->default(0);
            $table->decimal('difference', 15, 2)->default(0);
            $table->decimal('paid_now', 15, 2)->default(0);
            $table->decimal('refunded_now', 15, 2)->default(0);
            $table->string('settlement', 20);
            $table->text('reason');
            $table->integer('approved_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_exchanges');
    }
};
