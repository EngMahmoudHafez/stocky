<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 browser review: labels that showed in English (or a wrong Arabic)
 * on the POS, employee form, exchange and back-in-stock screens.
 * Upserts by (locale, key); rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Type' => ['ar' => 'النوع', 'en' => 'Type'],
        'Back in stock requests' => ['ar' => 'طلبات «نبّهني لما يتوفر»', 'en' => 'Back in stock requests'],
        'Sale_Ref' => ['ar' => 'رقم الفاتورة', 'en' => 'Sale reference'],
        'FirstName' => ['ar' => 'الاسم الأول', 'en' => 'First name'],
        'LastName' => ['ar' => 'اسم العائلة', 'en' => 'Last name'],
        'Department' => ['ar' => 'القسم', 'en' => 'Department'],
        'Office_Shift' => ['ar' => 'الوردية', 'en' => 'Office Shift'],
        'Choose_Office_Shift' => ['ar' => 'اختار الوردية', 'en' => 'Choose office shift'],
        'Designation' => ['ar' => 'الوظيفة', 'en' => 'Designation'],
        'Choose_Designation' => ['ar' => 'اختار الوظيفة', 'en' => 'Choose designation'],
        'items' => ['ar' => 'عناصر', 'en' => 'items'],
        'Exclusive' => ['ar' => 'غير شاملة الضريبة', 'en' => 'Exclusive'],
        'Inclusive' => ['ar' => 'شاملة الضريبة', 'en' => 'Inclusive'],
        'Percent' => ['ar' => 'نسبة %', 'en' => 'Percent %'],
        'Subtotal' => ['ar' => 'الإجمالي الفرعي', 'en' => 'Subtotal'],
        'Confirmed' => ['ar' => 'مؤكَّد', 'en' => 'Confirmed'],
        'Store_enabled' => ['ar' => 'تشغيل المتجر الإلكتروني', 'en' => 'Online store enabled'],
        'Store_enabled_help' => ['ar' => 'لو قفلته، صفحات المتجر مش هتفتح للزوار.', 'en' => 'When disabled, the /online_store pages will be inaccessible.'],
        'Allow_overselling' => ['ar' => 'السماح بالبيع بأكتر من المخزون', 'en' => 'Allow Overselling'],
        'Allow_overselling_help' => ['ar' => 'لو مفعّل، نقطة البيع بتبيع حتى لو الرصيد صفر أو بالسالب، والرصيد ممكن يبقى بالسالب بعد البيع.', 'en' => 'When enabled, the POS allows selling products even when stock is zero or negative. Stock can go negative after the sale.'],
        'Store_allow_overselling_help' => ['ar' => 'لو مفعّل، الطلب بيكمل حتى لو الرصيد صفر، والرصيد ممكن يبقى بالسالب. لو مقفول، المقاس الخلصان بيتشطب في المتجر وبيظهر «نبّهني لما يتوفر».', 'en' => 'When enabled, orders go through even when stock is zero, and stock can go negative. When disabled, sold-out sizes are crossed out in the store and «notify me» appears.'],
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
