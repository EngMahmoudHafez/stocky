<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase 7:
 * - a short note per cart line (e.g. "تقصير البنطلون 3 سم"), kept on the sale
 *   line and on a held sale's line so it survives hold / reopen;
 * - the salesperson on a held sale (sales.sales_agent_id already exists, see
 *   2026_03_05_100006), so reopening a held sale keeps who sold it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sale_details', 'draft_sale_details'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'note')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('note', 255)->nullable();
                });
            }
        }

        if (Schema::hasTable('draft_sales') && ! Schema::hasColumn('draft_sales', 'sales_agent_id')) {
            Schema::table('draft_sales', function (Blueprint $t) {
                $t->unsignedInteger('sales_agent_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['sale_details', 'draft_sale_details'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'note')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->dropColumn('note');
                });
            }
        }

        if (Schema::hasTable('draft_sales') && Schema::hasColumn('draft_sales', 'sales_agent_id')) {
            Schema::table('draft_sales', function (Blueprint $t) {
                $t->dropIndex(['sales_agent_id']);
                $t->dropColumn('sales_agent_id');
            });
        }
    }
};
