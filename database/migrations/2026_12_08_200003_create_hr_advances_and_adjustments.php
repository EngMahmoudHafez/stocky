<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B): employee advances (سلف) recovered by monthly payroll
 * installments, and one-off bonuses / deductions per employee per month.
 * New tables only.
 *
 * Accounting: an advance is money the employee owes (a receivable), not a
 * cost. Paying it moves the account balance only; the cost is booked when
 * payroll recovers the installment (it is part of that month's salary
 * expense). See docs/archive/ELERAKY-PHASE-4-HR.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_advances')) {
            Schema::create('employee_advances', function (Blueprint $table) {
                $table->increments('id');
                $table->string('Ref', 32);
                $table->unsignedInteger('employee_id')->index();
                $table->date('date');
                $table->decimal('amount', 15, 2);
                $table->unsignedSmallInteger('installments')->default(1);
                $table->decimal('installment_amount', 15, 2);
                $table->date('start_month'); // first payroll month that deducts an installment
                $table->decimal('recovered_amount', 15, 2)->default(0);
                $table->string('status', 20)->default('active'); // active | settled | cancelled
                $table->text('reason')->nullable();
                $table->unsignedInteger('account_id')->nullable();
                $table->unsignedInteger('payment_method_id')->nullable();
                $table->unsignedInteger('approved_by')->nullable();
                $table->unsignedInteger('user_id');
                $table->timestamp('cancelled_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('employee_advance_recoveries')) {
            Schema::create('employee_advance_recoveries', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('employee_advance_id')->index();
                $table->unsignedInteger('employee_id')->index();
                $table->unsignedInteger('payroll_run_line_id')->nullable()->index();
                $table->decimal('amount', 15, 2);
                $table->date('date');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('employee_adjustments')) {
            Schema::create('employee_adjustments', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('employee_id');
                $table->date('month'); // first day of the payroll month
                $table->string('type', 20); // bonus | deduction
                $table->decimal('amount', 15, 2);
                $table->string('reason', 191);
                $table->unsignedInteger('payroll_run_line_id')->nullable(); // set when a run is approved: locked
                $table->unsignedInteger('user_id');
                $table->timestamps();
                $table->timestamp('deleted_at')->nullable();
                $table->index(['employee_id', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_adjustments');
        Schema::dropIfExists('employee_advance_recoveries');
        Schema::dropIfExists('employee_advances');
    }
};
