<?php

namespace App\Events\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * All seven Screen 03 stages passed (operations_status=verified). Integration point for what comes
 * next, which is not built yet:
 *  - printing_method = in_house  -> Screen 04 (Flex Ready Deadline & Approval) picks the job up
 *  - printing_method = outsource -> the future Outsource workflow (vendor selection etc.)
 * No listener is registered in this phase; Screen 03 never approves or releases the job itself.
 */
class SubmissionVerified
{
    use Dispatchable;

    public function __construct(
        public readonly DesignTask $task,
        public readonly OperationsReviewCycle $cycle,
        public readonly User $verifiedBy,
    ) {}

    public function printingMethod(): ?string
    {
        return $this->task->printing_method;
    }
}
