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

    /**
     * Split a stretch of time out (an OUT to the next IN) into break and time
     * away, in whole minutes: the break is the part inside the shift's break
     * window, the rest is time away. Without a break window every minute out
     * is break (the rule before break windows existed).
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
        if ($shift === null || ! $shift->hasBreakWindow() || $total === 0) {
            return [$total, 0];
        }

        $overlapStart = max($from->getTimestamp(), $shift->breakStart->getTimestamp());
        $overlapEnd = min($to->getTimestamp(), $shift->breakEnd->getTimestamp());
        $break = min($total, (int) floor(max(0, $overlapEnd - $overlapStart) / 60));

        return [$break, $total - $break];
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
