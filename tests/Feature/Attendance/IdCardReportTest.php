<?php

use App\Enums\UserRole;
use App\Livewire\Attendance\AttendanceTracker;
use App\Livewire\Attendance\PunchExceptions;
use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\ShiftSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendanceDayRebuilder;
use App\Services\Attendance\AttendanceExceptionService;
use App\Services\Attendance\AttendanceRegister;
use App\Services\Attendance\ProxyAttendanceDetector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * An employee reports an ID card OUT punched with a colleague — the IN is
 * always their own face. HR approves or rejects on Punch Exceptions. On
 * approval the punch that is not theirs is set aside (kept, never deleted,
 * no longer counted) and their real OUT is added as an exception.
 *
 * Clock: Thu 26 Nov 2026, 21:00. Shift 10:30–19:30. Face = IN, ID card = OUT.
 */

function icrEmployee(string $name, ?Department $department = null): Employee
{
    return Employee::factory()->create(['user_id' => User::factory()->create(['name' => $name])->id, 'status' => 'active',
        'shift_id' => test()->shift->id, 'joining_date' => '2024-01-01', 'department_id' => ($department ?? test()->dept)->id]);
}

/** @param array<string, string> $punches 'H:i:s' => method */
function icrPunches(Employee $employee, string $date, array $punches): void
{
    foreach ($punches as $time => $method) {
        AttendancePunch::create(['employee_id' => $employee->id, 'employee_code' => $employee->employee_code, 'punched_at' => "{$date} {$time}",
            'punch_date' => $date, 'method' => $method, 'source' => 'biometric', 'device_serial' => 'GATE']);
    }
    app(AttendanceDayRebuilder::class)->rebuild($employee, Carbon::parse($date));
}

function icrDay(Employee $employee, string $date): array
{
    $row = Attendance::where('employee_id', $employee->id)->where('date', $date)->firstOrFail();

    return [$row->check_in?->format('H:i'), $row->check_out?->format('H:i')];
}

beforeEach(function () {
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-11-26 21:00:00'));
    $this->shift = ShiftSetting::create(['name' => 'IT Shift', 'code' => 'ICR_IT', 'start_time' => '10:30:00', 'end_time' => '19:30:00',
        'grace_minutes' => 5, 'standard_hours' => 9, 'ot_threshold_hours' => 9, 'break_duration' => 60]);
    $this->dept = Department::factory()->create(['name' => 'Operations']);
    $this->hr = User::factory()->create(['role' => UserRole::HrAdmin, 'name' => 'Hana HR']);
    $this->asha = icrEmployee('ASHA ROY');
    $this->ben = icrEmployee('BEN SHAH');
});

