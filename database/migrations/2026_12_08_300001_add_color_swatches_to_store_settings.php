<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C: colour name → hex map for the product-page swatches
 * ({"كحلي": "#1f2a44"}). NULL = only the built-in colour names.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('store_settings') && ! Schema::hasColumn('store_settings', 'color_swatches')) {
            Schema::table('store_settings', function (Blueprint $table) {
                $table->text('color_swatches')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('store_settings', 'color_swatches')) {
            Schema::table('store_settings', fn (Blueprint $table) => $table->dropColumn('color_swatches'));
        }
    }
};
