<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Support\Printing\PrintingSetup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Calendar shared by the Operational Team and the Printing Team: the approved In-house jobs, each on
 * its Flex Ready Deadline. The deadline is only fixed at final approval, so a job still in review is
 * not on any calendar, the Head's included. A job moved to Outsource (or no longer approved) is off the calendar at
 * once, because the row itself decides. Read through IncomingSubmissionService::scopeFor (an Executive
 * sees their verticals; the Head and the Printing Manager every vertical).
 */
class OperationsCalendarService
{
    public const VIEWS = ['month' => 'Month', 'week' => 'Week'];

    /** The statuses of the calendar, its status lists and its legend, in the order a job goes through them (see status()). */
    public const PRINT_STATUSES = [
        'machine_not_assigned' => ['label' => 'Machine Not Assigned', 'tone' => 'purple'],
        'yet_to_print' => ['label' => 'Yet to Print', 'tone' => 'orange'],
        'in_progress' => ['label' => 'In Progress', 'tone' => 'teal'],
        'printed' => ['label' => 'Printed', 'tone' => 'blue'],
        'collected' => ['label' => 'Collected', 'tone' => 'green'],
    ];

    /** Operations Head calendar: the print statuses, plus jobs On Hold and Aborted by the Head. */
    public const HEAD_STATUSES = self::PRINT_STATUSES + [
        'on_hold' => ['label' => 'On Hold', 'tone' => 'grey'],
        'aborted' => ['label' => 'Aborted', 'tone' => 'maroon'],
    ];

    /** Still to be printed: what can be late or overdue. */
    private const NOT_PRINTED = ['machine_not_assigned', 'yet_to_print', 'in_progress'];

    /** Order of the jobs within one day: the task's own priority, most important first. */
    private const PRIORITY_ORDER = ['urgent' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    public function __construct(private readonly IncomingSubmissionService $submissions, private readonly PrintQueueService $queue) {}

    /**
     * @return array{view: string, date: CarbonImmutable, from: CarbonImmutable, to: CarbonImmutable, days: array<int, CarbonImmutable>, events: Collection<string, Collection<int, array>>, title: string, prev: string, next: string}
     */
    public function build(User $user, string $view, ?string $date, bool $printingTeam, bool $head = false, array $filters = [], ?array $range = null, bool $rich = false): array
    {
        $rich = $rich || $head; // filters, cards, search, custom range (the Head's calendar UI, for every role)
        $view = array_key_exists($view, self::VIEWS) ? $view : 'month'; // Month by default
        $day = $this->parseDate($date);
        $month = $view === 'month';

        // The selected week, Monday to Sunday; Month: the whole weeks of that month.
        $from = ($month ? $day->startOfMonth() : $day)->startOfWeek(CarbonImmutable::SUNDAY); // weeks run Sunday to Saturday
        $to = ($month ? $day->endOfMonth() : $day)->endOfWeek(CarbonImmutable::SATURDAY);

        $range = $rich ? $range : null;
        if ($range) { // Operations Head custom range: whole weeks around it, jobs only inside it
            $view = 'month';
            $day = $range[0];
            $month = true;
            $from = $range[0]->startOfWeek(CarbonImmutable::SUNDAY);
            $to = $range[1]->endOfWeek(CarbonImmutable::SATURDAY);
        }

        $days = [];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $days[] = $d;
        }

        // Operations Head calendar: filters (vertical, method, machine, search) apply first; the status
        // cards count what is left, and a chosen status then narrows the calendar itself.
        $events = $this->events($user, $range ? $range[0] : $from, $range ? $range[1]->endOfDay() : $to, $printingTeam, $head, $filters, $rich);
        $counts = $rich ? $events->countBy('key')->all() : [];
        if ($rich && ($filters['status'] ?? '') !== '') {
            $events = $events->where('key', $filters['status'])->values();
        }

        return [
            'view' => $view,
            'date' => $day,
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'events' => $events->groupBy(fn (array $e) => $e['date']),
            'counts' => $counts,
            'title' => $range ? $range[0]->format($range[0]->isSameYear($range[1]) ? 'j M' : 'j M Y').' – '.$range[1]->format('j M Y') : ($month ? $day->format('F Y') : $from->format($from->isSameYear($to) ? ($from->isSameMonth($to) ? 'j' : 'j M') : 'j M Y').' – '.$to->format('j M Y')),
            'prev' => ($month ? $day->startOfMonth()->subMonth() : $day->subWeek())->format('Y-m-d'),
            'next' => ($month ? $day->startOfMonth()->addMonth() : $day->addWeek())->format('Y-m-d'),
        ];
    }

