<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C: shipment tracking on online orders (carrier + tracking number +
 * resolved tracking link, shipped time) and the store's carrier list with
 * optional tracking-URL templates (store_settings.shipping_carriers, JSON
 * [{"name": "Bosta", "tracking_url": "https://…/{number}"}]). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_orders')) {
            Schema::table('online_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('online_orders', 'carrier_name')) {
                    $table->string('carrier_name', 100)->nullable();
                }
                if (! Schema::hasColumn('online_orders', 'tracking_number')) {
                    $table->string('tracking_number', 100)->nullable();
                }
                if (! Schema::hasColumn('online_orders', 'tracking_url')) {
                    $table->string('tracking_url', 500)->nullable();
                }
                if (! Schema::hasColumn('online_orders', 'shipped_at')) {
                    $table->timestamp('shipped_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('store_settings') && ! Schema::hasColumn('store_settings', 'shipping_carriers')) {
            Schema::table('store_settings', fn (Blueprint $table) => $table->text('shipping_carriers')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['carrier_name', 'tracking_number', 'tracking_url', 'shipped_at'] as $col) {
            if (Schema::hasColumn('online_orders', $col)) {
                Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn($col));
            }
        }
        if (Schema::hasColumn('store_settings', 'shipping_carriers')) {
            Schema::table('store_settings', fn (Blueprint $table) => $table->dropColumn('shipping_carriers'));
        }
    }
};
