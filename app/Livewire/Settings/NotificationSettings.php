<?php

namespace App\Livewire\Settings;

use App\Mail\CustomBroadcastMail;
use App\Models\AttendanceRegularisation;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmailLog;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\MailSetting;
use App\Models\NotificationDepartmentRule;
use App\Models\NotificationRoleSetting;
use App\Models\NotificationSetting;
use App\Models\Role;
use App\Models\User;
use App\Services\AiAssistant;
use App\Services\Audit\AuditService;
use App\Services\Notifications\EmailTemplates;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\NotificationRecipientPolicy;
use App\Services\Notifications\TemplateVariableRenderer;
use App\Services\Security\PeopleScope;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin control panel for every transactional email / notification:
 * per-type channel toggles + subject/body overrides, test send, SMTP status,
 * queue status with retry, and an outgoing-email log. (Phase 2 — Feature 1.)
 */
class NotificationSettings extends Component
{
    use WithPagination;

    /** modules (events, recipients, mail status) | templates | departments | history */
    #[Url(except: 'modules')]
    public string $tab = 'modules';

    public string $search = '';

    // ── Edit modal (event-level, or one role of an event — never both) ─────────
    public bool $showEditModal = false;

    public ?int $editingId = null;

    public ?int $editingRoleId = null;

    public string $custom_subject = '';

    public string $custom_body = '';

    /** @var array<string, string> variable => description, for whichever event is open */
    public array $editVariables = [];

    // ── Preview modal ────────────────────────────────────────────────────────
    public bool $showPreviewModal = false;

    public string $previewSubject = '';

    /** The email itself, as it would be sent. */
    public string $previewHtml = '';

    // ── Test email ──────────────────────────────────────────────────────────────
    public string $testEmail = '';

    // ── Master mail switch ───────────────────────────────────────────────────────
    public bool $mailEnabled = true;

    // ── Compose & send broadcast ─────────────────────────────────────────────────
    public bool $showComposeModal = false;

    public string $composeSubject = '';

    public string $composeBody = '';

    public string $aiPrompt = '';

    public string $recipientSearch = '';

    /** @var array<int, string> selected user ids */
    public array $selectedRecipients = [];

    public bool $selectAllRecipients = false;

    // ── Recipients (per event) ──────────────────────────────────────────
    public bool $showRecipientsModal = false;

    public ?int $recipientsId = null;

    /** @var array<int, string> RBAC role slugs */
    public array $rcIncludeRoles = [];

    /** @var array<int, string> */
    public array $rcExcludeRoles = [];

    /** @var array<int, string> */
    public array $rcUserIds = [];

    /** @var array<int, string> */
    public array $rcDepartmentIds = [];

    public bool $rcApplyToAll = false;

    /** @var array<int, string> named people who never receive this event */
    public array $rcExcludeUserIds = [];

    // ── Department rules ────────────────────────────────────────────
    #[Url(as: 'department', except: null)]
    public ?int $ruleDepartmentId = null;

    public bool $showRuleModal = false;

    public ?string $ruleKey = null;

    public bool $ruleEnabled = true;

    public bool $ruleReplace = false;

    /** @var array<int, string> */
    public array $ruleIncludeRoles = [];

    /** @var array<int, string> */
    public array $ruleIncludeUserIds = [];

    /** @var array<int, string> */
    public array $ruleExcludeRoles = [];

    /** @var array<int, string> */
    public array $ruleExcludeUserIds = [];

    // ── Email history filters ───────────────────────────────────────
    public string $historySearch = '';

    public string $historyEvent = '';

    public string $historyStatus = '';

    public ?int $historyDepartment = null;

    public string $historyFrom = '';

    public string $historyTo = '';

    public bool $rcMandatory = false;

    public function openRecipients(int $id): void
    {
        $this->authorize('manage-settings');

        $setting = NotificationSetting::findOrFail($id);
        $this->recipientsId = $setting->id;
        $this->rcIncludeRoles = array_values($setting->include_roles ?? []);
        $this->rcExcludeRoles = array_values($setting->exclude_roles ?? []);
        $this->rcUserIds = array_map('strval', $setting->include_user_ids ?? []);
        $this->rcDepartmentIds = array_map('strval', $setting->department_ids ?? []);
        $this->rcExcludeUserIds = array_map('strval', $setting->exclude_user_ids ?? []);
        $this->rcApplyToAll = (bool) $setting->apply_to_all;
        $this->rcMandatory = (bool) $setting->is_mandatory;
        $this->resetErrorBag();
        $this->showRecipientsModal = true;
    }

