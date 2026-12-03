<?php

namespace App\Livewire\TimeOff;

use App\Livewire\Concerns\ChoosesLeaveRecipients;
use App\Models\Employee;
use App\Models\LeaveAttachment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestDay;
use App\Models\LeaveType;
use App\Services\Leave\CombinedLeaveService;
use App\Services\Leave\LeaveCategory;
use App\Services\Leave\LeaveEmailPreview;
use App\Services\Leave\LeavePolicyEngine;
use App\Services\Leave\LeaveYearResolver;
use App\Services\LeaveService;
use App\Services\Security\PeopleScope;
use App\Services\Security\ScopeResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The Leave V2 request drawer: Category → Details → Review → Submitted.
 *
 * Step 1 is the main category: Earned Leave (Paid Leave), Comp Off or Unpaid
 * Leave — and Special Leave only for an employee separately entitled to it.
 * Step 2, for Earned Leave, shows the one Earned Leave balance and asks for
 * the reason (Casual, Sick, Privilege, Personal, Other…). Reasons are labels
 * with their own validation; they never show or hold a balance — every reason
 * draws on the same Earned Leave pool. Then dates, half day, reason text and
 * attachment; step 3 reviews the balance before and after.
 *
 * Combined Leave (when the policy enables it): one request over a date range
 * where each working date is Full/Half Day, Paid/Unpaid, with one reason for
 * the whole request (CombinedLeaveService).
 *
 * Payroll treatment is never chosen here: the policy decides it
 * (LeaveRequestEvaluator), and LeaveService re-checks everything on submit.
 *
 * HR mode (mounted with hrMode on HR pages): HR first picks an employee in
 * their apply-on-behalf scope; every category, balance and rule then comes
 * from THAT employee's policy — never the HR user's own — and the request is
 * filed through LeaveService's on-behalf path (audited, employee notified).
 */
class RequestLeave extends Component
{
    use ChoosesLeaveRecipients, WithFileUploads;

    /** The main categories, in order; Special Leave appears only where separately entitled. */
    public const CATEGORIES = [LeaveCategory::EARNED, LeaveCategory::COMP_OFF, LeaveCategory::UNPAID, LeaveCategory::SPECIAL];

    /** Combined Leave: a request mode, not a leave category (never statutory Special Leave). */
    public const COMBINED = 'combined';

    /** @var array<string, array{type: string, session: ?string}> Combined Leave: date => allocation */
    public array $allocations = [];

    public bool $open = false;

    /** 1 Category, 2 Details, 3 Review, 4 Submitted. */
    public int $step = 1;

    public string $category = '';

    /** The type requested: for Earned Leave, the reason (Sick, Casual…). */
    public ?int $leaveTypeId = null;

    public string $startDate = '';

    public string $endDate = '';

    public bool $isHalfDay = false;

    public string $halfDayPeriod = 'first_half';

    public string $reason = '';

    public string $remarks = '';

    /** @var TemporaryUploadedFile|null */
    public $attachment = null;

    public ?int $submittedId = null;

    /** Set when the leave policy could not be loaded: the drawer shows it instead of spinning. */
    public ?string $loadError = null;

    /** The longest range one request may cover (also bounds every day-by-day evaluation). */
    public const MAX_RANGE_DAYS = 366;

    public const LOAD_ERROR = "We couldn't load your current leave policy. Please contact HR.";

    /** HR requesting for an employee (opened with 'open-request-leave-for'). */
    #[Locked]
    public bool $hrMode = false;

    /** HR mode: the employee the request is for; checked against scope on every use. */
    #[Locked]
    public ?int $forEmployeeId = null;

    public string $employeeSearch = '';

    public function mount(bool $hrMode = false): void
    {
        $this->hrMode = $hrMode;
    }

