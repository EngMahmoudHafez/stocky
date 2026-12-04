<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C: "notify me when available" requests from the product page.
 * variant_key = product_variant_id or 0, so (product, variant, email) can be
 * unique (a NULL variant id would not de-duplicate in a MySQL unique index).
 * No foreign keys: additive and safe on a live database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_notify_requests')) {
            return;
        }
        Schema::create('stock_notify_requests', function (Blueprint $table) {
            $table->id();
            $table->integer('product_id')->index();
            $table->integer('product_variant_id')->nullable();
            $table->unsignedBigInteger('variant_key')->default(0);
            $table->string('email', 190);
            $table->string('locale', 5)->default('ar');
            $table->integer('client_id')->nullable();
            $table->timestamp('notified_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['product_id', 'variant_key', 'email'], 'stock_notify_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_notify_requests');
    }
};
