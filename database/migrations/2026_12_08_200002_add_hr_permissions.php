<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 HR (W2-B) permissions. Each one is granted to the Owner role
 * (id 1) and to every role that already holds the closest existing
 * permission, so nobody loses access to what they could do before.
 *
 * hr_self_service («حسابي») is granted to every existing role: its
 * endpoints only ever return the signed-in user's own employee record, and
 * a user who is not linked to an employee just sees "not linked".
 */
return new class extends Migration
{
    /** name => [description, closest existing permission (null = every role)] */
    private const PERMISSIONS = [
        'attendance_location' => ['See GPS location of attendance', 'attendance'],
        'hr_settings' => ['HR settings (GPS attendance, payroll rules, branch locations)', 'setting_system'],
        'hr_advances' => ['Employee advances (loans)', 'payroll'],
        'hr_adjustments' => ['Employee bonuses and deductions', 'payroll'],
        'hr_payroll_runs' => ['Monthly payroll runs and payslips', 'payroll'],
        'hr_targets' => ['Monthly sales targets', 'Reports_profit'],
        'hr_self_service' => ['My account (own attendance, leave, payslips, advances)', null],
    ];

    public function up(): void
    {
        // Fresh install before the permissions seeder ran: the seeder adds
        // these by name, and an install must not start with only these rows.
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('permission_role') || ! DB::table('permissions')->exists()) {
            return;
        }
        $hasDescription = Schema::hasColumn('permissions', 'description');
        $hasLabel = Schema::hasColumn('permissions', 'label');
        $allRoles = Schema::hasTable('roles') ? DB::table('roles')->whereNull('deleted_at')->pluck('id') : collect();

        foreach (self::PERMISSIONS as $name => [$description, $closest]) {
            $id = DB::table('permissions')->where('name', $name)->value('id');
            if (! $id) {
                $row = ['name' => $name, 'created_at' => now(), 'updated_at' => now()];
                if ($hasLabel) {
                    $row['label'] = $name;
                }
                if ($hasDescription) {
                    $row['description'] = $description;
                }
                $id = DB::table('permissions')->insertGetId($row);
            }

            if ($closest === null) {
                $roleIds = $allRoles;
            } else {
                $baseId = DB::table('permissions')->where('name', $closest)->value('id');
                $roleIds = $baseId ? DB::table('permission_role')->where('permission_id', $baseId)->distinct()->pluck('role_id') : collect();
            }
            if (DB::table('roles')->where('id', 1)->exists()) {
                $roleIds = $roleIds->push(1);
            }

            $already = DB::table('permission_role')->where('permission_id', $id)->pluck('role_id')->all();
            $rows = $roleIds->unique()->diff($already)->map(fn ($roleId) => ['permission_id' => $id, 'role_id' => $roleId])->values()->all();
            if ($rows) {
                DB::table('permission_role')->insert($rows);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }
};