    #[On('open-request-leave')]
    public function openDrawer(?int $leaveTypeId = null, ?string $date = null, ?string $endDate = null): void
    {
        abort_unless(LeavePolicyEngine::enabled(), 404);

        // An HR drawer only answers 'open-request-leave-for'.
        if ($this->hrMode) {
            return;
        }

        $this->resetForm();
        $this->open = true;

        if ($date !== null && $this->validDate($date)) {
            $this->startDate = $this->endDate = Carbon::parse($date)->toDateString();
            if ($endDate !== null && $this->validDate($endDate) && $endDate >= $this->startDate && ! $this->tooLong($this->startDate, $endDate)) {
                $this->endDate = Carbon::parse($endDate)->toDateString();
            }
        }

        // Loads the policy now, so a failure shows its message rather than an empty drawer.
        $choices = $this->choices;

        if ($leaveTypeId && $this->loadError === null) {
            foreach ($choices as $category => $choice) {
                $isPool = ($choice['balance_type_id'] ?? null) === $leaveTypeId;
                if ($isPool || collect($choice['types'])->contains('id', $leaveTypeId)) {
                    // "Request" on the Earned Leave balance opens it with the reason still to pick.
                    $this->chooseCategory($category);
                    $this->leaveTypeId = $isPool ? $this->leaveTypeId : $leaveTypeId;
                    $this->step = 2;
                    break;
                }
            }
        }
    }

    /** HR mode: open for an employee (or to pick one first). */
    #[On('open-request-leave-for')]
    public function openForEmployee(?int $employeeId = null): void
    {
        abort_unless(LeavePolicyEngine::enabled(), 404);

        if (! $this->hrMode) {
            return;
        }
        abort_unless(Auth::user()->hasPermission('apply_leave_on_behalf'), 403);

        $this->resetForm();
        $this->forEmployeeId = null;
        $this->employeeSearch = '';
        $this->open = true;

        if ($employeeId) {
            $this->chooseEmployee($employeeId);
        }
    }

    /** HR mode: everything after this is that employee's policy, balances and rules. */
    public function chooseEmployee(int $employeeId): void
    {
        $employee = Employee::find($employeeId);
        abort_unless($this->hrMode && $employee && $this->mayRequestFor($employee), 403);

        $this->resetForm();
        $this->forEmployeeId = $employee->id;
        unset($this->subject);
    }

    public function changeEmployee(): void
    {
        $this->resetForm();
        $this->forEmployeeId = null;
        unset($this->subject);
    }

    public function close(): void
    {
        $this->open = false;
        $this->resetForm();
        if ($this->hrMode) {
            $this->forEmployeeId = null;
            $this->employeeSearch = '';
        }
    }

    public function chooseCategory(string $category): void
    {
        if (! in_array($category, [...self::CATEGORIES, self::COMBINED], true)) {
            return;
        }

        $this->category = $category;
        $types = collect($this->choices[$category]['types'] ?? []);
        // One type (usually Comp Off and Unpaid): nothing to pick.
        $this->leaveTypeId = $types->count() === 1 ? $types->first()['id'] : null;
        $this->resetErrorBag();
        $this->syncAllocations();
    }

    public function updatedLeaveTypeId(): void
    {
        $this->resetErrorBag();
        if (! ($this->evaluation['allow_half_day'] ?? true)) {
            $this->isHalfDay = false;
        }
    }

    public function updatedStartDate(): void
    {
        if ($this->endDate === '' || ($this->startDate !== '' && $this->endDate < $this->startDate) || $this->isHalfDay) {
            $this->endDate = $this->startDate;
        }
        $this->syncAllocations();
    }

    public function updatedEndDate(): void
    {
        $this->syncAllocations();
    }

    /**
     * Combined Leave: one allocation per chargeable date of the range — a
     * new date starts as a full paid day; a date already set keeps its choice.
     */
    public function syncAllocations(): void
    {
        $employee = $this->subject;
        if ($this->category !== self::COMBINED || ! $employee || ! $this->validDate($this->startDate) || ! $this->validDate($this->endDate) || $this->endDate < $this->startDate) {
            return;
        }

        $service = app(CombinedLeaveService::class);
        $start = Carbon::parse($this->startDate);
        $end = Carbon::parse($this->endDate);
        if ($this->tooLong($this->startDate, $this->endDate)) {
            return;
        }
        $defaults = $service->defaultAllocations($service->dates($employee, $start, $end, $service->rulesFor($employee, $start)['rules']));
        $this->allocations = array_intersect_key($this->allocations, $defaults) + $defaults;
        ksort($this->allocations);
        unset($this->combinedEvaluation);
    }