    /**
     * Action list beside the calendar, whichever month is open: the jobs past their deadline (last 90 days)
     * that are not printed yet, and the jobs due from today to six days ahead that are not printed yet.
     *
     * @return Collection<int, array>
     */
    public function actionList(User $user, bool $printingTeam, bool $head, array $filters): Collection
    {
        $today = CarbonImmutable::today();

        return $this->events($user, $today->subDays(90), $today->addDays(6)->endOfDay(), $printingTeam, $head, $filters, true)
            ->filter(fn (array $e) => $e['late'] || ($e['waiting'] !== 'done' && $e['date'] >= $today->format('Y-m-d')))
            ->values();
    }

    /**
     * The jobs given to one vendor, on their Outsource Deadline: shown while a deadline for this vendor is chosen.
     * A job of a vertical the user does not handle only shows that the vendor is busy, not what it is.
     *
     * @return Collection<int, array>
     */
    public function vendorEvents(User $user, ?string $code, string $name, DesignTask $except, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        if ($code === null && $name === '') {
            return collect();
        }
        $jobs = OperationsOutsourceJob::query()->with('task')->whereNotNull('confirmed_at')->where('design_task_id', '!=', $except->id)
            ->where(fn ($q) => $q->when($code, fn ($w) => $w->where('vendor_code', $code))
                ->when($name !== '', fn ($w) => $w->orWhere(fn ($o) => $o->whereNull('vendor_code')->where('vendor_name', $name)))) // saved before vendors had a code
            ->whereBetween('outsource_deadline_at', [$from, $to->endOfDay()])->orderBy('outsource_deadline_at')->get()->filter(fn ($job) => $job->task !== null);
        $visible = $user->isPrintingTeam() ? null : $this->submissions->scopeFor($user)->whereIn('id', $jobs->pluck('design_task_id'))->pluck('id')->flip();

        return $jobs->map(function (OperationsOutsourceJob $job) use ($visible) {
            [$task, $at] = [$job->task, $job->outsource_deadline_at];
            $open = $visible === null || $visible->has($task->id);

            return [
                'id' => $task->id, 'task_id' => $open ? $task->task_id : '', 'task_name' => $open ? $task->task_name : 'Job of another vertical', 'client' => $open ? $task->party_name : '',
                'project_number' => null, 'print_id' => null, 'priority' => '', 'media' => $job->mediaTypeLabel(), 'material' => null, 'sq_ft' => (string) (float) $job->square_feet,
                'key' => 'outsource', 'status' => $at->isPast() ? 'Deadline over' : 'With the vendor', 'tone' => $at->isPast() ? 'grey' : 'blue', 'progress' => '', 'timeline' => [], 'machine' => null, 'machine_key' => null,
                'hold_reason' => null, 'abort_reason' => null, 'operator' => null, 'operator_ids' => [], 'overdue' => false, 'late' => false, 'waiting' => 'print', 'note' => 'Due '.$at->format('g:i A'),
                'vertical' => $open ? (string) $task->vertical : '', 'vertical_label' => $open ? (User::OPERATION_VERTICALS[$task->vertical] ?? '') : '', 'method' => 'outsource',
                'date' => $at->format('Y-m-d'), 'when' => $at->format('D, d M Y, h:i A'), 'time' => $at->format('g:i A'), 'url' => null,
            ];
        })->values();
    }

    /**
     * What the job is waiting for: 'machine' (Printing Manager), 'hold',
     * 'print' (at its machine) or 'done' (printed, collected or aborted), with the same in words.
     *
     * @return array{0: string, 1: string}
     */
    private function waitingFor(string $status, ?PrintingAllocation $allocation, ?string $holdReason): array
    {
        return match (true) {
            $status === 'on_hold' => ['hold', $holdReason ? 'On hold: '.$holdReason : 'On hold'],
            ! in_array($status, self::NOT_PRINTED, true) => ['done', self::HEAD_STATUSES[$status]['label']],
            $status === 'machine_not_assigned' => ['machine', self::PRINT_STATUSES[$status]['label']],
            default => ['print', $allocation->statusLabel().' on '.$allocation->machineName()],
        };
    }

