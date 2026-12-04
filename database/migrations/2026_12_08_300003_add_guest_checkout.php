<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C: guest checkout (cash on delivery, no store account).
 * - store_settings.guest_checkout_enabled (default OFF) and the per-phone
 *   daily order cap for guests.
 * - online_orders.is_guest, and an index for the per-phone cap / order
 *   lookup by phone.
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('store_settings')) {
            Schema::table('store_settings', function (Blueprint $table) {
                if (! Schema::hasColumn('store_settings', 'guest_checkout_enabled')) {
                    $table->boolean('guest_checkout_enabled')->default(false);
                }
                if (! Schema::hasColumn('store_settings', 'guest_daily_order_cap')) {
                    $table->unsignedSmallInteger('guest_daily_order_cap')->default(3);
                }
            });
        }

        if (Schema::hasTable('online_orders')) {
            Schema::table('online_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('online_orders', 'is_guest')) {
                    $table->boolean('is_guest')->default(false);
                }
            });
            if (Schema::hasColumn('online_orders', 'customer_phone') && ! Schema::hasIndex('online_orders', 'online_orders_customer_phone_index')) {
                Schema::table('online_orders', fn (Blueprint $table) => $table->index('customer_phone', 'online_orders_customer_phone_index'));
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('online_orders', 'online_orders_customer_phone_index')) {
            Schema::table('online_orders', fn (Blueprint $table) => $table->dropIndex('online_orders_customer_phone_index'));
        }
        if (Schema::hasColumn('online_orders', 'is_guest')) {
            Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn('is_guest'));
        }
        foreach (['guest_checkout_enabled', 'guest_daily_order_cap'] as $col) {
            if (Schema::hasColumn('store_settings', $col)) {
                Schema::table('store_settings', fn (Blueprint $table) => $table->dropColumn($col));
            }
        }
    }
};
