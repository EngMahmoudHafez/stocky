<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B): computed monthly payroll.
 *
 * payroll_runs: one per month (and optionally per branch): draft → approved
 * → paid. payroll_run_lines: one line per employee per month (unique), with
 * every figure of the calculation kept for the payslip. Paying a run creates
 * the salary payments through the existing payrolls table (payrolls gets
 * payroll_run_line_id so those rows cannot be edited from the old screen).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payroll_runs')) {
            Schema::create('payroll_runs', function (Blueprint $table) {
                $table->increments('id');
                $table->string('Ref', 32);
                $table->date('month');
                $table->unsignedInteger('warehouse_id')->nullable();
                $table->string('status', 20)->default('draft'); // draft | approved | paid
                $table->text('notes')->nullable();
                $table->unsignedInteger('account_id')->nullable();
                $table->unsignedInteger('payment_method_id')->nullable();
                $table->date('paid_date')->nullable();
                $table->unsignedInteger('user_id');
                $table->unsignedInteger('approved_by')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->unsignedInteger('paid_by')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->timestamp('calculated_at')->nullable();
                $table->timestamps();
                $table->timestamp('deleted_at')->nullable();
                $table->index(['month', 'warehouse_id']);
            });
        }

        if (! Schema::hasTable('payroll_run_lines')) {
            Schema::create('payroll_run_lines', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('payroll_run_id')->index();
                $table->unsignedInteger('employee_id');
                $table->date('month');
                $table->decimal('base_salary', 15, 2)->default(0);
                $table->unsignedSmallInteger('working_days')->default(0);
                $table->unsignedSmallInteger('present_days')->default(0);
                $table->unsignedSmallInteger('leave_days')->default(0);
                $table->unsignedSmallInteger('holiday_days')->default(0);
                $table->unsignedSmallInteger('absent_days')->default(0);
                $table->unsignedSmallInteger('not_employed_days')->default(0);
                $table->decimal('day_rate', 15, 4)->default(0);
                $table->decimal('absence_deduction', 15, 2)->default(0);
                $table->decimal('not_employed_deduction', 15, 2)->default(0);
                $table->unsignedInteger('late_minutes')->default(0);
                $table->decimal('late_deduction', 15, 2)->default(0);
                $table->decimal('bonuses', 15, 2)->default(0);
                $table->decimal('deductions', 15, 2)->default(0);
                $table->decimal('target_bonus', 15, 2)->default(0);
                $table->decimal('manual_adjustment', 15, 2)->default(0);
                $table->decimal('advance_due', 15, 2)->default(0);
                $table->decimal('advance_override', 15, 2)->nullable();
                $table->decimal('advance_deduction', 15, 2)->default(0);
                $table->decimal('net_pay', 15, 2)->default(0);
                $table->text('note')->nullable();
                $table->text('details')->nullable(); // JSON: adjustment ids, targets, absent dates
                $table->unsignedInteger('payroll_id')->nullable();
                $table->timestamps();
                $table->unique(['employee_id', 'month'], 'payroll_run_lines_employee_month_unique');
            });
        }

        if (Schema::hasTable('payrolls') && ! Schema::hasColumn('payrolls', 'payroll_run_line_id')) {
            Schema::table('payrolls', function (Blueprint $table) {
                $table->unsignedInteger('payroll_run_line_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payrolls', 'payroll_run_line_id')) {
            Schema::table('payrolls', fn (Blueprint $table) => $table->dropColumn('payroll_run_line_id'));
        }
        Schema::dropIfExists('payroll_run_lines');
        Schema::dropIfExists('payroll_runs');
    }
};
