<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Leave\EarnedLeaveAccrualService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Moves monthly Earned Leave credits posted before their credit date — e.g.
 * November's day credited on 1 December under the old 1st-of-the-month rule —
 * to that date (the 15th of the following month).
 *
 * --preview (the default) writes nothing. --apply takes each MOVE row's day
 * back today (a ledger reversal, never a delete); the daily
 * leave:accrue-earned run credits the month again on its credit date.
 * SKIP rows are reported and left as they are.
 */
#[Signature('leave:move-early-accrual
    {--preview : Show what would be moved and write nothing (default)}
    {--apply : Move every MOVE row}
    {--employee=* : Limit to these employee codes}
    {--actor= : Email of the HR / admin user running it}')]
#[Description('Move Earned Leave monthly credits posted before their credit date (e.g. November\'s day on 1 December) to the 15th — preview writes nothing')]
class MoveEarlyEarnedLeave extends Command
{
    public function handle(EarnedLeaveAccrualService $accrual): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('preview')) {
            $this->error('Choose --preview or --apply, not both.');

            return self::FAILURE;
        }

        $actor = null;
        if ($this->option('actor')) {
            $actor = User::where('email', (string) $this->option('actor'))->first();
            if (! $actor) {
                $this->error('No user with that --actor email.');

                return self::FAILURE;
            }
        }

        $rows = $accrual->earlyCredits(Carbon::today(), $this->option('employee'));
        if (! $apply) {
            $this->report($rows, 'PREVIEW — nothing is written');

            return self::SUCCESS;
        }

        $failed = 0;
        $rows = $rows->map(function (array $row) use ($accrual, $actor, &$failed) {
            if ($row['status'] !== EarnedLeaveAccrualService::MOVE) {
                return $row;
            }
            try {
                return $accrual->moveEarly($row, $actor);
            } catch (Throwable $e) {
                $failed++;

                return ['status' => 'FAILED', 'reason' => 'Rolled back: '.$e->getMessage()] + $row;
            }
        });

        $this->report($rows, 'APPLIED'.($actor ? ' by '.$actor->email : ' by the system'));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param  Collection<int, array<string, mixed>>  $rows */
    private function report(Collection $rows, string $heading): void
    {
        $fmt = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
        $month = fn (string $m) => Carbon::parse($m.'-01')->format('M Y');

        $this->line('<comment>Earned Leave credits posted before their credit date · as of '.Carbon::today()->toDateString()." · {$heading}</comment>");
        if ($rows->isEmpty()) {
            $this->line('  Nothing to move: no monthly credit is ahead of its credit date.');

            return;
        }

        $this->table(
            ['Employee', 'Code', 'Month', 'Credited on', 'Moves to', 'Earned now', 'After', 'Status', 'Reason'],
            $rows->map(fn (array $r) => [
                $r['employee'], $r['code'] ?? '—', $month($r['month']), $r['credited_on'] ?? '—', $r['credit_date'],
                $fmt($r['available']), $fmt($r['available_after']), $r['status'], $r['reason'],
            ])->all(),
        );
        $this->line('  '.$rows->count().' credit(s): '.$rows->countBy('status')->map(fn ($n, $s) => "{$s} {$n}")->implode(' · '));
    }
}
