<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Separate store admin permissions (BRD). Until now every store write
 * (confirming/cancelling orders, refunds, coupons, pages, settings…) only
 * needed Store_settings_view. The new permissions are granted to every role
 * that has Store_settings_view today, so nobody loses access; an admin can
 * then take them away per role.
 *
 * No-op on a database without Store_settings_view (fresh install before
 * the permissions seeder ran) — the policies fall back to
 * Store_settings_view while a permission row is missing.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'store_orders_manage' => 'Manage online orders (confirm, ship, cancel, quotes, pending customers)',
        'store_refunds_manage' => 'Approve or reject online returns and refunds',
        'store_catalog_manage' => 'Manage store coupons, flash sales, pages, popups and reviews',
        'store_settings_manage' => 'Manage store settings, shipping, tax rates and invite codes',
    ];

    public function up(): void
    {
        $base = DB::table('permissions')->where('name', 'Store_settings_view')->whereNull('deleted_at')->value('id');
        if (! $base) {
            return;
        }

        $roleIds = DB::table('permission_role')->where('permission_id', $base)->distinct()->pluck('role_id');

        foreach (self::PERMISSIONS as $name => $description) {
            $id = DB::table('permissions')->where('name', $name)->value('id')
                ?? DB::table('permissions')->insertGetId(['name' => $name, 'label' => $name, 'description' => $description, 'created_at' => now(), 'updated_at' => now()]);

            $already = DB::table('permission_role')->where('permission_id', $id)->pluck('role_id')->all();
            $rows = $roleIds->diff($already)->map(fn ($roleId) => ['permission_id' => $id, 'role_id' => $roleId])->values()->all();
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
