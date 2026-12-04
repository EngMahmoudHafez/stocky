<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: customer price tiers (شرائح الأسعار).
 *
 * A tier maps to a base price (retail or wholesale) and an optional % off
 * that base; clients.customer_tier_id assigns it. Customers without a tier
 * keep today's prices. Four editable tiers are seeded; none is assigned to
 * anyone, so nothing changes on deploy. Additive and guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_tiers')) {
            Schema::create('customer_tiers', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name', 100);
                $table->string('price_type', 20)->default('retail'); // retail | wholesale
                $table->decimal('discount_pct', 5, 2)->default(0);   // % off the base price
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
                $table->softDeletes();
            });

            $now = now();
            DB::table('customer_tiers')->insert([
                ['name' => 'قطاعي', 'price_type' => 'retail', 'discount_pct' => 0, 'is_active' => 1, 'sort_order' => 1, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'نص جملة', 'price_type' => 'retail', 'discount_pct' => 10, 'is_active' => 1, 'sort_order' => 2, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'جملة', 'price_type' => 'wholesale', 'discount_pct' => 0, 'is_active' => 1, 'sort_order' => 3, 'created_at' => $now, 'updated_at' => $now],
                ['name' => 'VIP', 'price_type' => 'retail', 'discount_pct' => 5, 'is_active' => 1, 'sort_order' => 4, 'created_at' => $now, 'updated_at' => $now],
            ]);
        }

        if (Schema::hasTable('clients') && ! Schema::hasColumn('clients', 'customer_tier_id')) {
            Schema::table('clients', function (Blueprint $table) {
                $table->unsignedInteger('customer_tier_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('clients', 'customer_tier_id')) {
            Schema::table('clients', fn (Blueprint $table) => $table->dropColumn('customer_tier_id'));
        }
        Schema::dropIfExists('customer_tiers');
    }
};
