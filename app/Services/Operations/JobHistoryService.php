<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\DesignTaskEditHistory;
use App\Models\OperationsDeadlineHistory;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Models\PrintingEvent;
use App\Models\User;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Operational Team job page -> History tab (Pipeline History and Edit History). Read-only: it only
 * reads records that were written when each activity happened, for this one job, and never adds,
 * changes or removes a record. Opening or refreshing the page therefore never creates an event.
 */
class JobHistoryService
{
    /** Roles with their own colour on the History cards; anything else shows as System. */
    public const ROLES = ['designer', 'bd', 'operations', 'operations_head', 'printing_manager', 'printer', 'admin', 'designer_head'];

    /** Role names as the Operational Team module words them (the rest come from User::ROLE_LABELS). */
    private const ROLE_LABELS = ['operations' => 'Operational Team', 'operations_head' => 'Operational Team Head', 'printer' => 'Printer'];

    /** Printing actions that are about a job (the schedule actions are about the machines, not a job). */
    private const PRINT_FIELDS = ['route_changed' => 'Production Route', 'machine_reallocated' => 'Machine'];

    public function __construct(private SubmissionReviewService $review)
    {
    }

    /** Review-session events that are folded into one Operational Review card (per review round). */
    private const REVIEW_EVENTS = [
        'submission_opened', 'status_yet_to_review', 'review_started', 'stage_started', 'item_marked', 'reasons_selected', 'remark_submitted',
        'voice_recorded', 'voice_deleted', 'stage_saved', 'stages_carried_over', 'all_stages_verified', 'printing_method_selected',
        'initial_deadline_recorded', 'outsource_details_entered', 'deadline_confirmed', 'deadline_modified', 'outsource_details_submitted',
        'review_verified', 'moved_to_print_queue', 'moved_to_outsource', 'remark_created', 'correction_requested', 'designer_notified', 'rework_round_created',
    ];

    /**
     * Every recorded activity of the job as one row per record, oldest first (the original sequence).
     * Used inside the grouped cards of pipeline().
     *
     * @return Collection<int, array>
     */
    public function events(DesignTask $task): Collection
    {
        $events = collect($this->review->history($task, 'all'))
            ->flatMap(fn (array $round) => $round['entries'])
            ->map(function (array $e) {
                [$title, $description] = $this->itemText($e);
                $status = ($e['previous_status'] || $e['new_status']) && $e['previous_status'] !== $e['new_status']
                    ? ($e['previous_status'] ?? '—').' → '.($e['new_status'] ?? '—')
                    : null;

                return $this->event($title, $description, $e['user'] ?? null, $e['role'] ?? null, $e['at'], 'o'.$e['sort'], [
                    'remarks' => $e['remarks'] ?? null,
                    'code' => $e['remark_code'] ?? null,
                    'status' => $status,
                    'stage' => ($e['event'] ?? null) === 'item_marked' ? null : ($e['stage'] ?? null),
                    'kind' => isset($e['event']) ? 'ops' : 'designer',
                    'key' => $e['event'] ?? $e['category'] ?? null,
                    'category' => $e['category'] ?? null,
                    'cycle_no' => (int) ($e['cycle_no'] ?? 1),
                ]);
            });

        PrintingEvent::query()
            ->where('design_task_id', $task->id)
            ->whereNotIn('action', PrintingEvent::SCHEDULE)
            ->orderBy('id')
            ->get()
            ->each(function (PrintingEvent $p) use ($events) {
                $machine = $p->machine ? (config('printing.machines.'.$p->machine.'.name') ?: $p->machine) : null;
                $changed = $p->previous_value !== null && $p->previous_value !== '' && $p->previous_value !== $p->new_value;
                $description = collect([
                    $changed ? 'From '.$p->previous_value.' to '.$p->new_value : $p->new_value,
                    $machine && ! str_contains((string) $p->new_value, $machine) ? 'Machine: '.$machine : null,
                    $p->reason ? 'Reason: '.$p->reason : null,
                ])->filter(fn ($v) => $v !== null && $v !== '')->implode(' · ');

                $events->push($this->event($p->label(), $description ?: null, $p->user_name, $p->user_role, $p->created_at, 'p'.str_pad((string) $p->id, 12, '0', STR_PAD_LEFT), [
                    'kind' => 'print', 'key' => $p->action,
                    'print' => ['machine' => $machine, 'previous' => $p->previous_value, 'new' => $p->new_value, 'reason' => $p->reason],
                ]));
            });

        return $events->filter(fn (array $r) => $r['at'] !== null)
            ->sortBy(fn (array $r) => [$r['at']->getTimestamp(), $r['sort']])
            ->values();
    }

