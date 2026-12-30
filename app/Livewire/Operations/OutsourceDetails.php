<?php

namespace App\Livewire\Operations;

use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OutsourceDetailsService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Operational Team -> Outsource Details of one Print Job. Editable once, by an Operations Executive
 * of the job's vertical, while the job is Outsource Details Pending; afterwards (and for the
 * Operations Head) the saved outsource task is shown read-only. OutsourceDetailsService validates
 * everything again on the server and creates the single outsource task.
 */
class OutsourceDetails extends Component
{
    use WithFileUploads;

    #[Locked]
    public int $taskId;

    public string $outsourceReason = '';

    public string $mediaType = '';

    public string $squareFeet = '';

    public string $vendorCode = '';

    public string $vendorName = '';

    public string $vendorContact = '';

    public string $vendorAddress = '';

    public string $vendorInfo = '';

    public string $zohoUrl = '';

    /** Outsource Deadline ("2026-12-25T18:00"), mandatory. */
    public string $outsourceDeadline = '';

    /** "creative:<index>" (a file of the approved version) or "upload" */
    public string $designFile = '';

    public $zohoPo = null;

    public $designUpload = null;

    public array $vendorFiles = [];

    public function mount(int $taskId): void
    {
        $this->taskId = $taskId;
        $task = $this->task();

        $this->mediaType = (string) $task->mediaType();
        $this->squareFeet = $task->print_sq_ft !== null ? rtrim(rtrim(number_format((float) $task->print_sq_ft, 2, '.', ''), '0'), '.') : '';
        $files = app(OutsourceDetailsService::class)->approvedFiles($task);
        $this->designFile = count($files) === 1 ? 'creative:'.$files[0]['index'] : '';
    }

    public function removeVendorFile(int $index): void
    {
        unset($this->vendorFiles[$index]);
        $this->vendorFiles = array_values($this->vendorFiles);
    }

    public function confirm(OutsourceDetailsService $service): void
    {
        $this->resetErrorBag();
        $task = $this->task();

        try {
            $service->confirm($task, Auth::user(), [
                'outsource_reason' => $this->outsourceReason,
                'media_type' => $this->mediaType,
                'square_feet' => $this->squareFeet,
                'vendor_code' => $this->vendorCode,
                'vendor_name' => $this->vendorName,
                'vendor_contact' => $this->vendorContact,
                'vendor_address' => $this->vendorAddress,
                'vendor_info' => $this->vendorInfo,
                'zoho_url' => $this->zohoUrl,
                'outsource_deadline' => $this->outsourceDeadline,
                'design_file' => $this->designFile,
            ], $this->zohoPo, $this->vendorFiles, $this->designFile === 'upload' ? $this->designUpload : null);
        } catch (ValidationException $e) {
            // Map the service's keys onto this form's fields.
            $map = ['outsource_reason' => 'outsourceReason', 'media_type' => 'mediaType', 'square_feet' => 'squareFeet', 'vendor_code' => 'vendorCode', 'vendor_name' => 'vendorName',
                'vendor_contact' => 'vendorContact', 'vendor_address' => 'vendorAddress', 'vendor_info' => 'vendorInfo', 'zoho_url' => 'zohoUrl', 'outsource_deadline' => 'outsourceDeadline',
                'zoho_po_document' => 'zohoPo', 'design_file' => 'designFile', 'design_upload' => 'designUpload'];
            foreach ($e->errors() as $key => $messages) {
                $field = $map[$key] ?? (str_starts_with($key, 'vendor_attachments') ? 'vendorFiles' : $key);
                $this->addError($field, $messages[0]);
            }

            return;
        }

        session()->flash('popup', [
            'title' => 'Outsource task created',
            'message' => $task->task_id.' is Outsource Pending and was sent to the Printing Head.',
            'tone' => 'success',
        ]);

        $this->redirect(route('operations.queue', ['tab' => 'outsource']));
    }

    private function task(): DesignTask
    {
        $task = app(IncomingSubmissionService::class)->findFor(Auth::user(), $this->taskId);
        abort_if($task === null, 404);

        return $task;
    }

    public function render()
    {
        $task = $this->task();
        $service = app(OutsourceDetailsService::class);
        $job = $service->forTask($task);

        return view('livewire.operations.outsource-details', [
            'task' => $task,
            'printId' => IncomingSubmissionService::printIdOf($task),
            'job' => $job,
            'editable' => $job === null && $service->awaitsDetails($task) && app(IncomingSubmissionService::class)->canReview(Auth::user(), $task),
            'approvedFiles' => $service->approvedFiles($task),
            'reasons' => OperationsOutsourceJob::REASONS,
            'mediaTypes' => collect(DesignTask::MEDIA_TYPES)->map(fn ($t) => $t['label'])->all(),
            'cycle' => $service->verifiedCycle($task),
        ]);
    }
}
