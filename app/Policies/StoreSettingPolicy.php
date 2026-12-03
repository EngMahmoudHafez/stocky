<?php

namespace App\Policies;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Online-store admin abilities.
 *
 * - view (and the legacy create/update/delete): Store_settings_view — read
 *   the store admin screens.
 * - manageOrders   (store_orders_manage):   confirm/ship/cancel orders, quote requests, pending customers
 * - manageRefunds  (store_refunds_manage):  approve/reject returns and refunds
 * - manageCatalog  (store_catalog_manage):  coupons, flash sales, pages, popups, review moderation
 * - manageSettings (store_settings_manage): store settings & menus, shipping methods, tax rates, invite codes
 *
 * While one of the new permission rows does not exist yet (migration not
 * run), its ability falls back to Store_settings_view, as before.
 */
class StoreSettingPolicy
{
    use HandlesAuthorization;

    private const VIEW = 'Store_settings_view';

    public function viewAny(User $user)
    {
        //
    }

    public function view(User $user)
    {
        return $this->has($user, self::VIEW);
    }

    public function create(User $user)
    {
        return $this->has($user, self::VIEW);
    }

    public function update(User $user)
    {
        return $this->has($user, self::VIEW);
    }

    public function delete(User $user)
    {
        return $this->has($user, self::VIEW);
    }

    public function manageOrders(User $user)
    {
        return $this->has($user, 'store_orders_manage', self::VIEW);
    }

    public function manageRefunds(User $user)
    {
        return $this->has($user, 'store_refunds_manage', self::VIEW);
    }

    public function manageCatalog(User $user)
    {
        return $this->has($user, 'store_catalog_manage', self::VIEW);
    }

    public function manageSettings(User $user)
    {
        return $this->has($user, 'store_settings_manage', self::VIEW);
    }

    public function check_record(User $user, $sale)
    {
        return $user->id === $sale->user_id;
    }

    public function restore(User $user)
    {
        //
    }

    public function forceDelete(User $user)
    {
        //
    }

    private function has(User $user, string $name, ?string $fallback = null): bool
    {
        $permission = Permission::where('name', $name)->first()
            ?? ($fallback ? Permission::where('name', $fallback)->first() : null);

        return $permission ? $user->hasRole($permission->roles) : false;
    }
}
