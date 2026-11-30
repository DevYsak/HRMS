<?php

namespace App\Livewire\Attendance;

use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\Employee;
use App\Services\Attendance\AttendanceExceptionService;
use App\Services\Attendance\ProxyAttendanceDetector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Attendance → Punch Exceptions (HR / admins): IN / OUT exceptions added for
 * a missed Face Recognition or ID card punch — add, list, undo — and the
 * suspected proxy attendance the detector raised, to confirm or dismiss.
 * Face recognition and ID card (ADMS) punches are never changed here.
 * Only the people the viewer's attendance reach covers.
 */
class PunchExceptions extends Component
{
    use WithPagination;

    public const PERMISSION = 'manage_attendance';

    public const TABS = ['exceptions' => 'IN / OUT exceptions', 'reports' => 'Employee reports', 'proxy' => 'Suspected proxy'];

    /** What each dialog outcome does. */
    private const OUTCOMES = ['undo', 'confirmed', 'dismissed', 'approve_report', 'reject_report', 'undo_report'];

    #[Url(except: 'exceptions')]
    public string $tab = 'exceptions';

    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** Proxy: open | confirmed | dismissed | all. Exceptions: applied | reverted | all. */
    #[Url(except: '')]
    public string $status = '';

    #[Url(except: '')]
    public string $signal = '';

    // Add IN / OUT exception
    public string $formEmployeeId = '';

    public string $formDate = '';

    public string $formDirection = 'in';

    public string $formTime = '';

    public string $formMethod = 'face';

    public string $formReason = '';

    // Undo an exception / review a proxy flag
    public ?int $actingId = null;

    public string $actingOutcome = '';

    public string $actingNote = '';

    public function mount(): void
    {
        $this->authorizeView();
        if (! array_key_exists($this->tab, self::TABS)) {
            $this->tab = 'exceptions';
        }
        $this->from = $this->validDate($this->from) ?? Carbon::today()->subDays(29)->toDateString();
        $this->to = $this->validDate($this->to) ?? Carbon::today()->toDateString();

        // From a day's History on Employees Attendance: ?add=1&employee=…&date=…
        if (request()->boolean('add')) {
            $this->openAdd((int) request()->integer('employee') ?: null, (string) request()->query('date', ''));
        }
    }

    public function updating(string $property): void
    {
        if (in_array($property, ['tab', 'from', 'to', 'search', 'status', 'signal'], true)) {
            $this->resetPage();
        }
        if ($property === 'tab') {
            $this->status = '';
            $this->signal = '';
        }
    }

    /** IN defaults to the missed Face recognition, OUT to the missed ID card. */
    public function updatedFormDirection(string $direction): void
    {
        $this->formMethod = $direction === 'out' ? 'id_card' : 'face';
    }

    public function openAdd(?int $employeeId = null, string $date = ''): void
    {
        $this->authorizeView();
        $this->reset(['formTime', 'formReason']);
        $this->formDirection = 'in';
        $this->formMethod = 'face';
        $this->formDate = $this->validDate($date) !== null && $date <= Carbon::today()->toDateString() ? $date : Carbon::today()->toDateString();
        $this->formEmployeeId = $employeeId && $this->inReach($employeeId) ? (string) $employeeId : '';
        $this->resetErrorBag();
        $this->modal('punch-exception-add')->show();
    }

    public function saveAdd(AttendanceExceptionService $service): void
    {
        $this->authorizeView();
        $this->validate([
            'formEmployeeId' => ['required', 'integer'],
            'formDate' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'formDirection' => ['required', 'in:in,out'],
            'formTime' => ['required', 'date_format:H:i'],
            'formMethod' => ['required', 'in:'.implode(',', array_keys(AttendanceException::METHODS))],
            'formReason' => ['required', 'string', 'min:5', 'max:2000'],
        ], [], ['formEmployeeId' => 'employee', 'formDate' => 'date', 'formTime' => 'time', 'formMethod' => 'missed punch', 'formReason' => 'reason']);

        $employee = Employee::with('user')->findOrFail((int) $this->formEmployeeId);
        try {
            $exception = $service->addPunch(Auth::user(), $employee, $this->formDate, $this->formDirection, $this->formTime, $this->formMethod, $this->formReason);
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\DomainException $e) {
            $this->addError('formTime', $e->getMessage());

            return;
        }

        $this->modal('punch-exception-add')->close();
        $this->tab = 'exceptions';
        \Flux::toast(strtoupper($exception->direction).' exception added for '.($employee->user?->name ?? 'the employee').' at '.$exception->punched_at->toImmutable()->userTime().'.', variant: 'success');
    }

    /** Open the undo (exception) or confirm / dismiss (proxy) dialog. */
    public function openAct(int $id, string $outcome): void
    {
        $this->authorizeView();
        $row = AttendanceException::with('employee')->findOrFail($id);
        abort_unless($row->employee && Auth::user()->coversEmployee($row->employee), 403);
        abort_unless(in_array($outcome, self::OUTCOMES, true), 404);

        $this->actingId = $row->id;
        $this->actingOutcome = $outcome;
        $this->actingNote = '';
        $this->resetErrorBag();
        $this->modal('punch-exception-act')->show();
    }