    /**
     * Pipeline History: the job's activities as grouped cards, latest first. Related records of one
     * activity (a review round, a Designer resubmission, a machine allocation, a printing session) form
     * one card; every original record stays inside its card ('events', original order), so nothing is lost.
     *
     * @return Collection<int, array{key: string, title: string, summary: list<string>, user: string, role: string, role_label: string, at: \Carbon\CarbonInterface, sections: list<array>, events: list<array>}>
     */
    public function pipeline(DesignTask $task): Collection
    {
        $groups = [];
        $order = [];
        $printing = 0;
        $session = null;
        $allocation = null;
        $reworkRound = 0; // the latest round Operations sent for rework (set when its correction_requested is passed)
        $put = function (string $key, string $type, array $e, array $extra = []) use (&$groups, &$order) {
            if (! isset($groups[$key])) {
                $groups[$key] = ['key' => $key, 'type' => $type, 'events' => []] + $extra;
                $order[] = $key;
            }
            $groups[$key]['events'][] = $e;
        };

        foreach ($this->events($task) as $i => $e) {
            $key = $e['key'];
            if ($e['kind'] === 'designer') {
                $put('handover', 'handover', $e);
            } elseif ($e['kind'] === 'ops' && in_array($e['category'], ['rework', 'files'], true)) {
                // Rework and file records belong to the round being corrected, whichever review round they were logged under.
                $round = $reworkRound ?: max(1, $key === 'rework_resubmitted' ? $e['cycle_no'] - 1 : $e['cycle_no']);
                $put('rework:'.$round, 'rework', $e, ['round' => $round]);
            } elseif ($e['kind'] === 'ops' && in_array($key, self::REVIEW_EVENTS, true)) {
                $put('review:'.$e['cycle_no'], 'review', $e, ['cycle_no' => $e['cycle_no']]);
                if ($key === 'correction_requested') {
                    $reworkRound++;
                }
            } elseif ($e['kind'] === 'print' && $key === 'machine_allocated') {
                $allocation = 'alloc:'.$i;
                // The route confirmed just before, by the same user, is the first step of the same allocation.
                $prev = $order !== [] ? $groups[end($order)] : null;
                if ($prev && $prev['type'] === 'single' && ($prev['events'][0]['key'] ?? null) === 'route_confirmed' && $prev['events'][0]['user'] === $e['user']) {
                    array_pop($order);
                    unset($groups[$prev['key']]);
                    $put($allocation, 'allocation', $prev['events'][0]);
                }
                $put($allocation, 'allocation', $e);
            } elseif ($e['kind'] === 'print' && in_array($key, PrintingEvent::PRODUCTION, true)) {
                if ($key === 'started' || $session === null) {
                    $session = 'print:'.(++$printing);
                }
                $put($session, 'printing', $e, ['no' => $printing]);
                if ($key === 'completed') {
                    $session = null;
                }
            } else {
                $put('single:'.$i, 'single', $e);
            }
        }

        $cycles = OperationsReviewCycle::query()->with('stages.items')->where('design_task_id', $task->id)->get()->keyBy('cycle_no');
        $deadlines = OperationsDeadlineHistory::query()->where('design_task_id', $task->id)->where('kind', 'initial')->get()->keyBy('review_cycle_id');

        return collect($order)
            ->map(fn (string $key) => $this->card($groups[$key], $task, $cycles, $deadlines, $printing))
            ->sortBy(fn (array $c) => [$c['at']->getTimestamp(), $c['sort']])
            ->reverse()
            ->values();
    }

