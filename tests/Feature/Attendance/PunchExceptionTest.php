<?php

use App\Enums\UserRole;
use App\Livewire\Attendance\PunchExceptions;
use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\ShiftSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendanceDayRebuilder;
use App\Services\Attendance\AttendanceExceptionService;
use App\Services\Attendance\AttendanceRegister;
use App\Services\Attendance\MissedPunchTracker;
use App\Services\Attendance\ProxyAttendanceDetector;
use App\Services\Attendance\PunchTimeline;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Punch exceptions beside the Face Recognition and ID card (ADMS) punches,
 * which are never changed: HR / admins add an IN or OUT for a missed face or
 * ID card punch (one punch, source "exception", the day rebuilt around it),
 * can undo it, and review suspected proxy attendance the detector raises
 * from the device punches.
 *
 * Clock: Thu 26 Nov 2026, 21:00. Shift 10:30–19:30. Face = IN, ID card = OUT.
 */

function pxEmployee(string $name, ?Department $department = null, array $extra = []): Employee
{
    return Employee::factory()->create($extra + ['user_id' => User::factory()->create(['name' => $name])->id, 'status' => 'active',
        'shift_id' => test()->shift->id, 'joining_date' => '2024-01-01', 'department_id' => ($department ?? test()->dept)->id]);
}

/** @param array<string, string> $punches 'H:i:s' => method (or 'H:i:s@DEVICE' => method) */
function pxPunches(Employee $employee, string $date, array $punches): void
{
    foreach ($punches as $time => $method) {
        [$clock, $device] = array_pad(explode('@', $time), 2, 'DEV1');
        AttendancePunch::create(['employee_id' => $employee->id, 'employee_code' => $employee->employee_code, 'punched_at' => "{$date} {$clock}",
            'punch_date' => $date, 'method' => $method, 'source' => 'biometric', 'device_serial' => $device]);
    }
    app(AttendanceDayRebuilder::class)->rebuild($employee, Carbon::parse($date));
}

beforeEach(function () {
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-11-26 21:00:00'));
    $this->shift = ShiftSetting::create(['name' => 'IT Shift', 'code' => 'PX_IT', 'start_time' => '10:30:00', 'end_time' => '19:30:00',
        'grace_minutes' => 5, 'standard_hours' => 9, 'ot_threshold_hours' => 9, 'break_duration' => 60]);
    $this->dept = Department::factory()->create(['name' => 'Operations']);
    $this->hr = User::factory()->create(['role' => UserRole::HrAdmin, 'name' => 'Hana HR']);
    $this->asha = pxEmployee('ASHA ROY');
});

test('HR adds a missed Face IN: one exception punch, the device punch untouched, the day rebuilt around it', function () {
    pxPunches($this->asha, '2026-11-24', ['19:35:00' => 'id_card']);   // carded out, never showed her face
    expect(Attendance::where('employee_id', $this->asha->id)->exists())->toBeFalse();

    $exception = app(AttendanceExceptionService::class)->addPunch($this->hr, $this->asha, '2026-11-24', 'in', '10:30', 'face', 'Face device did not read her');

    $punches = AttendancePunch::where('employee_id', $this->asha->id)->orderBy('punched_at')->get();
    expect($punches->map(fn ($p) => [$p->punched_at->format('H:i'), $p->source, $p->method, $p->direction])->all())->toBe([
        ['10:30', 'exception', 'face', 'in'],
        ['19:35', 'biometric', 'id_card', null],            // the device punch, as it was
    ])
        ->and($exception->only(['kind', 'status', 'direction', 'method']))->toBe(['kind' => 'missed_punch', 'status' => 'applied', 'direction' => 'in', 'method' => 'face'])
        ->and($exception->attendance_punch_id)->toBe($punches[0]->id)
        ->and(app(AttendanceCalculator::class)->forDay($this->asha, '2026-11-24')->workedMinutes)->toBe(545);

    $row = Attendance::where('employee_id', $this->asha->id)->firstOrFail();
    expect([$row->check_in->format('H:i'), $row->check_out->format('H:i')])->toBe(['10:30', '19:35'])
        ->and(AuditLog::where('event', 'ATTENDANCE_PUNCH_EXCEPTION_ADDED')->count())->toBe(1);

    // Shown as HR's, everywhere the day's punches are told.
    $history = app(AttendanceRegister::class)->history($this->asha, Carbon::parse('2026-11-24'));
    expect(collect($history['line']['trail'])->firstWhere('title', 'Exception IN'))->toMatchArray(['state' => 'corrected', 'note' => 'Added by HR for a missed Face'])
        ->and(collect($history['events'])->pluck('title')->all())->toContain('IN exception added at 10:30 AM — missed face recognition');
});