    /** Combined Leave: a half day starts on the first half; a full day has no session. */
    public function updatedAllocations(mixed $value, ?string $key = null): void
    {
        // The whole map replaced at once: sessions come with it.
        if ($key === null || ! str_ends_with($key, '.type')) {
            return;
        }

        $date = substr($key, 0, -strlen('.type'));
        $this->allocations[$date]['session'] = LeaveRequestDay::isHalf((string) $value)
            ? ($this->allocations[$date]['session'] ?? null) ?: 'first_half'
            : null;
    }

    /** Combined Leave: apply the proposed paid → unpaid conversion (the employee reviews it before submitting). */
    public function applySuggestion(): void
    {
        $suggestion = $this->combinedEvaluation['suggestion'] ?? null;
        if (is_array($suggestion)) {
            $this->allocations = $suggestion;
            unset($this->combinedEvaluation);
            $this->resetErrorBag();
        }
    }

    public function updatedIsHalfDay(bool $value): void
    {
        if ($value) {
            $this->endDate = $this->startDate;
        }
    }

    public function next(): void
    {
        $this->resetErrorBag();

        if ($this->step === 1) {
            if ($this->category === '') {
                $this->addError('category', 'Choose a leave category.');

                return;
            }
            $this->step = 2;

            return;
        }

        if ($this->step === 2) {
            if ($this->selected === null) {
                $this->addError('leaveTypeId', in_array($this->category, [LeaveCategory::EARNED, self::COMBINED], true) ? 'Choose a reason for your leave.' : 'Choose a leave type.');

                return;
            }
            $this->validate($this->detailRules(), [], $this->detailNames());

            if ($this->tooLong($this->startDate, $this->endDate)) {
                $this->addError('endDate', 'One request can cover at most a year. Split longer leave into separate requests.');

                return;
            }

            if ($this->category === self::COMBINED) {
                $combined = $this->combinedEvaluation;
                if ($combined === null || $combined['blocked']) {
                    $this->addError('request', $combined['errors'][0] ?? 'Choose the dates for your request.');

                    return;
                }
                if ($combined['attachment_required'] && ! $this->attachment) {
                    $this->addError('attachment', 'An attachment is required for this request.');

                    return;
                }
                $this->step = 3;

                return;
            }

            $evaluation = $this->evaluation;

            if ($evaluation === null) {
                $this->addError('leaveTypeId', 'Choose a leave type.');

                return;
            }

            if ($evaluation['blocked']) {
                $this->addError('request', $evaluation['errors'][0]);

                return;
            }

            if ($evaluation['attachment_required'] && ! $this->attachment) {
                $this->addError('attachment', 'An attachment is required for this request.');

                return;
            }

            $this->step = 3;
        }
    }

    public function back(): void
    {
        $this->resetErrorBag();
        $this->step = max(1, $this->step - 1);
    }

    public function editStep(int $step): void
    {
        $this->step = max(1, min(2, $step));
    }

    public function removeAttachment(): void
    {
        $this->attachment = null;
    }

