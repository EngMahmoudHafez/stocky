<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Labels for the POS payment screen: a cash line shows the shift's drawer
 * instead of an account picker. Upserts by (locale, key); rows the client
 * edited (is_customized = 1) are left alone.
 */
return new class extends Migration
{
    private const ROWS = [
        'POS_cash_goes_to_drawer' => ['ar' => 'النقدي بيدخل درج الكاشير', 'en' => 'Cash goes to the cashier drawer'],
        'POS_open_shift_for_cash' => ['ar' => 'افتح وردية الأول عشان تقبض نقدي', 'en' => 'Open a shift first to take cash'],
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