test('a mid-day OUT exception closes the morning session; the missed OUT stays visible as resolved', function () {
    pxPunches($this->asha, '2026-11-24', ['10:30:00' => 'face', '13:45:00' => 'face', '19:30:00' => 'id_card']);
    expect(app(MissedPunchTracker::class)->between($this->asha, Carbon::parse('2026-11-24'), Carbon::parse('2026-11-24'))['2026-11-24'][0])
        ->toMatchArray(['kind' => 'out', 'resolved' => false]);

    app(AttendanceExceptionService::class)->addPunch($this->hr, $this->asha, '2026-11-24', 'out', '13:00', 'id_card', 'Left for lunch, card reader was down');

    $sessions = app(PunchTimeline::class)->process(AttendancePunch::where('employee_id', $this->asha->id)->get(), Carbon::parse('2026-11-24'))['sessions'];
    expect(collect($sessions)->map(fn ($s) => $s['in'].' → '.$s['out'])->all())->toBe(['10:30 AM → 01:00 PM', '01:45 PM → 07:30 PM'])
        ->and(app(MissedPunchTracker::class)->between($this->asha, Carbon::parse('2026-11-24'), Carbon::parse('2026-11-24'))['2026-11-24'][0])
        ->toMatchArray(['kind' => 'out', 'resolved' => true])
        ->and(AttendancePunch::where('employee_id', $this->asha->id)->where('source', 'biometric')->count())->toBe(3);
});

test('undo removes only the exception\'s punch; a day row only the exception made goes with it', function () {
    pxPunches($this->asha, '2026-11-24', ['19:35:00' => 'id_card']);
    $service = app(AttendanceExceptionService::class);
    $exception = $service->addPunch($this->hr, $this->asha, '2026-11-24', 'in', '10:30', 'face', 'Face device did not read her');

    $service->undo($this->hr, $exception, 'Added to the wrong day');

    expect($exception->fresh()->only(['status', 'review_note', 'attendance_punch_id']))->toBe(['status' => 'reverted', 'review_note' => 'Added to the wrong day', 'attendance_punch_id' => null])
        ->and(AttendancePunch::where('employee_id', $this->asha->id)->pluck('source')->all())->toBe(['biometric'])
        ->and(Attendance::where('employee_id', $this->asha->id)->exists())->toBeFalse()
        ->and(fn () => $service->undo($this->hr, $exception->fresh(), 'Twice over'))->toThrow(DomainException::class);

    // On a day that already had its own row, undo keeps the row and rebuilds it.
    pxPunches($this->asha, '2026-11-25', ['10:40:00' => 'face', '13:45:00' => 'face', '19:30:00' => 'id_card']);
    $out = $service->addPunch($this->hr, $this->asha, '2026-11-25', 'out', '13:00', 'id_card', 'Card reader was down');
    $service->undo($this->hr, $out, 'Employee was in the office');
    expect(Attendance::where('employee_id', $this->asha->id)->where('date', '2026-11-25')->first()?->check_in->format('H:i'))->toBe('10:40');
});

