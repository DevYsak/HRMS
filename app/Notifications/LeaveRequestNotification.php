<?php

namespace App\Notifications;

use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\Concerns\DescribesLeave;
use App\Notifications\Concerns\NotifiesByRole;
use App\Notifications\Concerns\QueuesMail;
use App\Notifications\Concerns\SendsMailChannel;
use App\Services\Approvals\ApprovalGuard;
use App\Services\Help\RouteAccess;
use App\Services\Leave\LeaveRequestPresenter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class LeaveRequestNotification extends Notification implements ShouldQueue
{
    use DescribesLeave;
    use NotifiesByRole;
    use QueuesMail;
    use SendsMailChannel;

    /** To the employee on submission, when part of the request is unpaid (not enough Earned Leave). */
    public const SUBMITTED = 'submitted';

    /**
     * The status when the event happened. The notification is queued: read
     * at send time, a request decided before the worker ran told approvers
     * it was "approved" and the employee twice (Phase 4).
     */
    public readonly string $statusAtDispatch;

    /**
     * @param  string|null  $event  'message' for a message-thread post — it never re-announces the decision;
     *                              SUBMITTED for the employee's own notice that some days are unpaid
     */
    public function __construct(public readonly LeaveRequest $leaveRequest, public readonly ?string $event = null)
    {
        $this->statusAtDispatch = (string) $leaveRequest->status;
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toArray(object $notifiable): array
    {
        $employee = $this->leaveRequest->employee->user->name;
        $status = match ($this->event) {
            'message' => 'message',
            self::SUBMITTED => self::SUBMITTED,
            default => $this->statusAtDispatch,
        };
        // Someone HR chose to keep informed of the decision: told about the employee, not addressed as them.
        $observer = $this->role === 'recipient';
        $type = $this->leaveRequest->leaveType->name;
        $days = (float) $this->leaveRequest->days + 0;

        // For manager/HR (pending) we open the Team page and pass a query param
        // that the Livewire component will use to open the review modal.
        // Only for someone who may decide it: a team lead kept informed without
        // approve_leave (or outside its reach) got a Team Leave link that 403'd.
        // A non-user notifiable (an on-demand mail route) has no permissions to check.
        $canReview = ! $notifiable instanceof User
            || (app(RouteAccess::class)->allows($notifiable, 'time-off.team')
                && app(ApprovalGuard::class)->covers($notifiable, $this->leaveRequest->employee, 'approve_leave'));
        $teamUrl = $canReview
            ? route('time-off.team').'?selectedRequestId='.$this->leaveRequest->id
            : route('dashboard');
        // For employees we anchor to the specific row in My Time Off.
        $myUrl = route('time-off.my').'#request-'.$this->leaveRequest->id;

        $paid = LeaveRequestPresenter::paid($this->leaveRequest) + 0;
        $unpaid = LeaveRequestPresenter::unpaid($this->leaveRequest) + 0;
        $by = $this->leaveRequest->reviewer?->name;

        $data = match ($status) {
            self::SUBMITTED => [
                'type' => 'leave_request',
                'title' => $paid > 0 ? 'Leave submitted — part of it is unpaid' : 'Leave submitted — unpaid',
                'body' => $paid > 0
                    ? "Your {$type} request for {$days} day(s) was submitted: {$paid} day(s) paid from your Earned Leave and {$unpaid} day(s) unpaid (Leave Without Pay), because only {$paid} day(s) of Earned Leave were available."
                    : "Your {$type} request for {$days} day(s) was submitted as unpaid (Leave Without Pay): you have no Earned Leave available for these dates.",
                'action' => 'View',
                'url' => $myUrl,
                'icon' => 'exclamation-triangle',
                'color' => 'amber',
            ],
            'approved' => $observer ? [
                'type' => 'leave_request',
                'title' => "Leave Approved — {$employee}",
                'body' => "{$employee}'s {$type} request for {$days} day(s) was approved".($by ? " by {$by}" : '')." ({$paid} paid, {$unpaid} unpaid).",
                'action' => 'View',
                'url' => $teamUrl,
                'icon' => 'check-circle',
                'color' => 'green',
            ] : [
                'type' => 'leave_request',
                'title' => 'Leave Approved ✓',
                'body' => "Your {$type} request for {$days} day(s) has been approved.",
                'action' => 'View',
                'url' => $myUrl,
                'icon' => 'check-circle',
                'color' => 'green',
            ],
            'rejected' => $observer ? [
                'type' => 'leave_request',
                'title' => "Leave Rejected — {$employee}",
                'body' => "{$employee}'s {$type} request for {$days} day(s) was rejected".($by ? " by {$by}" : '').'.',
                'action' => 'View',
                'url' => $teamUrl,
                'icon' => 'x-circle',
                'color' => 'red',
            ] : [
                'type' => 'leave_request',
                'title' => 'Leave Rejected',
                'body' => "Your {$type} request for {$days} day(s) was rejected.",
                'action' => 'View',
                'url' => $myUrl,
                'icon' => 'x-circle',
                'color' => 'red',
            ],
            'pending' => [
                'type' => 'leave_request',
                'title' => 'New Leave Request',
                'body' => "{$employee} requested {$days} day(s) of {$type}.",
                'action' => 'Review',
                'url' => $teamUrl,
                'icon' => 'calendar',
                'color' => 'blue',
            ],
            'cancelled' => $this->role === 'employee' || $this->role === null
                ? [
                    'type' => 'leave_request',
                    'title' => 'Leave Cancelled',
                    'body' => "Your {$type} request for {$days} day(s) has been cancelled.",
                    'action' => 'View',
                    'url' => $myUrl,
                    'icon' => 'x-circle',
                    'color' => 'orange',
                ]
                : [
                    'type' => 'leave_request',
                    'title' => 'Leave Cancelled',
                    'body' => "{$employee} cancelled their {$type} request for {$days} day(s).",
                    'action' => 'View',
                    'url' => $teamUrl,
                    'icon' => 'x-circle',
                    'color' => 'orange',
                ],
            'more_info_requested' => [
                'type' => 'leave_request',
                'title' => 'More Information Needed',
                'body' => "Your {$type} request for {$days} day(s) needs more information before it can be reviewed.",
                'action' => 'Respond',
                'url' => $myUrl,
                'icon' => 'question-mark-circle',
                'color' => 'amber',
            ],
            // Requests created before D2 can still sit with HR.
            'pending_hr' => $this->role === 'employee'
                ? [
                    'type' => 'leave_request',
                    'title' => 'Leave Awaiting HR',
                    'body' => "Your {$type} request for {$days} day(s) is with HR for a final decision.",
                    'action' => 'View',
                    'url' => $myUrl,
                    'icon' => 'clock',
                    'color' => 'amber',
                ]
                : [
                    'type' => 'leave_request',
                    'title' => 'Leave Awaiting HR Decision',
                    'body' => "{$employee}'s {$type} request for {$days} day(s) is waiting for your decision.",
                    'action' => 'Review',
                    'url' => $teamUrl,
                    'icon' => 'calendar',
                    'color' => 'amber',
                ],
            'message' => [
                'type' => 'leave_request',
                'title' => 'New Message on a Leave Request',
                'body' => "There is a new message on {$employee}'s {$type} request ({$days} day(s)).",
                'action' => 'Open',
                'url' => $this->role === 'employee' ? $myUrl : $teamUrl,
                'icon' => 'chat-bubble-left-right',
                'color' => 'blue',
            ],
            // Never fall through to a rejection: an unknown state says only
            // that the request changed.
            default => [
                'type' => 'leave_request',
                'title' => 'Leave Request Updated',
                'body' => "Your {$type} request for {$days} day(s) was updated.",
                'action' => 'View',
                'url' => $myUrl,
                'icon' => 'calendar',
                'color' => 'blue',
            ],
        };

        // Every copy names its request, so the request page can list what was sent.
        return $data + ['leave_request_id' => $this->leaveRequest->id];
    }

    protected function leaveForEmail(): LeaveRequest
    {
        return $this->leaveRequest;
    }

    /** The decision it announces, not one taken while it was queued; a message reports the request as it stands. */
    protected function leaveStatusForEmail(): ?string
    {
        return $this->event === 'message' ? null : $this->statusAtDispatch;
    }

    /** People only kept informed are not shown the employee's balance. */
    protected function leaveBalanceForEmail(): bool
    {
        return $this->role !== 'recipient';
    }

    /**
     * What this notification is about, for the email log.
     *
     * @return array{type: string, id: int}
     */
    public function mailContext(): array
    {
        return ['type' => 'leave_request', 'id' => (int) $this->leaveRequest->id];
    }

    /**
     * Which stage this is, so each can be switched on or off on its own
     * (NotificationCatalog::STAGES): the application, the decision, or a
     * cancellation. A message-thread post has no stage of its own.
     */
    public function notificationStage(): ?string
    {
        return match (true) {
            $this->event === 'message' => null,
            $this->event === self::SUBMITTED => 'unpaid',
            in_array($this->statusAtDispatch, ['pending', 'pending_hr', 'pending_manager'], true) => 'submitted',
            $this->statusAtDispatch === 'approved' => 'approved',
            $this->statusAtDispatch === 'rejected' => 'rejected',
            in_array($this->statusAtDispatch, ['cancelled', 'withdrawn'], true) => 'cancelled',
            default => null,
        };
    }
}