    /**
     * Save who receives the event. Audited by the configuration observer
     * (only the fields that changed).
     */
    public function saveRecipients(): void
    {
        $this->authorize('manage-settings');

        $roles = Role::pluck('slug')->all();
        $this->validate([
            'rcIncludeRoles.*' => ['string', 'in:'.implode(',', $roles)],
            'rcExcludeRoles.*' => ['string', 'in:'.implode(',', $roles)],
            'rcUserIds.*' => ['integer', 'exists:users,id'],
            'rcExcludeUserIds.*' => ['integer', 'exists:users,id'],
            'rcDepartmentIds.*' => ['integer', 'exists:departments,id'],
        ]);

        if (array_intersect($this->rcIncludeRoles, $this->rcExcludeRoles) !== []) {
            $this->addError('rcExcludeRoles', 'A role cannot be both included and excluded.');

            return;
        }

        if (array_intersect($this->rcUserIds, $this->rcExcludeUserIds) !== []) {
            $this->addError('rcExcludeUserIds', 'A person cannot be both added and excluded.');

            return;
        }

        NotificationSetting::findOrFail($this->recipientsId)->update([
            'include_roles' => array_values($this->rcIncludeRoles) ?: null,
            'exclude_roles' => array_values($this->rcExcludeRoles) ?: null,
            'include_user_ids' => array_map('intval', $this->rcUserIds) ?: null,
            'exclude_user_ids' => array_map('intval', $this->rcExcludeUserIds) ?: null,
            'department_ids' => array_map('intval', $this->rcDepartmentIds) ?: null,
            'apply_to_all' => $this->rcApplyToAll,
            'is_mandatory' => $this->rcMandatory,
        ]);

        $this->showRecipientsModal = false;
        \Flux::toast('Recipients saved.', variant: 'success');
    }

    // ── Department rules ────────────────────────────────────────────

    /** Open one event's rule for the chosen department. */
    public function openRule(string $key): void
    {
        $this->authorize('manage-settings');
        $this->assertDepartmentAllowed();
        abort_unless(NotificationSetting::for($key) !== null, 404);

        $rule = NotificationDepartmentRule::where('notification_key', $key)->where('department_id', $this->ruleDepartmentId)->first();
        $this->ruleKey = $key;
        $this->ruleEnabled = $rule?->is_enabled ?? true;
        $this->ruleReplace = $rule?->replace_defaults ?? false;
        $this->ruleIncludeRoles = array_values($rule?->include_roles ?? []);
        $this->ruleIncludeUserIds = array_map('strval', $rule?->include_user_ids ?? []);
        $this->ruleExcludeRoles = array_values($rule?->exclude_roles ?? []);
        $this->ruleExcludeUserIds = array_map('strval', $rule?->exclude_user_ids ?? []);
        $this->resetErrorBag();
        $this->showRuleModal = true;
    }

    /** Save the department's rule for the event; an empty rule is removed (it changes nothing). */
    public function saveRule(): void
    {
        $this->authorize('manage-settings');
        $this->assertDepartmentAllowed();
        abort_unless($this->ruleKey !== null && NotificationSetting::for($this->ruleKey) !== null, 404);

        $roles = Role::pluck('slug')->all();
        $this->validate([
            'ruleIncludeRoles.*' => ['string', 'in:'.implode(',', $roles)],
            'ruleExcludeRoles.*' => ['string', 'in:'.implode(',', $roles)],
            'ruleIncludeUserIds.*' => ['integer', 'exists:users,id'],
            'ruleExcludeUserIds.*' => ['integer', 'exists:users,id'],
        ]);

        if (array_intersect($this->ruleIncludeRoles, $this->ruleExcludeRoles) !== [] || array_intersect($this->ruleIncludeUserIds, $this->ruleExcludeUserIds) !== []) {
            $this->addError('ruleExcludeRoles', 'A role or person cannot be both added and excluded.');

            return;
        }

        if ($this->ruleReplace && $this->ruleIncludeRoles === [] && $this->ruleIncludeUserIds === []) {
            $this->addError('ruleIncludeUserIds', 'Add the roles or people who should receive it instead.');

            return;
        }

        $rule = NotificationDepartmentRule::firstOrNew(['notification_key' => $this->ruleKey, 'department_id' => $this->ruleDepartmentId]);
        $rule->fill([
            'is_enabled' => $this->ruleEnabled,
            'replace_defaults' => $this->ruleReplace,
            'include_roles' => array_values($this->ruleIncludeRoles) ?: null,
            'include_user_ids' => array_map('intval', $this->ruleIncludeUserIds) ?: null,
            'exclude_roles' => array_values($this->ruleExcludeRoles) ?: null,
            'exclude_user_ids' => array_map('intval', $this->ruleExcludeUserIds) ?: null,
        ]);

        if ($rule->isEmpty()) {
            $rule->exists && $rule->delete();
        } else {
            $rule->save();
        }

        $this->showRuleModal = false;
        \Flux::toast('Department rule saved.', variant: 'success');
    }

