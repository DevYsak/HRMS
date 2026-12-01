<?php

namespace App\Services\Leave;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveLedgerEntry;
use App\Models\LeavePolicyRule;
use App\Models\LeaveType;
use App\Models\LeaveV2Migration;
use App\Models\LeaveYear;
use App\Models\User;
use App\Services\Audit\AuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Leave V2 Earned Leave accrual: 1 day for every COMPLETED month of the
 * Jul–Jun leave year (12 a year) — the only source of Earned Leave
 * entitlement. A month's day is credited on the 15th of the following month
 * (creditDate(); the day is config leave_provisioning.earned_accrual_credit_day),
 * so November's day arrives on 15 December. The leave year's final month is
 * the exception: June's day is credited when the year closes (1 July, before
 * the rollover), so it is carried forward with the rest of the year.
 *
 * Every month has a deterministic key
 * (earned-accrual:{employee}:{leave_year}:{YYYY-MM}), so running it any
 * number of times — scheduled, by hand, or catching up missed months —
 * credits each month once.
 *
 * An employee who already holds Earned Leave (a migrated opening, an
 * up-front grant) accrues only from their explicit "Monthly Accrual Starts
 * From" date (LeaveAccrualTransitionService); without one they are NEEDS
 * REVIEW. The months an earlier balance stands for are never inferred, and
 * that balance is never touched. Everyone else accrues from their own
 * eligibility (joining date, policy assignment).
 *
 * Anything that makes the months uncertain is reported (NEEDS REVIEW or
 * BLOCKED) and left alone — never repaired silently. The preview writes
 * nothing.
 */
class EarnedLeaveAccrualService
{
    public const READY = 'READY';

    public const NO_CHANGE = 'NO CHANGE';

    public const REVIEW = 'NEEDS REVIEW';

    public const BLOCKED = 'BLOCKED';

    public const KEY_PREFIX = 'earned-accrual';

    public const SOURCE_TYPE = 'earned_leave_accrual';

    public const ANNUAL_DAYS = 12.0;

    public const MONTHLY_DAYS = 1.0;

    /** The day of the following month a month's credit is due, unless configured otherwise. */
    public const CREDIT_DAY = 15;

    /** meta.kind of a reversal that moved an early credit to its credit date (moveEarly()). */
    public const MOVE_KIND = 'moved_to_credit_day';

    public const MOVE = 'MOVE';

    public const SKIP = 'SKIP';

    /** Statuses whose completed months can still be earned (a leaver needs a last working day). */
    private const LEFT = ['resigned', 'terminated', 'absconded', 'inactive', 'archived'];

    private const EPSILON = 0.005;

    public function __construct(
        private readonly LeaveBalanceCalculator $calculator,
        private readonly LeavePolicyAssignmentResolver $assignments,
        private readonly LeaveBalanceSource $sources,
        private readonly LeaveLedgerService $ledger,
        private readonly LeaveMovementService $movements,
        private readonly LeaveYearResolver $years,
        private readonly ConexusCslAccrualService $months,
        private readonly LeaveAccrualTransitionService $transitions,
    ) {}

    /** The leave year an as-of date accrues for: on 1 July that is the year just finished. */
    public function yearFor(Carbon $asOf): LeaveYear
    {
        return $this->years->forDate($asOf->copy()->subDay());
    }

    /**
     * One row per employee whose policy has an Earned Leave balance (and,
     * with $everyone, every other working employee too). Writes nothing.
     *
     * @param  array<int, string>  $employeeCodes
     * @return Collection<int, array<string, mixed>>
     */
    public function plan(Carbon $asOf, ?LeaveYear $year = null, array $employeeCodes = [], bool $everyone = false): Collection
    {
        $year ??= $this->yearFor($asOf);

        return Employee::with(['user', 'exitRecord'])
            ->when($employeeCodes !== [], fn ($q) => $q->whereIn('employee_id', $employeeCodes))
            ->orderBy('employee_id')
            ->get()
            ->map(fn (Employee $employee) => $this->planFor($employee, $year, $asOf))
            ->filter(fn (array $row) => $everyone || $employeeCodes !== [] || $row['earned_type_id'] !== null)
            ->values();
    }

