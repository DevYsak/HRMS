<?php

namespace App\Livewire\TimeOff;

use App\Livewire\Concerns\ChoosesLeaveRecipients;
use App\Models\AuditLog;
use App\Models\DecemberMandatoryDay;
use App\Models\Employee;
use App\Models\HolidayPaySetting;
use App\Models\HolidayWorkRequest;
use App\Models\LeaveAttachment;
use App\Models\LeaveEncashment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestRevision;
use App\Models\LeaveType;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WfhRequest;
use App\Notifications\LeaveEncashmentNotification;
use App\Services\AiAssistant;
use App\Services\Attendance\HolidayResolver;
use App\Services\Attendance\WorkingDayResolver;
use App\Services\HolidayWorkService;
use App\Services\Leave\EmployeeLeaveOverviewService;
use App\Services\Leave\LeaveAssistantService;
use App\Services\Leave\LeaveBalanceCalculator;
use App\Services\Leave\LeaveCancellationService;
use App\Services\Leave\LeaveEmailPreview;
use App\Services\Leave\LeavePolicyEngine;
use App\Services\Leave\LeaveRequestAccess;
use App\Services\Leave\LeaveRequestRevisionService;
use App\Services\Leave\LeaveYearResolver;
use App\Services\LeaveService;
use App\Services\Notifications\NotificationRecipients;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class MyTimeOff extends Component
{
    use ChoosesLeaveRecipients;
    use WithFileUploads;
    use WithPagination;

    // ---- Leave Request ----
    public bool $showRequestModal = false;

    public string $leave_type_id = '';

    public string $start_date = '';

    public string $end_date = '';

    // Holiday-work request ("Request to Work on Holiday")
    public bool $showHolidayWork = false;

    public string $hw_date = '';

    public string $hw_reason = '';

    public string $hw_location = 'office';

    public float $hw_hours = 8;

    public string $hw_project = '';

    public string $hw_comments = '';

    public string $hw_pay_type = 'overtime';

    public bool $is_half_day = false;

    public string $half_day_period = '';

    public string $requested_leave_status = 'paid';

    /** Leave Planner widget (independent of the Apply modal). */
    public ?string $planner_start = null;

    public ?string $planner_end = null;

    public string $reason = '';

    public string $employee_remarks = '';

    /** The email preview under the form is open. */
    public bool $showEmailPreview = false;

    /** Single supporting document (max 5 MB), previewed before submit. */
    public $attachment = null;

    // ---- Conversation thread (message/attachment back-and-forth with the reviewer) ----
    public ?int $conversationId = null;

    public string $conversation_body = '';

    public $conversation_attachment = null;

    // ---- Filters ----
    public string $filterStatus = '';

    public string $filterTypeId = '';

    public string $filterYear = '';

    public string $search = '';

    public string $sortField = 'created_at';

    public string $sortDirection = 'desc';

    // ---- Calendar ----
    public string $calendarMonth = '';

    // ---- Leave Encashment ----
    public bool $showEncashModal = false;

    public string $encash_leave_type_id = '';

    public float $encash_days = 0;

    public function mount(): void
    {
        $this->filterYear = (string) app(LeaveYearResolver::class)->legacyYearFor();
        $this->calendarMonth = now()->format('Y-m');

        // "Apply Leave" elsewhere (the dashboard) links here with ?request=1.
        if (request()->boolean('request')) {
            $this->openRequestModal();
        }
    }

    /**
     * HR "viewing as" this employee manages a request on the HR page, never
     * on the employee's own Leave History: the link ends the view (back as
     * HR) and lands on that request. Null outside an HR view or out of reach.
     *
     * @return \Closure(LeaveRequest): ?string|null
     */
    private function manageAsHr(): ?\Closure
    {
        $hrId = session(AuditLog::IMPERSONATOR_SESSION_KEY);
        $hr = $hrId ? User::find($hrId) : null;
        $access = app(LeaveRequestAccess::class);

        if (! $hr || ! $access->canBrowse($hr)) {
            return null;
        }

        $ids = $access->employeeIds($hr);

        return fn (LeaveRequest $request) => $ids === null || in_array((int) $request->employee_id, $ids, true)
            ? route('impersonate.stop', ['to' => route('time-off.leave-requests.show', $request, false)])
            : null;
    }

    /**
     * Leave V2's drawer serves an employee whose policy has an Earned Leave
     * balance — the same rule that shows the V2 page. Anyone else keeps the
     * existing form, so the drawer never opens empty.
     */
    private function usesV2Drawer(): bool
    {
        $employee = Auth::user()?->employee;
        if (! LeavePolicyEngine::enabled() || ! $employee) {
            return false;
        }

        $year = app(LeaveYearResolver::class)->forDate(Carbon::today());

        return app(LeavePolicyEngine::class)->balances($employee, $year)['earned'] !== null;
    }

    public function updatingFilterStatus(): void
    {
        $this->resetPage();
    }

    public function updatingFilterTypeId(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function sortBy(string $field): void
    {
        if ($this->sortField === $field) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortField = $field;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function previousCalendarMonth(): void
    {
        // '!Y-m' resets the unspecified day to the 1st. Without the '!',
        // createFromFormat fills it from today, so on the 31st this parses as
        // e.g. 31 September, overflows to 1 October, and skips a month.
        $this->calendarMonth = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $this->calendarMonth)->subMonth()->format('Y-m');
    }

    public function nextCalendarMonth(): void
    {
        $this->calendarMonth = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $this->calendarMonth)->addMonth()->format('Y-m');
    }

    public function goToCurrentCalendarMonth(): void
    {
        $this->calendarMonth = now()->format('Y-m');
    }

    /** When the half-day toggle is turned off, clear the period selection. */
    public function updatedIsHalfDay(bool $value): void
    {
        if (! $value) {
            $this->half_day_period = '';
        }
    }

    /** When leave type changes, default to paid if allowed, else unpaid. */
    public function updatedLeaveTypeId(string $value): void
    {
        $type = LeaveType::find($value);
        if ($type) {
            if ($type->allow_paid_request) {
                $this->requested_leave_status = 'paid';
            } elseif ($type->allow_unpaid_request) {
                $this->requested_leave_status = 'unpaid';
            }
        }
    }

    protected function rules(): array
    {
        return [
            'leave_type_id' => 'required|exists:leave_types,id',
            // Past dates are allowed (a backdated request), back to the start of
            // the current leave year and never before the employee joined.
            'start_date' => 'required|date|after_or_equal:'.$this->earliestLeaveDate(),
            'end_date' => 'required|date|after_or_equal:start_date',
            'is_half_day' => 'boolean',
            'half_day_period' => 'required_if:is_half_day,true|nullable|in:first_half,second_half',
            'requested_leave_status' => 'required|in:paid,unpaid',
            'reason' => 'required|min:5',
            'employee_remarks' => 'nullable|string|max:1000',
            // The uploaded Livewire file itself — never a filename the browser shows.
            'attachment' => [Rule::requiredIf(fn () => (bool) $this->chosenLeaveType()?->attachment_required), 'nullable', 'file', 'max:'.self::ATTACHMENT_MAX_KB, 'mimes:'.implode(',', self::ATTACHMENT_TYPES)],
        ];
    }

    /** @return array<string, string> */
    protected function messages(): array
    {
        return [
            'end_date.after_or_equal' => 'The end date must be on or after the start date.',
            'start_date.after_or_equal' => 'Leave can start no earlier than '.Carbon::parse($this->earliestLeaveDate())->format('d M Y').' (the start of this leave year, or your joining date).',
            'attachment.required' => 'An attachment is required for '.($this->chosenLeaveType()?->name ?? 'this leave type').'.',
            'attachment.file' => 'The attachment could not be uploaded. Please choose the file again.',
            'attachment.uploaded' => 'The attachment could not be uploaded. Please choose the file again.',
            'attachment.mimes' => 'Please upload a PDF, JPG, JPEG or PNG.',
            'attachment.max' => 'Attachment must be '.intdiv(self::ATTACHMENT_MAX_KB, 1024).' MB or smaller.',
        ];
    }

    /** Supporting documents: up to 5 MB, PDF or image (WEBP is still accepted). */
    public const ATTACHMENT_MAX_KB = 5120;

    public const ATTACHMENT_TYPES = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    /** The earliest day a request may start: this leave year's first day, or the joining date if later. */
    public function earliestLeaveDate(): string
    {
        $start = app(LeaveYearResolver::class)->current()->starts_on;
        $joined = Auth::user()?->employee?->joining_date;

        return ($joined && Carbon::parse($joined)->gt($start) ? Carbon::parse($joined) : Carbon::parse($start))->toDateString();
    }

    private function chosenLeaveType(): ?LeaveType
    {
        return $this->leave_type_id ? LeaveType::find($this->leave_type_id) : null;
    }

    /**
     * Check the file as soon as it has uploaded, so a wrong type or size is
     * said at once and an earlier "attachment is required" clears.
     */
    public function updatedAttachment(): void
    {
        $this->resetErrorBag('attachment');
        $this->validateOnly('attachment');
    }

    /** The employee removes the chosen file (it is never kept otherwise). */
    public function removeAttachment(): void
    {
        $this->reset('attachment');
        $this->resetErrorBag('attachment');
    }

    /**
     * The encashment form's own rules. Kept out of rules() so a leave
     * application is never blocked by an encashment field (they used to switch
     * to required whenever the encash flag was left on).
     *
     * @return array<string, string>
     */
    private function encashmentRules(): array
    {
        return [
            'encash_leave_type_id' => 'required|exists:leave_types,id',
            'encash_days' => 'required|numeric|min:0.5',
        ];
    }

    // ================================================================
    // Leave Request Actions
    // ================================================================

    public function openRequestModal(): void
    {
        // Leave V2: the policy-driven drawer replaces this form.
        if ($this->usesV2Drawer()) {
            $this->dispatch('open-request-leave');

            return;
        }

        $this->reset([
            'leave_type_id', 'start_date', 'end_date', 'is_half_day',
            'half_day_period', 'requested_leave_status', 'reason',
            'employee_remarks', 'attachment', 'notifyUserIds', 'recipientSearch', 'showEmailPreview',
        ]);
        $this->resetErrorBag();
        $this->resetValidation();
        $this->requested_leave_status = 'paid';
        $this->showRequestModal = true;
    }

    /** "Apply Leave" on a balance card (MyLeaveBalances): open the form for that type. */
    #[On('apply-leave')]
    public function applyForType(int $leaveTypeId): void
    {
        if ($this->usesV2Drawer()) {
            $this->dispatch('open-request-leave', leaveTypeId: $leaveTypeId);

            return;
        }

        $this->openRequestModal();
        $this->leave_type_id = (string) $leaveTypeId;
    }

    /**
     * Carry the Leave Planner's dates into the Apply modal and open it.
     * Reuses the same fields/validation/calculation as a normal apply.
     */
    public function applyFromPlanner(): void
    {
        if ($this->usesV2Drawer()) {
            $this->dispatch('open-request-leave', date: $this->planner_start, endDate: $this->planner_end);

            return;
        }

        $this->reset([
            'leave_type_id', 'is_half_day', 'half_day_period',
            'requested_leave_status', 'reason', 'employee_remarks', 'attachment', 'notifyUserIds', 'recipientSearch',
        ]);
        $this->requested_leave_status = 'paid';
        $this->start_date = $this->planner_start;
        $this->end_date = $this->planner_end;
        $this->resetErrorBag();
        $this->resetValidation();
        $this->showRequestModal = true;
    }

    /**
     * Apply leave straight from a calendar day: opens the Apply modal with the
     * clicked date pre-filled as a single-day request (same fields/validation).
     */
    public function applyOnDate(string $date): void
    {
        if ($this->usesV2Drawer()) {
            $this->dispatch('open-request-leave', date: $date);

            return;
        }

        $this->reset([
            'leave_type_id', 'is_half_day', 'half_day_period',
            'requested_leave_status', 'reason', 'employee_remarks', 'attachment', 'notifyUserIds', 'recipientSearch',
        ]);
        $this->requested_leave_status = 'paid';
        $this->start_date = $date;
        $this->end_date = $date;
        $this->resetErrorBag();
        $this->resetValidation();
        $this->showRequestModal = true;
    }

    public function closeRequestModal(): void
    {
        $this->showRequestModal = false;
        $this->assistantAiText = null;
        $this->resetErrorBag();
        $this->resetValidation();
    }

    // ── Holiday Work ("Request to Work on Holiday") ──────────────────────────
    public function openHolidayWork(?string $date = null): void
    {
        $this->reset(['hw_date', 'hw_reason', 'hw_location', 'hw_hours', 'hw_project', 'hw_comments', 'hw_pay_type']);
        $this->hw_location = 'office';
        $this->hw_hours = 8;
        $this->hw_pay_type = HolidayPaySetting::current()->default_pay_type;
        $this->hw_date = $date ?? '';
        $this->resetValidation();
        $this->showHolidayWork = true;
    }

    public function submitHolidayWork(HolidayWorkService $service): void
    {
        $this->validate([
            'hw_date' => 'required|date',
            'hw_reason' => 'required|string|min:5',
            'hw_location' => 'required|in:office,wfh,client_site',
            'hw_hours' => 'required|numeric|min:0.5|max:24',
            'hw_pay_type' => 'required|in:overtime,comp_off,double_pay,extra_leave,half_day',
        ]);

        $employee = Auth::user()->employee;
        if (! $employee) {
            \Flux::toast('You do not have an active employee profile. Contact HR.', variant: 'danger');

            return;
        }

        try {
            $service->submit($employee, [
                'work_date' => $this->hw_date,
                'reason' => $this->hw_reason,
                'work_location' => $this->hw_location,
                'expected_hours' => $this->hw_hours,
                'project' => $this->hw_project ?: null,
                'comments' => $this->hw_comments ?: null,
                'pay_type' => $this->hw_pay_type,
            ]);
        } catch (\DomainException $e) {
            $this->addError('hw_date', $e->getMessage());

            return;
        }

        $this->showHolidayWork = false;
        \Flux::toast('Holiday-work request sent to your manager & HR for approval.', variant: 'success');
    }

    public function submitRequest(): void
    {
        $this->validate();

        $employee = Auth::user()->employee;

        if (! $employee) {
            \Flux::toast('You do not have an active employee profile. Contact HR.', variant: 'danger');
            $this->closeRequestModal();

            return;
        }

        $leaveType = LeaveType::findOrFail($this->leave_type_id);

        // Store the single supporting document (≤5 MB) privately: it is served
        // only through the leave-attachments route, to people who may see it.
        $attachmentsPayload = [];
        if ($this->attachment) {
            $attachmentsPayload[] = LeaveAttachment::storeUpload($this->attachment);
        }

        try {
            app(LeaveService::class)->submitRequest(
                $employee,
                $leaveType,
                $this->start_date,
                $this->end_date,
                $this->reason,
                $this->is_half_day,
                $this->half_day_period ?: null,
                $this->requested_leave_status,
                null,
                $this->employee_remarks ?: null,
                $attachmentsPayload,
                notifyUserIds: $this->chosenRecipientIds(),
            );
        } catch (\DomainException $exception) {
            $this->addError('request', $exception->getMessage());

            return;
        } catch (\Throwable $exception) {
            Log::error('Leave request submission failed.', [
                'employee_id' => $employee->id,
                'leave_type_id' => $this->leave_type_id,
                'start_date' => $this->start_date,
                'end_date' => $this->end_date,
                'message' => $exception->getMessage(),
            ]);

            $this->addError('request', 'Unable to submit the leave request right now. Please try again.');

            return;
        }

        $this->closeRequestModal();
        \Flux::toast('Leave request submitted successfully.');
        $this->resetPage();
    }

    /** Show the email this request will send, once the form is complete; hide it again. */
    public function toggleEmailPreview(): void
    {
        if (! $this->showEmailPreview) {
            $this->validate();
        }
        $this->showEmailPreview = ! $this->showEmailPreview;
    }

    /** @return array{subject: string, html: string, to: array<int, string>, note: ?string}|null */
    #[Computed]
    public function emailPreview(): ?array
    {
        $employee = Auth::user()->employee;
        $type = $this->chosenLeaveType();
        if (! $this->showEmailPreview || ! $employee || ! $type || $this->reason === '' || $this->end_date < $this->start_date) {
            return null;
        }

        try {
            return app(LeaveEmailPreview::class)->application(app(LeaveService::class)->draftRequest($employee, $type, $this->start_date, $this->end_date, $this->reason,
                $this->is_half_day, $this->half_day_period ?: null, $this->requested_leave_status, $this->chosenRecipientIds()));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    // ================================================================
    // Conversation thread (reply to a reviewer's clarification request)
    // ================================================================

    public function openConversation(int $id): void
    {
        $employee = Auth::user()->employee;
        if (! $employee?->leaveRequests()->whereKey($id)->exists()) {
            return;
        }

        $this->conversationId = $id;
        $this->conversation_body = '';
        $this->conversation_attachment = null;
        $this->resetErrorBag();
    }

    public function closeConversation(): void
    {
        $this->conversationId = null;
        $this->conversation_attachment = null;
        $this->resetErrorBag();
    }

    public function postConversationMessage(LeaveService $service): void
    {
        $this->validate([
            'conversation_body' => 'nullable|string|max:2000',
            'conversation_attachment' => 'nullable|file|max:5120|mimes:pdf,jpg,jpeg,png,webp',
        ]);

        $employee = Auth::user()->employee;
        $request = $employee?->leaveRequests()->find($this->conversationId);
        if (! $request) {
            $this->closeConversation();

            return;
        }

        $path = null;
        $name = null;
        if ($this->conversation_attachment) {
            $path = $this->conversation_attachment->store('leave-attachments', 'public');
            $name = $this->conversation_attachment->getClientOriginalName();
        }

        try {
            $service->postMessage($request, Auth::user(), $this->conversation_body ?: null, $path, $name);
        } catch (\DomainException $e) {
            $this->addError('conversation_body', $e->getMessage());

            return;
        }

        $this->conversation_body = '';
        $this->conversation_attachment = null;
        \Flux::toast('Message sent.', variant: 'success');
    }

    // ================================================================
    // Cancel Leave Request
    // ================================================================

    /** Approved leave whose cancellation the employee is asking HR for (the form is open). */
    public ?int $cancellingId = null;

    public string $cancellationReason = '';

    /**
     * Cancel from the employee's side: a pending request is withdrawn at
     * once; approved leave is never cancelled here — it opens the
     * cancellation request for HR, and the leave stays approved until HR
     * decides (LeaveCancellationService).
     */
    public function cancelRequest(int $id): void
    {
        $employee = Auth::user()->employee;

        if (! $employee) {
            return;
        }

        $request = $employee->leaveRequests()->findOrFail($id);

        if ($request->status === 'approved') {
            $this->openCancellationRequest($request->id);

            return;
        }

        try {
            app(LeaveCancellationService::class)->withdrawPending($request, Auth::user());
            \Flux::toast('Leave request withdrawn.');
            $this->resetPage();
        } catch (\DomainException|AuthorizationException $e) {
            \Flux::toast($e->getMessage(), variant: 'danger');
        }
    }

    public function openCancellationRequest(int $id): void
    {
        $request = Auth::user()->employee?->leaveRequests()->findOrFail($id);
        abort_unless($request !== null && $request->status === 'approved', 404);

        $this->cancellingId = $request->id;
        $this->cancellationReason = '';
        $this->resetErrorBag('cancellationReason');
    }

    public function closeCancellationRequest(): void
    {
        $this->reset(['cancellingId', 'cancellationReason']);
        $this->resetErrorBag('cancellationReason');
    }

    /** Send HR the request to cancel approved leave; nothing changes until HR approves it. */
    public function submitCancellationRequest(): void
    {
        $this->validate(['cancellationReason' => ['required', 'string', 'min:5', 'max:1000']], [], ['cancellationReason' => 'reason']);
        $request = Auth::user()->employee?->leaveRequests()->findOrFail($this->cancellingId);

        try {
            app(LeaveCancellationService::class)->request($request, Auth::user(), $this->cancellationReason);
        } catch (\DomainException|AuthorizationException $e) {
            $this->addError('cancellationReason', $e->getMessage());

            return;
        }

        $this->closeCancellationRequest();
        \Flux::toast('Cancellation request sent to HR. Your leave stays approved until HR decides.');
    }

    // ================================================================
    // HR-proposed changes: accept or reject
    // ================================================================

    /** The employee's reasons for rejecting a proposal, by revision id. */
    public array $revisionNotes = [];

    /** Accept HR's proposed version: it becomes the request and goes back to HR for approval. */
    public function acceptRevision(int $revisionId): void
    {
        $this->resetErrorBag('revisionNotes.'.$revisionId);
        $revision = $this->ownAwaitingRevision($revisionId);

        try {
            app(LeaveRequestRevisionService::class)->accept($revision, Auth::user(), trim($this->revisionNotes[$revisionId] ?? '') ?: null);
        } catch (\DomainException|AuthorizationException $e) {
            $this->addError('revisionNotes.'.$revisionId, $e->getMessage());

            return;
        }

        unset($this->revisionNotes[$revisionId]);
        \Flux::toast('Changes accepted. Your request is back with HR for approval.');
    }

    /** Reject it: the request stays exactly as submitted, back with HR. */
    public function rejectRevision(int $revisionId): void
    {
        $this->validate(["revisionNotes.{$revisionId}" => ['required', 'string', 'min:5', 'max:1000']], [], ["revisionNotes.{$revisionId}" => 'reason']);
        $revision = $this->ownAwaitingRevision($revisionId);

        try {
            app(LeaveRequestRevisionService::class)->reject($revision, Auth::user(), $this->revisionNotes[$revisionId]);
        } catch (\DomainException|AuthorizationException $e) {
            $this->addError('revisionNotes.'.$revisionId, $e->getMessage());

            return;
        }

        unset($this->revisionNotes[$revisionId]);
        \Flux::toast('Changes rejected. Your request stays as you submitted it.');
    }

    private function ownAwaitingRevision(int $revisionId): LeaveRequestRevision
    {
        $employeeId = Auth::user()->employee?->id;
        abort_unless($employeeId !== null, 404);

        return LeaveRequestRevision::where('employee_id', $employeeId)->where('status', LeaveRequestRevision::AWAITING)->findOrFail($revisionId);
    }

    /** Take back a cancellation request HR has not decided yet. */
    public function withdrawCancellationRequest(int $leaveRequestId): void
    {
        $request = Auth::user()->employee?->leaveRequests()->with('pendingCancellation')->findOrFail($leaveRequestId);
        if (! $request->pendingCancellation) {
            return;
        }

        try {
            app(LeaveCancellationService::class)->withdrawRequest($request->pendingCancellation, Auth::user());
            \Flux::toast('Cancellation request withdrawn. Your leave stays approved.');
        } catch (\DomainException|AuthorizationException $e) {
            \Flux::toast($e->getMessage(), variant: 'danger');
        }
    }

    // ================================================================
    // Leave Encashment Actions
    // ================================================================

    public function openEncashModal(): void
    {
        $this->reset(['encash_leave_type_id', 'encash_days']);
        $this->resetErrorBag(['encash_leave_type_id', 'encash_days']);
        $this->showEncashModal = true;
        $this->modal('encashment-modal')->show();
    }

    /** However the encashment modal is dismissed, nothing of it lingers. */
    public function closeEncashModal(): void
    {
        $this->modal('encashment-modal')->close();
        $this->reset(['encash_leave_type_id', 'encash_days']);
        $this->resetErrorBag(['encash_leave_type_id', 'encash_days']);
        $this->showEncashModal = false;
    }

    /** "Encash" on the CSL card (MyLeaveBalances): open the form for that type. */
    #[On('encash-leave')]
    public function encashForType(int $leaveTypeId): void
    {
        $this->openEncashModal();
        $this->encash_leave_type_id = (string) $leaveTypeId;
    }

    public function submitEncashment(): void
    {
        $this->validate($this->encashmentRules(), [], [
            'encash_leave_type_id' => 'leave type',
            'encash_days' => 'days to encash',
        ]);

        $employee = Auth::user()->employee;

        if (! $employee) {
            \Flux::toast('No employee profile found. Contact HR.', variant: 'danger');
            $this->showEncashModal = false;

            return;
        }

        $leaveType = LeaveType::find($this->encash_leave_type_id);
        if (! $leaveType?->allow_encashment) {
            $this->addError('encash_leave_type_id', 'This leave type does not allow encashment.');

            return;
        }

        // Block duplicate in-flight requests (pending, pending_finance, or approved)
        $alreadyPending = LeaveEncashment::where('employee_id', $employee->id)
            ->where('leave_type_id', $this->encash_leave_type_id)
            ->whereIn('status', ['pending', 'pending_finance', 'approved'])
            ->whereYear('created_at', now()->year)
            ->exists();

        if ($alreadyPending) {
            $this->addError('encash_leave_type_id', 'You already have an active encashment request for this leave type this year.');

            return;
        }

        try {
            $encashment = app(LeaveService::class)->requestEncashment(
                $employee,
                $leaveType,
                (float) $this->encash_days,
                now()->format('Y-m')
            );
        } catch (\DomainException $e) {
            $this->addError('encash_days', $e->getMessage());

            return;
        }

        // Conexus policy: a Director or the HR Admin approves encashment, so
        // both are told it is waiting.
        $encashment->load(['employee.user', 'leaveType']);
        $recipients = app(NotificationRecipients::class);
        $recipients->hrQueue()
            ->each(fn ($u) => $u->notify((new LeaveEncashmentNotification($encashment, 'submitted'))->forRole('hr_admin')));
        $recipients->directors()
            ->reject(fn ($u) => $u->id === Auth::id())
            ->each(fn ($u) => $u->notify((new LeaveEncashmentNotification($encashment, 'submitted'))->forRole('director')));

        $this->closeEncashModal();
        \Flux::toast('Encashment request submitted. Pending HR approval.');
    }

    // ================================================================
    // Render
    // ================================================================

    /**
     * MDL shutdown dates inside the apply form's current range — shown as a
     * warning; the server refuses them too (LeaveService::submitRequest).
     *
     * @return Collection<int, DecemberMandatoryDay>
     */
    private function mdlInRange(): Collection
    {
        if (! $this->start_date || ! $this->end_date) {
            return collect();
        }

        try {
            return DecemberMandatoryDay::whereBetween('date', [Carbon::parse($this->start_date)->toDateString(), Carbon::parse($this->end_date)->toDateString()])
                ->orderBy('date')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    /** The AI's plain-words summary of the assistant's facts, when asked. */
    public ?string $assistantAiText = null;

    /** Switch the form to the leave type the assistant suggests. */
    public function useSuggestedType(int $leaveTypeId): void
    {
        $this->leave_type_id = $leaveTypeId;
        $this->updatedLeaveTypeId((string) $leaveTypeId);
        $this->assistantAiText = null;
    }

    /**
     * Ask the AI to restate the assistant's facts in plain words. It is given
     * only those facts and told to add nothing: every number still comes
     * from the leave services, and the submit is still validated by them.
     */
    public function explainWithAi(): void
    {
        $employee = Auth::user()->employee;
        $ai = app(AiAssistant::class);

        if (! $employee || ! $ai->enabledForUser(Auth::user())) {
            return;
        }

        $assistant = app(LeaveAssistantService::class)->explain(
            $employee, app(EmployeeLeaveOverviewService::class)->for($employee),
            $this->leave_type_id ? LeaveType::find($this->leave_type_id) : null,
            $this->start_date ?: null, $this->end_date ?: null, $this->is_half_day, $this->requested_leave_status ?: 'paid',
        );

        try {
            $this->assistantAiText = $ai->ask(
                'You explain an employee\'s leave request in 2-4 short, friendly sentences. Use ONLY the facts and messages in the JSON you are given. '
                .'Never invent a policy, rule, number or date, never round or recalculate a figure, and never promise approval. If something is not in the JSON, do not mention it.',
                json_encode(['facts' => $assistant['facts'], 'messages' => collect($assistant['messages'])->pluck('text')->all()], JSON_UNESCAPED_UNICODE),
            );
        } catch (\Throwable $e) {
            report($e);
            $this->assistantAiText = null;
            \Flux::toast('The AI explanation is unavailable right now; the details above are complete.', variant: 'warning');
        }
    }

    public function render()
    {
        $employee = Auth::user()->employee;
        // Built before the view renders: Livewire's markers would break the email's Markdown.
        $emailPreview = $this->emailPreview;

        // The single source for every balance figure on this page (and the
        // dashboard): LeaveBalanceCalculator through EmployeeLeaveOverviewService,
        // for the current 1 July – 30 June leave year.
        $overview = app(EmployeeLeaveOverviewService::class)->for($employee);
        $leaveYear = $overview['year'];

        // Leave V2: an employee whose policy has an Earned Leave balance sees
        // the V2 policy (Earned Leave, Special, Comp Off, Unpaid), not CSL/MDL.
        $v2 = $employee && LeavePolicyEngine::enabled() ? app(LeavePolicyEngine::class)->balances($employee, $leaveYear) : null;
        $v2 = $v2 !== null && $v2['earned'] !== null ? $v2 : null;

        $balances = $employee
            ? $employee->leaveBalances()->with('leaveType')->where('year', $this->filterYear ?: app(LeaveYearResolver::class)->legacyYearFor())->get()
            : collect();

        $requests = $employee
            ? $employee->leaveRequests()->with(['leaveType', 'reviewer', 'hrReviewer', 'paymentAuditLogs.changedByUser', 'attachments', 'pendingCancellation'])->withCount('messages')
                ->when($this->filterStatus, fn ($q) => $q->where('status', $this->filterStatus))
                ->when($this->filterTypeId, fn ($q) => $q->where('leave_type_id', $this->filterTypeId))
                ->when($this->search, fn ($q) => $q->where(function ($q2) {
                    $q2->where('reason', 'like', '%'.$this->search.'%')
                        ->orWhereHas('leaveType', fn ($q3) => $q3->where('name', 'like', '%'.$this->search.'%'));
                }))
                ->orderBy($this->sortField, $this->sortDirection)
                ->paginate(8)
            : new LengthAwarePaginator([], 0, 8);

        // Encashable types and how much of each: LeaveService::encashable(),
        // the same check the submission runs.
        $encashableTypes = $employee
            ? LeaveType::where('allow_encashment', true)->where('category', '!=', 'comp_off')->get()
                ->map(function ($type) use ($employee) {
                    $figures = app(LeaveService::class)->encashable($employee, $type);
                    $type->available_for_encashment = $figures['available'];
                    $type->cf_available = $figures['carry_forward'];
                    $type->cy_available = $figures['current_year'];
                    $type->remaining_cap = $figures['remaining_cap'];

                    return $type;
                })
                ->filter(fn ($type) => $type->available_for_encashment > 0)
            : collect();

        $encashments = $employee
            ? LeaveEncashment::where('employee_id', $employee->id)->with('leaveType')->latest()->get()
            : collect();

        // Approved leave inside the current leave year (1 July – 30 June).
        // Months are indexed from the leave year's first month.
        $requestsForYear = $employee
            ? $employee->leaveRequests()->with('leaveType')
                ->where('status', 'approved')
                ->whereDate('start_date', '<=', $leaveYear->ends_on->toDateString())
                ->whereDate('end_date', '>=', $leaveYear->starts_on->toDateString())
                ->get()
            : collect();

        $weeklyPattern = array_fill(0, 7, 0);
        $monthlyStats = array_fill(0, 12, 0);
        $firstMonth = $leaveYear->starts_on->month;

        foreach ($requestsForYear as $r) {
            $start = Carbon::parse($r->start_date)->max($leaveYear->starts_on);
            $end = Carbon::parse($r->end_date)->min($leaveYear->ends_on);

            for ($cursor = $start->copy(); $cursor->lte($end); $cursor = $cursor->addDay()) {
                $weeklyPattern[$cursor->dayOfWeekIso - 1]++;
                $monthlyStats[($cursor->month - $firstMonth + 12) % 12]++;
            }
        }
        $findBalance = function ($keywords) use ($balances) {
            foreach ($balances as $b) {
                $name = strtolower($b->leaveType->name ?? '');
                foreach ((array) $keywords as $kw) {
                    if (str_contains($name, strtolower($kw))) {
                        return $b;
                    }
                }
            }

            return null;
        };

        $csl = $findBalance(['casual', 'csl', 'casual leave']);
        $compOff = $findBalance(['comp', 'compensatory', 'comp off']);

        // Maternity resolves on its own terms. It used to be matched under an
        // 'mdl' alias, which made the employee's "MDL" card show maternity
        // while the policy text beside it described the December shutdown.
        // MDL means Mandatory December Leave and is not a leave balance at
        // all — it lives in december_mandatory_days and is surfaced separately.
        $maternity = $findBalance(['maternity']);

        $firstBalances = $balances->values();
        if (! $csl && $firstBalances->count() > 0) {
            $csl = $firstBalances->get(0);
        }
        if (! $compOff && $firstBalances->count() > 1) {
            $compOff = $firstBalances->get(1) ?? $firstBalances->get(0);
        }

        // No positional fallback here. Reaching for "whatever happens to be
        // third" showed an unrelated leave type under someone else's label —
        // if there is no maternity balance, there is no maternity balance.

        // Active leave types the employee can request
        $selectedType = $this->leave_type_id ? LeaveType::find($this->leave_type_id) : null;
        $selectedBalance = ($selectedType && $employee)
            ? $balances->firstWhere('leave_type_id', $selectedType->id)
            : null;

        // What the server will check on submit: available to request (pending
        // reservations included), in the leave year of the chosen start date.
        $selectedSummary = null;
        if ($selectedType && $employee) {
            try {
                $previewYear = $this->start_date ? app(LeaveYearResolver::class)->forDate(Carbon::parse($this->start_date)) : $leaveYear;
            } catch (\Throwable) {
                $previewYear = $leaveYear;
            }
            $previewBalance = app(EmployeeLeaveOverviewService::class)->balanceFor($employee, $selectedType, $previewYear);
            $selectedSummary = $previewBalance ? app(LeaveBalanceCalculator::class)->summary($previewBalance) : null;
        }

        // ── Calendar Widget ──────────────────────────────────────────────
        $calendarCursor = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $this->calendarMonth ?: now()->format('Y-m'))->startOfMonth();
        $monthStart = $calendarCursor->copy()->startOfMonth();
        $monthEnd = $calendarCursor->copy()->endOfMonth();
        $gridStart = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $monthEnd->copy()->endOfWeek(Carbon::SUNDAY);

        // The employee's own calendar (UK / IN) and scope — the same rule the
        // leave submit uses. It listed other countries' holidays before.
        $holidays = app(HolidayResolver::class)->keyedForEmployee($employee, $gridStart, $gridEnd);

        $calendarRequests = $employee
            ? $employee->leaveRequests()
                ->whereIn('status', ['approved', 'pending', 'pending_hr'])
                ->where('start_date', '<=', $gridEnd)
                ->where('end_date', '>=', $gridStart)
                ->with('leaveType')
                ->get()
            : collect();

        $mdlDays = DecemberMandatoryDay::whereBetween('date', [$gridStart->toDateString(), $gridEnd->toDateString()])->get()
            ->keyBy(fn ($d) => $d->date->toDateString());

        $calendarDays = [];
        $cursor = $gridStart->copy();
        while ($cursor->lte($gridEnd)) {
            $dayRequests = $calendarRequests->filter(
                fn ($r) => $cursor->between($r->start_date->copy()->startOfDay(), $r->end_date->copy()->startOfDay())
            );

            $calendarDays[] = [
                'date' => $cursor->copy(),
                'isCurrentMonth' => $cursor->month === $monthStart->month,
                'isToday' => $cursor->isToday(),
                'isWeekend' => app(WorkingDayResolver::class)->isWeeklyOff($cursor),
                'holiday' => $holidays->get($cursor->toDateString()),
                'approved' => $dayRequests->firstWhere('status', 'approved'),
                'pending' => $dayRequests->first(fn ($r) => in_array($r->status, ['pending', 'pending_hr'], true)),
                // A Mandatory December Leave (company shutdown) date.
                'shutdown' => $mdlDays->get($cursor->toDateString()),
            ];

            $cursor->addDay();
        }

        // ── Leave forecast: CSL used so far this leave year, run-rated to a
        // full year and compared with everything the year holds (credit, carry
        // forward and add-ons) — the calculator's figures, never raw columns. ──
        $cslSummary = $overview['csl']['summary'] ?? null;
        $monthsElapsed = max(1, (int) $leaveYear->starts_on->diffInMonths(Carbon::today()->min($leaveYear->ends_on)) + 1);
        $cslUsed = (float) ($cslSummary['used'] ?? 0);
        $cslPool = (float) ($cslSummary ? $cslSummary['approved_available'] + $cslSummary['used'] : 0);
        $projectedYearEnd = round(($cslUsed / $monthsElapsed) * 12, 1);
        $forecast = [
            'v2' => false,
            'used' => $cslUsed,
            'allocated' => round($cslPool, 2),
            'projected' => $projectedYearEnd,
            'on_track' => $cslPool <= 0 || $projectedYearEnd <= $cslPool,
            'label' => $overview['csl']['type']->name ?? 'CSL',
        ];
        // Leave V2: Earned Leave at year end if no more leave is taken —
        // today's total plus the monthly credits still to come this year
        // (EarnedLeaveBreakdown). Carry forward is never projected again.
        if ($v2 !== null) {
            $earnedForecast = $v2['earned']['breakdown']['forecast'] ?? null;
            $forecast = [
                'v2' => true,
                'year_end' => $earnedForecast['year_end_available'] ?? null,
                'future_credits' => $earnedForecast['future_credits'] ?? null,
                'today' => $v2['earned']['breakdown']['total_available'] ?? null,
                'ends_on' => $leaveYear->ends_on,
            ];
        }
        // ── Live holiday warning for the currently selected leave range ──
        $rangeHolidays = collect();
        if ($employee && $this->start_date && $this->end_date) {
            try {
                $rs = Carbon::parse($this->start_date);
                $re = Carbon::parse($this->end_date);
                if ($rs->lte($re)) {
                    // The employee's own calendar, exactly as the submit checks it.
                    $resolver = app(HolidayResolver::class);
                    $rangeHolidays = $resolver->holidaysInRange($rs, $re)
                        ->filter(fn (PublicHoliday $h) => $resolver->appliesTo($h, $employee))
                        ->sortBy('date')
                        ->values();
                }
            } catch (\Throwable) {
                // Invalid partial date input — no warning.
            }
        }

        // ── Live weekend warning: Sat/Sun are non-working days, not leave ──
        $rangeWeekendDays = collect();
        if ($this->start_date || $this->end_date) {
            foreach (['start_date' => $this->start_date, 'end_date' => $this->end_date] as $edge) {
                if (! $edge) {
                    continue;
                }
                try {
                    $d = Carbon::parse($edge);
                    if (app(WorkingDayResolver::class)->isWeeklyOff($d)) {
                        $rangeWeekendDays->push($d->format('l, d M'));
                    }
                } catch (\Throwable) {
                    // Invalid partial date input — no warning.
                }
            }
            $rangeWeekendDays = $rangeWeekendDays->unique()->values();
        }

        // ── Live leave-day count for the selected range (respects half-day +
        // sandwich, including a weekend bridged from an adjacent request) ──
        $rangeDays = null;
        if ($this->start_date && $this->end_date) {
            try {
                $rs = Carbon::parse($this->start_date);
                $re = Carbon::parse($this->end_date);
                if ($rs->lte($re)) {
                    $svc = app(LeaveService::class);
                    // Preview the same cross-request bridge the submit will apply
                    // so the estimate matches what actually gets charged.
                    if (! $this->is_half_day && $employee && $selectedType) {
                        [$rs, $re] = $svc->resolveSandwichBridge($employee, $selectedType, $rs, $re);
                    }
                    $rangeDays = $this->is_half_day
                        ? 0.5
                        : $svc->calculateLeaveDays($rs, $re, (bool) ($selectedType?->is_sandwich_applicable), (int) ($selectedType?->sandwich_min_days ?? 0));
                }
            } catch (\Throwable) {
                // Invalid partial date input — no count.
            }
        }

        // ── Holiday planner: upcoming public holidays + December mandatory days ──
        // The employee's own calendar and scope. This listed every holiday in
        // the system, so India staff planned around UK bank holidays.
        $upcomingHolidays = app(HolidayResolver::class)->upcomingHolidays($employee, 8);
        // The leave year's own December. The calendar year names the wrong one
        // from January to June.
        $mandatoryDays = DecemberMandatoryDay::forLeaveYear($leaveYear);
        // ── Leave Planner: a quick pre-apply breakdown (reuses the same
        // weekend/holiday rules as the Apply flow; no new business logic). ──
        $availableTotal = (float) $overview['available_to_request'];
        $plannerResult = null;
        if ($employee && $this->planner_start && $this->planner_end) {
            try {
                $ps = Carbon::parse($this->planner_start);
                $pe = Carbon::parse($this->planner_end);
                if ($ps->lte($pe)) {
                    $total = $ps->diffInDays($pe) + 1;
                    $weekend = 0;
                    $cursor = $ps->copy();
                    while ($cursor->lte($pe)) {
                        if (app(WorkingDayResolver::class)->isWeeklyOff($cursor)) {
                            $weekend++;
                        }
                        $cursor->addDay();
                    }
                    $holCount = app(HolidayResolver::class)->keyedForEmployee($employee, $ps, $pe)
                        ->filter(fn ($h) => ! app(WorkingDayResolver::class)->isWeeklyOff($h->date))
                        ->count();
                    $leaveDays = max(0, $total - $weekend - $holCount);
                    $plannerResult = [
                        'total' => $total,
                        'weekend' => $weekend,
                        'holidays' => $holCount,
                        'leaveDays' => $leaveDays,
                        'remaining' => round($availableTotal - $leaveDays, 2),
                    ];
                }
            } catch (\Throwable) {
                // Invalid partial date input — no breakdown.
            }
        }

        // ── Team Availability today (aggregated from existing leave/WFH data) ──
        $todayStr = now()->toDateString();
        $leaveTodayRows = LeaveRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $todayStr)
            ->whereDate('end_date', '>=', $todayStr)
            ->get(['employee_id', 'is_half_day']);
        $fullLeaveIds = $leaveTodayRows->where('is_half_day', false)->pluck('employee_id')->flip();
        $halfDayIds = $leaveTodayRows->where('is_half_day', true)->pluck('employee_id')->flip();
        $wfhIds = WfhRequest::where('status', 'approved')
            ->whereDate('start_date', '<=', $todayStr)
            ->whereDate('end_date', '>=', $todayStr)
            ->pluck('employee_id')->flip();
        $teamAvailability = Employee::where('status', 'active')->with('department')->get()
            ->groupBy(fn ($e) => $e->department->name ?? 'Unassigned')
            ->map(function ($emps, $dept) use ($fullLeaveIds, $halfDayIds, $wfhIds) {
                $onLeave = $emps->filter(fn ($e) => $fullLeaveIds->has($e->id))->count();

                return (object) [
                    'dept' => $dept,
                    'total' => $emps->count(),
                    'on_leave' => $onLeave,
                    'half_day' => $emps->filter(fn ($e) => $halfDayIds->has($e->id))->count(),
                    'wfh' => $emps->filter(fn ($e) => $wfhIds->has($e->id) && ! $fullLeaveIds->has($e->id))->count(),
                    'present' => max(0, $emps->count() - $onLeave),
                ];
            })
            ->sortByDesc('total')
            ->values();

        $approvedThisYearDays = $overview['taken_this_year'];

        // ── Leave Assistant: live explanation of the request being built ──
        $assistant = ($this->showRequestModal && $employee)
            ? app(LeaveAssistantService::class)->explain(
                $employee, $overview, $selectedType, $this->start_date ?: null, $this->end_date ?: null,
                $this->is_half_day, $this->requested_leave_status ?: 'paid',
            )
            : null;

        return view('livewire.time-off.my-time-off', [
            'emailPreview' => $emailPreview,
            'assistant' => $assistant,
            'assistantAiAvailable' => $assistant !== null && app(AiAssistant::class)->enabledForUser(Auth::user()),
            'balances' => $balances,
            'overview' => $overview,
            'v2' => $v2,
            'approvedThisYearDays' => $approvedThisYearDays,
            'availableTotal' => $availableTotal,
            'plannerResult' => $plannerResult,
            'teamAvailability' => $teamAvailability,
            'requests' => $requests,
            // While HR views as this employee: a request's HR page (ends the view first).
            'manageAsHr' => $this->manageAsHr(),
            // The latest five applications, whatever the Leave History filters say (read only).
            'cancellingRequest' => $this->cancellingId && $employee ? $employee->leaveRequests()->with('leaveType')->find($this->cancellingId) : null,
            'awaitingRevisions' => $employee
                ? LeaveRequestRevision::with(['leaveRequest.leaveType', 'proposer'])->where('employee_id', $employee->id)->where('status', LeaveRequestRevision::AWAITING)->latest('id')->get()
                : collect(),
            'recentRequests' => $employee
                ? $employee->leaveRequests()->with(['leaveType' => fn ($q) => $q->withTrashed(), 'reviewer', 'hrReviewer', 'pendingCancellation'])
                    ->latest('start_date')->latest('id')->limit(5)->get()
                : collect(),
            // Historical and inactive types (old WFH, duplicates) are never offered.
            'leaveTypes' => LeaveType::where(function ($q) {
                $q->where('allow_paid_request', true)->orWhere('allow_unpaid_request', true);
            })->where('availability', LeaveType::AVAILABILITY_ACTIVE)->orderBy('name')->get()->unique('name')->values(),
            'encashableTypes' => $encashableTypes,
            'encashments' => $encashments,
            'pendingCount' => $overview['pending_requests'],
            'weeklyPattern' => $weeklyPattern,
            'monthlyStats' => $monthlyStats,
            'highlightBalances' => [
                'csl' => $csl,
                'compOff' => $compOff,
                // Maternity, named as maternity. There is deliberately no
                // 'mdl' key: Mandatory December Leave is not a balance, and
                // $mandatoryDays below carries it.
                'maternity' => $maternity,
            ],
            'selectedType' => $selectedType,
            'selectedBalance' => $selectedBalance,
            'selectedSummary' => $selectedSummary,
            'calendarDays' => $calendarDays,
            'calendarLabel' => $monthStart->format('F Y'),
            'forecast' => $forecast,
            'upcomingHolidays' => $upcomingHolidays,
            'mandatoryDays' => $mandatoryDays,
            'rangeHolidays' => $rangeHolidays,
            'rangeMdl' => $this->mdlInRange(),
            'rangeWeekendDays' => $rangeWeekendDays,
            'rangeDays' => $rangeDays,
            'holidayPaySettings' => HolidayPaySetting::current(),
            'holidayWorkedCount' => $employee
                ? HolidayWorkRequest::where('employee_id', $employee->id)
                    ->where('status', 'approved')
                    ->whereYear('work_date', now()->year)
                    ->count()
                : 0,
            'conversationRequest' => ($employee && $this->conversationId)
                ? $employee->leaveRequests()->with(['leaveType', 'messages.user'])->find($this->conversationId)
                : null,
        ])->layout('layouts.app', ['title' => 'My Time Off']);
    }
}