    /** Turn an event on or off for the chosen department in one click. */
    public function toggleRuleEnabled(string $key): void
    {
        $this->authorize('manage-settings');
        $this->assertDepartmentAllowed();
        abort_unless(NotificationSetting::for($key) !== null, 404);

        $rule = NotificationDepartmentRule::firstOrNew(['notification_key' => $key, 'department_id' => $this->ruleDepartmentId]);
        $rule->is_enabled = ! ($rule->is_enabled ?? true);
        $rule->isEmpty() ? ($rule->exists && $rule->delete()) : $rule->save();
    }

    /** Back to the company-wide settings for this event in this department. */
    public function resetRule(string $key): void
    {
        $this->authorize('manage-settings');
        $this->assertDepartmentAllowed();

        NotificationDepartmentRule::where('notification_key', $key)->where('department_id', $this->ruleDepartmentId)->get()->each->delete();
        $this->showRuleModal = false;
        \Flux::toast('Back to the company-wide settings.', variant: 'success');
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'history')) {
            $this->resetPage('historyPage');
        }
    }

    /** A department the viewer may configure: within their manage_settings reach. */
    private function assertDepartmentAllowed(): void
    {
        abort_unless($this->ruleDepartmentId !== null
            && $this->allowedDepartments()->contains('id', $this->ruleDepartmentId), 403);
    }

    private function allowedDepartments(): Collection
    {
        return app(PeopleScope::class)->departmentOptions(Auth::user(), 'manage_settings');
    }

    public function mount(): void
    {
        $this->authorize('manage-settings');
        $this->testEmail = (string) (auth()->user()?->email ?? '');
        $this->mailEnabled = MailSetting::current()->mail_enabled;
    }

    /**
     * Flip the global master kill switch for all outgoing email.
     */
    public function toggleMasterMail(): void
    {
        $this->authorize('manage-settings');

        $setting = MailSetting::current();
        $setting->update(['mail_enabled' => ! $setting->mail_enabled]);
        $this->mailEnabled = $setting->mail_enabled;

        \Flux::toast(
            $this->mailEnabled ? 'All outgoing email is now enabled.' : 'All outgoing email is now paused.',
            variant: $this->mailEnabled ? 'success' : 'warning',
        );
    }

    /**
     * Open a clean compose modal for a one-off broadcast.
     */
    public function openCompose(): void
    {
        $this->authorize('manage-settings');

        $this->reset([
            'composeSubject', 'composeBody', 'aiPrompt',
            'selectedRecipients', 'selectAllRecipients', 'recipientSearch',
        ]);
        $this->resetValidation();
        $this->showComposeModal = true;
    }

    /**
     * Keep the selection in sync when the "select all" box is toggled.
     */
    public function updatedSelectAllRecipients(bool $value): void
    {
        $this->selectedRecipients = $value
            ? $this->recipientQuery()->pluck('id')->map(fn ($id): string => (string) $id)->all()
            : [];
    }

    /**
     * Draft a subject + body from a short instruction using the AI assistant.
     */
    public function draftWithAi(): void
    {
        $this->authorize('manage-settings');

        $this->validate(
            ['aiPrompt' => ['required', 'string', 'max:500']],
            [],
            ['aiPrompt' => 'instruction'],
        );

        $ai = app(AiAssistant::class);
        $user = Auth::user();

        if (! $ai->enabledForUser($user)) {
            \Flux::toast('AI assistant is not enabled. Configure it in Settings → AI Assistant.', variant: 'danger');

            return;
        }

        $system = 'You draft internal company emails for an HR team. '
            .'Return ONLY a JSON object with exactly two string keys: "subject" and "body". '
            .'The subject must be under 120 characters. The body should be a warm, professional, '
            .'ready-to-send announcement addressed to "Dear team," and signed off from the HR team. '
            .'Do not wrap the JSON in code fences and do not use markdown or placeholders.';

        try {
            $draft = $this->parseAiDraft($ai->ask($system, trim($this->aiPrompt)));
        } catch (\Throwable) {
            \Flux::toast('AI could not draft that right now. Please try again.', variant: 'danger');

            return;
        }

        if ($draft === null) {
            \Flux::toast('AI returned an unexpected response. Please try again.', variant: 'danger');

            return;
        }

        $this->composeSubject = $draft['subject'];
        $this->composeBody = $draft['body'];

        \Flux::toast('Draft ready — review and edit before sending.', variant: 'success');
    }

    /**
     * Parse the AI's JSON reply into a subject/body pair, tolerating stray code
     * fences the model may add.
     *
     * @return array{subject: string, body: string}|null
     */
    protected function parseAiDraft(string $raw): ?array
    {
        $clean = trim((string) preg_replace('/^```(?:json)?|```$/m', '', trim($raw)));
        $data = json_decode($clean, true);

        if (is_array($data) && isset($data['subject'], $data['body'])) {
            return [
                'subject' => trim((string) $data['subject']),
                'body' => trim((string) $data['body']),
            ];
        }

        return null;
    }

    /**
     * Send the composed broadcast to every selected recipient.
     */
    public function sendBroadcast(): void
    {
        $this->authorize('manage-settings');

        $this->validate(
            [
                'composeSubject' => ['required', 'string', 'max:255'],
                'composeBody' => ['required', 'string', 'max:5000'],
                'selectedRecipients' => ['required', 'array', 'min:1'],
            ],
            [],
            ['selectedRecipients' => 'recipients'],
        );

        if (! MailSetting::current()->mail_enabled) {
            \Flux::toast('Outgoing email is paused by the master switch. Enable it before sending.', variant: 'danger');

            return;
        }

        $users = User::query()
            ->whereIn('id', $this->selectedRecipients)
            ->whereNotNull('email')
            ->get(['id', 'name', 'email']);

        $sent = 0;
        $failed = 0;
        $failedIds = [];

        foreach ($users as $recipient) {
            try {
                Mail::to($recipient->email, $recipient->name)
                    ->send(new CustomBroadcastMail($this->composeSubject, $this->composeBody));
                $sent++;
            } catch (\Throwable) {
                $failed++;
                $failedIds[] = $recipient->id;
            }
        }

        // An approved override (R14): always a person's explicit action, so
        // record who sent it, to whom, when, and how it went.
        app(AuditService::class)->event('EMAIL_BROADCAST_SENT', AuditService::SETTINGS, Auth::user(),
            new: [
                'subject' => $this->composeSubject,
                'recipient_user_ids' => $users->pluck('id')->all(),
                'recipient_count' => $users->count(),
                'sent' => $sent,
                'failed' => $failed,
                'failed_user_ids' => $failedIds,
                'sent_at' => now()->toDateTimeString(),
            ],
            module: 'notifications');

        $this->showComposeModal = false;
        $this->reset([
            'composeSubject', 'composeBody', 'aiPrompt',
            'selectedRecipients', 'selectAllRecipients', 'recipientSearch',
        ]);

        \Flux::toast(
            $failed === 0
                ? "Broadcast sent to {$sent} recipient(s)."
                : "Sent to {$sent}, {$failed} failed. Check the email log below.",
            variant: $failed === 0 ? 'success' : 'warning',
        );
    }

    /**
     * Base query for selectable recipients: every employee-linked user that has
     * an email address, regardless of employment status, filtered by search.
     *
     * @return Builder<User>
     */
    protected function recipientQuery(): Builder
    {
        return User::query()
            ->whereHas('employee')
            ->whereNotNull('email')
            ->when($this->recipientSearch !== '', function (Builder $q): void {
                $q->where(function (Builder $w): void {
                    $w->where('name', 'like', '%'.$this->recipientSearch.'%')
                        ->orWhere('email', 'like', '%'.$this->recipientSearch.'%');
                });
            })
            ->orderBy('name');
    }

    private const CHANNEL_FIELDS = ['mail_enabled', 'database_enabled', 'is_automatic'];

    /**
     * Flip a boolean channel flag for a single notification type.
     */
    public function toggle(int $id, string $field): void
    {
        $this->authorize('manage-settings');

        if (! in_array($field, self::CHANNEL_FIELDS, true)) {
            return;
        }

        $setting = NotificationSetting::findOrFail($id);
        $setting->update([$field => ! $setting->{$field}]);

        \Flux::toast('Setting updated.', variant: 'success');
    }

    /**
     * The same toggle, for one role's override within an event.
     */
    public function toggleRole(int $id, string $field): void
    {
        $this->authorize('manage-settings');

        if (! in_array($field, self::CHANNEL_FIELDS, true)) {
            return;
        }

        $setting = NotificationRoleSetting::findOrFail($id);
        $setting->update([$field => ! $setting->{$field}]);

        \Flux::toast('Setting updated.', variant: 'success');
    }

    /** Open the template of an event or stage: what is sent now, saved or standard, ready to change. */
    public function openEdit(int $id): void
    {
        $this->authorize('manage-settings');

        $setting = NotificationSetting::findOrFail($id);
        abort_unless(EmailTemplates::editable($setting->key), 404);
        $this->editingId = $setting->id;
        $this->editingRoleId = null;
        $this->fillTemplate($setting->key, $setting->custom_subject, $setting->custom_body);
    }

    /**
     * The same edit modal, scoped to one role's template within an event.
     */
    public function openEditRole(int $id): void
    {
        $this->authorize('manage-settings');

        $roleSetting = NotificationRoleSetting::with('notificationSetting')->findOrFail($id);
        abort_unless(EmailTemplates::editable($roleSetting->notificationSetting->key), 404);
        $this->editingId = null;
        $this->editingRoleId = $roleSetting->id;
        $this->fillTemplate($roleSetting->notificationSetting->key, $roleSetting->custom_subject, $roleSetting->custom_body);
    }

    private function fillTemplate(string $key, ?string $subject, ?string $body): void
    {
        $inherited = $this->inheritedTemplate();
        $this->custom_subject = $subject ?: $inherited['subject'];
        $this->custom_body = $body ?: $inherited['body'];
        $this->editVariables = app(NotificationCatalog::class)->variablesFor($key);
        $this->resetErrorBag();
        $this->showEditModal = true;
    }

    /**
     * What the open template is without a text of its own: the event's saved
     * one for a stage or a role, else the standard one.
     *
     * @return array{subject: string, body: string}
     */
    private function inheritedTemplate(): array
    {
        $key = (string) $this->currentEditEventKey();
        $standard = app(EmailTemplates::class)->standard($key);
        $event = $this->editingRoleId !== null || str_contains($key, '@')
            ? NotificationSetting::where('key', NotificationCatalog::parentKey($key))->first()
            : null;

        return ['subject' => $event?->custom_subject ?: $standard['subject'], 'body' => $event?->custom_body ?: $standard['body']];
    }

    /** Put the standard text back in the editor; saving then keeps it standard. */
    public function resetTemplate(): void
    {
        $this->authorize('manage-settings');
        $inherited = $this->inheritedTemplate();
        $this->custom_subject = $inherited['subject'];
        $this->custom_body = $inherited['body'];
        $this->resetErrorBag();
    }

    public function saveEdit(): void
    {
        $this->authorize('manage-settings');

        $this->validate([
            'custom_subject' => ['nullable', 'string', 'max:255'],
            'custom_body' => ['nullable', 'string', 'max:'.EmailTemplates::MAX_BODY],
        ], [], ['custom_subject' => 'subject', 'custom_body' => 'message']);

        $allowed = array_keys($this->editVariables);
        $renderer = app(TemplateVariableRenderer::class);
        $unknown = array_unique([
            ...$renderer->unknownVariables($this->custom_subject, $allowed),
            ...$renderer->unknownVariables($this->custom_body, $allowed),
        ]);

        if ($unknown !== []) {
            $this->addError('custom_body', 'This email does not have: '.implode(', ', array_map(
                fn (string $v) => '{{'.$v.'}}', $unknown,
            )).'. Pick from the list on the page.');

            return;
        }

        $model = $this->editingRoleId !== null
            ? NotificationRoleSetting::findOrFail($this->editingRoleId)
            : NotificationSetting::findOrFail($this->editingId);

        $old = ['custom_subject' => $model->custom_subject, 'custom_body' => $model->custom_body];
        // The standard text is not stored as a custom one: it stays "Standard".
        $inherited = $this->inheritedTemplate();
        $own = function (string $text, string $standard): ?string {
            $text = trim(str_replace("\r\n", "\n", $text));

            return $text === '' || $text === trim($standard) ? null : $text;
        };
        $new = ['custom_subject' => $own($this->custom_subject, $inherited['subject']), 'custom_body' => $own($this->custom_body, $inherited['body'])];

        $model->update($new);

        if ($old !== $new) {
            AuditLog::record($model, 'notification.template_updated', $old, $new);
        }

        $this->showEditModal = false;
        \Flux::toast('Template saved.', variant: 'success');
    }

    /**
     * Render the currently-open template with sample data — never real
     * employee data — so an admin can see it before saving or testing it.
     */
    public function previewEdit(): void
    {
        $this->authorize('manage-settings');

        $mail = $this->sampleMail();
        if ($mail === null) {
            return;
        }
        $this->previewSubject = $mail->subject;
        $this->previewHtml = (string) $mail->render();
        $this->showPreviewModal = true;
    }

    /** The template in the editor as the email it makes, with sample data; null when none is open. */
    private function sampleMail(): ?MailMessage
    {
        $key = $this->currentEditEventKey();
        if ($key === null) {
            return null;
        }
        $inherited = $this->inheritedTemplate();

        return app(EmailTemplates::class)->message(
            ['subject' => $this->custom_subject ?: $inherited['subject'], 'body' => $this->custom_body ?: $inherited['body']],
            app(NotificationCatalog::class)->sampleDataFor($key), 'Open', url('/'),
        );
    }

    /**
     * The live preview beside the editor.
     *
     * @return array{subject: string, html: string}|null
     */
    #[Computed]
    public function templatePreview(): ?array
    {
        $mail = $this->showEditModal ? $this->sampleMail() : null;

        return $mail === null ? null : ['subject' => $mail->subject, 'html' => (string) $mail->render()];
    }

    /**
     * Send the currently-open, unsaved template to the test address — through
     * the real mail pipeline so it is logged and still stopped by the global
     * pause and this event's Email toggle, but not by Auto-Send: a deliberate
     * test click is a manual send.
     */
    public function sendTestFromEdit(): void
    {
        $this->authorize('manage-settings');
        $this->validate(['testEmail' => ['required', 'email']], [], ['testEmail' => 'test address']);

        $key = $this->currentEditEventKey();
        $mail = $this->sampleMail();

        if ($key === null || $mail === null) {
            return;
        }

        $role = $this->editingRoleId !== null
            ? NotificationRoleSetting::find($this->editingRoleId)?->role
            : null;

        $html = (string) $mail->render();

        try {
            Mail::send([], [], function ($message) use ($mail, $html, $key, $role): void {
                $message->to($this->testEmail)->subject('[Test] '.$mail->subject)->html($html);
                $message->getHeaders()->addTextHeader('X-Notification-Key', $key);
                if ($role !== null) {
                    $message->getHeaders()->addTextHeader('X-Notification-Role', $role);
                }
                $message->getHeaders()->addTextHeader('X-Notification-Manual', '1');
            });

            \Flux::toast('Test email sent to '.$this->testEmail, variant: 'success');
        } catch (\Throwable $e) {
            \Flux::toast('Send failed: '.$e->getMessage(), variant: 'danger');
        }
    }

    /** "Leave approved", or "Missed Punch — HR Admin" for one role's text. */
    private function editingLabel(): string
    {
        $role = $this->editingRoleId !== null ? NotificationRoleSetting::with('notificationSetting')->find($this->editingRoleId) : null;

        return $role !== null
            ? $role->notificationSetting->label.' — '.(app(NotificationCatalog::class)->rolesFor($role->notificationSetting->key)[$role->role] ?? $role->role)
            : (string) NotificationSetting::find($this->editingId)?->label;
    }

    private function currentEditEventKey(): ?string
    {
        if ($this->editingRoleId !== null) {
            return NotificationRoleSetting::with('notificationSetting')->find($this->editingRoleId)
                ?->notificationSetting->key;
        }

        return NotificationSetting::find($this->editingId)?->key;
    }

    /**
     * Send a one-off test email through the real mail pipeline (also exercises
     * SMTP and writes to the email log).
     */
    public function sendTest(): void
    {
        $this->authorize('manage-settings');

        $this->validate(['testEmail' => ['required', 'email']]);

        try {
            Mail::raw(
                'This is a test email from '.config('app.name').'. If you received it, your SMTP configuration is working.',
                function ($message): void {
                    $message->to($this->testEmail)
                        ->subject('['.config('app.name').'] Test Email');
                    $message->getHeaders()->addTextHeader('X-Notification-Key', 'system.test');
                }
            );

            \Flux::toast('Test email sent to '.$this->testEmail, variant: 'success');
        } catch (\Throwable $e) {
            \Flux::toast('SMTP error: '.$e->getMessage(), variant: 'danger');
        }
    }

    public function retryFailed(): void
    {
        $this->authorize('manage-settings');

        Artisan::call('queue:retry', ['id' => ['all']]);
        \Flux::toast('Failed jobs re-queued.', variant: 'success');
    }

    public function clearFailed(): void
    {
        $this->authorize('manage-settings');

        Artisan::call('queue:flush');
        \Flux::toast('Failed jobs cleared.', variant: 'success');
    }

    /**
     * Re-scan the codebase for new notification types.
     */
    public function syncCatalog(NotificationCatalog $catalog): void
    {
        $this->authorize('manage-settings');

        $created = $catalog->sync();
        \Flux::toast($created.' new notification type(s) discovered.', variant: 'success');
    }

    public function render()
    {
        $settings = NotificationSetting::query()
            ->with('roleSettings')
            ->when($this->search !== '', function ($q): void {
                $q->where(function ($w): void {
                    $w->where('label', 'like', '%'.$this->search.'%')
                        ->orWhere('group', 'like', '%'.$this->search.'%');
                });
            })
            ->orderBy('sort_order')
            ->get()
            ->groupBy('group');

        $queue = [
            'pending' => $this->tableCount('jobs'),
            'failed' => $this->tableCount('failed_jobs'),
        ];

        $smtp = [
            'mailer' => config('mail.default'),
            'host' => config('mail.mailers.smtp.host'),
            'port' => config('mail.mailers.smtp.port'),
            'from' => config('mail.from.address'),
            'queue' => config('queue.default'),
        ];

        $logs = EmailLog::query()->latest()->limit(20)->get();

        $recipientList = $this->recipientQuery()
            ->with(['employee:id,user_id,department_id', 'employee.department:id,name'])
            ->get(['id', 'name', 'email']);

        $aiEnabled = Auth::user() ? app(AiAssistant::class)->enabledForUser(Auth::user()) : false;

        $catalog = app(NotificationCatalog::class);

        $rbacRoles = Role::where('is_active', true)->orderBy('name')->get(['slug', 'name']);
        $departmentList = Department::orderBy('name')->get(['id', 'name']);
        $recipientAware = NotificationRecipientPolicy::RECIPIENT_AWARE;
        $editingSetting = $this->recipientsId ? NotificationSetting::find($this->recipientsId) : null;

        // Department rules: the departments within the viewer's reach.
        $ruleDepartments = $this->allowedDepartments();
        if ($this->tab === 'departments' && $this->ruleDepartmentId === null && $ruleDepartments->isNotEmpty()) {
            $this->ruleDepartmentId = $ruleDepartments->first()->id;
        }
        $departmentRules = $this->tab === 'departments' && $this->ruleDepartmentId
            ? NotificationDepartmentRule::where('department_id', $this->ruleDepartmentId)->get()->keyBy('notification_key')
            : collect();
        $ruleSetting = $this->ruleKey ? NotificationSetting::for($this->ruleKey) : null;

        // Email history: filtered, with what each email was about.
        $history = $this->tab === 'history' ? $this->historyQuery()->paginate(25, pageName: 'historyPage') : null;
        $historyContext = $history ? $this->historyContext($history->getCollection()) : [];
        $eventLabels = NotificationSetting::query()->pluck('label', 'key');

        return view('livewire.settings.notification-settings', compact('settings', 'queue', 'smtp', 'logs', 'recipientList', 'aiEnabled', 'catalog', 'rbacRoles', 'departmentList', 'recipientAware', 'editingSetting',
            'ruleDepartments', 'departmentRules', 'ruleSetting', 'history', 'historyContext', 'eventLabels')
            // The preview is built before the view renders: Livewire's markers would break the email's Markdown.
            + ['editingLabel' => $this->showEditModal ? $this->editingLabel() : null, 'templatePreview' => $this->templatePreview])
            ->layout('layouts.app', ['title' => 'Notifications & Email']);
    }

    /** The email log, filtered by the Email history controls, newest first. */
    private function historyQuery()
    {
        $search = trim($this->historySearch);

        return EmailLog::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('to_email', 'like', "%{$search}%")
                ->orWhere('to_name', 'like', "%{$search}%")->orWhere('subject', 'like', "%{$search}%")))
            // An event includes its stages ("…@approved").
            ->when($this->historyEvent !== '', fn ($q) => $q->where(fn ($w) => $w->where('notification_key', $this->historyEvent)
                ->orWhere('notification_key', 'like', $this->historyEvent.'@%')))
            ->when($this->historyStatus !== '', fn ($q) => $q->where('status', $this->historyStatus))
            ->when($this->historyFrom !== '' && strtotime($this->historyFrom), fn ($q) => $q->whereDate('created_at', '>=', $this->historyFrom))
            ->when($this->historyTo !== '' && strtotime($this->historyTo), fn ($q) => $q->whereDate('created_at', '<=', $this->historyTo))
            ->when($this->historyDepartment, function ($q): void {
                $employees = Employee::where('department_id', $this->historyDepartment)->pluck('id');
                $q->where(fn ($w) => $w
                    ->where(fn ($x) => $x->where('context_type', 'employee')->whereIn('context_id', $employees))
                    ->orWhere(fn ($x) => $x->where('context_type', 'leave_request')->whereIn('context_id', LeaveRequest::whereIn('employee_id', $employees)->select('id')))
                    ->orWhere(fn ($x) => $x->where('context_type', 'attendance_regularisation')->whereIn('context_id', AttendanceRegularisation::whereIn('employee_id', $employees)->select('id'))));
            })
            ->latest('id');
    }

    /**
     * For each email on the page: the request it was about, its employee and
     * department, and who triggered it (the employee who applied / asked, or
     * the person who decided; "System" for an automatic alert).
     *
     * @param  Collection<int, EmailLog>  $logs
     * @return array<int, array{related: ?string, url: ?string, employee: ?string, department: ?string, by: ?string}>
     */
    private function historyContext(Collection $logs): array
    {
        $ids = fn (string $type) => $logs->where('context_type', $type)->pluck('context_id')->filter()->unique()->all();
        $leaves = LeaveRequest::with(['employee.user', 'employee.department', 'reviewer'])->whereIn('id', $ids('leave_request'))->get()->keyBy('id');
        $regs = AttendanceRegularisation::with(['employee.user', 'employee.department', 'reviewer'])->whereIn('id', $ids('attendance_regularisation'))->get()->keyBy('id');
        $employees = Employee::with(['user', 'department'])->whereIn('id', $ids('employee'))->get()->keyBy('id');

        $context = [];
        foreach ($logs as $log) {
            $id = (int) $log->context_id;
            $context[$log->id] = match ($log->context_type) {
                'leave_request' => ($leave = $leaves->get($id)) ? [
                    'related' => 'Leave request #'.$id.' · '.ucfirst(str_replace('_', ' ', (string) $leave->status)),
                    'url' => route('time-off.leave-requests.show', $id),
                    'employee' => $leave->employee?->user?->name,
                    'department' => $leave->employee?->department?->name,
                    'by' => in_array($leave->status, ['pending', 'pending_hr'], true) ? $leave->employee?->user?->name : ($leave->reviewer?->name ?? 'HR'),
                ] : ['related' => 'Leave request #'.$id, 'url' => null, 'employee' => null, 'department' => null, 'by' => null],
                'attendance_regularisation' => ($reg = $regs->get($id)) ? [
                    'related' => 'Regularisation #'.$id.' · '.ucfirst((string) $reg->status),
                    'url' => null,
                    'employee' => $reg->employee?->user?->name,
                    'department' => $reg->employee?->department?->name,
                    'by' => $reg->status === 'pending' ? $reg->employee?->user?->name : ($reg->reviewer?->name ?? 'HR'),
                ] : ['related' => 'Regularisation #'.$id, 'url' => null, 'employee' => null, 'department' => null, 'by' => null],
                'employee' => ($emp = $employees->get($id)) ? [
                    'related' => 'Attendance · '.$emp->user?->name,
                    'url' => null,
                    'employee' => $emp->user?->name,
                    'department' => $emp->department?->name,
                    'by' => 'System',
                ] : ['related' => null, 'url' => null, 'employee' => null, 'department' => null, 'by' => 'System'],
                default => ['related' => null, 'url' => null, 'employee' => null, 'department' => null, 'by' => null],
            };
        }

        return $context;
    }

    private function tableCount(string $table): int
    {
        try {
            return (int) DB::table($table)->count();
        } catch (\Throwable) {
            return 0;
        }
    }
}
