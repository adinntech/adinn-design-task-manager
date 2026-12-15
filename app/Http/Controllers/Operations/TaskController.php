<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Services\TaskAttachmentCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The Operations/Admin board (`operations.*`). It filters ONLY on the ticket still being with Operations
 * (status=operations, operations_status=received). Designers see their own tickets in the Operations column
 * of My Tasks instead, and submit the link there (Designer\OperationsSubmitController).
 */
class TaskController extends Controller
{
    public function index(Request $request, TaskAttachmentCatalog $catalog)
    {
        $search = trim((string) $request->query('q', ''));
        $vertical = (string) $request->query('vertical', '');

        $tasks = DesignTask::query()
            ->inOperations()
            ->with(['designer:id,name', 'assigner:id,name'])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('task_id', 'like', "%{$search}%")
                ->orWhere('task_name', 'like', "%{$search}%")->orWhere('party_name', 'like', "%{$search}%")))
            ->when($vertical !== '', fn ($q) => $q->where('vertical', $vertical))
            ->orderByDesc('operations_handed_over_at')
            ->get();

        $data = [
            'routePrefix' => 'operations',
            'attachmentCounts' => $tasks->mapWithKeys(fn ($t) => [$t->id => count($catalog->for($t))]),
            'columns' => DesignTask::OPERATIONS_STATUSES,
            'tasksByStatus' => $tasks->groupBy('operations_status'),
            'verticals' => DesignTask::query()->inOperations()->distinct()->orderBy('vertical')->pluck('vertical'),
            'search' => $search,
            'vertical' => $vertical,
        ];

        // Auto-refresh polls this fragment so newly handed-over tasks appear without a reload.
        return $request->boolean('fragment')
            ? view('operations.tasks._board', $data)
            : view('operations.tasks.index', $data);
    }

    public function show(Request $request, DesignTask $task, TaskAttachmentCatalog $catalog)
    {
        $this->authorizeTask($task);

        $task->load(['designer:id,name', 'assigner:id,name', 'operationsHandedOverBy:id,name']);

        return view('operations.tasks.show', [
            'routePrefix' => 'operations',
            'task' => $task,
            'isDesigner' => false,
            'attachments' => collect($catalog->for($task))->groupBy('group'),
            'histories' => DesignTaskStatusHistory::query()->where('design_task_id', $task->id)->with('changedBy:id,name')->orderByDesc('id')->get(),
        ]);
    }

    public function download(Request $request, DesignTask $task, TaskAttachmentCatalog $catalog)
    {
        $this->authorizeTask($task);

        $path = base64_decode((string) $request->query('file', ''), true);
        abort_unless(is_string($path) && $path !== '', 404);

        $item = $catalog->find($task, $path);
        abort_unless($item !== null, 403);
        abort_unless(Storage::disk($item['disk'])->exists($item['path']), 404);

        return Storage::disk($item['disk'])->download($item['path'], str_replace(["\r", "\n", '"'], '', $item['name']));
    }

    private function authorizeTask(DesignTask $task): void
    {
        abort_unless($task->operations_status !== null, 404);
    }
}
