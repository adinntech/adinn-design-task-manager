<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskRequest;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DesignTaskRequestService
{
    public const TYPES = ['decline', 'split', 'swap', 'status_change'];

    private const REQUESTABLE_TYPES = [
        'assigned_tasks' => ['decline'],
        'review_analysis' => ['decline', 'split', 'swap'],
        'need_clarification' => ['decline', 'split', 'swap'],
        'yet_to_start' => ['split', 'swap'],
        'in_progress' => ['split', 'swap'],
    ];

    public function allowedTypes(string $status): array
    {
        return self::REQUESTABLE_TYPES[$status] ?? [];
    }

    public function allowedTypesForTask(DesignTask $task): array
    {
        $allowed = $this->allowedTypes($task->status);

        $approvedTypes = DesignTaskRequest::query()
            ->where('design_task_id', $task->id)
            ->whereIn('request_type', ['split', 'swap'])
            ->where('overall_status', 'approved')
            ->pluck('request_type')
            ->all();

        return array_values(array_filter(
            $allowed,
            fn (string $type) => ! in_array($type, $approvedTypes, true)
        ));
    }

    public function create(DesignTask $task, User $user, string $type, string $reason, array $data = []): DesignTaskRequest
    {
        return DB::transaction(function () use ($task, $user, $type, $reason, $data) {
            $lockedTask = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->guardRequestCreation($lockedTask, $user, $type, $reason, $data);

            $requestData = $data;

            if ($type === 'swap') {
                $swapDetails = $requestData['split_details'] ?? [];
                $swapDetails['previous_status'] = $lockedTask->status;
                $requestData['split_details'] = $swapDetails;
            }

            $request = DesignTaskRequest::create([
                'design_task_id' => $lockedTask->id,
                'request_type' => $type,
                'requested_by' => $user->id,
                'overall_status' => 'pending_approval',
                'designer_head_status' => 'pending',
                'admin_status' => 'pending',
                'reason' => trim($reason),
                'from_status' => $type === 'status_change' ? $lockedTask->status : null,
                'to_status' => $type === 'status_change' ? $data['to_status'] : null,
                'decision_reason' => null,
                'target_designer_id' => $requestData['target_designer_id'] ?? null,
                'split_details' => $requestData['split_details'] ?? null,
                'attachments' => $requestData['attachments'] ?? null,
            ]);

            $preferredDesigner = ! empty($data['target_designer_id'])
                ? User::query()->whereKey($data['target_designer_id'])->value('name')
                : null;

            $statusLabel = fn (string $status) => DesignTaskStatusService::STATUSES[$status] ?? Str::headline($status);

            $summary = match ($type) {
                'split' => 'Split request created for '.data_get($data, 'split_details.creative_count', '—').' creatives'.($preferredDesigner ? '; preferred Designer: '.$preferredDesigner : '; no preferred Designer').'. Reason: '.trim($reason),
                'swap' => 'Swap request created; preferred Designer: '.($preferredDesigner ?: 'Not specified').'. Reason: '.trim($reason),
                'decline' => 'Decline request created. Reason: '.trim($reason),
                'status_change' => 'Backward status request created (from '.$statusLabel($lockedTask->status).' to '.$statusLabel($data['to_status']).'). Reason: '.trim($reason),
                default => ucfirst($type).' request created.',
            };

            $this->recordHistory($lockedTask, $user, 'request_created', $summary.' Status: Pending Approval.');

            if ($type === 'swap') {
                $previousStatus = $lockedTask->status;
                $lockedTask->update(['status' => 'swap_tasks']);

                $this->recordStatusMovement(
                    $lockedTask,
                    $user,
                    $previousStatus,
                    'swap_tasks',
                    'swap_requested',
                    'Swap request initiated. Task moved to Swap Tasks and is waiting for approval.'
                );
            }

            return $request->fresh();
        });
    }

    public function approve(DesignTaskRequest $request, User $approver, ?int $approvedDesignerId = null, ?int $approvedSplitCount = null, ?string $decisionComment = null): DesignTaskRequest
    {
        $this->guardApprover($approver, $request);

        return DB::transaction(function () use ($request, $approver, $approvedDesignerId, $approvedSplitCount, $decisionComment) {
            $lockedRequest = DesignTaskRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->guardPending($lockedRequest);

            $lockedTask = DesignTask::query()->lockForUpdate()->findOrFail($lockedRequest->design_task_id);
            $lockedRequest->setRelation('task', $lockedTask);

            // Race-safe one-successful-Split and one-successful-Swap rule.
            if (in_array($lockedRequest->request_type, ['split', 'swap'], true)) {
                $alreadyApproved = DesignTaskRequest::query()
                    ->where('design_task_id', $lockedTask->id)
                    ->where('request_type', $lockedRequest->request_type)
                    ->where('overall_status', 'approved')
                    ->where('id', '<>', $lockedRequest->id)
                    ->exists();

                if ($alreadyApproved) {
                    throw ValidationException::withMessages([
                        'status' => 'This task already has an approved '.ucfirst($lockedRequest->request_type).' request.',
                    ]);
                }
            }

            if (in_array($lockedRequest->request_type, ['decline', 'split', 'swap'], true)) {
                $approvedDesigner = $this->resolveApprovedDesigner($lockedTask, $approvedDesignerId);
                $lockedRequest->approved_designer_id = $approvedDesigner->id;
                $lockedRequest->save();
                $lockedRequest->setRelation('approvedDesigner', $approvedDesigner);
            }

            if ($lockedRequest->request_type === 'split') {
                $this->validateApprovedSplitCount($lockedTask, $approvedSplitCount);
                $details = $lockedRequest->split_details ?? [];
                $details['approved_creative_count'] = $approvedSplitCount;
                $lockedRequest->split_details = $details;
                $lockedRequest->save();
            }

            $executionNote = match ($lockedRequest->request_type) {
                'swap' => $this->executeSwap($lockedRequest),
                'split' => $this->executeSplit($lockedRequest),
                'decline' => $this->executeDecline($lockedRequest, $approver),
                'status_change' => $this->executeStatusChange($lockedRequest, $approver),
                default => throw ValidationException::withMessages(['request' => 'Unsupported request type.']),
            };

            $lockedRequest->update(array_merge($this->decisionAuditFields($approver, 'approved'), [
                'overall_status' => 'approved',
                'decision_reason' => $decisionComment !== null && trim($decisionComment) !== '' ? trim($decisionComment) : null,
            ]));

            $this->recordHistory(
                $lockedTask->fresh(),
                $approver,
                'request_approved',
                ucfirst($lockedRequest->request_type).' request approved by '.ucwords(str_replace('_', ' ', $approver->role)).'. '.$executionNote
            );

            return $lockedRequest->fresh();
        });
    }

    public function reject(DesignTaskRequest $request, User $approver, string $reason): DesignTaskRequest
    {
        $this->guardApprover($approver, $request);
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['decision_reason' => 'A decline/rejection reason is required.']);
        }

        return DB::transaction(function () use ($request, $approver, $reason) {
            $lockedRequest = DesignTaskRequest::query()->lockForUpdate()->findOrFail($request->id);
            $this->guardPending($lockedRequest);
            $lockedTask = DesignTask::query()->lockForUpdate()->findOrFail($lockedRequest->design_task_id);

            $lockedRequest->update(array_merge($this->decisionAuditFields($approver, 'rejected'), [
                'overall_status' => 'rejected',
                'decision_reason' => $reason,
            ]));

            if ($lockedRequest->request_type === 'swap') {
                $details = $lockedRequest->split_details ?? [];
                $previousStatus = $details['previous_status'] ?? 'review_analysis';
                $fromStatus = $lockedTask->status;

                $lockedTask->update(['status' => $previousStatus]);

                $this->recordStatusMovement(
                    $lockedTask,
                    $approver,
                    $fromStatus,
                    $previousStatus,
                    'swap_rejected',
                    'Swap request declined. Task returned to '.ucwords(str_replace('_', ' ', $previousStatus)).'. Reason: '.$reason
                );
            } else {
                $this->recordHistory(
                    $lockedTask,
                    $approver,
                    'request_rejected',
                    ucfirst($lockedRequest->request_type).' request declined by '.ucwords(str_replace('_', ' ', $approver->role)).'. Reason: '.$reason
                );
            }

            return $lockedRequest->fresh();
        });
    }

    /**
     * Automatically close pending requests that are no longer valid after
     * a task advances in the production pipeline.
     *
     * - Decline requests expire once the task reaches Ready to Start.
     * - Task Split / Task Transfer requests expire once the task reaches
     *   Waiting for BD Review.
     *
     * This is a system response: no human approver is recorded, but the
     * response timestamp and reason are preserved for the audit trail.
     */
    public function autoRejectPendingForStatus(
        DesignTask $task,
        string $status,
        ?User $statusChangedBy = null
    ): int {
        $types = match ($status) {
            'yet_to_start' => ['decline'],
            'waiting_confirmation' => ['split', 'swap'],
            default => [],
        };

        if ($types === []) {
            return 0;
        }

        $reasons = [
            'decline' => 'Decline request automatically rejected because the task moved to Ready to Start.',
            'split' => 'Task Split request closed: the Designer completed all creatives before a decision was made, so the task moved to Waiting for BD Review.',
            'swap' => 'Task Transfer request automatically rejected because the task moved to Waiting for BD Review.',
        ];

        $pendingStatuses = ['pending_approval', 'pending_designer_head', 'pending_admin'];

        $requests = DesignTaskRequest::query()
            ->where('design_task_id', $task->id)
            ->whereIn('request_type', $types)
            ->whereIn('overall_status', $pendingStatuses)
            ->lockForUpdate()
            ->get();

        foreach ($requests as $request) {
            $reason = $reasons[$request->request_type];

            // A split closed because the Designer finished every creative is
            // flagged so the Kanban can show "completed all creatives" instead
            // of a plain rejection (see DesignTaskRequest::splitStatus()).
            $splitDetails = $request->split_details;
            if ($request->request_type === 'split') {
                $splitDetails = array_merge($splitDetails ?? [], [
                    'completed_before_approval' => true,
                    'completed_before_approval_at' => now()->toDateTimeString(),
                ]);
            }

            $request->update([
                'split_details' => $splitDetails,
                'overall_status' => 'rejected',
                'decision_reason' => $reason,
                'designer_head_status' => 'rejected',
                'designer_head_action_by' => null,
                'designer_head_action_at' => now(),
                'admin_status' => 'not_required',
                'admin_action_by' => null,
                'admin_action_at' => null,
            ]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $task->id,
                'from_status' => $status,
                'to_status' => $status,
                'changed_by' => $statusChangedBy?->id,
                'change_source' => 'request_auto_rejected',
                'note' => $reason,
            ]);
        }

        return $requests->count();
    }

    private function guardRequestCreation(DesignTask $task, User $user, string $type, string $reason, array $data): void
    {
        if ($user->role !== 'designer' || (int) $task->designer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not allowed to raise a request for this task.');
        }

        if (! in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'This request type is not available for the task\'s current status.']);
        }

        if ($type === 'status_change') {
            $toStatus = $data['to_status'] ?? null;

            if (! $toStatus || ! app(DesignTaskStatusService::class)->isBackwardMove($task->status, $toStatus)) {
                throw ValidationException::withMessages(['to_status' => 'Please select a valid earlier status.']);
            }
        } elseif (! in_array($type, $this->allowedTypes($task->status), true)) {
            throw ValidationException::withMessages(['type' => 'This request type is not available for the task\'s current status.']);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => 'A reason is required.']);
        }

        $hasPendingSameType = DesignTaskRequest::query()
            ->where('design_task_id', $task->id)
            ->where('request_type', $type)
            ->whereIn('overall_status', ['pending_approval', 'pending_designer_head', 'pending_admin'])
            ->exists();

        if ($hasPendingSameType) {
            throw ValidationException::withMessages(['type' => 'A pending '.ucfirst($type).' request already exists for this task.']);
        }

        if (in_array($type, ['split', 'swap'], true)) {
            $alreadyApproved = DesignTaskRequest::query()
                ->where('design_task_id', $task->id)
                ->where('request_type', $type)
                ->where('overall_status', 'approved')
                ->exists();

            if ($alreadyApproved) {
                throw ValidationException::withMessages(['type' => 'This task has already used its one approved '.ucfirst($type).' operation.']);
            }
        }

        $targetDesignerId = $data['target_designer_id'] ?? null;
        if ($type === 'swap' && ! $targetDesignerId) {
            throw ValidationException::withMessages(['targetDesignerId' => 'Please select a designer to swap with.']);
        }

        if ($targetDesignerId) {
            $target = User::query()->find($targetDesignerId);
            if (! $target || $target->role !== 'designer' || ! $target->is_active) {
                throw ValidationException::withMessages(['targetDesignerId' => 'Please select an active Designer.']);
            }
            if ((int) $target->id === (int) $task->designer_id) {
                throw ValidationException::withMessages(['targetDesignerId' => 'Please select a different Designer.']);
            }
        }

        if ($type === 'split') {
            $count = (int) data_get($data, 'split_details.creative_count', 0);
            $this->validateSplitCountAgainstProgress($task, $count, 'creativeCount');
        }
    }

    private function guardApprover(User $approver, DesignTaskRequest $request): void
    {
        $requestType = $request->request_type;

        // Designers the Admin has granted "permission to approve" may decide
        // Swap / Split requests of teammates when the Designer Head is away —
        // never Decline / backward-status requests, never their own request.
        if ($approver->role === 'designer') {
            $this->guardDelegateApprover($approver, $request);

            return;
        }

        if (in_array($requestType, ['decline', 'status_change'], true)) {
            if ($approver->role !== 'designer_head') {
                throw new AuthorizationException('Only Designer Head can decide '.($requestType === 'status_change' ? 'backward status' : 'Decline').' requests.');
            }
        } elseif (! in_array($approver->role, ['admin', 'designer_head'], true)) {
            throw new AuthorizationException('Only Admin or Designer Head can decide Designer requests.');
        }

        // Team scope: a Designer Head may only decide requests raised by a
        // Designer assigned to them — even if the request/task id is guessed
        // directly in the URL. Admin approvals stay unrestricted (unchanged).
        if ($approver->role === 'designer_head') {
            $requesterHeadId = $request->requester?->designer_head_id
                ?? User::query()->whereKey($request->requested_by)->value('designer_head_id');

            if ((int) $requesterHeadId !== (int) $approver->id) {
                throw new AuthorizationException('You can only decide requests raised by your own team.');
            }
        }
    }

    private function guardDelegateApprover(User $approver, DesignTaskRequest $request): void
    {
        if (! $approver->isRequestApprover()) {
            throw new AuthorizationException('You do not have permission to approve requests.');
        }

        if (! in_array($request->request_type, ['split', 'swap'], true)) {
            throw new AuthorizationException('Designers can only decide Swap and Split requests.');
        }

        if ((int) $request->requested_by === (int) $approver->id) {
            throw new AuthorizationException('You cannot approve your own request. Only your Designer Head can.');
        }

        $requesterHeadId = $request->requester?->designer_head_id
            ?? User::query()->whereKey($request->requested_by)->value('designer_head_id');

        if (! $approver->designer_head_id || (int) $requesterHeadId !== (int) $approver->designer_head_id) {
            throw new AuthorizationException('You can only decide requests raised by Designers on your own team.');
        }

        $taskDesignerId = $request->task?->designer_id
            ?? DesignTask::query()->whereKey($request->design_task_id)->value('designer_id');

        if ((int) $taskDesignerId === (int) $approver->id) {
            throw new AuthorizationException('You cannot decide a request on a task assigned to you.');
        }
    }

    private function guardPending(DesignTaskRequest $request): void
    {
        if (! in_array($request->overall_status, ['pending_approval', 'pending_designer_head', 'pending_admin'], true)) {
            if ($request->splitCompletedBeforeApproval()) {
                throw ValidationException::withMessages(['status' => 'The Designer has already completed all creatives for this task, so this split request is closed.']);
            }

            throw ValidationException::withMessages(['status' => 'This request has already been decided.']);
        }
    }

    private function decisionAuditFields(User $approver, string $decision): array
    {
        if ($approver->role === 'admin') {
            return [
                'admin_status' => $decision,
                'admin_action_by' => $approver->id,
                'admin_action_at' => now(),
                'designer_head_status' => 'not_required',
            ];
        }

        return [
            'designer_head_status' => $decision,
            'designer_head_action_by' => $approver->id,
            'designer_head_action_at' => now(),
            'admin_status' => 'not_required',
        ];
    }

    private function resolveApprovedDesigner(DesignTask $task, ?int $approvedDesignerId): User
    {
        if (! $approvedDesignerId) {
            throw ValidationException::withMessages(['approved_designer_id' => 'Please select the Designer who should receive this request.']);
        }
        $designer = User::query()->whereKey($approvedDesignerId)->where('role', 'designer')->where('is_active', true)->first();
        if (! $designer) {
            throw ValidationException::withMessages(['approved_designer_id' => 'Please select an active Designer.']);
        }
        if ((int) $designer->id === (int) $task->designer_id) {
            throw ValidationException::withMessages(['approved_designer_id' => 'Please select a different Designer from the current assignee.']);
        }

        return $designer;
    }

    private function validateApprovedSplitCount(DesignTask $task, ?int $count): void
    {
        $this->validateSplitCountAgainstProgress($task, (int) $count, 'approved_creative_count');
    }

    /**
     * Every creative on the task is already done, so a split has nothing left
     * to take. This can happen while a split request is still waiting for the
     * Designer Head: until the split is approved the task keeps its full
     * creative count, so the Designer may simply finish it all.
     */
    public function designerCompletedAll(DesignTask $task): bool
    {
        return (int) $task->total_creatives > 0
            && app(DesignTaskProgressService::class)->isComplete($task);
    }

    /**
     * What an approver can still split off a task right now — the same limits
     * validateSplitCountAgainstProgress() enforces, so the approval forms
     * never offer a quantity the server would refuse.
     *
     * @return array{completed:int,max:int,allDone:bool}
     */
    public function splitApprovalContext(DesignTask $task): array
    {
        $total = (int) $task->total_creatives;
        $completed = app(DesignTaskProgressService::class)->completed($task);

        return [
            'completed' => $completed,
            'max' => max(0, min($total - 1, $total - $completed)),
            'allDone' => $this->designerCompletedAll($task),
        ];
    }

    private function validateSplitCountAgainstProgress(DesignTask $task, int $count, string $field): void
    {
        $total = (int) $task->total_creatives;

        if ($total < 2) {
            throw ValidationException::withMessages([
                $field => 'This task cannot be split because it has fewer than 2 creatives.',
            ]);
        }

        if ($this->designerCompletedAll($task)) {
            throw ValidationException::withMessages([
                $field => 'All creatives on this task are already completed, so there is nothing left to split.',
            ]);
        }

        $completed = app(DesignTaskProgressService::class)->completed($task);

        // Completed creatives must stay on the original task.
        // The split can only take from creatives that are still incomplete,
        // and the original task must always retain at least one creative.
        $maxSplittable = min($total - 1, max(0, $total - $completed));

        if ($count < 1 || $count > $maxSplittable) {
            $message = $completed > 0
                ? 'Split quantity must be between 1 and '.$maxSplittable.' so completed creative progress is preserved on the original task.'
                : 'Split quantity must be at least 1 and must leave at least 1 creative with the original task.';

            throw ValidationException::withMessages([
                $field => $message,
            ]);
        }
    }

    private function executeDecline(DesignTaskRequest $request, User $approver): string
    {
        $task = $request->task;
        $replacementDesigner = $request->approvedDesigner
            ?: User::query()->findOrFail($request->approved_designer_id);

        $fromStatus = $task->status;

        $task->update([
            'designer_id' => $replacementDesigner->id,
            'status' => 'assigned_tasks',
            'assigned_at' => now(),
        ]);

        $this->recordStatusMovement(
            $task,
            $approver,
            $fromStatus,
            'assigned_tasks',
            'decline_approved_reassignment',
            'Decline approved. Task reassigned to '.$replacementDesigner->name.' and returned to Assigned Tasks.'
        );

        return 'Task reassigned to '.$replacementDesigner->name.' and returned to Assigned Tasks.';
    }

    /**
     * The only place a 'status_change' request's approval actually moves the
     * task — routed through DesignTaskStatusService rather than a direct
     * $task->update(), unlike executeDecline()/executeSwap() above.
     */
    private function executeStatusChange(DesignTaskRequest $request, User $approver): string
    {
        $task = $request->task;
        $toLabel = DesignTaskStatusService::STATUSES[$request->to_status] ?? Str::headline((string) $request->to_status);

        app(DesignTaskStatusService::class)->applyApprovedBackwardMove(
            $task,
            $approver,
            $request->to_status,
            $request->from_status
        );

        return 'Task moved back to '.$toLabel.'.';
    }

    private function executeSwap(DesignTaskRequest $request): string
    {
        $originalTask = $request->task;
        $oldDesigner = User::query()->find($originalTask->designer_id);
        $newDesigner = $request->approvedDesigner
            ?: User::query()->findOrFail($request->approved_designer_id);

        $originalRequirements = $originalTask->requirements ?? [];

        // The original task becomes the read-only Swap Tasks record for the Designer
        // who initiated the swap.
        $originalRequirements['_swap_shadow'] = true;
        $originalRequirements['_swap_request_id'] = $request->id;
        $originalRequirements['_swap_original_designer_id'] = $oldDesigner?->id;
        $originalRequirements['_swap_approved_designer_id'] = $newDesigner->id;

        $originalTask->update([
            'status' => 'swap_tasks',
            'requirements' => $originalRequirements,
        ]);

        // Create a separate active task for the approved Designer.
        // This lets Designer B receive it under Assigned Tasks while Designer A
        // keeps the original read-only Swap Tasks record.
        $activeRequirements = $originalRequirements;
        unset($activeRequirements['_swap_shadow']);
        $activeRequirements['_swapped_from_task_id'] = $originalTask->task_id;
        $activeRequirements['_swap_request_id'] = $request->id;
        $activeRequirements['_swap_previous_designer_id'] = $oldDesigner?->id;

        $activeTask = DesignTask::create([
            'task_id' => 'PENDING-'.Str::uuid(),
            'assigned_at' => now(),
            'assigned_by' => $originalTask->assigned_by,
            'task_name' => $originalTask->display_task_name ?? $originalTask->task_name,
            'vertical' => $originalTask->vertical,
            'task_nature' => $originalTask->task_nature,
            'party_type' => $originalTask->party_type,
            'party_name' => $originalTask->party_name,
            'contact_person' => $originalTask->contact_person,
            'mobile_number' => $originalTask->mobile_number,
            'priority' => $originalTask->priority,
            'due_at' => $originalTask->due_at,
            'campaign_start_date' => $originalTask->campaign_start_date,
            'designer_id' => $newDesigner->id,
            'total_creatives' => $originalTask->total_creatives,
            'status' => 'assigned_tasks',
            'requirements' => $activeRequirements,
        ]);

        $activeTask->update([
            'task_id' => sprintf('DT-%s-%05d', now()->format('Y'), $activeTask->id),
        ]);

        $originalRequirements['_swap_active_task_id'] = $activeTask->id;
        $originalRequirements['_swap_active_task_code'] = $activeTask->task_id;
        $originalTask->update(['requirements' => $originalRequirements]);

        $details = $request->split_details ?? [];
        $details['active_task_id'] = $activeTask->id;
        $details['active_task_code'] = $activeTask->task_id;
        $details['previous_designer_id'] = $oldDesigner?->id;
        $request->update(['split_details' => $details]);

        $this->recordHistory(
            $activeTask,
            $newDesigner,
            'task_assigned',
            'Swapped task assigned to '.$newDesigner->name.'.'
        );

        return 'Swap approved. Original task stays in Swap Tasks for '
            .($oldDesigner?->name ?? 'previous Designer')
            .'; active task '.$activeTask->task_id
            .' assigned to '.$newDesigner->name.' under Assigned Tasks.';
    }

    private function executeSplit(DesignTaskRequest $request): string
    {
        $original = $request->task;
        $details = $request->split_details ?? [];
        $requestedCount = (int) ($details['creative_count'] ?? 0);
        $splitCount = (int) ($details['approved_creative_count'] ?? 0);
        $this->validateApprovedSplitCount($original, $splitCount);
        $remainingCount = $original->total_creatives - $splitCount;
        $approvedDesigner = $request->approvedDesigner ?: User::query()->findOrFail($request->approved_designer_id);

        $cleanName = trim((string) preg_replace('/\s*\((?:split|swap|swapped)\)\s*$/i', '', (string) $original->task_name));
        $task = DesignTask::create([
            'task_id' => 'PENDING-'.Str::uuid(),
            'assigned_at' => now(),
            'assigned_by' => $original->assigned_by,
            'task_name' => $cleanName,
            'vertical' => $original->vertical,
            'task_nature' => $original->task_nature,
            'party_type' => $original->party_type,
            'party_name' => $original->party_name,
            'contact_person' => $original->contact_person,
            'mobile_number' => $original->mobile_number,
            'priority' => $original->priority,
            'due_at' => $original->due_at,
            'campaign_start_date' => $original->campaign_start_date,
            'designer_id' => $approvedDesigner->id,
            'total_creatives' => $splitCount,
            'status' => 'assigned_tasks',
            'requirements' => array_merge($original->requirements ?? [], [
                '_split_from_task_id' => $original->task_id,
                '_split_request_id' => $request->id,
            ]),
        ]);
        $task->update(['task_id' => sprintf('DT-%s-%05d', now()->format('Y'), $task->id)]);
        $original->update(['total_creatives' => $remainingCount]);
        $request->update(['split_details' => array_merge($details, [
            'requested_creative_count' => $requestedCount,
            'approved_creative_count' => $splitCount,
            'created_task_id' => $task->id,
            'created_task_code' => $task->task_id,
            'original_remaining_creatives' => $remainingCount,
        ])]);

        return 'Split approved: requested '.$requestedCount.', approved '.$splitCount.' creatives. Split task '.$task->task_id.' assigned to '.$approvedDesigner->name.'; original task now has '.$remainingCount.'.';
    }

    private function recordStatusMovement(
        DesignTask $task,
        User $user,
        string $fromStatus,
        string $toStatus,
        string $source,
        string $note
    ): void {
        DesignTaskStatusHistory::create([
            'design_task_id' => $task->id,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $user->id,
            'change_source' => $source,
            'note' => $note,
        ]);
    }

    private function recordHistory(DesignTask $task, User $user, string $source, string $note): void
    {
        DesignTaskStatusHistory::create([
            'design_task_id' => $task->id,
            'from_status' => $task->status,
            'to_status' => $task->status,
            'changed_by' => $user->id,
            'change_source' => $source,
            'note' => $note,
        ]);
    }
}
