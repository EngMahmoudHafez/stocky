<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closing a rejected / short-received transfer (App\Services\TransferReceiving::resolve):
 * per line, how much of the outstanding quantity went back to the source and
 * how much was written off as transit loss (with its value at cost), and who
 * closed the transfer. Additive only: existing rows get 0 / NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transfer_details', function (Blueprint $table) {
            if (! Schema::hasColumn('transfer_details', 'returned_quantity')) {
                $table->decimal('returned_quantity', 12, 3)->default(0);
            }
            if (! Schema::hasColumn('transfer_details', 'lost_quantity')) {
                $table->decimal('lost_quantity', 12, 3)->default(0);
            }
            if (! Schema::hasColumn('transfer_details', 'lost_value')) {
                $table->decimal('lost_value', 15, 2)->default(0);
            }
        });

        Schema::table('transfers', function (Blueprint $table) {
            if (! Schema::hasColumn('transfers', 'resolved_by')) {
                $table->integer('resolved_by')->nullable();
            }
            if (! Schema::hasColumn('transfers', 'resolved_at')) {
                $table->timestamp('resolved_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('transfer_details', function (Blueprint $table) {
            $table->dropColumn(['returned_quantity', 'lost_quantity', 'lost_value']);
        });
        Schema::table('transfers', function (Blueprint $table) {
            $table->dropColumn(['resolved_by', 'resolved_at']);
        });
    }
};
