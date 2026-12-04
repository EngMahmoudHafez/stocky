<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * W2-C: the shop's WhatsApp business number (click-to-chat button on the
 * storefront). Stored as wa.me digits (e.g. 201001234567). Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('store_settings') && ! Schema::hasColumn('store_settings', 'whatsapp_number')) {
            Schema::table('store_settings', fn (Blueprint $table) => $table->string('whatsapp_number', 30)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('store_settings', 'whatsapp_number')) {
            Schema::table('store_settings', fn (Blueprint $table) => $table->dropColumn('whatsapp_number'));
        }
    }
};
