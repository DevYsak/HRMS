<?php

use App\Enums\UserRole;
use App\Livewire\Settings\NotificationSettings;
use App\Livewire\TimeOff\MyTimeOff;
use App\Livewire\TimeOff\RequestLeave;
use App\Mail\PayslipMail;
use App\Models\AttendanceSetting;
use App\Models\Department;
use App\Models\EmailLog;
use App\Models\Employee;
use App\Models\LeavePolicy;
use App\Models\LeavePolicyAssignment;
use App\Models\LeavePolicyRule;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\LeaveYear;
use App\Models\MailSetting;
use App\Models\NotificationSetting;
use App\Models\User;
use App\Notifications\LeaveRequestNotification;
use App\Notifications\MissedPunchNotification;
use App\Services\Leave\EarnedLeaveAccrualService;
use App\Services\Leave\LeaveCategory;
use App\Services\Leave\LeaveEmailDetails;
use App\Services\Leave\LeaveRequestEvaluator;
use App\Services\LeaveService;
use App\Services\Notifications\EmailTemplates;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\TemplateVariableRenderer;
use App\Support\EmailDetails;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 * Leave emails (4 Dec 2026): every relevant detail, written from a template
 * Admin edits on Settings → Notifications & Email → Email templates, and
 * previewed by the employee before submitting. The preview, the test email
 * and the real email are one renderer (EmailTemplates::message).
 *
 * Clock: Mon 2 Nov 2026. July–October credited: 4 days of Earned Leave.
 */

const LET_LEAVE = LeaveRequestNotification::class;

beforeEach(function () {
    config(['leave_provisioning.policy_engine_v2' => true, 'leave_provisioning.earned_accrual_credit_day' => 1]);
    app(NotificationCatalog::class)->sync();
    $year = LeaveYear::firstOrCreate(['starts_on' => '2026-07-01', 'ends_on' => '2027-06-30'], ['label' => '2026/27']);
    AttendanceSetting::query()->delete();
    AttendanceSetting::create(['weekly_off_days' => [0, 6]]);
    AttendanceSetting::flushWeeklyOffCache();

    $policy = LeavePolicy::create(['name' => 'Standard', 'statutory_weeks' => 0, 'contractual_additional_weeks' => 0, 'is_default' => true, 'is_active' => true, 'annual_paid_leave_cap' => 12]);
    LeavePolicyAssignment::create(['leave_policy_id' => $policy->id, 'scope' => 'company', 'effective_from' => '2026-07-01']);
    $earned = LeaveType::create(['name' => 'Earned Leave', 'code' => 'ELW', 'category' => 'other', 'leave_category' => LeaveCategory::EARNED,
        'is_paid' => true, 'allow_paid_request' => true, 'counts_toward_annual_cap' => true, 'color' => '#10b981']);
    $policy->update(['earned_leave_type_id' => $earned->id]);
    LeavePolicyRule::create(['leave_policy_id' => $policy->id, 'leave_type_id' => $earned->id, 'entitlement_method' => LeavePolicyRule::ENTITLEMENT_FIXED, 'fixed_days' => 12,
        'accrual_method' => LeavePolicyRule::ACCRUAL_MONTHLY, 'accrual_amount' => 1, 'is_active' => true, 'excess_handling' => LeaveRequestEvaluator::EXCESS_CONVERT_TO_LWP]);
    $this->casual = LeaveType::create(['name' => 'Casual Leave', 'code' => 'CLW', 'category' => 'other', 'leave_category' => LeaveCategory::EARNED,
        'is_paid' => true, 'allow_paid_request' => true, 'allow_half_day' => true, 'color' => '#f59e0b']);
    $this->unpaid = LeaveType::create(['name' => 'Unpaid Leave', 'code' => 'LWP', 'category' => 'other', 'leave_category' => LeaveCategory::UNPAID,
        'is_paid' => false, 'allow_unpaid_request' => true, 'color' => '#ef4444']);
    foreach ([$this->casual, $this->unpaid] as $type) {
        LeavePolicyRule::create(['leave_policy_id' => $policy->id, 'leave_type_id' => $type->id, 'entitlement_method' => LeavePolicyRule::ENTITLEMENT_NONE,
            'accrual_method' => LeavePolicyRule::ACCRUAL_UPFRONT, 'is_active' => true]);
    }

    $this->hr = User::factory()->create(['role' => UserRole::HrAdmin, 'name' => 'Hema HR', 'email' => 'hr@example.com']);
    $this->admin = User::factory()->create(['role' => UserRole::SuperAdmin, 'name' => 'Sam Admin', 'email' => 'admin@example.com']);
    $this->employee = Employee::factory()->create([
        'user_id' => User::factory()->create(['role' => UserRole::Employee, 'name' => 'Mayuresh Mhatre', 'email' => 'mayuresh@example.com'])->id,
        'status' => 'active', 'joining_date' => '2020-12-16', 'employee_id' => 'CNS008', 'manager_id' => null,
        'department_id' => Department::factory()->create(['name' => 'Operations'])->id,
    ]);

    $this->travelTo(Carbon::parse('2026-11-01 00:20:00'));
    $accrual = app(EarnedLeaveAccrualService::class);
    $accrual->apply($accrual->planFor($this->employee->fresh(), $year, Carbon::parse('2026-11-01')));
    $this->travelTo(Carbon::parse('2026-11-02 10:00:00'));
});

