<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: `audit_log_view` opens «سجل العمليات». Granted to the Owner
 * role (id 1) and to every role that can edit roles/permissions today
 * (permissions_edit) — the people who already administer the system.
 */
return new class extends Migration
{
    private const NAME = 'audit_log_view';

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('permission_role')) {
            return;
        }
        // Fresh install before the permissions seeder ran: the seeder adds it.
        $base = DB::table('permissions')->where('name', 'permissions_edit')->value('id');
        if (! $base) {
            return;
        }
        $id = DB::table('permissions')->where('name', self::NAME)->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => self::NAME, 'label' => self::NAME, 'description' => 'View the audit log', 'created_at' => now(), 'updated_at' => now()]);

        $roleIds = DB::table('permission_role')->where('permission_id', $base)->pluck('role_id');
        if (DB::table('roles')->where('id', 1)->exists()) {
            $roleIds->push(1);
        }
        $already = DB::table('permission_role')->where('permission_id', $id)->pluck('role_id')->all();
        $rows = $roleIds->unique()->diff($already)->map(fn ($roleId) => ['permission_id' => $id, 'role_id' => $roleId])->values()->all();
        if ($rows) {
            DB::table('permission_role')->insert($rows);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', self::NAME)->value('id');
        if ($id) {
            DB::table('permission_role')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