test('an exception is refused in the future, on top of another punch, without a reason, or outside the HR\'s reach', function () {
    $service = app(AttendanceExceptionService::class);
    pxPunches($this->asha, '2026-11-24', ['10:30:00' => 'face']);

    expect(fn () => $service->addPunch($this->hr, $this->asha, '2026-11-26', 'out', '22:00', 'id_card', 'Left late tonight'))->toThrow(DomainException::class, 'future')
        ->and(fn () => $service->addPunch($this->hr, $this->asha, '2026-11-24', 'in', '10:30', 'face', 'Duplicate of the device'))->toThrow(DomainException::class, 'already a punch')
        ->and(fn () => $service->addPunch($this->hr, $this->asha, '2026-11-24', 'out', '19:30', 'id_card', 'no'))->toThrow(DomainException::class, 'reason');

    $sales = Department::factory()->create(['name' => 'Sales']);
    $scopedHr = User::factory()->create(['role' => UserRole::HrAdmin, 'scope_departments' => [$sales->id]]);
    $manager = User::factory()->create(['role' => UserRole::Manager]);
    expect(fn () => $service->addPunch($scopedHr, $this->asha, '2026-11-24', 'out', '19:30', 'id_card', 'Card reader was down'))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->addPunch($manager, $this->asha, '2026-11-24', 'out', '19:30', 'id_card', 'Card reader was down'))->toThrow(AuthorizationException::class)
        ->and(AttendanceException::count())->toBe(0);

    Livewire::actingAs($manager)->test(PunchExceptions::class)->assertForbidden();
});

test('the detector flags suspected proxy from device punches only, once each', function () {
    $ben = pxEmployee('BEN CARD');            // ID card all day, never his face
    pxPunches($ben, '2026-11-24', ['10:31:00' => 'id_card', '19:31:00' => 'id_card']);

    $cara = pxEmployee('CARA LEAVE');         // a face punch on a full day of approved leave
    $type = LeaveType::firstOrCreate(['code' => 'PXL'], ['name' => 'Test Leave', 'category' => 'other', 'color' => '#999999', 'allow_paid_request' => true]);
    LeaveRequest::create(['employee_id' => $cara->id, 'leave_type_id' => $type->id, 'start_date' => '2026-11-25', 'end_date' => '2026-11-25',
        'days' => 1, 'reason' => 'Family', 'status' => 'approved', 'requested_leave_status' => 'paid']);
    pxPunches($cara, '2026-11-25', ['10:20:00' => 'face']);

    $dev = pxEmployee('DEV NEWJOINER', extra: ['joining_date' => '2026-11-25']);   // punched before joining
    pxPunches($dev, '2026-11-24', ['10:25:00' => 'face', '19:00:00' => 'id_card']);

    $ella = pxEmployee('ELLA TWODEV');        // two devices 90 seconds apart
    pxPunches($ella, '2026-11-24', ['10:30:00@GATE' => 'face', '10:31:30@FLOOR3' => 'face', '19:30:00@GATE' => 'id_card']);

    $finn = pxEmployee('FINN PAIR');          // two cards tapped together on three days
    $gwen = pxEmployee('GWEN PAIR');
    foreach (['2026-11-20', '2026-11-23', '2026-11-24'] as $date) {
        pxPunches($finn, $date, ['10:30:00' => 'face', '19:30:02' => 'id_card']);
        pxPunches($gwen, $date, ['10:29:00' => 'face', '19:30:06' => 'id_card']);
    }
    // A regularisation punch never counts as a device read.
    AttendancePunch::create(['employee_id' => $this->asha->id, 'punched_at' => '2026-11-24 19:00:00', 'punch_date' => '2026-11-24',
        'method' => 'id_card', 'direction' => 'out', 'source' => 'regularisation']);

    $result = app(ProxyAttendanceDetector::class)->scan(Carbon::parse('2026-11-23'), Carbon::parse('2026-11-26'));
    $flags = AttendanceException::suspectedProxy()->get();

    expect($result['by_signal'])->toMatchArray(['card_without_face' => 1, 'punch_on_leave' => 1, 'outside_employment' => 1, 'two_devices' => 1, 'cards_together' => 4])
        ->and($flags->where('signal', 'card_without_face')->pluck('employee_id')->all())->toBe([$ben->id])
        ->and($flags->firstWhere('signal', 'punch_on_leave')->employee_id)->toBe($cara->id)
        ->and($flags->firstWhere('signal', 'outside_employment')->evidence['note'])->toBe('Before the joining date')
        ->and($flags->firstWhere('signal', 'two_devices')->evidence['note'])->toBe('Read on GATE and FLOOR3 90 seconds apart')
        ->and($flags->where('signal', 'cards_together')->map(fn ($f) => $f->work_date->toDateString().' '.$f->employee_id.'→'.$f->related_employee_id)->sort()->values()->all())
        ->toBe(collect(['2026-11-23', '2026-11-24'])->flatMap(fn ($d) => ["{$d} {$finn->id}→{$gwen->id}", "{$d} {$gwen->id}→{$finn->id}"])->sort()->values()->all())
        ->and($flags->pluck('employee_id'))->not->toContain($this->asha->id)
        ->and($flags->every(fn ($f) => $f->status === 'open'))->toBeTrue();

    // Raised once: a re-run adds nothing, and a dismissed flag is not raised again.
    $flags->first()->update(['status' => 'dismissed']);
    expect(app(ProxyAttendanceDetector::class)->scan(Carbon::parse('2026-11-23'), Carbon::parse('2026-11-26'))['created'])->toBe(0);
    $this->artisan('attendance:detect-proxy', ['--from' => '2026-11-23', '--to' => '2026-11-26'])
        ->expectsOutputToContain('8 found, 0 new')->assertSuccessful();
});

