<?php

namespace App\Services\Operations;

use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Operational Team -> Rework. One row per job and rework round: every review cycle in which the
 * Operational Team marked the job for correction, with the correction entries of that round (stage,
 * checklist item, reason and remark). Rows are read through IncomingSubmissionService, so an
 * Executive sees only their verticals and every filter only narrows that scope.
 */
class ReworkQueueService
{
    /** Rework Status from the round's correction entries. */
    public const STATUSES = [
        'open' => ['label' => 'With Designer', 'tone' => 'rework'],
        'with_bd' => ['label' => 'With BD', 'tone' => 'rework'],
        'addressed' => ['label' => 'Resubmitted', 'tone' => 'resub'],
        'resolved' => ['label' => 'Resolved', 'tone' => 'ok'],
    ];

    public function __construct(private readonly IncomingSubmissionService $submissions) {}

    /** @param  array<string, mixed>  $filters  validated filters of IncomingSubmissionService (status is ignored) */
    public function paginate(User $user, array $filters, int $perPage, ?int $page = null): LengthAwarePaginator
    {
        unset($filters['status']);
        // A resolved job (approved after its corrections) has moved to Approved Jobs and is no longer listed here.
        $taskIds = $this->submissions->query($user, $filters)
            ->whereNotIn('operations_status', IncomingSubmissionService::VERIFIED_STATUSES)
            ->select('design_tasks.id');

        return OperationsReviewCycle::query()
            ->with(['task.designer:id,name', 'remarks' => fn ($q) => $q->orderBy('sequence')])
            ->whereNotNull('correction_requested_at')
            ->whereIn('design_task_id', $taskIds)
            ->orderByDesc('correction_requested_at')->orderByDesc('id')
            ->paginate(max(1, min(IncomingSubmissionService::MAX_PER_PAGE, $perPage)), ['*'], 'page', $page);
    }

    /** Rework rounds in the user's verticals that are still with the Designers. */
    public function openCount(User $user): int
    {
        return OperationsReviewCycle::query()
            ->where('status', OperationsReviewCycle::STATUS_CORRECTION_REQUESTED)
            ->whereIn('design_task_id', $this->submissions->scopeFor($user)->select('design_tasks.id'))
            ->count();
    }

    /** One table row. */
    public function row(OperationsReviewCycle $cycle): array
    {
        $task = $cycle->task;
        $remarks = $cycle->remarks;
        $state = match (true) {
            $remarks->contains('resolution_status', 'open') => $task->status === \App\Models\DesignTask::STATUS_OPERATION_REWORK_REVIEW ? 'with_bd' : 'open',
            $remarks->contains('resolution_status', 'addressed') => 'addressed',
            default => 'resolved',
        };

        return [
            'id' => (int) $cycle->id,
            'task_id' => $task->task_id,
            'print_id' => IncomingSubmissionService::printIdOf($task),
            'zoho_project_number' => $task->zoho_project_number,
            'client' => $task->party_name,
            'method' => $task->printingMethodLabel(),
            'round' => (int) $cycle->rework_no + 1,
            'designer' => $task->designer?->name,
            'date' => $cycle->correction_requested_at,
            'deadline' => $cycle->rework_deadline_at,
            'status' => self::STATUSES[$state],
            'corrections' => $remarks->map(fn (OperationsCorrectionRemark $r) => [
                'code' => $r->remark_code,
                'stage' => ReviewChecklist::stageLabel($r->stage_key),
                'stage_no' => ReviewChecklist::hasStage($r->stage_key) ? ReviewChecklist::stageNumber($r->stage_key) : null,
                'item' => rtrim((string) $r->item_label, '.'),
                'reason' => preg_replace('/^Reason:\s*/', '', (string) $r->issue),
                'remark' => $r->instruction,
            ])->all(),
            'view_url' => route('operations.submissions.show', $task->task_id),
        ];
    }
}
