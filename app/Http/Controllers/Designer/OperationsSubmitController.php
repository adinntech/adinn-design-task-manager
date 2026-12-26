<?php

namespace App\Http\Controllers\Designer;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\OperationsSubmissionService;
use Illuminate\Http\Request;

/** Designer submits the link on their own Operations ticket; the ticket then moves to Completed. */
class OperationsSubmitController extends Controller
{
    public function __invoke(Request $request, DesignTask $task, OperationsSubmissionService $service)
    {
        abort_unless((int) $task->designer_id === (int) $request->user()->id, 403);

        $data = $request->validate(['link' => ['required', 'string', 'max:1000']]);

        $service->submit($task, $request->user(), $data['link']);

        return redirect()->route('designer.tasks.index')->with('success', $task->task_id.' submitted and moved to Completed.');
    }
}
