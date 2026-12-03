<?php

namespace App\Notifications\Concerns;

use App\Models\NotificationSetting;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\TemplateVariableRenderer;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Adds 'mail' channel and a standard toMail() to any Notification that
 * already implements toArray() returning title/body/action/url keys.
 *
 * Admins can override the subject/body per notification type via the
 * notification_settings table, and per role via notification_role_settings
 * when {@see NotifiesByRole} is also used — a role-specific template wins
 * over the event-level one, which wins over the class default. A class that
 * also implements templateVariables() gets {{token}} substitution in its
 * custom subject/body; without it, a saved custom_body is used verbatim, as
 * it always has been.
 *
 * A stamped X-Notification-Key (and, when role-aware, X-Notification-Role)
 * header lets the mail logger and the delivery gate trace each message back
 * to its event and recipient role at the point it actually transports —
 * the final, authoritative check, not just the one made when the
 * notification was queued.
 */
trait SendsMailChannel
{
    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);
        // A stage with its own row ("Leave approved") is governed by it; its
        // template falls back to the event's when it has none of its own.
        $key = NotificationCatalog::eventKeyFor($this);
        $role = method_exists($this, 'notificationRole') ? $this->notificationRole() : null;
        // Whose switches decide the send (templates follow the role it is sent as).
        $deliveryRole = NotificationCatalog::deliveryRole($this, $notifiable);

        $setting = NotificationSetting::for($key);
        $roleSetting = $setting?->roleSetting($role);
        $event = $key !== static::class ? NotificationSetting::for(static::class) : null;
        $eventRole = $event?->roleSetting($role);

        $title = $data['title'] ?? config('app.name');
        $action = $data['action'] ?? 'Open';
        $url = isset($data['url']) ? url($data['url']) : url('/');

        $customSubject = $roleSetting?->custom_subject ?: $setting?->custom_subject ?: $eventRole?->custom_subject ?: $event?->custom_subject;
        $customBody = $roleSetting?->custom_body ?: $setting?->custom_body ?: $eventRole?->custom_body ?: $event?->custom_body;

        if (method_exists($this, 'templateVariables')) {
            $renderer = app(TemplateVariableRenderer::class);
            $vars = $this->templateVariables($notifiable);
            $customSubject = $customSubject !== null ? $renderer->render($customSubject, $vars) : null;
            $customBody = $customBody !== null ? $renderer->render($customBody, $vars) : null;
        }

        $subject = $customSubject ?: ($title.' — '.config('app.name'));
        $body = $customBody ?: ($data['body'] ?? '');

        return (new MailMessage)
            ->subject($subject)
            ->greeting('Hello '.($notifiable->name ?? 'there').',')
            ->line($body)
            ->action($action, $url)
            ->line('You are receiving this email because you are subscribed to notifications from '.config('app.name').'.')
            ->withSymfonyMessage(function ($message) use ($key, $deliveryRole): void {
                $message->getHeaders()->addTextHeader('X-Notification-Key', $key);

                // Which record the email is about, for the email history.
                if (method_exists($this, 'mailContext') && ($context = $this->mailContext()) !== null) {
                    $message->getHeaders()->addTextHeader('X-Notification-Context', $context['type'].':'.$context['id']);
                }

                if ($deliveryRole !== null) {
                    $message->getHeaders()->addTextHeader('X-Notification-Role', $deliveryRole);
                }
            });
    }
}
