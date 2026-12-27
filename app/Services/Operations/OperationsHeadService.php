<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Services\Printing\PrintingNotifier;
use App\Support\Operations\OperationsTaskWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Operations Head's only two controls over a job: Hold (temporary, Continue returns it) and Abort
 * (permanent: Abort). Neither changes the job's own statuses (status, operations_status, the printing
 * allocation): design_tasks.head_control overlays them, and the review / printing services refuse to
 * move a held or aborted job (headControlBlock()). So Continue restores the job exactly as it was and
 * no review or printing history is overwritten. Every action is written to the append-only
 * operations_activity_logs with the user, the reason, the time and the previous / new status.
 */
class OperationsHeadService
{
    public function __construct(
        private readonly OperationsActivityLogger $activity,
        private readonly OperationsHeadMonitor $monitor,
        private readonly PrintingNotifier $notifier,
        private readonly IncomingSubmissionService $submissions,
    ) {}

    /** Hold / Abort are offered: the job is not aborted and its printing is not finished yet. */
    public function canControl(DesignTask $task, ?PrintingAllocation $allocation = null): bool
    {
        return $task->operations_status !== null && ! $task->isRejectedByHead()
            && $allocation?->stage() !== 'collected'; // until the print is fully collected
    }

    public function hold(DesignTask $task, User $head, ?string $reason): void
    {
        $reason = $this->reason($reason, 'reason', 'Enter the reason for putting this job on hold.');
        $this->apply($task, $head, function (DesignTask $locked, ?PrintingAllocation $allocation) use ($head, $reason) {
            if ($locked->isHeldByHead()) {
                $this->fail('reason', 'This job is already On Hold.');
            }
            if (! $this->canControl($locked, $allocation)) {
                $this->fail('reason', $locked->isRejectedByHead() ? 'This job was aborted. It cannot be put on hold.' : 'This job is already fully collected. It cannot be put on hold.');
            }
            $from = $this->monitor->status($locked, $allocation)['label'];
            OperationsTaskWriter::update($locked, ['head_control' => 'hold', 'head_control_reason' => $reason, 'head_control_at' => now(), 'head_control_by' => $head->id]);
            $this->activity->log($locked, 'head', 'head_hold', 'Job put On Hold by the Operations Head.', $head, $this->cycle($locked), ['from' => $from, 'to' => 'On Hold', 'remarks' => $reason]);

            return ['hold', $reason];
        });
    }

    /** Takes the Head's Hold off: the job continues from the status it had (it was never changed). */
    public function release(DesignTask $task, User $head): void
    {
        $this->apply($task, $head, function (DesignTask $locked, ?PrintingAllocation $allocation) use ($head) {
            if (! $locked->isHeldByHead()) {
                $this->fail('release', $locked->isRejectedByHead() ? 'An aborted job cannot be continued.' : 'This job is not On Hold, so there is nothing to continue.');
            }
            $reason = (string) $locked->head_control_reason;
            OperationsTaskWriter::update($locked, ['head_control' => null, 'head_control_reason' => null, 'head_control_at' => null, 'head_control_by' => null]);
            $to = $this->monitor->status($locked, $allocation)['label'];
            $this->activity->log($locked, 'head', 'head_released', 'Job continued after Hold by the Operations Head. It continues from '.$to.'.', $head, $this->cycle($locked), ['from' => 'On Hold', 'to' => $to, 'meta' => ['hold_reason' => $reason]]);

            return ['released', $reason];
        });
    }

    /** Permanent. There is no Release or Undo; nothing is deleted. */
    public function abort(DesignTask $task, User $head, ?string $reason): void
    {
        $reason = $this->reason($reason, 'reason', 'Enter the reason for aborting this job.');
        $this->apply($task, $head, function (DesignTask $locked, ?PrintingAllocation $allocation) use ($head, $reason) {
            if (! $this->canControl($locked, $allocation)) {
                $this->fail('reason', $locked->isRejectedByHead() ? 'This job is already aborted.' : 'This job is already fully collected. It cannot be aborted.');
            }
            $from = $this->monitor->status($locked, $allocation)['label'];
            OperationsTaskWriter::update($locked, ['head_control' => 'rejected', 'head_control_reason' => $reason, 'head_control_at' => now(), 'head_control_by' => $head->id]);
            $this->activity->log($locked, 'head', 'head_aborted', 'Job aborted permanently by the Operations Head.', $head, $this->cycle($locked), ['from' => $from, 'to' => 'Aborted', 'remarks' => $reason]);

            return ['aborted', $reason];
        });
    }

    /** Locks the job, runs the change in one transaction, then tells the vertical's Executives and, for a job in printing, the Printing Manager and the assigned Printing Operator. */
    private function apply(DesignTask $task, User $head, \Closure $change): void
    {
        if (! $head->isOperationsHead()) {
            throw new AuthorizationException('Only the Operations Head can hold, continue or abort a job.');
        }

        [$action, $reason, $locked] = DB::transaction(function () use ($task, $head, $change) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            if (! $this->submissions->canView($head, $locked)) {
                throw new AuthorizationException('This job is not with the Operational Team.');
            }
            $allocation = PrintingAllocation::query()->live()->where('design_task_id', $locked->id)->lockForUpdate()->first();

            return [...$change($locked, $allocation), $locked];
        });

        $this->notifier->headControl($locked->fresh(), $head, $action, $reason);
    }

    /** The latest review cycle, so the action is shown in the job's current review round. */
    private function cycle(DesignTask $task): ?OperationsReviewCycle
    {
        return OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
    }

    private function reason(?string $reason, string $field, string $required): string
    {
        $reason = trim(preg_replace('/\s+/u', ' ', (string) $reason) ?? '');
        if ($reason === '') {
            $this->fail($field, $required);
        }
        if (mb_strlen($reason) > 500) {
            $this->fail($field, 'The reason may not be longer than 500 characters.');
        }

        return $reason;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
