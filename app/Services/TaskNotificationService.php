<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskBdReview;
use App\Models\DesignTaskRequest;
use App\Models\User;
use App\Models\UserActivityFlag;
use App\Notifications\ApprovalAccessNotification;
use App\Notifications\ReworkRequestedNotification;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskCommentNotification;
use App\Notifications\TaskEditedNotification;
use App\Notifications\TaskRatedNotification;
use App\Notifications\TaskRequestNotification;
use App\Notifications\TaskStatusChangedNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Single place that decides WHO gets notified for a task event and dispatches
 * the notification. Called from existing controllers/services right after
 * their business transaction has already committed — never from inside a
 * transaction, and never allowed to throw back into the caller, so a
 * notification failure can never break or roll back the real workflow action.
 */
class TaskNotificationService
{
    /**
     * Every notification category except 'comment'. These are the categories
     * that represent a change to a task list/board — a comment never moves a
     * task between columns, so it never flags a refresh and is never cleared
     * by a task-list Refresh click. Category strings are also written into
     * each Notification::toArray()'s 'category' key, so the bell/refresh-flag
     * and the actual notification rows always agree on the same taxonomy.
     */
    public const LIST_CATEGORIES = ['assignment', 'status', 'rework', 'rating', 'split', 'swap', 'decline', 'status_change', 'bd_approval'];

    public function taskAssigned(DesignTask $task, User $assignedBy, User $designer): void
    {
        $this->send($designer, new TaskAssignedNotification($task, $assignedBy));
        $this->flag($designer, 'assignment');
        $this->pushAssigned($designer, $task, $assignedBy);
    }

    /**
     * BD corrected a wrong assignment — only flags the previous Designer's board
     * for refresh (no notification row), so the task disappears from it.
     */
    public function designerUnassigned(?int $previousDesignerId): void
    {
        $previous = $previousDesignerId ? User::find($previousDesignerId) : null;

        if ($previous) {
            $this->flag($previous, 'assignment');
        }
    }

    /**
     * BD is notified only for movements on their own task (existing behaviour).
     * Designer Head is notified for every movement on every task (no "team"
     * concept in this schema — Head already sees all tasks unscoped). Admin is
     * notified only when a task reaches Waiting for BD Review, matching the
     * brief's role-specific §5 copy.
     */
    public function statusChanged(DesignTask $task, string $toStatus, User $changedBy): void
    {
        $bd = $task->assigner ?? User::find($task->assigned_by);

        if ($bd && (int) $bd->id !== (int) $changedBy->id) {
            $this->send($bd, new TaskStatusChangedNotification($task, $toStatus, $changedBy));
            $this->flag($bd, 'status');

            if ($toStatus === 'waiting_confirmation') {
                $resubmitted = app(DesignTaskProgressService::class)->reworkCount($task) > 0;
                $this->push(
                    $bd,
                    $task,
                    $resubmitted ? 'Rework resubmitted for your review' : 'Task submitted for your review',
                    "Submitted by {$changedBy->name}",
                    'review'
                );
            }
        }

        $this->notifyRoleOfStatusChange('designer_head', $task, $toStatus, $changedBy);

        if ($toStatus === 'waiting_confirmation') {
            $this->notifyRoleOfStatusChange('admin', $task, $toStatus, $changedBy);
        }
    }

