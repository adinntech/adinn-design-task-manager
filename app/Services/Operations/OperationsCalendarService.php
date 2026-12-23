<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\PrintingAllocation;
use App\Models\User;
use App\Support\Printing\PrintingSetup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Calendar shared by the Operational Team and the Printing Team: the approved In-house jobs, each on
 * its Flex Ready Deadline. A job moved to Outsource (or no longer approved) is off the calendar at
 * once, because the row itself decides. Read through IncomingSubmissionService::scopeFor (an Executive
 * sees their verticals; the Head and the Printing Manager every vertical).
 */
class OperationsCalendarService
{
    public const VIEWS = ['month' => 'Month', 'week' => 'Week'];

    /** The three statuses of the calendar, its status lists and its legend. */
    public const PRINT_STATUSES = [
        'yet_to_print' => ['label' => 'Yet to Print', 'tone' => 'orange'],
        'printed' => ['label' => 'Printed', 'tone' => 'blue'],
        'collected' => ['label' => 'Collected', 'tone' => 'green'],
    ];

    /** Operations Head calendar: the print statuses, plus jobs still in review and jobs On Hold. */
    public const HEAD_STATUSES = self::PRINT_STATUSES + [
        'in_review' => ['label' => 'In Review', 'tone' => 'purple'],
        'on_hold' => ['label' => 'On Hold', 'tone' => 'grey'],
        'aborted' => ['label' => 'Aborted', 'tone' => 'maroon'],
    ];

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

    /** @return Collection<int, array> events ordered by day, then priority (Urgent, High first), then time */
    public function events(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $printingTeam, bool $head = false, array $filters = [], bool $rich = false): Collection
    {
        $tasks = $this->submissions->scopeFor($user)
            // The Operations Head sees every job with a Flex Ready Deadline; the teams the approved In-house jobs.
            ->when(! $head, fn ($q) => $q->where('operations_status', 'approved')->where('printing_method', 'in_house'))
            // Aborted by the Operations Head: only the Head's own calendar still shows it (as Aborted).
            ->when(! $head, fn ($q) => $q->where(fn ($w) => $w->whereNull('head_control')->orWhere('head_control', '!=', 'rejected')))
            ->whereBetween('flex_ready_deadline_at', [$from, $to])
            ->orderBy('flex_ready_deadline_at')->orderBy('id')
            ->get();
        $allocations = $this->queue->allocations($tasks);
        $reviews = $this->queue->verifiedCycles($tasks);

        // Operations Head calendar only: the names behind each step (who handed over, verified, allocated, printed, held).
        $names = $head ? User::query()->whereIn('id', $tasks->pluck('operations_handed_over_by')->merge($tasks->pluck('head_control_by'))->merge($allocations->pluck('allocated_by'))->merge($allocations->pluck('started_by'))->merge($allocations->pluck('completed_by'))->filter()->unique()->values())->pluck('name', 'id') : null;

        return $tasks->map(function (DesignTask $task) use ($printingTeam, $allocations, $reviews, $head, $names, $rich) {
            $allocation = $allocations->get($task->id);
            $at = $task->flex_ready_deadline_at;
            $status = $this->status($allocation);
            if ($head) {
                $status = match (true) {
                    $task->isRejectedByHead() => 'aborted',
                    $task->isHeldByHead() || $task->operationsStage() === 'hold' => 'on_hold',
                    $task->operations_status !== 'approved' && $allocation === null => 'in_review',
                    default => $status,
                };
            }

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
                'overdue' => $at->isPast() && $status === 'yet_to_print',
                // Operations opens Job Review; the Printing Team the job page.
                // The Operations Head has no job page (Calendar only): no link.
                'url' => $head ? null : route($printingTeam ? 'printing.job.show' : 'operations.submissions.show', $task->task_id),
            ] + ($rich ? [
                // Operations Head filters.
                'vertical' => (string) $task->vertical,
                'vertical_label' => User::OPERATION_VERTICALS[$task->vertical] ?? ucwords(str_replace('_', ' ', (string) $task->vertical)),
                'method' => (string) $task->printing_method,
                'machine_key' => $allocation?->machine,
                'print_id' => IncomingSubmissionService::printIdOf($task),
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
     * Operations Head filters: vertical, printing method, machine and a search over Task ID, Print ID,
     * task name, client and Zoho project number. (The status filter is applied in build(), after counting.)
     *
     * @param  Collection<int, array>  $events
     * @param  array{vertical?: string, method?: string, machine?: string, q?: string}  $filters
     * @return Collection<int, array>
     */
    private function filterForHead(Collection $events, array $filters): Collection
    {
        $vertical = (string) ($filters['vertical'] ?? '');
        $machine = (string) ($filters['machine'] ?? '');
        $term = mb_strtolower(trim((string) ($filters['q'] ?? '')));

        // The Head calendar is the in-house printing schedule: outsourced jobs are not shown.
        return $events
            ->reject(fn (array $e) => $e['method'] === 'outsource')
            ->when($vertical !== '', fn (Collection $c) => $c->where('vertical', $vertical))
            ->when($machine !== '', fn (Collection $c) => $c->where('machine_key', $machine))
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

    /** Key of PRINT_STATUSES, from what the operators recorded. Being printed is still Yet to Print. */
    private function status(?PrintingAllocation $allocation): string
    {
        return match ($allocation?->stage()) {
            'collected' => 'collected',
            'completed' => 'printed',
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
