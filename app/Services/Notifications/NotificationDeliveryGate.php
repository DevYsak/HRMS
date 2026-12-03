<?php

namespace App\Services\Notifications;

use App\Models\Employee;
use App\Models\NotificationRoleSetting;
use App\Models\NotificationSetting;
use App\Models\User;

/**
 * The single decision point for whether one channel of one notification
 * event may fire, for one recipient role.
 *
 * Every mail-sending path in the app — the notification system's mail
 * channel, and every directly-sent Mailable — funnels through {@see mail()}
 * at the point the message actually transports (Illuminate\Mail\Events\
 * MessageSending), so a setting change is honoured even for a message that
 * was queued before it changed. {@see database()} governs the in-app
 * channel and is checked at Illuminate\Notifications\Events\NotificationSending.
 *
 * Resolution order for both channels: a role-specific override if one is
 * configured for this event, otherwise the event's own settings, otherwise —
 * no row at all — the default: in-app fails open; email goes out only for a
 * critical event (payslip, account, password reset; leave and missed
 * punches to HR and the employee) or a send a person
 * triggered (D5, 8 Oct 2026 — in-app is the default channel).
 *
 * When the recipient is known (the notification path passes it), more
 * checks come first (NotificationRecipientPolicy): a recipient whose RBAC
 * role, or who personally, is excluded from the event never receives it;
 * when the employee the event is about is known, their department's rule
 * can switch the event off or exclude the recipient; and a recipient who
 * muted an optional event does not receive that channel — a mandatory event
 * cannot be muted.
 */
class NotificationDeliveryGate
{
    /**
     * $manual marks a message a person explicitly triggered right now (e.g. a
     * "Resend" button), as opposed to the system dispatching it on its own —
     * Auto-Send governs only the latter, per spec: "the event may still
     * exist/log internally, but must NOT automatically send email." A manual
     * send still respects mail_enabled and the global pause.
     */
    public function mail(string $eventKey, ?string $role, bool $manual = false, ?object $notifiable = null, ?Employee $subject = null): DeliveryDecision
    {
        if ($decision = $this->recipientDecision($eventKey, $notifiable, 'mail', $subject)) {
            return $decision;
        }

        $resolved = $this->flags($eventKey, $role);

        // No settings row yet. D5 (8 Oct 2026): email is off by default for
        // anything non-critical, so only a critical event (payslip, account,
        // password reset) or a send a person triggered right now goes out.
        // In-app delivery below still fails open.
        if ($resolved === null) {
            return $manual || NotificationCatalog::emailsByDefault($eventKey, $role)
                ? DeliveryDecision::allow()
                : DeliveryDecision::skip('email_off_by_default');
        }

        if (! $resolved['mail_enabled']) {
            return DeliveryDecision::skip('notification_email_disabled');
        }

        if (! $manual && ! $resolved['is_automatic']) {
            return DeliveryDecision::skip('auto_send_disabled');
        }

        return DeliveryDecision::allow();
    }

    public function database(string $eventKey, ?string $role, ?object $notifiable = null, ?Employee $subject = null): DeliveryDecision
    {
        if ($decision = $this->recipientDecision($eventKey, $notifiable, 'database', $subject)) {
            return $decision;
        }

        $resolved = $this->flags($eventKey, $role);

        if ($resolved === null) {
            return DeliveryDecision::allow();
        }

        if (! $resolved['database_enabled']) {
            return DeliveryDecision::skip('notification_disabled');
        }

        return DeliveryDecision::allow();
    }

    /** An exclusion, the department's rule or a personal mute, for a known recipient; null = carry on. */
    private function recipientDecision(string $eventKey, ?object $notifiable, string $channel, ?Employee $subject = null): ?DeliveryDecision
    {
        if (! $notifiable instanceof User) {
            return null;
        }

        $policy = app(NotificationRecipientPolicy::class);

        if ($policy->excludes($eventKey, $notifiable)) {
            return DeliveryDecision::skip('recipient_role_excluded');
        }

        if ($reason = $policy->departmentDecision($eventKey, $subject, $notifiable)) {
            return DeliveryDecision::skip($reason);
        }

        if ($policy->mutedBy($notifiable, $eventKey, $channel)) {
            return DeliveryDecision::skip('muted_by_recipient');
        }

        return null;
    }

    /**
     * The effective switches for this event+role: the role's override when
     * one exists, else the row's own. For a stage ("…@approved") its own
     * switches, narrowed by the event's override for the role — a stage can
     * only send less than its event allows a role, never more.
     *
     * @return array{mail_enabled: bool, database_enabled: bool, is_automatic: bool}|null
     */
    private function flags(string $eventKey, ?string $role): ?array
    {
        $own = $this->resolve($eventKey, $role);

        if ($own === null) {
            return null;
        }

        $flags = [
            'mail_enabled' => (bool) $own->mail_enabled,
            'database_enabled' => (bool) $own->database_enabled,
            'is_automatic' => (bool) $own->is_automatic,
        ];

        $parent = NotificationCatalog::parentKey($eventKey);
        if ($parent !== $eventKey && ($eventRole = NotificationSetting::for($parent)?->roleSetting($role)) !== null) {
            foreach ($flags as $field => $value) {
                $flags[$field] = $value && (bool) $eventRole->{$field};
            }
        }

        return $flags;
    }

    /**
     * The effective settings for this event+role: a role override when one
     * exists, else the event's own row, else null (nothing configured).
     */
    private function resolve(string $eventKey, ?string $role): NotificationSetting|NotificationRoleSetting|null
    {
        $setting = NotificationSetting::for($eventKey);

        if ($setting === null) {
            return null;
        }

        return $setting->roleSetting($role) ?? $setting;
    }
}
