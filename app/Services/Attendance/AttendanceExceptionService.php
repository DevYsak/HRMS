<?php

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\AttendanceRegularisation;
use App\Models\Employee;
use App\Models\User;
use App\Services\Audit\AuditService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * IN / OUT punch exceptions HR or an admin adds when an employee missed the
 * Face Recognition or ID card punch, and the review of suspected proxy
 * attendance (ProxyAttendanceDetector).
 *
 * Additive only: the device punches (face, ID card, ADMS) are never edited
 * or removed. An exception writes ONE punch with source "exception" and the
 * method that was missed; the day is then rebuilt through the same
 * AttendanceDayRebuilder every sync uses, so the timeline pairs it with the
 * real punches (an OUT exception at 13:00 between two Face INs closes the
 * morning session). Undoing it removes only that punch. A proxy review never
 * changes attendance — HR corrects the day with the usual tools if needed.
 *
 * Who: manage_attendance (HR, directors, super admins), for employees in
 * their reach.
 */
class AttendanceExceptionService
{
    public const PERMISSION = 'manage_attendance';

    public function __construct(private readonly ShiftResolver $shifts) {}

    /**
     * Add an IN or OUT punch for a missed face / ID card punch.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function addPunch(User $actor, Employee $employee, string $date, string $direction, string $time, string $method, string $reason): AttendanceException
    {
        $this->authorize($actor, $employee);

        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException('Give a reason of at least 5 characters.');
        }
        if (! in_array($direction, ['in', 'out'], true)) {
            throw new \DomainException('Choose IN or OUT.');
        }
        if (! array_key_exists($method, AttendanceException::METHODS)) {
            throw new \DomainException('Choose the punch that was missed: face recognition or ID card.');
        }

        $day = Carbon::parse($date)->startOfDay();
        $at = Carbon::parse($day->toDateString().' '.$time);
        // A night shift's OUT after midnight belongs to the shift's start date.
        $shift = $this->shifts->resolve($employee, $day->toDateString());
        if ($shift?->crossesMidnight() && $at->lt($shift->start)) {
            $at->addDay();
        }
        if ($at->gt(Carbon::now())) {
            throw new \DomainException('An exception cannot be in the future.');
        }
        if (AttendancePunch::where('employee_id', $employee->id)->where('punched_at', $at)->exists()) {
            throw new \DomainException('There is already a punch at '.$at->toImmutable()->userTime().' — choose another time.');
        }

        return DB::transaction(function () use ($actor, $employee, $day, $at, $direction, $method, $reason) {
            // Remembered so an undo can take away a day row only this exception made.
            $createdRow = ! Attendance::where('employee_id', $employee->id)->where('date', $day->toDateString())->exists();

            $punch = AttendancePunch::create([
                'employee_id' => $employee->id,
                'employee_code' => $employee->employee_code,
                'punched_at' => $at,
                'punch_date' => $day->toDateString(),
                'method' => $method,
                'direction' => $direction,
                'verify_raw' => AttendanceException::PUNCH_SOURCE,
                'source' => AttendanceException::PUNCH_SOURCE,
            ]);

            $exception = AttendanceException::create([
                'employee_id' => $employee->id,
                'work_date' => $day->toDateString(),
                'kind' => AttendanceException::KIND_MISSED_PUNCH,
                'direction' => $direction,
                'punched_at' => $at,
                'method' => $method,
                'attendance_punch_id' => $punch->id,
                'reason' => $reason,
                'status' => AttendanceException::STATUS_APPLIED,
                'created_by' => $actor->id,
                'evidence' => ['created_row' => $createdRow],
            ]);

            $this->refreshDay($employee, $day);

            app(AuditService::class)->event('ATTENDANCE_PUNCH_EXCEPTION_ADDED', AuditService::ATTENDANCE, $exception,
                new: ['date' => $day->toDateString(), 'direction' => strtoupper($direction), 'time' => $at->format('H:i'), 'missed' => $exception->methodLabel()],
                reason: $reason, subjectEmployeeId: $employee->id, actor: $actor);

            return $exception;
        });
    }

    /**
     * Undo an exception: remove the punch it added and rebuild the day.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function undo(User $actor, AttendanceException $exception, string $reason): void
    {
        $this->authorize($actor, $exception->employee);
        if ($exception->kind !== AttendanceException::KIND_MISSED_PUNCH || $exception->status !== AttendanceException::STATUS_APPLIED) {
            throw new \DomainException('Only an applied IN / OUT exception can be undone.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException('Give a reason of at least 5 characters.');
        }

        DB::transaction(function () use ($actor, $exception, $reason) {
            // Only the exception's own punch — a device punch is never removed.
            $exception->punch()->where('source', AttendanceException::PUNCH_SOURCE)->delete();
            $exception->update(['status' => AttendanceException::STATUS_REVERTED, 'attendance_punch_id' => null,
                'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $reason]);

            $row = $this->refreshDay($exception->employee, Carbon::parse($exception->work_date));

            // The exception was the day's only IN and made the day's row: with
            // it gone nothing real is left behind the row, so it goes too.
            $attendance = $row['attendance'] ?? null;
            if (($exception->evidence['created_row'] ?? false) && $attendance instanceof Attendance && $row['skip'] === 'no valid Face IN'
                && $attendance->breakLogs()->doesntExist() && AttendanceRegularisation::where('attendance_id', $attendance->id)->doesntExist()) {
                $attendance->delete();
            }

            app(AuditService::class)->event('ATTENDANCE_PUNCH_EXCEPTION_UNDONE', AuditService::ATTENDANCE, $exception,
                old: ['direction' => strtoupper((string) $exception->direction), 'time' => $exception->punched_at?->format('H:i')],
                reason: $reason, subjectEmployeeId: $exception->employee_id, actor: $actor);
        });
    }

    /**
     * Confirm or dismiss a suspected proxy punch. Attendance is not changed.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function review(User $actor, AttendanceException $flag, string $outcome, string $note): void
    {
        $this->authorize($actor, $flag->employee);
        if ($flag->kind !== AttendanceException::KIND_SUSPECTED_PROXY) {
            throw new \DomainException('Only a suspected proxy punch is reviewed.');
        }
        if (! in_array($outcome, [AttendanceException::STATUS_CONFIRMED, AttendanceException::STATUS_DISMISSED], true)) {
            throw new \DomainException('Confirm or dismiss the flag.');
        }
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw new \DomainException('Add a note of at least 5 characters.');
        }

        $flag->update(['status' => $outcome, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);

        app(AuditService::class)->event($outcome === AttendanceException::STATUS_CONFIRMED ? 'ATTENDANCE_PROXY_CONFIRMED' : 'ATTENDANCE_PROXY_DISMISSED',
            AuditService::ATTENDANCE, $flag,
            new: ['date' => $flag->work_date?->toDateString(), 'signal' => $flag->signal, 'related_employee_id' => $flag->related_employee_id],
            reason: $note, subjectEmployeeId: $flag->employee_id, actor: $actor);
    }

    /**
     * An employee reports an ID card OUT punched with a colleague — their IN
     * is always their own face. Nothing changes until HR approves.
     *
     *  - colleague_used_my_card: the ID card OUT on my record (picked from my
     *    card punches that day) is not mine; optionally, when I really left.
     *  - used_colleague_card: I punched OUT at $time with a colleague's card,
     *    so the OUT is on their record and missing from mine.
     *
     * @throws \DomainException
     */
    public function reportCardUse(User $reporter, string $date, string $case, int $colleagueId, ?int $punchId, ?string $time, ?string $actualOut, string $note): AttendanceException
    {
        $employee = $reporter->employee;
        if ($employee === null) {
            throw new \DomainException('Only an employee can report their own punches.');
        }
        if (! array_key_exists($case, AttendanceException::CARD_CASES)) {
            throw new \DomainException('Choose what happened.');
        }
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw new \DomainException('Tell HR what happened in at least 5 characters.');
        }

