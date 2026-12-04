<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B): monthly sales targets per seller (employee) or per
 * branch, measured on net sales as the profit report defines them, with an
 * optional bonus rule that feeds the payroll run. New table only.
 *
 * scope_key is "e:<employee_id>" or "w:<warehouse_id>" so one target per
 * seller / branch per month is enforced by a unique index (nullable columns
 * can't do that in MySQL). Deleting a target suffixes its scope_key with
 * "#<id>" so the slot is free again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('hr_targets')) {
            return;
        }

        Schema::create('hr_targets', function (Blueprint $table) {
            $table->increments('id');
            $table->date('month'); // first day of the month
            $table->string('scope', 20); // employee | warehouse
            $table->unsignedInteger('employee_id')->nullable()->index();
            $table->unsignedInteger('warehouse_id')->nullable()->index();
            $table->string('scope_key', 40);
            $table->decimal('target_amount', 15, 2);
            $table->decimal('bonus_threshold_percent', 6, 2)->nullable(); // reach this % → bonus
            $table->string('bonus_type', 20)->nullable(); // fixed | percent (of achieved net sales)
            $table->decimal('bonus_value', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->unsignedInteger('user_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['month', 'scope_key'], 'hr_targets_month_scope_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_targets');
    }
};
