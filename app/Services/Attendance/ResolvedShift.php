<?php

namespace App\Services\Attendance;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * A fully-resolved shift window for one employee on one calendar day.
 *
 * Every attendance calculation — late marks, expected hours, overtime, the
 * auto punch-out boundary — reads its numbers from here so nothing is ever
 * hardcoded. All fields originate from the employee's assigned ShiftSetting
 * (or the global AttendanceSetting fallback), resolved by {@see ShiftResolver}.
 */
readonly class ResolvedShift
{
    public function __construct(
        public string $name,
        public Carbon $start,
        public Carbon $end,
        public int $graceMinutes,
        public float $standardHours,
        public float $otThresholdHours,
        public int $breakMinutes,
        public int $autoCheckoutBufferMinutes,
        /** The scheduled break: from breakStart for breakMinutes. Null when the shift has no break time. */
        public ?Carbon $breakStart = null,
        public ?Carbon $breakEnd = null,
    ) {}

    /** Whether the shift has a scheduled break window. */
    public function hasBreakWindow(): bool
    {
        return $this->breakStart !== null && $this->breakEnd !== null && $this->breakEnd->gt($this->breakStart);
    }

    /** Whether a moment is within the shift's hours (from its start, until its end). */
    public function coversTime(CarbonInterface $at): bool
    {
        return $at->gte($this->start) && $at->lt($this->end);
    }

    /**
     * Whether stepping out at this moment starts a break: during the shift's
     * hours and, when the shift has a break time, inside it.
     */
    public function isBreakTime(CarbonInterface $at): bool
    {
        return $this->coversTime($at)
            && (! $this->hasBreakWindow() || ($at->gte($this->breakStart) && $at->lt($this->breakEnd)));
    }

    /**
     * Split a stretch of time out (an OUT to the next IN) into break and time
     * away, in whole minutes. Only the part during the shift's hours counts:
     * time out before the shift starts or after it ends is neither (4 Dec
     * 2026). Of that part, the break is what falls inside the shift's break
     * window and the rest is time away; without a break window it is all
     * break.
     *
     * @return array{0: int, 1: int} [break minutes, away minutes]
     */
    public function splitTimeOut(CarbonInterface $from, CarbonInterface $to): array
    {
        return self::split($this, $from, $to);
    }

    /**
     * splitTimeOut() for a shift that may be unknown (no shift = all break).
     *
     * @return array{0: int, 1: int}
     */
    public static function split(?self $shift, CarbonInterface $from, CarbonInterface $to): array
    {
        $total = (int) max(0, $from->diffInMinutes($to));
        if ($shift === null || $total === 0) {
            return [$total, 0];
        }

        $inShift = min($total, self::overlapMinutes($from, $to, $shift->start, $shift->end));
        if (! $shift->hasBreakWindow()) {
            return [$inShift, 0];
        }

        // The break window, within the shift's hours.
        $windowStart = $shift->breakStart->max($shift->start);
        $windowEnd = $shift->breakEnd->min($shift->end);
        $break = $windowEnd->gt($windowStart) ? min($inShift, self::overlapMinutes($from, $to, $windowStart, $windowEnd)) : 0;

        return [$break, $inShift - $break];
    }

    /** Whole minutes two stretches of time share. */
    private static function overlapMinutes(CarbonInterface $from, CarbonInterface $to, CarbonInterface $start, CarbonInterface $end): int
    {
        $seconds = min($to->getTimestamp(), $end->getTimestamp()) - max($from->getTimestamp(), $start->getTimestamp());

        return (int) floor(max(0, $seconds) / 60);
    }

    /** The instant after which an arrival is counted late (start + grace). */
    public function lateCutoff(): Carbon
    {
        return $this->start->copy()->addMinutes($this->graceMinutes);
    }

    /**
     * Whether a check-in at the given time is late for this shift. Compared
     * at minute precision — spec §3.2: with a 10:30 start and 5 minutes'
     * grace, 10:35 (any second of it) is on time and 10:36 onwards is late.
     */
    public function isLate(Carbon $checkIn): bool
    {
        return $checkIn->copy()->startOfMinute()->gt($this->lateCutoff());
    }

    /** Whole minutes past the grace cutoff (0 when on time). */
    public function lateMinutes(Carbon $checkIn): int
    {
        return $this->isLate($checkIn) ? (int) $this->lateCutoff()->diffInMinutes($checkIn->copy()->startOfMinute()) : 0;
    }

    /** A night shift: it ends on the calendar day after it starts. */
    public function crossesMidnight(): bool
    {
        return ! $this->end->isSameDay($this->start);
    }

    /** Expected working minutes for a full shift day (standard hours). */
    public function expectedMinutes(): int
    {
        return (int) round($this->standardHours * 60);
    }
}