        $day = Carbon::parse($date)->startOfDay();
        if ($day->gt(Carbon::today()) || $day->lt(Carbon::today()->subDays(AttendanceException::REPORT_WINDOW_DAYS))) {
            throw new \DomainException('Report a day from the last '.AttendanceException::REPORT_WINDOW_DAYS.' days.');
        }
        $colleague = Employee::with('user')->find($colleagueId);
        if ($colleague === null || $colleague->id === $employee->id || $colleague->user === null) {
            throw new \DomainException('Choose the colleague.');
        }

        if ($case === 'colleague_used_my_card') {
            $punch = $punchId ? AttendancePunch::where('id', $punchId)->where('employee_id', $employee->id)->where('punch_date', $day->toDateString())->first() : null;
            if ($punch === null || ! in_array($punch->method, ProxyAttendanceDetector::CARD_METHODS, true)
                || in_array($punch->source, ProxyAttendanceDetector::NON_DEVICE_SOURCES, true) || $punch->excluded_at !== null) {
                throw new \DomainException('Choose the ID card punch that was not yours.');
            }
            $at = $punch->punched_at->copy();
            $actualOut = $actualOut !== null && $actualOut !== '' ? Carbon::parse($day->toDateString().' '.$actualOut)->format('H:i') : null;
            if ($actualOut !== null && Carbon::parse($day->toDateString().' '.$actualOut)->gt(Carbon::now())) {
                throw new \DomainException('The time you left cannot be in the future.');
            }
        } else {
            if ($time === null || $time === '') {
                throw new \DomainException('Give the time you punched OUT.');
            }
            $at = Carbon::parse($day->toDateString().' '.$time);
            if ($at->gt(Carbon::now())) {
                throw new \DomainException('The time cannot be in the future.');
            }
            $punch = null;
            $actualOut = null;
        }

