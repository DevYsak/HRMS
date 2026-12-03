<?php

use App\Enums\UserRole;
use App\Models\Attendance;
use App\Models\AttendancePunch;
use App\Models\Department;
use App\Models\EmailLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\NotificationDepartmentRule;
use App\Models\NotificationSetting;
use App\Models\ShiftSetting;
use App\Models\User;
use App\Notifications\LeaveRequestNotification;
use App\Notifications\MissedPunchNotification;
use App\Notifications\MissingCheckoutNotification;
use App\Notifications\OtRequestNotification;
use App\Services\Attendance\MissedPunchAlerts;
use App\Services\LeaveService;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\NotificationDeliveryGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;

/*
 * Leave and missed punches email the employee and HR only (4 Dec 2026).
 * Managers, people added to a request and Super Admins still get the in-app
 * notice. What counts is who the person is: an HR admin who is also the
 * employee's manager is HR; a super admin on the HR queue is not.
 */

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-04 15:00:00'));
    app(NotificationCatalog::class)->sync();

    $this->hr = User::factory()->create(['role' => UserRole::HrAdmin, 'name' => 'Hema HR', 'email' => 'hr@example.com']);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'name' => 'Sam Super', 'email' => 'super@example.com']);
    $this->manager = User::factory()->create(['role' => UserRole::Manager, 'name' => 'Mira Manager', 'email' => 'manager@example.com']);
    $this->colleague = User::factory()->create(['role' => UserRole::Employee, 'name' => 'Rohan Teammate', 'email' => 'colleague@example.com']);

    $shift = ShiftSetting::create(['name' => 'Day', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 5, 'standard_hours' => 9]);
    $this->employee = Employee::factory()->create([
        'user_id' => User::factory()->create(['role' => UserRole::Employee, 'name' => 'Esha Employee', 'email' => 'employee@example.com'])->id,
        'status' => 'active', 'joining_date' => '2024-01-08', 'manager_id' => $this->manager->id, 'shift_id' => $shift->id,
    ]);
    $this->type = LeaveType::create(['name' => 'Casual', 'is_paid' => false, 'allow_unpaid_request' => true]);
});

/** Who was really emailed about an event (or any of its stages), in order of address. */
function heeEmailed(string $event): array
{
    return EmailLog::where('status', 'sent')->get()
        ->filter(fn (EmailLog $log) => NotificationCatalog::parentKey((string) $log->notification_key) === $event)
        ->pluck('to_email')->unique()->sort()->values()->all();
}

function heeToldInApp(User $user, string $event): bool
{
    return $user->notifications()->where('type', $event)->exists();
}

function heeLeave(array $notify = []): LeaveRequest
{
    return app(LeaveService::class)->submitRequest(test()->employee->fresh(), test()->type, '2026-12-15', '2026-12-15', 'Family function',
        requestedLeaveStatus: 'unpaid', notifyUserIds: $notify);
}

function heeDecide(LeaveRequest $request, string $status): void
{
    app(LeaveService::class)->reviewRequest($request->fresh(), ['leave_type_id' => test()->type->id, 'start_date' => '2026-12-15',
        'end_date' => '2026-12-15', 'reason' => 'Family function', 'is_half_day' => false], $status, test()->hr->id, 'Noted');
}

test('a leave application emails HR only; the manager, a super admin and the people chosen are told in the app', function () {
    heeLeave([$this->colleague->id]);

    expect(heeEmailed(LeaveRequestNotification::class))->toBe(['hr@example.com']);
    foreach ([$this->hr, $this->manager, $this->admin, $this->colleague] as $person) {
        expect(heeToldInApp($person, LeaveRequestNotification::class))->toBeTrue();
    }
});

test('a leave decision emails the employee', function (string $status) {
    $request = heeLeave([$this->colleague->id]);
    EmailLog::query()->delete();

    heeDecide($request, $status);

    expect(heeEmailed(LeaveRequestNotification::class))->toBe(['employee@example.com']);
})->with(['approved', 'rejected']);

