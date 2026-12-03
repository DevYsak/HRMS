<?php

namespace App\Notifications\Concerns;

use App\Services\Notifications\EmailTemplates;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\NotificationRecipientPolicy;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Adds 'mail' channel and a standard toMail() to any Notification that
 * already implements toArray() returning title/body/action/url keys.
 *
 * The wording comes from EmailTemplates: the template Admin saved for the
 * stage, the role or the event, else the standard one. Every event offers its
 * title, text, recipient and subject employee as variables; a class that
 * implements templateVariables() adds its own ({{token}} in the template).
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
        $url = isset($data['url']) ? url($data['url']) : url('/');
        $templates = app(EmailTemplates::class);

        $variables = [
            'title' => $data['title'] ?? config('app.name'),
            'message' => $data['body'] ?? '',
            'recipient_name' => $notifiable->name ?? 'there',
        ];
        $variables += method_exists($this, 'templateVariables') ? $this->templateVariables($notifiable) : [];
        $variables += ['action_url' => $url, 'company_name' => config('app.name')];
        $variables['employee_name'] ??= NotificationRecipientPolicy::subjectOf($this)?->user?->name ?? '';

        return $templates->message($templates->inForce($key, $role), $variables, $data['action'] ?? 'Open', $url)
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
