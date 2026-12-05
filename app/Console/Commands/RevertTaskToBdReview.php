<?php

namespace App\Console\Commands;

use App\Models\DesignTask;
use App\Models\DesignTaskBdReview;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Services\TaskNotificationService;
use App\Services\TaskNotificationUrlResolver;
use App\Services\WebPushService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off repair: a task wrongly Completed (e.g. dragged out of Prepare
 * Printing File without the mail) goes back to Waiting for BD Review.
 * Deletes the old completion rating so BD can rate/complete again, notifies
 * BD (bell + desktop) and sends the Designer a desktop notification.
 * Dry run unless --force.
 */
class RevertTaskToBdReview extends Command
{
    protected $signature = 'tasks:revert-to-bd-review {task_ref : e.g. DT-2026-00472} {--force : Actually apply}';

    protected $description = 'Move a Completed task back to Waiting for BD Review and notify BD + Designer';

    public function handle(TaskNotificationService $notifications, WebPushService $webPush): int
    {
        $task = DesignTask::query()->where('task_id', $this->argument('task_ref'))->first();

        if (! $task) {
            $this->error('Task not found.');

            return self::FAILURE;
        }

        if ($task->status !== 'completed') {
            $this->error("Task status is '{$task->status}', expected 'completed'.");

            return self::FAILURE;
        }

        $designer = User::find($task->designer_id);
        $reviews = DesignTaskBdReview::query()->where('design_task_id', $task->id)->where('action', 'completed')->get();

        $this->info("{$task->task_id} — {$task->task_name}");
        $this->line('Designer: '.($designer->name ?? '-').' | Completion reviews to delete: '.$reviews->count());

        if (! $this->option('force')) {
            $this->warn('Dry run. Re-run with --force to apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($task, $designer) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            DesignTaskBdReview::query()->where('design_task_id', $locked->id)->where('action', 'completed')->delete();

            $locked->update(['status' => 'waiting_confirmation']);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => 'completed',
                'to_status' => 'waiting_confirmation',
                'changed_by' => $designer?->id ?? $locked->designer_id,
                'change_source' => 'admin_revert_to_bd_review',
                'note' => 'Completed without Printing File mail; moved back to Waiting for BD Review.',
            ]);
        });

        $task->refresh();

        if ($designer) {
            // BD: bell + desktop "submitted for your review"; Head/Admin: bell.
            $notifications->statusChanged($task, 'waiting_confirmation', $designer);

            $webPush->send(
                $designer,
                'Moved to Waiting for BD Review',
                "{$task->task_id} — ".($task->display_task_name ?? $task->task_name)."\nThis task was moved back to Waiting for BD Review.",
                TaskNotificationUrlResolver::forTask($designer, (int) $task->id),
                "revert-review-{$task->id}",
                ['task_id' => $task->id, 'task_ref' => $task->task_id]
            );
        }

        $this->info('Done: task is now Waiting for BD Review; notifications sent.');

        return self::SUCCESS;
    }
}
