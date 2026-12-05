<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 – W2-A: `exchange_credit` — leave the money the shop owes after an
 * exchange as customer credit instead of cash from the drawer. Granted to
 * the Owner role (id 1) and to every role that can already refund returns
 * from the drawer (payment_returns_add), so nobody loses an option.
 */
return new class extends Migration
{
    private const NAME = 'exchange_credit';

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('permission_role')) {
            return;
        }
        // Fresh install before the permissions seeder ran: the seeder adds it.
        $base = DB::table('permissions')->where('name', 'payment_returns_add')->value('id');
        if (! $base) {
            return;
        }
        $id = DB::table('permissions')->where('name', self::NAME)->value('id')
            ?? DB::table('permissions')->insertGetId(['name' => self::NAME, 'label' => self::NAME, 'description' => 'Leave the exchange difference as customer credit', 'created_at' => now(), 'updated_at' => now()]);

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
