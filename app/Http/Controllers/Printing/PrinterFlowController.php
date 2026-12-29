<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\PrintingAllocation;
use App\Models\PrintingCollection;
use App\Services\Operations\PrintQueueService;
use App\Services\Printing\CollectionService;
use App\Services\Printing\JobStatus;
use App\Services\Printing\PrintingWorkflowService;
use App\Services\Printing\ShiftScheduleService;
use App\Support\Printing\PrintingSetup;
use App\Support\Printing\PrintingVoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Printing Operator: the printing actions inside the job popup on the Printing calendar
 * (Start, Pause with its reason and shift hand-over, Resume, Printing Complete, Collection entry).
 * Each step is a fragment the popup loads in place. Every rule stays in the existing services:
 * PrintingWorkflowService (start / pause / resume / complete) and CollectionService (submit, confirm,
 * discard); this controller only shows their forms and passes the typed values on. A refused action
 * shows its step again with the reason (status 422) and changes nothing.
 */
class PrinterFlowController extends Controller
{
    private const MESSAGES = ['start' => 'Printing started.', 'stop' => 'Printing paused.', 'resume' => 'Printing resumed.', 'complete' => 'Printing completed.'];

    public function __construct(private readonly PrintQueueService $queue, private readonly PrintingWorkflowService $workflow, private readonly CollectionService $collections) {}

    /** One step: start, pause, complete or collect. */
    public function step(Request $request, string $printJobId, string $step): Response|RedirectResponse
    {
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }
        [$task, $allocation] = $this->job($request, $printJobId);

