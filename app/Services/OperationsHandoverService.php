<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The final handover ("Move to Operations"). The assigned Designer picks the Operations Team and
 * the ticket moves from Prepare Printing File straight to Completed; `operations_status=received`
 * and the handover fields record that it went to Operations. There is no Operations board in this
 * phase. The history row must have to_status=completed: the Kanban boards use it to show a ticket
 * created in an earlier month in this month's Completed column. The row lock + status check make
 * a second (or out-of-order) handover fail without writing anything.
 */
class OperationsHandoverService
{
    public function __construct(private readonly TaskNotificationService $notifications) {}

    public function handover(DesignTask $task, User $designer, ?string $team): DesignTask
    {
        validator(
            ['operationsTeam' => $team],
            ['operationsTeam' => ['required', 'string', Rule::in(array_keys(DesignTask::OPERATIONS_TEAMS))]],
            ['operationsTeam.required' => 'Select an Operations Team.', 'operationsTeam.in' => 'Select a valid Operations Team.']
        )->validate();

        DB::transaction(function () use ($task, $designer, $team) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->canBePreparedForPrintingBy($designer)) {
                throw new AuthorizationException('You are not allowed to hand over this task.');
            }

            if ($locked->status !== DesignTask::STATUS_PREPARE_PRINTING_FILE) {
                throw ValidationException::withMessages(['handover' => 'This ticket is no longer in Prepare Printing File. It may have been moved to Operations already.']);
            }

            $locked->update([
                'status' => 'completed',
                'operations_status' => 'received',
                'operations_team' => $team,
                'operations_handed_over_at' => now(),
                'operations_handed_over_by' => $designer->id,
            ]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => DesignTask::STATUS_PREPARE_PRINTING_FILE,
                'to_status' => 'completed',
                'changed_by' => $designer->id,
                'change_source' => 'moved_to_operations',
                'note' => 'Moved to Operations ('.DesignTask::OPERATIONS_TEAMS[$team].') from Prepare Printing File and marked Completed.',
            ]);
        });

        $fresh = $task->fresh();
        $this->notifications->movedToOperations($fresh, $designer);

        return $fresh;
    }
}