function letSubmit(string $start = '2026-11-16', string $end = '2026-11-17', ?LeaveType $type = null, bool $half = false): LeaveRequest
{
    return app(LeaveService::class)->submitRequest(test()->employee->fresh(), $type ?? test()->casual, $start, $end, 'Family function', $half, $half ? 'second_half' : null);
}

function letDecide(LeaveRequest $request, string $status, string $remarks): LeaveRequest
{
    return app(LeaveService::class)->reviewRequest($request->fresh(), ['leave_type_id' => $request->leave_type_id, 'start_date' => $request->start_date->toDateString(),
        'end_date' => $request->end_date->toDateString(), 'reason' => $request->reason, 'is_half_day' => $request->is_half_day], $status, test()->hr->id, $remarks);
}

/** The details table of an email, label => value. */
function letDetails(MailMessage $mail): array
{
    return collect($mail->introLines)->first(fn ($line) => $line instanceof EmailDetails)?->rows === null ? []
        : collect(collect($mail->introLines)->first(fn ($line) => $line instanceof EmailDetails)->rows)->mapWithKeys(fn (array $row) => [$row[0] => $row[1]])->all();
}

function letMail(LeaveRequest $request, string $role, User $to, ?string $event = null): MailMessage
{
    return (new LeaveRequestNotification($request->fresh(), $event))->forRole($role)->toMail($to);
}

/** The email as the page shows it: what is inside the preview frame. */
function letShown($component): string
{
    expect(preg_match('/srcdoc="([^"]*)"/', $component->html(), $m))->toBe(1);

    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
}

/** The Review step of the leave drawer. */
function letReview(LeaveType $type, string $category, string $start, string $end)
{
    return Livewire::actingAs(test()->employee->user)->test(RequestLeave::class)
        ->call('openDrawer')
        ->call('chooseCategory', $category)
        ->set('step', 2)
        ->set('leaveTypeId', $type->id)
        ->set('startDate', $start)
        ->set('endDate', $end)
        ->set('reason', 'Family function')
        ->call('next')
        ->assertHasNoErrors()
        ->assertSet('step', 3);
}

// ── What the emails say ─────────────────────────────────────────────

