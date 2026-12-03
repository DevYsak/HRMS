<?php

namespace App\Notifications\Concerns;

use App\Models\LeaveRequest;
use App\Services\Leave\LeaveEmailDetails;

/**
 * A leave notification: its email can use every leave detail
 * (LeaveEmailDetails::VARIABLES) and starts from the standard leave template
 * (EmailTemplates), which Admin edits on Settings → Notifications & Email.
 */
trait DescribesLeave
{
    abstract protected function leaveForEmail(): LeaveRequest;

    /** @return array<string, string> */
    public function templateVariables(object $notifiable): array
    {
        return app(LeaveEmailDetails::class)->for($this->leaveForEmail(), $this->leaveStatusForEmail(), $this->leaveBalanceForEmail());
    }

    /** The status the email is about; null = the request's own. */
    protected function leaveStatusForEmail(): ?string
    {
        return null;
    }

    /** Whether this reader may see the employee's remaining balance. */
    protected function leaveBalanceForEmail(): bool
    {
        return true;
    }
}
