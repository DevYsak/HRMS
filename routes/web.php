<?php

use App\Http\Controllers\AdmsController;
use App\Http\Controllers\Auth\FirstPasswordController;
use App\Http\Controllers\BiometricDashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentUploadController;
use App\Http\Controllers\Employee360ReportController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LeaveAttachmentController;
use App\Http\Controllers\PayslipController;
use App\Http\Controllers\QaReportController;
use App\Http\Controllers\ReportController;
use App\Livewire\AiAssistantPage;
use App\Livewire\Attendance\AllAttendance;
use App\Livewire\Attendance\AttendanceExceptions;
use App\Livewire\Attendance\AttendanceReports;
use App\Livewire\Attendance\AttendanceSettings;
use App\Livewire\Attendance\AttendanceTracker;
use App\Livewire\Attendance\BiometricControl;
use App\Livewire\Attendance\BiometricSummary;
use App\Livewire\Attendance\CommandCenter;
use App\Livewire\Attendance\ExecutiveAttendance;
use App\Livewire\Attendance\LiveAttendance;
use App\Livewire\Attendance\MissedPunchAllowance;
use App\Livewire\Attendance\PunchExceptions;
use App\Livewire\Attendance\TeamAttendance;
use App\Livewire\AuditLogViewer;
use App\Livewire\Dashboard;
use App\Livewire\DepartmentDashboard;
use App\Livewire\Departments\DepartmentOverview;
use App\Livewire\Documents\DocumentManager;
use App\Livewire\Employees\DataQuality;
use App\Livewire\Employees\Directory;
use App\Livewire\Employees\Employee360;
use App\Livewire\Employees\EmployeeCreate;
use App\Livewire\Employees\EmployeeEdit;
use App\Livewire\Employees\EmployeeImport;
use App\Livewire\Employees\EmployeeIndex;
use App\Livewire\Employees\FinanceEmployeeProfile;
use App\Livewire\Employees\OrgChart;
use App\Livewire\Employees\ProbationConfirmation;
use App\Livewire\Employees\TeamManagement;
use App\Livewire\ExecutiveDashboard;
use App\Livewire\FinanceDashboard;
use App\Livewire\Help\EmployeeGuide;
use App\Livewire\Help\GettingStarted;
use App\Livewire\Holidays\HolidayCalendar;
use App\Livewire\HrAdminDashboard;
use App\Livewire\ManagerDashboard;
use App\Livewire\NotificationsPage;
use App\Livewire\Onboarding\MyOnboarding;
use App\Livewire\Onboarding\OffboardingChecklist;
use App\Livewire\Onboarding\OffboardingManager;
use App\Livewire\Onboarding\OnboardingChecklist;
use App\Livewire\Onboarding\OnboardingManager;
use App\Livewire\Operations\Assets;
use App\Livewire\Operations\Expenses;
use App\Livewire\Overtime\ManageOtRequests;
use App\Livewire\Overtime\MyOtRequests;
use App\Livewire\Overtime\NexflowOtPanel;
use App\Livewire\Overtime\OtWindows;
use App\Livewire\Payroll\AuditTrail as PayrollAuditTrail;
use App\Livewire\Payroll\Components;
use App\Livewire\Payroll\FinanceApproval;
use App\Livewire\Payroll\HistoricalImport;
use App\Livewire\Payroll\Incentives;
use App\Livewire\Payroll\MyPayslips;
use App\Livewire\Payroll\Overview;
use App\Livewire\Payroll\Process;
use App\Livewire\Payroll\Reimbursements;
use App\Livewire\Payroll\SalaryStructures;
use App\Livewire\Performance\AllReviews;
use App\Livewire\Performance\Dashboard as PerformanceDashboard;
use App\Livewire\Performance\EmployeeScorecard;
use App\Livewire\Performance\Goals;
use App\Livewire\Performance\IncrementCenter;
use App\Livewire\Performance\KpiDashboard;
use App\Livewire\Performance\KpiManagement;
use App\Livewire\Performance\KpiTemplates;
use App\Livewire\Performance\ManagePips;
use App\Livewire\Performance\ManagePromotions;
use App\Livewire\Performance\MyKpis;
use App\Livewire\Performance\MyPip;
use App\Livewire\Performance\MyPromotions;
use App\Livewire\Performance\MyReview;
use App\Livewire\Performance\MyWarnings;
use App\Livewire\Performance\PerformanceCycles;
use App\Livewire\Performance\ReviewTasks;
use App\Livewire\Performance\TeamReviews;
use App\Livewire\Performance\WarningLetters;
use App\Livewire\Profile\EmployeeProfile;
use App\Livewire\Profile\MyProfile;
use App\Livewire\Qa\QaAudit;
use App\Livewire\Settings\ApprovalMatrix;
use App\Livewire\Settings\ApprovalPolicySettings;
use App\Livewire\Settings\ControlPanel;
use App\Livewire\Settings\CoordinatorAssignments;
use App\Livewire\Settings\DataManagement;
use App\Livewire\Settings\DepartmentManager;
use App\Livewire\Settings\EmploymentTypeManager;
use App\Livewire\Settings\ImportExportCentre;
use App\Livewire\Settings\JobTitleManager;
use App\Livewire\Settings\MenuSettings;
use App\Livewire\Settings\ModuleSettings;
use App\Livewire\Settings\MyNotificationPreferences;
use App\Livewire\Settings\NotificationSettings;
use App\Livewire\Settings\OnboardingTemplateManager;
use App\Livewire\Settings\OnboardingTemplateTaskManager;
use App\Livewire\Settings\ProfileFieldSettings;
use App\Livewire\Settings\RoleManager;
use App\Livewire\Settings\SalaryCycleManager;
use App\Livewire\Settings\UiThemeSettings;
use App\Livewire\Settings\WorkModeManager;
use App\Livewire\TimeOff\AllTimeOff;
use App\Livewire\TimeOff\BulkLeaveAssignment;
use App\Livewire\TimeOff\EmployeeLeaveDetail;
use App\Livewire\TimeOff\FinanceEncashments;
use App\Livewire\TimeOff\HistoricalBalances;
use App\Livewire\TimeOff\LeaveAllocationPolicies;
use App\Livewire\TimeOff\LeaveCarryForward;
use App\Livewire\TimeOff\LeaveManagement;
use App\Livewire\TimeOff\LeavePolicyEditor;
use App\Livewire\TimeOff\LeaveReconciliation;
use App\Livewire\TimeOff\LeaveRegularisation;
use App\Livewire\TimeOff\LeaveRequestDetail;
use App\Livewire\TimeOff\LeaveRequests;
use App\Livewire\TimeOff\LeaveYearRollover;
use App\Livewire\TimeOff\MyTimeOff;
use App\Livewire\TimeOff\TeamTimeOff;
use App\Livewire\TimeOff\TimeOffSettings;
use App\Livewire\Wfh\ManageWfhRequests;
use App\Livewire\Wfh\MyWfhRequests;
use App\Models\IncrementProposal;
use App\Services\Payroll\PayrollAccess;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Features;