test('an application email names the employee, the leave, paid or unpaid, the status and the balance left', function () {
    $mail = letMail(letSubmit(), 'hr_admin', $this->hr);

    expect($mail->subject)->toBe('New Leave Request: Mayuresh Mhatre, 16 Nov 2026 – 17 Nov 2026 — '.config('app.name'))
        ->and($mail->introLines[0])->toBe('Mayuresh Mhatre requested 2 day(s) of Casual Leave.')
        ->and(letDetails($mail))->toBe([
            'Employee' => 'Mayuresh Mhatre (CNS008)',
            'Department' => 'Operations',
            'Leave type' => 'Casual Leave (Earned Leave)',
            'Dates' => '16 Nov 2026 – 17 Nov 2026',
            'Duration' => '2 days',
            'Paid or unpaid' => 'Paid',
            'Status' => 'Waiting for approval',
            'Remaining balance' => '2 days of Earned Leave',   // 4 − 2; no decision or remarks yet
        ]);
});

test('an approval tells the employee who decided, the remarks and the balance that is left', function () {
    $request = letDecide(letSubmit(), 'approved', 'Enjoy the break');
    $mail = letMail($request, 'employee', $this->employee->user);

    expect($mail->subject)->toStartWith('Leave Approved ✓ (16 Nov 2026 – 17 Nov 2026)')
        ->and(letDetails($mail))->toMatchArray(['Status' => 'Approved', 'Decided by' => 'Hema HR', 'Remarks' => 'Enjoy the break', 'Remaining balance' => '2 days of Earned Leave']);

    // The same figure once the leave has begun and its days are off the balance.
    $this->travelTo(Carbon::parse('2026-11-17 10:00:00'));
    expect(letDetails(letMail($request, 'employee', $this->employee->user))['Remaining balance'])->toBe('2 days of Earned Leave');
});

test('a rejection charges nothing, and half days, unpaid days and unpaid leave read as what they are', function () {
    expect(letDetails(letMail(letDecide(letSubmit(), 'rejected', 'Team is short'), 'employee', $this->employee->user)))
        ->toMatchArray(['Status' => 'Rejected', 'Decided by' => 'Hema HR', 'Remarks' => 'Team is short', 'Remaining balance' => '4 days of Earned Leave']);

    expect(letDetails(letMail(letSubmit('2026-11-18', '2026-11-18', half: true), 'hr_admin', $this->hr)))
        ->toMatchArray(['Duration' => 'Half day (second half)', 'Dates' => '18 Nov 2026', 'Remaining balance' => '3.5 days of Earned Leave']);

    // 3.5 days left: a five-day request is part unpaid.
    $part = letSubmit('2026-11-23', '2026-11-27');
    expect(letDetails(letMail($part, 'hr_admin', $this->hr)))
        ->toMatchArray(['Paid or unpaid' => '3.5 days paid, 1.5 days unpaid (Leave Without Pay)', 'Remaining balance' => '0 days of Earned Leave']);

    $unpaid = letDetails(letMail(letSubmit('2026-12-01', '2026-12-01', $this->unpaid), 'hr_admin', $this->hr));
    expect($unpaid['Paid or unpaid'])->toBe('Unpaid (Leave Without Pay)')
        ->and($unpaid)->not->toHaveKey('Remaining balance');
});

test('someone only kept informed is not shown the balance, and nobody is sent the private reason', function () {
    $request = letSubmit();

    expect(letDetails(letMail($request, 'recipient', $this->admin)))->not->toHaveKey('Remaining balance')
        ->and((string) letMail($request, 'hr_admin', $this->hr)->render())->not->toContain('Family function');
});

test('the email is one table in HTML and plain lines in text', function () {
    $mail = letMail(letSubmit(), 'hr_admin', $this->hr);
    $html = (string) $mail->render();

    expect(substr_count($html, 'details-label'))->toBe(8)
        ->and($html)->toContain('Mayuresh Mhatre (CNS008)')
        ->and(strip_tags((string) app(Markdown::class)->renderText($mail->markdown, $mail->data())))->toContain('Leave type: Casual Leave (Earned Leave)');
});

// ── The employee's preview ──────────────────────────────────────────

