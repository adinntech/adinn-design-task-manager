<?php

namespace App\Http\Controllers\OperationsHead;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsHeadMonitor;
use App\Services\Operations\OperationsHeadService;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\SubmissionReviewService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Operations Head (role operations_head): monitors every job handed over to the Operational Team, in
 * every vertical, read only. Its only actions are Hold / Release and the permanent Reject, re-checked
 * in OperationsHeadService.
 */
class OperationsHeadController extends Controller
{
    public function __construct(
        private readonly OperationsHeadMonitor $monitor,
        private readonly OperationsHeadService $control,
        private readonly IncomingSubmissionService $submissions,
        private readonly PrintQueueService $queue,
    ) {}

    public function dashboard(Request $request): View
    {
        $rows = $this->active($request->user());

        return view('operations-head.dashboard', [
            'counts' => $this->monitor->counts($rows),
            'statuses' => array_filter(OperationsHeadMonitor::STATUSES, fn ($s) => $s['card']),
            'recent' => $rows->take(8)->values(),
            'rejectedCount' => $this->monitor->rows($request->user())->where('status.key', 'rejected')->count(),
        ]);
    }

    /** Every job except the rejected ones (they have their own page). */
    public function jobs(Request $request): View
    {
        $filters = $this->filters($request);
        $all = $this->active($request->user());

        return view('operations-head.jobs', [
            'jobs' => $this->monitor->paginate($this->monitor->filter($all, $filters), (int) $request->query('page', 1), route('ops-head.jobs.index'), array_filter($filters)),
            'filters' => $filters,
            'counts' => $this->monitor->counts($all),
            'statuses' => array_diff_key(OperationsHeadMonitor::STATUSES, ['rejected' => 1]),
            'stages' => OperationsHeadMonitor::STAGES,
            'verticals' => User::OPERATION_VERTICALS,
            'methods' => DesignTask::PRINTING_METHODS,
        ]);
    }

    /** Jobs approved for In-house printing: with the Printing Team. */
    public function printingJobs(Request $request): View
    {
        $filters = $this->filters($request);
        $all = $this->active($request->user())->filter(fn ($r) => PrintQueueService::destination($r['task']) === 'in_house')->values();
        $allocations = $this->queue->allocations($all->pluck('task'));
        $all = $all->map(fn ($r) => $r + ['machine' => $allocations->get($r['task']->id)?->machineName()]);

        return view('operations-head.printing', [
            'jobs' => $this->monitor->paginate($this->monitor->filter($all, $filters), (int) $request->query('page', 1), route('ops-head.printing.index'), array_filter($filters)),
            'filters' => $filters,
            'counts' => $this->monitor->counts($all),
            'statuses' => array_intersect_key(OperationsHeadMonitor::STATUSES, array_flip(['yet_to_print', 'hold', 'printed', 'partially_collected', 'collected'])),
            'verticals' => User::OPERATION_VERTICALS,
        ]);
    }

    /** Outsource jobs in two tabs: moved by the Printing Team, or approved as Outsource by the Operational Team. */
    public function outsourceJobs(Request $request): View
    {
        $search = $this->text($request, 'search');
        $rows = collect($this->queue->outsource($request->user(), false, $search !== '' ? ['search' => $search] : []));
        $moved = PrintingEvent::query()->whereIn('design_task_id', $rows->pluck('id'))->where('action', 'route_changed')->get()->keyBy('design_task_id');
        [$printing, $operations] = $rows->map(fn ($r) => $r + ['moved' => $moved->get($r['id'])])->partition(fn ($r) => $r['moved'] !== null);
        $tab = $request->query('tab') === 'printing' ? 'printing' : 'operations';
        $list = ($tab === 'printing' ? $printing : $operations)->values();
        $tasks = DesignTask::query()->whereIn('id', $list->pluck('id'))->get()->keyBy('id');

        return view('operations-head.outsource', [
            'tab' => $tab,
            'rows' => $list->map(fn ($r) => $r + ['held' => $tasks->get($r['id'])?->isHeldByHead() ?? false])->all(),
            'counts' => ['operations' => $operations->count(), 'printing' => $printing->count()],
            'search' => $search,
        ]);
    }

