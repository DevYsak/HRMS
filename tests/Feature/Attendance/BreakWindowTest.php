<?php

use App\Enums\UserRole;
use App\Livewire\Attendance\AllAttendance;
use App\Livewire\Attendance\AttendanceSettings;
use App\Livewire\Attendance\AttendanceTracker;
use App\Models\Attendance;
use App\Models\AttendancePunch;
use App\Models\AttendanceScoreSetting;
use App\Models\BreakLog;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Role;
use App\Models\ShiftSetting;
use App\Models\User;
use App\Services\Attendance\AttendanceCalculator;
use App\Services\Attendance\AttendanceDayRebuilder;
use App\Services\Attendance\AttendanceRegister;
use App\Services\Attendance\AttendanceScoreEngine;
use App\Services\Attendance\LiveAttendanceService;
use App\Services\Attendance\ShiftResolver;
use App\Services\AttendanceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * The break starts at the shift's break time, not when someone steps away.
 * A shift's break time + break length is its break window: time out inside
 * it is break, time out before or after it is time away (informational —
 * worked time is still first IN to last OUT). Without a break time every
 * step-out counts as break, as before.
 *
 * Shift 10:30–19:30, break 14:00 for 60 minutes. Face = IN, ID card = OUT.
 */

function bwPunches(Employee $employee, string $date, array $punches): void
{
    foreach ($punches as $time => $method) {
        AttendancePunch::create(['employee_id' => $employee->id, 'punched_at' => "{$date} {$time}", 'punch_date' => $date,
            'method' => $method, 'source' => 'biometric']);
    }
    app(AttendanceDayRebuilder::class)->rebuild($employee, Carbon::parse($date));
}

/** Out 12:10–12:25 (away), out 13:40–14:50 (20m away, then 50m of the 14:00 break). */
function bwDay(Employee $employee, string $date): void
{
    bwPunches($employee, $date, ['10:30:00' => 'face', '12:10:00' => 'id_card', '12:25:00' => 'face', '13:40:00' => 'id_card', '14:50:00' => 'face', '19:35:00' => 'id_card']);
}

beforeEach(function () {
    Cache::flush();
    $this->travelTo(Carbon::parse('2026-12-03 21:00:00'));   // Thu
    $this->shift = ShiftSetting::create([
        'name' => 'IT Shift', 'code' => 'BW_IT', 'start_time' => '10:30:00', 'end_time' => '19:30:00',
        'grace_minutes' => 5, 'standard_hours' => 9, 'ot_threshold_hours' => 9, 'break_duration' => 60, 'break_start_time' => '14:00:00',
    ]);
    $this->dept = Department::factory()->create(['name' => 'Operations']);
    $role = Role::where('slug', 'hr_admin')->firstOrFail();
    $this->hr = User::factory()->create(['role' => $role->legacyBucket(), 'role_id' => $role->id, 'name' => 'Hana HR']);
    Employee::factory()->create(['user_id' => $this->hr->id, 'department_id' => $this->dept->id, 'status' => 'active', 'shift_id' => $this->shift->id, 'joining_date' => '2024-01-01']);
    $this->user = User::factory()->create(['name' => 'Bina Break']);
    $this->employee = Employee::factory()->create(['user_id' => $this->user->id, 'department_id' => $this->dept->id, 'status' => 'active',
        'shift_id' => $this->shift->id, 'joining_date' => '2024-01-01']);
});

test('the shift\'s break time and length make its break window; time out splits into break and away', function () {
    $shift = app(ShiftResolver::class)->resolve($this->employee, Carbon::parse('2026-12-02'));

    expect($shift->hasBreakWindow())->toBeTrue()
        ->and($shift->breakStart->format('Y-m-d H:i'))->toBe('2026-12-02 14:00')
        ->and($shift->breakEnd->format('H:i'))->toBe('15:00')
        ->and($shift->splitTimeOut(Carbon::parse('2026-12-02 12:10'), Carbon::parse('2026-12-02 12:25')))->toBe([0, 15])     // before the break: away
        ->and($shift->splitTimeOut(Carbon::parse('2026-12-02 13:40'), Carbon::parse('2026-12-02 14:50')))->toBe([50, 20])    // the break starts at 14:00
        ->and($shift->splitTimeOut(Carbon::parse('2026-12-02 14:30'), Carbon::parse('2026-12-02 15:20')))->toBe([30, 20])    // the break ends at 15:00
        ->and($shift->splitTimeOut(Carbon::parse('2026-12-02 14:05'), Carbon::parse('2026-12-02 14:55')))->toBe([50, 0]);
});

test('the day\'s break is only the time inside the break window; the rest is time away and worked time is unchanged', function () {
    bwDay($this->employee, '2026-12-02');
    $day = app(AttendanceCalculator::class)->forDay($this->employee, '2026-12-02');

    expect($day->workedMinutes)->toBe(545)                      // 10:30 → 19:35, nothing deducted
        ->and($day->breakMinutes)->toBe(50)
        ->and($day->awayMinutes)->toBe(35)
        ->and($day->excessBreak)->toBeTrue()                    // 85 minutes out in all
        ->and(Attendance::where('employee_id', $this->employee->id)->value('break_minutes'))->toBe(50);

    // Without a break time every step-out is break, as before.
    $this->shift->update(['break_start_time' => null]);
    $day = app(AttendanceCalculator::class)->forDay($this->employee->fresh(), '2026-12-02');
    expect([$day->breakMinutes, $day->awayMinutes, $day->workedMinutes])->toBe([85, 0, 545]);
});