test('before submitting, the employee sees the very email HR then receives', function () {
    $drawer = letReview($this->casual, LeaveCategory::EARNED, '2026-11-16', '2026-11-17')
        ->assertSeeHtml('data-email-preview')
        ->assertSeeInOrder(['Email preview', 'To', 'Hema HR', 'Subject', 'New Leave Request: Mayuresh Mhatre, 16 Nov 2026'])
        ->assertDontSeeHtml('data-email-note');
    $shown = letShown($drawer);

    expect($shown)->toContain('Waiting for approval')
        ->and(LeaveRequest::count())->toBe(0)
        ->and(EmailLog::count())->toBe(0)
        ->and($this->hr->notifications()->count())->toBe(0);   // looking sends and stores nothing

    $drawer->call('submit')->assertSet('step', 4);
    $sent = letMail(LeaveRequest::sole(), 'hr_admin', $this->hr);

    // Identical but for the link, which only exists once the request does.
    $withoutLink = fn (string $html) => preg_replace('/selectedRequestId=\d*/', '', $html);
    $drawer->assertDontSeeHtml('data-email-preview');
    expect($sent->subject)->toBe('New Leave Request: Mayuresh Mhatre, 16 Nov 2026 – 17 Nov 2026 — '.config('app.name'))
        ->and($withoutLink($shown))->toBe($withoutLink((string) $sent->render()))
        ->and(EmailLog::where('status', 'sent')->pluck('to_email')->all())->toBe(['hr@example.com']);
});

test('the preview follows the template Admin saved, and part-unpaid leave', function () {
    NotificationSetting::where('key', LET_LEAVE.'@submitted')->sole()->update(['custom_subject' => 'Leave: {{employee_name}}', 'custom_body' => "Please review.\nDays: {{duration}}\nPay: {{paid_status}}"]);

    $drawer = letReview($this->casual, LeaveCategory::EARNED, '2026-11-16', '2026-11-20')->assertSee('Leave: Mayuresh Mhatre');

    expect(letShown($drawer))->toContain('Please review.')->toContain('4 days paid, 1 day unpaid (Leave Without Pay)')->not->toContain('Department');
});

test('when nobody would be emailed the employee is told so, and can still submit', function () {
    MailSetting::current()->update(['mail_enabled' => false]);
    letReview($this->casual, LeaveCategory::EARNED, '2026-11-16', '2026-11-16')
        ->assertSee('Outgoing email is paused at the moment')
        ->assertSeeInOrder(['To', 'Nobody'])
        ->call('submit')->assertSet('step', 4);

    MailSetting::current()->update(['mail_enabled' => true]);
    NotificationSetting::where('key', LET_LEAVE.'@submitted')->sole()->update(['mail_enabled' => false]);
    letReview($this->casual, LeaveCategory::EARNED, '2026-11-18', '2026-11-18')->assertSee('Email is switched off for leave applications');
});

test('the older leave form previews the email too', function () {
    config(['leave_provisioning.policy_engine_v2' => false]);
    $this->unpaid->update(['allow_unpaid_request' => true]);

    Livewire::actingAs($this->employee->user)->test(MyTimeOff::class)
        ->call('openRequestModal')
        ->call('toggleEmailPreview')->assertHasErrors('leave_type_id')->assertDontSeeHtml('data-email-preview')
        ->set('leave_type_id', (string) $this->unpaid->id)
        ->set('start_date', '2026-11-16')->set('end_date', '2026-11-16')
        ->set('requested_leave_status', 'unpaid')->set('reason', 'Family function')
        ->call('toggleEmailPreview')->assertHasNoErrors()
        ->assertSeeHtml('data-email-preview')
        ->assertSee('New Leave Request: Mayuresh Mhatre, 16 Nov 2026')
        ->call('toggleEmailPreview')->assertDontSeeHtml('data-email-preview');
});

// ── Admin's templates ───────────────────────────────────────────────

