<?php

namespace App\Http\Controllers;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stores the WeTransfer link(s) for a task's printing artwork. Replaces the removed
 * Printing File mail: nothing is emailed, the link is just saved against the task.
 */
class WeTransferLinkController extends Controller
{
    public function store(Request $request, DesignTask $task)
    {
        $this->authorizeTask($request, $task);

        $data = $request->validate(['link' => ['required', 'string', 'max:1000']]);

        $added = [];
        foreach (array_filter(preg_split('/[\s,]+/', trim($data['link'])) ?: []) as $url) {
            if (! preg_match('#^https?://\S+$#i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
                throw ValidationException::withMessages(['link' => 'Please enter a valid WeTransfer URL (https://…).']);
            }
            $added[] = $url;
        }

        DB::transaction(function () use ($task, $added, $request) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            $links = $locked->wetransfer_links ?? [];

            foreach ($added as $url) {
                if (! collect($links)->contains(fn ($l) => strtolower($l) === strtolower($url))) {
                    $links[] = $url;
                }
            }

            $locked->update(['wetransfer_links' => array_values($links)]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => $locked->status,
                'to_status' => $locked->status,
                'changed_by' => $request->user()->id,
                'change_source' => 'wetransfer_link_added',
                'note' => 'WeTransfer link added: '.implode(', ', $added),
            ]);
        });

        return back()->with('success', 'WeTransfer link saved.');
    }

    public function destroy(Request $request, DesignTask $task, int $index)
    {
        $this->authorizeTask($request, $task);

        DB::transaction(function () use ($task, $index, $request) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            $links = array_values($locked->wetransfer_links ?? []);

            if (! isset($links[$index])) {
                return;
            }

            $removed = $links[$index];
            unset($links[$index]);
            $locked->update(['wetransfer_links' => array_values($links) ?: null]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $locked->id,
                'from_status' => $locked->status,
                'to_status' => $locked->status,
                'changed_by' => $request->user()->id,
                'change_source' => 'wetransfer_link_removed',
                'note' => 'WeTransfer link removed: '.$removed,
            ]);
        });

        return back()->with('success', 'WeTransfer link removed.');
    }

    private function authorizeTask(Request $request, DesignTask $task): void
    {
        $user = $request->user();

        $allowed = match ($user->role) {
            'admin' => true,
            // Same vertical scope as Incoming Submissions (handed-over tasks in the user's own verticals).
            'operations', 'operations_head' => app(IncomingSubmissionService::class)->canView($user, $task),
            'designer' => (int) $task->designer_id === (int) $user->id,
            'bd' => (int) $task->assigned_by === (int) $user->id,
            default => false,
        };

        abort_unless($allowed, 403);
    }
}
