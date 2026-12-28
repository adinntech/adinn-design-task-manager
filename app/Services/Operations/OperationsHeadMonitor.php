<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Models\PrintingAllocation;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Services\Printing\MachineCatalog;
use App\Support\Operations\ReviewChecklist;
use App\Support\Printing\PrintingSetup;
use Illuminate\Support\Str;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Read-only monitoring for the Operations Head: every job the Designer handed over to the Operational
 * Team, in every vertical, with its overall status, its current stage, the full timeline and the
 * review checklists of every cycle. Everything is computed from the existing records.
 */
class OperationsHeadMonitor
{
    /**
     * Job status of the Operations Head pages, in display order: label, badge tone, card (shown on the
     * Dashboard). New: the Designer sent the file. Yet to Review: opened, not reviewed. Hold: by the
     * Operational Team or the Operations Head. Rework / Resubmitted: corrections. Yet to Print: approved
     * for In-house printing (machine allocated or awaited). Printed, Partially Collected, Collected.
     * Outsource jobs and rejected jobs have their own pages.
     */
    public const STATUSES = [
        'new' => ['label' => 'New', 'tone' => 'blue', 'card' => true],
        'yet_to_review' => ['label' => 'Yet to Review', 'tone' => 'orange', 'card' => true],
        'hold' => ['label' => 'On Hold', 'tone' => 'grey', 'card' => true],
        'rework' => ['label' => 'Rework', 'tone' => 'red', 'card' => true],
        'resubmitted' => ['label' => 'Resubmitted', 'tone' => 'purple', 'card' => true],
        'yet_to_print' => ['label' => 'Yet to Print', 'tone' => 'amber', 'card' => true],
        'printed' => ['label' => 'Printed', 'tone' => 'teal', 'card' => true],
        'partially_collected' => ['label' => 'Partially Collected', 'tone' => 'lime', 'card' => true],
        'collected' => ['label' => 'Collected', 'tone' => 'green', 'card' => true],
        'outsource' => ['label' => 'Outsource', 'tone' => 'violet', 'card' => false],
        'rejected' => ['label' => 'Aborted', 'tone' => 'dark', 'card' => false],
    ];

    /** Steps of the job timeline, in order. */
    public const STEPS = [
        'submitted' => 'Designer Submitted',
        'review' => 'Operational Team Verified',
        'rework' => 'Rework',
        'resubmitted' => 'Resubmitted',
        'approved' => 'Approved',
        'machine' => 'Machine Allocation',
        'printed' => 'Printed',
        'collected' => 'Collected',
    ];
    /** Current stage of the job (All Jobs filter). */
    public const STAGES = [
        'ops_new' => 'Awaiting Operations review',
        'ops_review' => 'Operations review',
        'designer_rework' => 'With Designer (rework)',
        'ops_hold' => 'On Hold by Operations',
        'outsource' => 'Outsource',
        'awaiting_machine' => 'Awaiting machine allocation',
        'machine_allocated' => 'Machine allocated',
        'printing' => 'Printing',
        'paused' => 'Printing paused',
        'printed' => 'Printed',
        'collected' => 'Collected',
    ];

    public const PER_PAGE = 25;

    public function __construct(private readonly IncomingSubmissionService $submissions, private readonly PrintQueueService $queue) {}