    /** One Pipeline History card from a group of original records. */
    private function card(array $g, DesignTask $task, Collection $cycles, Collection $deadlines, int $sessions): array
    {
        $events = $g['events'];
        $last = end($events);
        $first = $events[0];
        $has = fn (string $k) => collect($events)->contains('key', $k);
        $find = fn (string $k) => collect($events)->firstWhere('key', $k);
        $lead = $first;
        $summary = [];
        $sections = [];

        switch ($g['type']) {
            case 'review':
                $cycle = $cycles->get($g['cycle_no']);
                $stages = $cycle ? $cycle->stages->keyBy('stage_key') : collect();
                $items = $stages->flatMap(fn ($s) => $s->items);
                $passed = $items->where('result', OperationsReviewItem::PASSED)->count();
                $failed = $items->where('result', OperationsReviewItem::FAILED)->count();
                $done = $stages->filter(fn ($s) => in_array($s->result, [OperationsReviewStage::RESULT_VERIFIED, OperationsReviewStage::RESULT_CORRECTION], true))->count();
                $total = ReviewChecklist::count();
                $round = OperationsReviewCycle::labelFor(max(0, (int) ($cycle?->rework_no ?? $g['cycle_no'] - 1)));
                if ($has('review_verified')) {
                    $title = 'Operational Review Completed';
                    $lead = $find('review_verified');
                } elseif ($has('correction_requested')) {
                    $title = 'Operational Review · Sent for Rework '.((int) ($cycle?->rework_no ?? $g['cycle_no'] - 1) + 1);
                    $lead = $find('correction_requested');
                } elseif ($has('review_started')) {
                    $title = 'Operational Review in Progress';
                    $lead = $find('review_started');
                } else {
                    $title = 'Job Opened by the Operational Team';
                }
                if ($has('review_started') || $done > 0) {
                    $summary[] = $done === $total ? "All {$total} review stages completed." : "{$done} of {$total} review stages completed.";
                    $summary[] = $passed.' checklist '.Str::plural('item', $passed).' passed'.($failed ? ', '.$failed.' failed' : '').'.';
                }
                $summary[] = 'Reviewed submission: '.$round.'.';
                if ($cycle?->printing_method && $has('review_verified')) {
                    $summary[] = 'Production Method: '.(DesignTask::PRINTING_METHODS[$cycle->printing_method] ?? Str::headline($cycle->printing_method)).'.';
                }
                if ($cycle?->approved_version) {
                    $summary[] = 'Approved Printing File: Version '.$cycle->approved_version.'.';
                }
                if ($cycle && ($d = $deadlines->get($cycle->id))) {
                    $summary[] = 'Printing File Deadline: '.$d->deadline_at->format('d M Y, h:i A').'.';
                }
                if ($has('correction_requested')) {
                    $summary[] = $failed.' '.Str::plural('correction', $failed).' sent to the Designer'.($cycle?->rework_deadline_at ? ' · Rework Deadline: '.$cycle->rework_deadline_at->format('d M Y, h:i A') : '').'.';
                }
                if ($has('review_verified')) {
                    $summary[] = 'Approved by: '.$lead['user'].'.';
                }
                foreach (ReviewChecklist::stageKeys() as $stageKey) {
                    if (! ($stage = $stages->get($stageKey))) {
                        continue;
                    }
                    $byItem = $stage->items->keyBy('item_key');
                    $sections[] = [
                        'title' => 'Stage '.ReviewChecklist::stageNumber($stageKey).' · '.ReviewChecklist::stageLabel($stageKey),
                        'state' => match ($stage->result) { OperationsReviewStage::RESULT_VERIFIED => 'Passed', OperationsReviewStage::RESULT_CORRECTION => 'Correction required', default => 'Not completed' },
                        'tone' => match ($stage->result) { OperationsReviewStage::RESULT_VERIFIED => 'good', OperationsReviewStage::RESULT_CORRECTION => 'bad', default => 'muted' },
                        'rows' => collect(ReviewChecklist::items($stageKey))->map(function ($label, $itemKey) use ($byItem, $stageKey) {
                            $item = $byItem->get($itemKey);
                            $result = $item?->result ?? OperationsReviewItem::NOT_CHECKED;

                            return [
                                'mark' => match ($result) { OperationsReviewItem::PASSED => 'pass', OperationsReviewItem::FAILED => 'fail', default => 'none' },
                                'text' => rtrim((string) $label, '.'),
                                'note' => $result === OperationsReviewItem::FAILED ? trim(collect([ReviewChecklist::reasonLabel($stageKey, $item?->reason_key), $item?->instruction])->filter()->join(' · ')) ?: null : null,
                            ];
                        })->values()->all(),
                        'remarks' => $stage->remarks,
                    ];
                }
                break;

            case 'handover':
                $move = $find('submission');
                $title = 'Submitted by the Designer';
                $lead = $move ?? $first;
                $summary[] = $move ? trim((string) $move['description']) : 'Submitted files updated.';
                if (($changes = count($events) - ($move ? 1 : 0)) > 0) {
                    $summary[] = $changes.' file and link '.Str::plural('update', $changes).' recorded.';
                }
                break;

            case 'rework':
                $done = $find('rework_resubmitted');
                $title = $done ? 'Designer Resubmitted · Rework '.$g['round'] : 'Rework '.$g['round'].' with the Designer';
                $lead = $done ?? $last;
                foreach ($events as $e) {
                    $summary[] = $e['title'].($e['at'] ? ' · '.$e['at']->format('d M Y, h:i A') : '').($e['user'] !== 'System' ? ' · '.$e['user'] : '');
                }
                break;

            case 'allocation':
                $alloc = $find('machine_allocated');
                $title = 'Machine Allocated';
                $lead = $alloc;
                [$machine, $pass] = array_pad(array_map('trim', explode('·', (string) $alloc['print']['new'], 2)), 2, null);
                $summary[] = 'Machine: '.($machine ?: ($alloc['print']['machine'] ?? '—')).'.';
                if ($pass) {
                    $summary[] = 'Pass Selection: '.$pass.'.';
                }
                if ($route = $find('route_confirmed')) {
                    $summary[] = 'Production route: '.($route['print']['new'] ?: '—').'.';
                }
                $summary[] = 'Allocated by: '.$alloc['user'].'.';
                break;

            case 'printing':
                $start = $find('started');
                $end = $find('completed');
                $pauses = collect($events)->where('key', 'stopped');
                $resumes = collect($events)->where('key', 'resumed');
                $title = ($end ? 'Printing Completed' : 'Printing in Progress').($sessions > 1 ? ' · Session '.$g['no'] : '');
                $lead = $end ?? $start ?? $first;
                $machine = collect($events)->pluck('print.machine')->filter()->first();
                if ($machine) {
                    $summary[] = 'Machine: '.$machine.'.';
                }
                $summary[] = 'Printed by: '.collect($events)->pluck('user')->unique()->join(', ').'.';
                if ($start) {
                    $summary[] = 'Started: '.$start['at']->format('d M Y, h:i A').($end ? ' · Completed: '.$end['at']->format('d M Y, h:i A') : '').'.';
                }
                $summary[] = $pauses->count().' '.Str::plural('pause', $pauses->count()).($pauses->isNotEmpty() ? ' ('.$pauses->pluck('print.reason')->filter()->unique()->join(', ').')' : '').', '.$resumes->count().' '.Str::plural('resume', $resumes->count()).'.';
                if ($end && filled($end['print']['new'])) {
                    $summary[] = 'Completed: '.rtrim((string) $end['print']['new'], '.').'.'; // artworks and sq. ft. as recorded
                }
                break;

            default:
                $title = $first['title'];
                $summary = array_values(array_filter([$first['description'], $first['status'] ? 'Status: '.$first['status'] : null, $first['remarks'] ? 'Remarks: '.$first['remarks'] : null]));
        }

        return [
            'key' => $g['key'],
            'title' => $title,
            'summary' => array_values(array_filter($summary, fn ($l) => filled($l))),
            'user' => $lead['user'],
            'role' => $lead['role'],
            'role_label' => $lead['role_label'],
            'at' => $last['at'],
            'sort' => $last['sort'],
            'sections' => $sections,
            'events' => $events,
        ];
    }
    /**
     * Every recorded change of a value (field, previous value, updated value), latest first.
     *
     * @return Collection<int, array{field: string, old: ?string, new: ?string, note: ?string, user: string, role: string, role_label: string, at: \Carbon\CarbonInterface, sort: string}>
     */
    public function edits(DesignTask $task): Collection
    {
        $edits = collect();
        $format = fn ($at) => $at?->format('d M Y, g:i a');

        DesignTaskEditHistory::query()->with('editor:id,name,role')->where('design_task_id', $task->id)->orderBy('id')->get()
            ->each(fn (DesignTaskEditHistory $h) => $edits->push($this->edit($h->field_name, $h->old_value, $h->new_value, null, $h->editor?->name, $h->editor?->role, $h->created_at, 'e'.$h->id)));

        OperationsDeadlineHistory::query()->with('changer:id,name,role')->where('design_task_id', $task->id)->whereNotNull('previous_deadline_at')->orderBy('id')->get()
            ->each(fn (OperationsDeadlineHistory $h) => $edits->push($this->edit('Printing File Deadline', $format($h->previous_deadline_at), $format($h->deadline_at), $h->reason, $h->changer?->name, $h->changer?->role, $h->created_at, 'd'.$h->id)));

        PrintingEvent::query()->where('design_task_id', $task->id)->whereIn('action', array_keys(self::PRINT_FIELDS))->whereNotNull('previous_value')->orderBy('id')->get()
            ->each(fn (PrintingEvent $p) => $edits->push($this->edit(self::PRINT_FIELDS[$p->action], $p->previous_value, $p->new_value, $p->reason, $p->user_name, $p->user_role, $p->created_at, 'p'.$p->id)));

        return $this->latestFirst($edits->filter(fn (array $e) => $e['at'] !== null && $e['old'] !== $e['new']));
    }

