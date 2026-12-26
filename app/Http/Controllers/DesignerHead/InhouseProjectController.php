<?php

namespace App\Http\Controllers\DesignerHead;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\InhouseProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Designer Head > In-house Projects: In-house tasks to approve or reject, and approved ones to abort. */
class InhouseProjectController extends Controller
{
    public function __construct(private readonly InhouseProjectService $projects) {}

    public function index(Request $request): View
    {
        $stage = is_string($s = $request->query('stage')) && array_key_exists($s, InhouseProjectService::STAGES) ? $s : '';
        $search = is_string($q = $request->query('search')) ? mb_substr(trim($q), 0, 100) : '';

        return view('designer-head.inhouse-projects', [
            'projects' => $this->projects->projects($request->user(), $stage, $search),
            'cards' => $this->projects->cards($request->user()),
            'stage' => $stage,
            'search' => $search,
            'stages' => InhouseProjectService::STAGES,
        ]);
    }

    /** Overview of one In-house project: details, files, people and timeline, with Approve / Reject / Abort. */
    public function show(Request $request, DesignTask $task): View
    {
        return view('designer-head.inhouse-project-show', $this->projects->overview($task, $request->user()) + [
            'stages' => InhouseProjectService::STAGES,
        ]);
    }

    public function approve(Request $request, DesignTask $task): RedirectResponse
    {
        $task = $this->projects->approve($task, $request->user());

        return back()->with('success', $task->task_id.' approved. It is now a New Assignment for '.($task->designer?->name ?? 'the designer').'.');
    }

    public function reject(Request $request, DesignTask $task): RedirectResponse
    {
        $task = $this->projects->reject($task, $request->user(), is_string($r = $request->input('reason')) ? $r : null);

        return back()->with('success', $task->task_id.' rejected.');
    }

    public function abort(Request $request, DesignTask $task): RedirectResponse
    {
        $task = $this->projects->abort($task, $request->user(), is_string($r = $request->input('reason')) ? $r : null);

        return back()->with('success', $task->task_id.' aborted. Work on it has stopped.');
    }
}
