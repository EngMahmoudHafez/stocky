<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Illuminate\Support\Facades\DB;

/** Phase 3: ZATCA / Pharmacy / Demo Data sections get hidden by path flags. */
class TranslationsSettingsFlagsMigrationTest extends MysqlTestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_12_05_500002_hide_unused_system_settings_sections.php');
    }

    private function flags(): array
    {
        return json_decode((string) DB::table('settings')->value('module_flags'), true) ?: [];
    }

    public function test_it_adds_the_path_flags_and_keeps_existing_ones(): void
    {
        $this->retailBasics();
        DB::table('settings')->update(['module_flags' => json_encode(['hospital' => false, '/settings/demo-data' => true])]);

        $this->migration()->up();

        $flags = $this->flags();
        $this->assertFalse($flags['hospital']);
        $this->assertFalse($flags['/settings/zatca']);
        $this->assertFalse($flags['/settings/pharmacy']);
        // An admin's explicit choice is never overwritten.
        $this->assertTrue($flags['/settings/demo-data']);
    }

    public function test_a_null_map_keeps_every_module_enabled(): void
    {
        $this->retailBasics();
        DB::table('settings')->update(['module_flags' => null]);

        $this->migration()->up();
        $this->migration()->up();

        $this->assertSame(['/settings/zatca' => false, '/settings/pharmacy' => false, '/settings/demo-data' => false], $this->flags());
    }
}
