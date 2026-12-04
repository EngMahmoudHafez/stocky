<?php

declare(strict_types=1);

namespace App\Services\Hr;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HR switches stored in hr_settings (key/value). Missing keys fall back to
 * DEFAULTS, so a fresh install behaves like before the feature: GPS not
 * enforced, no automatic absence or late deduction.
 */
class HrSettings
{
    public const DEFAULTS = [
        // GPS attendance
        'gps_enforced' => 0,            // 1 = refuse clock-in/out outside the branch radius
        'gps_default_radius' => 100,    // metres, when the branch has coordinates but no radius
        'gps_accuracy_cap' => 50,       // metres of GPS accuracy added to the radius, at most
        // Payroll run
        'absence_deduction' => 0,       // 1 = deduct unexcused absent working days
        'late_deduction' => 0,          // 1 = deduct late minutes (minute rate of the day)
        'late_grace_minutes' => 0,      // minutes per day not deducted
    ];

    private ?array $cache = null;

    public function all(): array
    {
        if ($this->cache === null) {
            $stored = Schema::hasTable('hr_settings')
                ? DB::table('hr_settings')->pluck('value', 'key')->all()
                : [];
            $values = [];
            foreach (self::DEFAULTS as $key => $default) {
                $values[$key] = array_key_exists($key, $stored) && $stored[$key] !== null && $stored[$key] !== ''
                    ? (int) $stored[$key] : $default;
            }
            $this->cache = $values;
        }

        return $this->cache;
    }

    public function get(string $key): int
    {
        return (int) ($this->all()[$key] ?? self::DEFAULTS[$key] ?? 0);
    }

    public function save(array $values): array
    {
        foreach (array_intersect_key($values, self::DEFAULTS) as $key => $value) {
            DB::table('hr_settings')->updateOrInsert(['key' => $key], ['value' => (string) (int) $value, 'updated_at' => now(), 'created_at' => now()]);
        }
        $this->cache = null;

        return $this->all();
    }
}
