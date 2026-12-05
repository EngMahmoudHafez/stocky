<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cashier shift paid-in / paid-out log. Each row moves cash in or out of the
 * shift's drawer account (accounts.balance) and the shift's cash_in /
 * cash_out totals in the same transaction (CashRegisterService::move()).
 * kind = 'manual' (paid-in / paid-out) or 'opening_count' (the gap between
 * the drawer account balance and the cash counted when the shift opened).
 * No soft deletes: like handover receipts, a posted movement is permanent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_register_movements')) {
            return;
        }
        Schema::create('cash_register_movements', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('request_uuid')->nullable()->unique();
            $table->unsignedBigInteger('cash_register_id')->index();
            $table->integer('user_id');
            $table->enum('type', ['in', 'out']);
            $table->string('kind', 20)->default('manual');
            $table->decimal('amount', 15, 2);
            $table->string('reason', 191);
            $table->text('note')->nullable();
            $table->integer('account_id')->nullable()->index();
            $table->timestamps();
            $table->foreign('cash_register_id')->references('id')->on('cash_registers')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_register_movements');
    }
};
