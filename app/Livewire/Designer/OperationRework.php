<?php

namespace App\Livewire\Designer;

use App\Models\DesignTask;
use App\Services\Operations\OperationsReworkRecord;
use App\Services\Operations\OperationsReworkService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Operation Rework on the Progress Updates tab: the Designer answers the failed Operations checklist items, adds the
 * new creatives as a Progress Update (as in a BD Rework) and sends both to BD. The printing file comes later, in
 * Prepare Printing File, after BD approved the rework.
 */
class OperationRework extends Component
{
    #[Locked]
    public DesignTask $task;

    /** Answer to each failed checklist item, by correction remark id. @var array<int, array{corrected?: bool, remark?: string}> */
    public array $rework = [];

    public ?int $creatives = null;

    /** Comma-separated ids of finished FileUploads (purpose "rework"), set by public/js/multi-file-upload.js. */
    public ?string $uploadIds = null;

    public string $note = '';

    public function mount(DesignTask $task): void
    {
        $this->task = $task;
        $this->guard();

        // Sent back by BD: the Designer's remarks are filled in again; each item has to be marked Corrected anew.
        $round = $this->round();
        $returned = $round['returned'][0] ?? null;
        if ($returned === null) {
            return;
        }
        foreach ($round['stages'] as $stage) {
            foreach ($stage['items'] as $item) {
                if ($item['remark_id']) {
                    $this->rework[$item['remark_id']] = ['corrected' => false, 'remark' => (string) ($returned['answers'][$stage['key'].'|'.$item['key']]['remark'] ?? '')];
                }
            }
        }
        $this->note = (string) $returned['remarks'];
    }

    public function submit(OperationsReworkService $service)
    {
        $this->guard();
        $this->resetErrorBag();

        $submission = $service->submitForReview($this->task, Auth::user(), $this->rework, $this->note, $this->uploadIds, (int) $this->creatives);
        $bd = $this->task->assigner?->name ?? 'BD';

        session()->flash('success', $this->task->task_id.' sent to '.$bd.' for Operation Rework Review.');
        session()->flash('popup', [
            'title' => 'Sent for BD review',
            'message' => "{$this->task->task_id} - {$this->task->task_name} was sent to {$bd} with the new creatives (Rework {$submission->rework_no}).",
            'detail' => 'After BD approves it, the ticket comes back to you in Prepare Printing File. Upload the printing file there.',
            'tone' => 'success',
        ]);

        return $this->redirect(route('designer.tasks.show', ['task' => $this->task, 'tab' => 'eod']));
    }

    private function guard(): void
    {
        $this->task->refresh();
        abort_unless($this->task->canBePreparedForPrintingBy(Auth::user()) && $this->task->awaitsOperationsRework(), 403);
    }

    /** @return array<string, mixed>|null */
    private function round(): ?array
    {
        return collect(app(OperationsReworkRecord::class)->rounds($this->task))->firstWhere('open', true);
    }

    public function render()
    {
        return view('livewire.designer.operation-rework', [
            'round' => $this->round(),
            'deadline' => OperationsReworkService::reworkDeadline($this->task),
        ]);
    }
}
