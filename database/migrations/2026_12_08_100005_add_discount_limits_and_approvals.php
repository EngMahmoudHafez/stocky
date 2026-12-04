<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: discount limits per role + manager approval.
 *
 * - roles.max_line_discount_pct / max_invoice_discount_pct: the most a role
 *   may give without a manager (NULL = no limit, the default, so nothing
 *   changes on deploy until the owner sets a limit).
 * - users.approval_pin (hashed 4–6 digits) + a wrong-PIN counter and lock.
 * - sales.discount_approved_by: the manager who approved the discount.
 * - discount_approvals: single-use, short-lived approval tokens bound to the
 *   cashier and to the percentages the manager approved.
 *
 * Additive and guarded (safe to re-run).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table) {
                if (! Schema::hasColumn('roles', 'max_line_discount_pct')) {
                    $table->decimal('max_line_discount_pct', 5, 2)->nullable();
                }
                if (! Schema::hasColumn('roles', 'max_invoice_discount_pct')) {
                    $table->decimal('max_invoice_discount_pct', 5, 2)->nullable();
                }
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (! Schema::hasColumn('users', 'approval_pin')) {
                    $table->string('approval_pin', 255)->nullable();
                }
                if (! Schema::hasColumn('users', 'approval_pin_failures')) {
                    $table->unsignedSmallInteger('approval_pin_failures')->default(0);
                }
                if (! Schema::hasColumn('users', 'approval_pin_locked_until')) {
                    $table->timestamp('approval_pin_locked_until')->nullable();
                }
            });
        }

        if (Schema::hasTable('sales') && ! Schema::hasColumn('sales', 'discount_approved_by')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->integer('discount_approved_by')->nullable();
            });
        }

        if (! Schema::hasTable('discount_approvals')) {
            Schema::create('discount_approvals', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->char('token_hash', 64)->unique();
                $table->integer('approver_id')->index();
                $table->integer('requested_by')->index();
                $table->integer('warehouse_id')->nullable();
                $table->decimal('max_line_pct', 6, 2)->default(0);
                $table->decimal('max_invoice_pct', 6, 2)->default(0);
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->unsignedBigInteger('sale_id')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_approvals');
        foreach ([
            'roles' => ['max_line_discount_pct', 'max_invoice_discount_pct'],
            'users' => ['approval_pin', 'approval_pin_failures', 'approval_pin_locked_until'],
            'sales' => ['discount_approved_by'],
        ] as $tableName => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
