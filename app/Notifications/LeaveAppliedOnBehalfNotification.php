<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Notifications\Concerns\DescribesLeave;
use App\Notifications\Concerns\FormatsForRecipient;
use App\Notifications\Concerns\QueuesMail;
use App\Notifications\Concerns\SendsMailChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Tells an employee that HR submitted a leave request for them. Carries the
 * request facts only — never HR's internal note.
 */
class LeaveAppliedOnBehalfNotification extends Notification implements ShouldQueue
{
    use DescribesLeave;
    use FormatsForRecipient;
    use QueuesMail;
    use SendsMailChannel;

    public function __construct(
        public readonly LeaveRequest $request,
        public readonly string $appliedBy,
    ) {}

    protected function leaveForEmail(): LeaveRequest
    {
        return $this->request;
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        $dates = $this->request->start_date->format($this->recipientDateFormat($notifiable))
            .($this->request->end_date->ne($this->request->start_date) ? ' – '.$this->request->end_date->format($this->recipientDateFormat($notifiable)) : '');

        return [
            'type' => 'leave_applied_on_behalf',
            'title' => 'Leave applied on your behalf',
            'body' => "{$this->appliedBy} applied {$this->request->leaveType?->name} for you: {$dates} ({$this->request->days} day(s)). It now follows the normal approval process.",
            'action' => 'View My Time Off',
            'url' => route('time-off.my'),
            'icon' => 'calendar-days',
            'color' => 'blue',
            'leave_request_id' => $this->request->id,
        ];
    }
}
