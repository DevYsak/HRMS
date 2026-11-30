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
