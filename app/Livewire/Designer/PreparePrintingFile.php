<?php

namespace App\Livewire\Designer;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Services\CloudMultipartUploadService;
use App\Services\OperationsHandoverService;
use App\Services\PrintingFileUploadPolicy;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * The "Printing File" tab of a ticket in Prepare Printing File: WeTransfer links, printing
 * attachments, Operations Team and the Move to Operations handover. Links and attachments are
 * saved as they are added, so Cancel never loses them. No mail is sent from here.
 */
class PreparePrintingFile extends Component
{
    #[Locked]
    public DesignTask $task;

    #[Locked]
    public string $cancelUrl = '';

    public string $linkInput = '';

    public ?int $editingIndex = null;

    public string $editingValue = '';

    public string $operationsTeam = '';

    /** Comma-separated ids of finished FileUploads, set by public/js/multi-file-upload.js. */
    public ?string $uploadIds = null;

    public function mount(DesignTask $task): void
    {
        $this->task = $task;
        $this->guard();

        // A retired team (e.g. roadshow_signage) is not pre-selected: the Designer picks a current one.
        $this->operationsTeam = array_key_exists((string) $task->operations_team, DesignTask::OPERATIONS_TEAMS)
            ? (string) $task->operations_team
            : '';

        $previous = url()->previous();
        $taskPage = route('designer.tasks.show', $task);
        $this->cancelUrl = str_starts_with($previous, url('/').'/') && ! str_starts_with($previous, $taskPage)
            ? $previous
            : route('designer.tasks.index');
    }

    public function addLink(): void
    {
        $this->guard();
        $this->resetErrorBag('linkInput');

        $urls = array_values(array_filter(preg_split('/[\s,]+/', trim($this->linkInput)) ?: []));

        if ($urls === []) {
            throw ValidationException::withMessages(['linkInput' => 'Enter a WeTransfer link.']);
        }

        foreach ($urls as $url) {
            $this->assertUrl($url, 'linkInput');
        }

        $this->mutate(function (DesignTask $locked) use ($urls) {
            $links = array_values($locked->wetransfer_links ?? []);

            foreach ($urls as $url) {
                if (! collect($links)->contains(fn ($l) => strtolower($l) === strtolower($url))) {
                    $links[] = $url;
                }
            }

            $locked->update(['wetransfer_links' => $links]);
            $this->history($locked, 'wetransfer_link_added', 'WeTransfer link added: '.implode(', ', $urls));
        });

        $this->linkInput = '';
    }

    public function editLink(int $index): void
    {
        $links = array_values($this->task->wetransfer_links ?? []);

        if (isset($links[$index])) {
            $this->editingIndex = $index;
            $this->editingValue = $links[$index];
            $this->resetErrorBag('editingValue');
        }
    }

    public function cancelEdit(): void
    {
        $this->reset(['editingIndex', 'editingValue']);
        $this->resetErrorBag('editingValue');
    }

    public function updateLink(): void
    {
        $this->guard();

        $index = $this->editingIndex;
        $url = trim($this->editingValue);
        $this->assertUrl($url, 'editingValue');

        $this->mutate(function (DesignTask $locked) use ($index, $url) {
            $links = array_values($locked->wetransfer_links ?? []);

            if ($index === null || ! isset($links[$index]) || $links[$index] === $url) {
                return;
            }

            $old = $links[$index];
            $links[$index] = $url;
            $locked->update(['wetransfer_links' => $links]);
            $this->history($locked, 'wetransfer_link_edited', 'WeTransfer link changed: '.$old.' → '.$url);
        });

        $this->cancelEdit();
    }

    public function removeLink(int $index): void
    {
        $this->guard();

        $this->mutate(function (DesignTask $locked) use ($index) {
            $links = array_values($locked->wetransfer_links ?? []);

            if (! isset($links[$index])) {
                return;
            }

            $removed = $links[$index];
            unset($links[$index]);
            $locked->update(['wetransfer_links' => array_values($links) ?: null]);
            $this->history($locked, 'wetransfer_link_removed', 'WeTransfer link removed: '.$removed);
        });

        $this->cancelEdit();
    }

