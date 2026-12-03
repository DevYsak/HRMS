<?php

namespace App\Notifications;

use App\Models\Attendance;
use App\Notifications\Concerns\FormatsForRecipient;
use App\Notifications\Concerns\NotifiesByRole;
use App\Notifications\Concerns\QueuesMail;
use App\Notifications\Concerns\SendsMailChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * FIX 4 — Spec §3.2 + §3.6
 * Sent to the employee, their manager and the HR covering them when a
 * missing clock-out is flagged, each as their own role — see
 * {@see NotifiesByRole}. Emailed to the employee and HR only by default.
 * Notification event: "Missing clock-out reminder" → Employee + Manager + HR
 */
class MissingCheckoutNotification extends Notification implements ShouldQueue
{
    use FormatsForRecipient;
    use NotifiesByRole;
    use QueuesMail;
    use SendsMailChannel;

    public function __construct(public readonly Attendance $attendance) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        $employee = $this->attendance->employee;
        $name = $employee->user->name;
        $date = $this->attendance->date->format($this->recipientDateFormat($notifiable));
        $checkin = $this->attendance->check_in?->format($this->recipientTimeFormat($notifiable)) ?? '--';

        $body = in_array($this->role, ['manager', 'hr_admin'], true)
            ? "{$name} clocked in at {$checkin} on {$date} but has no clock-out recorded. Please follow up."
            : "You clocked in at {$checkin} on {$date} but have no clock-out recorded. Please regularise.";

        return [
            'type' => 'missing_checkout',
            'title' => 'Missing Clock-Out',
            'body' => $body,
            'action' => $this->role === 'hr_admin' ? 'Review' : 'Regularise',
            'url' => $this->role === 'hr_admin' ? '/attendance/missed-punches' : '/attendance/my',
            'icon' => 'exclamation-triangle',
            'color' => 'red',
        ];
    }

    /**
     * The employee it is about, for the email history.
     *
     * @return array{type: string, id: int}
     */
    public function mailContext(): array
    {
        return ['type' => 'employee', 'id' => (int) $this->attendance->employee_id];
    }

    /**
     * @return array<string, string>
     */
    public function templateVariables(object $notifiable): array
    {
        $employee = $this->attendance->employee;

        return [
            'employee_name' => $employee->user->name,
            'employee_code' => (string) ($employee->employee_code ?? ''),
            'manager_name' => $employee->manager?->name ?? '',
            'department' => $employee->department?->name ?? '',
            'date' => $this->attendance->date->format($this->recipientDateFormat($notifiable)),
            'check_in_time' => $this->attendance->check_in?->format($this->recipientTimeFormat($notifiable)) ?? '--',
            'action_url' => url('/attendance/my'),
            'company_name' => (string) config('app.name'),
        ];
    }
}
