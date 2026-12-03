<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotency key for "add payment" on a sale: the same request sent twice
 * (double click, network retry) records the payment once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('payment_sales', 'request_uuid')) {
            return;
        }
        Schema::table('payment_sales', function (Blueprint $table) {
            $table->string('request_uuid', 64)->nullable()->after('Ref');
            $table->unique('request_uuid', 'payment_sales_request_uuid_unique');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_sales', 'request_uuid')) {
            Schema::table('payment_sales', function (Blueprint $table) {
                $table->dropUnique('payment_sales_request_uuid_unique');
                $table->dropColumn('request_uuid');
            });
        }
    }
};
