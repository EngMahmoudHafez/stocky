<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/**
 * The phase-3 translations migration rewrites Arabic wording and adds missing
 * keys by (locale, key) — without touching rows the client customized.
 */
class TranslationsWordingMigrationTest extends MysqlTestCase
{
    private const FILE = 'migrations/2026_12_05_500001_eleraky_arabic_wording_and_missing_translations.php';

    private function migration(): object
    {
        return require database_path(self::FILE);
    }

    private function value(string $locale, string $key): ?string
    {
        return DB::table('translations')->where(['locale' => $locale, 'key' => $key])->value('value');
    }

    private function seedRow(string $locale, string $key, string $value, bool $customized = false): void
    {
        DB::table('translations')->updateOrInsert(
            ['locale' => $locale, 'key' => $key],
            ['value' => $value, 'is_default' => $locale === 'en' ? 1 : 0, 'is_customized' => $customized ? 1 : 0]
        );
    }

    public function test_it_rewrites_existing_rows_and_adds_missing_ones(): void
    {
        DB::table('translations')->delete();
        $this->seedRow('ar', 'Error_Server', 'old value');
        $this->seedRow('ar', 'Unrelated_Key', 'يبقى كما هو');

        $this->migration()->up();

        $this->assertSame('حدث خطأ في السيرفر، حاول مرة أخرى أو تواصل مع الدعم الفني', $this->value('ar', 'Error_Server'));
        $this->assertSame('Can\'t reach the server. Check the internet connection and try again', $this->value('en', 'Error_Network'));
        $this->assertSame('يبقى كما هو', $this->value('ar', 'Unrelated_Key'));
        // One row per (locale, key) — the upsert never duplicates.
        $this->assertSame(1, DB::table('translations')->where(['locale' => 'ar', 'key' => 'Error_Server'])->count());
    }

    public function test_it_applies_the_egyptian_glossary_to_seeded_legacy_rows(): void
    {
        DB::table('translations')->delete();
        $this->seedRow('ar', 'Customers', 'الزبائن');
        $this->seedRow('ar', 'Warehouse', 'المستودع');
        $this->seedRow('ar', 'warehouse', 'المستودع');
        $this->seedRow('ar', 'Damages', 'الأضرار');
        $this->seedRow('ar', 'SalesReturn', 'عائد المبيعات');
        $this->seedRow('ar', 'Delete_Text', ' !لن تتمكن من التراجع عن هذا');
        $this->seedRow('ar', 'City', 'City');
        $this->seedRow('en', 'Customers', 'Customers');

        $this->migration()->up();

        $this->assertSame('العملاء', $this->value('ar', 'Customers'));
        // The key column is case-sensitive: both casings are rewritten.
        $this->assertSame('المخزن', $this->value('ar', 'Warehouse'));
        $this->assertSame('المخزن', $this->value('ar', 'warehouse'));
        $this->assertSame('التالف', $this->value('ar', 'Damages'));
        $this->assertSame('مرتجع مبيعات', $this->value('ar', 'SalesReturn'));
        $this->assertSame('لن تتمكن من التراجع عن هذا الإجراء!', $this->value('ar', 'Delete_Text'));
        $this->assertSame('المدينة', $this->value('ar', 'City'));
        // English rows the migration doesn't list are untouched.
        $this->assertSame('Customers', $this->value('en', 'Customers'));
        // Browser-tab titles and system-settings strings are present in both locales.
        $this->assertSame('إضافة منتج', $this->value('ar', 'Add Product'));
        $this->assertSame('Add Product', $this->value('en', 'Add Product'));
        $this->assertNotNull($this->value('ar', 'SysSettings_Modules'));
    }

    public function test_client_customized_rows_are_never_overwritten(): void
    {
        $this->seedRow('ar', 'Error_Server', 'نص العميل', customized: true);

        $this->migration()->up();

        $this->assertSame('نص العميل', $this->value('ar', 'Error_Server'));
    }

    public function test_running_it_twice_is_harmless(): void
    {
        $this->migration()->up();
        $count = DB::table('translations')->count();
        $this->migration()->up();

        $this->assertSame($count, DB::table('translations')->count());
    }

    public function test_every_row_has_a_non_empty_value_and_no_banned_arabic_terms(): void
    {
        $seen = [];
        foreach ($this->migration()::rows() as [$locale, $key, $value]) {
            $this->assertContains($locale, ['ar', 'en']);
            $this->assertNotSame('', trim($value), "{$locale}.{$key} is empty");
            if ($locale === 'ar') {
                $this->assertDoesNotMatchRegularExpression('/زبون|زبائن|مستودع|الأضرار/u', $value, "ar.{$key} still uses an old term");
            }
            $seen[$locale . '.' . $key] = true;
        }
        $this->assertNotEmpty($seen);
    }
}
