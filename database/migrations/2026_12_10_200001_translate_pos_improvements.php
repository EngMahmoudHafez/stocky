<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 6 POS review: labels the POS showed as raw keys in Arabic
 * (POS_Settings, Clear, category/categories, brand/Brands, of, the print
 * help line) and the customer-drawer hint when only the first 100 customers
 * are listed. Upserts by (locale, key); rows the client edited
 * (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'POS_Settings' => ['ar' => 'إعدادات نقطة البيع', 'en' => 'POS Settings'],
        'Clear' => ['ar' => 'مسح', 'en' => 'Clear'],
        'category' => ['ar' => 'فئة', 'en' => 'category'],
        'categories' => ['ar' => 'فئات', 'en' => 'categories'],
        'brand' => ['ar' => 'علامة تجارية', 'en' => 'brand'],
        'Brands' => ['ar' => 'العلامات التجارية', 'en' => 'Brands'],
        'of' => ['ar' => 'من', 'en' => 'of'],
        'Enable_Print_Invoice_Help' => ['ar' => 'اطبع الإيصال تلقائيًا بعد كل عملية بيع.', 'en' => 'Auto-print the receipt after each sale.'],
        'Pos_type_to_find_more_customers' => [
            'ar' => 'معروض {shown} من {total} عميل. اكتب الاسم أو رقم الموبايل عشان توصل للباقي.',
            'en' => 'Showing {shown} of {total} customers. Type a name or phone number to find the rest.',
        ],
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