test('Admin opens the standard text, changes it with a live preview, and the next email uses it', function () {
    $approved = NotificationSetting::where('key', LET_LEAVE.'@approved')->sole();

    $page = Livewire::actingAs($this->admin)->test(NotificationSettings::class)
        ->set('tab', 'templates')
        ->assertSeeHtml('data-template="'.LET_LEAVE.'@approved"')
        ->assertSeeInOrder(['Leave application', 'HR Admin', 'Leave application with unpaid days (to the employee)', 'Employee', 'Leave approved', 'Employee'])
        ->call('openEdit', $approved->id)
        ->assertSee('Leave approved')
        ->assertSet('custom_subject', '{{title}} ({{leave_dates}}) — {{company_name}}')
        ->assertSeeHtml('data-template-preview')
        ->assertSeeHtml("insert('{{remaining_balance}}')");   // each detail button adds its own placeholder
    expect($page->get('custom_body'))->toContain('Remaining balance: {{remaining_balance}}')
        ->and(letShown($page))->toContain('Enjoy your break.')->not->toContain('[if BLOCK]')->toContain('2 days of Earned Leave');

    $page->set('custom_subject', 'Good news, {{employee_name}}')
        ->set('custom_body', "Your leave is confirmed.\n\nWhen: {{leave_dates}}\nLeft: {{remaining_balance}}\nNote: {{remarks}}")
        ->assertSee('Good news, Jordan Lee');
    expect(letShown($page))->toContain('Your leave is confirmed.')->not->toContain('Department');
    $page->call('saveEdit')->assertHasNoErrors()->assertSee('Changed');

    $mail = letMail(letDecide(letSubmit(), 'approved', ''), 'employee', $this->employee->user);
    expect($mail->subject)->toBe('Good news, Mayuresh Mhatre')
        ->and($mail->introLines[0])->toBe('Your leave is confirmed.')
        ->and(letDetails($mail))->toBe(['When' => '16 Nov 2026 – 17 Nov 2026', 'Left' => '2 days of Earned Leave']);   // no remarks: no row

    // The application keeps its own standard text.
    expect(letMail(letSubmit('2026-11-19', '2026-11-19'), 'hr_admin', $this->hr)->subject)->toStartWith('New Leave Request: ');
});

test('putting the standard text back, or saving it unchanged, keeps the template standard', function () {
    $setting = NotificationSetting::where('key', LET_LEAVE.'@rejected')->sole();
    $page = Livewire::actingAs($this->admin)->test(NotificationSettings::class)->call('openEdit', $setting->id)->call('saveEdit');
    expect($setting->fresh()->only(['custom_subject', 'custom_body']))->toBe(['custom_subject' => null, 'custom_body' => null]);

    $page->call('openEdit', $setting->id)->set('custom_body', 'Sorry.')->call('saveEdit');
    expect($setting->fresh()->custom_body)->toBe('Sorry.');

    $page->call('openEdit', $setting->id)->assertSet('custom_body', 'Sorry.')->call('resetTemplate')->call('saveEdit');
    expect($setting->fresh()->custom_body)->toBeNull();

    $page->call('openEdit', $setting->id)->set('custom_body', 'Hello {{salary}}')->call('saveEdit')->assertHasErrors('custom_body')->assertSee('This email does not have: {{salary}}');
});

test('HR\'s application text and the employee\'s unpaid-days notice are separate templates', function () {
    NotificationSetting::where('key', LET_LEAVE.'@submitted')->sole()->update(['custom_body' => 'HR, please review.']);
    $request = letSubmit('2026-11-16', '2026-11-20');   // 4 paid, 1 unpaid

    expect(letMail($request, 'hr_admin', $this->hr)->introLines[0])->toBe('HR, please review.')
        ->and(letMail($request, 'employee', $this->employee->user, LeaveRequestNotification::SUBMITTED)->introLines[0])->toStartWith('Your Casual Leave request for 5 day(s) was submitted: 4 day(s) paid');
});

