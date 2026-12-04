<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Permission checks for the Phase 4 HR screens. Unlike the legacy policies,
 * a permission row that is missing (migration not run yet) simply means
 * "not allowed" instead of a null-dereference 500.
 */
class HrAccess
{
    public function can(?User $user, string ...$permissions): bool
    {
        if (! $user) {
            return false;
        }
        $roleIds = DB::table('role_user')->where('user_id', $user->id)->pluck('role_id')->push($user->role_id)->filter()->unique();

        return DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->whereIn('permission_role.role_id', $roleIds)
            ->whereIn('permissions.name', $permissions)
            ->exists();
    }

    public function authorize(?User $user, string ...$permissions): void
    {
        abort_unless($this->can($user, ...$permissions), 403, __('hr.forbidden'));
    }

    /** The live employee linked to this login, or null. */
    public function employeeOf(?User $user): ?Employee
    {
        if (! $user) {
            return null;
        }

        return Employee::whereNull('deleted_at')->where('user_id', $user->id)->first();
    }

    /** Warehouses the user may see (all, or the assigned ones). */
    public function warehouseIds(User $user): array
    {
        return \App\Services\ProfitService::warehouseIdsFor($user);
    }
}
