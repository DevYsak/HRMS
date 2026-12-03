<?php

namespace App\Notifications\Concerns;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;

/**
 * The in-app notice is written straight away; the email never holds up, fails
 * or undoes the action that caused it. With a queue worker it goes through
 * the queue. Without one (QUEUE_CONNECTION=sync) it is sent just after the
 * page has answered or the command has finished: sent inside the action, a
 * mail-server error reached the person as an error page and skipped everyone
 * still to be told. For notifications that implement ShouldQueue.
 */
trait QueuesMail
{
    use Queueable, SerializesModels;

    /** @return array<string, string> */
    public function viaConnections(): array
    {
        $queue = (string) config('queue.default');

        return [
            'database' => 'sync',
            'mail' => config('mail.queue_connection') ?: ($queue === 'sync' ? 'deferred' : $queue),
        ];
    }
}