    /** @return array{key: string, label: string, tone: string, card: bool} */
    public function status(DesignTask $task, ?PrintingAllocation $allocation): array
    {
        $stage = $task->operationsStage();
        $collections = $allocation && PrintingSetup::collections() ? $allocation->collections : collect();
        $key = match (true) {
            $task->isRejectedByHead() => 'rejected',
            $task->isHeldByHead() || $stage === 'hold' => 'hold',
            $allocation?->stage() === 'collected' => 'collected',
            $allocation?->status === 'completed' && $collections->isNotEmpty() => 'partially_collected',
            $allocation?->status === 'completed' => 'printed',
            $stage === 'approved' && $task->printing_method === 'in_house' => 'yet_to_print',
            PrintQueueService::destination($task) === 'outsource' || in_array($stage, ['outsource_details_pending', 'outsource_pending'], true) => 'outsource',
            $stage === 'correction_required' => 'rework',
            $stage === 'resubmitted' => 'resubmitted',
            $stage === 'under_review' => 'yet_to_review',
            default => 'new',
        };

        return ['key' => $key] + self::STATUSES[$key];
    }
    /** @return array{key: string, label: string} the stage the job is in now, ignoring the Head's control */
    public function stage(DesignTask $task, ?PrintingAllocation $allocation): array
    {
        $stage = $task->operationsStage();
        $key = match (true) {
            $allocation?->stage() === 'collected' => 'collected',
            $allocation?->status === 'completed' => 'printed',
            $allocation?->status === 'printing' => 'printing',
            $allocation?->status === 'stopped' => 'paused',
            $allocation !== null => 'machine_allocated',
            $stage === 'approved' && $task->printing_method !== 'outsource' => 'awaiting_machine',
            $stage === 'approved' || in_array($stage, ['outsource_details_pending', 'outsource_pending'], true) => 'outsource',
            $stage === 'correction_required' => 'designer_rework',
            $stage === 'hold' => 'ops_hold',
            in_array($stage, ['under_review', 'resubmitted'], true) => 'ops_review',
            default => 'ops_new',
        };
        $label = self::STAGES[$key];
        if ($allocation && in_array($key, ['machine_allocated', 'printing', 'paused'], true)) {
            $label .= ' · '.$allocation->machineName();
        } elseif ($key === 'outsource') {
            $label .= $stage === 'outsource_details_pending' ? ' · details pending' : ' · with vendor';
        } elseif ($key === 'designer_rework' && $task->status === DesignTask::STATUS_OPERATION_REWORK_REVIEW) {
            $label = 'With BD (rework review)';
        } elseif ($key === 'designer_rework' && $task->operations_rework_count) {
            $label .= ' · Rework '.$task->operations_rework_count;
        }

        return ['key' => $key, 'label' => $label];
    }

    /** Every handed-over job with its status and stage, latest update first. @return Collection<int, array> */
    public function rows(User $head): Collection
    {
        $tasks = $this->submissions->scopeFor($head)->with(['designer:id,name'])->orderByDesc('updated_at')->orderByDesc('id')->get();
        $allocations = $this->queue->allocations($tasks);

        return $tasks->map(function (DesignTask $task) use ($allocations) {
            $allocation = $allocations->get($task->id);

            return [
                'task' => $task,
                'task_id' => $task->task_id,
                'print_id' => IncomingSubmissionService::printIdOf($task),
                'task_name' => $task->task_name,
                'client' => $task->party_name,
                'vertical' => $task->vertical,
                'vertical_label' => IncomingSubmissionService::verticalLabel($task->vertical),
                'designer' => $task->designer?->name,
                'review_status' => $task->operationsStageBadge(),
                'stage' => $this->stage($task, $allocation),
                'method' => DesignTask::PRINTING_METHODS[$task->printing_method] ?? null,
                'method_key' => $task->printing_method,
                'deadline' => $task->flex_ready_deadline_at,
                'status' => $this->status($task, $allocation),
                'updated_at' => $task->updated_at,
            ];
        });
    }

    /** @return array<string, int> total + one count per STATUSES key */
    public function counts(Collection $rows): array
    {
        $by = $rows->countBy(fn ($r) => $r['status']['key']);

        return ['total' => $rows->count()] + collect(self::STATUSES)->map(fn ($s, $k) => (int) $by->get($k, 0))->all();
    }

