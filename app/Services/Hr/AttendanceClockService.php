<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Clock-in / clock-out by the employee from the browser.
 *
 * The first press of the day opens a row (clock_in_out = 1, clock_out = ''),
 * the next press closes the open row. The open row is found by employee, not
 * by "today", so a shift that ends after midnight closes yesterday's row.
 *
 * GPS: the browser sends lat/lng/accuracy. With enforcement on, the distance
 * to the employee's branch must be within radius + min(accuracy, cap);
 * otherwise the request is refused with an Arabic message. With enforcement
 * off, coordinates are stored when given and nothing is refused.
 */
class AttendanceClockService
{
    private const EARTH_RADIUS_M = 6371000.0;

    public function __construct(private HrSettings $settings) {}

    /** Great-circle distance in metres. */
    public static function distance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * self::EARTH_RADIUS_M * asin(min(1.0, sqrt($a)));
    }

    /** The open (clocked-in, not out) row of the employee from today or yesterday. */
    public function openRow(Employee $employee): ?Attendance
    {
        return Attendance::whereNull('deleted_at')->where('employee_id', $employee->id)
            ->where('clock_in_out', 1)
            ->whereDate('date', '>=', Carbon::today()->subDay()->toDateString())
            ->orderByDesc('date')->orderByDesc('id')->first();
    }

    /**
     * @param  array{lat?: float|null, lng?: float|null, accuracy?: float|null}  $position
     * @return array{action: string, attendance: Attendance, distance: ?float}
     */
    public function clock(Employee $employee, User $user, array $position, string $ip): array
    {
        return DB::transaction(function () use ($employee, $user, $position, $ip) {
            // Serialise presses of the same employee (double tap = one action).
            Employee::whereKey($employee->id)->lockForUpdate()->first();
            $employee->loadMissing('office_shift');

            $distance = $this->checkPosition($employee, $position);
            $geo = fn (string $side) => [
                $side.'_lat' => $position['lat'] ?? null,
                $side.'_lng' => $position['lng'] ?? null,
                $side.'_accuracy' => isset($position['accuracy']) ? round((float) $position['accuracy'], 1) : null,
                $side.'_distance' => $distance !== null ? round($distance, 1) : null,
            ];
            $now = Carbon::now();

            $open = $this->openRow($employee);
            if ($open) {
                $date = Carbon::parse($open->date)->toDateString();
                $clockIn = AttendanceCalculator::timeOn($date, $open->clock_in) ?? $now->copy();
                $clockOut = $now->copy()->second(0);
                if ($clockOut->lt($clockIn)) {
                    $clockOut = $clockIn->copy();
                }
                $open->update(AttendanceCalculator::figures($employee, $date, $clockIn, $clockOut) + $geo('clock_out') + [
                    'clock_in_out' => 0,
                    'clock_out_ip' => $ip,
                ]);

                return ['action' => 'out', 'attendance' => $open->fresh(), 'distance' => $distance];
            }

            $today = $now->toDateString();
            if (Attendance::whereNull('deleted_at')->where('employee_id', $employee->id)->whereDate('date', $today)->exists()) {
                throw ValidationException::withMessages(['clock' => __('hr.already_clocked_today')]);
            }
            $clockIn = $now->copy()->second(0);
            $row = Attendance::create([
                'user_id' => $user->id,
                'employee_id' => $employee->id,
                'company_id' => $employee->company_id,
                'warehouse_id' => $employee->warehouse_id,
                'date' => $today,
                'clock_in' => $clockIn->format('H:i'),
                'clock_in_ip' => $ip,
                'clock_out' => '',
                'clock_out_ip' => '',
                'clock_in_out' => 1,
                'late_time' => AttendanceCalculator::lateOnly($employee, $today, $clockIn),
                'depart_early' => '00:00',
                'overtime' => '00:00',
                'total_work' => '00:00',
                'status' => 'present',
            ] + $geo('clock_in'));

            return ['action' => 'in', 'attendance' => $row, 'distance' => $distance];
        });
    }

    /** Distance to the branch (null when unknown); throws when enforcement refuses. */
    private function checkPosition(Employee $employee, array $position): ?float
    {
        $enforced = $this->settings->get('gps_enforced') === 1;
        $lat = $position['lat'] ?? null;
        $lng = $position['lng'] ?? null;
        $hasFix = is_numeric($lat) && is_numeric($lng);
        $branch = $employee->warehouse_id
            ? DB::table('warehouses')->whereNull('deleted_at')->where('id', $employee->warehouse_id)->first()
            : null;
        $branchHasPoint = $branch && $branch->latitude !== null && $branch->longitude !== null;

        $distance = ($hasFix && $branchHasPoint)
            ? self::distance((float) $lat, (float) $lng, (float) $branch->latitude, (float) $branch->longitude)
            : null;

        if (! $enforced) {
            return $distance;
        }
        if (! $branch) {
            $this->refuse('gps_no_branch');
        }
        if (! $branchHasPoint) {
            $this->refuse('gps_branch_no_location', ['branch' => $branch->name]);
        }
        if (! $hasFix) {
            $this->refuse('gps_required');
        }

        $radius = (float) ($branch->geofence_radius ?: $this->settings->get('gps_default_radius'));
        $tolerance = min(max(0.0, (float) ($position['accuracy'] ?? 0)), (float) $this->settings->get('gps_accuracy_cap'));
        if ($distance > $radius + $tolerance) {
            $this->refuse('gps_outside', ['distance' => (int) round($distance), 'radius' => (int) $radius, 'branch' => $branch->name]);
        }

        return $distance;
    }

    private function refuse(string $key, array $replace = []): never
    {
        throw ValidationException::withMessages(['location' => __('hr.'.$key, $replace)]);
    }
}
