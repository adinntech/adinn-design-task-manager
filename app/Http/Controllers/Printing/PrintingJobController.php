<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\SubmissionFileController;
use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\SubmissionOverview;
use App\Services\Printing\MachineCatalog;
use App\Services\Printing\PrintingReportService;
use App\Services\Printing\PrintingWorkflowService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * One approved job for the Printing Team: overview, the latest approved design file, and the actions
 * of the signed-in role. A job the user may not see (not approved, or for an operator: no machine
 * yet, or Outsource) is a 404. The review checklist and remarks stay with the Operational Team.
 */
class PrintingJobController extends Controller
{
    public function __construct(private readonly PrintQueueService $queue, private readonly PrintingWorkflowService $workflow) {}

    public function show(Request $request, string $printJobId, SubmissionOverview $overview, OutsourceDetailsService $outsource, MachineCatalog $machines, PrintingReportService $reports): View
    {
        $task = $this->approved($request, $printJobId);
        $allocation = PrintingAllocation::query()->live()->with(['events', 'starter:id,name', 'completer:id,name'])->where('design_task_id', $task->id)->first();
        $manager = $request->user()->role === 'printing_manager';
        $timeline = $reports->timeline($task);
        $canAssign = $manager && $task->printing_method === 'in_house' && in_array($allocation->status ?? 'none', ['none', 'ready', 'stopped'], true);

        return view('printing.show', [
            'row' => $this->queue->approvedRow($request->user(), $task),
            'job' => $overview->jobInformation($task),
            'design' => $overview->designDetails($task, $outsource->verifiedCycle($task)),
            'delivery' => $overview->campaignDelivery($task),
            'links' => $overview->externalLinks($task),
            // BD Attachments grouped by field (as on the BD task page), served through the Printing file route.
            'bdGroups' => $overview->referenceGroups($task, fn (array $f) => [
                'download_url' => route('printing.job.file', [$task->task_id, 'reference', $f['index']]),
                'preview_url' => route('printing.job.file', [$task->task_id, 'reference', $f['index'], 'mode' => 'preview']),
            ]),
            'allocation' => $allocation,
            'durations' => $allocation?->started_at ? $reports->durations($allocation) : null,
            'pauses' => $allocation ? $reports->pauses($allocation) : [],
            'pauseReasons' => PrintingWorkflowService::PAUSE_REASONS,
            // "Shift time over" only after this operator's shift has ended (the server checks it again on Pause).
            'shiftOver' => $manager ? null : app(\App\Services\Printing\ShiftScheduleService::class)->shiftOver($request->user()),
            'printers' => $manager ? [] : PrintingWorkflowService::otherPrinters($request->user()),
            'timeline' => $timeline,
            'routeConfirmed' => $timeline->whereIn('action', ['route_confirmed', 'route_changed'])->isNotEmpty(),
            'moved' => $timeline->firstWhere('action', 'route_changed'),
            'machines' => $canAssign ? $machines->optionsFor($task) : [],
            'manager' => $manager,
            'plan' => PrintingWorkflowService::plan($task),
            // Printing Manager: the whole job as steps (Designer Submitted ... Collected).
            'jobSteps' => $manager ? app(\App\Services\Operations\OperationsHeadMonitor::class)->steps($task, app(\App\Services\Operations\SubmissionReviewService::class), $allocation) : null,
        ]);
    }

    /** kind: creative (approved version only), reference (a BD attachment; ?mode=preview plays audio), design (Outsource design file), po (document the Printing Manager attached). */
    public function file(Request $request, string $printJobId, string $kind, int $index, SubmissionFileController $files): Response
    {
        $task = $this->approved($request, $printJobId);

        if ($kind === 'creative') {
            abort_unless(collect($this->queue->approvedFilesOf($task))->contains('index', $index), 404);

            return $files->creative($request, $task->task_id, $index, 'download');
        }
        if ($kind === 'reference') {
            return $files->reference($request, $task->task_id, $index, $request->query('mode') === 'preview' ? 'preview' : 'download', app(\App\Services\TaskAttachmentCatalog::class));
        }
        abort_unless($request->user()->role === 'printing_manager', 404);
        abort_if($kind === 'po' && ! PrintingEvent::query()->where('design_task_id', $task->id)->where('action', 'route_changed')->exists(), 404);

        return $files->outsource($request, $task->task_id, $kind, $index);
    }

    public function allocate(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        // The number of passes is required with the machine (3 or 4).
        $allocation = $this->workflow->allocate($task, $request->user(), $this->input($request, 'machine'), $this->input($request, 'note'), $this->input($request, 'passes') ?? '');

        return redirect()->route('printing.jobs.index')->with('printing_status', $this->ref($task).' is allocated to '.$allocation->machineName().' ('.$allocation->passesLabel().'). Both operators can see it now.');
    }

    public function reallocate(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $allocation = $this->workflow->reallocate($task, $request->user(), $this->input($request, 'machine'), $this->input($request, 'note'), $this->input($request, 'passes'));

        return $this->back($task, 'The job is now on '.$allocation->machineName().'.');
    }

    public function confirmRoute(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $this->workflow->confirmOutsourceRoute($task, $request->user());

        return redirect()->route('printing.outsource.index')->with('printing_status', $this->ref($task).': the Outsource route is confirmed.');
    }

    public function outsourceForm(Request $request, string $printJobId): View|RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $allocation = PrintingAllocation::query()->live()->where('design_task_id', $task->id)->first();
        if ($task->printing_method !== 'in_house' || ($allocation && $allocation->status !== 'ready')) {
            return $this->back($task);
        }

        return view('printing.outsource-form', [
            'row' => $this->queue->approvedRow($request->user(), $task),
            'reasons' => OperationsOutsourceJob::PRINTING_REASONS,
            'types' => PrintingWorkflowService::DOCUMENT_TYPES,
            'vendors' => app(OutsourceDetailsService::class)->vendors(),
        ]);
    }

    public function outsource(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $this->workflow->routeToOutsource($task, $request->user(), $request->only(['outsource_reason', 'vendor_code', 'vendor_name', 'vendor_contact', 'vendor_address', 'zoho_url', 'outsource_deadline']), $request->file('zoho_document'));

        return redirect()->route('printing.outsource.index', ['tab' => 'printing'])->with('printing_status', $this->ref($task).' is moved to Printing Team Outsource.');
    }

    /** Printing Operator: start, stop, resume, complete. */
    public function operate(Request $request, string $printJobId, string $action): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $user = $request->user();
        match ($action) {
            'start' => $this->workflow->start($task, $user),
            'stop' => $this->workflow->pause($task, $user, $request->only(['reason_key', 'reason', 'hand_over_to'])),
            'resume' => $this->workflow->resume($task, $user),
            'complete' => $this->workflow->complete($task, $user, $request->only(['printed_quantity', 'printed_sq_ft', 'printed_rows', 'completion_remarks'])),
        };

        return $this->back($task, ['start' => 'Printing started.', 'stop' => 'Printing paused.', 'resume' => 'Printing resumed.', 'complete' => 'Printing completed. The job is in Printing History.'][$action]);
    }

    private function approved(Request $request, string $printJobId): DesignTask
    {
        return $this->queue->approvedTask($request->user(), $printJobId) ?? abort(404);
    }

    private function input(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : null;
    }

    private function back(DesignTask $task, ?string $message = null): RedirectResponse
    {
        $redirect = redirect()->route('printing.job.show', $task->task_id);

        return $message ? $redirect->with('printing_status', $message) : $redirect;
    }

    private function ref(DesignTask $task): string
    {
        return $task->print_id ?: $task->task_id;
    }
}