    /** @return Collection<int, array> events ordered by day, then priority (Urgent, High first), then time */
    public function events(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $printingTeam, bool $head = false, array $filters = [], bool $rich = false): Collection
    {
        $admin = $user->role === 'admin'; // the admin's Printing Calendar: every job, read only
        $tasks = ($admin ? $this->submissions->handedOver() : $this->submissions->scopeFor($user))
            // Approved In-house jobs only: before the final approval the deadline is not fixed.
            ->where('operations_status', 'approved')->where('printing_method', 'in_house')
            // Aborted by the Operations Head: only the Head's own calendar still shows it (as Aborted).
            ->when(! $head, fn ($q) => $q->where(fn ($w) => $w->whereNull('head_control')->orWhere('head_control', '!=', 'rejected')))
            ->whereBetween('flex_ready_deadline_at', [$from, $to])
            ->orderBy('flex_ready_deadline_at')->orderBy('id')
            ->get();
        $allocations = $this->queue->allocations($tasks);
        $reviews = $this->queue->verifiedCycles($tasks);

        // Operations Head calendar only: the names behind each step (who handed over, verified, allocated, printed, held).
        $names = $head ? User::query()->whereIn('id', $tasks->pluck('operations_handed_over_by')->merge($tasks->pluck('head_control_by'))->merge($allocations->pluck('allocated_by'))->merge($allocations->pluck('started_by'))->merge($allocations->pluck('completed_by'))->filter()->unique()->values())->pluck('name', 'id') : null;

        $operators = $rich ? $this->operators($allocations) : [];

        return $tasks->map(function (DesignTask $task) use ($printingTeam, $allocations, $reviews, $head, $admin, $names, $rich, $operators) {
            $allocation = $allocations->get($task->id);
            $at = $task->flex_ready_deadline_at;
            $status = $this->status($allocation);
            if ($head) {
                $status = match (true) {
                    $task->isRejectedByHead() => 'aborted',
                    $task->isHeldByHead() => 'on_hold',
                    default => $status,
                };
            }

            [$waiting, $note] = $this->waitingFor($status, $allocation, $head && $task->isHeldByHead() ? $task->head_control_reason : null);

            return [
                'id' => $task->id,
                'task_id' => $task->task_id,
                'task_name' => $task->task_name,
                'project_number' => $task->zoho_project_number,
                'client' => $task->party_name,
                'priority' => (string) $task->priority, // order within the day
                'media' => $task->mediaTypeLabel(),
                'material' => $task->print_material,
                'sq_ft' => $task->print_sq_ft !== null ? (string) (float) $task->print_sq_ft : null,
                'key' => $status,
                'status' => self::HEAD_STATUSES[$status]['label'],
                'tone' => self::HEAD_STATUSES[$status]['tone'],
                'hold_reason' => $head && $task->isHeldByHead() ? $task->head_control_reason : null,
                'abort_reason' => $head && $task->isRejectedByHead() ? $task->head_control_reason : null,
                'progress' => $allocation?->stage() === 'completed' && PrintingSetup::collections() && $allocation->collections->isNotEmpty() ? 'Partially Collected' : ($allocation?->statusLabel() ?? 'Awaiting Machine'),
                'machine' => $allocation?->machineName(),
                'timeline' => $this->timeline($reviews->get($task->id), $allocation, $head ? $task : null, $names),
                'date' => $at->format('Y-m-d'),
                'when' => $at->format('D, d M Y, h:i A'),
                'overdue' => $at->isPast() && in_array($status, self::NOT_PRINTED, true),
                // Operations opens Job Review; the Printing Team the job page.
                // The Operations Head has no job page (Calendar only): no link. An admin opens the task in Task Monitoring.
                'url' => $admin ? route('admin.tasks.show', $task) : ($head ? null : route($printingTeam ? 'printing.job.show' : 'operations.submissions.show', $task->task_id)),
            ] + ($rich ? [
                // Operations Head filters.
                'vertical' => (string) $task->vertical,
                'vertical_label' => User::OPERATION_VERTICALS[$task->vertical] ?? ucwords(str_replace('_', ' ', (string) $task->vertical)),
                'method' => (string) $task->printing_method,
                'machine_key' => $allocation?->machine,
                'operator_ids' => array_keys($operators[$task->id] ?? []),
                'operator' => implode(', ', $operators[$task->id] ?? []) ?: null,
                'print_id' => IncomingSubmissionService::printIdOf($task),
                // Not printed although the Flex Ready Deadline has passed, whatever it is waiting for.
                'late' => $at->isPast() && $waiting !== 'done',
                'waiting' => $waiting,
                'note' => $note,
                'time' => $at->format('g:i A'),
            ] : []) + ($head && ! $admin ? [
                // Operations Head job controls (Hold / Continue / Abort) in the popup.
                'held' => $task->isHeldByHead(),
                'aborted' => $task->isRejectedByHead(),
                'can_control' => $task->operations_status !== null && ! $task->isRejectedByHead() && $allocation?->stage() !== 'collected',
                'ctl' => ['hold' => route('ops-head.job.hold', $task->task_id), 'resume' => route('ops-head.job.resume', $task->task_id), 'abort' => route('ops-head.job.abort', $task->task_id)],
            ] : []);
        })
            ->sortBy(fn (array $e) => [$e['date'], self::PRIORITY_ORDER[$e['priority']] ?? 4]) // stable: time order is kept
            ->values()
            // Operations Head calendar only: the filter bar.
            ->when($rich, fn (Collection $events) => $this->filterForHead($events, $filters))
            ->values();
    }

