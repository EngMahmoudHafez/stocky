<?php

namespace Database\Seeders;

use App\Models\Language;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

class TranslationSeeder extends Seeder
{
    public function run(): void
    {
        // Disable query logging for speed & memory
        DB::disableQueryLog();

        $path = database_path('seeders/translations');
        $files = File::files($path);

        // Rows edited by the client through the Translations UI are flagged
        // is_customized and must never be overwritten by re-seeding. Keys are
        // compared case-sensitively (the column is utf8mb4_bin).
        // On a fresh install this seeder runs from inside the migration that
        // creates the table, before the is_customized column is added — no
        // customizations can exist at that point, so skip the lookup.
        $customized = [];
        if (Schema::hasColumn('translations', 'is_customized')) {
            foreach (DB::table('translations')->where('is_customized', 1)->get(['locale', 'key']) as $row) {
                $customized[$row->locale . "\0" . $row->key] = true;
            }
        }

        $allTranslations = [];
        $skipped = 0;

        foreach ($files as $file) {
            $locale = pathinfo($file, PATHINFO_FILENAME); // 'en', 'ar', etc.
            if (! in_array($locale, Language::SUPPORTED_LOCALES, true)) {
                continue;
            }
            $translations = require $file;

            foreach ($translations as $key => $value) {
                if (isset($customized[$locale . "\0" . $key])) {
                    $skipped++;
                    continue;
                }
                $allTranslations[] = [
                    'locale' => $locale,
                    'key' => $key,
                    'value' => $value,
                    'is_default' => $locale === 'en' ? 1 : 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        foreach (array_chunk($allTranslations, 1000) as $chunk) {
            DB::table('translations')->upsert(
                $chunk,
                ['locale', 'key'],
                ['value', 'is_default', 'updated_at']
            );
        }

        if ($skipped > 0) {
            $this->command?->info("Preserved {$skipped} client-customized translation(s).");
        }

        // The seed files above still hold the vendor wording (e.g. الزبون,
        // المستودع). Re-apply the reviewed ELERAKY wording and labels so a
        // fresh install or the update wizard never reverts them; both
        // migrations upsert idempotently and skip customised rows.
        foreach ([
            '2026_12_05_500001_eleraky_arabic_wording_and_missing_translations.php',
            '2026_12_06_000001_translate_store_permissions.php',
            '2026_12_06_000002_translate_pos_cash_drawer.php',
            '2026_12_07_300001_translate_phase4_forms_products.php',
            '2026_12_07_400001_translate_update_page_warning.php',
            '2026_12_08_199001_translate_sales_features.php',
            '2026_12_08_299001_translate_hr_phase4.php',
            '2026_12_08_300006_translate_phase4_storefront.php',
            '2026_12_08_400001_translate_phase4_review_fixes.php',
            '2026_12_09_000001_translate_hr_options.php',
            '2026_12_10_200001_translate_pos_improvements.php',
            '2026_12_11_100001_translate_pos_lookup.php',
            '2026_12_11_200002_translate_pos_shift.php',
            '2026_12_11_300002_translate_pos_recent_sales.php',
        ] as $wording) {
            $path = database_path('migrations/'.$wording);
            if (is_file($path)) {
                (require $path)->up();
            }
        }

        // Single place for strings added after the migrations above:
        // seeders/translations/overrides/{locale}.php. Applied last.
        $this->applyOverrides(database_path('seeders/translations/overrides'), $customized);
    }

    private function applyOverrides(string $dir, array $customized): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $rows = [];
        foreach (File::files($dir) as $file) {
            $locale = pathinfo($file, PATHINFO_FILENAME);
            if (! in_array($locale, Language::SUPPORTED_LOCALES, true)) {
                continue;
            }
            foreach ((array) require $file as $key => $value) {
                if (isset($customized[$locale . "\0" . $key])) {
                    continue;
                }
                $rows[] = [
                    'locale' => $locale, 'key' => $key, 'value' => $value,
                    'is_default' => $locale === 'en' ? 1 : 0,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            DB::table('translations')->upsert($chunk, ['locale', 'key'], ['value', 'is_default', 'updated_at']);
        }
    }
}