test('the attendance log, Day history and score show the break and the time away apart', function () {
    bwDay($this->employee, '2026-12-02');
    $line = app(AttendanceRegister::class)->history($this->employee, Carbon::parse('2026-12-02'));

    expect($line['line'])->toMatchArray(['break_minutes' => 50, 'away_minutes' => 35, 'break_window' => '02:00 PM – 03:00 PM'])
        ->and(collect($line['sessions'])->map(fn ($s) => [$s['break_after_break'] ?? 0, $s['break_after_away'] ?? 0])->all())
        ->toBe([[0, 15], [50, 20], [0, 0]]);

    Livewire::actingAs($this->hr)->test(AllAttendance::class)->set('date', '2026-12-02')
        ->assertSeeHtml('data-away-minutes')->assertSee('35m away')
        ->call('openDayHistory', $this->employee->id, '2026-12-02')
        ->assertSee('Away 15m')->assertSee('Away 20m')->assertSee('break 50m')
        ->assertSee('35m away outside the break time');

    $penalty = collect(app(AttendanceScoreEngine::class)->scoreDay($this->employee, '2026-12-02')->breakdown)->firstWhere('factor', 'break_violation');
    expect($penalty['points'])->toEqual(-AttendanceScoreSetting::current()->break_violation_penalty)
        ->and($penalty['detail'])->toBe('50m break + 35m away vs the 60m shift allowance.');
});

test('the live feed says "Stepped out" before the break time and starts the break at it', function () {
    $this->travelTo(Carbon::parse('2026-12-03 16:00:00'));
    bwPunches($this->employee, '2026-12-03', ['10:30:00' => 'face', '12:10:00' => 'id_card', '12:25:00' => 'face', '13:40:00' => 'id_card', '14:50:00' => 'face']);

    $feed = collect(app(LiveAttendanceService::class)->snapshot($this->hr)['activity'])
        ->where('employee_id', $this->employee->id)->sortBy('ts')
        ->map(fn (array $e) => $e['at']->format('H:i').' '.$e['event'].' '.$e['status'])->values()->all();

    expect($feed)->toBe([
        '10:30 IN On Time',
        '12:10 OUT Stepped out',
        '12:25 IN Back',
        '13:40 OUT Stepped out',
        '14:00 BREAK Break time',
        '14:50 IN Back from break',
    ]);
});

test('the web Break button starts a break only during the shift\'s break time', function () {
    $this->travelTo(Carbon::parse('2026-12-03 13:30:00'));
    $attendance = Attendance::create(['employee_id' => $this->employee->id, 'date' => '2026-12-03', 'check_in' => '2026-12-03 10:30:00',
        'status' => 'on_time', 'work_mode' => 'office']);
    $service = app(AttendanceService::class);

    expect($service->breakClosedReason($attendance))->toBe('Your break starts at 02:00 PM (break time 02:00 PM – 03:00 PM).')
        ->and($service->startBreak($attendance))->toBeNull();
    Livewire::actingAs($this->user)->test(AttendanceTracker::class)->call('startBreak');
    expect(BreakLog::count())->toBe(0);

    $this->travelTo(Carbon::parse('2026-12-03 14:05:00'));
    expect($service->breakClosedReason($attendance))->toBeNull()
        ->and($service->startBreak($attendance))->not->toBeNull();
    $service->endBreak($attendance);

    $this->travelTo(Carbon::parse('2026-12-03 15:10:00'));
    expect($service->breakClosedReason($attendance))->toBe('Your break time today was 02:00 PM – 03:00 PM.')
        ->and($service->startBreak($attendance))->toBeNull()
        ->and(BreakLog::count())->toBe(1);
});

test('HR sets the break time and length on a shift; it must sit inside the shift', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::SuperAdmin]));

    Livewire::test(AttendanceSettings::class)
        ->assertSeeHtml('data-shift-break="'.$this->shift->id.'"')
        ->call('editShift', $this->shift->id)
        ->assertSet('shiftBreakStart', '14:00')
        ->assertSet('shiftBreakMinutes', 60)
        ->set('shiftBreakStart', '13:30')->set('shiftBreakMinutes', 45)
        ->call('saveShift')->assertHasNoErrors();
    expect($this->shift->fresh()->only(['break_start_time', 'break_duration']))->toBe(['break_start_time' => '13:30:00', 'break_duration' => 45]);

    Livewire::test(AttendanceSettings::class)->call('editShift', $this->shift->id)
        ->set('shiftBreakStart', '19:00')->call('saveShift')->assertHasErrors('shiftBreakStart');

    Livewire::test(AttendanceSettings::class)->call('editShift', $this->shift->id)
        ->set('shiftBreakStart', '')->call('saveShift')->assertHasNoErrors();
    expect($this->shift->fresh()->break_start_time)->toBeNull();
});
