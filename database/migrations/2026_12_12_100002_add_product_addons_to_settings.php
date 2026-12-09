<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business-type add-ons: which groups of specialist product fields the shop
 * sees (clothing, pharmacy, electronics). Null or a missing key means shown,
 * so existing installs keep every field. Auto parts stays on
 * settings.vehicle_fitment_enabled.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings') && ! Schema::hasColumn('settings', 'product_addons')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->json('product_addons')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settings', 'product_addons')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->dropColumn('product_addons');
            });
        }
    }
};
