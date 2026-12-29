<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReworkSubmission;
use App\Models\User;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Operational Team job page -> Progress -> Rework Progress. Read-only: it counts and lists the rework
 * records already kept for the job and never writes, so no correction or submission is created or changed.
 *
 *  - A rework round is a review cycle in which Operations sent corrections (Rework N = cycle rework_no N - 1).
 *  - A correction is one failed checklist item (operations_correction_remarks row).
 *  - A resubmission is one Designer submission event: a operations_rework_submissions row (each Submit,
 *    also after BD returned it). Older jobs handed back before those rows existed count their hand-back
 *    to Operations (the next cycle's resubmitted_at) as the one event. Files are never counted.
 *  - Resolved is the existing resolution_status 'resolved' (set at the final approval); a resubmission
 *    only marks a correction 'addressed' (shown as Resubmitted), never resolved.
 */
class ReworkProgressService
{
    /**
     * @param  array<int, string>  $voices  correction remark id => voice note URL
     * @param  array|null  $resubmission  SubmissionOverview::resubmission() (files by version, links by round)
     */
    public function build(DesignTask $task, array $voices = [], ?array $resubmission = null): array
    {
        $remarks = OperationsCorrectionRemark::query()->with('creator:id,name')
            ->where('design_task_id', $task->id)->orderBy('sequence')->get()->groupBy('review_cycle_id');
        $cycles = OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderBy('cycle_no')->get();
        $names = User::query()->whereIn('id', $cycles->pluck('resubmitted_by')->filter()->unique())->pluck('name', 'id');
        $submissions = OperationsReworkSubmission::query()->with(['submitter:id,name', 'returner:id,name', 'verifier:id,name'])
            ->where('design_task_id', $task->id)->orderBy('attempt')->get()->groupBy('review_cycle_id');
        $latestVersion = OperationsReworkService::submittedVersion($task);

        $rounds = $cycles->filter(fn (OperationsReviewCycle $c) => $remarks->has($c->id))->map(function (OperationsReviewCycle $cycle) use ($task, $remarks, $cycles, $submissions, $voices, $resubmission, $latestVersion, $names) {
            $round = (int) $cycle->rework_no + 1;
            $items = $remarks->get($cycle->id);
            $handBack = $cycles->first(fn (OperationsReviewCycle $c) => (int) $c->rework_no === $round && $c->resubmitted_at !== null);
            $resolved = $items->where('resolution_status', 'resolved')->count();

            $events = ($submissions->get($cycle->id) ?? collect())->map(fn (OperationsReworkSubmission $s) => [
                'number' => (int) $s->attempt,
                'at' => $s->submitted_at,
                'by' => $s->submitter?->name,
                'note' => $s->remarks,
                'creatives' => collect($s->files ?? [])->map(fn ($f) => ['name' => (string) ($f['name'] ?? basename((string) ($f['path'] ?? ''))), 'size' => isset($f['size']) ? SubmissionOverview::size((int) $f['size']) : null])->filter(fn ($f) => $f['name'] !== '')->values()->all(),
                'state' => match (true) {
                    $s->returned_at !== null => ['label' => 'Returned by BD', 'tone' => 'red', 'note' => trim('Returned '.($s->returner ? 'by '.$s->returner->name.' ' : '').'on '.$s->returned_at->format('d M Y, g:i a').($s->return_reason ? '. Reason: '.$s->return_reason : ''))],
                    $s->verified_at !== null && $handBack !== null => ['label' => 'Resubmitted to Operations', 'tone' => 'green', 'note' => 'Verified by BD'.($s->verifier ? ' ('.$s->verifier->name.')' : '').', then sent to Operations on '.$handBack->resubmitted_at->format('d M Y, g:i a').'.'],
                    $s->verified_at !== null => ['label' => 'Verified by BD', 'tone' => 'blue', 'note' => 'The Designer is preparing the corrected Printing File.'],
                    default => ['label' => 'With BD for verification', 'tone' => 'orange', 'note' => null],
                },
                'handed_back' => $s->verified_at !== null && $s->returned_at === null && $handBack !== null,
            ])->values();

            if ($events->isEmpty() && $handBack !== null) { // handed back before submission rows were kept
                $events = collect([[
                    'number' => 1, 'at' => $handBack->resubmitted_at, 'by' => $names[$handBack->resubmitted_by] ?? null, 'note' => $handBack->resubmission_note,
                    'creatives' => [], 'state' => ['label' => 'Resubmitted to Operations', 'tone' => 'green', 'note' => null], 'handed_back' => true,
                ]]);
            }

            // Printing File version of this round's resubmission: version Rework N + 1.
            $version = $round + 1;
            $current = $version === $latestVersion;
            $files = $resubmission === null ? [] : ($current ? $resubmission['latest'] : ($resubmission['previous'][OperationsReviewCycle::labelFor($round)] ?? []));
            $links = $resubmission === null ? [] : ($current
                ? collect($resubmission['links'])->map(fn ($l) => ['url' => $l['url'], 'new' => $l['new'], 'active' => true])->all()
                : collect($resubmission['previous_links'][OperationsReviewCycle::labelFor($round)] ?? [])->map(fn ($url) => ['url' => $url, 'new' => null, 'active' => false])->all());

            return [
                'round' => $round,
                'sent_at' => $cycle->correction_requested_at ?? $items->first()->created_at,
                'sent_by' => $items->first()->creator?->name,
                'deadline' => $cycle->rework_deadline_at,
                'total' => $items->count(),
                'resolved' => $resolved,
                'pending' => $items->count() - $resolved,
                'resubmissions' => $events->count(),
                'status' => $this->status($task, $items, $handBack),
                'corrections' => $items->map(fn (OperationsCorrectionRemark $r) => [
                    'code' => $r->remark_code,
                    'stage' => (ReviewChecklist::hasStage($r->stage_key) ? 'Stage '.ReviewChecklist::stageNumber($r->stage_key).' · ' : '').ReviewChecklist::stageLabel($r->stage_key),
                    'item' => rtrim((string) $r->item_label, '.'),
                    'reason' => Str::after((string) $r->issue, 'Reason: '),
                    'remark' => $r->instruction,
                    'voice' => $voices[$r->id] ?? null,
                    'resolution' => $r->resolution_status,
                    'resolution_label' => OperationsCorrectionRemark::RESOLUTION_LABELS[$r->resolution_status] ?? Str::headline((string) $r->resolution_status),
                ])->values()->all(),
                'events' => $events->sortByDesc('number')->values()->all(),
                'version' => $version,
                'files' => $files,
                'files_current' => $current,
                'links' => $links,
                'handed_back_at' => $handBack?->resubmitted_at,
            ];
        })->sortByDesc('round')->values();

        return [
            'summary' => [
                'corrections' => $rounds->sum('total'),
                'rounds' => $rounds->count(),
                'resubmitted' => $rounds->sum('resubmissions'),
                'resolved' => $rounds->sum('resolved'),
            ],
            'rounds' => $rounds->all(),
            'original' => $resubmission['previous']['Original Submission'] ?? [],
            'original_links' => $resubmission['previous_links']['Original Submission'] ?? [],
        ];
    }

    /** Current status of a round, from the recorded states only. */
    private function status(DesignTask $task, Collection $items, ?OperationsReviewCycle $handBack): array
    {
        return match (true) {
            $items->every(fn ($r) => $r->resolution_status === 'resolved') => ['label' => 'Resolved', 'tone' => 'green'],
            $handBack !== null => ['label' => 'Resubmitted to Operations', 'tone' => 'blue'],
            $task->status === DesignTask::STATUS_OPERATION_REWORK_REVIEW => ['label' => 'With BD for verification', 'tone' => 'orange'],
            $task->status === DesignTask::STATUS_PREPARE_PRINTING_FILE => ['label' => 'Preparing corrected Printing File', 'tone' => 'orange'],
            default => ['label' => 'With Designer', 'tone' => 'red'],
        };
    }
}