    public function saveAttachments(): void
    {
        $this->guard();
        $this->resetErrorBag('uploadIds');

        $ids = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->uploadIds)), 'ctype_digit')));

        if ($ids === [] || count($ids) > PrintingFileUploadPolicy::MAX_FILES) {
            throw ValidationException::withMessages(['uploadIds' => 'Choose between 1 and '.PrintingFileUploadPolicy::MAX_FILES.' files and wait for them to finish uploading.']);
        }

        // uploadIds comes from client JS: only this Designer's own finished, unused uploads for this ticket count.
        $uploads = FileUpload::query()
            ->whereIn('id', $ids)
            ->where('user_id', Auth::id())
            ->where('design_task_id', $this->task->id)
            ->where('purpose', 'printing_file')
            ->where('status', 'completed')
            ->whereNull('consumed_at')
            ->get();

        if ($uploads->count() !== count($ids)) {
            throw ValidationException::withMessages(['uploadIds' => 'One of the files is not a valid, finished upload for this task. Please upload it again.']);
        }

        // Everything is validated before any file is moved or recorded.
        $policy = app(PrintingFileUploadPolicy::class);
        $incoming = $uploads->map(fn (FileUpload $u) => ['name' => $u->original_filename, 'size' => (int) $u->size_bytes])->all();

        $this->enforce(function () use ($policy, $uploads, $incoming) {
            $policy->assertSet(array_merge($this->task->fresh()->printing_attachments ?? [], $incoming));
            $uploads->each(fn (FileUpload $u) => $policy->assertStoredContent($u));
        });

        $task = $this->task;
        $directory = implode('/', [
            trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/'),
            now()->format('Y'),
            $task->vertical,
            $task->task_id.'_'.Str::slug($task->task_name),
            Str::slug($task->task_nature),
            'printing-files',
        ]);

        $files = [];
        foreach ($uploads as $upload) {
            $extension = strtolower(pathinfo($upload->original_filename, PATHINFO_EXTENSION)) ?: 'bin';
            $base = Str::slug(pathinfo($upload->original_filename, PATHINFO_FILENAME)) ?: 'file';
            $path = $directory.'/'.$task->task_id.'__printing-file__'.$base.'__'.now()->format('Ymd-His-v').'__'.$upload->id.'.'.$extension;

            app(CloudMultipartUploadService::class)->promoteToFinalPath($upload, $path);

            $files[] = [
                'disk' => 'spaces',
                'path' => $path,
                'name' => $upload->original_filename,
                'size' => (int) $upload->size_bytes,
            ];
        }

        $this->mutate(function (DesignTask $locked) use ($files, $policy) {
            // Re-checked under the row lock, in case another tab saved files meanwhile.
            $this->enforce(fn () => $policy->assertSet(array_merge($locked->printing_attachments ?? [], $files)));

            $locked->update(['printing_attachments' => array_merge($locked->printing_attachments ?? [], $files)]);
            $this->history($locked, 'printing_attachment_added', 'Printing file uploaded: '.implode(', ', array_column($files, 'name')));
        });

        $this->uploadIds = null;
        $this->dispatch('printing-files-saved');
    }

    public function removeAttachment(int $index): void
    {
        $this->guard();

        $removed = null;

        $this->mutate(function (DesignTask $locked) use ($index, &$removed) {
            $files = array_values($locked->printing_attachments ?? []);

            if (! isset($files[$index])) {
                return;
            }

            $removed = $files[$index];
            unset($files[$index]);
            $locked->update(['printing_attachments' => array_values($files) ?: null]);
            $this->history($locked, 'printing_attachment_removed', 'Printing file removed: '.$removed['name']);
        });

        if ($removed) {
            try {
                Storage::disk($removed['disk'] ?? 'spaces')->delete($removed['path']);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function moveToOperations(OperationsHandoverService $service)
    {
        $this->guard();
        $this->resetErrorBag();

        // Everything is checked before anything is written.
        if (! array_key_exists($this->operationsTeam, DesignTask::OPERATIONS_TEAMS)) {
            throw ValidationException::withMessages(['operationsTeam' => 'Select an Operations Team.']);
        }

        if ($this->editingIndex !== null) {
            throw ValidationException::withMessages(['editingValue' => 'Save or cancel the link you are editing first.']);
        }

        // A link typed but not yet added is still part of the handover.
        if (trim($this->linkInput) !== '') {
            $this->addLink();
        }

        if (trim((string) $this->uploadIds) !== '') {
            $this->saveAttachments();
        }

        $task = $service->handover($this->task, Auth::user(), $this->operationsTeam);

        session()->flash('success', $task->task_id.' moved to Operations and marked Completed.');

        return $this->redirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));
    }

    private function guard(): void
    {
        abort_unless($this->task->canBePreparedForPrintingBy(Auth::user()), 403);
        abort_unless($this->task->status === DesignTask::STATUS_PREPARE_PRINTING_FILE, 403, 'This ticket is not in Prepare Printing File.');
    }

    /** Runs a change against the locked row, re-checking owner and stage inside the transaction. */
    private function mutate(Closure $change): void
    {
        DB::transaction(function () use ($change) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($this->task->id);

            abort_unless($locked->canBePreparedForPrintingBy(Auth::user()) && $locked->status === DesignTask::STATUS_PREPARE_PRINTING_FILE, 403);

            $change($locked);
        });

        $this->task->refresh();
    }

    /** Shows a policy failure under the Attachments section. */
    private function enforce(Closure $check): void
    {
        try {
            $check();
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['uploadIds' => collect($e->errors())->flatten()->first()]);
        }
    }

    private function assertUrl(string $url, string $field): void
    {
        if (strlen($url) > 1000 || ! preg_match('#^https?://\S+$#i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            throw ValidationException::withMessages([$field => 'Please enter a valid WeTransfer URL (https://…).']);
        }
    }

    private function history(DesignTask $task, string $source, string $note): void
    {
        DesignTaskStatusHistory::create([
            'design_task_id' => $task->id,
            'from_status' => $task->status,
            'to_status' => $task->status,
            'changed_by' => Auth::id(),
            'change_source' => $source,
            'note' => Str::limit($note, 1000),
        ]);
    }

    public function render()
    {
        return view('livewire.designer.prepare-printing-file', [
            'links' => array_values($this->task->wetransfer_links ?? []),
            'files' => array_values($this->task->printing_attachments ?? []),
            'teams' => DesignTask::OPERATIONS_TEAMS,
        ]);
    }
}
