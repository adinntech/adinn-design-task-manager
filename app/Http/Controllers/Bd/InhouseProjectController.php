<?php

namespace App\Http\Controllers\Bd;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\InhouseProjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * BD > In-house Projects: the Kanban of BD's Designer-Head-approved In-house jobs, the Review of a job whose
 * printing files the Designer sent (Move to BD) with the Operations Job Review checklist, Approve Job (Move to Print
 * File with BD's deadline, straight to the Printing Manager, never Operations) and Return to Correction.
 */
class InhouseProjectController extends Controller
{
    public function __construct(private readonly InhouseProjectService $projects) {}

    public function index(): View
    {
        return view('bd.inhouse.index');
    }

    public function review(Request $request, DesignTask $task): View
    {
        return view('bd.inhouse.review', $this->projects->review($task, $request->user()));
    }

    public function file(Request $request, DesignTask $task, int $index): StreamedResponse
    {
        $file = $this->projects->reviewFile($task, $request->user(), $index);
        $disk = Storage::disk($file['disk']);
        abort_unless($disk->exists($file['path']), 404);

        return $disk->download($file['path'], str_replace(["\r", "\n", '"', '/', '\\'], '', $file['name']), ['X-Content-Type-Options' => 'nosniff']);
    }

    public function moveToPrint(Request $request, DesignTask $task): RedirectResponse
    {
        $task = $this->projects->moveToPrint($task, $request->user(), (array) $request->input('results', []), is_string($request->input('deadline')) ? $request->input('deadline') : null);

        return redirect()->route('bd.inhouse.index')->with('success', $task->task_id.' moved to Print File. It is now in the Printing Manager\'s Incoming.');
    }

    public function sendBack(Request $request, DesignTask $task): RedirectResponse
    {
        $task = $this->projects->sendBack($task, $request->user(), (array) $request->input('results', []), (array) $request->input('reasons', []), (array) $request->input('remarks', []));

        return redirect()->route('bd.inhouse.index')->with('success', $task->task_id.' returned to correction. It is in BD Rework with the Designer.');
    }
}
