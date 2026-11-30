<?php

namespace App\Console\Commands;

use App\Services\Attendance\ProxyAttendanceDetector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Flags suspected proxy attendance — an ID card used with no face all day, a
 * punch on approved leave or outside employment, two devices at once, or ID
 * cards repeatedly tapped together — from the device punches, for HR to
 * review on Attendance → Punch Exceptions. Never changes attendance. Safe to
 * re-run: each finding is raised once.
 */
#[Signature('attendance:detect-proxy
    {--from= : First day to check (Y-m-d); defaults to yesterday}
    {--to= : Last day to check (Y-m-d); defaults to today}')]
#[Description('Flag suspected proxy attendance (someone else\'s ID card or face) for HR review')]
class DetectProxyAttendance extends Command
{
    public function handle(ProxyAttendanceDetector $detector): int
    {
        $from = Carbon::parse($this->option('from') ?: Carbon::yesterday()->toDateString());
        $to = Carbon::parse($this->option('to') ?: Carbon::today()->toDateString());

        $result = $detector->scan($from, $to);
        $signals = collect($result['by_signal'])->filter()->map(fn (int $n, string $signal) => "{$signal} {$n}")->implode(', ');

        $this->info("Suspected proxy {$from->toDateString()} → {$to->toDateString()}: {$result['found']} found, {$result['created']} new".($signals !== '' ? " ({$signals})" : '').'.');

        return self::SUCCESS;
    }
}
