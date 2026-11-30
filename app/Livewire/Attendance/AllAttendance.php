<?php

namespace App\Livewire\Attendance;

use App\Livewire\Concerns\ManagesRegularisations;
use App\Models\Attendance;
use App\Models\AttendanceDailySummary;
use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\AttendanceRegularisation;
use App\Models\BreakLog;
use App\Models\Department;
use App\Models\DepartmentTeam;
use App\Models\DepartmentTeamMember;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Notifications\AttendanceRegularisationNotification;
use App\Services\Approvals\ClaimLockService;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendanceRateService;
use App\Services\Attendance\AttendanceRegister;
use App\Services\Attendance\AttendanceStatusResolver;
use App\Services\Attendance\PunchTimeline;
use App\Services\Attendance\RegularisationNotices;
use App\Services\Attendance\WorkingDayResolver;
use App\Services\AttendanceService;
use App\Services\Leave\LeaveYearResolver;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Response;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class AllAttendance extends Component
{
    use ManagesRegularisations;
    use WithPagination;

    /** Pending regularisations listed in the preview's "View all" drawer. */
    public const PENDING_LIST_LIMIT = 50;

    /** Status filters read from the punches, not from attendances.status. */
    public const AUDIT_STATUSES = ['missed_punch', 'multiple_breaks'];

    /** Above this many filtered rows the punch audit is not computed (narrow the filters instead). */
    public const AUDIT_ROW_LIMIT = 4000;

    /** The most days one employee's punch log lists at once. */
    public const PUNCH_LOG_MAX_DAYS = 92;

    /** Filters live in the URL: a reload, a shared link and every page keep them. */
    #[Url(as: 'q', except: '')]
    public $search = '';

    #[Url(except: '')]
    public $status = '';

    /** A single day; when set it takes the place of the From–To range. */
    #[Url(as: 'day', except: '')]
    public $date = '';

    #[Url(as: 'from', except: '')]
    public string $dateFrom = '';

    #[Url(as: 'to', except: '')]
    public string $dateTo = '';

    /** Department / team / employee filters, always inside the viewer's reach. */
    public string $filterDepartment = '';

    public string $filterTeam = '';

    /** ?employee= opens the register for one person (Employee 360° → View full attendance). */
    #[Url(as: 'employee', except: '')]
    public string $filterEmployee = '';

    public function updatedFilterDepartment(): void
    {
        $this->filterTeam = '';
        $this->filterEmployee = '';
        $this->resetPage();
    }

    public function updatedFilterTeam(): void
    {
        $this->filterEmployee = '';
        $this->resetPage();
    }

    public function updatedFilterEmployee(): void
    {
        $this->resetPage();
    }

    /**
     * The employee ids the department / team / employee filters allow, or
     * null when none is set. Always intersected with the viewer's reach.
     *
     * @return array<int, int>|null
     */
    protected function filteredEmployeeIds(): ?array
    {
        if ($this->filterDepartment === '' && $this->filterTeam === '' && $this->filterEmployee === '') {
            return null;
        }

        $reach = Auth::user()->accessibleEmployeeIds();

        return Employee::query()
            ->when($reach !== null, fn ($q) => $q->whereIn('id', $reach))
            ->when($this->filterDepartment !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartment))
            ->when($this->filterTeam !== '', fn ($q) => $q->whereIn('id', DepartmentTeamMember::where('department_team_id', (int) $this->filterTeam)->where('is_active', true)->pluck('employee_id')))
            ->when($this->filterEmployee !== '', fn ($q) => $q->where('id', (int) $this->filterEmployee))
            ->pluck('id')->all();
    }

    public function mount(): void
    {
        // Default to the current week (Mon–Sun) — unless the URL already chose a day or a range.
        if ((string) $this->date === '' && $this->dateFrom === '' && $this->dateTo === '') {
            $this->dateFrom = Carbon::now()->startOfWeek()->format('Y-m-d');
            $this->dateTo = Carbon::now()->endOfWeek()->format('Y-m-d');
        }
    }

    /** Back to the default view: this week, every employee in reach, no other filter. */
    public function clearFilters(): void
    {
        $this->reset(['search', 'status', 'date', 'filterDepartment', 'filterTeam', 'filterEmployee']);
        $this->dateFrom = Carbon::now()->startOfWeek()->format('Y-m-d');
        $this->dateTo = Carbon::now()->endOfWeek()->format('Y-m-d');
        $this->resetErrorBag();
        $this->resetPage();
    }

    /** Whether anything differs from the default view (shows "Clear filters"). */
    public function hasActiveFilters(): bool
    {
        return (string) $this->search !== '' || (string) $this->status !== '' || (string) $this->date !== ''
            || $this->filterDepartment !== '' || $this->filterTeam !== '' || $this->filterEmployee !== ''
            || $this->dateFrom !== Carbon::now()->startOfWeek()->format('Y-m-d')
            || $this->dateTo !== Carbon::now()->endOfWeek()->format('Y-m-d');
    }

    /** A Y-m-d string that is a real date (URL values are user input). */
    protected static function isDate(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value;
    }

    /** The From–To problem to show, or null when the range can be applied. */
    public function rangeError(): ?string
    {
        if ((string) $this->date !== '') {
            return self::isDate((string) $this->date) ? null : 'Choose a valid day.';
        }
        foreach (['From' => $this->dateFrom, 'To' => $this->dateTo] as $label => $value) {
            if ($value !== '' && ! self::isDate($value)) {
                return "Choose a valid {$label} date.";
            }
        }

        return $this->dateFrom !== '' && $this->dateTo !== '' && $this->dateFrom > $this->dateTo
            ? 'From date cannot be after To date.'
            : null;
    }

    public function previousWeek(): void
    {
        if ($this->rangeError() !== null || $this->dateFrom === '' || $this->dateTo === '') {
            $this->thisWeek();

            return;
        }
        $this->dateFrom = Carbon::parse($this->dateFrom)->subWeek()->format('Y-m-d');
        $this->dateTo = Carbon::parse($this->dateTo)->subWeek()->format('Y-m-d');
        $this->resetPage();
    }

    public function nextWeek(): void
    {
        if ($this->rangeError() !== null || $this->dateFrom === '' || $this->dateTo === '') {
            $this->thisWeek();

            return;
        }
        $this->dateFrom = Carbon::parse($this->dateFrom)->addWeek()->format('Y-m-d');
        $this->dateTo = Carbon::parse($this->dateTo)->addWeek()->format('Y-m-d');
        $this->resetPage();
    }

    public function thisWeek(): void
    {
        $this->dateFrom = Carbon::now()->startOfWeek()->format('Y-m-d');
        $this->dateTo = Carbon::now()->endOfWeek()->format('Y-m-d');
        $this->resetPage();
    }

    public function exportCsv()
    {
        abort_unless(Auth::user()->canApproveLeave(), 403);

        // The same reach as the on-screen list: a manager exports their own
        // reporting line, never the company.
        $scopeIds = Auth::user()->accessibleEmployeeIds();

        $query = Attendance::query()->with('employee.user', 'employee.office')->whereHas('employee.user')
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('employee_id', $scopeIds));

        $this->applyFilters($query);

        $rows = $query->latest('date')->get();

        $csv = implode(',', ['Employee', 'Employee ID', 'Department', 'Date', 'Check In', 'Check Out', 'Work Hours', 'Status', 'Office'])."\n";

        foreach ($rows as $log) {
            $csv .= implode(',', [
                '"'.($log->employee?->user?->name ?? '').'"',
                '"'.($log->employee?->employee_id ?? '').'"',
                '"'.($log->employee?->department?->name ?? '').'"',
                '"'.($log->date?->format('d M Y') ?? '').'"',
                '"'.($log->check_in?->format('H:i') ?? '').'"',
                '"'.($log->check_out?->format('H:i') ?? '').'"',
                '"'.app(AttendanceCalculator::class)->workedHours($log).'"',
                '"'.($log->status ?? '').'"',
                '"'.($log->employee?->office?->name ?? '').'"',
            ])."\n";
        }

        $filename = 'attendance_'.($this->dateFrom ?: 'all').'_to_'.($this->dateTo ?: 'all').'.csv';

        return Response::streamDownload(function () use ($csv) {
            echo $csv;
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingDate(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public bool $showReviewModal = false;

    public bool $regularisationLocked = false;

    /**
     * Set when the reviewer deliberately opened an ALREADY-decided request to
     * override it (HR only). A request that is decided by someone else while
     * the modal is open is refused instead of being silently reversed.
     */
    #[Locked]
    public bool $overrideIntended = false;

    public string $lockedByName = '';

    public $activeRequest = null;

    public string $reviewComment = '';

    // ── HR Mark Attendance ───────────────────────────────────────────────────
    public bool $showMarkModal = false;

    public string $markEmployeeId = '';

    public string $markDate = '';

    public string $markCheckIn = '';

    public string $markCheckOut = '';

    public string $markWorkMode = 'office';

    public string $markReason = '';

    /**
     * Open Mark Attendance — empty, or for one person's date (from the Day
     * history) with the day's recorded check-in, check-out and mode filled in.
     */
    public function openMarkModal(?int $employeeId = null, ?string $date = null): void
    {
        abort_unless(Auth::user()->canManageEmployees(), 403);

        $this->reset(['markEmployeeId', 'markDate', 'markCheckIn', 'markCheckOut', 'markReason']);
        $this->resetErrorBag();
        $this->markWorkMode = 'office';
        $this->markDate = $date !== null && self::isDate($date) && $date <= now()->format('Y-m-d') ? $date : now()->format('Y-m-d');

        $employee = $employeeId !== null ? Employee::find($employeeId) : null;
        if ($employee && Auth::user()->coversEmployee($employee)) {
            $row = Attendance::where('employee_id', $employee->id)->where('date', $this->markDate)->first();
            $this->markEmployeeId = (string) $employee->id;
            $this->markCheckIn = $row?->check_in?->format('H:i') ?? '';
            $this->markCheckOut = $row?->check_out?->format('H:i') ?? '';
            $this->markWorkMode = in_array($row?->work_mode, ['office', 'wfh', 'remote'], true) ? $row->work_mode : 'office';
        }

        $this->showMarkModal = true;
    }

    public function submitMarkAttendance(): void
    {
        abort_unless(Auth::user()->canManageEmployees(), 403);

        $this->validate([
            'markEmployeeId' => 'required|exists:employees,id',
            'markDate' => 'required|date|before_or_equal:today',
            'markCheckIn' => 'required|date_format:H:i',
            'markCheckOut' => 'required|date_format:H:i|after:markCheckIn',
            'markReason' => 'required|string|min:5',
        ]);

        $employee = Employee::with(['user', 'manager'])->findOrFail($this->markEmployeeId);
        // Only someone in this HR's reach, as the employee list offers.
        abort_unless(Auth::user()->coversEmployee($employee), 403);
        $attendance = Attendance::where('employee_id', $employee->id)
            ->where('date', $this->markDate)
            ->first();

        $regularisation = AttendanceRegularisation::create([
            'employee_id' => $employee->id,
            'attendance_id' => $attendance?->id,
            'work_date' => $this->markDate,
            'requested_check_in' => $this->markDate.' '.$this->markCheckIn.':00',
            'requested_check_out' => $this->markDate.' '.$this->markCheckOut.':00',
            'reason' => '[HR — '.Auth::user()->name.'] '.$this->markReason,
            'status' => 'pending',
        ]);

        // HR marking attendance IS the correction — routing it back through a
        // manager left the employee's hours wrong while HR believed they had
        // fixed them. Fast-tracked rather than approved: it reaches the same
        // applied state through the same application routine, but the trail
        // records that HR applied it directly instead of implying the request
        // climbed a chain it never went through.
        app(AttendanceService::class)->fastTrackRegularisation(
            $regularisation,
            Auth::id(),
            'Applied directly by HR.',
        );

        // Tell the employee their day was corrected — they did not ask for it.
        $employee->user?->notify((new AttendanceRegularisationNotification(
            $employee->user->name,
            Carbon::parse($this->markDate)->format('d M Y'),
            'approved',
        ))->forRole('employee'));

        $this->showMarkModal = false;
        \Flux::toast("Attendance updated for {$employee->user->name} and recorded against your name.");
    }

    // ── Day history ──────────────────────────────────────────────────────────

    /** The person and date the Day history shows; null when it is closed. */
    #[Locked]
    public ?int $historyEmployeeId = null;

    #[Locked]
    public string $historyDate = '';

    /** Open one person's date: its timeline, every punch, the raw device log and what changed it. */
    public function openDayHistory(int $employeeId, string $date): void
    {
        abort_unless(Auth::user()->canApproveLeave(), 403);
        abort_unless(self::isDate($date) && $date <= Carbon::today()->toDateString(), 404);
        abort_unless(Auth::user()->coversEmployee(Employee::findOrFail($employeeId)), 403);

        $this->historyEmployeeId = $employeeId;
        $this->historyDate = $date;
    }

    /** The same person's previous or next date (never past today). */
    public function shiftHistoryDate(int $days): void
    {
        if ($this->historyEmployeeId === null || ! self::isDate($this->historyDate)) {
            return;
        }
        $date = Carbon::parse($this->historyDate)->addDays($days);
        if ($date->lte(Carbon::today())) {
            $this->historyDate = $date->toDateString();
        }
    }

    public function closeDayHistory(): void
    {
        $this->historyEmployeeId = null;
        $this->historyDate = '';
    }

    /**
     * The open Day history, or null — re-checked against the viewer's reach
     * on every render.
     *
     * @return array<string, mixed>|null
     */
    protected function dayHistory(): ?array
    {
        if ($this->historyEmployeeId === null || ! self::isDate($this->historyDate)) {
            return null;
        }
        $employee = Employee::with(['user', 'department', 'shift', 'exitRecord'])->find($this->historyEmployeeId);
        if (! $employee || ! Auth::user()->coversEmployee($employee)) {
            return null;
        }

        return ['employee' => $employee, 'date' => $this->historyDate]
            + app(AttendanceRegister::class)->history($employee, Carbon::parse($this->historyDate));
    }

    // ── Employee 360 Drawer ──────────────────────────────────────────────────
    public ?int $drawerEmployeeId = null;

    /** @var array<string, mixed> */
    public array $drawer = [];

    public function openEmployeeDrawer(int $employeeId): void
    {
        abort_unless(Auth::user()->canApproveLeave(), 403);

        $employee = Employee::with(['user', 'department', 'jobTitle', 'manager', 'office', 'shift'])
            ->findOrFail($employeeId);

        abort_unless(Auth::user()->coversEmployee($employee), 403);

        $today = Carbon::today();
        $monthStart = $today->copy()->startOfMonth();
        $month = Attendance::where('employee_id', $employee->id)
            ->whereBetween('date', [$monthStart->toDateString(), $today->toDateString()])
            ->orderByDesc('date')
            ->get();

        $present = $month->whereNotNull('check_in')->count();
        $late = $month->where('is_late', true)->count();
        $onTimePct = $present > 0 ? round(($present - $late) / $present * 100) : 100;
        // The one attendance % (QA-F-079), month to date.
        $rate = app(AttendanceRateService::class)->forEmployee($employee, $monthStart, $today);
        $presentPct = $rate['percent'];

        $todayAtt = $month->firstWhere(fn ($a) => $a->date->isToday());
        $stdMin = (int) round((float) ($employee->shift->standard_hours ?? 9) * 60);
        $onBreak = $todayAtt
            ? BreakLog::where('attendance_id', $todayAtt->id)->whereNull('break_end')->exists()
            : false;

        $rawPunches = AttendancePunch::where('employee_id', $employee->id)
            ->whereDate('punch_date', $today->toDateString())
            ->orderBy('punched_at')
            ->get();

        // ONE processed timeline from the shared PunchTimeline engine — the
        // single source of truth the employee page also renders from. It merges
        // duplicates/device conflicts, pairs validated sessions and annotates
        // every raw event for the audit view. Worked/break come from these
        // validated sessions, NOT the engine's summary (which mis-pairs this
        // device). The summary is only the fallback when no punches synced.
        $summary = AttendanceDailySummary::where('employee_id', $employee->id)
            ->whereDate('date', $today->toDateString())
            ->first();
        $engineSynced = $summary && $summary->synced_at;
        $processed = app(PunchTimeline::class)->process($rawPunches, $today, $summary);

        if ($rawPunches->isNotEmpty()) {
            $stillInside = $processed['live'];
            $workedMin = (int) $processed['working_minutes'];
            $breakMin = (int) $processed['break_minutes'];
            $todayIn = $processed['first_in'];
            $todayOut = $processed['last_out'];
            // Show the engine's punch count when it's higher (a sync gap), so the
            // "partial" note still fires; otherwise the count we actually paired.
            $punchCount = max((int) $processed['raw_count'], $engineSynced ? (int) $summary->raw_punch_count : 0);
        } elseif ($engineSynced) {
            $stillInside = ((int) $summary->raw_punch_count) % 2 === 1;
            // No punch stream: worked comes from the calculator below, never
            // from an engine figure computed some other way.
            $workedMin = 0;
            $breakMin = (int) $summary->break_minutes;
            $todayIn = $summary->first_punch?->toImmutable()->userTime();
            $todayOut = $stillInside ? null : $summary->last_punch?->toImmutable()->userTime();
            $punchCount = (int) $summary->raw_punch_count;
        } else {
            $stillInside = false;
            $breakMin = (int) ($todayAtt->break_minutes ?? 0);
            $workedMin = 0;   // from the calculator below (breaks never deducted)
            $todayIn = $todayAtt?->check_in?->toImmutable()->userTime();
            $todayOut = $todayAtt?->check_out?->toImmutable()->userTime();
            $punchCount = 0;
        }

        // Pulse v3.1 — worked = first in → final out (breaks not deducted,
        // regularised days use their corrected times); overtime = approved only.
        $calcDay = ($todayAtt || $rawPunches->isNotEmpty())
            ? app(AttendanceCalculator::class)->forDay($employee, $today, $todayAtt, $rawPunches)
            : null;
        if ($calcDay) {
            $workedMin = $calcDay->workedMinutes;
            $breakMin = $calcDay->breakMinutes;
        }
        $approvedOtMin = $calcDay?->approvedOtMinutes ?? 0;

        // One status for the badge: the shared resolver, never "no check-out
        // means working" and never a stray/duplicate/wrong-day punch deciding.
        $dayStatus = $calcDay ? app(AttendanceStatusResolver::class)->describe($calcDay, $todayAtt) : null;

        $this->drawer = [
            'name' => $employee->user?->name ?? '—',
            'photo' => $employee->photo,
            'code' => $employee->employee_id ?? ($employee->employee_code ? 'PIN '.$employee->employee_code : '—'),
            'department' => $employee->department?->name ?? '—',
            'designation' => $employee->jobTitle?->name ?? $employee->jobTitle?->title ?? '—',
            'manager' => $employee->manager?->name ?? '—',
            'office' => $employee->office?->name ?? '—',
            'attendance_pct' => $presentPct,
            'on_time_pct' => $onTimePct,
            'score' => (int) round($onTimePct * 0.6 + ($rate['exact'] ?? 100) * 0.4),
            'late_count' => $late,
            'leave_balance' => LeaveBalance::where('employee_id', $employee->id)
                ->where('year', app(LeaveYearResolver::class)->legacyYearFor())->get()
                ->sum(fn ($b) => $b->available() + (float) ($b->comp_off_credits ?? 0)),
            'status' => match ($dayStatus['state'] ?? AttendanceStatusResolver::NOT_IN) {
                AttendanceStatusResolver::WORKING => 'Working',
                AttendanceStatusResolver::ON_BREAK => 'On Break',
                AttendanceStatusResolver::COMPLETED => 'Completed',
                AttendanceStatusResolver::MISSING_CHECKOUT => 'Missing Checkout',
                default => 'Not In',
            },
            'out_note' => match (true) {
                ($dayStatus['live'] ?? false) => 'live',
                ($dayStatus['state'] ?? null) === AttendanceStatusResolver::MISSING_CHECKOUT => 'missing',
                default => '—',
            },
            'today' => ($todayAtt || $engineSynced || $rawPunches->isNotEmpty()) ? [
                'in' => $todayIn,
                'out' => $todayOut,
                'worked' => intdiv($workedMin, 60).'h '.($workedMin % 60).'m',
                'break' => $breakMin,
                'overtime' => $approvedOtMin > 0
                    ? intdiv($approvedOtMin, 60).'h '.($approvedOtMin % 60).'m'
                    : '0m',
                'mode' => $todayAtt?->work_mode ?? 'office',
                'is_late' => (bool) ($todayAtt?->is_late ?? ($engineSynced && $summary->late_minutes > 0)),
                'device' => $rawPunches->pluck('device_serial')->filter()->unique()->implode(', ') ?: ($engineSynced ? $summary->device_serial : null),
                'location' => $rawPunches->pluck('location')->filter()->unique()->implode(', ') ?: ($employee->office?->name ?? null),
            ] : null,
            'punch_count' => $punchCount,
            'punches_partial' => $engineSynced && $rawPunches->count() < $punchCount,
            // Processed timeline (what employees see) — validated IN/OUT only.
            'punches' => collect($processed['nodes'])->map(fn ($n) => [
                'time' => $n['time'],
                'dir' => $n['dir'],
                'type' => $n['type'],
                'method' => $n['method_label'],
                'guidance' => $n['guidance'] ?? null,
                'icon' => $n['method_icon'] ?? 'clock',
            ])->all(),
            'sessions' => $processed['sessions'],
            'duplicate_count' => (int) $processed['duplicate_count'],
            'conflict_count' => (int) $processed['conflict_count'],
            'needs_regularization' => (bool) $processed['needs_regularization'],
            // Raw device log (HR/admin audit only) — every event, annotated.
            'raw_punches' => $processed['raw_events'],
            'late_history' => $month->where('is_late', true)->take(5)->map(fn ($a) => [
                'date' => $a->date->format('d M'), 'mins' => (int) ($a->late_minutes ?? 0),
            ])->values()->all(),
            'break_history' => $month->filter(fn ($a) => (int) ($a->break_minutes ?? 0) > 0)->take(5)->map(fn ($a) => [
                'date' => $a->date->format('d M'), 'mins' => (int) $a->break_minutes,
            ])->values()->all(),
            'history' => $month->take(7)->map(fn ($a) => [
                'date' => $a->date->format('d M'),
                'in' => $a->check_in?->toImmutable()->userTime(),
                'out' => $a->check_out?->toImmutable()->userTime(),
                'hours' => app(AttendanceCalculator::class)->workedHours($a),
                'status' => $a->status,
            ])->values()->all(),
            // Week-by-week rollup (this month) for the drawer's Weekly tab.
            'weekly_history' => $month
                ->groupBy(fn ($a) => $a->date->copy()->startOfWeek(Carbon::MONDAY)->format('Y-m-d'))
                ->map(function ($rows, $weekStart) {
                    $ws = Carbon::parse($weekStart);

                    return [
                        'label' => $ws->format('d M').' – '.$ws->copy()->addDays(6)->format('d M'),
                        'present' => $rows->whereNotNull('check_in')->count(),
                        'hours' => round($rows->sum(fn ($a) => app(AttendanceCalculator::class)->workedHours($a)), 1),
                        'late' => $rows->where('is_late', true)->count(),
                    ];
                })->sortKeysDesc()->values()->take(6)->all(),
            'pending' => AttendanceRegularisation::where('employee_id', $employee->id)
                ->where('status', 'pending')->with('claimer')->orderByDesc('work_date')->get()
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'date' => Carbon::parse($r->work_date)->toImmutable()->userDate(),
                    'window' => $r->requestedWindowLabel(),
                    'reason' => $r->reason,
                    'stage' => $r->stageLabel(),
                    'handled_by' => app(ClaimLockService::class)->heldByOther($r, Auth::id()) ? $r->claimer?->name : null,
                ])->all(),
        ];
        $this->drawerEmployeeId = $employeeId;
    }

    /** Refresh the open drawer after a regularisation was edited or deleted. */
    protected function afterRegularisationManaged(): void
    {
        if ($this->drawerEmployeeId) {
            $this->openEmployeeDrawer($this->drawerEmployeeId);
        }
    }

    public function closeDrawer(): void
    {
        $this->drawerEmployeeId = null;
        $this->drawer = [];
    }

    /** One-click approve from the drawer; rejection goes via the review modal (comment required). */
    public function quickApproveRegularisation(int $id): void
    {
        // Regularisations are decided by HR ("Approve Regularisations (HR)").
        abort_unless(Auth::user()->canApproveRegularisations(), 403);

        $request = AttendanceRegularisation::with('employee.user')->findOrFail($id);
        abort_unless($request->employee && Auth::user()->coversEmployee($request->employee), 403);
        if ($request->status !== 'pending') {
            return;
        }

        // Claim-lock: another HR is actively handling this request.
        if (app(ClaimLockService::class)->heldByOther($request, Auth::id())) {
            \Flux::toast('Being handled by '.($request->claimer?->name ?? 'another HR admin').' — no action needed.', variant: 'warning');

            return;
        }

        try {
            app(AttendanceService::class)->approveRegularisation($request, Auth::id());
        } catch (\DomainException $e) {
            app(ClaimLockService::class)->release($request);
            \Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }
        app(ClaimLockService::class)->release($request);
        $request->refresh();

        \Flux::toast('Regularisation approved — hours & attendance updated.');
        app(RegularisationNotices::class)->decided($request);

        if ($this->drawerEmployeeId) {
            $this->openEmployeeDrawer($this->drawerEmployeeId); // refresh drawer data
        }
    }

    public function openReviewModal(int $id): void
    {
        abort_unless(Auth::user()->canApproveRegularisations(), 403);

        $this->activeRequest = AttendanceRegularisation::with('employee.user', 'attendance', 'reviewer', 'claimer')->findOrFail($id);
        abort_unless($this->activeRequest->employee && Auth::user()->coversEmployee($this->activeRequest->employee), 403);

        // Claim-lock: first in-scope HR to open a pending request claims it;
        // anyone else is told who's on it instead of getting the modal.
        if ($this->activeRequest->status === 'pending') {
            if (! app(ClaimLockService::class)->claim($this->activeRequest, Auth::id())) {
                \Flux::toast('Being handled by '.($this->activeRequest->claimer?->name ?? 'another HR admin').' — no action needed.', variant: 'warning');
                $this->activeRequest = null;

                return;
            }
        }

        $this->reviewComment = '';
        $this->regularisationLocked = false;
        $this->lockedByName = '';
        $this->overrideIntended = $this->activeRequest->status !== 'pending' && Auth::user()->canManageEmployees();

        // Warn HR if this was previously approved by Super Admin
        if (
            $this->activeRequest->status === 'approved'
            && $this->activeRequest->reviewer
            && $this->activeRequest->reviewer->isSuperAdmin()
            && Auth::user()->isHrAdmin()
        ) {
            $this->regularisationLocked = true;
            $this->lockedByName = $this->activeRequest->reviewer->name;
        }

        $this->showReviewModal = true;
    }

    public function approveRegularisation()
    {
        if (! $this->activeRequest) {
            return;
        }

        try {
            $attendance = app(AttendanceService::class)->approveRegularisation(
                $this->activeRequest,
                Auth::id(),
                $this->reviewComment ?: null,
            );
        } catch (\DomainException $e) {
            $this->addError('reviewComment', $e->getMessage());

            return;
        }
        $this->activeRequest->refresh();

        if ($attendance) {
            \Flux::toast('Regularisation request approved.');
        } else {
            \Flux::toast($this->activeRequest->status === 'pending'
                ? 'Approved at your stage — now awaiting '.$this->activeRequest->stageLabel().'.'
                : 'Regularisation updated.');
        }

        app(RegularisationNotices::class)->decided($this->activeRequest);

        app(ClaimLockService::class)->release($this->activeRequest);
        $this->showReviewModal = false;
        $this->activeRequest = null;
    }

    /** Close the review modal without deciding — releases this HR's claim. */
    public function closeReviewModal(): void
    {
        if ($this->activeRequest && (int) $this->activeRequest->claimed_by === Auth::id()) {
            app(ClaimLockService::class)->release($this->activeRequest);
        }

        $this->showReviewModal = false;
        $this->activeRequest = null;
    }

    public function rejectRegularisation(): void
    {
        if (! $this->activeRequest) {
            return;
        }

        // HR cannot override Super Admin approved regularisation without a comment
        if ($this->regularisationLocked && empty(trim($this->reviewComment))) {
            $this->addError('reviewComment', 'A comment is required to override a Super Admin approved regularisation.');

            return;
        }

        $this->validate(['reviewComment' => 'required|string|min:5']);

        // Decided by someone else since this modal opened, and not a deliberate
        // override: leave it as they decided it.
        if ($this->activeRequest->fresh()?->status !== 'pending' && ! $this->overrideIntended) {
            $this->closeDecidedMeanwhile();

            return;
        }

        try {
            app(AttendanceService::class)->rejectRegularisation(
                $this->activeRequest, Auth::id(), $this->reviewComment,
                override: $this->overrideIntended,
            );
        } catch (\DomainException $e) {
            $this->closeDecidedMeanwhile($e->getMessage());

            return;
        }

        app(RegularisationNotices::class)->decided($this->activeRequest);

        app(ClaimLockService::class)->release($this->activeRequest);
        $this->showReviewModal = false;
        $this->activeRequest = null;
        \Flux::toast('Regularisation request rejected.');
    }

    private function closeDecidedMeanwhile(?string $message = null): void
    {
        app(ClaimLockService::class)->release($this->activeRequest);
        $this->showReviewModal = false;
        $this->activeRequest = null;
        \Flux::toast($message ?? 'This request was decided by someone else while you had it open — nothing was changed.', variant: 'warning');
    }

    /**
     * Scheduled working days (weekly offs excluded) covered by the active filter — 1 for a
     * single-day filter, the span for a range, capped at today so future days
     * don't inflate the "expected" denominator.
     */
    protected function filteredWorkingDays(): int
    {
        $today = Carbon::today();

        if ($this->rangeError() !== null) {
            return 0;
        }

        if ($this->date) {
            return app(WorkingDayResolver::class)->isWeeklyOff(Carbon::parse($this->date)) ? 0 : 1;
        }

        if ($this->dateFrom && $this->dateTo) {
            $from = Carbon::parse($this->dateFrom);
            $to = Carbon::parse($this->dateTo)->min($today);
            if ($to->lt($from)) {
                return 0;
            }

            return app(WorkingDayResolver::class)->weekdaysBetween($from, $to);
        }

        return 1;
    }

    /**
     * The raw punches behind a page of attendance rows, in time order and
     * keyed "employeeId|Y-m-d" — one query for the page. The status resolver
     * reads them instead of loading each row's punches itself.
     *
     * @param  array<int, Attendance>  $rows
     * @return Collection<string, Collection<int, AttendancePunch>>
     */
    protected function punchesFor(array $rows): Collection
    {
        if ($rows === []) {
            return collect();
        }

        $dates = collect($rows)->map(fn (Attendance $a) => $a->date->toDateString());

        return AttendancePunch::whereIn('employee_id', collect($rows)->pluck('employee_id')->unique()->all())
            ->whereBetween('punch_date', [$dates->min(), $dates->max()])
            ->orderBy('punched_at')
            ->get()
            ->groupBy(fn (AttendancePunch $p) => $p->employee_id.'|'.$p->punch_date->toDateString());
    }

    /**
     * What each filtered row means for an audit, read from its punches by the
     * shared PunchTimeline (the same sessions the drawer and My Attendance
     * show): a missed punch (no check-out on a past day, an automatic
     * punch-out, or an IN with no OUT before the next IN), how many breaks
     * (OUT to IN gaps between sessions), and duplicate scans. Null when the
     * filters cover more than AUDIT_ROW_LIMIT rows.
     *
     * @param  Builder<Attendance>  $query
     * @return array<int, array{missed: bool, breaks: int, duplicates: int}>|null
     */
    protected function auditIndex($query): ?array
    {
        if ((clone $query)->count() > self::AUDIT_ROW_LIMIT) {
            return null;
        }

        $rows = (clone $query)->get(['id', 'employee_id', 'date', 'check_in', 'check_out', 'is_auto_checkout']);
        $punches = $this->punchesFor($rows->all());
        $timeline = app(PunchTimeline::class);
        $today = Carbon::today()->toDateString();

        return $rows->mapWithKeys(function (Attendance $row) use ($punches, $timeline, $today) {
            $day = $punches->get($row->employee_id.'|'.$row->date->toDateString(), collect());

            return [$row->id => $this->auditOf($row, $day, $timeline, $today)];
        })->all();
    }

    /**
     * @param  Collection<int, AttendancePunch>  $day
     * @return array{missed: bool, breaks: int, duplicates: int, sessions: int, break_minutes: int}
     */
    protected function auditOf(?Attendance $row, Collection $day, PunchTimeline $timeline, string $today): array
    {
        $result = $day->isEmpty() || $row === null ? $timeline->emptyResult() : $timeline->process($day, Carbon::parse($row->date));
        $past = $row !== null && $row->date->toDateString() < $today;

        return [
            'missed' => $row !== null && ((bool) $row->is_auto_checkout
                || ($row->check_in && ! $row->check_out && $past && $day->isEmpty())
                || (bool) ($result['flags']['missing_out'] ?? false)
                || ($past && (bool) ($result['flags']['missing_checkout'] ?? false))),
            'breaks' => max(0, (int) $result['session_count'] - 1),
            'duplicates' => (int) ($result['flags']['duplicate'] ?? 0),
            'sessions' => (int) $result['session_count'],
            'break_minutes' => (int) $result['break_minutes'],
        ];
    }

    /**
     * One employee's complete punch log for the selected range: every day
     * (worked, absent, weekly off, holiday or on leave) with every punch, the
     * sessions and breaks the shared timeline reads from them, hours and the
     * audit flags. Null unless one employee and a valid range are chosen.
     *
     * @return array<string, mixed>|null
     */
    protected function employeePunchLog(): ?array
    {
        if ($this->filterEmployee === '' || $this->rangeError() !== null) {
            return null;
        }
        $reach = Auth::user()->accessibleEmployeeIds();
        $employee = Employee::with(['user', 'exitRecord', 'department'])->find((int) $this->filterEmployee);
        if (! $employee || ($reach !== null && ! in_array($employee->id, $reach, true))) {
            return null;
        }

        $single = (string) $this->date !== '';
        $start = Carbon::parse($single ? (string) $this->date : ($this->dateFrom ?: Carbon::now()->startOfWeek()->toDateString()))->startOfDay();
        $end = Carbon::parse($single ? (string) $this->date : ($this->dateTo ?: Carbon::today()->toDateString()))->startOfDay();
        $capped = $start->diffInDays($end) + 1 > self::PUNCH_LOG_MAX_DAYS;
        if ($capped) {
            $start = $end->copy()->subDays(self::PUNCH_LOG_MAX_DAYS - 1);
        }

        $rows = Attendance::where('employee_id', $employee->id)->whereBetween('date', [$start->toDateString(), $end->toDateString()])->get()
            ->keyBy(fn (Attendance $a) => $a->date->toDateString());
        $punches = AttendancePunch::where('employee_id', $employee->id)->whereBetween('punch_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('punched_at')->get()->groupBy(fn (AttendancePunch $p) => $p->punch_date->toDateString());
        $states = app(WorkingDayResolver::class)->classifyRange($employee, $start, $end);
        $timeline = app(PunchTimeline::class);
        $calculator = app(AttendanceCalculator::class);
        $today = Carbon::today()->toDateString();

        $days = collect($states)->map(function (array $state, string $date) use ($rows, $punches, $timeline, $calculator, $today) {
            $row = $rows->get($date);
            $raw = $punches->get($date, collect());
            $audit = $this->auditOf($row, $raw, $timeline, $today);
            $worked = $row?->check_in !== null;

            [$label, $tone] = match (true) {
                $worked && $state['state'] === WorkingDayResolver::WEEKLY_OFF => [WorkingDayResolver::WORKED_WEEKLY_OFF_LABEL, 'zinc'],
                $worked && (bool) $row->is_late => ['Late', 'amber'],
                $worked => [$row->status === 'remote' ? 'Remote' : 'Present', 'emerald'],
                $state['state'] === WorkingDayResolver::WEEKLY_OFF => [WorkingDayResolver::WEEKLY_OFF_LABEL, 'zinc'],
                $state['state'] === WorkingDayResolver::PUBLIC_HOLIDAY => ['Holiday', 'sky'],
                $state['state'] === WorkingDayResolver::MDL_SHUTDOWN => ['Company shutdown', 'sky'],
                $state['state'] === WorkingDayResolver::APPROVED_LEAVE => [$state['leave_days'] < 1 ? 'Half-day leave' : 'On leave', 'violet'],
                in_array($state['state'], [WorkingDayResolver::EMPLOYMENT_NOT_STARTED, WorkingDayResolver::EMPLOYMENT_ENDED], true) => ['Not employed', 'zinc'],
                $date > $today => ['Upcoming', 'zinc'],
                $date === $today => ['Not checked in', 'amber'],
                default => ['Absent', 'rose'],
            };

            return [
                'date' => $date,
                'label' => $label,
                'tone' => $tone,
                'check_in' => $row?->check_in?->toImmutable()->userTime(),
                'check_out' => $row?->check_out?->toImmutable()->userTime(),
                'late_minutes' => $row && $row->is_late ? (int) ($row->late_minutes ?? 0) : 0,
                'punches' => $raw->map(fn (AttendancePunch $p) => ['time' => $p->punched_at->toImmutable()->userTime(), 'direction' => $timeline->directionOf($p), 'source' => $p->source])->values()->all(),
                'breaks' => $audit['breaks'],
                'break_minutes' => (int) ($row?->break_minutes ?? $audit['break_minutes']),
                'hours' => $row ? $calculator->workedHours($row) : 0.0,
                'missed' => $audit['missed'],
                'duplicates' => $audit['duplicates'],
                'regularised' => (bool) ($row?->is_regularized),
            ];
        })->values();

        return [
            'employee' => $employee,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'capped' => $capped,
            'days' => $days->reverse()->values()->all(),
            'summary' => [
                'present' => $days->whereNotNull('check_in')->count(),
                'late' => $days->where('label', 'Late')->count(),
                'absent' => $days->where('label', 'Absent')->count(),
                'leave' => $days->whereIn('label', ['On leave', 'Half-day leave'])->count(),
                'missed' => $days->where('missed', true)->count(),
                'multiple_breaks' => $days->filter(fn (array $d) => $d['breaks'] >= 2)->count(),
                'punches' => $days->sum(fn (array $d) => count($d['punches'])),
                'hours' => round((float) $days->sum('hours'), 1),
            ],
        ];
    }

    /** @param Builder<Attendance> $query */
    protected function applyFilters($query): void
    {
        if ($this->search) {
            $search = $this->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('employee.user', fn ($q2) => $q2->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('employee', fn ($q2) => $q2->where('employee_id', 'like', '%'.$search.'%'));
            });
        }

        // The audit filters (missed punch, multiple breaks) are read from the
        // punches themselves and applied in render() through auditIndex().
        if ($this->status && ! in_array($this->status, self::AUDIT_STATUSES, true)) {
            $query->where('status', $this->status);
        }

        if (($ids = $this->filteredEmployeeIds()) !== null) {
            $query->whereIn('employee_id', $ids);
        }

        if ($this->rangeError() !== null) {
            $query->whereRaw('1 = 0');
        } elseif ($this->date) {
            $query->where('date', $this->date);
        } elseif ($this->dateFrom || $this->dateTo) {
            if ($this->dateFrom) {
                $query->where('date', '>=', $this->dateFrom);
            }
            if ($this->dateTo) {
                $query->where('date', '<=', $this->dateTo);
            }
        }
    }

    public function render()
    {
        abort_unless(Auth::user()->canApproveLeave(), 403);

        // Department/shift scope: HR with a scope only sees their employees.
        $scopeIds = Auth::user()->accessibleEmployeeIds();
        $scoped = fn ($q) => $q->when($scopeIds !== null, fn ($qq) => $qq->whereIn('employee_id', $scopeIds));

        // Exclude offboarded (inactive/archived) employees from the live roster —
        // their biometric card is released on exit and they should not surface here.
        // office / exitRecord / shift / activeBreak are read by the status of
        // every row; loading them here keeps the page at a fixed query count.
        $query = Attendance::query()->with('employee.user', 'employee.office', 'employee.exitRecord', 'employee.shift', 'employee.department', 'activeBreak')
            ->whereHas('employee.user')
            ->whereHas('employee', fn ($q) => $q->whereNotIn('status', ['inactive', 'archived']));
        $scoped($query);

        $this->applyFilters($query);

        // The banner previews a few; its drawer lists the oldest PENDING_LIST_LIMIT
        // (the Command Center queue holds the rest). The count is the true total.
        $pendingQuery = $scoped(
            AttendanceRegularisation::where('status', 'pending')
                ->with(['employee.user', 'attendance'])
                ->whereHas('employee.user')
        );
        $pendingRegularisationCount = (clone $pendingQuery)->count();
        $pendingRegularisations = $pendingQuery->orderBy('work_date')->orderBy('id')->limit(self::PENDING_LIST_LIMIT)->get();

        // KPI stats recompute from the SAME filtered dataset the table shows —
        // not a fixed "today" snapshot. Change the date/range/status/search and
        // every card recomputes (present, absent, late, on-time, WFH).
        $narrowed = $this->filteredEmployeeIds();
        $totalActive = Employee::where('status', 'active')
            ->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))
            ->when($narrowed !== null, fn ($q) => $q->whereIn('id', $narrowed))
            ->count();

        $filtered = (clone $query)->get(['employee_id', 'date', 'check_in', 'is_late', 'work_mode']);

        // A present "slot" is one employee-day with a check-in on a scheduled
        // working day. Work on a weekly off is counted on its own — it is not
        // a scheduled day, so it never offsets an absence.
        $days = app(WorkingDayResolver::class);
        $slots = $filtered->whereNotNull('check_in')
            ->unique(fn ($a) => $a->employee_id.'|'.$a->date->toDateString());
        $weeklyOffWorked = $slots->filter(fn ($a) => $days->isWeeklyOff($a->date))->count();
        $present = $slots->count() - $weeklyOffWorked;
        $late = $filtered->where('is_late', true)->reject(fn ($a) => $days->isWeeklyOff($a->date))->count();
        $onTime = max(0, $present - $late);
        $wfh = $filtered->whereIn('work_mode', ['wfh', 'hybrid'])->count();

        // Expected slots = active employees × working days in the filtered span,
        // so "Absent" is meaningful for a single day and for a range.
        $workingDays = $this->filteredWorkingDays();
        $expectedSlots = $totalActive * $workingDays;
        $absent = max(0, $expectedSlots - $present);

        $stats = [
            'total' => $totalActive,
            'present' => $present,
            'absent' => $absent,
            'on_time' => $onTime,
            'late' => $late,
            'wfh' => $wfh,
            'weekly_off_worked' => $weeklyOffWorked,
            'present_pct' => $expectedSlots > 0 ? round(($present / $expectedSlots) * 100, 1) : 0,
            'absent_pct' => $expectedSlots > 0 ? round(($absent / $expectedSlots) * 100, 1) : 0,
            'late_pct' => $present > 0 ? round(($late / $present) * 100, 1) : 0,
        ];

        // Presence trend across the selected range (drives the overview chart).
        $trend = [];
        if ($this->rangeError() === null && (string) $this->date === '' && $this->dateFrom && $this->dateTo) {
            $byDay = $scoped(Attendance::whereBetween('date', [$this->dateFrom, $this->dateTo]))
                ->get(['date', 'is_late', 'employee_id'])
                ->groupBy(fn ($a) => $a->date->toDateString());
            foreach (CarbonPeriod::create($this->dateFrom, $this->dateTo) as $d) {
                $day = $byDay->get($d->toDateString(), collect());
                $trend[] = [
                    'label' => $d->format('d M'),
                    'present' => $day->count(),
                    'late' => $day->where('is_late', true)->count(),
                ];
            }
        }

        // Labels follow the reader's date-format preference.
        $rangeValid = $this->rangeError() === null;
        $weekLabel = $rangeValid && $this->dateFrom && $this->dateTo
            ? Carbon::parse($this->dateFrom)->toImmutable()->userShortDate().' – '.Carbon::parse($this->dateTo)->toImmutable()->userDate()
            : 'This week';
        $showingLabel = match (true) {
            ! $rangeValid => null,
            (string) $this->date !== '' => Carbon::parse($this->date)->toImmutable()->userDate(),
            $this->dateFrom !== '' && $this->dateTo !== '' => Carbon::parse($this->dateFrom)->toImmutable()->userDate().' – '.Carbon::parse($this->dateTo)->toImmutable()->userDate(),
            $this->dateFrom !== '' => 'From '.Carbon::parse($this->dateFrom)->toImmutable()->userDate(),
            $this->dateTo !== '' => 'Up to '.Carbon::parse($this->dateTo)->toImmutable()->userDate(),
            default => 'All dates',
        };

        $statusResolver = app(AttendanceStatusResolver::class);

        // Punch audit over the whole filtered set: the audit chips' counts and
        // the missed-punch / multiple-breaks filters.
        $audit = $this->auditIndex($query);
        if (in_array($this->status, self::AUDIT_STATUSES, true)) {
            $wanted = $this->status;
            $query->whereIn('id', $audit === null ? [] : array_keys(array_filter($audit, fn (array $a) => $wanted === 'missed_punch' ? $a['missed'] : $a['breaks'] >= 2)));
        }
        $auditCounts = $audit === null ? null : [
            'missed' => count(array_filter($audit, fn (array $a) => $a['missed'])),
            'multiple_breaks' => count(array_filter($audit, fn (array $a) => $a['breaks'] >= 2)),
            'with_breaks' => count(array_filter($audit, fn (array $a) => $a['breaks'] >= 1)),
            'duplicates' => count(array_filter($audit, fn (array $a) => $a['duplicates'] > 0)),
        ];

        // Newest date first; within a date, in order of arrival.
        $attendances = (clone $query)->latest('date')->orderBy('check_in')->orderBy('id')->paginate(15);
        // Every punch behind the rows on this page, in one query: the status
        // resolver and the Punches column both read it.
        $pagePunches = $this->punchesFor($attendances->items());
        $timeline = app(PunchTimeline::class);

        // Each row's day from the shared register (worked against the shift,
        // the timeline bar, missed punches), and a heading per date with the
        // totals of the whole filtered set on that date.
        $lines = app(AttendanceRegister::class)->forAttendances($attendances->items());
        $pageDates = collect($attendances->items())->map(fn (Attendance $a) => $a->date->toDateString())->unique()->values();
        $dayGroups = $pageDates->mapWithKeys(fn (string $date) => [$date => [
            'window' => AttendanceRegister::window(collect($lines)->filter(fn (array $l) => $l['date'] === $date)),
            'records' => 0, 'present' => 0, 'late' => 0, 'missed' => null,
        ]])->all();
        if ($pageDates->isNotEmpty()) {
            (clone $query)->setEagerLoads([])->whereIn('date', $pageDates->all())->get(['id', 'date', 'check_in', 'is_late'])
                ->groupBy(fn (Attendance $a) => $a->date->toDateString())
                ->each(function (Collection $rows, string $date) use (&$dayGroups, $audit) {
                    $dayGroups[$date] = [
                        'window' => $dayGroups[$date]['window'] ?? AttendanceRegister::window([]),
                        'records' => $rows->count(),
                        'present' => $rows->whereNotNull('check_in')->count(),
                        'late' => $rows->where('is_late', true)->count(),
                        'missed' => $audit === null ? null : $rows->filter(fn (Attendance $a) => $audit[$a->id]['missed'] ?? false)->count(),
                    ];
                });
        }

        return view('livewire.attendance.all-attendance', [
            'attendances' => $attendances,
            // Live / completed / missing-checkout for every row, from the shared resolver.
            // One resolver for the page, so its holiday / MDL / calendar lookups are shared by every row.
            'rowStatus' => collect($attendances->items())->mapWithKeys(fn (Attendance $a) => [
                $a->id => $statusResolver->forAttendance($a, $pagePunches->get($a->employee_id.'|'.$a->date->toDateString(), collect())),
            ])->all(),
            'punchesByDay' => $pagePunches->map(fn (Collection $punches) => $punches->map(fn (AttendancePunch $p) => [
                'time' => $p->punched_at->toImmutable()->userTime(),
                'direction' => $timeline->directionOf($p),
                'source' => $p->source,
                'excluded' => $p->excluded_at !== null,
            ])->values()->all())->all(),
            'audit' => $audit,
            'auditCounts' => $auditCounts,
            'punchLog' => $this->employeePunchLog(),
            'lines' => $lines,
            'dayGroups' => $dayGroups,
            // Suspected proxy attendance waiting for HR, per row (Punch Exceptions).
            'proxyFlags' => $pageDates->isEmpty() ? collect() : AttendanceException::suspectedProxy()->where('status', AttendanceException::STATUS_OPEN)
                ->whereIn('employee_id', collect($attendances->items())->pluck('employee_id')->unique()->all())
                ->whereIn('work_date', $pageDates->all())->get(['employee_id', 'work_date', 'signal'])
                ->groupBy(fn (AttendanceException $f) => $f->employee_id.'|'.$f->work_date->toDateString()),
            'dayHistory' => $this->dayHistory(),
            'rangeError' => $this->rangeError(),
            'showingLabel' => $showingLabel,
            'hasActiveFilters' => $this->hasActiveFilters(),
            'pendingRegularisations' => $pendingRegularisations,
            'pendingRegularisationCount' => $pendingRegularisationCount,
            // Recently decided requests HR may still correct or delete.
            'decidedRegularisations' => Auth::user()->canApproveRegularisations()
                ? $scoped(AttendanceRegularisation::whereIn('status', ['approved', 'rejected'])
                    ->with(['employee.user'])
                    ->whereHas('employee.user')
                    ->where('work_date', '>=', now()->subDays(45)->toDateString()))
                    ->latest('reviewed_at')->latest('id')->limit(15)->get()
                : collect(),
            'allEmployees' => Employee::with('user')->whereHas('user')
                ->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))
                ->orderBy('id')->get(),
            // Filter options, only from the viewer's own reach.
            'filterDepartments' => Department::whereIn('id', Employee::query()
                ->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))->whereNotNull('department_id')->distinct()->pluck('department_id'))
                ->orderBy('name')->get(['id', 'name']),
            'filterTeams' => DepartmentTeam::query()
                ->when($this->filterDepartment !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartment))
                ->whereIn('department_id', Employee::query()->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))->whereNotNull('department_id')->distinct()->pluck('department_id'))
                ->orderBy('name')->get(['id', 'name']),
            'filterEmployees' => Employee::with('user')->whereHas('user')
                ->whereNotIn('status', ['inactive', 'archived'])
                ->when($scopeIds !== null, fn ($q) => $q->whereIn('id', $scopeIds))
                ->when($this->filterDepartment !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartment))
                ->when($this->filterTeam !== '', fn ($q) => $q->whereIn('id', DepartmentTeamMember::where('department_team_id', (int) $this->filterTeam)->where('is_active', true)->pluck('employee_id')))
                ->get()->sortBy(fn ($e) => $e->user?->name)->values(),
            'stats' => $stats,
            'trend' => $trend,
            'weekLabel' => $weekLabel,
        ])->layout('layouts.app', ['title' => 'Employee Attendance']);
    }
}
