<?php

namespace App\Services\Leave;

use App\Models\LeavePolicyRule;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Services\LeaveService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The facts of a leave request as the variables leave emails are written
 * with: who, which leave, when and how long, paid or unpaid, the decision
 * and the balance left. Every leave email and both previews (the employee's,
 * before submitting, and Admin's) take them from here. An empty value means
 * "not applicable", and its line is left out of the email.
 */
class LeaveEmailDetails
{
    /** @var array<string, string> variable => what it is, for the template editor */
    public const VARIABLES = [
        'employee_details' => 'Name and employee ID, e.g. "Jordan Lee (CNS042)"',
        'employee_name' => "The employee's name",
        'employee_code' => "The employee's ID",
        'department' => "The employee's department",
        'designation' => "The employee's job title",
        'leave_type' => 'The leave type, e.g. "Casual Leave (Earned Leave)"',
        'leave_dates' => 'The dates, e.g. "15 Dec 2026 – 17 Dec 2026"',
        'start_date' => 'The first day',
        'end_date' => 'The last day',
        'duration' => 'How long, e.g. "3 days" or "Half day (first half)"',
        'paid_status' => 'Paid, unpaid, or how many days of each',
        'paid_days' => 'Days paid from a leave balance',
        'unpaid_days' => 'Days of Leave Without Pay',
        'status' => 'Waiting for approval, Approved, Rejected, Cancelled …',
        'decided_by' => 'Who approved or rejected it (empty until decided)',
        'decided_on' => 'When it was approved or rejected (empty until decided)',
        'remarks' => "The approver's remarks (empty until decided)",
        'remaining_balance' => 'The balance left after this leave (empty for unpaid leave)',
        'leave_reason' => 'What the employee wrote. It can be private, so the standard email leaves it out',
        'applied_on' => 'When the request was made',
        'reference' => 'The request number, e.g. "LR-0042"',
    ];

    private const STATUS = [
        'pending' => 'Waiting for approval',
        'pending_hr' => 'Waiting for HR',
        'more_info_requested' => 'More information needed',
        'awaiting_employee_confirmation' => 'Waiting for the employee to confirm',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'cancelled' => 'Cancelled',
        'withdrawn' => 'Withdrawn',
    ];

    /**
     * @param  string|null  $status  the status the email is about (a queued email is about the moment it was sent)
     * @param  bool  $withBalance  false for a reader the employee's balance is not meant for
     * @return array<string, string>
     */
    public function for(LeaveRequest $request, ?string $status = null, bool $withBalance = true): array
    {
        $request->loadMissing(['employee.user', 'employee.department', 'employee.jobTitle', 'leaveType']);
        $status ??= (string) $request->status;
        $employee = $request->employee;
        $name = (string) $employee?->user?->name;
        $code = (string) $employee?->employee_id;
        $decided = in_array($status, ['approved', 'rejected'], true);
        $decider = $decided ? ($request->hrReviewer ?? $request->reviewer) : null;
        [$paid, $unpaid] = $this->split($request);
        $date = fn (?CarbonInterface $at): string => $at?->format('d M Y') ?? '';

        return [
            'employee_details' => $name.($code !== '' ? " ({$code})" : ''),
            'employee_name' => $name,
            'employee_code' => $code,
            'department' => (string) $employee?->department?->name,
            'designation' => (string) $employee?->jobTitle?->name,
            'leave_type' => $this->typeLabel($request),
            'leave_dates' => LeaveRequestPresenter::dates($request),
            'start_date' => $date($request->start_date),
            'end_date' => $date($request->end_date),
            'duration' => $request->is_half_day
                ? 'Half day'.($request->half_day_period ? ' ('.($request->half_day_period === 'first_half' ? 'first' : 'second').' half)' : '')
                : self::days((float) $request->days),
            'paid_status' => match (true) {
                $unpaid <= 0 => 'Paid',
                $paid <= 0 => 'Unpaid (Leave Without Pay)',
                default => self::days($paid).' paid, '.self::days($unpaid).' unpaid (Leave Without Pay)',
            },
            'paid_days' => self::number($paid),
            'unpaid_days' => self::number($unpaid),
            'status' => self::STATUS[$status] ?? Str::headline($status),
            'decided_by' => (string) $decider?->name,
            'decided_on' => $decided ? $date($request->approved_at ?? $request->updated_at) : '',
            // A question back to the employee is the approver's remark as well.
            'remarks' => $decided || $status === 'more_info_requested' ? trim((string) ($request->hr_reviewer_comment ?: $request->reviewer_comment)) : '',
            'remaining_balance' => $withBalance ? $this->remainingBalance($request, $status, $paid) : '',
            'leave_reason' => trim((string) $request->reason),
            'applied_on' => $date($request->created_at ?? Carbon::now()),
            'reference' => $request->exists ? LeaveRequestPresenter::reference($request) : '',
        ];
    }

    public static function days(float $days): string
    {
        return self::number($days).' '.(abs($days - 1.0) < 0.005 ? 'day' : 'days');
    }

    private static function number(float $value): string
    {
        return (string) (round($value, 2) + 0);
    }

    /** "Casual Leave (Earned Leave)": the reason with its category, or the type alone. */
    private function typeLabel(LeaveRequest $request): string
    {
        $category = LeaveRequestPresenter::category($request);
        $reason = LeaveRequestPresenter::reason($request);

        return $reason === null || $reason === $category ? $category : "{$reason} ({$category})";
    }

    /** @return array{0: float, 1: float} paid and unpaid days */
    private function split(LeaveRequest $request): array
    {
        // The whole request on Leave Without Pay: an unpaid type, or asked for / decided as unpaid.
        if ($request->effectiveLeaveStatus() === 'unpaid') {
            return [0.0, round((float) $request->days, 2)];
        }

        return [LeaveRequestPresenter::paid($request), round(LeaveRequestPresenter::unpaid($request), 2)];
    }

    /**
     * The balance left once this leave is taken — the figure the leave form
     * shows as "Remaining after approval" — or, for a request that is not
     * charged (rejected, cancelled), the balance as it stands. Empty when the
     * leave draws on no balance.
     */
    private function remainingBalance(LeaveRequest $request, string $status, float $paid): string
    {
        $type = LeaveType::withTrashed()->find($request->balanceTypeId());

        if ($request->employee === null || $type === null || ! $this->drawsOnBalance($request, $type)) {
            return '';
        }

        try {
            $available = $this->available($request, $type);
        } catch (\Throwable $e) {
            report($e);   // the email still goes out, without this line

            return '';
        }

        if ($available === null) {
            return '';
        }

        // Approved leave that has begun is already off the balance; until then it is booked at its own dates.
        $charged = ! in_array($status, ['rejected', 'cancelled', 'withdrawn'], true)
            && ! ($status === 'approved' && $request->start_date->lte(Carbon::today()));

        return self::days(round($available - ($charged ? $paid : 0.0), 2)).' of '.$type->name;
    }

    /** Available for this request's dates, as if it had not been made; null when there is no balance. */
    private function available(LeaveRequest $request, LeaveType $type): ?float
    {
        if (LeavePolicyEngine::enabled()) {
            $projection = app(LeaveBalanceProjection::class)->for($request->employee, $type, $request->start_date, $request->id);

            return round($projection['capacity'] - $projection['negative_limit'], 2);
        }

        $balance = app(LeaveService::class)->balanceForDate($request->employee_id, $type->id, $request->start_date);
        if ($balance === null) {
            return null;
        }
        $available = (float) app(LeaveBalanceCalculator::class)->summary($balance, $request->id)['available_to_request'];

        // Without the projection, approval takes the days off at once, whatever the dates.
        return $request->status === 'approved' && $request->start_date->gt(Carbon::today())
            ? round($available + $request->paidDays(), 2)
            : $available;
    }

    private function drawsOnBalance(LeaveRequest $request, LeaveType $type): bool
    {
        if (! LeavePolicyEngine::enabled()) {
            return $request->effectiveLeaveStatus() === 'paid';
        }

        return $request->balance_leave_type_id !== null
            && app(LeaveRuleResolver::class)->settings($request->employee, $type, $request->start_date)['accrual_method'] !== LeavePolicyRule::ACCRUAL_UNLIMITED;
    }
}
