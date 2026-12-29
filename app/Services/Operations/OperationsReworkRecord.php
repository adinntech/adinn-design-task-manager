<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReworkSubmission;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only: every Operations rework round of a ticket, newest first. Each round holds the complete Operations
 * checklist with its answers and remarks, and what the Designer sent back for it. Shown to the Designer, BD and Admin.
 */
class OperationsReworkRecord
{
    /** @return list<array<string, mixed>> */
    public function rounds(DesignTask $task): array
    {
        $submissions = OperationsReworkSubmission::query()->with(['submitter:id,name', 'verifier:id,name', 'returner:id,name'])
            ->where('design_task_id', $task->id)->orderByDesc('attempt')->get()->groupBy('review_cycle_id');

        return OperationsReviewCycle::query()->with(['stages.items', 'remarks.creator:id,name'])
            ->where('design_task_id', $task->id)->whereNotNull('correction_requested_at')->orderByDesc('cycle_no')->get()
            ->map(fn (OperationsReviewCycle $cycle) => [
                'cycle_id' => (int) $cycle->id,
                'label' => 'Rework '.((int) $cycle->rework_no + 1),
                'open' => $cycle->status === OperationsReviewCycle::STATUS_CORRECTION_REQUESTED && $task->hasOpenOperationsCorrection(),
                'sent_at' => $cycle->correction_requested_at,
                'sent_by' => $cycle->remarks->first()?->creator?->name,
                'deadline' => $cycle->rework_deadline_at,
                'failed' => $cycle->remarks->count(),
                'stages' => $this->checklist($task, $cycle),
                'submission' => ($s = $submissions->get($cycle->id)?->firstWhere('returned_at', null)) ? $this->submission($s) : null,
                // What BD sent back to the Designer in this round, newest first.
                'returned' => collect($submissions->get($cycle->id))->whereNotNull('returned_at')->map(fn ($s) => $this->submission($s))->values()->all(),
            ])->all();
    }

    /** The complete Operations checklist of a round. @return list<array{key: string, label: string, remark: ?string, items: list<array<string, mixed>>}> */
    public function checklist(DesignTask $task, OperationsReviewCycle $cycle): array
    {
        $rows = $cycle->stages->keyBy('stage_key');
        $remarks = $cycle->remarks->keyBy(fn ($r) => $r->stage_key.'|'.$r->item_key);
        $stages = [];

        foreach (ReviewChecklist::STAGES as $key => $definition) {
            $row = $rows->get($key);
            $results = $row ? $row->items->pluck('result', 'item_key') : collect();
            $items = [];
            foreach ($definition['items'] as $itemKey => $label) {
                $remark = $remarks->get($key.'|'.$itemKey);
                $items[] = [
                    'key' => $itemKey,
                    'label' => $remark?->item_label ?? $label,
                    'status' => $remark ? 'failed' : OperationsReviewItem::statusOf($results->get($itemKey)),
                    'remark_id' => $remark?->id,
                    'code' => $remark?->remark_code,
                    'issue' => $remark?->issue,
                    // What is wrong, in words: the reason Operations chose. The label states the check itself ("... are correct.").
                    'problem' => trim((string) preg_replace('/^Reason:\s*/i', '', (string) $remark?->issue)) ?: ($remark?->item_label ?? $label),
                    'instruction' => $remark?->instruction,
                    'voice_url' => $remark && filled($remark->voice_path) ? route('tasks.operations-remarks.voice', [$task, $remark]) : null,
                ];
            }
            $stages[] = ['key' => $key, 'label' => $definition['label'], 'remark' => $row?->remarks, 'items' => $items];
        }

        return $stages;
    }

    /** @return array<string, mixed> */
    private function submission(OperationsReworkSubmission $s): array
    {
        return [
            'at' => $s->submitted_at,
            'by' => $s->submitter?->name,
            'remarks' => $s->remarks,
            'verified_at' => $s->verified_at,
            'verified_by' => $s->verifier?->name,
            'attempt' => $s->attempt,
            'returned_at' => $s->returned_at,
            'returned_by' => $s->returner?->name,
            'return_reason' => $s->return_reason,
            'answers' => collect($s->checklist)->flatMap(fn ($stage) => collect($stage['items'])->mapWithKeys(fn ($i) => [$stage['key'].'|'.$i['key'] => $i]))->all(),
            'files' => array_map(fn ($f) => [
                'name' => $f['name'],
                'size' => SubmissionOverview::size((int) ($f['size'] ?? 0)),
                // The same address the Progress Updates tab uses for this file.
                'url' => $url = Storage::disk($f['disk'] ?? 'spaces')->url($f['path']),
                'picture' => in_array(strtolower(pathinfo((string) $f['name'], PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp', 'gif'], true) ? $url : null,
            ], $s->files),
            'previous_handover' => $s->previous_handover,
        ];
    }
}
