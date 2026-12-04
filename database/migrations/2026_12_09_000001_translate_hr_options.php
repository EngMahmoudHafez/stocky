<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5 cleanup: HR option labels (marital status, employment type, leave
 * status) that showed in English on the employee and leave screens.
 * Upserts by (locale, key); rows the client edited (is_customized = 1) stay.
 */
return new class extends Migration
{
    private const ROWS = [
        'Married' => ['ar' => 'متجوز', 'en' => 'Married'],
        'Single' => ['ar' => 'أعزب', 'en' => 'Single'],
        'Divorced' => ['ar' => 'مطلّق', 'en' => 'Divorced'],
        'Full-time' => ['ar' => 'دوام كامل', 'en' => 'Full-time'],
        'Part-time' => ['ar' => 'دوام جزئي', 'en' => 'Part-time'],
        'Self-employed' => ['ar' => 'عمل حر', 'en' => 'Self-employed'],
        'Freelance' => ['ar' => 'فري لانس', 'en' => 'Freelance'],
        'Apprenticeship' => ['ar' => 'تلمذة مهنية', 'en' => 'Apprenticeship'],
        'Seasonal' => ['ar' => 'موسمي', 'en' => 'Seasonal'],
        'Approved' => ['ar' => 'موافق عليها', 'en' => 'Approved'],
        'Rejected' => ['ar' => 'مرفوضة', 'en' => 'Rejected'],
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