    public function submit(LeaveService $service): void
    {
        $this->resetErrorBag();
        $this->validate($this->detailRules(), [], $this->detailNames());

        $employee = $this->subject;
        $type = $this->leaveTypeId ? LeaveType::find($this->leaveTypeId) : null;

        if (! $employee || ! $type) {
            $this->addError('request', $this->hrMode ? 'Choose the employee and leave type again.' : 'Your employee profile or the leave type could not be found. Contact HR.');

            return;
        }

        $attachments = $this->attachment ? [LeaveAttachment::storeUpload($this->attachment)] : [];

        try {
            $request = $this->hrMode ? $this->submitForEmployee($service, $employee, $type, $attachments) : ($this->category === self::COMBINED
                ? $service->submitCombinedRequest($employee, $type, $this->startDate, $this->endDate, $this->allocations, $this->reason, $attachments, notifyUserIds: $this->chosenRecipientIds())
                : $service->submitRequest(
                    $employee, $type, $this->startDate, $this->endDate, $this->reason,
                    $this->isHalfDay, $this->isHalfDay ? $this->halfDayPeriod : null,
                    // Ignored under the V2 engine: the policy decides payroll treatment.
                    'paid', null, $this->remarks ?: null, $attachments,
                    notifyUserIds: $this->chosenRecipientIds(),
                ));
        } catch (AuthorizationException $e) {
            $this->addError('request', $e->getMessage());

            return;
        } catch (\DomainException $e) {
            $this->addError('request', $e->getMessage());
            $this->step = 3;

            return;
        } catch (\Throwable $e) {
            Log::error('Leave V2 request submission failed.', ['employee_id' => $employee->id, 'message' => $e->getMessage()]);
            $this->addError('request', 'Unable to submit the leave request right now. Please try again.');

            return;
        }

        $this->submittedId = $request->id;
        $this->step = 4;
        $this->dispatch('leave-request-submitted', id: $request->id);
    }

    /**
     * HR mode: the same request, filed on the employee's behalf (audited and
     * notified by LeaveService). Remarks become HR's internal note.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    private function submitForEmployee(LeaveService $service, Employee $employee, LeaveType $type, array $attachments): LeaveRequest
    {
        abort_unless($this->mayRequestFor($employee), 403);
        $hr = Auth::user();

        return $this->category === self::COMBINED
            ? $service->applyCombinedOnBehalf($hr, $employee, $type, $this->startDate, $this->endDate, $this->allocations, $this->reason, $this->remarks ?: null, true, $attachments)
            : $service->applyOnBehalf($hr, $employee, $type, $this->startDate, $this->endDate, $this->reason,
                $this->isHalfDay, $this->isHalfDay ? $this->halfDayPeriod : null, 'paid', $this->remarks ?: null, true, $attachments);
    }

    /** HR mode: apply-on-behalf permission, the employee in that scope, and never oneself. */
    private function mayRequestFor(Employee $employee): bool
    {
        $user = Auth::user();

        return $user->hasPermission('apply_leave_on_behalf')
            && $user->employee?->id !== $employee->id
            && app(ScopeResolver::class)->covers($user, 'apply_leave_on_behalf', $employee);
    }

    /** Notify Others never offers the employee the request is for. */
    protected function recipientEmployeeUserId(): ?int
    {
        return $this->subject?->user_id;
    }

    /** Who the request is for: the signed-in employee, or (HR mode) the employee HR chose. */
    #[Computed]
    public function subject(): ?Employee
    {
        if (! $this->hrMode) {
            return Auth::user()->employee;
        }

        $employee = $this->forEmployeeId ? Employee::with(['user', 'department'])->find($this->forEmployeeId) : null;

        return $employee && $this->mayRequestFor($employee) ? $employee : null;
    }