        return $step === 'collect' ? $this->collectStep($request, $task, $allocation, [], 200, $request->boolean('edit')) : $this->stepView($request, $task, $allocation, $step);
    }

    /** Start, Pause (stop), Resume or Printing Complete, through PrintingWorkflowService. */
    public function operate(Request $request, string $printJobId, string $action): JsonResponse|Response|RedirectResponse
    {
        [$task, $allocation] = $this->job($request, $printJobId);
        $user = $request->user();
        try {
            match ($action) {
                'start' => $this->workflow->start($task, $user),
                'stop' => $this->pause($request, $task),
                'resume' => $this->workflow->resume($task, $user),
                'complete' => $this->workflow->complete($task, $user, $request->only(['printed_quantity', 'printed_sq_ft', 'printed_rows', 'completion_remarks'])),
            };
        } catch (ValidationException $e) {
            if (! $request->ajax()) {
                throw $e;
            }
            $step = ['stop' => 'pause', 'resume' => 'start'][$action] ?? $action;

            return $this->stepView($request, $task, $this->allocationOf($task), $step, collect($e->errors())->flatten()->all(), 422);
        }

        return $this->done($request, $task, self::MESSAGES[$action]);
    }

    /** Pause with its reason and an optional voice note (the note is kept on the pause record). */
    private function pause(Request $request, DesignTask $task): PrintingAllocation
    {
        $file = PrintingVoice::validated($request->file('voice_note'));
        $stored = $file ? PrintingVoice::store($file, 'pause/'.$task->task_id) : null;
        try {
            return $this->workflow->pause($task, $request->user(), $request->only(['reason_key', 'reason', 'hand_over_to']) + ['voice' => $stored]);
        } catch (\Throwable $e) {
            PrintingVoice::forget($stored); // the pause was not saved: its recording is not kept either
            throw $e;
        }
    }

    /**
     * Collection entry: Submit (saved for this operator), then the Confirm screen inside the popup. With "entry"
     * (Edit on the Confirm screen) the operator's own unconfirmed entry is changed instead; allowed until Confirm.
     */
    public function collect(Request $request, string $printJobId): Response|RedirectResponse
    {
        [$task, $allocation] = $this->job($request, $printJobId);
        $input = [
            'task_id' => $task->task_id,
            'employee_name' => is_string($v = $request->input('employee_name')) ? $v : null,
            'employee_id' => is_string($v = $request->input('employee_id')) ? $v : null,
            'status' => is_string($v = $request->input('status')) ? $v : null,
            'items' => is_array($v = $request->input('items')) ? array_values($v) : null,
            'remark' => is_string($v = $request->input('remark')) ? $v : null,
            'voice' => $request->file('voice_note'),
            'voice_remove' => $request->boolean('voice_remove'),
        ];
        $editing = filter_var($request->input('entry'), FILTER_VALIDATE_INT) ?: null;
        try {
            $entry = $editing
                ? $this->collections->edit($request->user(), PrintingCollection::query()->findOrFail($editing), $input) // the service checks the owner and that it is not confirmed
                : $this->collections->submit($request->user(), $input);
        } catch (ValidationException $e) {
            if (! $request->ajax()) {
                throw $e;
            }

            return $this->collectStep($request, $task, $allocation, collect($e->errors())->flatten()->all(), 422, $editing !== null);
        }
        if (! $request->ajax()) {
            return redirect()->route('printing.calendar');
        }

        return $this->entryView($task, $entry->fresh());
    }

    /** Confirm the submitted entry (locked for good), or Discard it (nothing saved). */
    public function entry(Request $request, string $printJobId, PrintingCollection $entry, string $action): JsonResponse|Response|RedirectResponse
    {
        [$task, $allocation] = $this->job($request, $printJobId);
        try {
            if ($action === 'confirm') {
                $entry = $this->collections->confirm($request->user(), $entry);
                $message = $entry->task->task_id.' is saved as '.JobStatus::handover($entry->statusLabel()).' to Employee ID: '.$entry->employee_id.', Employee Name: '.$entry->employee_name.'.';
            } else {
                $this->collections->discard($request->user(), $entry);
                $message = 'The entry was discarded. Nothing was saved.';
            }
        } catch (ValidationException $e) {
            if (! $request->ajax()) {
                throw $e;
            }
            $draft = $this->collections->draftOf($request->user());

            return $draft ? $this->entryView($draft->task, $draft, collect($e->errors())->flatten()->all(), 422)
                : $this->collectStep($request, $task, $allocation, collect($e->errors())->flatten()->all(), 422);
        }

        return $this->done($request, $task, $message);
    }

    private function stepView(Request $request, DesignTask $task, ?PrintingAllocation $allocation, string $step, array $problems = [], int $status = 200): Response
    {
        $user = $request->user();

        return response()->view('printing.operator.popup.'.$step, [
            'task' => $task,
            'status' => JobStatus::forOperator(JobStatus::of($task, $allocation)),
            'allocation' => $allocation,
            'problems' => $problems,
            'old' => $request->only(['reason_key', 'reason', 'hand_over_to', 'printed_quantity', 'printed_sq_ft', 'printed_rows', 'completion_remarks']),
            'plan' => PrintingWorkflowService::plan($task),
            'pauseReasons' => PrintingWorkflowService::PAUSE_REASONS,
            // "Shift time over" opens only after this operator's shift has ended (the service checks it again).
            'shiftOver' => $step === 'pause' ? app(ShiftScheduleService::class)->shiftOver($user) : null,
            'printers' => $step === 'pause' ? PrintingWorkflowService::otherPrinters($user) : [],
        ], $status);
    }

    private function collectStep(Request $request, DesignTask $task, ?PrintingAllocation $allocation, array $problems = [], int $status = 200, bool $edit = false): Response
    {
        abort_unless(PrintingSetup::collections(), 404);
        // One open entry per operator: it is confirmed or discarded before another one is made.
        $draft = $this->collections->draftOf($request->user());
        // Edit: the form again with the entry as it was submitted (only this operator's open entry of this job).
        $edit = $edit && $draft && $draft->design_task_id === $task->id;
        if ($draft && $problems === [] && ! $edit) {
            return $this->entryView($draft->task, $draft);
        }
        $old = $request->only(['employee_name', 'employee_id', 'status', 'items', 'remark']);
        if ($edit && $problems === []) {
            $old = ['employee_name' => $draft->employee_name, 'employee_id' => $draft->employee_id, 'status' => $draft->status,
                'items' => array_map(fn ($i) => (string) $i['row'], (array) $draft->collected_items),
                'remark' => $draft->remarks];
        }

        return response()->view('printing.operator.popup.collect', [
            'task' => $task,
            'status' => JobStatus::forOperator(JobStatus::of($task, $allocation)),
            'allocation' => $allocation,
            'problems' => $problems,
            'old' => $old,
            'editing' => $edit ? $draft : null,
            'checklist' => $this->collections->checklist($task),
            'collector' => $this->collections->collectorFor($task),
            'statuses' => PrintingCollection::STATUSES,
        ], $status);
    }

    private function entryView(DesignTask $task, PrintingCollection $entry, array $problems = [], int $status = 200): Response
    {
        return response()->view('printing.operator.popup.entry', [
            'task' => $task,
            'status' => JobStatus::forOperator(JobStatus::of($task, $this->allocationOf($task))),
            'entry' => $entry,
            'problems' => $problems,
        ], $status);
    }

    /** Saved: the popup goes back to the Job Overview with the message (the calendar refreshes behind it). */
    private function done(Request $request, DesignTask $task, string $message): JsonResponse|RedirectResponse
    {
        return $request->ajax()
            ? response()->json(['ok' => true, 'message' => $message, 'overview' => route('printing.job.panel', $task->task_id)])
            : redirect()->route('printing.calendar')->with('printing_status', $message);
    }

    /** The job and its live allocation; a job without a machine has no printing actions (404). */
    private function job(Request $request, string $printJobId): array
    {
        $task = $this->queue->approvedTask($request->user(), $printJobId) ?? abort(404);
        $allocation = $this->allocationOf($task) ?? abort(404);

        return [$task, $allocation];
    }

    private function allocationOf(DesignTask $task): ?PrintingAllocation
    {
        return PrintingAllocation::query()->live()->with(PrintingSetup::collections() ? ['collections'] : [])->where('design_task_id', $task->id)->first();
    }
}
