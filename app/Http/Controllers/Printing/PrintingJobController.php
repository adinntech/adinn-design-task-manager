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

    /**
     * Printing Manager's calendar: the job popup (overview, current stage, printing file, machine
     * allocation, production, collection, history), read only, from the job's own records. Anything
     * not recorded is shown as "Not recorded". The actions stay on the job page ("Open Job").
     */
    public function panel(Request $request, string $printJobId, SubmissionOverview $overview, OutsourceDetailsService $outsource, PrintingReportService $reports, \App\Services\Printing\AllocationFlow $flow): View
    {
        // A Printing Operator opens a job only once a machine is allocated (IncomingSubmissionService::scopeFor). The one
        // exception is this popup on their calendar: a job with no machine yet shows only the read-only waiting screen below.
        $task = $this->queue->approvedTask($request->user(), $printJobId) ?? ($request->user()->role === 'printer' ? $this->queue->approvedTask($request->user(), $printJobId, true) : null) ?? abort(404);
        $collections = \App\Support\Printing\PrintingSetup::collections();
        $allocation = PrintingAllocation::query()->live()->with(array_merge(['events', 'starter:id,name', 'completer:id,name'], $collections ? ['collections'] : []))
            ->where('design_task_id', $task->id)->first();
        // Printing Operator before a machine is allocated: the job details read only, no printing actions
        // (job-overview shows "waiting"; every print action still needs an allocated machine, PrinterFlowController).
        $row = $this->queue->approvedRow($request->user(), $task, ! $allocation && $request->user()->role === 'printer');
        $cycle = $outsource->verifiedCycle($task);
        $all = $overview->jobInformation($task) + $overview->designDetails($task, $cycle) + $overview->campaignDelivery($task);
        $events = $allocation ? $allocation->events->sortBy(fn ($e) => [$e->created_at->getTimestamp(), $e->id])->values() : collect();
        $names = \App\Models\User::query()->whereIn('id', array_filter([$allocation?->allocated_by]))->pluck('name', 'id');
        $status = \App\Services\Printing\JobStatus::of($task, $allocation);
        $inHouse = $row['method'] === 'In-house';
        $attachments = array_values($task->printing_attachments ?? []);

        // Collection: the Print Details items each confirmed entry collected.
        $checklist = $collections && $allocation ? app(\App\Services\Printing\CollectionService::class)->checklist($task) : null;
        $entries = $collections && $allocation ? $allocation->collections : collect();
        $printedQty = $allocation?->printed_quantity;
        $countOf = fn ($entry) => count((array) $entry->collected_items);
        $hasItems = $checklist && $checklist['total'] > 0;
        $collected = $hasItems ? $checklist['collected'] : ($entries->contains('status', 'full') ? $printedQty : null);

        // Printing specifications: only the Print Details extracted from the final printing file (designer module).
        $specs = $inHouse ? $flow->specs($task) : null;

        // The job popup on the Printing calendar: the Printing Manager allocates, the Printing Operator prints and records collections.
        $operator = $request->user()->role === 'printer';
        // Printing Operator: "handed over" instead of "collected" in the labels (the records are the same).
        $words = fn (array $list) => $operator ? array_map(fn ($s) => is_array($s) ? array_map(fn ($v) => is_string($v) ? \App\Services\Printing\JobStatus::handover($v) : $v, $s) : $s, $list) : $list;

        return view('printing.partials.job-overview', [
            'task' => $task,
            'operator' => $operator,
            'journey' => $words($inHouse ? $this->journey($cycle, $allocation, $events, $names, $status) : []),
            'specs' => $specs,
            'blockers' => ! $operator && $inHouse && ! $allocation ? $flow->blockers($task, $specs) : [],
            'allocateUrl' => ! $operator && $inHouse && ! $allocation ? route('printing.allocation.select', $task->task_id) : null,
            'fileRows' => $flow->file($task),
            'row' => $row,
            'all' => $all,
            'status' => $operator ? \App\Services\Printing\JobStatus::forOperator($status) : $status,
            'inHouse' => $inHouse,
            'allocation' => $allocation,
            'plan' => PrintingWorkflowService::plan($task),
            'durations' => $allocation?->started_at ? $reports->durations($allocation) : null,
            'pauses' => $allocation ? $reports->pauses($allocation) : [],
            'stages' => $words($inHouse ? $this->stages($task, $allocation, $cycle, $events, $names, $status) : $this->vendorStages($task, $row, $cycle)),
            'queue' => $this->queuePosition($allocation),
            'machine' => $allocation ? config('printing.machines.'.$allocation->machine) : null,
            'allocatedBy' => $allocation ? ($names[$allocation->allocated_by] ?? null) : null,
            'files' => collect($row['files'])->map(fn ($f) => $f + [
                'size' => isset($attachments[$f['index']]['size']) ? (int) $attachments[$f['index']]['size'] : null,
                'download' => route('printing.job.file', [$task->task_id, 'creative', $f['index']]),
            ])->all(),
            'links' => $overview->externalLinks($task),
            'collection' => $allocation && $collections ? [
                'printed' => $hasItems ? $checklist['total'] : $printedQty,
                'unit' => $hasItems ? 'artworks' : 'pcs',
                'collected' => $collected,
                'remaining' => $collected !== null && ($hasItems ? $checklist['total'] : $printedQty) !== null ? max(0, ($hasItems ? $checklist['total'] : $printedQty) - $collected) : null,
                'partial' => $hasItems ? $entries->where('status', 'partial')->sum($countOf) : null,
                'full' => $hasItems ? $entries->where('status', 'full')->sum($countOf) : ($entries->contains('status', 'full') ? $printedQty : null),
                'entries' => $entries,
                'state' => $status['key'] === 'full' ? 'full' : ($entries->isNotEmpty() ? 'partial' : 'none'),
            ] : null,
            'history' => $reports->timeline($task),
            'openUrl' => route('printing.job.show', $task->task_id),
        ]);
    }

    /**
     * The four stages of the Printing Manager's job popup, from the recorded rows only: a stage not reached
     * yet has no name or time. Collected is done once a Full collection is recorded (Partial before that).
     * The first stage not done is the current one (red); it is On Hold (amber) when the Operations Head
     * holds the job or the operator paused the printing, Rejected (dark red) when the Head rejected it.
     *
     * @return array<int, array{label: string, role: string, state: string, by: ?string, at: ?string, detail: ?string}>
     */
    private function journey($cycle, ?PrintingAllocation $a, $events, $names, array $status): array
    {
        $fmt = fn ($at) => $at?->format('d M Y, h:i A');
        $printed = $events->firstWhere('action', 'completed');
        $entries = $a && \App\Support\Printing\PrintingSetup::collections() ? $a->collections->sortBy(fn ($e) => [$e->collected_at?->getTimestamp(), $e->id]) : collect();
        $full = $entries->firstWhere('status', 'full');
        $collect = $full ?? $entries->last();

        $stages = [
            ['label' => 'Print File Verified', 'role' => 'Operational Team', 'state' => $cycle?->verified_at ? 'done' : 'pending', 'by' => $cycle?->verifier?->name, 'at' => $fmt($cycle?->verified_at), 'detail' => null],
            ['label' => 'Machine Allocated', 'role' => $a && \App\Models\User::query()->whereKey($a->allocated_by)->value('role') === 'designer_head' ? 'Designer Head' : 'Printing Manager', 'state' => $a ? 'done' : 'pending', 'by' => $a ? ($names[$a->allocated_by] ?? null) : null, 'at' => $fmt($a?->allocated_at), 'detail' => $a ? $a->machineName().($a->passesLabel() ? ' · '.$a->passesLabel() : '') : null],
            ['label' => 'Printed', 'role' => 'Printing Operator', 'state' => $a?->completed_at ? 'done' : 'pending', 'by' => $a?->completed_at ? ($printed?->user_name ?? $a->completer?->name) : null, 'at' => $fmt($a?->completed_at), 'detail' => null],
            ['label' => 'Print File Collected', 'role' => 'Operational Team', 'state' => $full ? 'done' : ($collect ? 'partial' : 'pending'), 'by' => $collect?->employee_name, 'at' => $fmt($collect?->collected_at), 'detail' => null],
        ];
        foreach ($stages as $i => &$s) {
            if ($s['state'] === 'pending') {
                $s['by'] = $s['at'] = $s['detail'] = null; // never a name or time for a stage not reached
            }
        }
        unset($s);
        $current = collect($stages)->search(fn ($s) => $s['state'] !== 'done');
        if ($current !== false && $stages[$current]['state'] === 'pending') {
            $stages[$current]['state'] = match (true) {
                ($status['key'] ?? null) === 'rejected' => 'rejected',
                ($status['key'] ?? null) === 'on_hold', $current === 2 && $a?->status === 'stopped' => 'hold',
                default => 'current',
            };
        }

        return $stages;
    }

    /**
     * In-house stages: done (green), current (red), pending (grey); a paused or held current stage is
     * amber, a rejected one dark red. Times and people come from the recorded events only.
     *
     * @return array<int, array{label: string, state: string, at: ?string, by: ?string, note: ?string}>
     */
    private function stages(DesignTask $task, ?PrintingAllocation $a, $cycle, $events, $names, array $status): array
    {
        $fmt = fn ($at) => $at?->format('d M Y, h:i A');
        $first = fn (string $action) => $events->firstWhere('action', $action);
        $started = $first('started');
        $done = $first('completed');
        $entries = $a && \App\Support\Printing\PrintingSetup::collections() ? $a->collections : collect();
        $full = $entries->firstWhere('status', 'full');
        $lastEntry = $entries->last();

        $stages = [
            ['label' => 'Received from Operations', 'done' => $cycle !== null, 'at' => $fmt($cycle?->verified_at), 'by' => $cycle?->verifier?->name, 'note' => 'Print file approved by the Operational Team'],
            ['label' => 'Awaiting Machine Allocation', 'done' => $a !== null, 'at' => $fmt($cycle?->verified_at), 'by' => null, 'note' => $a ? null : 'No machine allocated yet'],
            ['label' => 'Machine Allocated', 'done' => $a !== null, 'at' => $fmt($a?->allocated_at), 'by' => $a ? ($names[$a->allocated_by] ?? null) : null, 'note' => $a ? $a->machineName().($a->passesLabel() ? ' · '.$a->passesLabel() : '') : null],
            ['label' => 'Waiting in Machine Queue', 'done' => $a?->started_at !== null, 'at' => $fmt($a?->allocated_at), 'by' => null, 'note' => $a && $a->status === 'ready' ? 'Ready to print on '.$a->machineName() : null],
            ['label' => 'Printing in Progress', 'done' => $a?->completed_at !== null, 'at' => $fmt($a?->started_at), 'by' => $started?->user_name ?? $a?->starter?->name, 'note' => $a && $a->status === 'stopped' ? 'Paused' : null],
            ['label' => 'Printing Completed', 'done' => $a?->completed_at !== null, 'at' => $fmt($a?->completed_at), 'by' => $done?->user_name ?? $a?->completer?->name, 'note' => $a?->completed_at ? \App\Support\Printing\Duration::number($a->printed_sq_ft).' sq. ft. printed' : null],
            ['label' => $full ? 'Fully Collected' : ($entries->isNotEmpty() ? 'Partially Collected' : 'Partially / Fully Collected'), 'done' => $full !== null, 'at' => $fmt(($full ?? $lastEntry)?->collected_at), 'by' => ($full ?? $lastEntry)?->employee_name ? ($full ?? $lastEntry)->employee_name.' ('.($full ?? $lastEntry)->employee_id.')' : null, 'note' => $entries->isNotEmpty() && ! $full ? 'Collection in progress' : null],
        ];

        // The current stage: the first one not done (a fully collected job has none).
        $current = collect($stages)->search(fn ($s) => ! $s['done']);
        foreach ($stages as $i => &$s) {
            $s['state'] = $s['done'] ? 'done' : ($i === $current ? 'current' : 'pending');
            if ($i !== $current) {
                if (! $s['done']) {
                    $s['at'] = $s['by'] = null; // a future stage has no time or person yet
                }

                continue;
            }
            $s['state'] = match (true) {
                $status['key'] === 'rejected' => 'rejected',
                $status['key'] === 'on_hold' => 'hold',
                $a?->status === 'stopped' && $s['label'] === 'Printing in Progress' => 'hold',
                $entries->isNotEmpty() && ! $full && $i === count($stages) - 1 => 'partial',
                default => 'current',
            };
            if (in_array($s['state'], ['rejected', 'hold'], true) && $task->head_control_reason && in_array($status['key'], ['rejected', 'on_hold'], true)) {
                $s['note'] = ($status['key'] === 'rejected' ? 'Rejected by the Operations Head: ' : 'On Hold by the Operations Head: ').$task->head_control_reason;
            }
        }
        unset($s);

        return array_map(fn ($s) => array_diff_key($s, ['done' => 1]), $stages);
    }

    /** Outsource jobs: the vendor workflow instead of machine allocation. */
    private function vendorStages(DesignTask $task, array $row, $cycle): array
    {
        $route = PrintingEvent::query()->where('design_task_id', $task->id)->whereIn('action', ['route_confirmed', 'route_changed'])->orderBy('id')->first();
        $stages = [
            ['label' => 'Received from Operations', 'done' => $cycle !== null, 'at' => $cycle?->verified_at?->format('d M Y, h:i A'), 'by' => $cycle?->verifier?->name, 'note' => null],
            ['label' => 'Outsource Route Confirmed', 'done' => $route !== null, 'at' => $route?->created_at->format('d M Y, h:i A'), 'by' => $route?->user_name, 'note' => null],
            ['label' => 'Vendor Assigned', 'done' => (bool) $row['vendor'], 'at' => null, 'by' => null, 'note' => $row['vendor']],
            ['label' => 'Purchase Order', 'done' => (bool) ($row['zoho_po'] ?? null), 'at' => null, 'by' => null, 'note' => ($row['zoho_po'] ?? null) ? 'Zoho document attached' : null],
            ['label' => 'Delivery', 'done' => false, 'at' => null, 'by' => null, 'note' => $row['outsource_status'] ?? null],
        ];
        $current = collect($stages)->search(fn ($s) => ! $s['done']);

        return array_map(fn ($s, $i) => array_diff_key($s, ['done' => 1]) + ['state' => $s['done'] ? 'done' : ($i === $current ? 'current' : 'pending')], $stages, array_keys($stages));
    }

    /**
     * Place of the job in its machine's queue, in the order the operators' Printing Jobs list them:
     * printing, then paused, then ready, each by Flex Ready Deadline. Null when not waiting or printing.
     *
     * @return array{position: int, of: int, jobs: array<int, array{no: int, task_id: string, task_name: string, status: string, me: bool}>}|null
     */
    private function queuePosition(?PrintingAllocation $allocation): ?array
    {
        if (! $allocation || ! in_array($allocation->status, PrintingAllocation::OPEN, true)) {
            return null;
        }
        $order = ['printing' => 0, 'stopped' => 1, 'ready' => 2];
        $jobs = PrintingAllocation::query()->live()->with('task:id,task_id,task_name,flex_ready_deadline_at')
            ->where('machine', $allocation->machine)->whereIn('status', PrintingAllocation::OPEN)->get()
            ->sortBy(fn ($a) => [$order[$a->status] ?? 9, $a->task?->flex_ready_deadline_at?->getTimestamp() ?? PHP_INT_MAX, $a->id])->values()
            ->map(fn ($a, $i) => ['no' => $i + 1, 'task_id' => (string) $a->task?->task_id, 'task_name' => (string) $a->task?->task_name, 'status' => $a->statusLabel(), 'me' => $a->id === $allocation->id]);

        return ['position' => (int) ($jobs->firstWhere('me', true)['no'] ?? 0), 'of' => $jobs->count(), 'jobs' => $jobs->all()];
    }

    /** kind: creative (approved version only), reference (a BD attachment; ?mode=preview plays audio), design (Outsource design file), po (document the Printing Manager attached). */
    public function file(Request $request, string $printJobId, string $kind, int $index, SubmissionFileController $files): Response
    {
        $task = $this->viewable($request, $printJobId);

        if ($kind === 'creative') {
            abort_unless(collect($this->queue->approvedFilesOf($task))->contains('index', $index), 404);

            return $files->creative($request, $task->task_id, $index, 'download');
        }
        if ($kind === 'reference') {
            return $files->reference($request, $task->task_id, $index, $request->query('mode') === 'preview' ? 'preview' : 'download', app(\App\Services\TaskAttachmentCatalog::class));
        }
        abort_unless($request->user()->actsAsPrintingManager(), 404);
        abort_if($kind === 'po' && ! PrintingEvent::query()->where('design_task_id', $task->id)->where('action', 'route_changed')->exists(), 404);

        return $files->outsource($request, $task->task_id, $kind, $index);
    }

    /**
     * Printing Manager popup: the approved printing file shown inline (PDF or image), never as a download.
     * Same checks as the download: the job must be approved and visible to the user, and only the latest
     * verified file (approvedFilesOf) is served. The storage path is never sent to the browser.
     */
    public function preview(Request $request, string $printJobId, int $index): Response
    {
        $task = $this->viewable($request, $printJobId);
        $approved = collect($this->queue->approvedFilesOf($task))->firstWhere('index', $index);
        abort_if($approved === null, 404);
        $file = array_values($task->printing_attachments ?? [])[$index] ?? null;
        abort_unless(is_array($file) && ! empty($file['path']), 404);

        $name = str_replace(["\r", "\n", '"', '/', '\\'], '', (string) ($file['name'] ?? basename($file['path'])));
        $type = \App\Services\Printing\AllocationFlow::PREVIEW_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        abort_if($type === null, 415, 'This file type cannot be previewed. Download it instead.');

        $disk = \Illuminate\Support\Facades\Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        return $disk->response($file['path'], $name, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ], 'inline');
    }

    public function allocate(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $this->compatible($task, $this->input($request, 'machine'));
        // The number of passes is required with the machine (3 or 4).
        $allocation = $this->workflow->allocate($task, $request->user(), $this->input($request, 'machine'), $this->input($request, 'note'), $this->input($request, 'passes') ?? '');

        return redirect()->route('printing.jobs.index')->with('printing_status', $this->ref($task).' is allocated to '.$allocation->machineName().' ('.$allocation->passesLabel().'). Both operators can see it now.');
    }

    public function reallocate(Request $request, string $printJobId): RedirectResponse
    {
        $task = $this->approved($request, $printJobId);
        $this->compatible($task, $this->input($request, 'machine'));
        $allocation = $this->workflow->reallocate($task, $request->user(), $this->input($request, 'machine'), $this->input($request, 'note'), $this->input($request, 'passes'));

        return $this->back($task, 'The job is now on '.$allocation->machineName().'.');
    }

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

    /** The same machine rule as the allocation popup (AllocationFlow::machineRefusals): an incompatible or offline machine is refused. */
    private function compatible(DesignTask $task, ?string $machine): void
    {
        if ($refusals = app(\App\Services\Printing\AllocationFlow::class)->machineRefusals($task, $machine)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['machine' => $refusals]);
        }
    }

    private function approved(Request $request, string $printJobId): DesignTask
    {
        return $this->queue->approvedTask($request->user(), $printJobId) ?? abort(404);
    }

    /** Viewing only (files, previews): a Printing Operator may also look at a job that has no machine yet. */
    private function viewable(Request $request, string $printJobId): DesignTask
    {
        return $this->queue->approvedTask($request->user(), $printJobId)
            ?? ($request->user()->role === 'printer' ? $this->queue->approvedTask($request->user(), $printJobId, true) : null)
            ?? abort(404);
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