        $open = AttendanceException::cardReports()->where('employee_id', $employee->id)->where('work_date', $day->toDateString())
            ->where('punched_at', $at)->whereIn('status', [AttendanceException::STATUS_REQUESTED, AttendanceException::STATUS_APPROVED])->exists();
        if ($open) {
            throw new \DomainException('You have already reported this punch.');
        }

        $report = AttendanceException::create([
            'employee_id' => $employee->id,
            'work_date' => $day->toDateString(),
            'kind' => AttendanceException::KIND_CARD_REPORT,
            'direction' => 'out',
            'method' => 'id_card',
            'punched_at' => $at,
            'related_employee_id' => $colleague->id,
            'attendance_punch_id' => $punch?->id,
            'evidence' => ['case' => $case, 'actual_out' => $actualOut],
            'reason' => $note,
            'status' => AttendanceException::STATUS_REQUESTED,
            'created_by' => $reporter->id,
        ]);

        app(AuditService::class)->event('ATTENDANCE_CARD_USE_REPORTED', AuditService::ATTENDANCE, $report,
            new: ['date' => $day->toDateString(), 'case' => $case, 'time' => $at->format('H:i'), 'colleague_id' => $colleague->id, 'actual_out' => $actualOut],
            reason: $note, subjectEmployeeId: $employee->id, actor: $reporter);