test('the test email is the real design, and only template emails can be edited', function () {
    $setting = NotificationSetting::where('key', LET_LEAVE.'@submitted')->sole();
    Livewire::actingAs($this->admin)->test(NotificationSettings::class)
        ->call('openEdit', $setting->id)->set('testEmail', 'me@example.com')->call('sendTestFromEdit')->assertHasNoErrors();

    expect(EmailLog::where('to_email', 'me@example.com')->sole()->only(['status', 'subject']))->toBe(['status' => 'sent',
        'subject' => '[Test] New Leave Request: Jordan Lee, 16 Nov 2026 – 18 Nov 2026 — '.config('app.name')])
        ->and(app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getHtmlBody())->toContain('details-label');

    // A payslip email has its own fixed design: a saved text was never used.
    $payslip = NotificationSetting::where('key', PayslipMail::class)->sole();
    Livewire::actingAs($this->admin)->test(NotificationSettings::class)->set('tab', 'templates')->assertDontSeeHtml('data-template="'.PayslipMail::class.'"')
        ->call('openEdit', $payslip->id)->assertNotFound();
    Livewire::actingAs($this->employee->user)->test(NotificationSettings::class)->assertForbidden();
});

test('every event fills in its variables, also one without details of its own', function () {
    foreach (app(NotificationCatalog::class)->all() as $entry) {
        if (! EmailTemplates::editable($entry['key'])) {
            continue;
        }
        $variables = app(NotificationCatalog::class)->variablesFor($entry['key']);
        $samples = app(NotificationCatalog::class)->sampleDataFor($entry['key']);
        $standard = app(EmailTemplates::class)->standard($entry['key']);

        expect(array_diff_key($variables, $samples))->toBe([], $entry['key'])
            ->and(app(TemplateVariableRenderer::class)->unknownVariables($standard['subject'].$standard['body'], array_keys($variables)))->toBe([], $entry['key']);
    }

    // "{{employee_name}}" used to be sent as it stands for an event with no variables of its own.
    expect(array_keys(LeaveEmailDetails::VARIABLES))->toBe(array_keys(app(LeaveEmailDetails::class)->for(letSubmit())))
        ->and(app(NotificationCatalog::class)->variablesFor(MissedPunchNotification::class))->toHaveKeys(['title', 'message', 'recipient_name', 'missed_punch']);
});

test('a body keeps its lines: paragraphs, one table per run of details, empty lines left out', function () {
    $blocks = app(TemplateVariableRenderer::class)->body("Hi {{name}},\r\n\r\nDates: {{dates}}\nRemarks: {{remarks}}\n**Pay:** {{pay}}\nNote: bring your card.\n{{remarks}}\nLink: {{url}}",
        ['name' => 'Asha', 'dates' => '1 Dec', 'remarks' => ' ', 'pay' => 'Paid', 'url' => 'https://x.test']);

    expect(array_map(fn ($b) => $b instanceof EmailDetails ? $b->rows : $b, $blocks))->toBe([
        'Hi Asha,', [['Dates', '1 Dec'], ['Pay', 'Paid']], 'Note: bring your card.', [['Link', 'https://x.test']],
    ]);
});

test('a leave text saved before keeps its details', function () {
    $leave = NotificationSetting::where('key', LET_LEAVE.'@approved')->sole();
    $leave->update(['custom_body' => 'Approved. Enjoy!']);
    $other = NotificationSetting::where('key', MissedPunchNotification::class)->sole();
    $other->update(['custom_body' => 'Please punch.']);

    $migration = require database_path('migrations/2026_12_03_181107_keep_leave_details_in_saved_leave_email_templates.php');
    $migration->up();
    $migration->up();   // twice changes nothing more

    expect($leave->fresh()->custom_body)->toStartWith("Approved. Enjoy!\n\nEmployee: {{employee_details}}")
        ->and(substr_count($leave->fresh()->custom_body, '{{leave_dates}}'))->toBe(1)
        ->and($other->fresh()->custom_body)->toBe('Please punch.');
});
