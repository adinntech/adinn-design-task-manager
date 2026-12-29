<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\SubmissionOverview;
use App\Services\Printing\AllocationFlow;
use App\Services\Printing\JobStatus;
use App\Services\Printing\PrintingWorkflowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Printing Manager: machine allocation inside the job popup on the Printing calendar.
 * Machine Selection -> (Machine Queue) -> Number of Passes -> Allocation Confirmation -> Confirm.
 * Each step is a fragment the popup loads in place (the calendar never reloads); the job, machine and
 * passes travel in the address, so Back never loses them. Opening a step address outside the popup goes
 * to the calendar. Saving goes through PrintingWorkflowService::allocate, which checks everything again
 * inside a lock and refuses a second live allocation.
 */
class AllocationFlowController extends Controller
{
    public function __construct(private readonly PrintQueueService $queue, private readonly AllocationFlow $flow) {}

    /** Machine Selection. */
    public function select(Request $request, string $printJobId): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }
        $task = $this->task($request, $printJobId);
        $allocation = $this->allocationOf($task);
        $specs = $this->flow->specs($task);
        $machines = $this->flow->machines($task, $specs);

        return response()->view('printing.allocation.popup.machines', [
            'task' => $task,
            'status' => JobStatus::of($task, $allocation),
            'allocation' => $allocation,
            'machines' => $machines,
            'recommended' => $this->flow->recommend($machines), // a suggestion only: nothing is selected for the Printing Manager
            'blockers' => $allocation ? [] : $this->flow->blockers($task, $specs),
        ]);
    }

    /** Machine Queue Details: the active (not completed, not cancelled) jobs of one machine. */
    public function queue(Request $request, string $machine): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }
        $config = config("printing.machines.{$machine}") ?? abort(404);
        $task = $this->task($request, is_string($request->query('job')) ? $request->query('job') : '');
        $card = $this->flow->machines($task, $this->flow->specs($task))[$machine] ?? abort(404);

        return response()->view('printing.allocation.popup.queue', [
            'task' => $task,
            'status' => JobStatus::of($task, $this->allocationOf($task)),
            'machine' => $card,
            'jobs' => $this->flow->queueOf($machine),
        ]);
    }

    /** Number of Passes for the selected machine. */
    public function passes(Request $request, string $printJobId): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }
        $task = $this->task($request, $printJobId);
        [, $machine, , $errors] = $this->checked($task, $request->query('machine'), 1);
        if ($errors) {
            return $this->problem($task, $errors);
        }

        return response()->view('printing.allocation.popup.passes', [
            'task' => $task,
            'status' => JobStatus::of($task, null),
            'machine' => $machine,
            'passes' => $this->passesOf($request->query('passes')) ?? 1, // 1 by default, 1 to 10 (PrintingAllocation::PASSES)
        ]);
    }

    /** Allocation Confirmation: everything that will be saved, checked again. */
    public function summary(Request $request, string $printJobId, SubmissionOverview $overview, OutsourceDetailsService $outsource): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }
        $task = $this->task($request, $printJobId);
        [$specs, $machine, $passes, $errors] = $this->checked($task, $request->query('machine'), $request->query('passes'));
        if ($errors) {
            return $this->problem($task, $errors);
        }
        $row = $this->queue->approvedRow($request->user(), $task);
        $all = $overview->jobInformation($task) + $overview->designDetails($task, $outsource->verifiedCycle($task)) + $overview->campaignDelivery($task);

        return response()->view('printing.allocation.popup.confirm', [
            'task' => $task,
            'status' => JobStatus::of($task, null),
            'machine' => $machine,
            'passes' => $passes,
            'printing' => [
                'Media Type' => $row['media_type_label'] ?? null,
                'Print Type' => $all['Print Type'] ?? null,
                'Width' => $all['Width'] ?? null,
                'Height' => $all['Height'] ?? null,
                'Quantity' => $all['Quantity'] ?? null,
                'Total Sq. Ft.' => $specs['total_sq_ft'] !== null ? \App\Support\Printing\Duration::number($specs['total_sq_ft']) : ($row['sq_ft'] ?? null),
            ],
            // The allocation workflow asks how a job wider than the machine will be printed (MachineCatalog level "bad").
            'needsNote' => (app(\App\Services\Printing\MachineCatalog::class)->optionsFor($task)[$machine['key']]['level'] ?? 'ok') === 'bad',
            'warnings' => $machine['notes'],
            // What the allocation saves as its planned Sq. Ft. (PrintingWorkflowService::allocate).
            'newSqFt' => $task->print_sq_ft !== null ? (float) $task->print_sq_ft : null,
        ]);
    }

    /** Confirm Allocation: recheck, save with the existing allocation workflow, then the popup returns to the Job Overview. */
    public function confirm(Request $request, string $printJobId, PrintingWorkflowService $workflow): JsonResponse|Response|RedirectResponse
    {
        $task = $this->task($request, $printJobId);
        [, $machine, $passes, $errors] = $this->checked($task, $request->input('machine'), $request->input('passes'));
        if (! $errors) {
            try {
                $note = is_string($request->input('note')) ? $request->input('note') : null;
                $allocation = $workflow->allocate($task, $request->user(), $machine['key'], $note, $passes);
            } catch (ValidationException $e) {
                $errors = collect($e->errors())->flatten()->all();
            }
        }
        if ($errors) {
            return $request->ajax() ? $this->problem($task, $errors) : redirect()->route('printing.calendar')->withErrors($errors);
        }

        $message = ($task->print_id ?: $task->task_id).' is allocated to '.$allocation->machineName().' ('.$passes.' '.($passes === 1 ? 'Pass' : 'Passes').'). It is now in the machine queue of the Printing Operators.';

        return $request->ajax()
            ? response()->json(['ok' => true, 'message' => $message, 'overview' => route('printing.job.panel', $task->task_id)])
            : redirect()->route('printing.calendar')->with('printing_status', $message);
    }

    /** Move to Outsource (no machine allocated yet): the vendor and Zoho PO details, then a review inside the popup. */
    public function outsourceForm(Request $request, string $printJobId): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }

        return $this->outsourceView($this->task($request, $printJobId));
    }

    /** Saves with PrintingWorkflowService::routeToOutsource (it checks the role, the route and the details again inside a lock). */
    public function outsource(Request $request, string $printJobId, PrintingWorkflowService $workflow): JsonResponse|Response|RedirectResponse
    {
        $task = $this->task($request, $printJobId);
        if ($this->allocationOf($task)) {
            return $this->outsourceView($task, ['route' => ['A machine is already allocated to this job. Move it to Outsource only before a machine is allocated.']], $request->except('zoho_document'), 422);
        }
        try {
            $job = $workflow->routeToOutsource($task, $request->user(), $request->only(['outsource_reason', 'vendor_name', 'vendor_contact', 'vendor_address', 'zoho_url', 'outsource_deadline']), $request->file('zoho_document'));
        } catch (ValidationException $e) {
            return $request->ajax() ? $this->outsourceView($task, $e->errors(), $request->except('zoho_document'), 422) : redirect()->route('printing.calendar')->withErrors($e->errors());
        }
        $message = ($task->print_id ?: $task->task_id).' is moved to Outsource ('.$job->vendor_name.'). Reason: '.$job->reasonLabel().'.';

        return $request->ajax()
            ? response()->json(['ok' => true, 'message' => $message, 'overview' => route('printing.job.panel', $task->task_id)])
            : redirect()->route('printing.calendar')->with('printing_status', $message);
    }

    private function outsourceView(DesignTask $task, array $errors = [], array $old = [], int $status = 200): Response
    {
        $allocation = $this->allocationOf($task);

        return response()->view('printing.allocation.popup.outsource', [
            'task' => $task,
            'status' => JobStatus::of($task, $allocation),
            'allocation' => $allocation,
            'inHouse' => $task->printing_method === 'in_house',
            'reasons' => \App\Models\OperationsOutsourceJob::PRINTING_REASONS,
            'types' => PrintingWorkflowService::DOCUMENT_TYPES,
            'fail' => collect($errors)->map(fn ($m) => (array) $m)->all(),
            'old' => $old,
        ], $status);
    }

    /**
     * The job's specs, the machine and the passes, or the reasons the allocation cannot go ahead.
     *
     * @return array{0: ?array, 1: ?array, 2: ?int, 3: array<int, string>}
     */
    private function checked(DesignTask $task, mixed $machineKey, mixed $passes): array
    {
        $specs = $this->flow->specs($task);
        if ($blockers = $this->flow->blockers($task, $specs)) {
            return [$specs, null, null, $blockers];
        }
        $machine = is_string($machineKey) ? ($this->flow->machines($task, $specs)[$machineKey] ?? null) : null;
        if (! $machine) {
            return [$specs, null, null, ['Select a machine.']];
        }
        if (! $machine['eligible']) {
            return [$specs, $machine, null, array_map(fn ($p) => $machine['name'].': '.$p, $machine['problems'])];
        }
        $count = $this->passesOf($passes);
        if ($count === null) {
            return [$specs, $machine, null, ['Select 1 to '.max(PrintingAllocation::PASSES).' passes.']];
        }

        return [$specs, $machine, $count, []];
    }

    /** The step that explains why the allocation cannot go ahead (status 422). */
    private function problem(DesignTask $task, array $errors): Response
    {
        return response()->view('printing.allocation.popup.problem', [
            'task' => $task,
            'status' => JobStatus::of($task, $this->allocationOf($task)),
            'reasons' => array_values($errors),
        ], 422);
    }

    private function allocationOf(DesignTask $task): ?PrintingAllocation
    {
        return PrintingAllocation::query()->live()->where('design_task_id', $task->id)->first();
    }

    private function passesOf(mixed $value): ?int
    {
        $n = filter_var($value, FILTER_VALIDATE_INT);

        return in_array($n, PrintingAllocation::PASSES, true) ? $n : null;
    }

    private function task(Request $request, string $printJobId): DesignTask
    {
        return $printJobId !== '' ? ($this->queue->approvedTask($request->user(), $printJobId) ?? abort(404)) : abort(404);
    }
}
