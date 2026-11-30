<?php

namespace App\Services\Attendance;

use App\Models\AttendanceSetting;
use App\Models\Employee;
use App\Models\ShiftSetting;
use Illuminate\Support\Carbon;

/**
 * Resolves the shift window an employee is working on a given day.
 *
 * This is the ONE place that turns "which shift, what times, what grace" into
 * concrete instants — every attendance rule (late, overtime, expected hours,
 * auto punch-out) reads from the returned {@see ResolvedShift} rather than a
 * hardcoded literal. Resolution order, all DB-driven:
 *
 *   1. The employee's assigned ShiftSetting (employees.shift_id) — as it
 *      stood on that day: a later move to another shift, or a later edit of
 *      the shift's timings, does not reach back (ShiftHistory).
 *   2. The shift HR nominated as the company default (is_default).
 *
 * Returns null when neither applies. Callers all guard for that and skip,
 * which is the point: an unassigned employee gets no attendance judgement at
 * all rather than a confidently wrong one.
 *
 * This previously fell back to ShiftSetting::query()->first() — an arbitrary
 * row, ordered by nothing in particular. An unassigned UK Sales employee was
 * therefore scored against the 10:30 IT window and marked hours late every
 * single day, with nothing on screen to say why. Which shift covers an
 * unassigned employee is a policy decision, so it is now stated explicitly by
 * HR or not made at all.
 */
class ShiftResolver
{
    public function resolve(Employee $employee, Carbon|string $date): ?ResolvedShift
    {
        $day = $date instanceof Carbon ? $date->copy() : Carbon::parse($date);

        // The shift that applied on that day (ShiftHistory): today's shift
        // unless a recorded change says otherwise, so a past day is never
        // judged against a shift the employee moved to later.
        $shift = app(ShiftHistory::class)->shiftOn($employee, $day) ?? self::companyDefault();
        $settings = self::settings();

        // No assigned shift and no nominated default: refuse to guess.
        if (! $shift) {
            return null;
        }

        [$startRaw, $endRaw, $grace, $standard, $threshold, $break, $name, $breakStartRaw] = $this->sourceValues($shift, $settings);

        if ($startRaw === null || $endRaw === null) {
            return null;
        }

        $start = $this->anchor($startRaw, $day);
        $end = $this->anchor($endRaw, $day);

        // Overnight shift (e.g. 22:00 → 06:00): the end lands on the next day.
        if ($end->lessThanOrEqualTo($start)) {
            $end->addDay();
        }

        $buffer = (int) ($settings->auto_checkout_buffer_minutes ?? 30);

        // The scheduled break (break time + break length). On a night shift a
        // break time earlier than the start is on the next calendar day.
        $breakStart = null;
        $breakEnd = null;
        if ($breakStartRaw !== null && $breakStartRaw !== '' && $break > 0) {
            $breakStart = $this->anchor($breakStartRaw, $day);
            if ($breakStart->lt($start) && $end->gt($start->copy()->endOfDay())) {
                $breakStart->addDay();
            }
            $breakEnd = $breakStart->copy()->addMinutes($break);
        }

        return new ResolvedShift(
            name: $name,
            start: $start,
            end: $end,
            graceMinutes: $grace,
            standardHours: $standard,
            otThresholdHours: $threshold,
            breakMinutes: $break,
            autoCheckoutBufferMinutes: $buffer,
            breakStart: $breakStart,
            breakEnd: $breakEnd,
        );
    }

    /**
     * The shift HR nominated to cover employees without an explicit assignment.
     *
     * Memoised per request: resolve() is called once per employee per day in
     * scoring and report loops, and this would otherwise be a query each time.
     */
    public static function companyDefault(): ?ShiftSetting
    {
        return once(fn (): ?ShiftSetting => ShiftSetting::query()->where('is_default', true)->first());
    }

    /**
     * The attendance settings row, memoised per request like companyDefault()
     * (it was read once per employee per day — 50+ identical queries on a
     * team dashboard). Saving the settings flushes it (AttendanceSetting).
     */
    public static function settings(): ?AttendanceSetting
    {
        return once(fn (): ?AttendanceSetting => AttendanceSetting::query()->first());
    }

    /**
     * Whether attendance can be judged for this employee at all.
     *
     * Surfaces on the employee's own page as "Shift not assigned" and in the
     * HR data-quality flags, so a silent gap becomes a visible task.
     */
    public static function hasResolvableShift(Employee $employee): bool
    {
        return $employee->shift_id !== null || self::companyDefault() !== null;
    }

    /**
     * The shift's own window, with the global attendance setting supplying only
     * the grace period when the shift row leaves it null.
     *
     * The global setting no longer contributes a start/end. Those values
     * (09:00-18:00 here) match no shift the company actually runs, so using
     * them produced late marks against a working day nobody works.
     *
     * @return array{0: mixed, 1: mixed, 2: int, 3: float, 4: float, 5: int, 6: string, 7: mixed}
     */
    protected function sourceValues(ShiftSetting $shift, ?AttendanceSetting $settings): array
    {
        return [
            $shift->start_time,
            $shift->end_time,
            (int) ($shift->grace_minutes ?? $settings->late_grace_period ?? 0),
            (float) ($shift->standard_hours ?? 9.0),
            (float) ($shift->ot_threshold_hours ?? $shift->standard_hours ?? 9.0),
            (int) ($shift->break_duration ?? 0),
            $shift->name ?? 'Shift',
            $shift->break_start_time,
        ];
    }

    /** Anchor a stored time (H:i:s, or a datetime/Carbon) onto the target day. */
    protected function anchor(mixed $time, Carbon $day): Carbon
    {
        $parsed = $time instanceof Carbon ? $time->copy() : Carbon::parse((string) $time);

        return $day->copy()->setTime($parsed->hour, $parsed->minute, $parsed->second);
    }
}
