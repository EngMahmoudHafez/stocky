<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ELERAKY phase 3 — Arabic wording pass (Egyptian business terms) and the
 * translation keys the new admin uses but the database never had.
 *
 * - Glossary: عميل/العملاء (not الزبون), المخزن/المخازن (not المستودع),
 *   التالف (not الأضرار), مرتجع مبيعات/مشتريات, مورد.
 * - Arabic rows that still held English text.
 * - Keys used by the SPA ($t('…'), menu labels, page titles) with no row.
 *
 * Rows the client edited in Settings → Languages (is_customized = 1) are left
 * untouched, exactly like TranslationSeeder does. Idempotent: safe to run
 * again. The SPA reads /api/translations/{locale} with no-store, so users
 * see the new wording after a browser refresh.
 *
 * See docs/ELERAKY-PHASE-3-TRANSLATION-UX.md for the glossary list.
 */
return new class extends Migration
{
    /** @return array<int, array{0: string, 1: string, 2: string}> [locale, key, value] */
    public static function rows(): array
    {
        return [
        // ---- Error messages (lib/apiError.js) ----
        ['ar', 'Error_Network', 'تعذّر الاتصال بالسيرفر، تأكد من الإنترنت وحاول مرة أخرى'],
        ['ar', 'Error_No_Permission', 'ليس لديك صلاحية لتنفيذ هذا الإجراء'],
        ['ar', 'Error_Not_Found', 'السجل غير موجود أو تم حذفه'],
        ['ar', 'Error_Server', 'حدث خطأ في السيرفر، حاول مرة أخرى أو تواصل مع الدعم الفني'],
        ['ar', 'Error_Too_Many_Attempts', 'محاولات كثيرة، انتظر دقيقة ثم حاول مرة أخرى'],
        ['en', 'Error_Network', 'Can\'t reach the server. Check the internet connection and try again'],
        ['en', 'Error_No_Permission', 'You don\'t have permission to do this'],
        ['en', 'Error_Not_Found', 'This record no longer exists'],
        ['en', 'Error_Server', 'Something went wrong on the server. Try again or contact support'],
        ['en', 'Error_Too_Many_Attempts', 'Too many attempts. Wait a minute and try again'],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('translations')) {
            return;
        }

        // Later entries win (a key can appear in more than one section).
        $wanted = [];
        foreach (self::rows() as [$locale, $key, $value]) {
            $wanted[$locale . "\0" . $key] = [$locale, $key, $value];
        }

        $customized = [];
        if (Schema::hasColumn('translations', 'is_customized')) {
            foreach (DB::table('translations')->where('is_customized', 1)->get(['locale', 'key']) as $row) {
                $customized[$row->locale . "\0" . $row->key] = true;
            }
        }

        $now = now();
        $batch = [];
        foreach ($wanted as $id => [$locale, $key, $value]) {
            if (isset($customized[$id])) {
                continue;
            }
            $batch[] = [
                'locale' => $locale,
                'key' => $key,
                'value' => $value,
                'is_default' => $locale === 'en' ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($batch, 500) as $chunk) {
            DB::table('translations')->upsert($chunk, ['locale', 'key'], ['value', 'updated_at']);
        }
    }

    /**
     * Wording changes are not reverted (the old values were the problem);
     * nothing structural to undo.
     */
    public function down(): void
    {
    }
};
