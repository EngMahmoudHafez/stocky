<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Labels for the online-store permissions added in phase 2, shown in the role
 * editor (Settings → Roles). Upserts by (locale, key); rows the client edited
 * (is_customized = 1) are left alone.
 */
return new class extends Migration
{
    private const ROWS = [
        'store_orders_manage' => ['ar' => 'إدارة طلبات المتجر (تأكيد، شحن، إلغاء)', 'en' => 'Manage online orders (confirm, ship, cancel)'],
        'store_refunds_manage' => ['ar' => 'اعتماد مرتجعات المتجر ورد المبالغ', 'en' => 'Approve online returns and refunds'],
        'store_catalog_manage' => ['ar' => 'إدارة محتوى المتجر (الكوبونات، العروض، الصفحات)', 'en' => 'Manage store catalog (coupons, flash sales, pages)'],
        'store_settings_manage' => ['ar' => 'تعديل إعدادات المتجر', 'en' => 'Change store settings'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('translations')) {
            return;
        }
        $customized = Schema::hasColumn('translations', 'is_customized')
            ? DB::table('translations')->where('is_customized', 1)->get(['locale', 'key'])->map(fn ($r) => $r->locale.'|'.$r->key)->all()
            : [];

        $rows = [];
        foreach (self::ROWS as $key => $values) {
            foreach ($values as $locale => $value) {
                if (! in_array($locale.'|'.$key, $customized, true)) {
                    $rows[] = ['locale' => $locale, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now()];
                }
            }
        }
        if ($rows) {
            DB::table('translations')->upsert($rows, ['locale', 'key'], ['value', 'updated_at']);
        }
    }

    public function down(): void
    {
        // Labels only; nothing to undo.
    }
};