    /** @return array<string, mixed> */
    public function planFor(Employee $employee, LeaveYear $year, Carbon $asOf): array
    {
        $on = $asOf->copy()->subDay()->between($year->starts_on, $year->ends_on) ? $asOf->copy()->subDay() : Carbon::parse($year->ends_on);
        $policy = $this->assignments->policyFor($employee, $on);
        $earned = $this->sources->poolOf($policy);

        $row = [
            'employee_id' => $employee->id,
            'employee' => $employee->user?->name ?? 'Employee #'.$employee->id,
            'code' => $employee->employee_id,
            'joining_date' => $employee->joining_date ? Carbon::parse($employee->joining_date)->toDateString() : null,
            'policy' => $policy?->name,
            'earned_type_id' => $earned?->id,
            'year_id' => $year->id,
            'year' => $year->label,
            'as_of' => $asOf->toDateString(),
            'available' => null, 'opening' => null, 'accrued' => null, 'used' => null, 'pending' => null,
            'transition' => null, 'suggested_start' => null,
            'eligible_months' => [], 'expected_months' => [], 'expected' => null, 'credited_months' => [], 'base_days' => 0.0,
            'due_months' => [], 'proposed' => 0.0,
            'status' => self::BLOCKED, 'reason' => '',
        ];
        // By reference: a stop reports the figures gathered so far.
        $stop = function (string $status, string $reason) use (&$row): array {
            return ['status' => $status, 'reason' => $reason] + $row;
        };

        if (! $policy) {
            return $stop(self::BLOCKED, 'No leave policy resolves for this employee.');
        }
        if (! $earned) {
            return $stop(self::BLOCKED, "Policy '{$policy->name}' has no Earned Leave balance.");
        }

        $balance = $this->balance($employee, $earned, $year);
        if ($balance) {
            $s = $this->calculator->summary($balance);
            $row = ['available' => (float) $s['approved_available'], 'opening' => (float) $s['opening'], 'accrued' => (float) $s['accrued'],
                'used' => (float) $s['used'], 'pending' => (float) $s['pending']] + $row;
        }

        // The policy must say: 12 a year, accrued monthly at 1 a month.
        $rule = LeavePolicyRule::where('leave_policy_id', $policy->id)->where('leave_type_id', $earned->id)->where('is_active', true)->first();
        if (($why = $this->ruleProblem($rule)) !== null) {
            return $stop(self::BLOCKED, $why);
        }
        // Before the switch to Leave V2, an employee's Earned Leave starts with their migration.
        $held = app(LeaveV2MigrationService::class)->holdsEarned($employee, $earned, $year);
        if ($held !== null && ! LeaveV2Migration::done($employee->id, $earned->id, $year->id)) {
            return $stop(self::BLOCKED, $held);
        }
        if ($rule->probation_restricted && $this->status($employee) === 'probation') {
            return $stop(self::REVIEW, 'Probation-restricted Earned Leave and the employee is on probation — the business rule for probation months is not defined.');
        }

        // Which completed months the employee has earned.
        // Earned Leave is earned per COMPLETED, fully eligible calendar month:
        // a partial joining month never earns a full day, whatever the
        // policy's older (CSL-era) joining-month setting says.
        $joiningRule = LeavePolicyRule::JOINING_NONE;
        if (! $employee->exitRecord?->last_working_day && in_array($this->status($employee), self::LEFT, true)) {
            return $stop(self::BLOCKED, 'Status is '.$this->status($employee).' but no last working day is recorded.');
        }
        [$eligible, $problem] = $this->months->eligibleMonths($employee, $year, $joiningRule);
        if ($problem !== null) {
            return $stop(self::BLOCKED, $problem);
        }

        // What is already there.
        $entries = $balance ? LeaveLedgerEntry::where('employee_id', $employee->id)->where('leave_type_id', $earned->id)->where('leave_year_id', $year->id)->get() : collect();
        $live = $entries->whereNull('reverses_entry_id')->reject(fn (LeaveLedgerEntry $e) => $entries->contains('reverses_entry_id', $e->id));
        $ours = $entries->filter(fn (LeaveLedgerEntry $e) => str_starts_with((string) $e->idempotency_key, self::KEY_PREFIX.':'));
        $credited = $live->filter(fn (LeaveLedgerEntry $e) => str_starts_with((string) $e->idempotency_key, self::KEY_PREFIX.':'))->map(fn ($e) => $e->meta['month'] ?? null)->filter()->values()->all();
        $row['credited_months'] = $credited;

        if ($live->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)->reject(fn ($e) => str_starts_with((string) $e->idempotency_key, self::KEY_PREFIX.':'))->isNotEmpty()) {
            return $stop(self::REVIEW, 'Earned Leave holds accrual credits from another process — review before automatic accrual.');
        }
        // A reversal of one of our credits (its key is reversal:{id}): one that
        // moved an early credit to its credit date is re-credited then; any
        // other was HR's decision and is never undone automatically.
        $reversals = $entries->filter(fn (LeaveLedgerEntry $e) => $e->reverses_entry_id !== null && $ours->contains('id', $e->reverses_entry_id));
        if ($reversals->contains(fn (LeaveLedgerEntry $e) => ($e->meta['kind'] ?? null) !== self::MOVE_KIND)) {
            return $stop(self::REVIEW, 'A monthly accrual was reversed by hand — re-crediting it needs an HR decision.');
        }
        if (count($credited) !== count(array_unique($credited))) {
            return $stop(self::REVIEW, 'The same month is accrued twice.');
        }

