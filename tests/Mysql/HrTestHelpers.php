<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Phase 4 – W2-B fixtures: employees linked to logins and branches, HR settings. */
trait HrTestHelpers
{
    /** Saturday…Thursday 10:00–18:00, Friday off (a common Egyptian retail shift). */
    protected function sixDayShift(string $in = '10:00', string $out = '18:00'): array
    {
        $days = [];
        foreach (['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'] as $day) {
            $days[$day] = [$in, $out];
        }

        return $days;
    }

    /** An employee with a login holding $permissions (default: «حسابي» only). */
    protected function linkedEmployee(array $shift, ?int $warehouseId, array $permissions = ['hr_self_service'], array $attrs = []): array
    {
        $user = $this->userWith($permissions);
        if ($warehouseId) {
            DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $warehouseId]);
        }
        $hr = $this->employee($shift, $attrs + ['user_id' => $user->id, 'warehouse_id' => $warehouseId]);

        return $hr + ['user' => $user];
    }

    protected function hrSetting(string $key, int $value): void
    {
        DB::table('hr_settings')->updateOrInsert(['key' => $key], ['value' => (string) $value]);
        app()->forgetInstance(\App\Services\Hr\HrSettings::class);
    }

    protected function locateBranch(int $warehouseId, float $lat, float $lng, ?int $radius = 100): void
    {
        DB::table('warehouses')->where('id', $warehouseId)->update(['latitude' => $lat, 'longitude' => $lng, 'geofence_radius' => $radius]);
    }

    protected function signInAs(User $user): void
    {
        $this->signIn($user);
    }
}