    /**
     * BD chose "Move to Prepare Printing File". Operations is deliberately NOT told yet —
     * the ticket is not theirs until the Designer hands it over.
     */
    public function movedToPreparePrintingFile(DesignTask $task, User $bd): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);

        if ($designer) {
            $this->send($designer, new TaskStatusChangedNotification($task, 'moved_to_prepare_printing_file', $bd));
            $this->flag($designer, 'status');
            $this->push($designer, $task, 'Prepare printing file', "{$task->task_id} was moved to Prepare Printing File by {$bd->name}.", 'rating');
        }

        $this->notifyRoleOfStatusChange('designer_head', $task, 'moved_to_prepare_printing_file', $bd);
        $this->notifyRoleOfStatusChange('admin', $task, 'moved_to_prepare_printing_file', $bd);
    }

    /** Final handover from Prepare Printing File: tell the ticket's BD, Heads and Admins. Operations has no task pages yet. */
    public function movedToOperations(DesignTask $task, User $handedOverBy): void
    {
        $bd = $task->assigner ?? User::find($task->assigned_by);

        if ($bd && (int) $bd->id !== (int) $handedOverBy->id) {
            $this->send($bd, new TaskStatusChangedNotification($task, 'moved_to_operations', $handedOverBy));
            $this->flag($bd, 'status');
        }

        foreach (['designer_head', 'admin'] as $role) {
            $this->notifyRoleOfStatusChange($role, $task, 'moved_to_operations', $handedOverBy);
        }

        // Operations users of this ticket's vertical: it is now in their Incoming Submissions.
        foreach (app(\App\Services\Operations\IncomingSubmissionService::class)->recipientsFor($task) as $operations) {
            $this->send($operations, new TaskStatusChangedNotification($task, 'moved_to_operations', $handedOverBy));
        }
    }

    /** Screen 03: Operations sent a consolidated correction request; the ticket is in the Designer's Operation Rework column. */
    public function operationsCorrectionRequested(DesignTask $task, User $requestedBy, int $remarkCount): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);

        if (! $designer) {
            return;
        }

        $this->send($designer, new TaskStatusChangedNotification($task, 'operations_correction_requested', $requestedBy, ['remarks' => $remarkCount]));
        $this->flag($designer, 'rework');
        $this->push($designer, $task, 'Operations correction required', "{$requestedBy->name} sent {$remarkCount} correction ".Str::plural('remark', $remarkCount).'. Open the Progress Updates tab to see them.', 'ops_correction', 'operations');
    }

    /** Operation Rework: the Designer corrected the job; its BD verifies it in Operation Rework Review. */
    public function operationReworkSubmitted(DesignTask $task, User $designer, int $reworkNo): void
    {
        $bd = $task->assigner ?? User::find($task->assigned_by);

        if (! $bd) {
            return;
        }

        $this->send($bd, new TaskStatusChangedNotification($task, 'operation_rework_submitted', $designer, ['rework' => $reworkNo]));
        $this->flag($bd, 'status');
    }

    /** Operation Rework Review: BD sent the corrected work back to the Designer. */
    public function operationReworkReturned(DesignTask $task, User $bd, string $reason): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);

        if (! $designer) {
            return;
        }

        $this->send($designer, new TaskStatusChangedNotification($task, 'operation_rework_returned', $bd, ['reason' => $reason]));
        $this->flag($designer, 'status');
    }

    /** Screen 03: the Designer resubmitted after a correction; the vertical's Operations users review it again. */
    public function operationsReworkResubmitted(DesignTask $task, User $designer, int $reworkNo): void
    {
        foreach (app(\App\Services\Operations\IncomingSubmissionService::class)->recipientsFor($task) as $operations) {
            $this->send($operations, new TaskStatusChangedNotification($task, 'operations_rework_resubmitted', $designer, ['rework' => $reworkNo]));
        }
    }

    private function notifyRoleOfStatusChange(string $role, DesignTask $task, string $toStatus, User $changedBy): void
    {
        $recipients = User::query()->where('role', $role)->where('is_active', true)->get();

        foreach ($recipients as $recipient) {
            if ((int) $recipient->id === (int) $changedBy->id) {
                continue;
            }

            $this->send($recipient, new TaskStatusChangedNotification($task, $toStatus, $changedBy));
            $this->flag($recipient, 'status');
        }
    }

    /**
     * A Designer created a task and picked this BD to confirm it — reuses the
     * same generic TaskRequestNotification already used for split/swap/decline/
     * status_change requests (see its 'bd_approval' copy branch) instead of a
     * dedicated notification class.
     */
    public function bdApprovalRequested(DesignTask $task, User $designer): void
    {
        $bd = $task->assigner ?? User::find($task->assigned_by);

        if (! $bd) {
            return;
        }

        $this->send($bd, new TaskRequestNotification($task, 'bd_approval', 'submitted', $designer));
        $this->flag($bd, 'bd_approval');
    }

    /**
     * The BD approved or rejected a Designer-created task's confirmation request.
     */
    public function bdApprovalDecided(DesignTask $task, string $event, User $bd, ?string $comment = null): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);

        if (! $designer) {
            return;
        }

        $this->send($designer, new TaskRequestNotification($task, 'bd_approval', $event, $bd, $comment));
        $this->flag($designer, 'bd_approval');
    }

    public function reworkRequested(DesignTask $task, int $reworkCount, int $reworkCreatives, string $comment, User $bd): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);
        $notification = new ReworkRequestedNotification($task, $reworkCount, $reworkCreatives, $comment, $bd);

        if ($designer) {
            $this->send($designer, $notification);
            $this->flag($designer, 'rework');
            $this->push($designer, $task, 'Rework requested', "{$bd->name}: ".Str::limit(trim($comment), 140), 'rework');
        }

        $this->notifyHeads($notification, $bd, 'rework');
    }

    public function taskRated(DesignTask $task, DesignTaskBdReview $review): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);
        $notification = new TaskRatedNotification($task, $review);

        if ($designer) {
            $this->send($designer, $notification);
            $this->flag($designer, 'rating');
            $this->push($designer, $task, 'Task completed', 'Approved by '.($review->submitter?->name ?? 'the BD').'. Task is completed.', 'completed');
        }

        $this->notifyHeads($notification, $review->submitter ?? $designer, 'rating');
    }

    /**
     * Notify the "other party" on a task comment — never the author. A BD or
     * Designer comment notifies the counterpart on the task; a Designer Head
     * comment notifies both the assigned Designer and the BD. Designer Head
     * and Admin are always included as independent, visibility-only
     * recipients (own unread state — see TaskCommentNotification-based
     * comment counters). No refresh-flag: a comment never moves a task
     * between list/board columns.
     */
    public function commentAdded(DesignTask $task, User $author, string $comment, bool $isClarification = false): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);
        $bd = $task->assigner ?? User::find($task->assigned_by);
        $heads = User::query()->where('role', 'designer_head')->where('is_active', true)->get();
        $admins = User::query()->where('role', 'admin')->where('is_active', true)->get();

        $recipients = collect([$designer, $bd])
            ->concat($heads)
            ->concat($admins)
            ->filter()
            ->unique('id')
            ->reject(fn (User $user) => (int) $user->id === (int) $author->id);

        foreach ($recipients as $recipient) {
            $this->send($recipient, new TaskCommentNotification($task, $author, $comment, $isClarification));
        }

        // Desktop alert only between the two parties on the task.
        $counterpart = match ($author->role) {
            'bd' => $designer,
            'designer' => $bd,
            default => null,
        };

        if ($counterpart && (int) $counterpart->id !== (int) $author->id) {
            $this->push($counterpart, $task, 'New comment', "{$author->name}: ".Str::limit(trim($comment), 140), 'comment');
        }
    }

    /**
     * Routed to the requester's assigned Designer Head only (not every Head)
     * — falls back to every active Head only when the requester has no Head
     * assigned yet (legacy/unassigned Designer), so a request never goes
     * unnoticed. Admin recipients (split/swap) are unchanged.
     */
    public function requestSubmitted(DesignTaskRequest $taskRequest): void
    {
        $task = $taskRequest->task ?? DesignTask::find($taskRequest->design_task_id);

        if (! $task) {
            return;
        }

        $requester = $taskRequest->requester;
        $headOnly = in_array($taskRequest->request_type, ['decline', 'status_change'], true);

        $heads = User::query()
            ->where('role', 'designer_head')
            ->where('is_active', true)
            ->when($requester?->designer_head_id, fn ($query) => $query->whereKey($requester->designer_head_id))
            ->get();

        $approvers = $headOnly
            ? $heads
            : $heads->concat(User::query()->where('role', 'admin')->where('is_active', true)->get());

        foreach ($approvers as $approver) {
            $this->send($approver, new TaskRequestNotification($task, $taskRequest->request_type, 'submitted', $requester));
            $this->flag($approver, $taskRequest->request_type);

            if ($approver->role === 'designer_head' && in_array($taskRequest->request_type, ['decline', 'split', 'swap'], true)) {
                $this->push($approver, $task, ucfirst($taskRequest->request_type).' request', ($requester?->name ?? 'A designer').' needs your approval', 'request-in', $taskRequest->request_type);
            }
        }

        $this->notifyDelegatedApprovers($taskRequest, $task, $requester);
    }

    /**
     * Designers the Admin allowed to approve Swap / Split ("Permission to approve") get the same heads-up as the
     * Designer Head: a bell notification (live), plus a desktop / mobile push that opens the Approvals page.
     * Mirrors who can actually decide it (ApprovalController / DesignTaskRequestService::guardApprover):
     * the requester's teammates under the same Designer Head, never the requester, and only Swap / Split.
     */
    private function notifyDelegatedApprovers(DesignTaskRequest $taskRequest, DesignTask $task, ?User $requester): void
    {
        if (! $requester || ! $requester->designer_head_id || ! in_array($taskRequest->request_type, ['split', 'swap'], true)) {
            return;
        }

        $approvers = User::query()
            ->where('role', 'designer')
            ->where('is_active', true)
            ->where('can_approve_requests', true)
            ->where('designer_head_id', $requester->designer_head_id)
            ->whereKeyNot($requester->id)
            ->get();

        foreach ($approvers as $approver) {
            $this->send($approver, new TaskRequestNotification($task, $taskRequest->request_type, 'submitted', $requester, null, null, true));
            $this->flag($approver, $taskRequest->request_type);

            try {
                app(WebPushService::class)->send(
                    $approver,
                    ucfirst($taskRequest->request_type).' request needs your approval',
                    "{$task->task_id} — ".($task->display_task_name ?? $task->task_name)."
{$requester->name} asked for approval",
                    route('designer.approvals.index'),
                    'approval-request-'.$taskRequest->id,
                    ['task_id' => $task->id, 'task_ref' => $task->task_id]
                );
            } catch (Throwable $e) {
                Log::warning('Approval request push failed', ['user_id' => $approver->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function requestDecided(DesignTaskRequest $taskRequest, string $event, User $actor): void
    {
        $task = $taskRequest->task ?? DesignTask::find($taskRequest->design_task_id);

        if (! $task) {
            return;
        }

        $requester = $taskRequest->requester;

        if ($requester && (int) $requester->id !== (int) $actor->id) {
            $assignedTo = $event === 'approved' && in_array($taskRequest->request_type, ['split', 'swap'], true) ? $taskRequest->approvedDesigner : null;

            $this->send($requester, new TaskRequestNotification($task, $taskRequest->request_type, $event, $actor, null, null, false, $assignedTo));
            $this->flag($requester, $taskRequest->request_type);

            if ($event === 'approved' && in_array($taskRequest->request_type, ['decline', 'split', 'swap'], true)) {
                $this->push($requester, $task, ucfirst($taskRequest->request_type).' request approved', "Approved by {$actor->name}".($assignedTo ? " · assigned to {$assignedTo->name}" : ''), 'request', $taskRequest->request_type);
            }
        }

        // A Designer with delegated approval rights decided a teammate's request:
        // tell the requester's Designer Head what was decided on their behalf.
        if ($actor->role === 'designer' && $requester) {
            $head = $requester->designerHead;

            if ($head && $head->is_active && (int) $head->id !== (int) $actor->id) {
                $this->send($head, new TaskRequestNotification($task, $taskRequest->request_type, $event, $actor, null, $requester));
                $this->flag($head, $taskRequest->request_type);
                $verb = $event === 'rejected' ? 'rejected' : 'approved';
                $this->push($head, $task, ucfirst($taskRequest->request_type)." request {$verb} by Designer", "{$actor->name} {$verb} {$requester->name}'s request", 'request', $taskRequest->request_type);
            }
        }

        if ($event === 'approved' && $taskRequest->approvedDesigner) {
            $newDesigner = $taskRequest->approvedDesigner;
            $newTaskId = data_get($taskRequest->split_details, 'created_task_id')
                ?? data_get($taskRequest->split_details, 'active_task_id');
            $newTask = $newTaskId ? DesignTask::find($newTaskId) : $task->fresh();

            if ($newTask && (int) $newDesigner->id !== (int) $requester?->id) {
                $this->send($newDesigner, new TaskAssignedNotification($newTask, $actor));
                $this->flag($newDesigner, 'assignment');
                $this->pushAssigned($newDesigner, $newTask, $actor);
            }
        }
    }

    /**
     * Admin just enabled "Permission to approve (Swap / Split)" for a Designer:
     * bell notification (database + live broadcast) and a desktop push that
     * opens the Approvals page.
     */
    public function approvalAccessGranted(User $designer, User $admin): void
    {
        $this->send($designer, new ApprovalAccessNotification($admin));

        try {
            app(WebPushService::class)->send(
                $designer,
                'Approval access granted',
                "{$admin->name} gave you permission to approve Swap and Split requests from your teammates.",
                route('designer.approvals.index'),
                'approval-access-'.$designer->id
            );
        } catch (Throwable $e) {
            Log::warning('Approval access push failed', ['user_id' => $designer->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * No BD task-detail edit-save action exists anywhere in the codebase yet
     * (DesignTaskEditHistory currently has zero creators), so there is nothing
     * successful to hook a notification onto. Left as a documented no-op ready
     * to wire in once that endpoint ships — see the plan's scope notes.
     */
    public function taskEdited(DesignTask $task, User $editor, array $fields = []): void
    {
        $designer = $task->designer ?? User::find($task->designer_id);

        if (! $designer || (int) $designer->id === (int) $editor->id) {
            return;
        }

        $fields = array_values(array_unique($fields)) ?: ['details'];

        $this->send($designer, new TaskEditedNotification($task, $editor, $fields));
        $this->push($designer, $task, 'Task updated', "{$editor->name} changed: ".Str::limit(implode(', ', $fields), 120), 'edited');
    }

    /**
     * Notify every active Designer Head (no "team" scoping in this schema —
     * Head already sees every task unscoped). Rework/rating both move the
     * task to a different status, which moves it to a different column on
     * Head's Kanban, so these also flag Head's refresh state — not just
     * visibility in the bell.
     */
    private function notifyHeads(Notification $notification, ?User $actor, string $category): void
    {
        $heads = User::query()->where('role', 'designer_head')->where('is_active', true)->get();

        foreach ($heads as $head) {
            if ($actor && (int) $head->id === (int) $actor->id) {
                continue;
            }

            $this->send($head, $notification);
            $this->flag($head, $category);
        }
    }

    private function pushAssigned(User $designer, DesignTask $task, User $assignedBy): void
    {
        $due = $task->due_at ? ' · Due '.$task->due_at->format('d M, h:i A') : '';

        $this->push($designer, $task, 'New task assigned', "Assigned by {$assignedBy->name}{$due}", 'assigned');
    }

    /**
     * Desktop notification (Web Push) for the Designer/BD events only — the
     * bell row is still the record. WebPushService never throws.
     */
    private function push(User $user, DesignTask $task, string $title, string $detail, string $tag, ?string $event = null): void
    {
        $name = $task->display_task_name ?? $task->task_name;

        app(WebPushService::class)->send(
            $user,
            $title,
            "{$task->task_id} — {$name}\n{$detail}",
            $this->pushUrl($user, $task, $event ?? self::PUSH_TAB_EVENTS[$tag] ?? null),
            "{$tag}-{$task->id}",
            ['task_id' => $task->id, 'task_ref' => $task->task_id]
        );
    }


    /** Tag → resolver event, so a click opens the tab that shows what the alert is about. */
    private const PUSH_TAB_EVENTS = ['review' => 'review', 'rework' => 'rework', 'completed' => 'rating', 'comment' => 'comment', 'edited' => 'edited'];

    private function pushUrl(User $user, DesignTask $task, ?string $event): ?string
    {
        return $event === null
            ? TaskNotificationUrlResolver::forTask($user, (int) $task->id)
            : TaskNotificationUrlResolver::forEvent($user, (int) $task->id, $event);
    }

    private function flag(User $user, string $category): void
    {
        try {
            UserActivityFlag::query()->updateOrCreate(
                ['user_id' => $user->id, 'scope' => $category],
                ['flagged_at' => now()]
            );
        } catch (Throwable $e) {
            Log::warning('Activity flag write failed', [
                'user_id' => $user->id,
                'category' => $category,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function send(User $recipient, Notification $notification): void
    {
        try {
            $recipient->notify($notification);
        } catch (Throwable $e) {
            Log::warning('Notification dispatch failed', [
                'recipient_id' => $recipient->id,
                'notification' => get_class($notification),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
