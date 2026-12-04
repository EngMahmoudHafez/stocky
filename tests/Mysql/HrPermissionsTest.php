<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Database\Seeders\PermissionsSeeder;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B permissions: listed in the role editor, seeded, and granted so nobody loses access. */
class HrPermissionsTest extends MysqlTestCase
{
    private const ADDED = ['attendance_location', 'hr_settings', 'hr_advances', 'hr_adjustments', 'hr_payroll_runs', 'hr_targets', 'hr_self_service'];

    private function migration()
    {
        return require base_path('database/migrations/2026_12_08_200002_add_hr_permissions.php');
    }

    public function test_role_editor_lists_and_seeder_creates_every_hr_permission(): void
    {
        $editor = file_get_contents(base_path('resources/src/config/permissions.js'));
        $this->seed(PermissionsSeeder::class);
        foreach (self::ADDED as $name) {
            $this->assertStringContainsString('"v": "'.$name.'"', $editor, "$name missing from the role editor");
            $this->assertSame(1, DB::table('permissions')->where('name', $name)->count(), $name);
        }
    }

    public function test_arabic_labels_are_written_and_customised_ones_kept(): void
    {
        DB::table('translations')->updateOrInsert(['locale' => 'ar', 'key' => 'My_Account'], ['value' => 'صفحتي', 'is_customized' => 1]);

        (require base_path('database/migrations/2026_12_08_299001_translate_hr_phase4.php'))->up();

        $this->assertSame('سلف الموظفين', DB::table('translations')->where(['locale' => 'ar', 'key' => 'hr_advances'])->value('value'));
        $this->assertSame('صفحتي', DB::table('translations')->where(['locale' => 'ar', 'key' => 'My_Account'])->value('value'));
    }

    public function test_migration_grants_owner_and_the_roles_with_the_closest_permission(): void
    {
        $this->seed(PermissionsSeeder::class);
        DB::table('permissions')->whereIn('name', self::ADDED)->delete(); // an install from before this release
        DB::table('roles')->insert(['id' => 1, 'name' => 'Owner', 'label' => 'Owner', 'status' => 1]);
        $hr = DB::table('roles')->insertGetId(['name' => 'HR', 'label' => 'HR', 'status' => 1]);
        $cashier = DB::table('roles')->insertGetId(['name' => 'Cashier', 'label' => 'Cashier', 'status' => 1]);
        foreach (['payroll', 'attendance'] as $name) {
            DB::table('permission_role')->insert(['role_id' => $hr, 'permission_id' => DB::table('permissions')->where('name', $name)->value('id')]);
        }

        $this->migration()->up();
        $this->migration()->up(); // idempotent

        $has = fn (int $role, string $name) => DB::table('permission_role')->where('role_id', $role)
            ->where('permission_id', DB::table('permissions')->where('name', $name)->value('id'))->count();
        foreach (self::ADDED as $name) {
            $this->assertSame(1, $has(1, $name), "owner lacks $name");
        }
        $this->assertSame(1, $has($hr, 'hr_payroll_runs'));
        $this->assertSame(1, $has($hr, 'hr_advances'));
        $this->assertSame(1, $has($hr, 'attendance_location'));
        $this->assertSame(0, $has($hr, 'hr_settings'));
        $this->assertSame(0, $has($cashier, 'hr_payroll_runs'));
        $this->assertSame(1, $has($cashier, 'hr_self_service'));
    }
}
