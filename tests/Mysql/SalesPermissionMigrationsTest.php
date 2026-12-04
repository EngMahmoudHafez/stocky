<?php

declare(strict_types=1);

namespace Tests\Mysql;

use Database\Seeders\PermissionsSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Phase 4 – W2-A: on a live install (permissions already seeded) each new
 * permission migration inserts the permission and grants it to the Owner
 * role and to the roles holding the closest existing permission — never to
 * everyone else.
 */
class SalesPermissionMigrationsTest extends MysqlTestCase
{
    public static function migrations(): array
    {
        return [
            'exchange_credit' => ['2026_12_08_100002_add_exchange_credit_permission.php', 'exchange_credit', 'payment_returns_add'],
            'audit_log_view' => ['2026_12_08_100004_add_audit_log_view_permission.php', 'audit_log_view', 'permissions_edit'],
            'discount_approve' => ['2026_12_08_100006_add_discount_approve_permission.php', 'discount_approve', 'permissions_edit'],
        ];
    }

    #[DataProvider('migrations')]
    public function test_migration_grants_owner_and_closest_roles_only(string $file, string $name, string $base): void
    {
        $this->seed(PermissionsSeeder::class);
        DB::table('permissions')->where('name', $name)->delete(); // as before the deploy

        if (! DB::table('roles')->where('id', 1)->exists()) {
            DB::table('roles')->insert(['id' => 1, 'name' => 'Owner', 'label' => 'Owner', 'status' => 1]);
        }
        $manager = DB::table('roles')->insertGetId(['name' => 'Manager', 'label' => 'Manager', 'status' => 1]);
        $cashier = DB::table('roles')->insertGetId(['name' => 'Cashier', 'label' => 'Cashier', 'status' => 1]);
        DB::table('permission_role')->insert(['role_id' => $manager, 'permission_id' => DB::table('permissions')->where('name', $base)->value('id')]);
        DB::table('permission_role')->insert(['role_id' => $cashier, 'permission_id' => DB::table('permissions')->where('name', 'Sales_view')->value('id')]);

        $migration = require database_path('migrations/'.$file);
        $migration->up();
        $migration->up(); // re-run safe

        $this->assertSame(1, DB::table('permissions')->where('name', $name)->count());
        $id = DB::table('permissions')->where('name', $name)->value('id');
        $granted = DB::table('permission_role')->where('permission_id', $id)->pluck('role_id')->map(fn ($r) => (int) $r)->sort()->values()->all();
        $this->assertSame([1, $manager], $granted);
    }
}
