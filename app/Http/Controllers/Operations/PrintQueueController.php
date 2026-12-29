<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\PrintQueueService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Operational Team -> Dashboard, Rework, Approved Jobs (In-house / Outsource Printing tabs) and the earlier Outsource pages. */
class PrintQueueController extends Controller
{
    public const QUEUE_TABS = ['in_house' => 'In-house Printing', 'outsource' => 'Outsource Printing'];

    public function __construct(
        private readonly PrintQueueService $queue,
        private readonly IncomingSubmissionService $submissions,
    ) {}

    public function dashboard(Request $request): View
    {
        // No "New" card: the jobs not opened yet are counted under Yet to Review.
        $counts = $this->queue->counts($request->user());
        $counts['under_review'] = ($counts['under_review'] ?? 0) + ($counts['received'] ?? 0);

        return view('operations.dashboard', [
            'counts' => $counts,
            'recent' => $this->queue->recent($request->user()),
            'workflow' => \Illuminate\Support\Arr::except(DesignTask::OPERATIONS_WORKFLOW, ['received']),
        ]);
    }

    public function queue(Request $request): View
    {
        $tab = array_key_exists((string) $request->query('tab'), self::QUEUE_TABS) ? (string) $request->query('tab') : 'in_house';
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);
        $filters = $search !== '' ? ['search' => $search] : [];

        return view('operations.queue', [
            'tab' => $tab,
            'tabs' => self::QUEUE_TABS,
            'search' => $search,
            'inHouse' => $tab === 'in_house' ? $this->queue->inHouse($request->user(), $filters) : [],
            // Outsource tab: approved Outsource jobs (and jobs of the earlier flow waiting for their details).
            'outsource' => $tab === 'outsource' ? $this->queue->outsource($request->user(), false, $filters) : [],
            'counts' => $this->queue->approvedCounts($request->user()),
        ]);
    }

    /** Rework: correction rounds sent to the Designers (Livewire: Operations\ReworkJobs). */
    public function rework(): View
    {
        return view('operations.rework');
    }

    public function outsourceTasks(Request $request): View
    {
        return view('operations.outsource-tasks', ['rows' => $this->queue->outsource($request->user(), false)]);
    }

    public function outsourceDetails(Request $request, string $printJobId): View
    {
        $task = $this->submissions->findFor($request->user(), $printJobId);
        abort_if($task === null || $task->printing_method !== 'outsource'
            || ! in_array($task->operationsStage(), ['outsource_details_pending', 'outsource_pending'], true), 404);

        return view('operations.outsource-details', ['task' => $task]);
    }
}
