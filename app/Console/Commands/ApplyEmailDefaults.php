<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\MailSetting;
use App\Models\NotificationDepartmentRule;
use App\Models\NotificationRoleSetting;
use App\Models\NotificationSetting;
use App\Models\User;
use App\Services\Audit\AuditService;
use App\Services\EmployeeImportService;
use App\Services\Notifications\NotificationCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * D5 (8 Oct 2026): in-app is the default channel and email goes out only for
 * the events that need it — payslip, account, password reset, and leave and
 * missed punches, which email the employee and HR only
 * (NotificationCatalog::emailsByDefault). Rows created before that may say
 * otherwise. This brings every event, and each role's switch, to its default.
 *
 * --only=leave and --only=missed-punch limit it to those events and also turn
 * their auto-send on; every other event keeps what Admin chose. Preview by
 * default — nothing changes without --apply. HR can switch any event or role
 * on or off afterwards. In-app delivery is never changed.
 */
class ApplyEmailDefaults extends Command
{
    protected $signature = 'notifications:apply-email-defaults
        {--only=* : Only these events: leave, missed-punch}
        {--apply : Write the change (default: preview only)}';

    protected $description = 'Email only for the events that need it (payslip, account, password reset; leave and missed punches to HR and the employee); preview unless --apply';

    public function handle(NotificationCatalog $catalog): int
    {
        $only = array_values(array_unique($this->option('only')));
        if ($unknown = array_diff($only, array_keys(NotificationCatalog::HR_EMPLOYEE_MAIL))) {
            $this->error('Unknown --only: '.implode(', ', $unknown).'. Use '.implode(' or ', array_keys(NotificationCatalog::HR_EMPLOYEE_MAIL)).'.');

            return self::FAILURE;
        }

        $hr = $this->activeUsers(UserRole::HrAdmin);
        if ($only !== []) {
            $this->recipientsReport($hr, $this->keysFor($only));
            if ($hr->isEmpty()) {
                $this->error('No active user has the HR Admin role, so HR would get no email. Give HR that role first.');

                return self::FAILURE;
            }
        }

        $changes = $this->changes($only);
        if ($changes->isEmpty()) {
            $this->info('Every event already follows the email defaults. Nothing to change.');

            return self::SUCCESS;
        }

        $this->table(['Event', 'Group', 'Email now', 'Email after'], $changes->map(fn (NotificationSetting $s) => [
            $s->label ?: class_basename($s->key), $s->group, $this->emailed($s), $this->emailedByDefault($s),
        ])->all());

        [$on, $off] = $changes->partition(fn (NotificationSetting $s) => NotificationCatalog::isCriticalMail($s->key));

        if (! $this->option('apply')) {
            $this->warn($off->count().' event(s) would have email switched off and '.$on->count().' switched on for the people shown. Run again with --apply to write it. In-app delivery is not affected.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes, $only, $catalog) {
            // Events, stages and roles added since get their rows first; a new
            // one copies its event as it is now, so it is set here as well.
            $catalog->sync();
            $auto = $only !== [] ? ['is_automatic' => true] : [];
            foreach ($changes->merge($this->changes($only))->unique('id') as $setting) {
                $setting->load('roleSettings');
                $mail = NotificationCatalog::emailsByDefault($setting->key);
                $setting->update(['mail_enabled' => $mail] + ($mail ? $auto : []));
                foreach ($setting->roleSettings as $row) {
                    $roleMail = NotificationCatalog::emailsByDefault($setting->key, $row->role);
                    $row->update(['mail_enabled' => $roleMail] + ($roleMail ? $auto : []));
                }
            }
        });

        app(AuditService::class)->event('NOTIFICATION_EMAIL_DEFAULTS_APPLIED', AuditService::SETTINGS, $changes->first(),
            new: ['only' => $only, 'email_switched_off' => $off->pluck('key')->values()->all(), 'email_switched_on' => $on->pluck('key')->values()->all()],
            reason: 'Email only for payslip, account, password reset, and leave and missed punches to HR and the employee');

        NotificationSetting::flushCache();

        $this->info($on->count().' event(s) now email by their default, '.$off->count().' event(s) now in-app only.');

        return self::SUCCESS;
    }

    /**
     * The events whose switches differ from their default.
     *
     * @param  array<int, string>  $only
     * @return Collection<int, NotificationSetting>
     */
    private function changes(array $only): Collection
    {
        $keys = $this->keysFor($only);
        $differs = fn (NotificationSetting|NotificationRoleSetting $row, bool $mail): bool => $row->mail_enabled !== $mail
            || ($only !== [] && $mail && ! $row->is_automatic);

        return NotificationSetting::with('roleSettings')->orderBy('sort_order')->get()
            ->filter(fn (NotificationSetting $s) => $only === [] || in_array(NotificationCatalog::parentKey($s->key), $keys, true))
            ->filter(fn (NotificationSetting $s) => $differs($s, NotificationCatalog::emailsByDefault($s->key))
                || $s->roleSettings->contains(fn (NotificationRoleSetting $r) => $differs($r, NotificationCatalog::emailsByDefault($s->key, $r->role)))
                || $this->hasUnsetRole($s))
            ->values()->toBase();
    }

