<?php

namespace Tests\Concerns;

use App\Models\DesignTask;
use App\Models\FileUpload;
use App\Models\User;
use App\Services\Operations\OperationsReworkService;
use App\Services\OperationsHandoverService;
use App\Support\Operations\OperationsTaskWriter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Test helper: takes a ticket Operations sent back through the whole Operation Rework and hands it over again. */
trait CompletesOperationRework
{
    use CompletesHandoverChecklist;

    /** Finished uploads of new creatives for Progress Updates. @return string comma-separated upload ids */
    protected function newCreatives(DesignTask $task, array $names = ['new-creative.png']): string
    {
        if (! str_contains((string) Storage::disk('spaces')->path(''), 'testing')) {
            Storage::fake('spaces');
        }

        return implode(',', array_map(function (string $name) use ($task) {
            $key = '_uploads-staging/rework/'.Str::uuid().'.'.pathinfo($name, PATHINFO_EXTENSION);
            Storage::disk('spaces')->put($key, 'creative '.$name);

            return FileUpload::create([
                'uuid' => (string) Str::uuid(), 'user_id' => $task->designer_id, 'design_task_id' => $task->id, 'purpose' => 'rework',
                'original_filename' => $name, 'size_bytes' => 2048, 'cloud_disk' => 'spaces', 'cloud_key' => $key,
                'multipart_upload_id' => 'x', 'part_size_bytes' => 5, 'status' => 'completed',
            ])->id;
        }, $names));
    }

    /** Designer: every failed item corrected, new creatives added, sent to BD. */
    protected function submitRework(DesignTask $task, ?string $note = null, array $creatives = ['new-creative.png']): DesignTask
    {
        $answers = $task->correctionRemarks()->where('resolution_status', 'open')->pluck('id')->mapWithKeys(fn ($id) => [$id => ['corrected' => true, 'remark' => 'Corrected.']])->all();
        app(OperationsReworkService::class)->submitForReview($task, User::findOrFail($task->designer_id), $answers, $note, $this->newCreatives($task, $creatives), 1);

        return $task->fresh();
    }

    /**
     * From Operation Rework to Resubmitted at Operations: Designer, BD, then the normal handover. $printing uploads the
     * corrected printing files in Prepare Printing File; without it they must be on the ticket already.
     */
    protected function finishRework(DesignTask $task, ?string $note = null, ?callable $printing = null): DesignTask
    {
        $task = $this->submitRework($task, $note);
        $task = app(OperationsReworkService::class)->moveToPreparePrintingFile($task, User::findOrFail($task->assigned_by));

        if ($printing) {
            $printing($task);
        }

        return $this->handOverAgain($task->fresh());
    }

    protected function handOverAgain(DesignTask $task): DesignTask
    {
        if (! $task->wetransfer_links) {
            OperationsTaskWriter::update($task, ['wetransfer_links' => ['https://we.tl/t-fixture']]);
        }
        $this->completeHandoverChecklist($task, $task->designer_id);

        return app(OperationsHandoverService::class)->handover($task, User::findOrFail($task->designer_id), DesignTask::defaultOperationsTeamFor($task->vertical));
    }
}
