<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A barcode per selling pack (box, carton…): scanning it at the till sells
 * the whole pack. The default pack (one piece) has none — it is the item's
 * own code.
 *
 * Uniqueness across products, variants and packs is checked by the app
 * (ProductCodes); on MySQL a virtual active_barcode column (NULL for deleted
 * packs) also keeps live pack barcodes unique. Additive: nothing changes for
 * existing packs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_packs') || Schema::hasColumn('product_packs', 'barcode')) {
            return;
        }
        Schema::table('product_packs', function (Blueprint $table) {
            $table->string('barcode', 191)->nullable()->after('name');
            $table->index('barcode', 'pp_barcode_idx');
        });

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        try {
            DB::statement('ALTER TABLE `product_packs` ADD COLUMN `active_barcode` varchar(191) AS (IF(`deleted_at` IS NULL, `barcode`, NULL)) VIRTUAL');
            DB::statement('ALTER TABLE `product_packs` ADD UNIQUE INDEX `pp_active_barcode_unique` (`active_barcode`)');
        } catch (Throwable $e) {
            Log::warning('product_packs.active_barcode unique index NOT created: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_packs') || ! Schema::hasColumn('product_packs', 'barcode')) {
            return;
        }
        if (Schema::hasColumn('product_packs', 'active_barcode')) {
            try {
                DB::statement('ALTER TABLE `product_packs` DROP INDEX `pp_active_barcode_unique`');
            } catch (Throwable $e) {
                // index was never created
            }
            DB::statement('ALTER TABLE `product_packs` DROP COLUMN `active_barcode`');
        }
        Schema::table('product_packs', function (Blueprint $table) {
            $table->dropIndex('pp_barcode_idx');
            $table->dropColumn('barcode');
        });
    }
};