// ======================================================
// eSSL ADMS push receiver — no auth, device posts directly
// ======================================================
Route::prefix('iclock')->name('adms.')->group(function () {
    Route::get('/cdata', [AdmsController::class, 'options']);
    Route::post('/cdata', [AdmsController::class, 'upload']);
    Route::get('/getrequest', [AdmsController::class, 'getRequest']);
    Route::post('/devicecmd', [AdmsController::class, 'deviceCmd']);
});

// ======================================================
// Public routes
// ======================================================
Route::view('/welcome', 'welcome', [
    'canRegister' => Features::enabled(Features::registration()),
])->name('home');

// Payslip authenticity check — reached by scanning the QR on a payslip PDF.
// Public by design (banks/landlords verify without an account) but the URL
// must carry a valid signature, so slips can't be enumerated by id.
Route::get('/payslips/{payslip}/verify', [PayslipController::class, 'verify'])
    ->middleware(['signed', 'module:payslips'])
    ->name('payroll.payslips.verify');

// Accepting a login invitation. Public by necessity — the employee has no
// session yet — and safe because the token is single-use, expiring, and
// revoked the moment HR resends. Accepting grants nothing on its own: the
// employee still signs in through the normal login form.
Route::get('/invite/accept/{token}', [InvitationController::class, 'accept'])
    ->name('invite.accept');