test('HR is emailed as HR even when they are the employee\'s manager', function () {
    $this->employee->update(['manager_id' => $this->hr->id]);

    heeLeave();

    expect(heeEmailed(LeaveRequestNotification::class))->toBe(['hr@example.com']);
});

test('a mid-day missed punch emails the employee and HR', function () {
    foreach (['09:00', '11:30'] as $time) {
        AttendancePunch::create(['employee_id' => $this->employee->id, 'punched_at' => "2026-12-04 {$time}:00", 'punch_date' => '2026-12-04',
            'method' => 'face', 'source' => 'biometric']);
    }

    app(MissedPunchAlerts::class)->scan($this->employee->fresh(), Carbon::today(), Carbon::today());

    expect(heeEmailed(MissedPunchNotification::class))->toBe(['employee@example.com', 'hr@example.com'])
        ->and(heeToldInApp($this->admin, MissedPunchNotification::class))->toBeTrue()
        ->and(heeToldInApp($this->manager, MissedPunchNotification::class))->toBeFalse();
});

test('a missed check-out emails the employee and HR; the manager is told in the app', function () {
    Attendance::create(['employee_id' => $this->employee->id, 'date' => '2026-12-03', 'check_in' => '2026-12-03 09:00:00', 'status' => 'on_time', 'work_mode' => 'office']);

    $this->artisan('hrms:flag-missing-checkouts')->assertSuccessful();
    $this->artisan('hrms:auto-punch-out')->assertSuccessful();

    expect(heeEmailed(MissingCheckoutNotification::class))->toBe(['employee@example.com', 'hr@example.com'])
        ->and(heeToldInApp($this->manager, MissingCheckoutNotification::class))->toBeTrue();

    // HR's copy is about the employee and opens the HR page.
    $copy = $this->hr->notifications()->where('type', MissingCheckoutNotification::class)->sole()->data;
    expect($copy['body'])->toStartWith('Esha Employee clocked in at')
        ->and($copy['url'])->toContain('/attendance/missed-punches');
});

test('switching Super Admin or Manager email on in the settings is honoured', function () {
    $setting = NotificationSetting::where('key', LeaveRequestNotification::class)->sole();
    expect($setting->roleSettings->where('mail_enabled', true)->pluck('role')->sort()->values()->all())->toBe(['employee', 'hr_admin']);

    $setting->roleSettings()->whereIn('role', ['manager', 'super_admin'])->get()->each->update(['mail_enabled' => true]);
    heeLeave();

    expect(heeEmailed(LeaveRequestNotification::class))->toBe(['hr@example.com', 'manager@example.com', 'super@example.com']);
});

test('every email waits for the queue, or for the page to answer when there is no worker', function (string $class) {
    $notification = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    config(['mail.queue_connection' => null, 'queue.default' => 'database']);

    expect(is_subclass_of($class, ShouldQueue::class))->toBeTrue()
        ->and($notification->viaConnections())->toBe(['database' => 'sync', 'mail' => 'database']);

    config(['queue.default' => 'sync']);
    expect($notification->viaConnections())->toBe(['database' => 'sync', 'mail' => 'deferred']);
})->with(array_merge(...array_values(NotificationCatalog::HR_EMPLOYEE_MAIL)));

test('a mail server that fails never undoes or blocks a leave decision', function () {
    $request = heeLeave();
    config(['mail.queue_connection' => null, 'queue.default' => 'sync', 'mail.default' => 'no-such-mailer']);

    heeDecide($request, 'approved');

    expect($request->fresh()->status)->toBe('approved')
        ->and(heeToldInApp($this->employee->user, LeaveRequestNotification::class))->toBeTrue();

    app(DeferredCallbackCollection::class)->invoke();   // what runs after the page has answered: logged, not thrown
    expect($request->fresh()->status)->toBe('approved');
});

test('with no queue worker the email is sent once the page has answered', function () {
    config(['mail.queue_connection' => null, 'queue.default' => 'sync']);

    heeLeave();
    expect(heeEmailed(LeaveRequestNotification::class))->toBe([]);

    app(DeferredCallbackCollection::class)->invoke();
    expect(heeEmailed(LeaveRequestNotification::class))->toBe(['hr@example.com']);
});

