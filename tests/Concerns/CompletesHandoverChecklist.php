<?php

namespace Tests\Concerns;

use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\User;
use App\Services\Printing\PreviewMatchService;
use App\Support\Designer\HandoverChecklist;

/** Test helper: marks all six Designer verification stages as saved and Verified for a ticket. */
trait CompletesHandoverChecklist
{
    /** Move to Operations needs a WeTransfer link and a printing file: adds one of each where the ticket has none. */
    protected function addHandoverFiles(DesignTask $task): DesignTask
    {
        $task->update(array_filter([
            'wetransfer_links' => $task->wetransfer_links ? null : ['https://we.tl/t-fixture'],
            'printing_attachments' => $task->printing_attachments ? null : [['disk' => 'spaces', 'path' => 'fixtures/print-v1.pdf', 'name' => 'print-v1.pdf', 'size' => 2048, 'version' => 1]],
        ]));
        $this->settlePreviews($task);

        return $task;
    }

    /** Preview check: compares everything and acknowledges the artworks without a matching preview. */
    protected function settlePreviews(DesignTask $task): void
    {
        $matches = app(PreviewMatchService::class);
        for ($i = 0; $i < 50 && $matches->advance($task->fresh())['pending'] > 0; $i++);
        $open = array_column(array_filter($matches->report($task->fresh())['items'], fn ($i) => ! $i['resolved']), 'key');
        if ($open !== []) {
            $matches->acknowledge($task->fresh(), User::findOrFail($task->designer_id), $open, 'Settled by the test helper.');
        }
    }

    protected function completeHandoverChecklist(DesignTask $task, ?int $by = null, array $except = []): void
    {
        foreach (HandoverChecklist::STAGES as $stage => $definition) {
            DesignerHandoverStage::query()->updateOrCreate(
                ['design_task_id' => $task->id, 'stage_key' => $stage],
                ['status' => in_array($stage, $except, true) ? DesignerHandoverStage::OPEN : DesignerHandoverStage::VERIFIED, 'visited_at' => now(), 'saved_at' => now(), 'saved_by' => $by]
            );

            foreach (array_keys($definition['items']) as $item) {
                if (in_array($stage, $except, true)) {
                    continue;
                }

                DesignerHandoverItem::query()->updateOrCreate(
                    ['design_task_id' => $task->id, 'item_key' => $item],
                    ['stage_key' => $stage, 'result' => DesignerHandoverItem::VERIFIED, 'checked_by' => $by, 'checked_at' => now()]
                );
            }
        }
        $this->settlePreviews($task);
    }
}