test('"A colleague punched OUT with my ID card": reported from My Attendance, approved by HR, the punch set aside and the real OUT added', function () {
    icrPunches($this->asha, '2026-11-24', ['10:30:00' => 'face', '17:00:00' => 'id_card']);   // her face IN; Ben tapped her card at 17:00
    $cardPunch = AttendancePunch::where('employee_id', $this->asha->id)->where('method', 'id_card')->firstOrFail();

    Livewire::actingAs($this->asha->user)->test(AttendanceTracker::class)
        ->call('openCardReport', '2026-11-24')
        ->assertSeeHtml('data-card-report')->assertSeeHtml('data-card-punch="'.$cardPunch->id.'"')
        ->set('cardColleagueId', (string) $this->ben->id)->set('cardPunchId', (string) $cardPunch->id)
        ->set('cardActualOut', '19:30')->set('cardNote', 'Ben carded me out at 5; I left at 7:30')
        ->call('saveCardReport')->assertHasNoErrors()
        ->assertSeeHtml('data-my-card-reports')->assertSee('Waiting for HR');

    $report = AttendanceException::cardReports()->firstOrFail();
    expect($report->only(['employee_id', 'related_employee_id', 'attendance_punch_id', 'status']))->toBe(['employee_id' => $this->asha->id,
        'related_employee_id' => $this->ben->id, 'attendance_punch_id' => $cardPunch->id, 'status' => 'requested'])
        ->and(icrDay($this->asha, '2026-11-24'))->toBe(['10:30', '17:00']);   // nothing changes until HR approves

    app(AttendanceExceptionService::class)->approveReport($this->hr, $report, 'Confirmed with the team lead');

    expect($cardPunch->fresh()->excluded_at)->not->toBeNull()
        ->and($cardPunch->fresh()->only(['punched_at', 'method', 'source', 'device_serial']))->toEqual($cardPunch->only(['punched_at', 'method', 'source', 'device_serial']))
        ->and(icrDay($this->asha, '2026-11-24'))->toBe(['10:30', '19:30'])
        ->and(app(AttendanceCalculator::class)->forDay($this->asha, '2026-11-24')->workedMinutes)->toBe(540)
        ->and($report->fresh()->status)->toBe('approved')
        ->and(AuditLog::where('event', 'ATTENDANCE_CARD_USE_APPROVED')->count())->toBe(1);

    $history = app(AttendanceRegister::class)->history($this->asha, Carbon::parse('2026-11-24'));
    expect(collect($history['line']['trail'])->firstWhere('state', 'excluded')['note'])->toContain('ID card OUT punched by BEN SHAH')
        ->and(collect($history['events'])->pluck('title')->implode(' | '))->toContain('ASHA ROY reported: BEN SHAH punched OUT with their ID card at 05:00 PM');

    // Undo: the punch counts again and the OUT it added goes.
    app(AttendanceExceptionService::class)->undoReport($this->hr, $report->fresh(), 'Approved by mistake');
    expect($cardPunch->fresh()->excluded_at)->toBeNull()
        ->and(icrDay($this->asha, '2026-11-24'))->toBe(['10:30', '17:00'])
        ->and(AttendancePunch::where('employee_id', $this->asha->id)->where('source', 'exception')->exists())->toBeFalse();
});

test('"I punched OUT with a colleague\'s ID card": the colleague\'s punch is set aside and the OUT moves to the reporter', function () {
    icrPunches($this->asha, '2026-11-24', ['10:30:00' => 'face']);                               // forgot her card
    icrPunches($this->ben, '2026-11-24', ['10:00:00' => 'face', '19:00:05' => 'id_card']);   // Ben left without carding out; 19:00 was Asha with his card
    expect(icrDay($this->ben, '2026-11-24'))->toBe(['10:00', '19:00']);

    $report = app(AttendanceExceptionService::class)->reportCardUse($this->asha->user, '2026-11-24', 'used_colleague_card', $this->ben->id, null, '19:00', null, 'Forgot my card, used Ben\'s at the gate');

    // A scoped HR who does not cover Ben cannot change his record.
    $sales = Department::factory()->create(['name' => 'Sales']);
    $this->ben->update(['department_id' => $sales->id]);
    $scopedHr = User::factory()->create(['role' => UserRole::HrAdmin, 'scope_departments' => [$this->dept->id]]);
    expect(fn () => app(AttendanceExceptionService::class)->approveReport($scopedHr, $report, 'Looks right to me'))->toThrow(AuthorizationException::class);

    app(AttendanceExceptionService::class)->approveReport($this->hr, $report, 'Gate CCTV matches');

    // Ben's day no longer ends on Asha's tap: his own OUT is missing now, as it really was.
    expect(icrDay($this->ben, '2026-11-24'))->toBe(['10:00', null])
        ->and(icrDay($this->asha, '2026-11-24'))->toBe(['10:30', '19:00'])
        ->and(AttendancePunch::where('employee_id', $this->ben->id)->whereNotNull('excluded_at')->value('punched_at')->format('H:i:s'))->toBe('19:00:05')
        ->and(AttendancePunch::where('employee_id', $this->ben->id)->count())->toBe(2)
        ->and(collect(app(AttendanceRegister::class)->history($this->ben, Carbon::parse('2026-11-24'))['events'])->pluck('title')->implode(' | '))
        ->toContain('punched OUT with BEN SHAH\'s ID card at 07:00 PM')
        ->and(fn () => app(AttendanceExceptionService::class)->approveReport($this->hr, $report->fresh(), 'Twice over'))->toThrow(DomainException::class, 'already been decided');
});