test('the command previews, then switches on leave and missed punches for HR and the employee, and nothing else', function () {
    // As a live system may be: missed punches off, leave on for everyone with one stage off, overtime switched on by HR.
    $missed = NotificationSetting::where('key', MissedPunchNotification::class)->sole();
    $missed->update(['mail_enabled' => false, 'is_automatic' => false]);
    $missed->roleSettings->each->update(['mail_enabled' => false, 'is_automatic' => false]);
    $leave = NotificationSetting::where('key', LeaveRequestNotification::class)->sole();
    $leave->roleSettings->each->update(['mail_enabled' => true]);
    $leave->roleSettings()->where('role', 'super_admin')->delete();   // from before Super Admin had its own switch
    NotificationSetting::where('key', LeaveRequestNotification::class.'@approved')->sole()->update(['mail_enabled' => false]);
    $overtime = NotificationSetting::where('key', OtRequestNotification::class)->sole();
    $overtime->update(['mail_enabled' => true]);
    $options = ['--only' => ['leave', 'missed-punch']];

    $this->artisan('notifications:apply-email-defaults', $options)
        ->expectsOutputToContain('Email to HR (HR Admin role): Hema HR')
        ->expectsOutputToContain('In-app only, no email (Super Admin role): Sam Super')
        ->expectsOutputToContain('Run again with --apply')
        ->assertSuccessful();
    expect($missed->fresh()->mail_enabled)->toBeFalse();

    $this->artisan('notifications:apply-email-defaults', $options + ['--apply' => true])->assertSuccessful();

    $emailed = fn (NotificationSetting $s) => $s->fresh()->roleSettings->filter(fn ($r) => $r->mail_enabled && $r->is_automatic)->pluck('role')->sort()->values()->all();
    expect($emailed($missed))->toBe(['employee', 'hr_admin'])
        ->and($emailed($leave))->toBe(['employee', 'hr_admin'])
        ->and($leave->roleSettings()->where('role', 'super_admin')->value('mail_enabled'))->toBeFalse()
        ->and(NotificationSetting::where('key', LeaveRequestNotification::class.'@approved')->value('mail_enabled'))->toBeTrue()
        ->and($overtime->fresh()->mail_enabled)->toBeTrue();

    $this->artisan('notifications:apply-email-defaults', $options)->expectsOutputToContain('Nothing to change')->assertSuccessful();
});

test('the command stops when nobody is HR, and refuses an unknown group', function () {
    $this->hr->update(['role' => UserRole::Employee]);

    $this->artisan('notifications:apply-email-defaults', ['--only' => ['leave'], '--apply' => true])
        ->expectsOutputToContain('No active user has the HR Admin role')->assertFailed();
    $this->artisan('notifications:apply-email-defaults', ['--only' => ['payroll']])
        ->expectsOutputToContain('Unknown --only: payroll')->assertFailed();
});

test('switches and department rules still hold once they come from the live cache', function (string $store) {
    // The tests' array cache hands back the same objects; a live cache stores text and unserializes no classes.
    config(['cache.default' => $store, 'cache.stores.file.path' => storage_path('framework/testing/cache-'.getmypid())]);
    $department = Department::factory()->create();
    NotificationSetting::where('key', LeaveRequestNotification::class)->sole()->roleSettings()->where('role', 'hr_admin')->sole()->update(['mail_enabled' => false]);
    NotificationDepartmentRule::create(['notification_key' => MissedPunchNotification::class, 'department_id' => $department->id, 'is_enabled' => false]);
    $gate = app(NotificationDeliveryGate::class);

    foreach (['from the database', 'from the cache'] as $read) {
        expect($gate->mail(LeaveRequestNotification::class, 'hr_admin')->reason)->toBe('notification_email_disabled', $read)
            ->and($gate->mail(LeaveRequestNotification::class, 'employee')->allowed)->toBeTrue($read)
            ->and(NotificationDepartmentRule::for(MissedPunchNotification::class, $department->id)?->is_enabled)->toBeFalse($read);
    }

    Cache::flush();
})->with(['file', 'database']);