    /** Jobs the Head rejected: only here, nowhere else in the application. */
    public function rejected(Request $request): View
    {
        $search = $this->text($request, 'search');
        $rows = $this->monitor->rows($request->user())->where('status.key', 'rejected')
            ->when($search !== '', fn ($c) => $this->monitor->filter($c, ['search' => $search, 'vertical' => '', 'stage' => '', 'status' => '', 'method' => '']))
            ->sortByDesc(fn ($r) => $r['task']->head_control_at?->getTimestamp() ?? 0)->values();
        $names = User::query()->whereIn('id', $rows->map(fn ($r) => $r['task']->head_control_by)->filter()->unique())->pluck('name', 'id');

        return view('operations-head.rejected', ['rows' => $rows, 'names' => $names, 'search' => $search]);
    }

    public function show(Request $request, string $printJobId, SubmissionReviewService $reviews): View
    {
        $task = $this->task($request, $printJobId);
        $task->loadMissing(['designer:id,name', 'assigner:id,name', 'headController:id,name']);
        $allocation = $this->monitor->allocation($task);

        return view('operations-head.show', [
            'task' => $task,
            'printId' => IncomingSubmissionService::printIdOf($task),
            'allocation' => $allocation,
            'status' => $this->monitor->status($task, $allocation),
            'stage' => $this->monitor->stage($task, $allocation),
            'timeline' => $this->monitor->steps($task, $reviews, $allocation),
            'checklists' => $this->monitor->checklists($task),
            'canControl' => $this->control->canControl($task, $allocation),
            'verticalLabel' => IncomingSubmissionService::verticalLabel($task->vertical),
        ]);
    }
    public function hold(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->task($request, $printJobId);
        $this->control->hold($task, $request->user(), $this->input($request, 'reason'));

        return $this->back($task, 'The job is On Hold. It cannot continue until you release it.');
    }

    public function release(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->task($request, $printJobId);
        $this->control->release($task, $request->user());

        return $this->back($task, 'The job is released. It continues from where it was.');
    }

    public function reject(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->task($request, $printJobId);
        $this->control->reject($task, $request->user(), $this->input($request, 'reject_reason'), $request->input('reject_confirm'));

        return $this->back($task, 'The job is rejected permanently.');
    }

    private function active(User $head)
    {
        return $this->monitor->rows($head)->reject(fn ($r) => $r['status']['key'] === 'rejected')->values();
    }

    /** @return array{search: string, vertical: string, stage: string, status: string, method: string} */
    private function filters(Request $request): array
    {
        return [
            'search' => $this->text($request, 'search'),
            'vertical' => $this->pick($request, 'vertical', array_keys(User::OPERATION_VERTICALS)),
            'stage' => $this->pick($request, 'stage', array_keys(OperationsHeadMonitor::STAGES)),
            'status' => $this->pick($request, 'status', array_keys(OperationsHeadMonitor::STATUSES)),
            'method' => $this->pick($request, 'method', array_keys(DesignTask::PRINTING_METHODS)),
        ];
    }

    private function task(Request $request, string $printJobId): DesignTask
    {
        return $this->submissions->findFor($request->user(), $printJobId) ?? abort(404);
    }

    private function back(DesignTask $task, string $message): RedirectResponse
    {
        return redirect()->route('ops-head.jobs.show', $task->task_id)->with('head_status', $message);
    }

    private function input(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : null;
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key, '');

        return is_string($value) ? mb_substr(trim($value), 0, 100) : '';
    }

    private function pick(Request $request, string $key, array $allowed): string
    {
        $value = $this->text($request, $key);

        return in_array($value, $allowed, true) ? $value : '';
    }
}
