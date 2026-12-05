<?php

namespace App\Console\Commands;

use App\Models\Language;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Safe to run on every deploy, on live data:
 *   1. adds keys that exist in the shipped string tables
 *      (database/seeders/translations/{locale}.php) but not in the database
 *      yet. Existing rows are never touched: those tables still hold the
 *      vendor wording, and live rows carry reviewed wording from earlier
 *      migrations (re-running TranslationSeeder would revert it);
 *   2. applies database/seeders/translations/overrides/{locale}.php, the
 *      deliberate new/changed strings, except rows the client edited in the
 *      Translations screen (is_customized).
 */
class SyncTranslations extends Command
{
    protected $signature = 'translations:sync {--dry-run : Show the counts without writing}';

    protected $description = 'Add missing UI strings and apply translation overrides, keeping existing and client-edited texts';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $customized = [];
        foreach (DB::table('translations')->where('is_customized', 1)->get(['locale', 'key']) as $row) {
            $customized[$row->locale."\0".$row->key] = true;
        }

        $added = 0;
        foreach ($this->tables(database_path('seeders/translations')) as $locale => $strings) {
            $existing = DB::table('translations')->where('locale', $locale)->pluck('key')->flip();
            $rows = [];
            foreach ($strings as $key => $value) {
                if (! isset($existing[$key])) {
                    $rows[] = $this->row($locale, $key, $value);
                }
            }
            $added += count($rows);
            if (! $dry) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('translations')->insertOrIgnore($chunk);
                }
            }
        }

        $overridden = 0;
        $kept = 0;
        foreach ($this->tables(database_path('seeders/translations/overrides')) as $locale => $strings) {
            $rows = [];
            foreach ($strings as $key => $value) {
                if (isset($customized[$locale."\0".$key])) {
                    $kept++;

                    continue;
                }
                $rows[] = $this->row($locale, $key, $value);
            }
            $overridden += count($rows);
            if (! $dry) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('translations')->upsert($chunk, ['locale', 'key'], ['value', 'updated_at']);
                }
            }
        }

        $this->info(($dry ? '[dry run] ' : '')."Added {$added} missing string(s), applied {$overridden} override(s), kept {$kept} client-edited override target(s).");

        return self::SUCCESS;
    }

    /** @return array<string, array<string, string>> locale => [key => text] */
    private function tables(string $dir): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $tables = [];
        foreach (File::files($dir) as $file) {
            $locale = pathinfo($file, PATHINFO_FILENAME);
            if (in_array($locale, Language::SUPPORTED_LOCALES, true)) {
                $tables[$locale] = (array) require $file;
            }
        }

        return $tables;
    }

    private function row(string $locale, string $key, $value): array
    {
        return [
            'locale' => $locale, 'key' => $key, 'value' => (string) $value,
            'is_default' => $locale === 'en' ? 1 : 0,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
