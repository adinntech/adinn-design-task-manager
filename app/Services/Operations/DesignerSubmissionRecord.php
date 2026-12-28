<?php

namespace App\Services\Operations;

use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\Printing\PreviewMatchService;
use App\Support\Designer\HandoverChecklist;
use Illuminate\Support\Str;

/**
 * What the Designer submitted with "Move to Operations", for the read-only Operations tab of a completed task.
 * Only saved values are used: what an older task never had is null (or an empty list) and is shown as such, never as
 * an unticked box.
 */
class DesignerSubmissionRecord
{
    /** History rows that moved a ticket to Operations: the current flow and the two older ones. */
    private const SOURCES = ['moved_to_operations', 'bd_move_to_operations', 'designer_operations_submit'];

    public function __construct(private readonly PreviewMatchService $previews) {}

    /** @return array{details: array<string, ?string>, stages: list<array<string, mixed>>, ticked: int, boxes: int, print: array<string, string>, rows: array<string, list<array<string, string>>>, total: ?string, previews: list<array<string, mixed>>, resubmissions: list<array<string, ?string>>} */
    public function for(DesignTask $task): array
    {
        $stages = $this->stages($task);
        $options = array_merge([], ...array_column($stages, 'options'));
        $rows = $this->printRows($task);

        return [
            'details' => $this->details($task),
            'stages' => $stages,
            'ticked' => count(array_filter($options, fn ($o) => $o['answer'] === DesignerHandoverItem::VERIFIED)),
            'boxes' => count($options),
            'print' => array_filter([
                'Print Type' => $task->printTypeLabel(),
                'Material' => $task->print_material,
                'Sq. Ft.' => $task->print_sq_ft !== null ? self::number($task->print_sq_ft) : null,
                'Requested Delivery Date & Time' => $task->requested_delivery_at?->format('d M Y, h:i A'),
            ], fn ($v) => filled($v)),
            'rows' => $rows,
            'total' => $rows === [] ? null : number_format((float) collect($task->print_detail_rows)->sum(fn ($r) => (float) ($r['sq_ft'] ?? 0)), 2),
            'previews' => $this->previews->decisions($task),
            'resubmissions' => $this->resubmissions($task),
        ];
    }

    /** @return array<string, ?string> null: not recorded for this task */
    private function details(DesignTask $task): array
    {
        $mover = $task->operationsHandedOverBy;
        $designer = $mover?->role === 'designer' ? $mover : $task->designer;
        $move = DesignTaskStatusHistory::query()->where('design_task_id', $task->id)->whereIn('change_source', self::SOURCES)->latest('id')->first();

        $details = [
            'Submitted On' => ($task->operations_handed_over_at ?? $move?->created_at)?->format('d M Y, h:i A'),
            'Designer' => $designer?->name,
            'Operations Team' => $task->operations_team_label,
            'Vertical' => $task->vertical ? IncomingSubmissionService::verticalLabel($task->vertical) : null,
            'Project Number' => $task->zoho_project_number,
            'Client Name' => $task->party_name,
        ];

        return $details + array_filter([
            'Moved By' => $mover && $mover->id !== $designer?->id ? $mover->name : null, // in an older flow BD moved it
            'Print ID' => $task->print_id,
            'Handover Note' => $move?->note,
        ], fn ($v) => filled($v));
    }

    /**
     * Every checkbox of the form with its saved answer; empty when the task has no checklist at all.
     *
     * @return list<array{label: string, saved_at: ?string, saved_by: ?string, options: list<array{key: string, label: string, answer: ?string}>}>
     */
    private function stages(DesignTask $task): array
    {
        $answers = DesignerHandoverItem::query()->where('design_task_id', $task->id)->orderBy('id')->get()->groupBy('stage_key');
        if ($answers->isEmpty()) {
            return [];
        }

        $saved = DesignerHandoverStage::query()->where('design_task_id', $task->id)->get()->keyBy('stage_key');
        $names = User::query()->whereIn('id', $saved->pluck('saved_by')->filter()->unique())->pluck('name', 'id');

        $stages = [];
        foreach (array_unique([...HandoverChecklist::stageKeys(), ...$answers->keys()]) as $key) {
            $given = ($answers->get($key) ?? collect())->pluck('result', 'item_key')->all();
            $labels = HandoverChecklist::items($key);
            // An option that is no longer in the form keeps its answer.
            foreach (array_keys(array_diff_key($given, $labels)) as $old) {
                $labels[$old] = Str::headline($old);
            }
            $stages[] = [
                'label' => HandoverChecklist::STAGES[$key]['label'] ?? Str::headline($key),
                'saved_at' => $saved->get($key)?->saved_at?->format('d M Y, h:i A'),
                'saved_by' => $names[$saved->get($key)?->saved_by] ?? null,
                'options' => array_map(fn ($item, $label) => ['key' => (string) $item, 'label' => $label, 'answer' => $given[$item] ?? null], array_keys($labels), $labels),
            ];
        }

        return $stages;
    }

    /** The Print Details table as submitted, by the file it was read from. @return array<string, list<array<string, string>>> */
    private function printRows(DesignTask $task): array
    {
        $groups = [];
        foreach (array_values(array_filter((array) $task->print_detail_rows, 'is_array')) as $i => $row) {
            $text = fn (string $key) => trim((string) ($row[$key] ?? ''));
            $size = fn (string $key) => is_numeric($row[$key] ?? null) ? self::number($row[$key]) : '—';
            $source = $text('source');
            $groups[in_array($source, ['', 'manual'], true) ? 'Added manually' : $source][] = [
                'sno' => $text('sno') !== '' ? $text('sno') : (string) ($i + 1),
                'file_name' => $text('file_name') ?: '—',
                'print_type' => $text('print_type') ?: '—',
                'width' => $size('width'),
                'height' => $size('height'),
                'sq_ft' => is_numeric($row['sq_ft'] ?? null) ? number_format((float) $row['sq_ft'], 2) : '—',
                'note' => $text('note'),
            ];
        }

        return $groups;
    }

    /** Corrected versions sent after an Operations rework. @return list<array{label: string, at: ?string, by: ?string, note: ?string}> */
    private function resubmissions(DesignTask $task): array
    {
        $cycles = OperationsReviewCycle::query()->where('design_task_id', $task->id)->whereNotNull('resubmitted_at')->orderBy('cycle_no')->get();
        $names = User::query()->whereIn('id', $cycles->pluck('resubmitted_by')->filter()->unique())->pluck('name', 'id');

        return $cycles->map(fn (OperationsReviewCycle $c) => [
            'label' => OperationsReviewCycle::labelFor((int) $c->rework_no),
            'at' => $c->resubmitted_at?->format('d M Y, h:i A'),
            'by' => $names[$c->resubmitted_by] ?? null,
            'note' => $c->resubmission_note,
        ])->all();
    }

    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
    }
}