    /** A checklist mark reads as "Checklist item passed/failed" with the stage and item underneath. */
    private function itemText(array $e): array
    {
        $description = $e['description'] ?? null;
        if (($e['event'] ?? null) !== 'item_marked' || ! is_string($description)) {
            return [$e['title'] ?? (string) $description, $description];
        }

        // Recorded as "Stage - Item: ✓ marked.", "...: ✗ marked (reason: X)." or "...: mark cleared."
        if (! preg_match('/^(.*):\s*(✓ marked|✗ marked|mark cleared)\s*(?:\(reason:\s*(.*)\))?\.?$/us', $description, $m)) {
            return [$e['title'] ?? $description, $description];
        }
        $title = match ($m[2]) { '✓ marked' => 'Checklist item passed', '✗ marked' => 'Checklist item failed', default => 'Checklist mark cleared' };

        return [$title, trim($m[1]).(! empty($m[3]) ? ' · Reason: '.trim($m[3]) : '')];
    }

    private function event(string $title, ?string $description, ?string $user, ?string $role, $at, string $sort, array $extra = []): array
    {
        return [
            'title' => $title,
            'description' => $description,
            'remarks' => $extra['remarks'] ?? null,
            'code' => $extra['code'] ?? null,
            'status' => $extra['status'] ?? null,
            'stage' => $extra['stage'] ?? null,
            'kind' => $extra['kind'] ?? null,
            'key' => $extra['key'] ?? null,
            'category' => $extra['category'] ?? null,
            'cycle_no' => $extra['cycle_no'] ?? null,
            'print' => $extra['print'] ?? null,
            ...$this->who($user, $role),
            'at' => $at,
            'sort' => $sort,
        ];
    }

    private function edit(string $field, ?string $old, ?string $new, ?string $note, ?string $user, ?string $role, $at, string $sort): array
    {
        return ['field' => $field, 'old' => $old, 'new' => $new, 'note' => $note, ...$this->who($user, $role), 'at' => $at, 'sort' => $sort];
    }

    private function who(?string $user, ?string $role): array
    {
        $key = in_array($role, self::ROLES, true) ? $role : 'default';

        return [
            'user' => $user ?: 'System',
            'role' => $key,
            'role_label' => $key === 'default' ? 'System' : (self::ROLE_LABELS[$key] ?? User::ROLE_LABELS[$key] ?? ucwords(str_replace('_', ' ', $key))),
        ];
    }

    private function latestFirst(Collection $rows): Collection
    {
        return $rows->filter(fn (array $r) => $r['at'] !== null)
            ->sortBy(fn (array $r) => [$r['at']->getTimestamp(), $r['sort']])
            ->reverse()
            ->values();
    }
}
