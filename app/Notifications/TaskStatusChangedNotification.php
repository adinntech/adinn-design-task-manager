<?php

namespace App\Notifications;

use App\Models\DesignTask;
use App\Models\User;
use App\Notifications\Concerns\BroadcastsSynchronously;
use App\Services\DesignTaskStatusService;
use Illuminate\Notifications\Notification;

class TaskStatusChangedNotification extends Notification
{
    use BroadcastsSynchronously;

    public function __construct(private DesignTask $task, private string $toStatus, private User $changedBy, private array $context = []) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        if ($this->toStatus === 'waiting_confirmation') {
            $designerName = $this->task->designer->name ?? $this->changedBy->name;

            $message = match ($notifiable->role ?? null) {
                'bd' => "{$this->task->task_id} is waiting for your review.\nSubmitted: ".now()->format('d M Y \a\t h:i A'),
                default => "{$this->task->task_id} — {$designerName} submitted the task and it is waiting for BD review.",
            };

            return [
                'title' => 'Task Waiting for BD Review',
                'message' => $message,
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'moved_to_prepare_printing_file') {
            $message = match ($notifiable->role ?? null) {
                'designer' => "{$this->task->task_id} was moved to Prepare Printing File by {$this->changedBy->name}. Add the printing files, select the Operations Team and move it to Operations.",
                default => "{$this->task->task_id} moved to Prepare Printing File by {$this->changedBy->name}.",
            };

            return [
                'title' => 'Prepare Printing File',
                'message' => $message,
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'moved_to_operations') {
            $team = $this->task->operations_team_label ? " ({$this->task->operations_team_label})" : '';
            $operations = ($notifiable->role ?? null) === 'operations';
            $message = $operations
                ? "{$this->task->task_id} - {$this->task->task_name} was sent to Operations{$team} by {$this->changedBy->name}. It is now in your Submission Job list."
                : "{$this->task->task_id} moved to Operations{$team} by {$this->changedBy->name}.";

            return [
                'title' => $operations ? 'New Incoming Submission' : 'Moved to Operations',
                'message' => $message,
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'operations_correction_requested') {
            $count = (int) ($this->context['remarks'] ?? 0);

            return [
                'title' => 'Operations Correction Required',
                'message' => "{$this->task->task_id} - {$this->task->task_name}: {$this->changedBy->name} (Operations) sent {$count} correction ".($count === 1 ? 'remark' : 'remarks').'. The ticket is in your Operation Rework column; open its Progress Updates tab, add the new creatives and submit it for BD review.',
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'operation_rework_submitted') {
            return [
                'title' => 'Operation Rework Review',
                'message' => "{$this->task->task_id} - {$this->task->task_name}: {$this->changedBy->name} corrected the Operations rework (Rework ".(int) ($this->context['rework'] ?? 0).'). Verify it, then move it to Prepare Printing File.',
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'operation_rework_returned') {
            return [
                'title' => 'Operation Rework Sent Back',
                'message' => "{$this->task->task_id} - {$this->task->task_name}: {$this->changedBy->name} sent the rework back. Reason: ".\Illuminate\Support\Str::limit((string) ($this->context['reason'] ?? ''), 200),
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        if ($this->toStatus === 'operations_rework_resubmitted') {
            $rework = (int) ($this->context['rework'] ?? 0);

            return [
                'title' => 'Rework Resubmitted',
                'message' => "{$this->task->task_id} - {$this->task->task_name} was resubmitted by {$this->changedBy->name} after corrections (Rework {$rework}). It is ready for review again.",
                'task_id' => $this->task->id,
                'task_ref' => $this->task->task_id,
                'task_name' => $this->task->display_task_name ?? $this->task->task_name,
                'category' => 'status',
                'to_status' => $this->toStatus,
            ];
        }

        $label = DesignTaskStatusService::STATUSES[$this->toStatus] ?? ucwords(str_replace('_', ' ', $this->toStatus));

        return [
            'title' => 'Task Status Updated',
            'message' => "{$this->task->task_id} was moved to \"{$label}\" by {$this->changedBy->name}.",
            'task_id' => $this->task->id,
            'task_ref' => $this->task->task_id,
            'task_name' => $this->task->display_task_name ?? $this->task->task_name,
            'category' => 'status',
                'to_status' => $this->toStatus,
        ];
    }
}
