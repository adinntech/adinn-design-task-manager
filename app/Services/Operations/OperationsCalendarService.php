<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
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

    /** Still to be printed: what can be late or overdue (Allocated: the Printing Manager's and Operator's calendars). */
    private const NOT_PRINTED = ['machine_not_assigned', 'yet_to_print', 'in_progress', 'allocated', 'machine_not_allocated'];

    /**
     * Printing Manager calendar only: a job with a machine allocated (waiting, printing or paused) is Allocated
     * instead of Yet to Print, and Collected covers Partially and Fully Collected. Other roles keep PRINT_STATUSES.
     */
    public const PM_STATUSES = [
        'yet_to_print' => ['label' => 'Machine Not Allocated', 'tone' => 'orange'], // key kept: no live allocation
        'allocated' => ['label' => 'Allocated', 'tone' => 'purple'],
        'printed' => ['label' => 'Printed', 'tone' => 'blue'],
        'collected' => ['label' => 'Collected', 'tone' => 'green'],
    ];

    /**
     * Printing Operator calendar only: the jobs with a machine allocated (an operator sees no other job), as
     * Allocated (waiting, printing or paused), Printed, Partially Handed Over and Fully Handed Over (collected by
     * the Operational Team's person: the operator's word is "handed over").
     */
    public const OP_STATUSES = [
        // Read only: the approved In-house jobs still waiting for the Printing Manager to allocate a machine.
        'machine_not_allocated' => ['label' => 'Machine Not Allocated', 'tone' => 'grey'], // orange is Partially Handed Over here
        'allocated' => ['label' => 'Allocated', 'tone' => 'purple'],
        'printed' => ['label' => 'Printed', 'tone' => 'blue'],
        'partially_collected' => ['label' => 'Partially Handed Over', 'tone' => 'orange'],
        'fully_collected' => ['label' => 'Fully Handed Over', 'tone' => 'green'],
    ];

    /** Every status key any calendar can show, for labels and tones. */
    private const LABELS = self::HEAD_STATUSES + self::PM_STATUSES + self::OP_STATUSES;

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
        // Printing Manager: Collected split into Partially and Fully Collected (the same events as the cards).
        $collected = $rich ? $events->where('key', 'collected')->countBy('collect')->all() : [];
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
            'collected' => $collected,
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
     * What the job is waiting for: 'machine' (Printing Manager), 'hold',
     * 'print' (at its machine) or 'done' (printed, collected or aborted), with the same in words.
     *
     * @return array{0: string, 1: string}
     */
    private function waitingFor(string $status, ?PrintingAllocation $allocation, ?string $holdReason): array
    {
        return match (true) {
            $status === 'on_hold' => ['hold', $holdReason ? 'On hold: '.$holdReason : 'On hold'],
            ! in_array($status, self::NOT_PRINTED, true) => ['done', self::LABELS[$status]['label']],
            $status === 'machine_not_assigned' || $status === 'machine_not_allocated' || $allocation === null => ['machine', self::PRINT_STATUSES['machine_not_assigned']['label']],
            default => ['print', $allocation->statusLabel().' on '.$allocation->machineName()],
        };
    }

    /** @return Collection<int, array> events ordered by day, then priority (Urgent, High first), then time */
    public function events(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $printingTeam, bool $head = false, array $filters = [], bool $rich = false): Collection
    {
        $op = $printingTeam && ! $head && $user->role === 'printer';
        // Printing Operator's calendar: also the jobs with no machine yet (Machine Not Allocated, read only).
        $tasks = $this->submissions->scopeFor($user, $op)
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
        $pm = $printingTeam && ! $head && $user->actsAsPrintingManager();

        return $tasks->map(function (DesignTask $task) use ($printingTeam, $allocations, $reviews, $head, $names, $rich, $operators, $pm, $op) {
            $allocation = $allocations->get($task->id);
            $at = $task->flex_ready_deadline_at;
            $status = $pm || $op ? $this->managerStatus($allocation) : $this->status($allocation);
            // Printing Manager and Operator: which collection (Partially / Fully Collected); null before any collection.
            $collect = ($pm || $op) && $status === 'collected' ? ($allocation->stage() === 'collected' ? 'full' : 'partial') : null;
            if ($op) { // Printing Operator: OP_STATUSES (no live allocation = Machine Not Allocated; once allocated it moves on by itself)
                $status = $allocation === null ? 'machine_not_allocated' : ($collect ? ($collect === 'full' ? 'fully_collected' : 'partially_collected') : ($status === 'printed' ? 'printed' : 'allocated'));
            }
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
                // The Printing Manager's own words first (Machine Not Allocated), then the shared labels.
                'status' => $collect && ! $op ? ($collect === 'full' ? 'Fully Collected' : 'Partially Collected') : ($pm ? (self::PM_STATUSES[$status] ?? self::LABELS[$status]) : self::LABELS[$status])['label'],
                'tone' => self::LABELS[$status]['tone'],
                'collect' => $collect,
                'hold_reason' => $head && $task->isHeldByHead() ? $task->head_control_reason : null,
                'abort_reason' => $head && $task->isRejectedByHead() ? $task->head_control_reason : null,
                'progress' => $allocation?->stage() === 'completed' && PrintingSetup::collections() && $allocation->collections->isNotEmpty() ? 'Partially Collected' : ($allocation?->statusLabel() ?? 'Awaiting Machine'),
                'machine' => $allocation?->machineName(),
                'timeline' => $this->timeline($reviews->get($task->id), $allocation, $head ? $task : null, $names),
                'date' => $at->format('Y-m-d'),
                'when' => $at->format('D, d M Y, h:i A'),
                'overdue' => $at->isPast() && in_array($status, self::NOT_PRINTED, true),
                // Operations opens Job Review; the Printing Team the job page.
                // The Operations Head has no job page (Calendar only): no link.
                // A Printing Operator has no job page before a machine is allocated (the popup shows that it is waiting).
                'url' => $head || ($op && $allocation === null) ? null : route($printingTeam ? 'printing.job.show' : 'operations.submissions.show', $task->task_id),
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
            ] : []) + ($head ? [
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

    /**
     * Key of PM_STATUSES, from what was recorded: no live allocation = Yet to Print; allocated and not finished
     * (ready, printing, paused) = Allocated; printed = Printed; any collection entry = Collected (partial or full).
     */
    private function managerStatus(?PrintingAllocation $allocation): string
    {
        return match (true) {
            $allocation === null => 'yet_to_print',
            in_array($allocation->status, PrintingAllocation::OPEN, true) => 'allocated',
            $allocation->stage() === 'collected' => 'collected',
            PrintingSetup::collections() && $allocation->collections->isNotEmpty() => 'collected',
            $allocation->stage() === 'completed' => 'printed',
            default => 'yet_to_print',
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
