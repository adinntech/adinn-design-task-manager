<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Operational Team -> Incoming Submissions (list page) and Screen 03, Submission Details & Creative Review, behind "View". */
class SubmissionController extends Controller
{
    public function __construct(private readonly IncomingSubmissionService $submissions) {}

    public function index(Request $request): View
    {
        return view('operations.submissions.index', [
            'verticalLabels' => $request->user()->isOperationsHead() ? 'All verticals' : $request->user()->operationVerticalLabels(),
        ]);
    }

    public function show(Request $request, string $printJobId): View
    {
        $task = $this->submissions->findFor($request->user(), $printJobId);

        // Same answer for "does not exist" and "another vertical": nothing about other verticals leaks.
        abort_if($task === null, 404, 'This submission was not found in your verticals. Check the Print Job ID, or ask an Admin to add the vertical to your account.');

        // Screen 03 - Submission Details & Creative Review (Livewire: Operations\SubmissionReview).
        return view('operations.submissions.show', ['task' => $task]);
    }
}
