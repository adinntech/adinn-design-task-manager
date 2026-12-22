<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Support\Operations\OperationsTaskWriter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Designer's submission on an Operations ticket: saves the link and moves the ticket
 * from the Operations board to Completed. Hand-rolled lock/update/history like the other
 * BD/Operations transitions; the row lock + status check make a second submit a no-op error.
 */
class OperationsSubmissionService
{
    public function __construct(private readonly TaskNotificationService $notifications) {}

    public function submit(DesignTask $task, User $designer, string $link): DesignTask
    {
        if ($designer->role !== 'designer' || (int) $task->designer_id !== (int) $designer->id) {
            throw new AuthorizationException('You are not allowed to submit this task.');
        }

        $link = trim($link);

        if (! preg_match('#^https?://\S+$#i', $link) || ! filter_var($link, FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages(['link' => 'Please enter a valid link (https://…).']);
        }

        DB::transaction(function () use ($task, $designer, $link) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            // Duplicate-submission guard: only a ticket still waiting on the Operations board can be submitted.
            if ($locked->status !== DesignTask::STATUS_OPERATIONS || $locked->operations_status !== 'received') {
                throw ValidationException::withMessages(['link' => 'This ticket has already been submitted.']);
            }

            $links = $locked->wetransfer_links ?? [];
            if (! collect($links)->contains(fn ($l) => strtolower($l) === strtolower($link))) {
                $links[] = $link;
            }

            OperationsTaskWriter::update($locked, [
                'status' => 'completed',
                'operations_status' => DesignTask::OPERATIONS_SUBMITTED,
                'wetransfer_links' => array_values($links),
            ]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => DesignTask::STATUS_OPERATIONS,
                'to_status' => 'completed',
                'changed_by' => $designer->id,
                'change_source' => 'designer_operations_submit',
                'note' => 'Designer submitted the Operations link: '.$link,
            ]);
        });

        $fresh = $task->fresh();
        $this->notifications->statusChanged($fresh, 'completed', $designer);

        return $fresh;
    }
}