        // When automatic accrual takes over. An employee who already holds
        // Earned Leave (a migrated opening, an up-front grant) needs an explicit
        // "Monthly Accrual Starts From": the months that balance stands for are
        // never inferred, and it is never changed. Anyone else accrues from
        // their own eligibility (joining date, policy assignment).
        $transition = $this->transitions->startsOn($employee);
        $row['transition'] = $transition?->toDateString();
        $held = $live->whereIn('entry_type', [LeaveLedgerEntry::TYPE_BASE, LeaveLedgerEntry::TYPE_OPENING])
            ->filter(fn (LeaveLedgerEntry $e) => abs((float) $e->days) > self::EPSILON);
        $migration = LeaveV2Migration::where('employee_id', $employee->id)->where('earned_leave_type_id', $earned->id)->where('leave_year_id', $year->id)->first();

        if ($transition === null && ($held->isNotEmpty() || $migration !== null)) {
            $row['suggested_start'] = $migration ? $this->suggestedStart($migration, $year) : null;

            return $stop(self::REVIEW, $this->heldReason($held, $migration, $row['suggested_start']));
        }
        if ($transition !== null) {
            // An up-front grant for the period accrual now covers would grant it
            // twice; an opening is a balance brought in, suspect only when
            // dated after the start (one on the start day opens the period).
            $late = $held->filter(fn (LeaveLedgerEntry $e) => $e->entry_type === LeaveLedgerEntry::TYPE_BASE
                ? Carbon::parse($e->effective_date)->gte($transition)
                : Carbon::parse($e->effective_date)->gt($transition));
            if ($late->isNotEmpty()) {
                return $stop(self::REVIEW, 'An up-front or opening credit is dated on or after Monthly Accrual Starts From ('.$transition->toDateString().') — accruing monthly as well would grant it twice.');
            }
            $startMonth = $transition->format('Y-m');
            $before = array_values(array_filter($credited, fn (string $m) => $m < $startMonth));
            if ($before !== []) {
                return $stop(self::REVIEW, 'Accrued before Monthly Accrual Starts From: '.implode(', ', $before).'.');
            }
            $eligible = array_values(array_filter($eligible, fn (string $m) => $m >= $startMonth));
        }

        $row['eligible_months'] = array_values($eligible);
        $expected = array_values(array_filter($eligible, fn (string $m) => $this->creditDate($m, $year)->lte($asOf)));
        $row['expected_months'] = $expected;
        $row['expected'] = round(count($expected) * self::MONTHLY_DAYS, 2);