    /**
     * The Printing Operators of each job, in the order they came to it: who started, paused, resumed or
     * completed its printing, and who a paused job was handed over to. A job not started yet has none.
     *
     * @param  Collection<int, PrintingAllocation>  $allocations  task id => allocation
     * @return array<int, array<int, string>> task id => [user id => name]
     */
    private function operators(Collection $allocations): array
    {
        $started = $allocations->filter(fn (PrintingAllocation $a) => $a->started_by || $a->started_at);
        if ($started->isEmpty()) {
            return [];
        }
        $events = PrintingEvent::query()->whereIn('design_task_id', $started->keys())->whereIn('action', PrintingEvent::PRODUCTION)->orderBy('id')->get(['id', 'design_task_id', 'action', 'user_id', 'new_value'])->groupBy('design_task_id');
        $ids = $started->map(fn (PrintingAllocation $a, $task) => collect([$a->started_by])
            ->merge(($events[$task] ?? collect())->flatMap(fn (PrintingEvent $e) => [$e->user_id, $e->handedOverTo()]))
            ->push($a->completed_by)->filter()->map(fn ($id) => (int) $id)->unique()->values());
        // Printing Operators only: a Printing Manager's action on the job does not make them its operator.
        $names = User::query()->where('role', 'printer')->whereIn('id', $ids->flatten()->unique())->pluck('name', 'id');

        return $ids->map(fn (Collection $list) => $list->filter(fn (int $id) => $names->has($id))->mapWithKeys(fn (int $id) => [$id => $names[$id]])->all())->all();
    }

    /**
     * Operations Head filters: vertical, printing method, machine, Printing Operator and a search over Task ID, Print ID,
     * task name, client and Zoho project number. (The status filter is applied in build(), after counting.)
     *
     * @param  Collection<int, array>  $events
     * @param  array{vertical?: string, method?: string, machine?: string, operator?: string, q?: string}  $filters
     * @return Collection<int, array>
     */
    private function filterForHead(Collection $events, array $filters): Collection
    {
        $vertical = (string) ($filters['vertical'] ?? '');
        $machine = (string) ($filters['machine'] ?? '');
        $operator = (int) ($filters['operator'] ?? 0);
        $term = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        return $events
            ->when($vertical !== '', fn (Collection $c) => $c->where('vertical', $vertical))
            ->when($machine !== '', fn (Collection $c) => $c->where('machine_key', $machine))
            ->when($operator > 0, fn (Collection $c) => $c->filter(fn (array $e) => in_array($operator, $e['operator_ids'], true)))
            ->when($term !== '', fn (Collection $c) => $c->filter(fn (array $e) => str_contains(mb_strtolower(implode(' ', [$e['task_id'], $e['print_id'], $e['task_name'], $e['client'], $e['project_number']])), $term)))
            ->values();
    }

