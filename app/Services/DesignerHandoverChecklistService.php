<?php

namespace App\Services;

use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\User;
use App\Support\Designer\HandoverChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The six-stage Designer verification that must be completed before the first "Move to Operations".
 * Results are stored per ticket (designer_handover_stages / designer_handover_items) so they survive
 * refreshes and re-login. A stage is only Verified when it was saved with every item explicitly
 * marked Verified; an item nobody marked has no row and never counts as verified.
 *
 * Colours: green = verified, red = not verified, blue = visited but not completed, grey = not visited.
 */
class DesignerHandoverChecklistService
{
    /**
     * Saved state of every stage: stage key => [status, colour, visited, results (item => verified|not_verified)].
     *
     * @return array<string, array{status: string, colour: string, visited: bool, results: array<string, string>, saved_at: mixed}>
     */
    public function states(DesignTask $task): array
    {
        $stages = DesignerHandoverStage::query()->where('design_task_id', $task->id)->get()->keyBy('stage_key');
        $items = DesignerHandoverItem::query()->where('design_task_id', $task->id)->get()->groupBy('stage_key');
        $states = [];

        foreach (HandoverChecklist::stageKeys() as $key) {
            $row = $stages->get($key);
            $results = ($items->get($key) ?? collect())->pluck('result', 'item_key')->all();
            $status = $row?->status ?? DesignerHandoverStage::OPEN;
            $visited = $row?->visited_at !== null;

            $states[$key] = [
                'status' => $status,
                'colour' => match (true) {
                    $status === DesignerHandoverStage::VERIFIED => 'green',
                    $status === DesignerHandoverStage::NOT_VERIFIED => 'red',
                    $visited => 'blue',
                    default => 'grey',
                },
                'visited' => $visited,
                'results' => $results,
                'saved_at' => $row?->saved_at,
            ];
        }

        return $states;
    }

    /** All six stages saved with every item Verified. */
    public function isComplete(DesignTask $task): bool
    {
        return $this->verifiedCount($this->states($task)) === count(HandoverChecklist::STAGES);
    }

    /** @param array<string, array{status: string}> $states */
    public function verifiedCount(array $states): int
    {
        return count(array_filter($states, fn ($s) => $s['status'] === DesignerHandoverStage::VERIFIED));
    }

    /** Marks a stage as visited (blue). Never changes a saved result. */
    public function visit(DesignTask $task, User $designer, string $stage): void
    {
        $this->assertStage($stage);

        DB::transaction(function () use ($task, $designer, $stage) {
            $locked = $this->lock($task, $designer);
            $row = DesignerHandoverStage::query()->where('design_task_id', $locked->id)->where('stage_key', $stage)->lockForUpdate()->first();

            if ($row === null) {
                DesignerHandoverStage::query()->create(['design_task_id' => $locked->id, 'stage_key' => $stage, 'status' => DesignerHandoverStage::OPEN, 'visited_at' => now()]);
            } elseif ($row->visited_at === null) {
                $row->update(['visited_at' => now()]);
            }
        });
    }

    /**
     * Saves the marked items of a stage. $results maps item key => 'verified' | 'not_verified'; an
     * item that is missing, null or '' stays unmarked. The stage becomes Verified only when every
     * item is Verified, Not Verified when any item is, and stays open (incomplete) otherwise.
     *
     * @param  array<string, string|null>  $results
     */
    public function save(DesignTask $task, User $designer, string $stage, array $results): string
    {
        $this->assertStage($stage);
        $items = HandoverChecklist::items($stage);

        foreach ($results as $key => $value) {
            if (! array_key_exists($key, $items)) {
                throw ValidationException::withMessages(['results' => 'The checklist contains an unknown item. Reload the page and try again.']);
            }
            if (! in_array($value, [null, '', DesignerHandoverItem::VERIFIED, DesignerHandoverItem::NOT_VERIFIED], true)) {
                throw ValidationException::withMessages(['results' => 'Each item must be marked Verified or Not Verified.']);
            }
        }

        return DB::transaction(function () use ($task, $designer, $stage, $results, $items) {
            $locked = $this->lock($task, $designer);

            foreach ($results as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $existing = DesignerHandoverItem::query()->where('design_task_id', $locked->id)->where('item_key', $key)->first();

                if ($existing?->result === $value) {
                    continue; // unchanged: keep who checked it and when
                }

                DesignerHandoverItem::query()->updateOrCreate(
                    ['design_task_id' => $locked->id, 'item_key' => $key],
                    ['stage_key' => $stage, 'result' => $value, 'checked_by' => $designer->id, 'checked_at' => now()]
                );
            }

            // Only the items the checklist has now count (answers to items since removed are kept, not counted).
            $saved = DesignerHandoverItem::query()->where('design_task_id', $locked->id)->where('stage_key', $stage)->pluck('result', 'item_key')->only(array_keys($items));

            $status = match (true) {
                $saved->contains(DesignerHandoverItem::NOT_VERIFIED) => DesignerHandoverStage::NOT_VERIFIED,
                $saved->count() === count($items) && $saved->every(fn ($r) => $r === DesignerHandoverItem::VERIFIED) => DesignerHandoverStage::VERIFIED,
                default => DesignerHandoverStage::OPEN,
            };

            $row = DesignerHandoverStage::query()->where('design_task_id', $locked->id)->where('stage_key', $stage)->lockForUpdate()->first();
            $values = ['status' => $status, 'saved_at' => now(), 'saved_by' => $designer->id, 'visited_at' => $row?->visited_at ?? now()];

            $row ? $row->update($values) : DesignerHandoverStage::query()->create(['design_task_id' => $locked->id, 'stage_key' => $stage] + $values);

            return $status;
        });
    }

    private function assertStage(string $stage): void
    {
        if (! HandoverChecklist::hasStage($stage)) {
            throw ValidationException::withMessages(['stage' => 'Unknown verification stage.']);
        }
    }

    /** Only the assigned Designer, only while the ticket is in Prepare Printing File and not in an Operations correction. */
    private function lock(DesignTask $task, User $designer): DesignTask
    {
        $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

        if (! $locked->canBePreparedForPrintingBy($designer)) {
            throw new AuthorizationException('You are not allowed to verify this task.');
        }

        if ($locked->status !== DesignTask::STATUS_PREPARE_PRINTING_FILE || $locked->awaitsOperationsRework()) {
            throw ValidationException::withMessages(['handover' => 'This ticket is no longer open for handover verification.']);
        }

        return $locked;
    }
}
