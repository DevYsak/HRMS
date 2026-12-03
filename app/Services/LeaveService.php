<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Enums\UserRole;
use App\Exceptions\ApprovalNotPermitted;
use App\Models\DecemberMandatoryDay;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveEncashment;
use App\Models\LeaveLedgerEntry;
use App\Models\LeavePaymentAuditLog;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestRevision;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Notifications\LeaveAppliedOnBehalfNotification;
use App\Notifications\LeaveEncashmentNotification;
use App\Notifications\LeaveMonthlyAccrualNotification;
use App\Notifications\LeavePaymentStatusChangedNotification;
use App\Notifications\LeaveRequestNotification;
use App\Services\Approvals\ApprovalGuard;
use App\Services\Attendance\HolidayResolver;
use App\Services\Attendance\WorkingDayResolver;
use App\Services\Audit\AuditService;
use App\Services\Leave\CombinedLeaveService;
use App\Services\Leave\LeaveAccrualService;
use App\Services\Leave\LeaveBalanceCalculator;
use App\Services\Leave\LeaveBalanceProjection;
use App\Services\Leave\LeaveBalanceSource;
use App\Services\Leave\LeaveCarryOverService;
use App\Services\Leave\LeaveCategory;
use App\Services\Leave\LeaveLedgerService;
use App\Services\Leave\LeaveMovementService;
use App\Services\Leave\LeavePolicyEngine;
use App\Services\Leave\LeaveRequestEvaluator;
use App\Services\Leave\LeaveRequestRevisionService;
use App\Services\Leave\LeaveRuleResolver;
use App\Services\Leave\LeaveYearResolver;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\NotificationRecipientPolicy;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Teams\ApprovalRoutingService;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class LeaveService
{
    /**
     * Count leave days between two dates, applying sandwich policy when enabled.
     * Sandwich = weekends/holidays between leave days are counted as leave days.
     * When disabled (default), only working days are counted (but here we count
     * all calendar days for simplicity — sandwich flag determines whether to
     * also count the intervening weekend when leave splits across it).
     */
    public function calculateLeaveDays(Carbon $start, Carbon $end, bool $sandwichApplicable = false, int $sandwichMinDays = 0): float
    {
        $calendarDays = $start->diffInDays($end) + 1;

        // Sandwich counting (weekends within the range count as leave) applies
        // only when enabled AND the leave spans at least the configured minimum.
        // A minimum of 0 keeps the legacy "always sandwich when enabled" rule.
        if ($sandwichApplicable && $calendarDays >= max(1, $sandwichMinDays)) {
            return (float) $calendarDays;
        }

        // Without sandwich: count only scheduled working days — the weekly off
        // (Saturday + Sunday for Conexus) never consumes leave. Fri → Mon = 2.
        $total = 0.0;
        $cursor = $start->copy();
        $days = app(WorkingDayResolver::class);
        while ($cursor->lte($end)) {
            if (! $days->isWeeklyOff($cursor)) {
                $total++;
            }
            $cursor->addDay();
        }

        return $total;
    }

    /**
     * Cross-request sandwich bridge.
     *
     * When a leave type opts into the sandwich policy, a weekend that is
     * "trapped" between this request and an *existing* leave block (submitted
     * separately) should also be charged as leave — e.g. leave on Fri (one
     * request) and Mon (another) sandwiches the Sat/Sun in between.
     *
     * This resolves the effective [start, end] by pulling the boundary outward
     * to swallow a run of weekend days that sits directly between the requested
     * dates and an adjacent approved/pending block. The gap must be made up of
     * weekend days ONLY — a working day or a company holiday in the gap breaks
     * the bridge (holidays are handled by blocking, never counted here).
     *
     * Returns the original dates unchanged when the policy is off, no adjacent
     * block exists, or the bridged span falls short of the sandwich minimum.
     *
     * @return array{0: Carbon, 1: Carbon} the effective [start, end]
     */
    public function resolveSandwichBridge(
        Employee $employee,
        LeaveType $leaveType,
        Carbon $start,
        Carbon $end,
        ?int $excludeRequestId = null,
    ): array {
        $days = app(WorkingDayResolver::class);

        if (! $leaveType->is_sandwich_applicable || $days->isWeeklyOff($start) || $days->isWeeklyOff($end)) {
            return [$start->copy(), $end->copy()];
        }

        $bridgedStart = $start->copy();
        $bridgedEnd = $end->copy();

        // Backward: walk over the run of weekend days immediately before the
        // start; if a leave block sits on the working day just beyond it, the
        // weekend is trapped, so pull the start back to the first weekend day.
        $probe = $start->copy()->subDay();
        $weekendRun = 0;
        while ($days->isWeeklyOff($probe)) {
            $weekendRun++;
            $probe->subDay();
        }
        if ($weekendRun > 0 && $this->hasLeaveOn($employee->id, $probe, $excludeRequestId)) {
            $bridgedStart = $probe->copy()->addDay();
        }

        // Forward: mirror image after the end date.
        $probe = $end->copy()->addDay();
        $weekendRun = 0;
        while ($days->isWeeklyOff($probe)) {
            $weekendRun++;
            $probe->addDay();
        }
        if ($weekendRun > 0 && $this->hasLeaveOn($employee->id, $probe, $excludeRequestId)) {
            $bridgedEnd = $probe->copy()->subDay();
        }

        // Respect the sandwich minimum-span threshold — if the bridged span
        // doesn't reach it the weekend wouldn't be counted anyway, so leave the
        // dates untouched to keep stored dates and the day-count consistent.
        $span = $bridgedStart->diffInDays($bridgedEnd) + 1;
        if ($span < max(1, (int) $leaveType->sandwich_min_days)) {
            return [$start->copy(), $end->copy()];
        }

        return [$bridgedStart, $bridgedEnd];
    }

    /**
     * Whether the employee has an in-force leave request (approved or pending)
     * covering the given date. Used to detect an adjacent block for the
     * cross-request sandwich bridge.
     */
    private function hasLeaveOn(int $employeeId, Carbon $date, ?int $excludeRequestId = null): bool
    {
        return LeaveRequest::where('employee_id', $employeeId)
            ->when($excludeRequestId, fn ($q) => $q->where('id', '!=', $excludeRequestId))
            ->whereIn('status', ['approved', 'pending', 'pending_hr', LeaveRequest::AWAITING_EMPLOYEE])
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->exists();
    }

    /**
     * The first active holiday within [start, end] that applies to the given
     * employee — on their own holiday calendar (UK / IN) and within any
     * branch / department / employee scope — or null. Used to block leave
     * that overlaps a holiday. It ignored the calendar, so UK staff were
     * blocked over Indian holidays and India staff over UK bank holidays.
     */
    public function holidayWithinRange(Employee $employee, Carbon $start, Carbon $end): ?PublicHoliday
    {
        $resolver = app(HolidayResolver::class);

        return $resolver->holidaysInRange($start, $end)
            ->sortBy('date')
            ->first(fn (PublicHoliday $h) => $resolver->appliesTo($h, $employee));
    }

    /**
     * Submit a leave request on behalf of an employee.
     * Validates all leave-type policies before creating the request.
     */
    public function submitRequest(
        Employee $employee,
        LeaveType $leaveType,
        string $startDate,
        string $endDate,
        string $reason,
        bool $isHalfDay = false,
        ?string $halfDayPeriod = null,
        string $requestedLeaveStatus = 'paid',
        ?string $attachmentPath = null,
        ?string $employeeRemarks = null,
        array $attachments = [],
        array $notifyUserIds = [],
    ): LeaveRequest {
        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        // Back-compat: if the caller only passed the new multi-attachment
        // array, mirror its first file into attachment_path so the existing
        // attachment_required check and any single-attachment consumer
        // (reports, the AllTimeOff/TeamTimeOff legacy link) keep working.
        if ($attachmentPath === null && $attachments !== []) {
            $attachmentPath = $attachments[0]['path'] ?? null;
        }

        // ── Policy Validations ────────────────────────────────────────────────

        // The employee's policy rule for this type, falling back to the
        // type's own settings where the rule says nothing.
        $v2 = LeavePolicyEngine::enabled();
        $rules = app(LeaveRuleResolver::class)->settings($employee, $leaveType, $v2 ? $start : null);

        // Half-day period required when half day selected
        if ($isHalfDay && $halfDayPeriod === null) {
            throw new \DomainException('Please specify first half or second half for the half-day leave.');
        }

        // Half day allowed by leave type
        if ($isHalfDay && ! $rules['allow_half_day']) {
            throw new \DomainException("'{$leaveType->name}' does not allow half-day requests.");
        }

        // Leave V2: the employee never chooses payroll treatment. The leave
        // category decides it — Unpaid Leave is unpaid, every other category
        // is paid, with any excess handled by policy (block or LWP).
        if ($v2) {
            $category = LeaveCategory::of($leaveType);
            // Uncategorised, historical, inactive and system types are never requested.
            if ($category === null || ! $leaveType->isRequestable()) {
                throw new \DomainException("'{$leaveType->name}' cannot be requested.");
            }
            $requestedLeaveStatus = $category === LeaveCategory::UNPAID ? 'unpaid' : 'paid';
        }

        // Paid/Unpaid eligibility
        if (! $v2 && $requestedLeaveStatus === 'paid' && ! $leaveType->allow_paid_request) {
            throw new \DomainException("'{$leaveType->name}' can only be requested as unpaid leave.");
        }
        if (! $v2 && $requestedLeaveStatus === 'unpaid' && ! $leaveType->allow_unpaid_request) {
            throw new \DomainException("'{$leaveType->name}' can only be requested as paid leave.");
        }

        // Gender restriction
        if (! $leaveType->isGenderEligible($employee->gender)) {
            throw new \DomainException("'{$leaveType->name}' is not available for your gender.");
        }

        // Probation restriction
        if ($rules['probation_restricted'] && $employee->status === EmployeeStatus::Probation) {
            throw new \DomainException("'{$leaveType->name}' is not available during probation.");
        }

        // Notice period restriction
        if ($rules['notice_period_restricted'] && $employee->status === EmployeeStatus::NoticePeriod) {
            throw new \DomainException("'{$leaveType->name}' is not available during notice period.");
        }

        // Weekly-off block — a non-working day can't be picked as the start or
        // end of leave. Offs that merely fall inside a longer range (e.g. a
        // Fri→Mon leave) are fine — they're simply not counted.
        //
        // Uses the configured week, not Carbon's isWeekend(). Under a
        // Sunday-only week that hardcoded Sat+Sun and refused leave starting on
        // a Saturday the company actually works.
        if (app(WorkingDayResolver::class)->isWeeklyOff($start)) {
            throw new \DomainException($start->format('l, d M Y').' is a non-working day — please pick a working day as your start date.');
        }
        if (app(WorkingDayResolver::class)->isWeeklyOff($end)) {
            throw new \DomainException($end->format('l, d M Y').' is a non-working day — please pick a working day as your end date.');
        }

        // Company holiday block — leave cannot include a holiday that applies
        // to this employee (branch/department/employee scope respected).
        $holiday = $v2 ? null : $this->holidayWithinRange($employee, $start, $end);
        if ($holiday) {
            throw new \DomainException(
                Carbon::parse($holiday->date)->format('d M Y')." ({$holiday->name}) is already a company holiday. Please exclude it from your leave dates."
            );
        }

        // Mandatory December Leave — the company is shut on these dates. They
        // are not drawn from CSL or any other balance, so no leave can be
        // applied on them; working one goes through attendance (Comp Off).
        $shutdown = $v2 ? null : DecemberMandatoryDay::whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('date')
            ->first();
        if ($shutdown) {
            throw new \DomainException(
                $shutdown->date->format('d M Y').' is a Mandatory December Leave (company shutdown) day — it is not charged to your leave. Please exclude it from your leave dates.'
            );
        }

        // Cross-request sandwich bridge — pull the boundary outward to swallow
        // a weekend trapped between this request and an adjacent leave block
        // (e.g. leave on Fri as one request + Mon as another). No-op for
        // half-days and when the sandwich policy is off. Runs after the weekend
        // and holiday validations so only the internal effective dates change.
        if (! $isHalfDay) {
            [$start, $end] = $this->resolveSandwichBridge($employee, $leaveType, $start, $end);
            $startDate = $start->toDateString();
            $endDate = $end->toDateString();
        }

        // Max consecutive days
        $evaluation = $v2
            ? app(LeaveRequestEvaluator::class)->evaluate($employee, $leaveType, $start, $end, $isHalfDay)
            : null;

        $days = $evaluation !== null
            ? $evaluation['charged_days']
            : ($isHalfDay ? 0.5 : $this->calculateLeaveDays($start, $end, (bool) $leaveType->is_sandwich_applicable, (int) $leaveType->sandwich_min_days));

        if ($rules['max_consecutive_days'] !== null && $days > $rules['max_consecutive_days']) {
            throw new \DomainException(
                "'{$leaveType->name}' allows a maximum of {$rules['max_consecutive_days']} consecutive day(s)."
            );
        }

        // Attachment required
        if (($evaluation['attachment_required'] ?? $rules['attachment_required']) && $attachmentPath === null) {
            throw new \DomainException("An attachment is required for {$leaveType->name}.");
        }

        // Overlap check — must run before balance check so conflict errors surface first.
        // A request waiting on the employee's reply still holds its dates.
        $overlap = LeaveRequest::where('employee_id', $employee->id)
            ->whereIn('status', ['approved', 'pending', 'pending_hr', 'more_info_requested', LeaveRequest::AWAITING_EMPLOYEE])
            ->where('start_date', '<=', $endDate)
            ->where('end_date', '>=', $startDate)
            ->first();

        if ($overlap) {
            $s = $overlap->status === 'approved' ? 'approved' : 'pending';
            throw new \DomainException(
                "You already have a {$s} leave from {$overlap->start_date->format('d M Y')} to {$overlap->end_date->format('d M Y')}."
            );
        }

        // Balance check — only for paid requests (after overlap so conflict errors surface first)
        if ($evaluation !== null) {
            // Leave V2: the balance it charges (Earned Leave for any Earned
            // reason), net of pending reservations on that balance, with
            // excess blocked or converted to LWP by policy.
            if ($evaluation['blocked']) {
                throw new \DomainException($evaluation['errors'][0]);
            }
        } elseif ($requestedLeaveStatus === 'paid') {
            // The leave year the leave falls in, and net of the days other
            // pending requests already reserve — two requests must not each
            // be accepted against the same available days.
            $balance = $this->balanceForDate($employee->id, $leaveType->id, Carbon::parse($startDate));
            $available = $balance
                ? max(0, app(LeaveBalanceCalculator::class)->summary($balance)['available_to_request'])
                : 0;

            if ($available < $days) {
                throw new \DomainException(
                    "Insufficient balance. Available: {$available} day(s), requested: {$days}. You may request as unpaid leave."
                );
            }
        }

        $request = LeaveRequest::create($this->requestAttributes($employee, $leaveType, $startDate, $endDate, $isHalfDay, $halfDayPeriod,
            $days, $reason, $requestedLeaveStatus, $evaluation, $notifyUserIds) + ['attachment_path' => $attachmentPath]);

        foreach ($attachments as $file) {
            if (empty($file['path'])) {
                continue;
            }
            $request->attachments()->create([
                'type' => $file['type'] ?? 'supporting_document',
                'path' => $file['path'],
                'original_name' => $file['original_name'] ?? basename($file['path']),
                'mime_type' => $file['mime_type'] ?? null,
                'size' => $file['size'] ?? 0,
            ]);
        }

        $this->notifyNewRequest($request, $employee, $startDate);

        return $request;
    }

    /**
     * A new request's own values — the same for the request and for the
     * draft its email is previewed from (draftRequest).
     *
     * @param  array<string, mixed>|null  $evaluation  Leave V2: LeaveRequestEvaluator::evaluate()
     * @param  array<int, int|string>  $notifyUserIds
     * @return array<string, mixed>
     */
    private function requestAttributes(Employee $employee, LeaveType $leaveType, string $startDate, string $endDate, bool $isHalfDay, ?string $halfDayPeriod,
        float $days, string $reason, string $requestedLeaveStatus, ?array $evaluation, array $notifyUserIds): array
    {
        return [
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'is_half_day' => $isHalfDay,
            'half_day_period' => $isHalfDay ? $halfDayPeriod : null,
            'days' => $days,
            'reason' => $reason,
            'requested_leave_status' => $requestedLeaveStatus,
            'approved_leave_status' => null,
            'status' => 'pending',
            'lwp_days' => $evaluation !== null && $evaluation['lwp_days'] > 0 ? $evaluation['lwp_days'] : null,
            'approval_path' => $evaluation['approval_steps'] ?? null,
            // V2: the reason stays in leave_type_id; the balance it charges
            // (the shared Earned Leave balance for a Sick or Casual reason).
            'main_category' => $evaluation['category'] ?? null,
            'notify_user_ids' => $this->cleanNotifyIds($notifyUserIds, $employee),
            'balance_leave_type_id' => $evaluation['balance_leave_type_id'] ?? null,
            'balance_snapshot' => $evaluation !== null ? $this->balanceSnapshot($evaluation['projection'] ?? null, (float) $evaluation['paid_days'], (float) $evaluation['lwp_days']) : null,
        ];
    }

    /**
     * The request submitRequest() would store, unsaved, for previewing its
     * email. Nothing is checked, written or sent: submitting still decides.
     *
     * @param  array<int, int|string>  $notifyUserIds
     */
    public function draftRequest(Employee $employee, LeaveType $leaveType, string $startDate, string $endDate, string $reason,
        bool $isHalfDay = false, ?string $halfDayPeriod = null, string $requestedLeaveStatus = 'paid', array $notifyUserIds = []): LeaveRequest
    {
        $start = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);
        if (! $isHalfDay) {
            [$start, $end] = $this->resolveSandwichBridge($employee, $leaveType, $start, $end);
        }

        $evaluation = null;
        if (LeavePolicyEngine::enabled()) {
            $evaluation = app(LeaveRequestEvaluator::class)->evaluate($employee, $leaveType, $start, $end, $isHalfDay);
            $requestedLeaveStatus = LeaveCategory::of($leaveType) === LeaveCategory::UNPAID ? 'unpaid' : 'paid';
        }
        $days = $evaluation['charged_days']
            ?? ($isHalfDay ? 0.5 : $this->calculateLeaveDays($start, $end, (bool) $leaveType->is_sandwich_applicable, (int) $leaveType->sandwich_min_days));

        return $this->draft($employee, $leaveType, $this->requestAttributes($employee, $leaveType, $start->toDateString(), $end->toDateString(),
            $isHalfDay, $halfDayPeriod, (float) $days, $reason, $requestedLeaveStatus, $evaluation, $notifyUserIds));
    }

    /**
     * draftRequest() for a Combined Leave request.
     *
     * @param  array<string, array{type?: string, session?: ?string}>  $allocations
     * @param  array<int, int|string>  $notifyUserIds
     */
    public function draftCombinedRequest(Employee $employee, LeaveType $reason, string $startDate, string $endDate, array $allocations, string $reasonText, array $notifyUserIds = []): LeaveRequest
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        $evaluation = app(CombinedLeaveService::class)->evaluate($employee, $reason, $start, $end, $allocations);

        return $this->draft($employee, $reason, $this->combinedAttributes($employee, $reason, $start, $end, $evaluation, $reasonText, $notifyUserIds));
    }

    /** @param  array<string, mixed>  $attributes */
    private function draft(Employee $employee, LeaveType $leaveType, array $attributes): LeaveRequest
    {
        return (new LeaveRequest($attributes))->setRelation('employee', $employee)->setRelation('leaveType', $leaveType);
    }

    /**
     * Submit a Combined Leave request (Leave V2): ONE request over a date
     * range, each chargeable date Full/Half Day, Paid/Unpaid.
     *
     * The header holds the totals — days = paid + unpaid units, lwp_days =
     * unpaid units — so the pending reservation and the single debit at
     * approval charge the paid units exactly once (never per date as well).
     * The day rows hold the per-date allocation payroll and attendance read.
     *
     * @param  array<string, array{type?: string, session?: ?string}>  $allocations  date => allocation
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function submitCombinedRequest(
        Employee $employee,
        LeaveType $reason,
        string $startDate,
        string $endDate,
        array $allocations,
        string $reasonText,
        array $attachments = [],
        ?User $actor = null,
        array $notifyUserIds = [],
    ): LeaveRequest {
        if (! LeavePolicyEngine::enabled()) {
            throw new \DomainException('Combined Leave is not available.');
        }
        if (! $reason->isRequestable()) {
            throw new \DomainException("'{$reason->name}' cannot be requested.");
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        $evaluation = app(CombinedLeaveService::class)->evaluate($employee, $reason, $start, $end, $allocations);

        if ($evaluation['blocked']) {
            throw new \DomainException($evaluation['errors'][0]);
        }
        if ($evaluation['attachment_required'] && $attachments === []) {
            throw new \DomainException("An attachment is required for {$reason->name}.");
        }

        $overlap = LeaveRequest::where('employee_id', $employee->id)
            ->whereIn('status', ['approved', 'pending', 'pending_hr', 'more_info_requested', LeaveRequest::AWAITING_EMPLOYEE])
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->first();
        if ($overlap) {
            $s = $overlap->status === 'approved' ? 'approved' : 'pending';
            throw new \DomainException(
                "You already have a {$s} leave from {$overlap->start_date->format('d M Y')} to {$overlap->end_date->format('d M Y')}."
            );
        }

        $request = DB::transaction(function () use ($employee, $reason, $start, $end, $evaluation, $reasonText, $attachments, $actor, $notifyUserIds) {
            $request = LeaveRequest::create($this->combinedAttributes($employee, $reason, $start, $end, $evaluation, $reasonText, $notifyUserIds)
                + ['attachment_path' => $attachments[0]['path'] ?? null]);

            foreach ($evaluation['rows'] as $row) {
                $request->dayAllocations()->create([
                    'date' => $row['date'],
                    'day_status' => $row['status'],
                    'allocation_type' => $row['allocation'],
                    'paid_units' => $row['paid_units'],
                    'unpaid_units' => $row['unpaid_units'],
                    'session' => $row['session'],
                    'is_excluded' => ! $row['chargeable'],
                    'exclusion_reason' => $row['exclusion'],
                    'balance_leave_type_id' => $row['paid_units'] > 0 ? $evaluation['balance_leave_type_id'] : null,
                    'metadata' => $row['chargeable'] ? null : ['label' => $row['label']],
                ]);
            }

            foreach ($attachments as $file) {
                if (empty($file['path'])) {
                    continue;
                }
                $request->attachments()->create([
                    'type' => $file['type'] ?? 'supporting_document',
                    'path' => $file['path'],
                    'original_name' => $file['original_name'] ?? basename($file['path']),
                    'mime_type' => $file['mime_type'] ?? null,
                    'size' => $file['size'] ?? 0,
                ]);
            }

            app(AuditService::class)->event('LEAVE_COMBINED_SUBMITTED', AuditService::LEAVE, $request,
                new: [
                    'reason_type' => $reason->name,
                    'start_date' => $start->toDateString(),
                    'end_date' => $end->toDateString(),
                    'paid_units' => $evaluation['paid_units'],
                    'unpaid_units' => $evaluation['unpaid_units'],
                    'half_days' => $evaluation['half_day_count'],
                    'balance_type' => $evaluation['balance_type'],
                    'allocation' => collect($evaluation['rows'])->mapWithKeys(fn ($r) => [$r['date'] => $r['allocation'].($r['session'] ? ':'.$r['session'] : '')])->all(),
                ],
                actor: $actor ?? $employee->user);

            return $request;
        });

        $this->notifyNewRequest($request, $employee, $start->toDateString());

        return $request->fresh(['dayAllocations', 'leaveType']);
    }

    /**
     * A Combined Leave request's own values, shared with its draft.
     *
     * @param  array<string, mixed>  $evaluation  CombinedLeaveService::evaluate()
     * @param  array<int, int|string>  $notifyUserIds
     * @return array<string, mixed>
     */
    private function combinedAttributes(Employee $employee, LeaveType $reason, Carbon $start, Carbon $end, array $evaluation, string $reasonText, array $notifyUserIds): array
    {
        return [
            'employee_id' => $employee->id,
            'leave_type_id' => $reason->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'is_half_day' => false,
            'half_day_period' => null,
            'days' => $evaluation['charged_units'],
            'reason' => $reasonText,
            // Payroll treatment comes from the date allocation, never a choice here.
            'requested_leave_status' => $evaluation['paid_units'] > 0 ? 'paid' : 'unpaid',
            'approved_leave_status' => null,
            'status' => 'pending',
            'lwp_days' => $evaluation['unpaid_units'] > 0 ? $evaluation['unpaid_units'] : null,
            'approval_path' => $evaluation['approval_steps'],
            'main_category' => $evaluation['category'],
            'balance_leave_type_id' => $evaluation['balance_leave_type_id'],
            'request_mode' => LeaveRequest::MODE_COMBINED,
            'notify_user_ids' => $this->cleanNotifyIds($notifyUserIds, $employee),
            'balance_snapshot' => $this->balanceSnapshot($evaluation['projection'] ?? null, (float) $evaluation['paid_units'], (float) $evaluation['unpaid_units']),
        ];
    }

    /**
     * People HR chose to keep informed of a decision (9 Nov 2026): each gets
     * it once, in the app (email only if their switch is on in Settings →
     * Notifications & Email) — never the employee, who is told already, nor
     * the person deciding. Audited with who was told.
     *
     * @param  array<int, int|string>  $userIds
     * @return array<int, string> the names of the people notified
     */
    public function notifyAlso(LeaveRequest $request, array $userIds, User $actor): array
    {
        $request = $request->fresh(['employee.user', 'leaveType', 'reviewer']);
        $users = User::whereIn('id', array_map('intval', $userIds))->get()
            ->reject(fn (User $u) => (int) $u->id === (int) $actor->id || (int) $u->id === (int) $request->employee?->user_id)
            ->unique('id')->values();

        // The decision's own notice already reached the people the rules on
        // Notifications & Email add and those the employee chose: HR's list
        // never tells them a second time (they are still named in the audit).
        $eventKey = NotificationCatalog::eventKeyFor(new LeaveRequestNotification($request));
        $alreadyTold = app(NotificationRecipientPolicy::class)->resolve($eventKey, collect(), $request->employee)
            ->merge($this->chosenRecipients($request, $eventKey))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        $users->reject(fn (User $u) => in_array((int) $u->id, $alreadyTold, true))
            ->each(fn (User $u) => $u->notify((new LeaveRequestNotification($request))->forRole('recipient')));

        if ($users->isNotEmpty()) {
            app(AuditService::class)->event('LEAVE_RECIPIENTS_NOTIFIED', AuditService::LEAVE, $request,
                new: ['status' => $request->status, 'recipients' => $users->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->all()],
                subjectEmployeeId: $request->employee_id, actor: $actor);
        }

        return $users->pluck('name')->all();
    }

    /**
     * The balance a request was judged against when it was submitted (kept
     * as submitted, never recalculated): the paid / unpaid split, and — for a
     * balance-backed request — today's balance, the monthly accrual expected
     * before it starts, what other requests already held and what this one
     * could use.
     *
     * @param  array<string, mixed>|null  $projection  LeaveBalanceProjection::for()
     * @return array<string, mixed>
     */
    private function balanceSnapshot(?array $projection, float $paid, float $lwp): array
    {
        $snapshot = ['taken_at' => now()->toIso8601String(), 'paid_days' => round($paid, 2), 'lwp_days' => round($lwp, 2)];
        if ($projection === null) {
            return $snapshot;
        }

        return $snapshot + [
            'balance_type' => $projection['balance_type'],
            'balance_today' => $projection['balance_today'],
            'available_now' => $projection['available_now'],
            'expected_accrual' => $projection['expected_accrual'],
            'expected_months' => $projection['expected_months'],
            'booked_by_start' => $projection['booked_by_start'],
            'available_for_request' => round($projection['available_at_start'] - $projection['kept_for_later'], 2),
        ];
    }

    /** Tell everyone concerned about a new request (applicationRecipients). */
    private function notifyNewRequest(LeaveRequest $request, Employee $employee, string $startDate): void
    {
        $request->load(['employee.user', 'leaveType']);
        $notification = new LeaveRequestNotification($request);

        foreach ($this->applicationRecipients($request, $employee, $startDate) as $recipient) {
            $recipient['user']->notify($notification->forRole($recipient['role']));
        }

        // Not enough Earned Leave: the employee is told which days are unpaid and why.
        if ((float) ($request->lwp_days ?? 0) > 0 && $employee->user) {
            $employee->user->notify((new LeaveRequestNotification($request, LeaveRequestNotification::SUBMITTED))->forRole('employee'));
        }
    }

    /**
     * Who is told about a new request, and as what — reporting manager + dept
     * head + all in-scope HR, plus the team lead/backup chain (v4 Part 3.2)
     * when the employee is on an active team. Deduplicated by user id. Also
     * used, with an unsaved draft, to say who a request's email will reach.
     *
     * @return Collection<int, array{user: User, role: string}>
     */
    public function applicationRecipients(LeaveRequest $request, Employee $employee, string $startDate): Collection
    {
        $recipients = collect();
        $push = function (?User $u) use ($recipients) {
            if ($u && ! $recipients->contains(fn (User $r) => $r->id === $u->id)) {
                $recipients->push($u);
            }
        };

        $push($employee->manager);
        $push($employee->department?->head);

        // Team lead / secondary lead resolved for the leave start date.
        app(ApprovalRoutingService::class)
            ->getApproverChain($employee, Carbon::parse($startDate))
            ->each($push);

        // The HR covering this employee as well as the approver chain, minus
        // anyone the chain already covered. HR tracks requests centrally, but
        // a department-scoped HR admin only for the departments they look
        // after: the link opens Team Leave, which refuses anyone else.
        $notifiedIds = $recipients->pluck('id')->all();
        app(NotificationRecipients::class)->hrCovering($employee)
            ->reject(fn (User $u) => \in_array($u->id, $notifiedIds, true))
            ->each($push);

        // Admin's rules on Settings → Notifications & Email (the application
        // stage, the employee's department) add, exclude or replace people.
        $notification = new LeaveRequestNotification($request);
        $chainIds = $recipients->pluck('id')->all();
        // Notify Others: the people the employee chose are told as well.
        $eventKey = NotificationCatalog::eventKeyFor($notification);
        $recipients = app(NotificationRecipientPolicy::class)->resolve($eventKey, $recipients, $employee)
            ->merge($this->chosenRecipients($request, $eventKey))
            ->unique('id')
            ->reject(fn (User $u) => $u->id === $employee->user_id)
            ->values();

        // Manager, approver chain and HR each tagged with the role they are
        // being notified as, so all three can be configured separately;
        // someone the rules added is told about the request, not asked to decide.
        $managerId = $employee->manager_id;

        return $recipients->map(fn (User $u) => ['user' => $u, 'role' => match (true) {
            $managerId !== null && $u->id === $managerId => 'manager',
            \in_array($u->role?->value ?? $u->role, ['hr_admin', 'super_admin'], true) => 'hr_admin',
            \in_array($u->id, $chainIds, true) => 'approver',
            default => 'recipient',
        }]);
    }

    /**
     * HR submits a leave request for another employee.
     *
     * Exactly the employee's own path — every policy, overlap and balance
     * check of submitRequest() applies — with the submitting HR user and an
     * internal note recorded on the request, and an audit entry that names
     * both the actor (HR) and the subject (the employee). The request then
     * goes through the normal approval chain.
     *
     * @param  array<int, array{path: string, name?: string|null, mime?: string|null, size?: int|null}>  $attachments
     */
    public function applyOnBehalf(
        User $hr,
        Employee $employee,
        LeaveType $leaveType,
        string $startDate,
        string $endDate,
        string $reason,
        bool $isHalfDay = false,
        ?string $halfDayPeriod = null,
        string $requestedLeaveStatus = 'paid',
        ?string $internalNote = null,
        bool $notifyEmployee = true,
        array $attachments = [],
    ): LeaveRequest {
        $this->assertMayApplyOnBehalf($hr, $employee);

        return DB::transaction(function () use ($hr, $employee, $leaveType, $startDate, $endDate, $reason, $isHalfDay, $halfDayPeriod, $requestedLeaveStatus, $internalNote, $notifyEmployee, $attachments) {
            $request = $this->submitRequest(
                $employee, $leaveType, $startDate, $endDate, $reason, $isHalfDay, $halfDayPeriod,
                $requestedLeaveStatus, attachments: $attachments,
            );

            return $this->recordAppliedOnBehalf($hr, $employee, $request, $leaveType, $reason, $internalNote, $notifyEmployee, [
                'half_day' => $isHalfDay ? $halfDayPeriod : null,
                'requested_leave_status' => $requestedLeaveStatus,
            ]);
        });
    }

    /**
     * HR files a Leave V2 Combined Leave request for an employee: the same
     * date-wise request the employee would submit, then the on-behalf record.
     *
     * @param  array<string, array{type?: string, session?: ?string}>  $allocations
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function applyCombinedOnBehalf(
        User $hr,
        Employee $employee,
        LeaveType $reason,
        string $startDate,
        string $endDate,
        array $allocations,
        string $reasonText,
        ?string $internalNote = null,
        bool $notifyEmployee = true,
        array $attachments = [],
    ): LeaveRequest {
        $this->assertMayApplyOnBehalf($hr, $employee);

        return DB::transaction(function () use ($hr, $employee, $reason, $startDate, $endDate, $allocations, $reasonText, $internalNote, $notifyEmployee, $attachments) {
            $request = $this->submitCombinedRequest($employee, $reason, $startDate, $endDate, $allocations, $reasonText, $attachments, $hr);

            return $this->recordAppliedOnBehalf($hr, $employee, $request, $reason, $reasonText, $internalNote, $notifyEmployee, [
                'request_mode' => LeaveRequest::MODE_COMBINED,
                'paid_units' => $request->paidDays(),
                'unpaid_units' => $request->unpaidUnits(),
            ]);
        });
    }

    /** Applying for someone else needs the permission, the employee in scope, and never oneself. */
    private function assertMayApplyOnBehalf(User $hr, Employee $employee): void
    {
        if (! $hr->hasPermission('apply_leave_on_behalf')) {
            throw new AuthorizationException('You may not apply leave on behalf of another employee.');
        }

        if ($hr->employee?->id === $employee->id) {
            throw new \DomainException('Use My Time Off to apply for your own leave.');
        }
    }

    /**
     * Marks a request as filed by HR, audits it and tells the employee.
     *
     * @param  array<string, mixed>  $extra
     */
    private function recordAppliedOnBehalf(User $hr, Employee $employee, LeaveRequest $request, LeaveType $leaveType, string $reason, ?string $internalNote, bool $notifyEmployee, array $extra = []): LeaveRequest
    {
        $request->forceFill(['applied_by_user_id' => $hr->id, 'hr_internal_note' => $internalNote ?: null])->save();

        app(AuditService::class)->event('LEAVE_APPLIED_ON_BEHALF', AuditService::LEAVE, $request,
            new: [
                'actor_user_id' => $hr->id,
                'subject_employee_id' => $employee->id,
                'leave_type' => $leaveType->name,
                'start_date' => $request->start_date->toDateString(),
                'end_date' => $request->end_date->toDateString(),
                'days' => (float) $request->days,
                'notify_employee' => $notifyEmployee,
            ] + $extra,
            reason: $reason, subjectEmployeeId: $employee->id);

        if ($notifyEmployee && $employee->user) {
            $employee->user->notify(new LeaveAppliedOnBehalfNotification($request->fresh('leaveType'), $hr->name));
        }

        return $request;
    }

    /**
     * Review a leave request. The reporting approver (manager, department
     * head) or HR decides, and the decision is final (D2).
     */
    public function reviewRequest(
        LeaveRequest $leaveRequest,
        array $data,
        string $status,
        int $reviewerId,
        ?string $comment = null,
    ): LeaveRequest {
        $this->assertCanReview($leaveRequest, $reviewerId);

        return DB::transaction(function () use ($leaveRequest, $data, $status, $reviewerId, $comment) {
            // One decision at a time: a double click, a retry or a second
            // reviewer waits here, then finds the request already changed.
            $seen = $leaveRequest->status;
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            if ($leaveRequest->status !== $seen) {
                throw new \DomainException('This leave request was changed meanwhile — reload it and try again.');
            }
            if ($leaveRequest->isAwaitingEmployee()) {
                throw new \DomainException('This request is waiting for the employee to confirm the changes HR proposed.');
            }

            $oldStatus = $leaveRequest->status;
            $oldDays = (float) $leaveRequest->days;
            $oldPaidDays = $leaveRequest->paidDays();
            $oldTypeId = $leaveRequest->leave_type_id;
            $oldBalanceTypeId = $leaveRequest->balanceTypeId();
            $oldStart = Carbon::parse($leaveRequest->start_date);
            $employee = $leaveRequest->employee;

            // A Combined request is reviewed as submitted: its dates, reason and
            // date-wise allocation are fixed; a reviewer approves or rejects it.
            $combined = $leaveRequest->isCombined();
            if ($combined) {
                $data = [
                    'leave_type_id' => $leaveRequest->leave_type_id,
                    'start_date' => Carbon::parse($leaveRequest->start_date)->toDateString(),
                    'end_date' => Carbon::parse($leaveRequest->end_date)->toDateString(),
                    'reason' => $data['reason'] ?? $leaveRequest->reason,
                    'is_half_day' => false,
                ];
            }

            // An open request is decided as the employee sent it (or as they
            // confirmed HR's proposal). A rejection never rewrites it; any
            // other change needs the employee's confirmation first (refused
            // below, once the edit itself has been checked).
            $unconfirmedEdit = in_array($oldStatus, ['pending', 'pending_hr', 'more_info_requested'], true) && ! $combined && $this->materiallyChanged($leaveRequest, $data);
            if ($unconfirmedEdit && $status === 'rejected') {
                $unconfirmedEdit = false;
                $data = array_merge($data, [
                    'leave_type_id' => $leaveRequest->leave_type_id,
                    'start_date' => $leaveRequest->start_date->toDateString(),
                    'end_date' => $leaveRequest->end_date->toDateString(),
                    'is_half_day' => (bool) $leaveRequest->is_half_day,
                    'half_day_period' => $leaveRequest->half_day_period,
                ]);
            }

            $start = Carbon::parse($data['start_date']);
            $end = Carbon::parse($data['end_date']);
            $isHalfDay = (bool) ($data['is_half_day'] ?? false);
            $leaveTypeFresh = LeaveType::find($data['leave_type_id']);
            // The half (first / second) when the editor sends one; otherwise the
            // request keeps its own, so a reviewer who only approves changes nothing.
            $halfDayPeriod = array_key_exists('half_day_period', $data)
                ? ($data['half_day_period'] ?: null)
                : $leaveRequest->half_day_period;

            if ($isHalfDay) {
                if (! $start->isSameDay($end)) {
                    throw new \DomainException('A half-day leave is a single day — set the end date to the start date.');
                }
                if (array_key_exists('half_day_period', $data) && ! in_array($halfDayPeriod, ['first_half', 'second_half'], true)) {
                    throw new \DomainException('Please specify first half or second half for the half-day leave.');
                }
                if ($leaveTypeFresh && ! app(LeaveRuleResolver::class)->settings($employee, $leaveTypeFresh)['allow_half_day']) {
                    throw new \DomainException("'{$leaveTypeFresh->name}' does not allow half-day requests.");
                }
            }

            // Re-apply the cross-request sandwich bridge on the (possibly edited)
            // dates, excluding this request itself so it never bridges to its own
            // old range. Keeps stored dates and the day-count consistent.
            if (! $isHalfDay && $leaveTypeFresh && ! $combined) {
                [$start, $end] = $this->resolveSandwichBridge($employee, $leaveTypeFresh, $start, $end, $leaveRequest->id);
                $data['start_date'] = $start->toDateString();
                $data['end_date'] = $end->toDateString();
            }

            $evaluation = LeavePolicyEngine::enabled() && $leaveTypeFresh && ! $combined
                ? app(LeaveRequestEvaluator::class)->evaluate($employee, $leaveTypeFresh, $start, $end, $isHalfDay, $leaveRequest->id)
                : null;

            // Combined: the header totals derived from its day rows (paid +
            // unpaid units, unpaid units as LWP) — never recalculated here.
            $newDays = $combined ? (float) $leaveRequest->days : ($evaluation !== null ? $evaluation['charged_days'] : ($isHalfDay ? 0.5 : $this->calculateLeaveDays(
                $start, $end,
                (bool) ($leaveTypeFresh?->is_sandwich_applicable ?? false),
                (int) ($leaveTypeFresh?->sandwich_min_days ?? 0)
            )));
            // An unpaid portion the employee agreed to with HR stays unpaid.
            $agreedLwp = $combined ? 0.0 : app(LeaveRequestRevisionService::class)->agreedLwpDays($leaveRequest);
            $lwpDays = $evaluation !== null
                ? (max((float) $evaluation['lwp_days'], $agreedLwp) > 0 ? min(max((float) $evaluation['lwp_days'], $agreedLwp), $newDays) : null)
                : $leaveRequest->lwp_days;
            // The balance it charges follows the (possibly edited) reason. With
            // V2 off, a changed type charges itself, as every legacy request does.
            $balanceTypeId = $evaluation !== null
                ? $evaluation['balance_leave_type_id']
                : ((int) $data['leave_type_id'] === (int) $oldTypeId ? $leaveRequest->balance_leave_type_id : null);
            $mainCategory = $evaluation !== null ? $evaluation['category'] : $leaveRequest->main_category;

            // Reverse any prior balance deduction if it was approved+paid
            if ($oldStatus === 'approved' && $this->wasApprovedAsPaid($leaveRequest)) {
                app(LeaveMovementService::class)->reverseUsage($leaveRequest, $oldBalanceTypeId, $oldPaidDays, $oldStart, 'Leave re-reviewed', User::find($reviewerId));
            }

            $reviewer = User::find($reviewerId);
            // D2 (8 Oct 2026): the reporting approver's decision is final —
            // there is no routine second HR approval. HR keeps override,
            // correction and escalation. Requests already parked in
            // pending_hr are still finished through hrApproval().
            $resolvedStatus = $status;

            // Leave V2: a policy may require HR after the manager. A manager's
            // approval then hands the request to HR (nothing is debited yet);
            // HR's approval — or HR approving directly — is final.
            if ($resolvedStatus === 'approved' && LeavePolicyEngine::enabled()
                && $oldStatus !== 'pending_hr'
                && in_array('hr', (array) $leaveRequest->approval_path, true)
                && ! ($reviewer?->isSuperAdmin() || $reviewer?->canManageEmployees())) {
                $resolvedStatus = 'pending_hr';
            }

            // An approval must take at least one working day (an edited range
            // can land entirely on non-working days); nothing to approve or debit.
            if ($resolvedStatus === 'approved' && $newDays <= 0) {
                throw new \DomainException('These dates contain no working days — there is no leave to approve.');
            }

            if ($unconfirmedEdit) {
                throw new \DomainException('Changing the dates, half day or leave type needs the employee to confirm — propose the change instead of approving it.');
            }

            // Combined: the paid units must still fit the balance at approval.
            // Never converted here — payroll treatment is the employee's to review.
            if ($combined && in_array($resolvedStatus, ['approved', 'pending_hr'], true)) {
                app(CombinedLeaveService::class)->assertPaidUnitsCovered($leaveRequest);
            }

            // Leave V2: the paid days asked for must still fit the balance at the
            // leave's own dates (LeaveBalanceProjection: today's balance, monthly
            // accrual expected before it starts, other bookings). Refused when
            // they no longer do — payroll treatment is never changed silently.
            if ($evaluation !== null && $evaluation['projection'] !== null && in_array($resolvedStatus, ['approved', 'pending_hr'], true)) {
                $askedPaid = round(max(0.0, $newDays - max((float) ($leaveRequest->lwp_days ?? 0), $agreedLwp)), 2);
                $capacity = (float) $evaluation['projection']['capacity'];
                if ($askedPaid > $capacity + 0.001) {
                    throw new \DomainException(sprintf(
                        'Cannot approve: %s paid day(s) no longer fit %s — only %s day(s) are available for these dates.%s Propose a change (some days unpaid) or ask the employee to amend the request.',
                        $askedPaid + 0, $evaluation['balance_type'], max(0, $capacity) + 0, LeaveBalanceProjection::explain($evaluation['projection']),
                    ));
                }
            }

            $leaveRequest->update([
                'status' => $resolvedStatus,
                'leave_type_id' => $data['leave_type_id'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'is_half_day' => $isHalfDay,
                'half_day_period' => $isHalfDay ? $halfDayPeriod : null,
                'days' => $newDays,
                'lwp_days' => $lwpDays,
                'main_category' => $mainCategory,
                'balance_leave_type_id' => $balanceTypeId,
                'reason' => $data['reason'],
                'reviewer_id' => $reviewerId,
                'reviewer_comment' => $comment,
            ]);

            if ($resolvedStatus === 'approved') {
                $leaveRequest->update(['approved_at' => now()]);
                // Leave V2 judged the balance above, at the leave's own dates; the
                // deduction itself must not re-judge it against today's balance alone.
                $this->checkOverlapAndDeductBalance($leaveRequest, $employee, $data, $newDays, enforceBalance: $evaluation === null && ! ($combined && LeavePolicyEngine::enabled()));
            }

            $this->auditDecision($leaveRequest, $oldStatus, $resolvedStatus, [
                'leave_type_id' => $oldTypeId, 'start_date' => $oldStart->toDateString(), 'days' => $oldDays,
            ], $comment, $reviewer);

            $fresh = $leaveRequest->fresh(['employee.user', 'leaveType', 'reviewer']);
            // Routed to HR as a queue — whoever covers the employee and picks it up first acts.
            $this->sendLeaveNotice($fresh, new LeaveRequestNotification($fresh), array_merge(
                [[$fresh->employee->user, 'employee']],
                $resolvedStatus === 'pending_hr'
                    ? app(NotificationRecipients::class)->hrCovering($fresh->employee)->map(fn (User $hr) => [$hr, 'hr_admin'])->all()
                    : [],
            ));

            return $fresh;
        });
    }

    /**
     * Manager/HR asks the employee for more information instead of deciding
     * outright — opens the conversation with the reviewer's message. Balances
     * are untouched (nothing was ever deducted). The employee replies via
     * postMessage(), which returns it to 'pending' for a fresh review.
     */
    public function requestMoreInfo(LeaveRequest $leaveRequest, int $reviewerId, string $comment, ?string $attachmentPath = null, ?string $attachmentName = null): LeaveRequest
    {
        if (! in_array($leaveRequest->status, ['pending', 'pending_hr'], true)) {
            throw new \DomainException('Only a pending leave request can have more information requested.');
        }

        app(ApprovalGuard::class)->assertCanDecide($reviewerId, $leaveRequest->employee, 'approve_leave');

        $reviewer = User::findOrFail($reviewerId);

        return $this->postMessage($leaveRequest, $reviewer, $comment, $attachmentPath, $attachmentName);
    }

    /**
     * Post a message to a leave request's conversation thread and move the
     * request along the clarification loop:
     *   - a reviewer posting on a pending/pending_hr request  → more_info_requested
     *   - the employee replying on a more_info_requested one  → back to pending
     *   - anyone posting on an already-decided request         → message only
     * Notifies the other party. Either the body or an attachment must be present.
     */
    public function postMessage(LeaveRequest $leaveRequest, User $sender, ?string $body, ?string $attachmentPath = null, ?string $attachmentName = null): LeaveRequest
    {
        $body = $body !== null ? trim($body) : null;
        if (($body === null || $body === '') && $attachmentPath === null) {
            throw new \DomainException('Add a message or an attachment before sending.');
        }

        $leaveRequest->messages()->create([
            'user_id' => $sender->id,
            'body' => $body ?: null,
            'attachment_path' => $attachmentPath,
            'attachment_name' => $attachmentName,
        ]);

        $employeeUserId = $leaveRequest->employee?->user_id;
        $isEmployee = $sender->id === $employeeUserId;
        $statusBefore = $leaveRequest->status;

        if (! $isEmployee && in_array($leaveRequest->status, ['pending', 'pending_hr'], true)) {
            // Reviewer is asking for clarification.
            $leaveRequest->update([
                'status' => 'more_info_requested',
                'reviewer_id' => $sender->id,
                'reviewer_comment' => $body ?: $leaveRequest->reviewer_comment,
            ]);
        } elseif ($isEmployee && $leaveRequest->status === 'more_info_requested') {
            // Employee has responded — send it back for a fresh review.
            $leaveRequest->update(['status' => 'pending']);
        }

        $fresh = $leaveRequest->fresh(['employee.user', 'leaveType']);

        // Notify the other side. A post that changed nothing is announced as
        // a message — never as the request's decision again (a comment on an
        // approved leave used to send "Leave Approved" once more).
        $event = $fresh->status === $statusBefore || $fresh->status === 'pending' ? 'message' : null;
        if ($isEmployee) {
            $manager = $fresh->employee->manager;
            $manager?->notify((new LeaveRequestNotification($fresh, $event))->forRole('manager'));
            app(NotificationRecipients::class)->hrCovering($fresh->employee)
                ->reject(fn (User $hr) => $manager && $hr->id === $manager->id)
                ->each(fn (User $hr) => $hr->notify((new LeaveRequestNotification($fresh, $event))->forRole('hr_admin')));
        } else {
            $fresh->employee->user?->notify((new LeaveRequestNotification($fresh, $event))->forRole('employee'));
        }

        return $fresh;
    }

    /**
     * HR decision on a request still parked in pending_hr. New approvals no
     * longer go there (D2); this finishes the ones that already did.
     */
    public function hrApproveRequest(
        LeaveRequest $leaveRequest,
        int $hrReviewerId,
        string $decision,
        ?string $comment = null,
        ?string $approvedLeaveStatus = null,
        ?string $hrRemark = null,
    ): LeaveRequest {
        if ($leaveRequest->status !== 'pending_hr') {
            throw new \DomainException('This leave request is not awaiting HR approval.');
        }

        return DB::transaction(function () use ($leaveRequest, $hrReviewerId, $decision, $comment, $approvedLeaveStatus, $hrRemark) {
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            if ($leaveRequest->status !== 'pending_hr') {
                throw new \DomainException('This leave request is not awaiting HR approval.');
            }
            $employee = $leaveRequest->employee;
            // Only the paid portion is drawn from the balance (V2 LWP excluded).
            $newDays = $leaveRequest->paidDays();

            // Determine effective approved payment status
            $effectiveStatus = $approvedLeaveStatus ?? $leaveRequest->requested_leave_status ?? 'paid';

            $updateData = [
                'status' => $decision,
                'hr_reviewer_id' => $hrReviewerId,
                'hr_reviewer_comment' => $comment,
                'hr_reviewed_at' => now(),
                'approved_leave_status' => $effectiveStatus,
            ];

            if ($decision === 'approved') {
                $updateData['approved_at'] = now();
            }

            // Leave V2: the same date-by-date balance check as every other approval.
            $balanceType = LeaveType::withTrashed()->find($leaveRequest->balanceTypeId());
            if ($decision === 'approved' && $effectiveStatus === 'paid' && $newDays > 0 && $balanceType && LeavePolicyEngine::enabled()) {
                $projection = app(LeaveBalanceProjection::class)->for($employee, $balanceType, Carbon::parse($leaveRequest->start_date), $leaveRequest->id);
                if ($newDays > $projection['capacity'] + 0.001) {
                    throw new \DomainException(sprintf('Cannot approve: %s paid day(s) no longer fit %s — only %s day(s) are available for these dates.%s',
                        $newDays + 0, $balanceType->name, max(0, $projection['capacity']) + 0, LeaveBalanceProjection::explain($projection)));
                }
            }

            // Write payment audit log when HR overrides from requested status
            if ($approvedLeaveStatus && $approvedLeaveStatus !== $leaveRequest->requested_leave_status) {
                $this->writePaymentAuditLog(
                    $leaveRequest,
                    $hrReviewerId,
                    $leaveRequest->requested_leave_status ?? 'paid',
                    $approvedLeaveStatus,
                    $hrRemark ?? $comment ?? '',
                    'approval'
                );

                $updateData['payment_status_changed_by'] = $hrReviewerId;
                $updateData['payment_status_changed_at'] = now();
                $updateData['payment_status_change_reason'] = $hrRemark ?? $comment;
                $updateData['hr_remark'] = $hrRemark;
            }

            $oldStatus = $leaveRequest->status;
            $leaveRequest->update($updateData);
            $this->auditDecision($leaveRequest, $oldStatus, $decision, [], $comment, User::find($hrReviewerId));

            // Posted through the ledger, in the leave year of the leave itself.
            // A direct increment('used_days') is refused on a ledger-backed
            // balance and skipped the usage entry entirely.
            if ($decision === 'approved' && $effectiveStatus === 'paid') {
                app(LeaveMovementService::class)->recordUsage(
                    $leaveRequest, $newDays, $leaveRequest->balanceTypeId(),
                    Carbon::parse($leaveRequest->start_date), enforceBalance: false, actor: User::find($hrReviewerId),
                );
            }

            $fresh = $leaveRequest->fresh(['employee.user', 'leaveType', 'reviewer', 'hrReviewer']);
            $this->sendLeaveNotice($fresh, new LeaveRequestNotification($fresh), [[$fresh->employee->user, 'employee']]);

            return $fresh;
        });
    }

    /**
     * HR override of paid/unpaid status on an already-approved or pending_hr request.
     * Writes immutable audit log; remark is always mandatory.
     */
    /**
     * A request made before Leave V2 names no balance, so it charges its own
     * type. Under V2 a reason (Sick, Casual...) draws on the Earned Leave pool:
     * when HR makes such a request paid, the paid days come out of Earned
     * Leave, not the reason's empty old balance (9 Nov 2026, Firoz LR-0028).
     */
    private function chargeReasonToEarnedPool(LeaveRequest $leaveRequest, CarbonInterface $on): void
    {
        if (! LeavePolicyEngine::enabled() || $leaveRequest->balance_leave_type_id !== null || $leaveRequest->leaveType === null) {
            return;
        }
        $sources = app(LeaveBalanceSource::class);
        $pool = $sources->earnedPool($leaveRequest->employee, $on);
        if ($pool !== null && $sources->forPool($leaveRequest->leaveType, $pool)['source'] === LeaveBalanceSource::EARNED_POOL) {
            $leaveRequest->forceFill(['balance_leave_type_id' => $pool->id, 'main_category' => LeaveCategory::EARNED])->save();
        }
    }

    public function hrOverridePaymentStatus(
        LeaveRequest $leaveRequest,
        User $hr,
        string $newStatus,
        string $remark,
    ): void {
        if (! \in_array($hr->role?->value ?? $hr->role, ['hr_admin', 'super_admin'], true)) {
            abort(403, 'Only HR Admins or Super Admins can override payment status.');
        }

        app(ApprovalGuard::class)->assertCanDecide($hr, $leaveRequest->employee);

        $leaveType = $leaveRequest->leaveType;

        if (! $leaveType?->allow_hr_override) {
            throw new \DomainException("'{$leaveType?->name}' does not allow HR payment status override.");
        }

        // Optional (9 Nov 2026) unless HR switched "HR remark required" on for this leave type.
        if ($leaveType->hr_remark_required && trim($remark) === '') {
            throw new \DomainException('An HR remark is required to change the payment status of '.$leaveType->name.'.');
        }

        $currentStatus = $leaveRequest->effectiveLeaveStatus();

        if ($currentStatus === $newStatus) {
            throw new \DomainException('The leave is already set to '.$newStatus.'.');
        }

        // A Combined request's payroll treatment is its date allocation.
        if ($leaveRequest->isCombined()) {
            throw new \DomainException('This Combined Leave request is paid and unpaid by date. Reject it and ask for a new request to change the allocation.');
        }

        $employee = $leaveRequest->employee;
        // Only the paid portion is ever drawn from (or returned to) the balance.
        $days = $leaveRequest->paidDays();

        DB::transaction(function () use ($leaveRequest, $hr, $newStatus, $remark, $currentStatus, $employee, $days) {
            $locked = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            if ($locked->status !== $leaveRequest->status || $locked->effectiveLeaveStatus() !== $currentStatus) {
                throw new \DomainException('This leave request was changed meanwhile — reload it and try again.');
            }

            // Reverse / apply balance changes
            if ($leaveRequest->status === 'approved') {
                $movements = app(LeaveMovementService::class);
                $start = Carbon::parse($leaveRequest->start_date);

                if ($currentStatus === 'paid' && $newStatus === 'unpaid') {
                    // Return the days to the leave year the leave was taken in.
                    $movements->reverseUsage($leaveRequest, $leaveRequest->balanceTypeId(), $days, $start, 'Changed to unpaid by HR', $hr);
                } elseif ($currentStatus === 'unpaid' && $newStatus === 'paid') {
                    $this->chargeReasonToEarnedPool($leaveRequest, $start);
                    $balance = $movements->balanceFor($employee->id, $leaveRequest->balanceTypeId(), $start);
                    $available = max(0, $movements->approvedAvailable($balance));

                    if ($available < $days) {
                        throw new \DomainException(
                            "Insufficient balance to convert to paid leave. Available: {$available} day(s), required: {$days}."
                        );
                    }

                    $movements->recordUsage($leaveRequest, $days, $leaveRequest->balanceTypeId(), $start, enforceBalance: false, actor: $hr);
                }
            }

            $stage = $leaveRequest->status === 'approved' ? 'post_approval' : 'approval';

            $leaveRequest->update([
                'approved_leave_status' => $newStatus,
                'payment_status_changed_by' => $hr->id,
                'payment_status_changed_at' => now(),
                'payment_status_change_reason' => $remark,
                'hr_remark' => $remark,
            ]);

            $this->writePaymentAuditLog($leaveRequest, $hr->id, $currentStatus, $newStatus, $remark, $stage);

            // Notify employee
            $leaveRequest->employee->user->notify(
                new LeavePaymentStatusChangedNotification($leaveRequest->fresh(), $currentStatus, $newStatus, $hr)
            );
        });
    }

    /**
     * Monthly accrual — credits leave days for all active employees × accrual-eligible types.
     * Safe to call multiple times; skips already-accrued employee+type+month combinations.
     *
     * @return int Number of accrual entries processed
     */
    public function accrueMonthly(int $year, int $month): int
    {
        // Rule-driven (policy rule, falling back to the leave type), credited
        // as its own ACCRUAL lot in the month's leave year; never resets any
        // other figure. Idempotent per employee, type and month.
        $result = app(LeaveAccrualService::class)->run($year, $month);
        $count = $result['credited'];

        // A monthly summary for HR as a team, not for any one administrator.
        if ($count > 0) {
            app(NotificationRecipients::class)->hrQueue()
                ->each(fn (User $hr) => $hr->notify(new LeaveMonthlyAccrualNotification($count, $year, $month)));
        }

        return $count;
    }

    /**
     * Save (create or update) a leave type including all enterprise fields.
     */
    public function saveLeaveType(array $data, ?int $id = null): LeaveType
    {
        return LeaveType::updateOrCreate(
            ['id' => $id],
            [
                'name' => $data['name'],
                'code' => $data['code'] ?? null,
                'is_paid' => $data['is_paid'],
                'allow_paid_request' => $data['allow_paid_request'] ?? true,
                'allow_unpaid_request' => $data['allow_unpaid_request'] ?? true,
                'allow_hr_override' => $data['allow_hr_override'] ?? true,
                'hr_remark_required' => $data['hr_remark_required'] ?? true,
                'color' => $data['color'],
                'category' => $data['category'],
                'allow_carry_forward' => $data['allow_carry_forward'],
                // The mode is what the engine consults; without it here the
                // settings screen would collect a choice that never persisted.
                'carry_forward_mode' => $data['carry_forward_mode'] ?? LeaveType::CARRY_HR_APPROVAL,
                'carry_forward_limit' => $data['carry_forward_limit'],
                'allow_encashment' => $data['allow_encashment'],
                'max_encashable_days' => $data['max_encashable_days'] ?? null,
                'encashment_rate_multiplier' => $data['encashment_rate_multiplier'] ?? 1.00,
                'allow_current_year_encashment' => $data['allow_current_year_encashment'] ?? false,
                'is_sandwich_applicable' => $data['is_sandwich_applicable'] ?? false,
                'sandwich_min_days' => $data['sandwich_min_days'] ?? 0,
                'allow_half_day' => $data['allow_half_day'] ?? true,
                'is_monthly_accrual' => $data['is_monthly_accrual'] ?? false,
                'accrual_days_per_month' => $data['accrual_days_per_month'] ?? 0,
                'gender_restriction' => $data['gender_restriction'] ?? 'none',
                'probation_restricted' => $data['probation_restricted'] ?? false,
                'notice_period_restricted' => $data['notice_period_restricted'] ?? false,
                'max_consecutive_days' => $data['max_consecutive_days'] ?: null,
                'attachment_required' => $data['attachment_required'] ?? false,
                'annual_allocation_days' => $data['annual_allocation_days'] ?: null,
                'is_system_controlled' => $data['is_system_controlled'] ?? false,
                // Leave V2 fields, only when the caller sends them — a caller that
                // does not know them must never blank what HR configured.
            ] + array_intersect_key($data, array_flip(['availability', 'leave_category', 'counts_toward_annual_cap', 'consumes_earned_leave', 'description', 'unit', 'icon', 'display_order', 'is_active'])),
        );
    }

    public function deleteLeaveType(LeaveType $leaveType): void
    {
        $leaveType->delete();
    }

    /**
     * Carry unused leave into the next leave year.
     *
     * Delegates to LeaveCarryOverService, which is the only correct
     * implementation. What used to be here did four destructive things: it
     * wrote the carried amount into allocated_days, replacing the new year's
     * fresh entitlement rather than adding to it; it set used_days to 0,
     * erasing every booking anyone had made; it ignored encashed_days, so days
     * already paid out were carried and counted twice; and it worked in
     * calendar years, which cannot express a 1 July to 30 June leave year at
     * all.
     *
     * Kept as a method rather than deleted because a console command still
     * calls it, and a caller reaching a removed method is a fatal error where
     * a caller reaching a corrected one simply behaves.
     *
     * @param  int  $targetYear  the leave year to carry INTO, as its start year
     * @return array{employees:int, rows:int, days:float}
     */
    public function carryForwardBalances(int $targetYear): array
    {
        $resolver = app(LeaveYearResolver::class);

        $to = $resolver->forDate(Carbon::create($targetYear, 7, 1));
        $from = $resolver->previous($to);

        return app(LeaveCarryOverService::class)->execute($from, $to);
    }

    public function creditCompOff(Employee $employee, Carbon $date, float $days = 1.0): LeaveBalance
    {
        $leaveType = LeaveType::firstOrCreate(
            ['category' => 'comp_off'],
            [
                'name' => 'Comp Off',
                'code' => 'CO',
                'is_paid' => true,
                'color' => '#06B6D4',
                'allow_carry_forward' => true,
                'carry_forward_limit' => 0,
                'allow_encashment' => false,
            ],
        );

        // The leave year of the day worked (not its calendar year), recorded
        // as an add-on lot so it can expire and be consumed traceably.
        return app(LeaveMovementService::class)->creditCompOff($employee, $leaveType, $date, $days);
    }

    /**
     * A balance row, defaulting to the CURRENT LEAVE YEAR.
     *
     * Not the calendar year. With a 1 July start the two disagree from January
     * to June, and defaulting to the calendar year silently read and wrote the
     * wrong row for half of every year.
     *
     * Callers that know which leave date they are acting on should use
     * balanceForDate() instead of relying on this default.
     */
    public function getBalance(int $employeeId, int $leaveTypeId, ?int $year = null): ?LeaveBalance
    {
        $year ??= app(LeaveYearResolver::class)->legacyYearFor();

        return LeaveBalance::where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('year', $year)
            ->first();
    }

    /**
     * The balance row that a given leave date belongs to.
     *
     * Historical and boundary-crossing leave is the reason this exists: a day
     * taken on 20 June 2025 must reach the 2024/25 balance however long ago it
     * was, and whatever today happens to be.
     */
    public function balanceForDate(int $employeeId, int $leaveTypeId, CarbonInterface $date): ?LeaveBalance
    {
        return $this->getBalance(
            $employeeId,
            $leaveTypeId,
            app(LeaveYearResolver::class)->legacyYearFor($date),
        );
    }

    /**
     * Request leave encashment.
     *
     * By default only carried-forward (previous-year) days are eligible.
     * When allow_current_year_encashment is enabled on the leave type, the
     * employee may also encash from their current-year allocated balance.
     * A per-year encashment cap (max_encashable_days) is enforced when set.
     */
    /**
     * What an employee can encash of a leave type right now, in the current
     * leave year — the same LeaveBalanceCalculator figure every leave screen
     * shows, less leave awaiting approval and encashments already in the
     * pipeline (one day can be taken or paid out, never both).
     *
     * @return array{available: float, carry_forward: float, current_year: float, in_pipeline: float, remaining_cap: ?float}
     */
    public function encashable(Employee $employee, LeaveType $leaveType): array
    {
        $none = ['available' => 0.0, 'carry_forward' => 0.0, 'current_year' => 0.0, 'in_pipeline' => 0.0, 'remaining_cap' => null];

        if (! $leaveType->allow_encashment || $leaveType->category === 'comp_off') {
            return $none;
        }

        $year = app(LeaveYearResolver::class)->current();
        $balance = LeaveBalance::where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->where(fn ($q) => $q->where('leave_year_id', $year->id)->orWhere('year', $year->legacyYear()))
            ->first();

        if ($balance === null) {
            return $none;
        }

        $summary = app(LeaveBalanceCalculator::class)->summary($balance);
        $inPipeline = round((float) LeaveEncashment::where('employee_id', $employee->id)
            ->where('leave_type_id', $leaveType->id)
            ->whereIn('status', ['pending', 'pending_finance'])
            ->sum('requested_days'), 2);

        $free = max(0.0, round($summary['available_to_request'] - $inPipeline, 2));
        $carry = max(0.0, min($free, round($summary['carry_forward'] - $summary['encashed'] - $inPipeline, 2)));
        $current = $leaveType->allow_current_year_encashment ? max(0.0, round($free - $carry, 2)) : 0.0;

        $cap = null;
        if ($leaveType->max_encashable_days !== null) {
            $already = (float) LeaveEncashment::where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->whereNotIn('status', ['rejected'])
                ->whereBetween('created_at', [$year->starts_on->copy()->startOfDay(), $year->ends_on->copy()->endOfDay()])
                ->sum('requested_days');
            $cap = max(0.0, (float) $leaveType->max_encashable_days - $already);
        }

        return [
            'available' => round($carry + $current, 2),
            'carry_forward' => $carry,
            'current_year' => $current,
            'in_pipeline' => $inPipeline,
            'remaining_cap' => $cap,
        ];
    }

    public function requestEncashment(Employee $employee, LeaveType $leaveType, float $requestedDays, string $payoutMonth): LeaveEncashment
    {
        // Conexus policy: only CSL is encashable. Comp Off never is, whatever
        // a type's flag says, and MDL is not a balance at all.
        if (! $leaveType->allow_encashment || $leaveType->category === 'comp_off') {
            throw new \DomainException("Leave type '{$leaveType->name}' is not eligible for encashment.");
        }

        if ($requestedDays <= 0) {
            throw new \DomainException('Enter the number of days to encash.');
        }

        $year = app(LeaveYearResolver::class)->current();
        $figures = $this->encashable($employee, $leaveType);
        $encashable = $figures['available'];
        $inPipeline = $figures['in_pipeline'];

        if ($requestedDays > $encashable + 0.001) {
            throw new \DomainException(
                "Insufficient {$leaveType->name} to encash. Available: {$encashable} day(s)"
                .($inPipeline > 0 ? " after {$inPipeline} day(s) already awaiting encashment approval" : '')
                .", requested: {$requestedDays}."
            );
        }

        // Per-leave-year cap (a leave year, not a calendar year).
        if ($leaveType->max_encashable_days !== null) {
            $alreadyEncashed = LeaveEncashment::where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->whereNotIn('status', ['rejected'])
                ->whereBetween('created_at', [$year->starts_on->copy()->startOfDay(), $year->ends_on->copy()->endOfDay()])
                ->sum('requested_days');

            $remainingCap = max(0, $leaveType->max_encashable_days - $alreadyEncashed);

            if ($requestedDays > $remainingCap) {
                throw new \DomainException(
                    "Encashment cap of {$leaveType->max_encashable_days} days per leave year reached. You may encash at most {$remainingCap} more day(s) in {$year->label}."
                );
            }
        }

        return LeaveEncashment::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'requested_days' => $requestedDays,
            // Where the days come from: carried-forward days originated in the
            // previous leave year; anything beyond them is this year's.
            'source_leave_year' => $requestedDays <= $figures['carry_forward'] + 0.001 ? $year->legacyYear() - 1 : $year->legacyYear(),
            'status' => 'pending',
            'payout_month' => $payoutMonth,
        ]);
    }

    /**
     * The final decision on an encashment (D3, 8 Oct 2026): a Director or the
     * HR Admin approves and that is final — pending → approved, CSL debited
     * now. There is no Finance approval stage; Finance processes and verifies
     * the amount when payroll pays it.
     */
    public function approveEncashment(User $reviewer, LeaveEncashment $encashment, string $comment = ''): void
    {
        if ($encashment->status !== 'pending') {
            throw new \DomainException('Only pending encashment requests can be approved at this stage.');
        }

        // Conexus policy: encashment is approved by a Director or the HR
        // Admin (Super Admin included) — not by any leave approver.
        if (! ($reviewer->isSuperAdmin() || $reviewer->isHrAdmin() || $reviewer->role === UserRole::Director)) {
            throw new \DomainException('Leave encashment must be approved by a Director or the HR Admin.');
        }

        app(ApprovalGuard::class)->assertNotSelf($reviewer, $encashment->employee);

        DB::transaction(function () use ($reviewer, $encashment, $comment) {
            $encashment->update([
                'status' => 'approved',
                'reviewer_id' => $reviewer->id,
                'reviewer_comment' => $comment,
                'reviewed_at' => now(),
                // Payroll pays approved encashments by payout month; one approved
                // after its month's run is carried into the next open run (D8).
                'payout_month' => max((string) $encashment->payout_month, now()->format('Y-m')),
            ]);

            $this->debitEncashedDays($encashment, $reviewer, 'Leave encashment approved');
        });

        $encashment->load(['employee.user', 'leaveType']);
        $encashment->employee->user->notify((new LeaveEncashmentNotification($encashment, 'approved'))->forRole('employee'));
    }

    /**
     * HR / manager or finance reject — valid from pending or pending_finance.
     */
    public function rejectEncashment(User $reviewer, LeaveEncashment $encashment, string $reason): void
    {
        if (! in_array($encashment->status, ['pending', 'pending_finance'])) {
            throw new \DomainException('Only pending or pending-finance encashments may be rejected.');
        }

        app(ApprovalGuard::class)->assertNotSelf($reviewer, $encashment->employee);

        $isFinanceStage = $encashment->status === 'pending_finance';

        // Each stage is rejected by whoever may approve it: the Director / HR
        // Admin stage first, Finance only once it has reached Finance.
        if ($isFinanceStage && ! $reviewer->canApproveFinance()) {
            throw new \DomainException('Only Finance can reject an encashment awaiting Finance.');
        }

        if (! $isFinanceStage && ! ($reviewer->isSuperAdmin() || $reviewer->isHrAdmin() || $reviewer->role === UserRole::Director)) {
            throw new \DomainException('Leave encashment must be decided by a Director or the HR Admin at this stage.');
        }

        $encashment->update(array_merge(
            [
                'status' => 'rejected',
                'reviewer_comment' => $reason,
                'reviewed_at' => now(),
            ],
            $isFinanceStage ? [
                'finance_reviewer_id' => $reviewer->id,
                'finance_reviewer_comment' => $reason,
                'finance_reviewed_at' => now(),
            ] : [
                'reviewer_id' => $reviewer->id,
            ]
        ));

        $encashment->load(['employee.user', 'leaveType']);
        $encashment->employee->user->notify((new LeaveEncashmentNotification($encashment, 'rejected'))->forRole('employee'));
    }

    /**
     * Finish an encashment still parked in pending_finance from before D3:
     * pending_finance → approved, CSL debited. New approvals never go there.
     */
    public function financeApproveEncashment(User $reviewer, LeaveEncashment $encashment, string $comment = ''): void
    {
        if ($encashment->status !== 'pending_finance') {
            throw new \DomainException('Only pending-finance encashments can be finance-approved.');
        }

        app(ApprovalGuard::class)->assertNotSelf($reviewer, $encashment->employee);

        DB::transaction(function () use ($reviewer, $encashment, $comment) {
            $encashment->update([
                'status' => 'approved',
                'finance_reviewer_id' => $reviewer->id,
                'finance_reviewer_comment' => $comment,
                'finance_reviewed_at' => now(),
                // Payroll picks approved encashments up by payout month. One
                // signed off after its month's run would never be paid, so it
                // moves to the current month.
                'payout_month' => max((string) $encashment->payout_month, now()->format('Y-m')),
            ]);

            $this->debitEncashedDays($encashment, $reviewer, 'Leave encashment approved by finance');
        });

        $encashment->load(['employee.user', 'leaveType']);
        $encashment->employee->user->notify((new LeaveEncashmentNotification($encashment, 'approved'))->forRole('employee'));
    }

    /**
     * Debit approved encashment days from the balance they were requested
     * from: the leave year the request was made in (carried-forward days live
     * in that year's row even though source_leave_year names the year they
     * originated in), so an approval after 1 July still debits the right row.
     * Idempotent through the ledger key.
     */
    private function debitEncashedDays(LeaveEncashment $encashment, User $actor, string $reason): void
    {
        $year = app(LeaveYearResolver::class)->legacyYearFor($encashment->created_at ?? now());
        $balance = LeaveBalance::where('employee_id', $encashment->employee_id)
            ->where('leave_type_id', $encashment->leave_type_id)
            ->where('year', $year)
            ->first();

        if (! $balance) {
            return;
        }

        if (app(LeaveMovementService::class)->ledgerReady($balance)) {
            $ledger = app(LeaveLedgerService::class);
            $ledger->debit($balance, LeaveLedgerEntry::TYPE_ENCASHMENT, (float) $encashment->requested_days,
                Carbon::today(), "encashment:{$encashment->id}", [
                    'source_type' => 'leave_encashment', 'source_id' => $encashment->id,
                    'reason' => $reason, 'actor' => $actor,
                ]);
            $ledger->rebuild($balance);
        } else {
            $balance->increment('encashed_days', $encashment->requested_days);
        }
    }

    /**
     * Flag absences with no approved leave as Unauthorized Leave — for HR to
     * decide. D10 (8 Oct 2026): the flag is a PENDING request; nothing is
     * treated as unpaid until a person approves it (approve = loss of pay,
     * reject = not an absence). Only an approved row reaches LWP.
     */
    public function autoFlagUnauthorizedAbsences(Carbon $date): int
    {
        $unauthorizedType = LeaveType::where('category', 'unauthorized')->first();

        if (! $unauthorizedType) {
            return 0;
        }

        // Not a working day for anyone: the weekly off (Saturday + Sunday), or
        // a Mandatory December Leave shutdown day (spec §3.3 — no leave consumed).
        $days = app(WorkingDayResolver::class);
        if (! $days->isCompanyWorkingDay($date)) {
            return 0;
        }

        $flagged = 0;
        $employees = Employee::where('status', 'active')->with(['attendances', 'leaveRequests', 'exitRecord'])->get();

        foreach ($employees as $employee) {
            // Only a scheduled working day can be an absence: never before
            // joining, after leaving, or on a holiday on their calendar
            // (spec §3.3: no leave is consumed). Leave is checked below.
            if ($days->classify($employee, $date, withLeave: false) !== WorkingDayResolver::WORKING_DAY) {
                continue;
            }

            $hasAttendance = $employee->attendances()
                ->where('date', $date->toDateString())
                ->whereNotNull('check_in')
                ->exists();

            if ($hasAttendance) {
                continue;
            }

            $hasApprovedLeave = LeaveRequest::where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->where('start_date', '<=', $date->toDateString())
                ->where('end_date', '>=', $date->toDateString())
                ->exists();

            if ($hasApprovedLeave) {
                continue;
            }

            $hasPendingLeave = LeaveRequest::where('employee_id', $employee->id)
                ->whereIn('status', ['pending', 'pending_hr', LeaveRequest::AWAITING_EMPLOYEE])
                ->where('start_date', '<=', $date->toDateString())
                ->where('end_date', '>=', $date->toDateString())
                ->exists();

            if ($hasPendingLeave) {
                continue;
            }

            $alreadyFlagged = LeaveRequest::where('employee_id', $employee->id)
                ->where('leave_type_id', $unauthorizedType->id)
                ->where('start_date', $date->toDateString())
                ->exists();

            if ($alreadyFlagged) {
                continue;
            }

            LeaveRequest::create([
                'employee_id' => $employee->id,
                'leave_type_id' => $unauthorizedType->id,
                'start_date' => $date->toDateString(),
                'end_date' => $date->toDateString(),
                'is_half_day' => false,
                'days' => 1,
                'reason' => 'Auto-flagged: absent without approved leave or regularisation.',
                'requested_leave_status' => 'unpaid',
                'status' => 'pending',
            ]);

            $flagged++;
        }

        return $flagged;
    }

    // ── Private Helpers ───────────────────────────────────────────────────────

    /**
     * Cancel a leave request — employee-initiated, allowed while pending or pending_hr.
     * If already approved and paid, the used_days balance is restored.
     */
    public function cancelRequest(LeaveRequest $leaveRequest, ?string $reason = null, ?User $actor = null, array $meta = []): void
    {
        $leaveRequest = DB::transaction(function () use ($leaveRequest, $reason, $actor, $meta) {
            // Locked and re-read: a second cancel (double click, retry) finds it already cancelled.
            $leaveRequest = LeaveRequest::lockForUpdate()->findOrFail($leaveRequest->id);
            $this->cancelLocked($leaveRequest, $reason, $actor, $meta);

            return $leaveRequest;
        });

        $isOwnAction = $actor === null || (int) $actor->id === (int) $leaveRequest->employee?->user_id;
        $this->notifyCancellation($leaveRequest->fresh(['employee.user', 'employee.manager', 'leaveType']), $isOwnAction);
    }

    private function cancelLocked(LeaveRequest $leaveRequest, ?string $reason, ?User $actor, array $meta): void
    {
        if (! in_array($leaveRequest->status, ['pending', 'pending_hr', LeaveRequest::AWAITING_EMPLOYEE, 'approved'], true)) {
            throw new \DomainException('Only pending or approved leave requests can be cancelled.');
        }

        // An absence flag is HR's to resolve (D10); the employee answers it
        // with a regularisation or a leave request, never by withdrawing it.
        $isOwnAction = $actor === null || (int) $actor->id === (int) $leaveRequest->employee?->user_id;
        if ($isOwnAction && $leaveRequest->leaveType?->category === 'unauthorized') {
            throw new \DomainException('An absence flag is resolved by HR — submit a regularisation or a leave request for that day instead.');
        }

        if ($leaveRequest->status === 'approved' && $this->wasApprovedAsPaid($leaveRequest)) {
            // Returned to the leave year the leave was taken in — cancelling
            // June leave in July must not credit the new year. Only the paid
            // portion was taken; an LWP portion was never drawn.
            app(LeaveMovementService::class)->reverseUsage(
                $leaveRequest,
                $leaveRequest->balanceTypeId(),
                $leaveRequest->paidDays(),
                Carbon::parse($leaveRequest->start_date),
                $reason ? 'Leave cancelled: '.$reason : 'Leave cancelled',
                $actor ?? auth()->user(),
            );
        }

        $oldStatus = $leaveRequest->status;
        $leaveRequest->update(['status' => 'cancelled']);
        LeaveRequestRevision::where('leave_request_id', $leaveRequest->id)->where('status', LeaveRequestRevision::AWAITING)
            ->update(['status' => LeaveRequestRevision::WITHDRAWN, 'responded_by' => ($actor ?? auth()->user())?->id, 'responded_at' => now(), 'response_note' => 'The request was cancelled.']);
        $this->auditDecision($leaveRequest, $oldStatus, 'cancelled', [], $reason, $actor ?? auth()->user(), $meta);
    }

    /** Dates, half day / session or leave type differ from the request as it stands. */
    private function materiallyChanged(LeaveRequest $request, array $data): bool
    {
        return Carbon::parse($data['start_date'])->toDateString() !== $request->start_date->toDateString()
            || Carbon::parse($data['end_date'])->toDateString() !== $request->end_date->toDateString()
            || (int) $data['leave_type_id'] !== (int) $request->leave_type_id
            || (bool) ($data['is_half_day'] ?? false) !== (bool) $request->is_half_day
            || ((bool) $request->is_half_day && array_key_exists('half_day_period', $data) && ($data['half_day_period'] ?: null) !== $request->half_day_period);
    }

    /**
     * Phase 4: a cancellation used to notify nobody. The employee's own
     * cancellation goes to the reporting manager and the HR covering them
     * (for an approved or HR-stage request); anyone else's cancellation goes
     * to the employee.
     */
    private function notifyCancellation(LeaveRequest $leaveRequest, bool $byEmployee): void
    {
        $employee = $leaveRequest->employee;
        if ($employee === null) {
            return;
        }

        if (! $byEmployee) {
            $this->sendLeaveNotice($leaveRequest, new LeaveRequestNotification($leaveRequest), [[$employee->user, 'employee']]);

            return;
        }

        $manager = $employee->manager;
        $this->sendLeaveNotice($leaveRequest, new LeaveRequestNotification($leaveRequest), array_merge(
            $manager !== null && $manager->id !== $employee->user_id ? [[$manager, 'manager']] : [],
            app(NotificationRecipients::class)->hrCovering($employee)
                ->reject(fn (User $hr) => $hr->id === $employee->user_id || ($manager && $hr->id === $manager->id))
                ->map(fn (User $hr) => [$hr, 'hr_admin'])->all(),
        ));
    }

    /**
     * Send a leave notice to the code's own recipients as Admin's rules on
     * Settings → Notifications & Email have them — the stage (application,
     * approved, rejected, cancelled) and the employee's department may add,
     * exclude or replace people. Someone a rule added is told about the
     * request ('recipient'), never addressed as the employee or a decider —
     * as are the people the employee chose when applying (Notify Others).
     *
     * @param  array<int, array{0: ?User, 1: string}>  $defaults  each person and the role they are told as
     */
    private function sendLeaveNotice(LeaveRequest $request, LeaveRequestNotification $notification, array $defaults): void
    {
        $roles = [];
        $people = collect();
        foreach ($defaults as [$user, $role]) {
            if ($user !== null && ! isset($roles[$user->id])) {
                $roles[$user->id] = $role;
                $people->push($user);
            }
        }

        $eventKey = NotificationCatalog::eventKeyFor($notification);
        app(NotificationRecipientPolicy::class)
            ->resolve($eventKey, $people, $request->employee)
            ->merge($this->chosenRecipients($request, $eventKey))
            ->unique('id')
            ->each(fn (User $u) => $u->notify($notification->forRole($roles[$u->id] ?? 'recipient')));
    }

    /**
     * The people the employee chose to tell (Notify Others) — never the
     * employee themself, nor anyone Notifications & Email excludes from
     * this stage. A department rule that switches the stage off or
     * excludes them still holds them back at sending.
     *
     * @return Collection<int, User>
     */
    private function chosenRecipients(LeaveRequest $request, string $eventKey): Collection
    {
        $ids = array_map('intval', (array) $request->notify_user_ids);
        if ($ids === []) {
            return collect();
        }

        $policy = app(NotificationRecipientPolicy::class);
        $employeeUserId = (int) $request->employee?->user_id;

        return User::whereIn('id', $ids)->get()
            ->reject(fn (User $u) => (int) $u->id === $employeeUserId || $policy->excludes($eventKey, $u))
            ->values();
    }

    /**
     * Notify Others ids as stored: existing logins only, never the
     * employee's own, at most ten; null when none.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int>|null
     */
    private function cleanNotifyIds(array $ids, Employee $employee): ?array
    {
        $ids = collect($ids)->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id <= 0 || $id === (int) $employee->user_id)
            ->unique()->take(10)->values()->all();

        if ($ids === []) {
            return null;
        }

        $existing = User::whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_values(array_filter($ids, fn (int $id) => in_array($id, $existing, true)));

        return $ids === [] ? null : $ids;
    }

    /**
     * One categorised audit event per leave decision (approve, reject,
     * forward to HR, cancel, or a change to an already-decided request), with
     * the status and figures before and after and the reviewer's comment as
     * the reason. The generic LeaveRequest observer row stays as the raw
     * field-level record.
     *
     * @param  array<string, mixed>  $before  figures captured before the update, when they could change
     * @param  array<string, mixed>  $meta  extra context, e.g. a supporting document
     */
    private function auditDecision(LeaveRequest $leaveRequest, ?string $oldStatus, string $newStatus, array $before, ?string $comment, ?User $actor, array $meta = []): void
    {
        $decided = in_array($oldStatus, ['approved', 'rejected', 'cancelled'], true);

        $event = match (true) {
            $decided && $newStatus !== 'cancelled' => 'LEAVE_DECISION_CHANGED',
            $newStatus === 'approved' => 'LEAVE_APPROVED',
            $newStatus === 'rejected' => 'LEAVE_REJECTED',
            $newStatus === 'pending_hr' => 'LEAVE_FORWARDED_TO_HR',
            $newStatus === 'cancelled' => 'LEAVE_CANCELLED',
            default => 'LEAVE_STATUS_CHANGED',
        };

        $after = $leaveRequest->only(['leave_type_id', 'start_date', 'end_date', 'days']);
        $after['start_date'] = Carbon::parse($after['start_date'])->toDateString();
        $after['end_date'] = Carbon::parse($after['end_date'])->toDateString();

        app(AuditService::class)->event(
            $event,
            AuditService::LEAVE,
            $leaveRequest,
            old: ['status' => $oldStatus] + $before,
            new: ['status' => $newStatus] + $after + $meta,
            reason: $comment,
            subjectEmployeeId: $leaveRequest->employee_id,
            actor: $actor,
        );
    }

    /**
     * Reviewer must be in scope and not the requester. A still-open request
     * (pending / pending_hr / more_info_requested) may be decided by any
     * in-scope approver; re-opening an already-decided one (approved,
     * rejected, cancelled) is an HR correction and needs employee-management
     * authority.
     *
     * @throws ApprovalNotPermitted
     */
    private function assertCanReview(LeaveRequest $leaveRequest, int $reviewerId): void
    {
        $reviewer = User::find($reviewerId);

        app(ApprovalGuard::class)->assertCanDecide($reviewer, $leaveRequest->employee, 'approve_leave');

        $isOpen = in_array($leaveRequest->status, ['pending', 'pending_hr', 'more_info_requested'], true);

        if (! $isOpen && ! ($reviewer->isSuperAdmin() || $reviewer->canManageEmployees())) {
            throw new \DomainException('This leave request has already been decided and can only be corrected by HR.');
        }
    }

    private function wasApprovedAsPaid(LeaveRequest $leaveRequest): bool
    {
        $effective = $leaveRequest->approved_leave_status
            ?? $leaveRequest->requested_leave_status;

        if ($effective !== null) {
            return $effective === 'paid';
        }

        // Legacy requests without status fields — fall back to leave type default
        return (bool) $leaveRequest->leaveType?->is_paid;
    }

    private function checkOverlapAndDeductBalance(LeaveRequest $leaveRequest, Employee $employee, array $data, float $newDays, bool $enforceBalance = true): void
    {
        $overlap = LeaveRequest::where('employee_id', $employee->id)
            ->where('id', '!=', $leaveRequest->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $data['end_date'])
            ->where('end_date', '>=', $data['start_date'])
            ->first();

        if ($overlap) {
            throw new \DomainException(
                "Cannot approve: employee already has approved leave from {$overlap->start_date->format('d M Y')} to {$overlap->end_date->format('d M Y')}."
            );
        }

        $effectiveStatus = $leaveRequest->approved_leave_status
            ?? $leaveRequest->requested_leave_status
            ?? ($leaveRequest->leaveType?->is_paid ? 'paid' : 'unpaid');

        // A V2 LWP portion is never drawn from the balance.
        $paidDays = round(max(0.0, $newDays - (float) ($leaveRequest->lwp_days ?? 0)), 2);

        if ($effectiveStatus === 'paid' && $paidDays > 0) {
            // Posted to the leave year the leave itself falls in — not today's.
            // A ledger-backed balance records which credit lots it consumed.
            app(LeaveMovementService::class)->recordUsage(
                $leaveRequest,
                $paidDays,
                $leaveRequest->balanceTypeId(),
                Carbon::parse($data['start_date']),
                $enforceBalance,
            );
        }
    }

    private function writePaymentAuditLog(
        LeaveRequest $leaveRequest,
        int $changedById,
        string $fromStatus,
        string $toStatus,
        string $reason,
        string $stage,
    ): void {
        LeavePaymentAuditLog::create([
            'leave_request_id' => $leaveRequest->id,
            'changed_by' => $changedById,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'reason' => $reason,
            'stage' => $stage,
        ]);
    }
}