    /**
     * What has really happened to the job, in order, with the recorded times. A step that has not
     * happened is left out.
     *
     * @return array<int, array{label: string, at: ?string, note: ?string}>
     */
    private function timeline(?OperationsReviewCycle $review, ?PrintingAllocation $allocation, ?DesignTask $task = null, ?Collection $names = null): array
    {
        // Operations Head calendar: every step also names the user who did it (name and time).
        if ($task !== null && $names !== null) {
            return $this->headTimeline($task, $review, $allocation, $names);
        }

        $step = fn (string $label, $at, ?string $note) => ['label' => $label, 'at' => $at?->format('d M Y, h:i A'), 'note' => $note];
        $entries = $allocation && PrintingSetup::collections() ? $allocation->collections : collect();

        return array_merge(array_values(array_filter([
            // Not verified yet (Operations Head calendar only): no printing steps.
            $review ? $step('Operations Verified', $review->verified_at, $review->verifier?->name) : null,
            ! $review && ! $allocation ? null : $step('Awaiting Printing', $allocation?->allocated_at ?? $review?->verified_at, $allocation ? 'On '.$allocation->machineName() : 'No machine allocated yet'),
            $allocation?->started_at ? $step('Printing Started', $allocation->started_at, null) : null,
            $allocation?->completed_at ? $step('Printing Completed', $allocation->completed_at, null) : null,
        ])), $entries->map(fn ($e) => $step($e->status === 'full' ? 'Collection Confirmed' : 'Partially Collected', $e->collected_at, $e->employee_name.' ('.$e->employee_id.')'))->all());
    }

    /**
     * The Head's timeline: the same real events plus the people behind them (who handed the file over,
     * verified it, allocated the machine, printed, collected, or put it on hold) with date and time.
     * Labels that the popup reads (Printing Started / Printing Completed / Collection Confirmed) are kept.
     *
     * @param  Collection<int|string, string>  $names  user id => name
     * @return array<int, array{label: string, at: ?string, note: ?string, by: ?string}>
     */
    private function headTimeline(DesignTask $task, ?OperationsReviewCycle $review, ?PrintingAllocation $allocation, Collection $names): array
    {
        $step = fn (string $label, $at, ?string $by, ?string $note = null) => ['label' => $label, 'at' => $at?->format('d M Y, h:i A'), 'note' => $note, 'by' => $by];
        $name = fn ($id) => $id ? ($names->get($id) ?? null) : null;
        $entries = $allocation && PrintingSetup::collections() ? $allocation->collections : collect();

        $steps = [];
        if ($task->operations_handed_over_at) {
            $steps[] = $step('Handed to Operations', $task->operations_handed_over_at, $name($task->operations_handed_over_by), 'Print file submitted by the Designer');
        }
        if ($review) {
            $steps[] = $step('Operations Verified', $review->verified_at, $review->verifier?->name, 'All review stages passed');
        }
        if ($allocation) {
            $steps[] = $step('Machine Allocated', $allocation->allocated_at, $name($allocation->allocated_by), 'On '.$allocation->machineName());
        } elseif ($review) {
            $steps[] = $step('Awaiting Printing', $review->verified_at, null, 'No machine allocated yet');
        }
        if ($allocation?->started_at) {
            $steps[] = $step('Printing Started', $allocation->started_at, $name($allocation->started_by));
        }
        if ($allocation?->completed_at) {
            $steps[] = $step('Printing Completed', $allocation->completed_at, $name($allocation->completed_by), $allocation->completion_remarks);
        }
        foreach ($entries as $e) {
            $steps[] = $step($e->status === 'full' ? 'Collection Confirmed' : 'Partially Collected', $e->collected_at, $e->recorded_by_name, 'Collected by '.$e->employee_name.' ('.$e->employee_id.')');
        }
        if ($task->isHeldByHead()) {
            $steps[] = $step('Put On Hold', $task->head_control_at, $name($task->head_control_by), $task->head_control_reason);
        }
        if ($task->isRejectedByHead()) {
            $steps[] = $step('Aborted', $task->head_control_at, $name($task->head_control_by), $task->head_control_reason);
        }

        return $steps;
    }

    /**
     * Key of PRINT_STATUSES, always worked out from what was recorded: no machine allocated by the Printing Manager
     * (or only a cancelled allocation), allocated but not started, started (a paused job stays In Progress),
     * printed, collected. Nothing is stored, so it follows the workflow by itself.
     */
    private function status(?PrintingAllocation $allocation): string
    {
        if ($allocation === null) {
            return 'machine_not_assigned';
        }

        return match ($allocation->stage()) {
            'collected' => 'collected',
            'completed' => 'printed',
            'printing', 'stopped' => 'in_progress',
            default => blank($allocation->machine) ? 'machine_not_assigned' : 'yet_to_print',
        };
    }

    private function parseDate(?string $date): CarbonImmutable
    {
        if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
                if ($parsed !== false && $parsed->year >= 2000 && $parsed->year <= 2100) {
                    return $parsed;
                }
            } catch (\Throwable) {
                // Fall through to today.
            }
        }

        return CarbonImmutable::today();
    }
}