    public function saveAct(AttendanceExceptionService $service): void
    {
        $this->authorizeView();
        $this->validate(['actingNote' => ['required', 'string', 'min:5', 'max:2000']], [], ['actingNote' => 'note']);
        $row = AttendanceException::with('employee')->findOrFail((int) $this->actingId);

        try {
            if ($this->actingOutcome === 'undo') {
                $service->undo(Auth::user(), $row, $this->actingNote);
                $message = 'Exception undone — the punch it added was removed.';
            } elseif ($this->actingOutcome === 'approve_report') {
                $service->approveReport(Auth::user(), $row, $this->actingNote);
                $message = 'Report approved — the punch that was not theirs is set aside and the day recalculated.';
            } elseif ($this->actingOutcome === 'reject_report') {
                $service->rejectReport(Auth::user(), $row, $this->actingNote);
                $message = 'Report rejected — nothing changed.';
            } elseif ($this->actingOutcome === 'undo_report') {
                $service->undoReport(Auth::user(), $row, $this->actingNote);
                $message = 'Approval undone — the punch counts again.';
            } else {
                $service->review(Auth::user(), $row, $this->actingOutcome, $this->actingNote);
                $message = $this->actingOutcome === AttendanceException::STATUS_CONFIRMED ? 'Marked as proxy attendance.' : 'Flag dismissed.';
            }
        } catch (AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\DomainException $e) {
            $this->addError('actingNote', $e->getMessage());

            return;
        }

        $this->actingId = null;
        $this->modal('punch-exception-act')->close();
        \Flux::toast($message, variant: 'success');
    }

    /** Run the proxy check now over the last 7 days (it also runs every hour). */
    public function checkNow(ProxyAttendanceDetector $detector): void
    {
        $this->authorizeView();
        $result = $detector->scan(Carbon::today()->subDays(6), Carbon::today());
        $this->tab = 'proxy';
        \Flux::toast($result['created'] > 0 ? $result['created'].' new suspected proxy '.($result['created'] === 1 ? 'punch' : 'punches').' to review.' : 'No new suspected proxy attendance.',
            variant: $result['created'] > 0 ? 'warning' : 'success');
    }

    public function render()
    {
        $this->authorizeView();
        $reach = $this->reach();
        $from = $this->validDate($this->from) ?? Carbon::today()->subDays(29)->toDateString();
        $to = $this->validDate($this->to) ?? Carbon::today()->toDateString();
        $kind = match ($this->tab) {
            'proxy' => AttendanceException::KIND_SUSPECTED_PROXY,
            'reports' => AttendanceException::KIND_CARD_REPORT,
            default => AttendanceException::KIND_MISSED_PUNCH,
        };
        $search = trim($this->search);

        $rows = AttendanceException::query()
            ->with(['employee.user', 'employee.department', 'relatedEmployee.user', 'creator', 'reviewer', 'punch'])
            ->where('kind', $kind)
            ->whereBetween('work_date', [min($from, $to), max($from, $to)])
            ->when($reach !== null, fn ($q) => $q->whereIn('employee_id', $reach))
            ->when($this->status !== '' && $this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->when($this->tab === 'proxy' && $this->status === '', fn ($q) => $q->where('status', AttendanceException::STATUS_OPEN))
            ->when($this->tab === 'reports' && $this->status === '', fn ($q) => $q->where('status', AttendanceException::STATUS_REQUESTED))
            ->when($this->tab === 'proxy' && $this->signal !== '', fn ($q) => $q->where('signal', $this->signal))
            ->when($search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where(fn ($w) => $w->where('employee_id', 'like', "%{$search}%")
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")))))
            ->orderByDesc('work_date')->orderByDesc('punched_at')->orderByDesc('id')
            ->paginate(20);

        $openProxy = AttendanceException::suspectedProxy()->where('status', AttendanceException::STATUS_OPEN)
            ->when($reach !== null, fn ($q) => $q->whereIn('employee_id', $reach))->count();
        $openReports = AttendanceException::cardReports()->where('status', AttendanceException::STATUS_REQUESTED)
            ->when($reach !== null, fn ($q) => $q->whereIn('employee_id', $reach))->count();

        $formPunches = collect();
        if ($this->formEmployeeId !== '' && $this->validDate($this->formDate) !== null && $this->inReach((int) $this->formEmployeeId)) {
            $formPunches = AttendancePunch::where('employee_id', (int) $this->formEmployeeId)->where('punch_date', $this->formDate)
                ->orderBy('punched_at')->get();
        }

        return view('livewire.attendance.punch-exceptions', [
            'rows' => $rows,
            'openProxy' => $openProxy,
            'openReports' => $openReports,
            'employees' => Employee::with('user')->whereHas('user')->where('status', 'active')
                ->when($reach !== null, fn ($q) => $q->whereIn('id', $reach))->get()
                ->sortBy(fn (Employee $e) => $e->user?->name)->values(),
            'formPunches' => $formPunches,
            'acting' => $this->actingId ? AttendanceException::with(['employee.user', 'relatedEmployee.user', 'punch'])->find($this->actingId) : null,
        ])->layout('layouts.app', ['title' => 'Punch Exceptions']);
    }

    private function authorizeView(): void
    {
        abort_unless(Auth::user()?->hasPermission(self::PERMISSION), 403);
    }

    /** @return array<int, int>|null */
    private function reach(): ?array
    {
        return Auth::user()->accessibleEmployeeIds(self::PERMISSION);
    }

    private function inReach(int $employeeId): bool
    {
        $reach = $this->reach();

        return $reach === null || in_array($employeeId, $reach, true);
    }

    private function validDate(string $value): ?string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }
}
