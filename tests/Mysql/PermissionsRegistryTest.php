<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Database\Seeders\PermissionsSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Saving a role re-attaches only the permissions the role editor lists, so
 * every permission a migration adds must be listed there (and seeded).
 */
class PermissionsRegistryTest extends MysqlTestCase
{
    private const ADDED = ['transfer_receive', 'store_orders_manage', 'store_refunds_manage', 'store_catalog_manage', 'store_settings_manage'];

    public function test_role_editor_lists_every_added_permission(): void
    {
        $editor = file_get_contents(base_path('resources/src/config/permissions.js'));
        foreach (self::ADDED as $name) {
            $this->assertStringContainsString('"v": "'.$name.'"', $editor, "$name missing from the role editor");
        }
    }

    public function test_fresh_seed_contains_them_and_reseed_is_safe(): void
    {
        $this->seed(PermissionsSeeder::class);
        foreach (self::ADDED as $name) {
            $this->assertSame(1, DB::table('permissions')->where('name', $name)->count(), $name);
        }
    }

    public function test_arabic_labels_exist_for_store_permissions(): void
    {
        (require base_path('database/migrations/2026_12_06_000001_translate_store_permissions.php'))->up();

        $this->assertSame('تعديل إعدادات المتجر', DB::table('translations')->where(['locale' => 'ar', 'key' => 'store_settings_manage'])->value('value'));
    }
}