test('a report is refused for a punch that is not theirs to pick, in the future, twice, or naming themselves; a rejection changes nothing', function () {
    $service = app(AttendanceExceptionService::class);
    icrPunches($this->asha, '2026-11-24', ['10:30:00' => 'face', '17:00:00' => 'id_card']);
    icrPunches($this->ben, '2026-11-24', ['10:00:00' => 'face', '18:00:00' => 'id_card']);
    $face = AttendancePunch::where('employee_id', $this->asha->id)->where('method', 'face')->firstOrFail();
    $card = AttendancePunch::where('employee_id', $this->asha->id)->where('method', 'id_card')->firstOrFail();
    $bens = AttendancePunch::where('employee_id', $this->ben->id)->where('method', 'id_card')->firstOrFail();

    expect(fn () => $service->reportCardUse($this->asha->user, '2026-11-24', 'colleague_used_my_card', $this->ben->id, $face->id, null, null, 'Not my punch at all'))->toThrow(DomainException::class, 'ID card punch')
        ->and(fn () => $service->reportCardUse($this->asha->user, '2026-11-24', 'colleague_used_my_card', $this->ben->id, $bens->id, null, null, 'Not my punch at all'))->toThrow(DomainException::class, 'ID card punch')
        ->and(fn () => $service->reportCardUse($this->asha->user, '2026-11-26', 'used_colleague_card', $this->ben->id, null, '22:00', null, 'Used Ben\'s card'))->toThrow(DomainException::class, 'future')
        ->and(fn () => $service->reportCardUse($this->asha->user, '2026-11-24', 'used_colleague_card', $this->asha->id, null, '19:00', null, 'Used my own card'))->toThrow(DomainException::class, 'colleague')
        ->and(fn () => $service->reportCardUse($this->asha->user, '2026-10-01', 'used_colleague_card', $this->ben->id, null, '19:00', null, 'Long ago now'))->toThrow(DomainException::class, '31 days');

    $report = $service->reportCardUse($this->asha->user, '2026-11-24', 'colleague_used_my_card', $this->ben->id, $card->id, null, null, 'Ben tapped my card');
    expect(fn () => $service->reportCardUse($this->asha->user, '2026-11-24', 'colleague_used_my_card', $this->ben->id, $card->id, null, null, 'Ben tapped my card'))->toThrow(DomainException::class, 'already reported');

    Livewire::actingAs($this->hr)->test(PunchExceptions::class)->set('tab', 'reports')
        ->assertSeeHtml('data-open-reports')->assertSeeHtml('data-report-row="'.$report->id.'"')
        ->call('openAct', $report->id, 'reject_report')->set('actingNote', 'Card log shows Asha at the gate')->call('saveAct')->assertHasNoErrors();

    expect($report->fresh()->status)->toBe('rejected')
        ->and($card->fresh()->excluded_at)->toBeNull()
        ->and(icrDay($this->asha, '2026-11-24'))->toBe(['10:30', '17:00']);
});

test('a set-aside punch no longer counts anywhere, and the proxy check ignores it', function () {
    icrPunches($this->ben, '2026-11-24', ['19:00:05' => 'id_card']);   // Ben's card, used by Asha; Ben was not in
    icrPunches($this->asha, '2026-11-24', ['10:30:00' => 'face']);
    $report = app(AttendanceExceptionService::class)->reportCardUse($this->asha->user, '2026-11-24', 'used_colleague_card', $this->ben->id, null, '19:00', null, 'Used Ben\'s card at the gate');
    app(AttendanceExceptionService::class)->approveReport($this->hr, $report, 'Ben was on site visit');

    app(ProxyAttendanceDetector::class)->scan(Carbon::parse('2026-11-24'), Carbon::parse('2026-11-24'));

    expect(AttendanceException::suspectedProxy()->where('employee_id', $this->ben->id)->exists())->toBeFalse()
        ->and(app(AttendanceCalculator::class)->forDay($this->ben, '2026-11-24')->firstIn)->toBeNull();
});
