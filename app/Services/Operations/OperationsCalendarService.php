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
    ];

    /** Order of the jobs within one day: the task's own priority, most important first. */
    private const PRIORITY_ORDER = ['urgent' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    public function __construct(private readonly IncomingSubmissionService $submissions, private readonly PrintQueueService $queue) {}

    /**
     * @return array{view: string, date: CarbonImmutable, from: CarbonImmutable, to: CarbonImmutable, days: array<int, CarbonImmutable>, events: Collection<string, Collection<int, array>>, title: string, prev: string, next: string}
     */
    public function build(User $user, string $view, ?string $date, bool $printingTeam, bool $head = false): array
    {
        $view = array_key_exists($view, self::VIEWS) ? $view : 'month'; // Month by default
        $day = $this->parseDate($date);
        $month = $view === 'month';

        // The selected week, Monday to Sunday; Month: the whole weeks of that month.
        $from = ($month ? $day->startOfMonth() : $day)->startOfWeek(CarbonImmutable::MONDAY);
        $to = ($month ? $day->endOfMonth() : $day)->endOfWeek(CarbonImmutable::SUNDAY);

        $days = [];
        for ($d = $from->startOfDay(); $d->lte($to); $d = $d->addDay()) {
            $days[] = $d;
        }

        return [
            'view' => $view,
            'date' => $day,
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'events' => $this->events($user, $from, $to, $printingTeam, $head)->groupBy(fn (array $e) => $e['date']),
            'title' => $month ? $day->format('F Y') : $from->format($from->isSameYear($to) ? ($from->isSameMonth($to) ? 'j' : 'j M') : 'j M Y').' – '.$to->format('j M Y'),
            'prev' => ($month ? $day->startOfMonth()->subMonth() : $day->subWeek())->format('Y-m-d'),
            'next' => ($month ? $day->startOfMonth()->addMonth() : $day->addWeek())->format('Y-m-d'),
        ];
    }

    /** @return Collection<int, array> events ordered by day, then priority (Urgent, High first), then time */
    public function events(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $printingTeam, bool $head = false): Collection
    {
        $tasks = $this->submissions->scopeFor($user)
            // The Operations Head sees every job with a Flex Ready Deadline; the teams the approved In-house jobs.
            ->when(! $head, fn ($q) => $q->where('operations_status', 'approved')->where('printing_method', 'in_house'))
            // Rejected by the Operations Head: never on a production calendar.
            ->where(fn ($w) => $w->whereNull('head_control')->orWhere('head_control', '!=', 'rejected'))
            ->whereBetween('flex_ready_deadline_at', [$from, $to])
            ->orderBy('flex_ready_deadline_at')->orderBy('id')
            ->get();
        $allocations = $this->queue->allocations($tasks);
        $reviews = $this->queue->verifiedCycles($tasks);

        return $tasks->map(function (DesignTask $task) use ($printingTeam, $allocations, $reviews, $head) {
            $allocation = $allocations->get($task->id);
            $at = $task->flex_ready_deadline_at;
            $status = $this->status($allocation);
            if ($head) {
                $status = match (true) {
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
                'progress' => $allocation?->stage() === 'completed' && PrintingSetup::collections() && $allocation->collections->isNotEmpty() ? 'Partially Collected' : ($allocation?->statusLabel() ?? 'Awaiting Machine'),
                'machine' => $allocation?->machineName(),
                'timeline' => $this->timeline($reviews->get($task->id), $allocation),
                'date' => $at->format('Y-m-d'),
                'when' => $at->format('D, d M Y, h:i A'),
                'overdue' => $at->isPast() && $status === 'yet_to_print',
                // Operations opens Job Review; the Printing Team the job page.
                'url' => route($head ? 'ops-head.jobs.show' : ($printingTeam ? 'printing.job.show' : 'operations.submissions.show'), $task->task_id),
            ];
        })
            ->sortBy(fn (array $e) => [$e['date'], self::PRIORITY_ORDER[$e['priority']] ?? 4]) // stable: time order is kept
            ->values();
    }

    /**
     * What has really happened to the job, in order, with the recorded times. A step that has not
     * happened is left out.
     *
     * @return array<int, array{label: string, at: ?string, note: ?string}>
     */
    private function timeline(?OperationsReviewCycle $review, ?PrintingAllocation $allocation): array
    {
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
