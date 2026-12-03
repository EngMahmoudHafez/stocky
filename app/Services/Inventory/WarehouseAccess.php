<?php

namespace App\Services\Inventory;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Can this user work with this warehouse? Same rule as
 * TransferPolicy::warehouseAccess(): users.is_all_warehouses, or a
 * user_warehouse row. A deleted warehouse is never usable.
 */
final class WarehouseAccess
{
    public static function allows(?User $user, $warehouseId): bool
    {
        if (! $user || ! is_numeric($warehouseId)) {
            return false;
        }
        $warehouseId = (int) $warehouseId;
        if (! DB::table('warehouses')->where('id', $warehouseId)->whereNull('deleted_at')->exists()) {
            return false;
        }

        return (bool) $user->is_all_warehouses
            || DB::table('user_warehouse')->where('user_id', $user->id)->where('warehouse_id', $warehouseId)->exists();
    }

    /** Abort with 403 (Arabic/English message) unless the user may use the warehouse. */
    public static function authorize(?User $user, $warehouseId): void
    {
        abort_unless(self::allows($user, $warehouseId), 403, __('inventory.warehouse_denied'));
    }
}
