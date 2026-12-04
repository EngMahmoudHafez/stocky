<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Database\Seeders\TranslationSeeder;
use Illuminate\Support\Facades\DB;

/** Re-running the translation seeder (installer / update wizard) keeps the reviewed wording. */
class TranslationSeederKeepsWordingTest extends MysqlTestCase
{
    public function test_seeder_does_not_revert_the_glossary(): void
    {
        $this->seed(TranslationSeeder::class);

        $this->assertSame('العميل', DB::table('translations')->where(['locale' => 'ar', 'key' => 'Customer'])->value('value'));
        $this->assertSame('تعديل إعدادات المتجر', DB::table('translations')->where(['locale' => 'ar', 'key' => 'store_settings_manage'])->value('value'));
    }
}
