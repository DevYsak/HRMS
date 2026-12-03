<?php

namespace App\Services\Leave;

use App\Models\LeaveRequest;
use App\Models\MailSetting;
use App\Models\User;
use App\Notifications\LeaveRequestNotification;
use App\Services\EmployeeImportService;
use App\Services\LeaveService;
use App\Services\Notifications\NotificationCatalog;
use App\Services\Notifications\NotificationDeliveryGate;
use Illuminate\Support\Collection;

/**
 * What a leave application's email will say, and whom it will reach, before
 * it is submitted. Built from the request that would be stored
 * (LeaveService::draftRequest) through the notification that would be sent,
 * so the preview is the email. Reads only.
 */
class LeaveEmailPreview
{
    public function __construct(private readonly LeaveService $leave, private readonly NotificationDeliveryGate $gate) {}

    /** @return array{subject: string, html: string, to: array<int, string>, note: ?string} */
    public function application(LeaveRequest $draft): array
    {
        $notification = new LeaveRequestNotification($draft);
        $recipients = $this->leave->applicationRecipients($draft, $draft->employee, $draft->start_date->toDateString());
        $emailed = $this->emailed($draft, $notification, $recipients);

        // HR's copy when they get one; otherwise the first person emailed, or HR's as it would read.
        $copy = $emailed->firstWhere('role', 'hr_admin') ?? $emailed->first()
            ?? $recipients->firstWhere('role', 'hr_admin') ?? ['user' => new User(['name' => 'HR']), 'role' => 'hr_admin'];
        $mail = $notification->forRole($copy['role'])->toMail($copy['user']);
        $paused = rescue(fn () => MailSetting::query()->first()?->mail_enabled === false, false, false);

        return [
            'subject' => $mail->subject,
            'html' => (string) $mail->render(),
            'to' => $paused ? [] : $emailed->pluck('user.name')->values()->all(),
            'note' => match (true) {
                $paused => 'Outgoing email is paused at the moment, so nobody is emailed. HR still sees your request in the app.',
                $emailed->isEmpty() => 'Email is switched off for leave applications, so nobody is emailed. HR still sees your request in the app.',
                default => null,
            },
        ];
    }

    /**
     * The recipients whose email switch is on.
     *
     * @param  Collection<int, array{user: User, role: string}>  $recipients
     * @return Collection<int, array{user: User, role: string}>
     */
    private function emailed(LeaveRequest $draft, LeaveRequestNotification $notification, Collection $recipients): Collection
    {
        $key = NotificationCatalog::eventKeyFor($notification);

        return $recipients->filter(fn (array $r) => ! str_ends_with(strtolower((string) $r['user']->email), '@'.EmployeeImportService::PLACEHOLDER_EMAIL_DOMAIN)
            && $this->gate->mail($key, NotificationCatalog::deliveryRole($notification->forRole($r['role']), $r['user']), notifiable: $r['user'], subject: $draft->employee)->allowed)
            ->values();
    }
}