// ======================================================
// Authenticated + Email Verified routes
// ======================================================
// 'verified' was applied here but never did anything: it only blocks users
// whose model implements MustVerifyEmail, and User deliberately does not —
// Pulse accounts are created by HR against known work addresses, so there is
// nobody to verify an address to. Leaving the middleware in place implied a
// control that did not exist. Accounts are gated by HR creation and by
// CheckActiveEmployee instead.
Route::middleware(['auth'])->group(function () {

    // First sign-in on an issued credential. EnsurePasswordChanged confines a
    // reset-required account to these two routes (and logout).
    Route::get('/set-password', [FirstPasswordController::class, 'show'])->name('password.first-change');
    Route::post('/set-password', [FirstPasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('password.first-change.update');

    // Dashboard
    // "/" opens the user's landing dashboard (DashboardAccess); /dashboard/main
    // is the Main Dashboard itself, for anyone granted it.
    Route::get('/', Dashboard::class)->name('dashboard');
    Route::get('/dashboard/main', Dashboard::class)->name('dashboard.main')->middleware('can:open-main-dashboard');

    // "Login as" impersonation — permission 'impersonate' (HR Admin by default).
    // (stop is declared first so it isn't captured by the {user} binding)
    Route::get('/impersonate/stop', [ImpersonationController::class, 'stop'])->name('impersonate.stop');

    // A leave request's supporting document (private disk): the owner, or
    // someone whose leave reach covers the employee (checked in the controller).
    Route::get('/leave-attachments/{attachment}', LeaveAttachmentController::class)->name('leave-attachments.show');
    Route::post('/impersonate/{user}', [ImpersonationController::class, 'start'])->name('impersonate.start');

    // AI Assistant full page
    Route::get('/ai-assistant', AiAssistantPage::class)->name('ai.assistant');

    // The employee's own profile. Distinct from /settings/profile, which stays
    // account-level (email verification, deletion) inside the settings shell.
    Route::get('/my-profile', MyProfile::class)->name('profile.me');

    // Employee Guide — how-to for every employee feature. Open to any signed-in
    // user; it only links to pages, each of which keeps its own guards.
    Route::get('/help/employee-guide', EmployeeGuide::class)->name('help.employee-guide');
    // New-employee tutorial: first sign-in, password, profile and leave.
    Route::get('/help/getting-started', GettingStarted::class)->name('help.getting-started');

    // Holiday calendar — every employee, their own calendar only.
    Route::get('/holidays', HolidayCalendar::class)->name('holidays.calendar');

    // Coordinator assignments — assign_coordinators, checked in the component.
    Route::get('/settings/coordinators', CoordinatorAssignments::class)->name('settings.coordinators');

    // Personal notification preferences (optional events only).
    Route::get('/settings/my-notifications', MyNotificationPreferences::class)->name('settings.my-notifications');

    // --------------------------------------------------
    // Employees module
    // --------------------------------------------------
    Route::prefix('employees')->name('employees.')->group(function () {
        // All authenticated users may browse the directory and org chart
        Route::get('/', EmployeeIndex::class)->name('index');
        Route::get('/directory', Directory::class)->name('directory');
        Route::get('/org-chart', OrgChart::class)->name('org-chart');

        // People → Data Quality: read-only org structure & data-quality audit,
        // limited to the departments the viewer's scope reaches.
        Route::get('/data-quality', DataQuality::class)->name('data-quality')->middleware('can:view_hr_data_quality');

        // Finance read-only salary/bank profile
        Route::get('/{employee}/finance-profile', FinanceEmployeeProfile::class)
            ->name('finance-profile')
            ->middleware('role:view-finance-profile');

        // Employee 360° — HR, Department Heads and Managers (View Employee
        // 360°); whose page opens is checked against the scope in the page.
        Route::get('/{employee}/360', Employee360::class)->name('360')->middleware('can:view_employee_360');
        Route::get('/{employee}/360/report', Employee360ReportController::class)->name('360.report')->middleware('can:view_employee_360');

        // Probation: the line approver confirms (step 1), HR co-approves (step
        // 2). Whose probation opens is checked against the scope in the page.
        Route::get('/{employee}/probation', ProbationConfirmation::class)->name('probation')->middleware('can:view_probation');

        // HR / admin only
        Route::middleware('role:manage-employees')->group(function () {
            Route::get('/teams', TeamManagement::class)->name('teams');
            Route::get('/create', EmployeeCreate::class)->name('create');
            Route::get('/import', EmployeeImport::class)->name('import');
            Route::get('/{employee}/edit', EmployeeEdit::class)->name('edit');
            // Redesigned profile view; the full 15-tab record stays at /edit
            // while its tabs migrate onto the shared profile components.
            Route::get('/{employee}/profile', EmployeeProfile::class)->name('profile');
            Route::get('/{employee}/onboarding', OnboardingChecklist::class)->name('onboarding');
            Route::get('/{employee}/offboarding', OffboardingChecklist::class)->name('offboarding');
            Route::get('/onboarding-manager', OnboardingManager::class)->name('onboarding-manager');
            Route::get('/offboarding-manager', OffboardingManager::class)->name('offboarding-manager');
        });
    });

    // --------------------------------------------------
    // Time Off module
    // --------------------------------------------------
    Route::prefix('time-off')->name('time-off.')->group(function () {
        Route::get('/my', MyTimeOff::class)->name('my');
        Route::middleware('role:approve-leave')->group(function () {
            Route::get('/team', TeamTimeOff::class)->name('team');
            Route::get('/employees', AllTimeOff::class)->name('employees');
        });
        // A Director or HR gives the final approval (D3); Finance still sees
        // what is approved and any legacy second-stage request.
        Route::get('/encashments', FinanceEncashments::class)->name('encashments')->middleware('role:approve-finance,manage-leave-encashment,decide-leave-encashment');
        Route::get('/bulk-assign', BulkLeaveAssignment::class)->name('bulk-assign')->middleware('role:manage-settings');
        Route::get('/leave-policies', LeaveAllocationPolicies::class)->name('leave-policies')->middleware('role:manage-settings');
        // Bulk migration of years that were never kept in this system. Import
        // is preview-first because most of those years arrive with a closing
        // balance and no usage, and what that means has to be visible before
        // anything is written.
        Route::get('/historical-balances', HistoricalBalances::class)->name('historical-balances')
            ->middleware('can:manage_leave_balances');

        // Year-end carry forward. Preview is separate from apply on purpose:
        // this changes entitlement, so nothing runs until HR approves the list.
        Route::get('/carry-forward', LeaveCarryForward::class)->name('carry-forward')
            ->middleware('can:view_leave_carry_forward');

        // Leave regularisation. The queue lives here; the approval chain does
        // not — it is the existing manager -> HR -> admin pipeline in
        // AttendanceService, shared with attendance corrections.
        Route::get('/regularisation', LeaveRegularisation::class)->name('regularisation')
            ->middleware('can:view_leave_regularisation');

        Route::get('/settings', TimeOffSettings::class)->name('settings')->middleware('role:manage-settings');

        // HR Leave Management (Phase 2D). Each action inside re-authorises on
        // the server; the route gate only decides who may open the page.
        Route::get('/leave-management', LeaveManagement::class)->name('leave-management')
            ->middleware('can:view_leave_management');
        Route::get('/leave-management/employees/{employee}', EmployeeLeaveDetail::class)->name('leave-management.employee')
            ->middleware('can:view_leave_management');
        // HR leave requests: the list and one request's detail. Open to anyone
        // who manages leave or decides it (LeaveRequestAccess, checked in
        // mount); every action re-authorises against the approval policy.
        Route::get('/leave-management/requests', LeaveRequests::class)->name('leave-requests');
        Route::get('/leave-management/requests/{leaveRequest}', LeaveRequestDetail::class)->name('leave-requests.show');
        Route::get('/leave-management/year-rollover', LeaveYearRollover::class)->name('year-rollover')
            ->middleware('can:run_leave_rollover');
        Route::get('/leave-management/reconciliation', LeaveReconciliation::class)->name('reconciliation')
            ->middleware('can:reconcile_leave');
        // Leave V2: policies, the annual paid cap, subtype rules and assignments.
        // Settings-level, like the other leave configuration pages.
        Route::get('/leave-management/policies', LeavePolicyEditor::class)->name('policies')
            ->middleware('role:manage-settings');
    });

    // --------------------------------------------------
    // Attendance module
    // --------------------------------------------------
    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/my', AttendanceTracker::class)->name('my');
        // Coordinators and HR — monitor_attendance_exceptions, checked in the component.
        Route::get('/exceptions', AttendanceExceptions::class)->name('exceptions');
        // Live Attendance — view_live_attendance; its scope decides whose attendance shows.
        Route::get('/live', LiveAttendance::class)->name('live')->middleware('can:view_live_attendance');
        // Attendance Reports — leave approvers, or anyone whose view_attendance reaches
        // beyond their own record (e.g. a Coordinator's department); checked in the page.
        Route::get('/reports', AttendanceReports::class)->name('reports');
        // Missed Punches — weekly allowance, flags and HR review; manage_attendance, checked in the page.
        Route::get('/missed-punches', MissedPunchAllowance::class)->name('missed-punches');
        // Punch Exceptions — IN / OUT for a missed face or ID card punch, and suspected proxy; manage_attendance, checked in the page.
        Route::get('/punch-exceptions', PunchExceptions::class)->name('punch-exceptions');
        Route::middleware('role:approve-leave')->group(function () {
            Route::get('/team', TeamAttendance::class)->name('team');
            Route::get('/employees', AllAttendance::class)->name('employees');
            Route::get('/command-center', CommandCenter::class)->name('command-center');
            Route::get('/executive', ExecutiveAttendance::class)->name('executive');
            Route::get('/biometric-control', BiometricControl::class)->name('biometric-control');
        });
        Route::get('/settings', AttendanceSettings::class)->name('settings')->middleware('role:manage-settings');
        Route::get('/biometric-summary', BiometricSummary::class)->name('biometric-summary')->middleware('role:approve-leave');

        // Standalone v2 dashboard (Python-style UI, live engine data via same-origin proxy)
        Route::middleware('role:approve-leave')->group(function () {
            Route::get('/dashboard-v2', [BiometricDashboardController::class, 'index'])->name('dashboard-v2');
            Route::get('/dashboard-v2/api/{path}', [BiometricDashboardController::class, 'proxy'])
                ->where('path', '.*')->name('dashboard-v2.proxy');
        });
    });

    // --------------------------------------------------
    // Overtime module
    // --------------------------------------------------
    Route::prefix('overtime')->name('overtime.')->group(function () {
        Route::get('/my', MyOtRequests::class)->name('my');
        Route::get('/manage', ManageOtRequests::class)->name('manage')->middleware('role:approve-ot');
        Route::get('/nexflow', NexflowOtPanel::class)->name('nexflow')->middleware('role:approve-ot');
        // Company-approved OT windows (HR / Director) — requests are refused outside one.
        Route::get('/windows', OtWindows::class)->name('windows')->middleware('role:manage-employees');
    });

    // --------------------------------------------------
    // My Onboarding — the employee's own checklist.
    //
    // Deliberately outside the employees/* group: every onboarding screen sat
    // behind role:manage-employees, so new joiners were assigned tasks they
    // could not see. This one is scoped to the signed-in employee's own
    // records, so it needs no extra role.
    // --------------------------------------------------
    Route::get('/my-onboarding', MyOnboarding::class)->name('onboarding.my');

    // --------------------------------------------------
    // Work From Home module
    // --------------------------------------------------
    Route::prefix('wfh')->name('wfh.')->group(function () {
        Route::get('/my', MyWfhRequests::class)->name('my');
        Route::get('/manage', ManageWfhRequests::class)->name('manage')->middleware('role:approve-wfh');
    });

    // --------------------------------------------------
    // Payroll module
    // --------------------------------------------------
    // The whole module is refused while Payroll & Payslips is switched off
    // (System Settings › Modules) — on top of, never instead of, each route's
    // own permission.
    Route::prefix('payroll')->name('payroll.')->middleware('module:payroll')->group(function () {
        // Own payslips — view_payslips (every built-in role holds it by default).
        Route::get('/my-payslips', MyPayslips::class)->name('payslips')->middleware(['module:payslips', 'can:view_payslips']);
        Route::get('/payslips/{payslip}/download', [PayslipController::class, 'download'])
            ->name('payslips.download')->middleware('module:payslips');
        // Combined multi-month print (max 6) — ?ids[]=1&ids[]=2
        Route::get('/payslips/print-combined', [PayslipController::class, 'downloadCombined'])
            ->name('payslips.print-combined')->middleware('module:payslips');

        // Payroll administration — run_payroll AND company-wide payroll reach
        // (Phase 4: permission = action, scope = whose payroll; a scoped
        // payroll grant cannot open company-wide payroll pages).
        Route::middleware(['role:run-payroll', 'can:payroll-company'])->group(function () {
            Route::get('/overview', Overview::class)->name('overview');
            Route::get('/components', Components::class)->name('components')->middleware('can:manage_salary_components');
            Route::get('/structures', SalaryStructures::class)->name('structures')->middleware('can:manage_salary_components');
            Route::get('/historical-import', HistoricalImport::class)->name('historical-import');
            Route::get('/process', Process::class)->name('process');
            Route::get('/incentives', Incentives::class)->name('incentives');
            Route::get('/reimbursements', Reimbursements::class)->name('reimbursements');
            Route::get('/audit-trail', PayrollAuditTrail::class)->name('audit-trail');
            // Admin bulk download — many employees' payslips for one run, zipped
            // (distinct from the self-service print-combined above).
            Route::get('/payslips/download-bulk', [PayslipController::class, 'downloadBulkZip'])
                ->name('payslips.download-bulk');
        });

        // Finance approval — Finance/Director/Super Admin (legacy + any configured
        // step's approver), OR HR Admin, who may hold an "HR Review" step under a
        // configured policy despite not having approve-finance. Real per-step
        // eligibility is enforced in FinanceApproval/PayrollService.
        Route::get('/finance-approve', FinanceApproval::class)->name('finance-approve')
            ->middleware(['role:run-payroll,approve-finance', 'can:payroll-company']);
    });

    // --------------------------------------------------
    // Role-specific Dashboards
    // --------------------------------------------------
    // Each role dashboard is gated server-side — company-wide figures and
    // payroll data must not be reachable by typing the URL.
    // Dashboard Access permissions (Roles & Permissions) decide each one.
    Route::get('/dashboard/executive', ExecutiveDashboard::class)->name('dashboard.executive')
        ->middleware('can:open-executive-dashboard');
    // Director landing — reuses the ExecutiveDashboard component (no new page/component).
    Route::get('/dashboard/director', ExecutiveDashboard::class)->name('dashboard.director')
        ->middleware('can:open-executive-dashboard');
    Route::get('/dashboard/finance', FinanceDashboard::class)->name('dashboard.finance')
        ->middleware(['can:open-finance-dashboard', 'module:payroll']);
    Route::get('/dashboard/hr-admin', HrAdminDashboard::class)->name('dashboard.hr-admin')
        ->middleware('can:view_hr_dashboard');
    // Team View and Department View: Dashboard Access permissions at an allowed
    // scope. Their approve / reject buttons still check Approve Leave.
    Route::get('/dashboard/manager', ManagerDashboard::class)->name('dashboard.manager')
        ->middleware('can:open-team-dashboard');
    Route::get('/dashboard/department', DepartmentDashboard::class)->name('dashboard.department')
        ->middleware('can:open-department-dashboard');
    // One department's workspace — the component allows only a department
    // inside the viewer's view_attendance reach (HR: every department).
    Route::get('/departments/{department}', DepartmentOverview::class)->name('departments.show')
        ->middleware('can:view_attendance');

    // --------------------------------------------------
    // Performance module
    // --------------------------------------------------
    Route::prefix('performance')->name('performance.')->group(function () {
        // Unified "My Performance" dashboard (Nexflow-style overview)
        Route::get('/dashboard', PerformanceDashboard::class)->name('dashboard');

        // All authenticated employees can view their own review, goals, and KPIs
        Route::get('/my', MyReview::class)->name('my');
        Route::get('/goals', Goals::class)->name('goals');
        Route::get('/my-kpis', MyKpis::class)->name('my-kpis');
        Route::get('/scorecard/{id}', EmployeeScorecard::class)->name('scorecard');

        // Multi-reviewer queue — anyone can be a participant (team lead, dept head, additional)
        Route::get('/review-tasks', ReviewTasks::class)->name('review-tasks');

        // Increment letter download — own letter, or HR/admin
        Route::get('/increments/letter/{proposal}', function (IncrementProposal $proposal) {
            $user = auth()->user();
            // Own letter, or payroll access within reach — the letter states
            // revised pay, which managing employees alone does not open.
            abort_unless(
                $proposal->employee?->user_id === $user->id
                || ($proposal->employee && app(PayrollAccess::class)->covers($user, $proposal->employee)),
                403,
            );
            abort_unless($proposal->letter_path && Storage::disk('local')->exists($proposal->letter_path), 404);

            return Storage::disk('local')->download(
                $proposal->letter_path,
                "increment-letter-{$proposal->cycle->financial_year}.pdf",
            );
        })->name('increments.letter');

        // Managers, Directors, HR, Finance can see team reviews
        Route::get('/team', TeamReviews::class)->name('team')->middleware('role:review-performance');
        // KPIs of a cycle over the reviewer's scope (configuring stays on KPI Templates).
        Route::get('/kpi-management', KpiManagement::class)->name('kpi-management')->middleware('role:review-performance');

        // HR / admin only — all reviews and cycle management
        Route::middleware('role:manage-employees')->group(function () {
            Route::get('/employees', AllReviews::class)->name('employees');
            Route::get('/cycles', PerformanceCycles::class)->name('cycles');
            Route::get('/increments', IncrementCenter::class)->name('increments');
            Route::get('/kpi-dashboard', KpiDashboard::class)->name('kpi-dashboard');
            Route::get('/kpi-templates', KpiTemplates::class)->name('kpi-templates');
            Route::get('/warnings/manage', WarningLetters::class)->name('warnings.manage');
        });

        // Employee warnings (can be accessed by employee)
        Route::get('/my-warnings', MyWarnings::class)->name('my-warnings');

        // Performance Improvement Plans
        Route::prefix('pip')->name('pip.')->group(function () {
            Route::get('/my', MyPip::class)->name('my');
            Route::get('/manage', ManagePips::class)->name('manage')->middleware('role:review-performance');
        });

        // Promotions & Rewards
        Route::prefix('promotions')->name('promotions.')->group(function () {
            Route::get('/my', MyPromotions::class)->name('my');
            Route::get('/manage', ManagePromotions::class)->name('manage')->middleware('role:review-performance');
        });
    });

    // --------------------------------------------------

    // --------------------------------------------------
    // Operations module
    // --------------------------------------------------
    Route::prefix('operations')->name('operations.')->group(function () {
        // All authenticated users can submit and view their own expense claims
        Route::get('/expenses', Expenses::class)->name('expenses');
        // Asset management is HR / admin only
        Route::get('/assets', Assets::class)->name('assets')->middleware('role:manage-employees');
    });

    // --------------------------------------------------
    // Documents module
    // --------------------------------------------------
    Route::get('/documents', DocumentManager::class)->name('documents.index');

    // Upload routes — standard controller POST (not Livewire) for reliable file handling
    Route::post('/documents/upload', [DocumentUploadController::class, 'store'])
        ->name('documents.upload')
        ->middleware('role:manage-documents');
    Route::post('/documents/upload-personal', [DocumentUploadController::class, 'storePersonal'])
        ->name('documents.upload-personal');

    Route::middleware('role:manage-documents')->group(function () {
        Route::get('/documents/experience-letter/{employee}', [DocumentController::class, 'experienceLetter'])->name('documents.experience-letter');
    });
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])
        ->name('documents.download')
        ->middleware('signed');
    Route::get('/documents/{document}/view', [DocumentController::class, 'view'])
        ->name('documents.view')
        ->middleware('signed');

    // --------------------------------------------------
    // Reports (downloadable exports)
    // --------------------------------------------------
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/payroll-summary.pdf', [ReportController::class, 'payrollSummaryPdf'])
            ->name('payroll-summary')
            ->middleware(['role:run-payroll', 'module:payroll', 'can:payroll-company']);

        // Payroll reports (12 types) — Phase 6
        // Salary and payroll exports: company-level payroll authorisation;
        // the bank-transfer file also needs export_bank_transfer (Phase 4).
        Route::middleware(['role:run-payroll', 'module:payroll', 'can:payroll-company'])->group(function () {
            Route::get('/payroll-register.csv', [ReportController::class, 'payrollRegisterCsv'])->name('payroll-register');
            Route::get('/salary-register.csv', [ReportController::class, 'salaryRegisterCsv'])->name('salary-register');
            Route::get('/bank-transfer.csv', [ReportController::class, 'bankTransferReportCsv'])->name('bank-transfer')->middleware('can:export_bank_transfer');
            Route::get('/pf-report.csv', [ReportController::class, 'providentFundReportCsv'])->name('pf-report');
            Route::get('/esi-report.csv', [ReportController::class, 'esiReportCsv'])->name('esi-report');
            Route::get('/pt-report.csv', [ReportController::class, 'professionalTaxReportCsv'])->name('pt-report');
            Route::get('/tds-report.csv', [ReportController::class, 'tdsReportCsv'])->name('tds-report');
            Route::get('/cost-center-report.csv', [ReportController::class, 'costCenterReportCsv'])->name('cost-center-report');
            Route::get('/department-payroll-report.csv', [ReportController::class, 'departmentPayrollReportCsv'])->name('department-payroll-report');
            Route::get('/payroll-monthly-summary.csv', [ReportController::class, 'payrollMonthlySummaryCsv'])->name('payroll-monthly-summary');
            Route::get('/payroll-yearly-summary.csv', [ReportController::class, 'payrollYearlySummaryCsv'])->name('payroll-yearly-summary');
            Route::get('/payroll-variance-report.csv', [ReportController::class, 'payrollVarianceReportCsv'])->name('payroll-variance-report');
        });
        Route::get('/attendance-summary.csv', [ReportController::class, 'attendanceSummaryCsv'])
            ->name('attendance-summary')
            ->middleware('role:approve-leave');
        Route::get('/ot-records.csv', [ReportController::class, 'otRecordsCsv'])
            ->name('ot-records')
            ->middleware('role:approve-ot');
        Route::get('/department-ot.csv', [ReportController::class, 'departmentOtCsv'])
            ->name('department-ot')
            ->middleware('role:approve-ot');
        Route::get('/monthly-ot.csv', [ReportController::class, 'monthlyOtCsv'])
            ->name('monthly-ot')
            ->middleware('role:approve-ot');
        Route::get('/nexflow-sync-log.csv', [ReportController::class, 'nexflowSyncLogCsv'])
            ->name('nexflow-sync-log')
            ->middleware('role:approve-ot');

        // Performance reports — HR admin / performance reviewer access
        Route::get('/performance-summary.csv', [ReportController::class, 'performanceSummaryCsv'])
            ->name('performance-summary')
            ->middleware('role:manage-employees');
        Route::get('/kpi-summary.csv', [ReportController::class, 'kpiSummaryCsv'])
            ->name('kpi-summary')
            ->middleware('role:manage-employees');
        Route::get('/department-performance.csv', [ReportController::class, 'departmentPerformanceCsv'])
            ->name('department-performance')
            ->middleware('role:manage-employees');
        Route::get('/promotion-pipeline.csv', [ReportController::class, 'promotionPipelineCsv'])
            ->name('promotion-pipeline')
            ->middleware('role:manage-employees');
        Route::get('/warning-letter-report.csv', [ReportController::class, 'warningLetterReportCsv'])
            ->name('warning-letter-report')
            ->middleware('role:manage-employees');
        Route::get('/pip-progress.csv', [ReportController::class, 'pipProgressReportCsv'])
            ->name('pip-progress')
            ->middleware('role:manage-employees');
        Route::get('/leave-utilization.csv', [ReportController::class, 'leaveUtilizationCsv'])
            ->name('leave-utilization')
            ->middleware('role:approve-leave');
        Route::get('/leave-encashment-report.csv', [ReportController::class, 'leaveEncashmentReportCsv'])
            ->name('leave-encashment-report')
            ->middleware('role:approve-leave');
        Route::get('/attendance-compliance.csv', [ReportController::class, 'attendanceComplianceCsv'])
            ->name('attendance-compliance')
            ->middleware('role:approve-leave');
        Route::get('/employee-lifecycle.csv', [ReportController::class, 'employeeLifecycleCsv'])
            ->name('employee-lifecycle')
            ->middleware('role:manage-employees');

        // Enterprise attendance reports (13 types) — CSV + PDF, shared builder.
        // Same gate and reach as the Attendance Reports page (checked in the controller).
        Route::get('/attendance-report.csv', [ReportController::class, 'attendanceReportCsv'])
            ->name('attendance-report-csv');
        Route::get('/attendance-report.pdf', [ReportController::class, 'attendanceReportPdf'])
            ->name('attendance-report-pdf');
        // The Excel workbook: summary, late marks, detailed attendance, shift changes.
        Route::get('/attendance-workbook.xlsx', [ReportController::class, 'attendanceWorkbook'])
            ->name('attendance-workbook');
    });

    // --------------------------------------------------
    // Notifications inbox (full page)
    // --------------------------------------------------
    Route::get('/notifications', NotificationsPage::class)->name('notifications.index');

    // --------------------------------------------------
    // Settings (general — company settings)
    // --------------------------------------------------
    Route::livewire('settings/general', 'pages::settings.general')->name('settings.general')
        ->middleware('role:manage-settings');

    // --------------------------------------------------
    // Phase 1A — Employee configuration settings
    // --------------------------------------------------
    Route::middleware('role:manage-settings')->prefix('settings')->name('settings.')->group(function () {
        Route::get('/control-panel', ControlPanel::class)->name('control-panel');
        Route::get('/data-management', DataManagement::class)->name('data-management');
        Route::get('/departments', DepartmentManager::class)->name('departments');
        Route::get('/roles', RoleManager::class)->name('roles');
        // Who approves what — read-only map of the current approval policy.
        Route::get('/approval-matrix', ApprovalMatrix::class)->name('approval-matrix');
        Route::get('/employment-types', EmploymentTypeManager::class)->name('employment-types');
        Route::get('/work-modes', WorkModeManager::class)->name('work-modes');
        Route::get('/salary-cycles', SalaryCycleManager::class)->name('salary-cycles')->middleware('module:payroll');
        Route::get('/payroll-approval-policy', ApprovalPolicySettings::class)->name('payroll-approval-policy')->middleware('module:payroll');
        Route::get('/modules', ModuleSettings::class)->name('modules');
        Route::get('/job-titles', JobTitleManager::class)->name('job-titles');
        Route::get('/profile-fields', ProfileFieldSettings::class)->name('profile-fields');
        Route::get('/menu', MenuSettings::class)->name('menu');
        // Brand & Layout — company-wide typography, layout, sidebar, components and colours.
        Route::get('/ui-theme', UiThemeSettings::class)->name('ui-theme');
        Route::get('/notifications', NotificationSettings::class)->name('notifications');
        Route::get('/onboarding-templates', OnboardingTemplateManager::class)->name('onboarding-templates');
        Route::get('/onboarding-templates/{template}/tasks', OnboardingTemplateTaskManager::class)->name('onboarding-template-tasks');
    });

    // Import / Export centre — its own permissions (data_export / data_import),
    // checked in the component, so it is outside the manage-settings group.
    Route::get('/settings/import-export', ImportExportCentre::class)->name('settings.import-export');

    // Activity Log / Audit Trail — View Activity Log or Manage Settings,
    // checked in the component, so it is outside the manage-settings group.
    Route::get('/settings/audit-log', AuditLogViewer::class)->name('settings.audit-log');

    // System → QA & Audit — Super Admin by default (view_qa_audit); records QA only.
    Route::prefix('admin/qa-audit')->name('qa-audit.')->middleware('can:view_qa_audit')->group(function () {
        Route::get('/', QaAudit::class)->name('index');
        Route::get('/report', [QaReportController::class, 'report'])->name('report')->middleware('can:export_qa_report');
        Route::get('/export/{dataset}', [QaReportController::class, 'export'])->name('export')
            ->whereIn('dataset', ['cases', 'findings', 'fixes', 'runs'])->middleware('can:export_qa_report');
        Route::get('/evidence/{evidence}', [QaReportController::class, 'evidence'])->name('evidence');
    });

});

// ======================================================
// Auth-only (no verified required) routes
// ======================================================
Route::middleware(['auth'])->group(function () {
    Route::livewire('invitations/{invitation}/accept', 'pages::teams.accept-invitation')->name('invitations.accept');
});

require __DIR__.'/settings.php';
