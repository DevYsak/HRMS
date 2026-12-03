<?php

namespace App\Notifications\Concerns;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;

/**
 * The email goes out through the queue worker — its own connection, retried,
 * never holding up or failing the action that caused it — while the in-app
 * notice is written straight away. For notifications that implement
 * ShouldQueue.
 */
trait QueuesMail
{
    use Queueable, SerializesModels;

    /** @return array<string, string> */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }
}