    /**
     * HR mode: working employees in the apply-on-behalf scope, by name or code.
     *
     * @return Collection<int, Employee>
     */
    #[Computed]
    public function employeeOptions(): Collection
    {
        $user = Auth::user();
        if (! $this->hrMode || ! $user->hasPermission('apply_leave_on_behalf')) {
            return collect();
        }

        $ids = app(ScopeResolver::class)->employeeIds($user, 'apply_leave_on_behalf', false);
        $term = trim($this->employeeSearch);

        return Employee::query()
            ->with(['user', 'department'])
            ->whereIn('status', PeopleScope::WORKING_STATUSES)
            ->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->when($user->employee, fn ($q) => $q->whereKeyNot($user->employee->id))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('employee_id', 'like', "%{$term}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$term}%"))))
            ->orderBy('employee_id')
            ->limit(20)
            ->get();
    }

    public function viewMyRequests(): void
    {
        $this->close();
        $this->dispatch('show-pending-upcoming');
    }

    /**
     * The main categories. Earned Leave carries its one balance and the
     * reasons the policy allows (labels — no balance beside them); Special
     * Leave and Comp Off list their own-balance types; Unpaid needs none.
     *
     * @return array<string, array{label: string, description: string, available: ?float, balance_type_id: ?int, balance: ?array<string, mixed>, types: array<int, array<string, mixed>>}>
     */
    #[Computed]
    public function choices(): array
    {
        $employee = $this->subject;
        if (! $employee) {
            return [];
        }

        try {
            return $this->loadChoices($employee);
        } catch (\Throwable $e) {
            // Logged with its context; the employee sees a plain message, never a spinner or a raw error.
            Log::error('Request Leave: the leave policy could not be loaded.', [
                'user_id' => Auth::id(),
                'hr_mode' => $this->hrMode,
                'employee_id' => $employee->id,
                'start_date' => $this->startDate ?: null,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            $this->loadError = self::LOAD_ERROR;

            return [];
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadChoices(Employee $employee): array
    {
        // Only a plausible date picks the year: the resolver creates years on demand.
        $year = app(LeaveYearResolver::class)->forDate($this->validDate($this->startDate) ? Carbon::parse($this->startDate) : Carbon::today());
        $balances = app(LeavePolicyEngine::class)->balances($employee, $year);
        $state = fn (array $row) => match (true) {
            $row['unlimited'] => 'unlimited',
            $row['available'] > 0 => 'available',
            default => 'not_available',
        };

        $choices = [];
        foreach (self::CATEGORIES as $category) {
            [$types, $balance] = match ($category) {
                LeaveCategory::EARNED => [
                    $balances['earned'] ? array_map(fn ($r) => $r + ['state' => 'reason'], $balances['reasons']) : [],
                    $balances['earned'],
                ],
                LeaveCategory::UNPAID => [array_map(fn ($r) => $r + ['state' => 'no_balance', 'description' => null], $balances['unpaid']['types']), null],
                // Special Leave / Comp Off types still offered for new requests.
                default => [array_values(array_map(fn ($r) => $r + ['state' => $state($r)], array_filter($balances[$category]['subtypes'], fn ($r) => $r['requestable']))), null],
            };

            if ($types === []) {
                continue;
            }

            $choices[$category] = [
                'label' => LeaveCategory::label($category),
                'description' => LeaveCategory::DESCRIPTIONS[$category],
                'available' => match ($category) {
                    LeaveCategory::UNPAID => null,
                    LeaveCategory::EARNED => $balance['unlimited'] ? null : $balance['available'],
                    default => $balances[$category]['available'],
                },
                'balance_type_id' => $balance['id'] ?? null,
                'balance' => $balance,
                'types' => $types,
            ];
        }

        // Combined Leave: offered when the policy enables it, with every reason it allows.
        $combined = app(CombinedLeaveService::class);
        if ($combined->rulesFor($employee, Carbon::today())['enabled'] && ($reasons = $combined->reasons($employee, $year)) !== []) {
            $choices[self::COMBINED] = [
                'label' => 'Combined Leave',
                'description' => 'One request: choose full or half day, paid or unpaid, for each date.',
                'available' => $balances['earned'] && ! $balances['earned']['unlimited'] ? $balances['earned']['available'] : null,
                'balance_type_id' => null,
                'balance' => $balances['earned'],
                'types' => array_map(fn ($r) => $r + ['state' => 'reason'], $reasons),
            ];
        }

        return $choices;
    }

    /** Combined Leave: totals, balance and checks for the current allocation; null until a reason and dates are chosen. */
    #[Computed]
    public function combinedEvaluation(): ?array
    {
        $employee = $this->subject;
        $type = $this->leaveTypeId ? LeaveType::find($this->leaveTypeId) : null;

        if ($this->category !== self::COMBINED || ! $employee || ! $type || ! $this->validDate($this->startDate) || ! $this->validDate($this->endDate)
            || $this->endDate < $this->startDate || $this->tooLong($this->startDate, $this->endDate)) {
            return null;
        }

        return app(CombinedLeaveService::class)->evaluate($employee, $type, Carbon::parse($this->startDate), Carbon::parse($this->endDate), $this->allocations);
    }

    /** The selected type: an Earned Leave reason (no balance of its own), or a type with its own balance. */
    #[Computed]
    public function selected(): ?array
    {
        return collect($this->choices[$this->category]['types'] ?? [])->firstWhere('id', $this->leaveTypeId);
    }

    /** What the request would do; null until a type and a start date are chosen. */
    #[Computed]
    public function evaluation(): ?array
    {
        $employee = $this->subject;
        $type = $this->leaveTypeId ? LeaveType::find($this->leaveTypeId) : null;

        if (! $employee || ! $type || ! $this->validDate($this->startDate) || $this->category === self::COMBINED) {
            return null;
        }

        $end = $this->validDate($this->endDate) ? $this->endDate : $this->startDate;
        if ($end < $this->startDate || $this->tooLong($this->startDate, $end)) {
            return null;
        }

        return app(LeavePolicyEngine::class)->evaluate($employee, $type, Carbon::parse($this->startDate), Carbon::parse($end), $this->isHalfDay);
    }

    /**
     * Review step: the email this request will send, exactly as it will read,
     * and who gets it. Null when HR files it for someone, or if it cannot be
     * built — a preview never stands in the way of submitting.
     *
     * @return array{subject: string, html: string, to: array<int, string>, note: ?string}|null
     */
    #[Computed]
    public function emailPreview(): ?array
    {
        $employee = $this->subject;
        $type = $this->leaveTypeId ? LeaveType::find($this->leaveTypeId) : null;
        if ($this->step !== 3 || $this->hrMode || ! $employee || ! $type) {
            return null;
        }

        try {
            $service = app(LeaveService::class);
            $draft = $this->category === self::COMBINED
                ? $service->draftCombinedRequest($employee, $type, $this->startDate, $this->endDate, $this->allocations, $this->reason, $this->chosenRecipientIds())
                : $service->draftRequest($employee, $type, $this->startDate, $this->endDate, $this->reason,
                    $this->isHalfDay, $this->isHalfDay ? $this->halfDayPeriod : null, notifyUserIds: $this->chosenRecipientIds());

            return app(LeaveEmailPreview::class)->application($draft);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    #[Computed]
    public function submitted(): ?LeaveRequest
    {
        return $this->submittedId
            ? LeaveRequest::with('leaveType')->where('employee_id', $this->subject?->id)->find($this->submittedId)
            : null;
    }

    public function render()
    {
        // Built here, before the view: while a Livewire view renders, Livewire
        // marks every Blade condition, which breaks the email's Markdown.
        return view('livewire.time-off.request-leave', ['emailPreview' => $this->open ? $this->emailPreview : null]);
    }

    /** @return array<string, mixed> */
    private function detailRules(): array
    {
        return [
            'leaveTypeId' => ['required', 'integer', 'exists:leave_types,id'],
            'startDate' => ['required', 'date'],
            'endDate' => ['required', 'date', 'after_or_equal:startDate'],
            'halfDayPeriod' => ['required_if:isHalfDay,true', 'in:first_half,second_half'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ];
    }

    /** @return array<string, string> */
    private function detailNames(): array
    {
        return [
            'leaveTypeId' => 'leave type', 'startDate' => 'start date', 'endDate' => 'end date',
            'halfDayPeriod' => 'half', 'reason' => 'reason', 'remarks' => 'remarks', 'attachment' => 'attachment',
        ];
    }

    /**
     * A real calendar date in a plausible year. While a year is being typed a
     * date input sends values such as 0002-10-21; evaluating those would walk
     * two thousand years day by day.
     */
    private function validDate(string $value): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) && (int) $m[1] >= 2000 && (int) $m[1] <= 2100;
    }

    private function tooLong(string $start, string $end): bool
    {
        return Carbon::parse($start)->diffInDays(Carbon::parse($end)) > self::MAX_RANGE_DAYS;
    }

    private function resetForm(): void
    {
        $this->reset(['step', 'category', 'leaveTypeId', 'startDate', 'endDate', 'isHalfDay', 'halfDayPeriod', 'reason', 'remarks', 'attachment', 'submittedId', 'allocations', 'loadError', 'notifyUserIds', 'recipientSearch']);
        $this->resetErrorBag();
        unset($this->choices, $this->selected, $this->evaluation, $this->combinedEvaluation, $this->submitted);
    }
}
