<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Link each confirmed online order to the one Sale it created. The unique
 * index makes a second Sale for the same order impossible at the database
 * level (two admins confirming at the same moment).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('online_orders', 'sale_id')) {
            Schema::table('online_orders', function (Blueprint $table) {
                $table->integer('sale_id')->nullable()->after('warehouse_id');
            });
        }

        $duplicates = DB::table('online_orders')->whereNotNull('sale_id')
            ->select('sale_id')->groupBy('sale_id')->havingRaw('COUNT(*) > 1')->pluck('sale_id');
        if ($duplicates->isNotEmpty()) {
            Log::warning('online_orders.sale_id unique index skipped: several orders point at the same sale.', ['sale_ids' => $duplicates->all()]);

            return;
        }

        if (! $this->hasIndex('online_orders', 'online_orders_sale_id_unique')) {
            Schema::table('online_orders', function (Blueprint $table) {
                $table->unique('sale_id', 'online_orders_sale_id_unique');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('online_orders', 'online_orders_sale_id_unique')) {
            Schema::table('online_orders', fn (Blueprint $table) => $table->dropUnique('online_orders_sale_id_unique'));
        }
        if (Schema::hasColumn('online_orders', 'sale_id')) {
            Schema::table('online_orders', fn (Blueprint $table) => $table->dropColumn('sale_id'));
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($i) => $i['name'] === $name);
    }
};