    /** A role that should not be emailed has no switch yet, so it follows the event and is. */
    private function hasUnsetRole(NotificationSetting $setting): bool
    {
        if (str_contains($setting->key, '@') || ! $setting->mail_enabled) {
            return false;
        }

        return collect(app(NotificationCatalog::class)->rolesFor($setting->key))->keys()
            ->diff($setting->roleSettings->pluck('role'))
            ->contains(fn (string $role) => ! NotificationCatalog::emailsByDefault($setting->key, $role));
    }

    /**
     * @param  array<int, string>  $only
     * @return array<int, string>
     */
    private function keysFor(array $only): array
    {
        return array_merge([], ...array_values(array_intersect_key(NotificationCatalog::HR_EMPLOYEE_MAIL, array_flip($only))));
    }

    /** Who the event emails now: its roles, or on / off for an event without roles. */
    private function emailed(NotificationSetting $setting): string
    {
        $sends = fn (NotificationSetting|NotificationRoleSetting $row): bool => $row->mail_enabled && $row->is_automatic;

        return $setting->roleSettings->isEmpty()
            ? ($sends($setting) ? 'on' : 'off')
            : ($setting->roleSettings->filter($sends)->pluck('role')->implode(', ') ?: 'nobody');
    }

    private function emailedByDefault(NotificationSetting $setting): string
    {
        $roles = array_keys(app(NotificationCatalog::class)->rolesFor($setting->key));

        if ($roles === [] || str_contains($setting->key, '@')) {
            return NotificationCatalog::emailsByDefault($setting->key) ? 'on' : 'off';
        }

        return collect($roles)->filter(fn (string $role) => NotificationCatalog::emailsByDefault($setting->key, $role))->implode(', ') ?: 'nobody';
    }

    /**
     * Who the emails will really reach, and anything that would stop them.
     *
     * @param  Collection<int, User>  $hr
     * @param  array<int, string>  $keys
     */
    private function recipientsReport(Collection $hr, array $keys): void
    {
        $names = fn (Collection $users): string => $users->pluck('name')->sort()->implode(', ') ?: 'nobody';
        $placeholder = fn (User $u): bool => str_ends_with(strtolower((string) $u->email), '@'.EmployeeImportService::PLACEHOLDER_EMAIL_DOMAIN);
        $noEmail = User::with('employee')->whereNull('deleted_at')->whereHas('employee', fn ($q) => $q->where('status', 'active'))->get()->filter($placeholder);

        $this->line('Email to HR (HR Admin role): '.$names($hr));
        $this->line('In-app only, no email (Super Admin role): '.$names($this->activeUsers(UserRole::SuperAdmin)));
        $this->line('Active employees with no real email address: '.($noEmail->isEmpty() ? 'none' : $noEmail->count().' — '.$names($noEmail)));
        $this->line('Outgoing email: '.match (true) {
            MailSetting::query()->first()?->mail_enabled === false => 'PAUSED on Notifications & Email — nothing is sent until it is switched on',
            config('mail.default') === 'log' => 'NOT DELIVERED — the mailer is "log" (MAIL_MAILER in .env)',
            default => 'on ('.config('mail.default').')',
        });

        $beat = Cache::get('queue:heartbeat_at');
        $this->line('Queue worker (sends the emails): '.(config('queue.default') === 'sync' ? 'not used — each email is sent just after the page answers'
            : ($beat ? 'last seen '.Carbon::createFromTimestamp($beat)->diffForHumans() : 'NOT SEEN in the last 30 minutes — emails wait until it runs')));

        $extra = NotificationSetting::all()
            ->filter(fn (NotificationSetting $s) => in_array(NotificationCatalog::parentKey($s->key), $keys, true)
                && ($s->apply_to_all || ! empty($s->include_roles) || ! empty($s->include_user_ids)))
            ->map(fn (NotificationSetting $s) => $s->label);
        $rules = NotificationDepartmentRule::all()
            ->filter(fn (NotificationDepartmentRule $r) => in_array(NotificationCatalog::parentKey((string) $r->notification_key), $keys, true)
                && (! empty($r->include_roles) || ! empty($r->include_user_ids)));
        if ($extra->isNotEmpty() || $rules->isNotEmpty()) {
            $this->warn('Admin has added other people on Notifications & Email, who may be emailed as well: '
                .($extra->implode(', ') ?: '—').($rules->isNotEmpty() ? ' · '.$rules->count().' department rule(s)' : ''));
        }
        $this->newLine();
    }

    /** @return Collection<int, User> */
    private function activeUsers(UserRole $role): Collection
    {
        return User::where('role', $role)->whereNull('deleted_at')
            ->whereDoesntHave('employee', fn ($q) => $q->whereIn('status', ['inactive', 'archived']))->get();
    }
}
