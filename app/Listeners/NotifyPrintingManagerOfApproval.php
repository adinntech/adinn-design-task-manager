<?php

namespace App\Listeners;

use App\Events\Operations\SubmissionVerified;
use App\Services\Printing\PrintingNotifier;

/** Operations approved a job: it is now in the Printing Manager's Incoming Jobs. */
class NotifyPrintingManagerOfApproval
{
    public function __construct(private readonly PrintingNotifier $notifier) {}

    public function handle(SubmissionVerified $event): void
    {
        $this->notifier->approved($event->task, $event->verifiedBy);
    }
}
