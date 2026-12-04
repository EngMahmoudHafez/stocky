<?php

declare(strict_types=1);

namespace App\Services\Hr;

use App\Models\Employee;
use Carbon\Carbon;

/**
 * Late / early-departure / overtime against the employee's office shift for
 * the weekday of the attendance date. Shared by the manual attendance form
 * and the GPS clock-in/out.
 *
 * - Shift times may be stored as "11:00" or "11:00AM"/"17:00PM" (both exist).
 * - An early clock-in is kept as entered (it is not replaced by the shift start).
 * - A shift or a clock-out past midnight is counted on the next day.
 * - A day without a shift (day off) gets the hours worked only.
 */
class AttendanceCalculator
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** "11:00", "11:00:00", "05:00 PM", "17:00PM" on the given date; null when empty or unreadable. */
    public static function timeOn(string $date, $value): ?Carbon
    {
        $value = strtoupper(trim((string) $value));
        if (! preg_match('/^(\d{1,2}):(\d{2})(?::\d{2})?\s*(AM|PM)?$/', $value, $m)) {
            return null;
        }
        [$hour, $minute, $suffix] = [(int) $m[1], (int) $m[2], $m[3] ?? ''];
        if ($suffix === 'PM' && $hour < 12) {
            $hour += 12; // "05:00PM" (12-hour); "17:00PM" (24-hour + suffix) is already right
        } elseif ($suffix === 'AM' && $hour === 12) {
            $hour = 0;
        }
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return Carbon::parse($date)->setTime($hour, $minute);
    }

    public static function hhmm(float $minutes): string
    {
        $minutes = (int) round(abs($minutes));

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public static function minutes(?string $hhmm): int
    {
        if (! $hhmm || ! preg_match('/^(\d+):(\d{2})/', $hhmm, $m)) {
            return 0;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /** [start, end] of the employee's shift on $date, or null on a day off. */
    public static function shiftOn(?Employee $employee, string $date): ?array
    {
        $shift = $employee?->office_shift;
        $day = strtolower(Carbon::parse($date)->format('l'));
        $in = self::timeOn($date, $shift->{$day.'_in'} ?? null);
        $out = self::timeOn($date, $shift->{$day.'_out'} ?? null);
        if (! $in || ! $out) {
            return null;
        }
        if ($out->lte($in)) {
            $out->addDay(); // overnight shift
        }

        return [$in, $out];
    }

    /**
     * Working weekdays of the employee's shift (a weekday with a start time).
     * An employee whose shift has no times at all works every day.
     */
    public static function workDays(?Employee $employee): array
    {
        $shift = $employee?->office_shift;
        $days = [];
        foreach (self::DAYS as $day) {
            if ($shift && trim((string) $shift->{$day.'_in'}) !== '') {
                $days[] = $day;
            }
        }

        return $days === [] ? self::DAYS : $days;
    }

    /** late_time on clock-in only (clock-out not known yet). */
    public static function lateOnly(Employee $employee, string $date, Carbon $clockIn): string
    {
        $shift = self::shiftOn($employee, $date);

        return $shift && $clockIn->gt($shift[0]) ? self::hhmm($shift[0]->diffInMinutes($clockIn)) : '00:00';
    }

    /** Full figures for a finished day. $clockOut must already be after $clockIn. */
    public static function figures(Employee $employee, string $date, Carbon $clockIn, Carbon $clockOut): array
    {
        $data = [
            'clock_in' => $clockIn->format('H:i'),
            'clock_out' => $clockOut->format('H:i'),
            'total_work' => self::hhmm($clockIn->diffInMinutes($clockOut)),
            'late_time' => '00:00',
            'depart_early' => '00:00',
            'overtime' => '00:00',
        ];

        $shift = self::shiftOn($employee, $date);
        if (! $shift) {
            return $data; // day off: hours worked only
        }
        [$shiftIn, $shiftOut] = $shift;

        if ($clockIn->gt($shiftIn)) {
            $data['late_time'] = self::hhmm($shiftIn->diffInMinutes($clockIn));
        }
        if ($clockOut->lt($shiftOut)) {
            $data['depart_early'] = self::hhmm($clockOut->diffInMinutes($shiftOut));
        } elseif ($clockOut->gt($shiftOut)) {
            $data['overtime'] = self::hhmm($shiftOut->diffInMinutes($clockOut));
        }

        return $data;
    }
}