    /** @param array{search: string, vertical: string, stage: string, status: string, method: string} $filters */
    public function filter(Collection $rows, array $filters): Collection
    {
        $term = mb_strtolower($filters['search']);

        return $rows
            ->when($term !== '', fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower($r['task_id'].' '.$r['print_id'].' '.$r['task_name'].' '.$r['client']), $term)))
            ->when($filters['vertical'] !== '', fn ($c) => $c->where('vertical', $filters['vertical']))
            ->when($filters['stage'] !== '', fn ($c) => $c->filter(fn ($r) => $r['stage']['key'] === $filters['stage']))
            ->when($filters['status'] !== '', fn ($c) => $c->filter(fn ($r) => $r['status']['key'] === $filters['status']))
            ->when($filters['method'] !== '', fn ($c) => $c->where('method_key', $filters['method']))
            ->values();
    }

    public function paginate(Collection $rows, int $page, string $path, array $query): LengthAwarePaginator
    {
        $page = max(1, $page);

        return new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, ['path' => $path, 'query' => $query]);
    }

    public function allocation(DesignTask $task): ?PrintingAllocation
    {
        return $this->queue->allocations(collect([$task]))->get($task->id);
    }

    /**
     * The job timeline: the STEPS in order, each with the activities recorded for it (oldest first, a
     * short description each) and its state: done, current, skipped (Rework / Resubmitted never
     * needed) or pending. Hold, Resume and the Operations Head's actions are listed under the step the
     * job was in when they happened. Nothing is merged or overwritten.
     *
     * @return array{steps: array<int, array>, current: string}
     */
    public function steps(DesignTask $task, SubmissionReviewService $reviews, ?PrintingAllocation $allocation = null): array
    {
        $short = fn (?string $text, int $max = 140) => $text === null || trim($text) === '' ? null : Str::limit(trim(preg_replace('/\s+/u', ' ', $text)), $max);
        $entries = $this->simpleEntries(collect($reviews->history($task))->flatMap(fn ($cycle) => $cycle['entries'])->values(), $short);
        $printing = PrintingEvent::query()->where('design_task_id', $task->id)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (PrintingEvent $e) => [
                'at' => $e->created_at, 'sort' => 'p'.str_pad((string) $e->id, 12, '0', STR_PAD_LEFT), 'by' => $e->user_name,
                'title' => match ($e->action) {
                    'route_changed' => 'Moved to Outsource by the Printing Team',
                    'outsource_confirmed' => 'Vendor details confirmed',
                    default => $e->label(),
                },
                'text' => $short(match ($e->action) {
                    'machine_allocated', 'started', 'resumed' => MachineCatalog::name($e->machine),
                    'machine_reallocated' => trim($e->previous_value.' to '.$e->new_value),
                    'route_changed', 'outsource_confirmed' => null,
                    'completed', 'collected' => $e->new_value,
                    'stopped' => null,
                    default => null,
                }),
                'remarks' => $short($e->reason, 160),
                'step' => match ($e->action) {
                    'started', 'stopped', 'resumed', 'completed' => 'printed',
                    'collected' => 'collected',
                    default => 'machine',
                },
                'tone' => null,
            ]);
        $all = $entries->concat($printing)->sortBy(fn ($e) => [$e['at']?->getTimestamp() ?? 0, $e['sort']])->values();
        // The same activity repeated in a row (files added one by one, ...) is listed once with a count.
        $all = $all->reduce(function (Collection $list, array $e) {
            $prev = $list->last();
            if ($prev && $prev['title'] === $e['title'] && $prev['step'] === $e['step'] && $e['remarks'] === null && $prev['remarks'] === null && $e['tone'] === null && $prev['tone'] === null) {
                $list->put($list->keys()->last(), ['times' => ($prev['times'] ?? 1) + 1, 'at' => $e['at'], 'text' => $e['text'] ?? $prev['text']] + $prev);

                return $list;
            }

            return $list->push($e);
        }, collect())->values();

        // Status changes go under the step the job was in at that time.
        $current = 'submitted';
        $byStep = collect(array_fill_keys(array_keys(self::STEPS), []))->all();
        foreach ($all as $e) {
            $step = $e['step'] ?? $current;
            $current = $e['step'] ?? $current;
            $byStep[$step][] = $e;
        }
        $reached = array_keys(array_filter($byStep, fn ($list) => $list !== []));
        $last = $reached === [] ? 'submitted' : end($reached);
        $order = array_keys(self::STEPS);
        $lastIndex = array_search($last, $order, true);
        $outsource = $task->printing_method === 'outsource';

        $steps = [];
        foreach (self::STEPS as $key => $label) {
            $index = array_search($key, $order, true);
            $list = $byStep[$key];
            $state = match (true) {
                $key === $last => 'current',
                $list !== [] || $index < $lastIndex && ! in_array($key, ['rework', 'resubmitted'], true) => 'done',
                // A rework that was followed by later steps implies the Designer resubmitted.
                $key === 'resubmitted' && $byStep['rework'] !== [] && $index < $lastIndex => 'done',
                $index < $lastIndex => 'skipped',
                default => 'pending',
            };
            if ($key === $last && in_array($key, ['collected'], true) && $allocation?->stage() === 'collected') {
                $state = 'done';
            }
            $steps[] = [
                'key' => $key,
                'label' => $outsource ? (['machine' => 'Sent to Outsource', 'printed' => 'Printed by Vendor'][$key] ?? $label) : $label,
                'state' => $state,
                'count' => count($list),
                'at' => $list === [] ? null : end($list)['at']?->format('d M, h:i A'),
                'entries' => array_map(fn ($e) => [
                    'at' => $e['at']?->format('d M Y, h:i A'), 'title' => $e['title'].(isset($e['times']) ? ' ('.$e['times'].' times)' : ''), 'text' => $e['text'], 'remarks' => $e['remarks'], 'by' => $e['by'], 'tone' => $e['tone'],
                ], array_reverse($list)), // latest first in the list
            ];
        }

        return ['steps' => $steps, 'current' => $last];
    }

    /** Step of an Operations history entry; null for a status change (it stays in the step the job was in). */
    /**
     * Review history in plain words for the timeline: checklist work of one round becomes one line
     * ("Checklist checked: 5 of 6 passed"), routine bookkeeping is left out (it stays in the full
     * Operations history), and every other activity gets a short title.
     */
    private function simpleEntries(Collection $history, \Closure $short): Collection
    {
        $shortNames = collect(ReviewChecklist::STAGES)->mapWithKeys(fn ($s) => [$s['label'] => $s['short'] ?? $s['label']])->all();
        $hidden = ['item_marked', 'stage_started', 'reasons_selected', 'remark_submitted', 'voice_recorded', 'voice_deleted', 'designer_notified',
            'remark_created', 'rework_round_created', 'file_superseded', 'old_review_removed', 'status_yet_to_review', 'stages_carried_over',
            'all_stages_verified', 'moved_to_print_queue', 'moved_to_outsource', 'initial_deadline_recorded'];
        $find = fn (string $pattern, ?string $text) => preg_match($pattern, (string) $text, $m) ? trim($m[1]) : null;

        // One checklist line per review round: the latest result of each stage, at the time of the last stage saved.
        $checklists = [];
        foreach ($history as $e) {
            if (($e['event'] ?? null) === 'stage_saved' && $e['stage']) {
                $round = $e['cycle_no'];
                $checklists[$round]['stages'][$e['stage']] = $e['category'] !== 'correction';
                $checklists[$round]['last'] = $e;
            }
        }

        $out = collect();
        foreach ($history as $e) {
            $event = $e['event'] ?? null;
            $base = ['at' => $e['at'], 'sort' => $e['sort'], 'by' => $e['user'], 'text' => null, 'remarks' => null,
                'step' => $this->stepOf($e['category'] ?? null, $event), 'tone' => null];
            if ($event === 'stage_saved') {
                $group = $checklists[$e['cycle_no']] ?? null;
                if ($group && $group['last']['sort'] === $e['sort']) {
                    $stages = collect($group['stages']);
                    $failed = $stages->filter(fn ($ok) => ! $ok)->keys()->map(fn ($l) => $shortNames[$l] ?? $l);
                    $out->push(['step' => 'review',
                        'title' => 'Checklist checked: '.$stages->filter()->count().' of '.$stages->count().' passed',
                        'text' => $failed->isEmpty() ? null : 'Needs correction: '.$failed->join(', '),
                    ] + $base);
                }

                continue;
            }
            if (in_array($event, $hidden, true)) {
                continue;
            }
            $simple = match ($event) {
                null => ['title' => ($e['category'] ?? null) === 'submission' ? 'Designer sent the file to Operations' : 'Designer updated the files'],
                'submission_opened' => ['title' => 'Operations opened the job'],
                'review_started' => ['title' => str_starts_with((string) $e['description'], 'Review of Rework') ? 'Operations started checking '.$find('/Review of (Rework \d+)/', $e['description']) : 'Operations started checking'],
                'printing_method_selected' => ['title' => 'Production method chosen', 'text' => $find('/:\s*([^.]+)\./', $e['description'])],
                'outsource_details_entered' => ['title' => 'Outsource details saved'],
                'correction_requested' => ['title' => 'Sent back to the Designer for rework', 'text' => ($s = $find('/Stages with corrections: ([^.]+)\./', $e['description'])) ? 'Needs correction: '.$s : null, 'remarks' => $short($e['remarks'], 120)],
                'rework_resubmitted' => ['title' => 'Designer resubmitted the file', 'text' => ($v = $find('/Version (\d+)/', $e['description'])) ? 'Version '.$v : null],
                'deadline_confirmed', 'deadline_modified', 'outsource_details_submitted' => ['title' => 'Flex Ready Deadline confirmed'],
                'deadline_revised' => ['title' => 'Flex Ready Deadline changed', 'remarks' => $short($e['remarks'], 120)],
                'review_verified' => ['title' => 'Approved by Operations', 'text' => $find('/Production Method: ([^.]+)\./', $e['description'])],
                'job_held' => ['title' => 'Put On Hold by Operations', 'remarks' => $short($e['remarks'], 120), 'tone' => 'hold'],
                'job_resumed' => ['title' => 'Resumed by Operations', 'tone' => 'hold'],
                'reset_to_new' => ['title' => 'Job reset to New'],
                'head_hold' => ['title' => 'Job put On Hold by the Operations Head', 'text' => 'Nobody can move this job until it is released.', 'remarks' => $short($e['remarks'], 120), 'tone' => 'head'],
                'head_released' => ['title' => 'Hold removed by the Operations Head', 'text' => 'The job can move again.', 'tone' => 'head'],
                'head_rejected' => ['title' => 'Job rejected by the Operations Head', 'text' => 'The job is stopped for good.', 'remarks' => $short($e['remarks'], 120), 'tone' => 'head'],
                default => ['title' => $e['title']],
            };
            $out->push($simple + $base);
        }

        return $out->values();
    }

    private function stepOf(?string $category, ?string $event): ?string
    {
        if ($event === 'status_yet_to_review') {
            return 'review';
        }
        if (in_array($event, ['job_held', 'job_resumed', 'reset_to_new', 'deadline_revised'], true) || $category === 'head') {
            return null;
        }

        return match ($category) {
            'submission', 'files' => 'submitted',
            'setup', 'review' => 'review',
            'correction' => 'rework',
            'rework' => 'resubmitted',
            'approval' => 'approved',
            default => null,
        };
    }
    /**
     * The seven review stages of every cycle, newest cycle first: items with their result and reason,
     * the stage reasons, remark, voice, reviewer and time.
     *
     * @return array<int, array>
     */
    public function checklists(DesignTask $task): array
    {
        $cycles = OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderByDesc('cycle_no')->get();
        $stages = OperationsReviewStage::query()->with('items')->whereIn('review_cycle_id', $cycles->pluck('id'))->get()->groupBy('review_cycle_id');
        $userIds = $stages->flatten()->flatMap(fn (OperationsReviewStage $s) => [$s->reviewed_by, $s->remarks_by, ...$s->items->pluck('reviewed_by')])->filter()->unique();
        $names = User::query()->whereIn('id', $userIds)->pluck('name', 'id');
        $result = fn (?string $r) => match ($r) {
            OperationsReviewItem::PASSED => ['Passed', 'passed'],
            OperationsReviewItem::FAILED => ['Failed', 'failed'],
            default => ['Not Checked', 'none'],
        };

        return $cycles->map(function (OperationsReviewCycle $cycle) use ($stages, $names, $result, $task) {
            $saved = ($stages->get($cycle->id) ?? collect())->keyBy('stage_key');

            return [
                'label' => $cycle->label(),
                'cycle_no' => $cycle->cycle_no,
                'status' => ucwords(str_replace('_', ' ', (string) $cycle->status)),
                'started_at' => $cycle->started_at,
                'done_at' => $cycle->verified_at ?? $cycle->correction_requested_at ?? $cycle->completed_at,
                'stages' => collect(ReviewChecklist::stageKeys())->map(function (string $key) use ($saved, $names, $result, $task) {
                    /** @var OperationsReviewStage|null $stage */
                    $stage = $saved->get($key);
                    $items = $stage ? $stage->items->keyBy('item_key') : collect();

                    return [
                        'number' => ReviewChecklist::stageNumber($key),
                        'label' => ReviewChecklist::stageLabel($key),
                        'result' => match ($stage?->result) {
                            OperationsReviewStage::RESULT_VERIFIED => ['Verified', 'passed'],
                            OperationsReviewStage::RESULT_CORRECTION => ['Correction Required', 'failed'],
                            null => ['Not Reviewed', 'none'],
                            default => ['In Progress', 'none'],
                        },
                        'items' => collect(ReviewChecklist::items($key))->map(function (string $label, string $itemKey) use ($items, $key, $names, $result, $task) {
                            $item = $items->get($itemKey);

                            return [
                                'label' => $label,
                                'result' => $result($item?->result),
                                'reason' => $item?->result === OperationsReviewItem::FAILED ? ReviewChecklist::reasonLabel($key, $item->reason_key) : null,
                                'issue' => $item?->issue,
                                'by' => $item?->reviewed_by ? ($names[$item->reviewed_by] ?? null) : null,
                                'at' => $item?->reviewed_at,
                                'voice' => $item && filled($item->voice_path) ? route('operations.submissions.voice', [$task->task_id, $item->id]) : null,
                            ];
                        })->values()->all(),
                        'reasons' => collect((array) ($stage?->reasons ?? []))->map(fn ($r) => ReviewChecklist::reasonLabel($key, (string) $r) ?? (string) $r)->filter()->values()->all(),
                        'remark' => $stage?->remarks,
                        'voice' => $stage && filled($stage->voice_path) ? route('operations.submissions.stage-voice', [$task->task_id, $stage->id]) : null,
                        'by' => $stage?->reviewed_by ? ($names[$stage->reviewed_by] ?? null) : null,
                        'at' => $stage?->saved_at,
                    ];
                })->all(),
            ];
        })->all();
    }
}
