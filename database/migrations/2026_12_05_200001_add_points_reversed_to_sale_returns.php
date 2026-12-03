<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loyalty points taken back from the customer when a sale return is received
 * (points earned on the returned items). Stored so deleting / editing the
 * return gives back exactly what was taken.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('sale_returns', 'points_reversed')) {
            return;
        }
        Schema::table('sale_returns', function (Blueprint $table) {
            $table->decimal('points_reversed', 15, 2)->default(0)->after('paid_amount');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('sale_returns', 'points_reversed')) {
            Schema::table('sale_returns', function (Blueprint $table) {
                $table->dropColumn('points_reversed');
            });
        }
    }
};