test('HR confirms or dismisses a proxy flag with a note; attendance is not changed', function () {
    pxPunches($this->asha, '2026-11-24', ['10:31:00' => 'id_card', '19:31:00' => 'id_card']);
    app(ProxyAttendanceDetector::class)->scan(Carbon::parse('2026-11-24'), Carbon::parse('2026-11-24'));
    $flag = AttendanceException::suspectedProxy()->firstOrFail();
    $punches = AttendancePunch::where('employee_id', $this->asha->id)->get()->toArray();

    Livewire::actingAs($this->hr)->test(PunchExceptions::class)->set('tab', 'proxy')
        ->assertSee('ID card used, no face recognition all day')->assertSeeHtml('data-open-proxy')
        ->call('openAct', $flag->id, 'confirmed')->set('actingNote', 'no')->call('saveAct')->assertHasErrors('actingNote')
        ->set('actingNote', 'Colleague admitted carding her in')->call('saveAct')->assertHasNoErrors();

    expect($flag->fresh()->only(['status', 'review_note', 'reviewed_by']))->toBe(['status' => 'confirmed', 'review_note' => 'Colleague admitted carding her in', 'reviewed_by' => $this->hr->id])
        ->and(AttendancePunch::where('employee_id', $this->asha->id)->get()->toArray())->toBe($punches)
        ->and(AuditLog::where('event', 'ATTENDANCE_PROXY_CONFIRMED')->count())->toBe(1);
});

test('the page adds an exception, lists it, prefills from a day\'s History, and undoes it', function () {
    pxPunches($this->asha, '2026-11-24', ['19:35:00' => 'id_card']);

    $page = Livewire::actingAs($this->hr)->withQueryParams(['add' => 1, 'employee' => $this->asha->id, 'date' => '2026-11-24'])->test(PunchExceptions::class)
        ->assertSet('formEmployeeId', (string) $this->asha->id)->assertSet('formDate', '2026-11-24')
        ->assertSeeHtml('data-form-punches')
        ->set('formDirection', 'in')->assertSet('formMethod', 'face')
        ->set('formTime', '10:30')->set('formReason', 'Face device did not read her')
        ->call('saveAdd')->assertHasNoErrors()
        ->set('from', '2026-11-20')
        ->assertSeeHtml('data-exception-row');

    $exception = AttendanceException::missedPunches()->firstOrFail();
    $page->call('openAct', $exception->id, 'undo')->set('actingNote', 'Added to the wrong person')->call('saveAct')->assertHasNoErrors();
    expect($exception->fresh()->status)->toBe('reverted');

    // A clash is shown on the form, not thrown.
    Livewire::actingAs($this->hr)->test(PunchExceptions::class)->call('openAdd', $this->asha->id, '2026-11-24')
        ->set('formTime', '19:35')->set('formDirection', 'out')->set('formReason', 'Card reader was down')->call('saveAdd')
        ->assertHasErrors('formTime');
});