        return $report;
    }

    /**
     * HR approves an employee's ID card report. The punch that is not the
     * employee's own is set aside (excluded — never deleted) and their real
     * OUT is added as an exception:
     *  - colleague_used_my_card: my card punch is excluded; the time I really
     *    left, if given, is added as my OUT;
     *  - used_colleague_card: the colleague's ID card punch near that time is
     *    excluded from their record, and the OUT is added to mine.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function approveReport(User $actor, AttendanceException $report, string $note): AttendanceException
    {
        $this->assertOpenReport($report);
        $this->authorize($actor, $report->employee);
        $case = $report->cardCase();
        if ($case === 'used_colleague_card') {
            $this->authorize($actor, $report->relatedEmployee);
        }
        $note = $this->assertNote($note);

        return DB::transaction(function () use ($actor, $report, $case, $note) {
            $day = Carbon::parse($report->work_date);
            $colleagueName = $report->relatedEmployee?->user?->name ?? 'a colleague';
            $reporterName = $report->employee?->user?->name ?? 'the employee';
            $exception = null;
            $excludedId = null;

            if ($case === 'colleague_used_my_card') {
                $punch = $report->punch;
                if ($punch !== null && $punch->excluded_at === null) {
                    $this->exclude($punch, 'ID card OUT punched by '.$colleagueName.' (reported by '.$reporterName.')', $report);
                    $excludedId = $punch->id;
                }
                $actualOut = $report->evidence['actual_out'] ?? null;
                $exception = $actualOut
                    ? $this->addPunch($actor, $report->employee, $day->toDateString(), 'out', $actualOut, 'id_card', 'Real OUT — '.$colleagueName.' punched with this ID card. '.$note)
                    : null;
                if ($exception === null) {
                    $this->refreshDay($report->employee, $day);
                }
            } else {
                $theirs = AttendancePunch::where('employee_id', $report->related_employee_id)->where('punch_date', $day->toDateString())
                    ->whereIn('method', ProxyAttendanceDetector::CARD_METHODS)->whereNull('excluded_at')
                    ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', ProxyAttendanceDetector::NON_DEVICE_SOURCES))
                    ->whereBetween('punched_at', [$report->punched_at->copy()->subMinutes(3), $report->punched_at->copy()->addMinutes(3)])
                    ->get()->sortBy(fn (AttendancePunch $p) => abs($p->punched_at->diffInSeconds($report->punched_at, true)))->first();
                if ($theirs !== null) {
                    $this->exclude($theirs, 'Punched by '.$reporterName.' with this ID card (reported by '.$reporterName.')', $report);
                    $excludedId = $theirs->id;
                    $this->refreshDay($report->relatedEmployee, $day);
                }
                $exception = $this->addPunch($actor, $report->employee, $day->toDateString(), 'out', $report->punched_at->format('H:i:s'), 'id_card',
                    'Punched OUT with '.$colleagueName.'\'s ID card. '.$note);
            }

            $report->update(['status' => AttendanceException::STATUS_APPROVED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note,
                'evidence' => array_merge($report->evidence ?? [], ['exception_id' => $exception?->id, 'excluded_punch_id' => $excludedId])]);

            app(AuditService::class)->event('ATTENDANCE_CARD_USE_APPROVED', AuditService::ATTENDANCE, $report,
                new: ['case' => $case, 'excluded_punch_id' => $excludedId, 'out_exception_id' => $exception?->id],
                reason: $note, subjectEmployeeId: $report->employee_id, actor: $actor);

            return $report->fresh();
        });
    }

    /**
     * HR rejects an employee's ID card report. Nothing changes.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function rejectReport(User $actor, AttendanceException $report, string $note): void
    {
        $this->assertOpenReport($report);
        $this->authorize($actor, $report->employee);
        $note = $this->assertNote($note);

        $report->update(['status' => AttendanceException::STATUS_REJECTED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
        app(AuditService::class)->event('ATTENDANCE_CARD_USE_REJECTED', AuditService::ATTENDANCE, $report,
            reason: $note, subjectEmployeeId: $report->employee_id, actor: $actor);
    }

    /**
     * Undo an approved ID card report: the set-aside punch counts again and
     * the OUT it added is removed.
     *
     * @throws AuthorizationException
     * @throws \DomainException
     */
    public function undoReport(User $actor, AttendanceException $report, string $note): void
    {
        if ($report->kind !== AttendanceException::KIND_CARD_REPORT || $report->status !== AttendanceException::STATUS_APPROVED) {
            throw new \DomainException('Only an approved report can be undone.');
        }
        $this->authorize($actor, $report->employee);
        $note = $this->assertNote($note);

        DB::transaction(function () use ($actor, $report, $note) {
            foreach (AttendancePunch::where('excluded_exception_id', $report->id)->with('employee')->get() as $punch) {
                $punch->forceFill(['excluded_at' => null, 'excluded_reason' => null, 'excluded_exception_id' => null])->save();
                if ($punch->employee) {
                    $this->authorize($actor, $punch->employee);
                    $this->refreshDay($punch->employee, Carbon::parse($punch->punch_date));
                }
            }
            $exception = AttendanceException::find($report->evidence['exception_id'] ?? 0);
            if ($exception !== null && $exception->status === AttendanceException::STATUS_APPLIED) {
                $this->undo($actor, $exception, 'Report approval undone. '.$note);
            } else {
                $this->refreshDay($report->employee, Carbon::parse($report->work_date));
            }

            $report->update(['status' => AttendanceException::STATUS_REVERTED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note]);
            app(AuditService::class)->event('ATTENDANCE_CARD_USE_UNDONE', AuditService::ATTENDANCE, $report,
                reason: $note, subjectEmployeeId: $report->employee_id, actor: $actor);
        });
    }

    /**
     * Set a device punch aside as not the employee's own; the punch row and
     * its device data are kept. When it was the day's stored check-out, that
     * stored time goes too: the calculator otherwise keeps a stored check-out
     * as a web clock-out, and the day would still end on someone else's tap.
     * The rebuild after it sets the day from the remaining punches.
     */
    private function exclude(AttendancePunch $punch, string $reason, AttendanceException $report): void
    {
        $punch->forceFill(['excluded_at' => now(), 'excluded_reason' => mb_substr($reason, 0, 255), 'excluded_exception_id' => $report->id])->save();

        $row = Attendance::where('employee_id', $punch->employee_id)->where('date', $punch->punch_date->toDateString())->first();
        if ($row?->check_out && $row->check_out->format('Y-m-d H:i') === $punch->punched_at->format('Y-m-d H:i')) {
            $row->forceFill(['check_out' => null])->save();
        }
    }

    /** @throws \DomainException */
    private function assertOpenReport(AttendanceException $report): void
    {
        if ($report->kind !== AttendanceException::KIND_CARD_REPORT || $report->status !== AttendanceException::STATUS_REQUESTED) {
            throw new \DomainException('This report has already been decided.');
        }
    }

    /** @throws \DomainException */
    private function assertNote(string $note): string
    {
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw new \DomainException('Add a note of at least 5 characters.');
        }

        return $note;
    }

    /** Whether $actor may add, undo or review exceptions for $employee. */
    public function allows(User $actor, ?Employee $employee): bool
    {
        return $employee !== null && $actor->hasPermission(self::PERMISSION) && $actor->coversEmployee($employee);
    }

    /** @throws AuthorizationException */
    private function authorize(User $actor, ?Employee $employee): void
    {
        if (! $this->allows($actor, $employee)) {
            throw new AuthorizationException('You cannot change punch exceptions for this employee.');
        }
    }

    /**
     * The day through the canonical rebuild, then its score.
     *
     * @return array<string, mixed> the rebuilder's examined row
     */
    private function refreshDay(Employee $employee, Carbon $day): array
    {
        $row = app(AttendanceDayRebuilder::class)->rebuildForException($employee, $day);
        app(AttendanceScoreEngine::class)->scoreDay($employee, $day->toDateString());

        return $row;
    }
}