        $stray = array_diff($credited, $eligible);
        if ($stray !== []) {
            return $stop(self::REVIEW, 'Accrued for month(s) the employee did not earn: '.implode(', ', $stray).'.');
        }

        $due = array_values(array_diff($expected, $credited));
        // Never more than 12 days of NEW entitlement a year: monthly credits
        // plus any up-front base grant for this year. Carry forward and a
        // migrated opening are earlier entitlement and never count here.
        $base = round((float) $live->where('entry_type', LeaveLedgerEntry::TYPE_BASE)->sum('days'), 2);
        $row['base_days'] = $base;
        $room = (int) floor((self::ANNUAL_DAYS - $base - count($credited) * self::MONTHLY_DAYS + self::EPSILON) / self::MONTHLY_DAYS);
        $capped = count($due) > max(0, $room);
        $due = array_slice($due, 0, max(0, $room));

        $row['due_months'] = $due;
        $row['proposed'] = round(count($due) * self::MONTHLY_DAYS, 2);

        if ($due === [] && $capped) {
            return ['status' => self::NO_CHANGE, 'reason' => 'This leave year\'s 12 days of new entitlement are already granted ('
                .($base > 0 ? ($base + 0).' up front, ' : '').count($credited).' monthly).'] + $row;
        }

        return $due === []
            ? ['status' => self::NO_CHANGE, 'reason' => 'Up to date: '.count($expected).' completed eligible month(s) credited.'] + $row
            : ['status' => self::READY, 'reason' => 'Credit '.implode(', ', $due).'.'] + $row;
    }

    /**
     * Credit one READY employee's due months — re-judged inside the
     * transaction, one ledger entry per month under its deterministic key.
     *
     * @param  array<string, mixed>  $planned
     * @return array<string, mixed>
     */
    public function apply(array $planned, ?User $actor = null, string $trigger = 'manual'): array
    {
        return DB::transaction(function () use ($planned, $actor, $trigger) {
            $employee = Employee::with(['user', 'exitRecord'])->findOrFail($planned['employee_id']);
            $year = LeaveYear::findOrFail($planned['year_id']);
            // A second run (retry, overlap) waits here, then re-plans on what the first wrote.
            if ($planned['earned_type_id'] ?? null) {
                $existing = $this->balance($employee, LeaveType::findOrFail($planned['earned_type_id']), $year);
                if ($existing) {
                    LeaveBalance::whereKey($existing->id)->lockForUpdate()->first();
                }
            }
            $row = $this->planFor($employee, $year, Carbon::parse($planned['as_of']));
            if ($row['status'] !== self::READY) {
                return $row;
            }

            $earned = LeaveType::findOrFail($row['earned_type_id']);
            $balance = $this->movements->balanceFor($employee->id, $earned->id, Carbon::parse($year->starts_on));
            $this->movements->ledgerReady($balance);

            $entryIds = [];
            foreach ($row['due_months'] as $month) {
                $entry = $this->ledger->credit($balance->fresh(), LeaveLedgerEntry::TYPE_ACCRUAL, self::MONTHLY_DAYS, $this->effectiveDate($month, $year),
                    $this->keyFor($employee, $year, $month), [
                        'source_type' => self::SOURCE_TYPE,
                        'reason' => 'Earned Leave accrual for '.Carbon::parse($month.'-01')->format('F Y'),
                        'actor' => $actor,
                        // credited_on: the app's date (the ledger's created_at is the database clock, which may be UTC).
                        'meta' => ['month' => $month, 'trigger' => $trigger, 'actor' => $actor ? 'user:'.$actor->id : 'system:'.$trigger,
                            'credited_on' => Carbon::now()->toDateString()],
                    ]);
                $entryIds[] = $entry->id;
            }
            $this->ledger->rebuild($balance->fresh());

            app(AuditService::class)->event('LEAVE_EARNED_ACCRUED', AuditService::LEAVE, $balance->fresh(),
                new: ['months' => $row['due_months'], 'days' => $row['proposed'], 'ledger_entry_ids' => $entryIds, 'leave_year' => $year->label, 'trigger' => $trigger,
                    'monthly_accrual_starts_from' => $row['transition'],
                    'actor' => $actor ? $actor->email : 'system'],
                reason: $actor ? 'Earned Leave accrual run by '.$actor->name : 'System: Earned Leave accrual ('.$trigger.')',
                subjectEmployeeId: $employee->id, actor: $actor);

            return ['status' => 'CREDITED', 'reason' => 'Credited '.implode(', ', $row['due_months']).'.'] + $row;
        });
    }

    /**
     * A start date HR may consider, never applied: the month after those the
     * migration's source (CSL) base and monthly credits stood for when it ran.
     * Null when the opening came from an HR override or the count is unclear.
     */
    public function suggestedStart(LeaveV2Migration $migration, LeaveYear $year): ?string
    {
        if ($migration->override_reason !== null || $migration->source_leave_type_id === null) {
            return null;
        }

        $days = (float) LeaveLedgerEntry::where('employee_id', $migration->employee_id)
            ->where('leave_type_id', $migration->source_leave_type_id)
            ->where('leave_year_id', $migration->leave_year_id)
            ->whereIn('entry_type', [LeaveLedgerEntry::TYPE_BASE, LeaveLedgerEntry::TYPE_ACCRUAL])
            ->where('created_at', '<=', $migration->created_at)
            ->sum('days');
        $months = (int) round($days / self::MONTHLY_DAYS);

        return $months >= 0 && $months < 12 && abs($days - $months * self::MONTHLY_DAYS) < self::EPSILON
            ? Carbon::parse($year->starts_on)->addMonthsNoOverflow($months)->toDateString()
            : null;
    }

    /** Why an employee holding Earned Leave waits for a start date. */
    private function heldReason(Collection $held, ?LeaveV2Migration $migration, ?string $suggested): string
    {
        $what = match (true) {
            $held->where('entry_type', LeaveLedgerEntry::TYPE_BASE)->isNotEmpty() => 'An up-front base entitlement of '.((float) $held->where('entry_type', LeaveLedgerEntry::TYPE_BASE)->sum('days') + 0).' day(s) is held',
            $migration !== null => 'A Leave V2 migration opening is held; the months it stands for are not mapped',
            default => 'An opening balance of '.((float) $held->sum('days') + 0).' day(s) is held; its origin and months are unknown',
        };

        return $what.'. Set "Monthly Accrual Starts From" — the balance stays as it is and accrual begins from that date.'
            .($suggested ? " (The migration's CSL credits suggest {$suggested}.)" : '');
    }

    /** The day of the month credits are due on: 15 unless configured otherwise (1–28). */
    public function creditDay(): int
    {
        return max(1, min(28, (int) config('leave_provisioning.earned_accrual_credit_day', self::CREDIT_DAY)));
    }

    /** The credit day in words, e.g. "15th". */
    public function creditDayLabel(): string
    {
        $day = $this->creditDay();
        $suffix = in_array($day % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$day % 10] ?? 'th');

        return $day.$suffix;
    }

    /**
     * When a completed month's day is due: the credit day of the following
     * month — or, for the leave year's final month, the day after the year
     * ends, so it is credited before the rollover carries the year forward.
     */
    public function creditDate(string $month, LeaveYear $year): Carbon
    {
        $due = Carbon::parse($month.'-01')->addMonthNoOverflow()->day($this->creditDay())->startOfDay();
        $close = Carbon::parse($year->ends_on)->addDay()->startOfDay();

        return $due->gt($close) ? $close : $due;
    }

    /** The ledger date of a month's credit: its credit date, never after the leave year ends. */
    public function effectiveDate(string $month, LeaveYear $year): Carbon
    {
        $end = Carbon::parse($year->ends_on)->startOfDay();
        $due = $this->creditDate($month, $year);

        return $due->gt($end) ? $end : $due;
    }

    /** The deterministic key; versioned (:v2, :v3) only when an earlier credit for the month was reversed. */
    public function keyFor(Employee $employee, LeaveYear $year, string $month): string
    {
        $key = self::KEY_PREFIX.":{$employee->id}:{$year->id}:{$month}";
        $earlier = LeaveLedgerEntry::where('idempotency_key', $key)->orWhere('idempotency_key', 'like', $key.':v%')->count();

        return $earlier === 0 ? $key : $key.':v'.($earlier + 1);
    }

    /**
     * Monthly credits posted before their credit date — November's day
     * credited on 1 December under the old 1st-of-the-month rule — with what
     * moving each to its credit date would do. Writes nothing.
     *
     * MOVE: the credit is taken back today and the daily job credits the
     * month again on its credit date. SKIP (left as it is, with the reason):
     * the employee's accrual needs review, the month is not one they earned,
     * or taking the day back would put their balance below zero.
     *
     * @param  array<int, string>  $employeeCodes
     * @return Collection<int, array<string, mixed>>
     */
    public function earlyCredits(Carbon $today, array $employeeCodes = []): Collection
    {
        $today = $today->copy()->startOfDay();
        $year = $this->yearFor($today);

        $entries = LeaveLedgerEntry::where('leave_year_id', $year->id)->where('entry_type', LeaveLedgerEntry::TYPE_ACCRUAL)
            ->whereNull('reverses_entry_id')->where('idempotency_key', 'like', self::KEY_PREFIX.':%')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('leave_ledger_entries as r')->whereColumn('r.reverses_entry_id', 'leave_ledger_entries.id'))
            ->when($employeeCodes !== [], fn ($q) => $q->whereIn('employee_id', Employee::whereIn('employee_id', $employeeCodes)->pluck('id')))
            ->orderBy('employee_id')->orderBy('id')->get()
            ->filter(fn (LeaveLedgerEntry $e) => isset($e->meta['month']) && $this->creditDate((string) $e->meta['month'], $year)->gt($today));

        $employees = Employee::with(['user', 'exitRecord'])->whereIn('id', $entries->pluck('employee_id')->unique())->get()->keyBy('id');
        $plans = [];

        return $entries->map(function (LeaveLedgerEntry $entry) use ($employees, $year, $today, &$plans) {
            $employee = $employees->get($entry->employee_id);
            $month = (string) $entry->meta['month'];
            $plans[$entry->employee_id] ??= $employee ? $this->planFor($employee, $year, $today) : null;
            $plan = $plans[$entry->employee_id];
            $available = $plan['available'] ?? null;
            $after = $available === null ? null : round($available - (float) $entry->days, 2);

            $row = [
                'entry_id' => $entry->id,
                'employee_id' => $entry->employee_id,
                'employee' => $employee?->user?->name ?? 'Employee #'.$entry->employee_id,
                'code' => $employee?->employee_id,
                'year_id' => $year->id,
                'month' => $month,
                'days' => (float) $entry->days,
                'credited_on' => $entry->meta['credited_on'] ?? $entry->created_at?->toDateString(),
                'credit_date' => $this->creditDate($month, $year)->toDateString(),
                'available' => $available,
                'available_after' => $after,
                'as_of' => $today->toDateString(),
            ];

            $why = match (true) {
                $plan === null => 'The employee record is missing.',
                ! in_array($plan['status'], [self::READY, self::NO_CHANGE], true) => 'Accrual needs HR first: '.$plan['reason'],
                ! in_array($month, $plan['eligible_months'], true) => $month.' is not a month this employee earned — HR decides.',
                $after === null || $after < -self::EPSILON => 'Taking the day back would leave '.($after ?? 0).' — left as it is.',
                default => null,
            };

            return $why === null
                ? ['status' => self::MOVE, 'reason' => 'Taken back today; credited again on '.Carbon::parse($row['credit_date'])->format('d M Y').'.'] + $row
                : ['status' => self::SKIP, 'reason' => $why] + $row;
        })->values();
    }

    /**
     * Move one early credit (an earlyCredits() MOVE row) to its credit date:
     * re-judged inside the transaction, the credit is reversed today and the
     * daily job credits the month again on its credit date under a new key.
     *
     * @param  array<string, mixed>  $planned
     * @return array<string, mixed>
     */
    public function moveEarly(array $planned, ?User $actor = null): array
    {
        return DB::transaction(function () use ($planned, $actor) {
            $entry = LeaveLedgerEntry::findOrFail($planned['entry_id']);
            $year = LeaveYear::findOrFail($entry->leave_year_id);
            $balance = $this->balance(Employee::findOrFail($entry->employee_id), LeaveType::findOrFail($entry->leave_type_id), $year);
            // A second run (retry, overlap) waits here, then re-judges on what the first wrote.
            LeaveBalance::whereKey($balance?->id)->lockForUpdate()->first();

            $row = $this->earlyCredits(Carbon::parse($planned['as_of']))->firstWhere('entry_id', $entry->id);
            if ($row === null || $row['status'] !== self::MOVE) {
                return $row ?? ['status' => self::SKIP, 'reason' => 'No longer an early credit.'] + $planned;
            }

            $on = Carbon::parse($row['credit_date']);
            $reversal = $this->ledger->reverse($entry, 'Earned Leave for '.Carbon::parse($row['month'].'-01')->format('F Y').' moved to '.$on->format('d M Y')
                .': it is credited on the '.$this->creditDayLabel().' of the following month.', $actor, [
                    'meta' => ['kind' => self::MOVE_KIND, 'month' => $row['month'], 'moved_to' => $row['credit_date'],
                        'actor' => $actor ? 'user:'.$actor->id : 'system'],
                ]);
            $this->ledger->rebuild($balance->fresh());

            app(AuditService::class)->event('LEAVE_EARNED_ACCRUAL_MOVED', AuditService::LEAVE, $balance->fresh(),
                old: ['ledger_entry_id' => $entry->id, 'credited_on' => $row['credited_on']],
                new: ['reversal_entry_id' => $reversal->id, 'month' => $row['month'], 'credited_again_on' => $row['credit_date'],
                    'actor' => $actor ? $actor->email : 'system'],
                reason: 'Earned Leave for '.$row['month'].' moved to its credit date '.$row['credit_date'],
                subjectEmployeeId: $entry->employee_id, actor: $actor);

            return ['status' => 'MOVED', 'reason' => 'Taken back today; credited again on '.$on->format('d M Y').'.'] + $row;
        });
    }

    /** Why the policy rule cannot drive monthly accrual, or null. */
    private function ruleProblem(?LeavePolicyRule $rule): ?string
    {
        if (! $rule) {
            return 'The policy has no active rule for its Earned Leave type.';
        }
        if ($rule->accrual_method !== LeavePolicyRule::ACCRUAL_MONTHLY) {
            return "Earned Leave accrual is '{$rule->accrual_method}' on the policy; it must be monthly.";
        }
        if (abs((float) $rule->fixed_days - self::ANNUAL_DAYS) > self::EPSILON) {
            return 'Earned Leave annual entitlement is '.($rule->fixed_days ?? 'blank').' on the policy; it must be 12.';
        }
        if ($rule->accrual_amount !== null && abs((float) $rule->accrual_amount - self::MONTHLY_DAYS) > self::EPSILON) {
            return "Earned Leave accrues {$rule->accrual_amount} a month on the policy; it must be 1.";
        }

        return null;
    }

    private function balance(Employee $employee, LeaveType $type, LeaveYear $year): ?LeaveBalance
    {
        return LeaveBalance::where('employee_id', $employee->id)->where('leave_type_id', $type->id)
            ->where(fn ($q) => $q->where('leave_year_id', $year->id)->orWhere(fn ($w) => $w->whereNull('leave_year_id')->where('year', $year->legacyYear())))
            ->first();
    }

    private function status(Employee $employee): string
    {
        return $employee->status instanceof EmployeeStatus ? $employee->status->value : (string) $employee->status;
    }
}
