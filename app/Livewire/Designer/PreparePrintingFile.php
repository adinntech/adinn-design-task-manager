<?php

namespace App\Livewire\Designer;

use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Models\OperationsReviewCycle;
use App\Services\CloudMultipartUploadService;
use App\Services\DesignerHandoverChecklistService;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsActivityLogger;
use App\Services\Operations\OperationsReworkService;
use App\Services\OperationsHandoverService;
use App\Services\Printing\PreviewMatchService;
use App\Services\Printing\PrintDetailsParser;
use App\Services\PrintingFilePreviewService;
use App\Services\PrintingFileUploadPolicy;
use App\Services\TaskAttachmentCatalog;
use App\Support\Designer\HandoverChecklist;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Throwable;

/**
 * The "Printing File" tab of a ticket in Prepare Printing File: WeTransfer links, printing
 * attachments, Operations Team and the Move to Operations handover. Links and attachments are
 * saved as they are added, so Cancel never loses them. No mail is sent from here.
 *
 * Correction mode (Screen 03): when Operations sends corrections the ticket returns to Rework with
 * operations_status=correction_required. The same tab then shows the remarks, takes the revised
 * files as the next creative version (earlier versions cannot be removed) and resubmits to Operations.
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

    /** Printing Details shown to Operations on Incoming Submissions; required to hand over. */



    /**
     * OCR-extracted artwork table (one row per artwork): sno, file_name, print_type, width, height (inches),
     * sq_ft (always computed here), section, source, low_confidence, note. Saved on every change.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $detailRows = [];

    public string $ocrMessage = '';

    public bool $ocrFailed = false;

    /**
     * Extraction result of each image read since the page was opened, shown in that file's group of the
     * Print Details table. Not saved: the rows themselves carry their file in "source".
     *
     * @var array<int, array{file: string, status: string, message: string}> status: reading, done, short (rows missing), failed
     */
    #[Locked]
    public array $ocrFiles = [];

    /** Comma-separated ids of finished FileUploads, set by public/js/multi-file-upload.js. */
    public ?string $uploadIds = null;

    /** Optional note to Operations when resubmitting after corrections. */
    public string $resubmitNote = '';

    /** Artworks ticked under Preview check, and why they go on without a matching preview. */
    public array $previewSelected = [];

    public string $previewReason = '';

    // Six-stage verification before the first handover (Designer only; separate from the Operations review).
    public bool $verifying = false;

    public string $stage = 'client_content';

    /** item key => ticked (true = verified), for the stage on screen */
    public array $checked = [];

    public function mount(DesignTask $task): void
    {
        $this->task = $task;
        $this->guard();

        // The team follows the ticket's vertical (as shown on Overview) and is read-only. Only a vertical
        // without a team of its own (Digital) keeps the Designer's choice; a retired team is never pre-selected.
        $this->operationsTeam = DesignTask::defaultOperationsTeamFor($task->vertical)
            ?? (array_key_exists((string) $task->operations_team, DesignTask::OPERATIONS_TEAMS) ? (string) $task->operations_team : '');

        $this->detailRows = self::normalizeRows((array) ($task->print_detail_rows ?? []));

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
            $this->correctionLog($locked, 'link_added', 'Revised WeTransfer link added: '.implode(', ', $urls));
        });

        $this->linkInput = '';
    }

    public function editLink(int $index): void
    {
        if ($this->task->awaitsOperationsRework()) {
            return;
        }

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
        $this->guardNotCorrection();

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
        $this->guardNotCorrection();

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

        // Limits apply per creative version: an Operations rework starts a fresh set of files.
        $version = OperationsReworkService::uploadVersion($this->task->fresh());
        $sameVersion = fn (?array $files) => array_values(array_filter($files ?? [], fn ($f) => OperationsReworkService::fileVersion($f) === $version));

        $this->enforce(function () use ($policy, $uploads, $incoming, $sameVersion) {
            $policy->assertSet(array_merge($sameVersion($this->task->fresh()->printing_attachments), $incoming));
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
                // Creative version (Screen 03): 1 for the original submission, +1 for each Operations rework.
                'version' => $version,
                'uploaded_by' => Auth::id(),
                'uploaded_by_name' => Auth::user()->name,
                'uploaded_at' => now()->toIso8601String(),
            ];
        }

        $this->mutate(function (DesignTask $locked) use ($files, $policy, $sameVersion) {
            // Re-checked under the row lock, in case another tab saved files meanwhile.
            $this->enforce(fn () => $policy->assertSet(array_merge($sameVersion($locked->printing_attachments), $files)));

            $locked->update(['printing_attachments' => array_merge($locked->printing_attachments ?? [], $files)]);
            $this->history($locked, 'printing_attachment_added', 'Printing file uploaded: '.implode(', ', array_column($files, 'name')));
            $this->correctionLog($locked, 'file_uploaded', 'Revised creative file uploaded (Version '.$files[0]['version'].'): '.implode(', ', array_column($files, 'name')));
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

            // Files Operations already received are only taken out of the active submission: the record
            // and the stored file stay as history, at the same index (download links use it).
            if ($locked->awaitsOperationsRework() && OperationsReworkService::fileVersion($files[$index]) !== OperationsReworkService::uploadVersion($locked)) {
                if (OperationsReworkService::fileVersion($files[$index]) !== OperationsReworkService::submittedVersion($locked) || isset($files[$index]['removed_at'])) {
                    return;
                }

                $files[$index] += ['removed_at' => now()->toIso8601String(), 'removed_by' => Auth::id(), 'removed_by_name' => Auth::user()->name];
                $locked->update(['printing_attachments' => $files]);
                $this->history($locked, 'printing_attachment_superseded', 'Previous file removed from the active submission (kept in history): '.$files[$index]['name']);
                $this->correctionLog($locked, 'file_superseded', 'Previous file removed from the active submission (kept in history): '.$files[$index]['name']);

                return;
            }

            // In-house: a file BD already received is kept as history (marked removed), never deleted.
            if (! empty($files[$index]['sent_to_bd_at'])) {
                if (empty($files[$index]['removed_at'])) {
                    $files[$index] += ['removed_at' => now()->toIso8601String(), 'removed_by' => Auth::id(), 'removed_by_name' => Auth::user()->name];
                    $locked->update(['printing_attachments' => $files]);
                    $this->history($locked, 'printing_attachment_superseded', 'File BD received removed from the active set (kept in history): '.$files[$index]['name']);
                }

                return;
            }

            $removed = $files[$index];
            unset($files[$index]);
            $locked->update(['printing_attachments' => array_values($files) ?: null]);
            $this->history($locked, 'printing_attachment_removed', 'Printing file removed: '.$removed['name']);
            $this->correctionLog($locked, 'file_removed', 'Revised creative file removed before resubmission: '.$removed['name']);
        });

        if ($removed) {
            try {
                Storage::disk($removed['disk'] ?? 'spaces')->delete($removed['path']);
                app(PrintingFilePreviewService::class)->forget($removed);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    /**
     * "Move to Operations": checks every field first (so the Designer sees all missing details at once),
     * saves a pending link / upload, then opens the six-stage verification. Nothing is handed over here.
     */
    public function startVerification(DesignerHandoverChecklistService $checklist): void
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();

        $this->validateForHandover();
        $this->settlePending();
        if ($this->task->fresh()->status === DesignTask::STATUS_INHOUSE_PRINT_REWORK && ! \App\Services\OperationsHandoverService::hasNewInhouseFile($this->task->fresh())) {
            throw ValidationException::withMessages(['uploadIds' => 'Upload the corrected printing file.', 'handover' => 'BD returned this job to correction. Upload the corrected printing file before moving it to BD again.']);
        }
        app(PreviewMatchService::class)->assertSettled($this->task->fresh());

        $states = $checklist->states($this->task);
        // All verified already: open the last stage, where Confirm & Move to Operations is.
        $first = collect(HandoverChecklist::stageKeys())->first(fn ($k) => $states[$k]['status'] !== DesignerHandoverStage::VERIFIED) ?? last(HandoverChecklist::stageKeys());

        $this->verifying = true;
        $this->showStage($first, $checklist);
    }

    public function closeVerification(): void
    {
        $this->verifying = false;
        $this->resetErrorBag();
    }

    /** Previous / Next / a stepper click: the marked items of the current stage are saved first, so nothing is lost. */
    public function openVerificationStage(string $stage, DesignerHandoverChecklistService $checklist): void
    {
        $this->guard();
        $this->guardNotCorrection();
        abort_unless(HandoverChecklist::hasStage($stage), 404);

        $this->resetErrorBag();
        $checklist->save($this->task, Auth::user(), $this->stage, $this->draftResults($checklist));
        $this->showStage($stage, $checklist);
    }

    /** Save Verification: a fully Verified stage moves on to the next stage. */
    public function saveVerification(DesignerHandoverChecklistService $checklist): void
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();

        $status = $checklist->save($this->task, Auth::user(), $this->stage, $this->explicitResults());
        $keys = HandoverChecklist::stageKeys();
        $next = $keys[array_search($this->stage, $keys, true) + 1] ?? null;

        if ($status === DesignerHandoverStage::VERIFIED && $next !== null) {
            $this->showStage($next, $checklist);

            return;
        }

        $this->loadResults($checklist);
        $this->dispatch('handover-stage-saved', status: $status);
    }

    /** Confirm Handover: only reachable once all six stages are Verified, and re-checked under the row lock. */
    public function moveToOperations(OperationsHandoverService $service)
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();

        $print = $this->validateForHandover();
        $this->settlePending();

        $task = $service->handover($this->task, Auth::user(), $this->operationsTeam, $print);

        session()->flash('success', $task->task_id.' moved to Operations and marked Completed.');

        // Confirmation popup on the next page: who now has the ticket.
        $recipients = app(IncomingSubmissionService::class)->recipientsFor($task);
        $team = DesignTask::OPERATIONS_TEAMS[$task->operations_team] ?? 'Operations';
        session()->flash('popup', [
            'title' => 'Project successfully handed over to the Operations Team.',
            'message' => "{$task->task_id} - {$task->task_name} was sent to the {$team} team and marked Completed.",
            'detail' => $recipients->isEmpty()
                ? 'No Operations user is assigned to this vertical yet. The ticket will appear for them as soon as an Admin adds it.'
                : 'It is now in Incoming Submissions for '.$recipients->pluck('name')->join(', ', ' and ').'. They have been notified.',
            'tone' => $recipients->isEmpty() ? 'warning' : 'success',
        ]);

        return $this->redirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));
    }

    /** In-house project: Send to BD instead of Move to Operations (same checks, no Operations Team). */
    public function sendToBd(OperationsHandoverService $service)
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();

        $print = $this->validateForHandover();
        $this->settlePending();

        $task = $service->sendToBd($this->task, Auth::user(), $print);
        $bd = $task->assigner?->name ?? 'BD';

        session()->flash('success', $task->task_id.' moved to '.$bd.' for review.');
        session()->flash('popup', [
            'title' => 'In-house project moved to BD.',
            'message' => "{$task->task_id} - {$task->task_name} was moved to {$bd} with the printing files.",
            'detail' => 'BD checks it on the In-house Projects Kanban and moves it to Print File. It then goes straight to the Printing Team.',
            'tone' => 'success',
        ]);

        return $this->redirect(route('designer.inhouse.index'));
    }

    /** Vertical (from the Overview), Operations Team and Printing Details are all checked together. @return array<string, mixed> */
    private function validateForHandover(): array
    {
        // Print Type and Sq. Ft. come only from the OCR table; the Designer enters neither.
        $print = self::printDetailsFromRows($this->detailRows);
        $errors = [];

        try {
            if ($this->detailRows === []) {
                $errors['detailRows'] = ['Upload the Print Details image and check the extracted table, or add the rows manually.'];
            } else {
                OperationsHandoverService::validatePrintDetails($print);
            }
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }

        if ($this->detailRows !== [] && ($bad = self::incompleteRows($this->detailRows))) {
            // A row to fix may stand in a collapsed file group.
            $this->openGroups(array_map(fn ($i) => (string) ($this->detailRows[$i]['source'] ?? ''), $bad));
            $errors['detailRows'] = ['Fix '.count($bad).' row(s) in the Print Details table (marked in red): enter the dimensions, File Name and Print Type.'];
        }

        // The team follows the ticket's own vertical; the posted value is ignored for a vertical with a team.
        // An In-house project goes to BD, so it has no Operations Team.
        if ($this->task->isManagedInhouse()) {
            // nothing to check
        } elseif (blank($this->task->vertical)) {
            $errors['vertical'] = ['This ticket has no vertical. Set the vertical on the Overview before handing it over.'];
        } elseif (($mapped = DesignTask::defaultOperationsTeamFor($this->task->vertical)) !== null) {
            $this->operationsTeam = $mapped;
        }

        if (! $this->task->isManagedInhouse() && ! array_key_exists($this->operationsTeam, DesignTask::OPERATIONS_TEAMS)) {
            $errors['operationsTeam'] = ['Select an Operations Team.'];
        }

        // A link typed but not added yet, or files chosen but not saved yet, count: they are saved next.
        if (($this->task->wetransfer_links ?? []) === [] && trim($this->linkInput) === '') {
            $errors['linkInput'] = ['Add at least one WeTransfer link.'];
        }
        if (($this->task->printing_attachments ?? []) === [] && trim((string) $this->uploadIds) === '') {
            $errors['uploadIds'] = ['Upload at least one printing file.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        if ($this->editingIndex !== null) {
            throw ValidationException::withMessages(['editingValue' => 'Save or cancel the link you are editing first.']);
        }

        return $print;
    }

    /** A link typed but not yet added, or files chosen but not yet saved, are part of the handover. */
    private function settlePending(): void
    {
        if (trim($this->linkInput) !== '') {
            $this->addLink();
        }

        if (trim((string) $this->uploadIds) !== '') {
            $this->saveAttachments();
        }
    }

    private function showStage(string $stage, DesignerHandoverChecklistService $checklist): void
    {
        $this->stage = $stage;
        $checklist->visit($this->task, Auth::user(), $stage);
        $this->loadResults($checklist);
    }

    private function loadResults(DesignerHandoverChecklistService $checklist): void
    {
        $saved = $checklist->states($this->task)[$this->stage]['results'];
        $this->checked = collect(array_keys(HandoverChecklist::items($this->stage)))->mapWithKeys(fn ($k) => [$k => ($saved[$k] ?? '') === 'verified'])->all();
    }

    /** Save Verification: a ticked item is Verified, an unticked item is explicitly Not Verified. @return array<string, string> */
    private function explicitResults(): array
    {
        return collect(array_keys(HandoverChecklist::items($this->stage)))
            ->mapWithKeys(fn ($k) => [$k => ($this->checked[$k] ?? false) ? 'verified' : 'not_verified'])->all();
    }

    /**
     * Previous / Next: ticked items are saved as Verified; an unticked item only becomes Not Verified if it
     * had a saved result before (it was un-ticked). Merely visiting a stage never marks anything. @return array<string, string>
     */
    private function draftResults(DesignerHandoverChecklistService $checklist): array
    {
        $saved = $checklist->states($this->task)[$this->stage]['results'];

        return collect(array_keys(HandoverChecklist::items($this->stage)))
            ->mapWithKeys(fn ($k) => [$k => ($this->checked[$k] ?? false) ? 'verified' : (isset($saved[$k]) ? 'not_verified' : '')])->all();
    }

    /** Resubmits the revised files to Operations after a Screen 03 correction request. */
    public function resubmitToOperations(OperationsReworkService $service)
    {
        $this->guard();
        abort_unless($this->task->awaitsOperationsRework(), 403);
        $this->resetErrorBag();

        if ($this->editingIndex !== null) {
            throw ValidationException::withMessages(['editingValue' => 'Save or cancel the link you are editing first.']);
        }

        if (trim($this->linkInput) !== '') {
            $this->addLink();
        }

        if (trim((string) $this->uploadIds) !== '') {
            $this->saveAttachments();
        }

        $task = $service->resubmit($this->task, Auth::user(), $this->resubmitNote);

        session()->flash('success', $task->task_id.' resubmitted to Operations (Rework '.$task->operations_rework_count.').');
        $recipients = app(IncomingSubmissionService::class)->recipientsFor($task);
        session()->flash('popup', [
            'title' => 'Resubmitted to Operations',
            'message' => "{$task->task_id} - {$task->task_name} was resubmitted with the corrected files (Rework {$task->operations_rework_count}). The Print Job ID stays the same.",
            'detail' => $recipients->isEmpty()
                ? 'No Operations user is assigned to this vertical yet.'
                : 'Operations ('.$recipients->pluck('name')->join(', ', ' and ').') has been notified and will review it again.',
            'tone' => $recipients->isEmpty() ? 'warning' : 'success',
        ]);

        return $this->redirect(route('designer.tasks.show', ['task' => $task, 'tab' => 'operations']));
    }

    // ---- Print Details table (OCR) -------------------------------------------------------------

    /** Called by the browser when images are queued for OCR: each one gets its group at once. */
    public function beginOcr(array $fileNames): void
    {
        $this->guard();
        $this->guardNotCorrection();

        foreach (array_slice(array_filter($fileNames, 'is_string'), 0, PrintingFileUploadPolicy::MAX_FILES) as $name) {
            $this->markFile(self::sourceName($name), 'reading', 'Waiting to be read.');
        }
    }

    /**
     * Called by the browser after OCR of one uploaded image: the recognised lines (text + confidence).
     * Parsing and every square-foot figure are computed here, not trusted from the OCR.
     *
     * @param  array<int, array{text?: string, conf?: float|int|null}>  $lines
     * @param  array{0?: float|int, 1?: float|int}  $sheet  width and height the boxes of the lines are measured in
     */
    public function ingestOcr(string $fileName, array $lines, array $sheet = []): void
    {
        $this->guard();
        $this->guardNotCorrection();

        $this->ocrFailed = false;
        $fileName = self::sourceName($fileName);
        $lines = array_slice(array_map(fn ($l) => ['text' => Str::limit((string) ($l['text'] ?? ''), 300, ''), 'conf' => isset($l['conf']) ? (float) $l['conf'] : null] + array_map('floatval', array_intersect_key($l, array_flip(['x0', 'x1', 'y0', 'y1']))), array_filter($lines, 'is_array')), 0, 600);

        $parser = app(PrintDetailsParser::class);
        $found = $parser->parse($lines, $fileName);

        // Where each caption stands, as a part of the sheet: the Preview check cuts out the picture above it.
        [$width, $height] = [(float) ($sheet[0] ?? 0), (float) ($sheet[1] ?? 0)];
        foreach ($found as $i => $row) {
            if (isset($row['box'])) {
                $found[$i]['box'] = $width > 0 && $height > 0 ? [$row['box'][0] / $width, $row['box'][1] / $width, $row['box'][2] / $height, $row['box'][3] / $height] : null;
            }
        }

        if ($found === []) {
            $this->ocrFailed = true;
            $this->ocrMessage = '"'.$fileName.'": no artwork captions were found (expected lines like "01 - 38 X 12 inch - UV Backlit Fabric - Shop"). If this is a Print Details sheet, try a sharper, higher-resolution image or add the rows manually.';
            $this->markFile($fileName, 'failed', $this->ocrMessage);
            $this->openGroups([$fileName]);

            return;
        }

        // Re-reading the same file replaces its earlier rows instead of duplicating them.
        $kept = array_values(array_filter($this->detailRows, fn ($r) => ($r['source'] ?? '') !== $fileName));
        $this->detailRows = self::normalizeRows(array_merge($kept, $found));
        $flagged = count(array_filter($found, fn ($r) => $r['low_confidence']));
        $this->ocrMessage = count($found).' artwork row(s) extracted from "'.$fileName.'".'.($flagged ? ' '.$flagged.' need checking (highlighted).' : '');

        // The sheet states a quantity per section: say so when the rows read do not add up to it.
        $read = array_count_values(array_column($found, 'section'));
        $short = array_filter($parser->quantities, fn ($qty, $name) => $qty !== ($read[$name] ?? 0), ARRAY_FILTER_USE_BOTH);
        foreach ($short as $name => $qty) {
            $this->ocrMessage .= ' "'.$name.'" lists '.$qty.' on the sheet, but '.($read[$name] ?? 0).' row(s) were read: please compare.';
        }

        $this->persistRows();
        $this->markFile($fileName, $short === [] ? 'done' : 'short', $this->ocrMessage);
        $this->openGroups([$fileName]);
    }

    public function reportOcrFailure(string $fileName, string $reason): void
    {
        $this->guard();
        $this->ocrFailed = true;
        $fileName = self::sourceName($fileName);
        $this->ocrMessage = 'Could not read "'.$fileName.'": '.Str::limit($reason, 200, '').' You can add the rows manually.';
        $this->markFile($fileName, 'failed', $this->ocrMessage);
        $this->openGroups([$fileName]);
    }

    private static function sourceName(string $fileName): string
    {
        return trim(Str::limit(basename($fileName), 150, ''));
    }

    private function markFile(string $file, string $status, string $message): void
    {
        $entry = ['file' => $file, 'status' => $status, 'message' => $message];

        foreach ($this->ocrFiles as $i => $known) {
            if ($known['file'] === $file) {
                $this->ocrFiles[$i] = $entry;

                return;
            }
        }
        $this->ocrFiles[] = $entry;
    }

    /** Expands the groups of these sources in the browser. @param array<int, string> $sources */
    private function openGroups(array $sources): void
    {
        $this->dispatch('ppf-open-groups', groups: array_values(array_unique(array_map(self::groupKey(...), $sources))));
    }

    private static function groupKey(string $source): string
    {
        return substr(md5($source), 0, 12);
    }

    /**
     * The Print Details table by source image: files in table order, then files without rows (being read or
     * failed), then the rows added by hand. Rows keep their index in $detailRows, which editing and removing use.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fileGroups(): array
    {
        $rows = [];
        foreach ($this->detailRows as $i => $row) {
            $rows[' '.($row['source'] ?? '')][$i] = $row; // the space keeps a numeric name a string key
        }

        $states = [];
        foreach ($this->ocrFiles as $f) {
            $states[' '.$f['file']] = $f;
            $rows[' '.$f['file']] ??= [];
        }

        if (isset($rows[' manual'])) {
            $manual = $rows[' manual'];
            unset($rows[' manual']);
            $rows[' manual'] = $manual;
        }

        // The saved file a group was read from (the latest one of that name).
        $saved = [];
        foreach ($this->task->printing_attachments ?? [] as $f) {
            if (empty($f['removed_at'])) {
                $saved[' '.self::sourceName((string) $f['name'])] = PrintingFilePreviewService::keyFor($f);
            }
        }

        $groups = [];
        foreach ($rows as $key => $items) {
            $source = substr($key, 1);
            $isFile = ! in_array($source, ['', 'manual'], true);
            $groups[] = [
                'key' => self::groupKey($source),
                'label' => $isFile ? $source : ($source === 'manual' ? 'Added manually' : 'Other rows'),
                'is_file' => $isFile,
                'preview' => $isFile ? ($saved[$key] ?? null) : null,
                'status' => $states[$key]['status'] ?? 'done',
                'message' => $states[$key]['message'] ?? '',
                'rows' => $items,
                'sq_ft' => self::grandTotal($items),
                'bad' => count(self::incompleteRows($items)),
                'low' => count(array_filter($items, fn ($r) => (bool) ($r['low_confidence'] ?? false))),
            ];
        }

        return $groups;
    }

    public function updatedDetailRows($value = null, $key = null): void
    {
        $this->guard();
        $this->guardNotCorrection();

        // A row the Designer edited counts as reviewed once it is complete.
        $index = is_string($key) ? (int) explode('.', $key)[0] : null;
        if ($index !== null && isset($this->detailRows[$index])) {
            $this->detailRows[$index]['low_confidence'] = false;
        }

        $this->detailRows = self::normalizeRows($this->detailRows);
        $this->persistRows();
    }

    public function addDetailRow(): void
    {
        $this->guard();
        $this->guardNotCorrection();

        $this->detailRows[] = ['sno' => '', 'file_name' => '', 'print_type' => '', 'width' => null, 'height' => null, 'sq_ft' => null, 'section' => '', 'source' => 'manual', 'low_confidence' => true, 'note' => ''];
        $this->detailRows = self::normalizeRows($this->detailRows);
        $this->persistRows();
        $this->openGroups(['manual']);
    }

    public function removeDetailRow(int $index): void
    {
        $this->guard();
        $this->guardNotCorrection();

        unset($this->detailRows[$index]);
        $this->detailRows = self::normalizeRows(array_values($this->detailRows));
        $this->persistRows();
    }

    public function clearDetailRows(): void
    {
        $this->guard();
        $this->guardNotCorrection();

        $this->detailRows = [];
        $this->ocrMessage = '';
        $this->ocrFiles = array_values(array_filter($this->ocrFiles, fn ($f) => $f['status'] === 'reading')); // still being read
        $this->persistRows();
    }

    /**
     * "Clear all": the table, every image's extraction status and the printing files themselves. Files go through
     * removeAttachment(), so a file BD already received is still only marked removed. Links are not touched.
     */
    public function clearAll(): void
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();

        $this->clearDetailRows();
        $this->ocrFiles = [];
        $this->ocrFailed = false;

        foreach (array_reverse(array_keys(array_values($this->task->fresh()->printing_attachments ?? []))) as $index) {
            $this->removeAttachment($index);
        }

        $this->uploadIds = null;
        $this->dispatch('ppf-cleared');
        $this->dispatch('printing-files-saved'); // empties the picker's list
    }

    private function persistRows(): void
    {
        $rows = $this->detailRows;

        $this->mutate(function (DesignTask $locked) use ($rows) {
            $updates = ['print_detail_rows' => $rows ?: null];
            if ($rows !== []) {
                $updates['print_type'] = self::printDetailsFromRows($rows)['print_type'];
            }

            // The Sq. Ft. of the handover follows the table's grand total once every row is complete.
            if ($rows !== [] && self::incompleteRows($rows) === []) {
                $updates['print_sq_ft'] = self::grandTotal($rows);
            }

            $locked->update($updates);
        });

    }

    /** Clean, bounded rows with the square feet recomputed from the inch dimensions. @return array<int, array<string, mixed>> */
    public static function normalizeRows(array $rows): array
    {
        $out = [];

        foreach (array_slice(array_values($rows), 0, 300) as $r) {
            if (! is_array($r)) {
                continue;
            }

            $num = fn ($v) => is_numeric($v) && (float) $v > 0 && (float) $v <= 100000 ? round((float) $v, 2) : null;
            $w = $num($r['width'] ?? null);
            $h = $num($r['height'] ?? null);
            $complete = $w !== null && $h !== null && trim((string) ($r['file_name'] ?? '')) !== '' && trim((string) ($r['print_type'] ?? '')) !== '';

            $out[] = [
                'sno' => Str::limit(trim((string) ($r['sno'] ?? '')), 10, ''),
                'file_name' => Str::limit(trim((string) ($r['file_name'] ?? '')), 250, ''),
                'print_type' => Str::limit(trim((string) ($r['print_type'] ?? '')), 150, ''),
                'width' => $w,
                'height' => $h,
                'sq_ft' => $w !== null && $h !== null ? PrintDetailsParser::sqFt($w, $h) : null,
                'section' => Str::limit(trim((string) ($r['section'] ?? '')), 150, ''),
                'source' => Str::limit(trim((string) ($r['source'] ?? '')), 150, ''),
                'low_confidence' => ! $complete || (bool) ($r['low_confidence'] ?? false),
                'note' => ! $complete ? 'Enter the File Name, Print Type, width and height.' : (string) (($r['low_confidence'] ?? false) ? ($r['note'] ?? '') : ''),
            ] + (($box = self::box($r['box'] ?? null)) ? ['box' => $box] : []);
        }

        return $out;
    }

    /** A caption's place on its sheet (x0, x1, y0, y1 from 0 to 1); null when it is not a proper box. @return array<int, float>|null */
    private static function box(mixed $box): ?array
    {
        if (! is_array($box) || count($box) !== 4 || array_filter($box, fn ($n) => ! is_numeric($n) || $n < 0 || $n > 1) !== []) {
            return null;
        }
        $box = array_map(fn ($n) => round((float) $n, 5), array_values($box));

        return $box[1] > $box[0] && $box[3] > $box[2] ? $box : null;
    }

    // ---- Preview check (printing files against Progress Update previews) ------------------------

    /** The previews offered in the comparison dialog. @return list<array{key: string, name: string, reference: string}> */
    #[Renderless]
    public function previewCandidates(PreviewMatchService $matches): array
    {
        $this->guard();

        return array_values(array_map(fn ($c) => ['key' => $c['key'], 'name' => $c['name'], 'reference' => $c['reference']], $matches->candidates($this->task)['list']));
    }

    public function confirmPreview(string $item, string $candidate, PreviewMatchService $matches): void
    {
        $this->guardPreviews();
        $done = $matches->confirm($this->task, Auth::user(), $item, $candidate);
        $this->history($this->task, 'preview_check_confirmed', Str::limit('Preview check: "'.$done['label'].'" ('.$done['file_name'].') confirmed as the same artwork as '.$done['confirmed_with'].'.', 990));
        $this->previewSelected = array_values(array_diff($this->previewSelected, [$item]));
    }

    public function selectOpenPreviews(PreviewMatchService $matches): void
    {
        $this->guardPreviews();
        $this->previewSelected = array_values(array_column(array_filter($matches->report($this->task)['items'], fn ($i) => ! $i['resolved'] && $i['status'] !== 'pending'), 'key'));
    }

    public function acknowledgePreviews(PreviewMatchService $matches): void
    {
        $this->guardPreviews();
        $done = $matches->acknowledge($this->task, Auth::user(), array_filter($this->previewSelected, 'is_string'), $this->previewReason);
        $this->history($this->task, 'preview_check_acknowledged', Str::limit('Preview check: no matching preview acknowledged ('.trim($this->previewReason).') for '.count($done).' artwork(s): '.implode('; ', array_column($done, 'label')), 990));
        $this->reset(['previewSelected', 'previewReason']);
    }

    public function undoPreviewDecision(string $item, PreviewMatchService $matches): void
    {
        $this->guardPreviews();
        $matches->undo($this->task, $item);
    }

    public function recheckPreviews(PreviewMatchService $matches): void
    {
        $this->guardPreviews();
        $matches->restart($this->task);
    }

    private function guardPreviews(): void
    {
        $this->guard();
        $this->guardNotCorrection();
        $this->resetErrorBag();
        $this->task->refresh();
    }

    /** The state of the Preview check, with the address of each artwork's picture. */
    private function previewCheck(): array
    {
        $report = app(PreviewMatchService::class)->report($this->task);
        foreach ($report['items'] as $i => $item) {
            $report['items'][$i]['picture'] = $item['why'] === null && $item['status'] !== 'pending' ? route('tasks.preview-check.artwork', [$this->task, $item['key']]) : null;
        }

        return $report;
    }

    /** Rows that cannot be submitted: missing dimensions, name or type. @return array<int, int> */
    public static function incompleteRows(array $rows): array
    {
        return array_keys(array_filter($rows, fn ($r) => ($r['sq_ft'] ?? null) === null || trim((string) ($r['file_name'] ?? '')) === '' || trim((string) ($r['print_type'] ?? '')) === ''));
    }

    /** Handover columns derived from the OCR table: distinct print types (joined) and the grand total. @return array<string, mixed> */
    public static function printDetailsFromRows(array $rows): array
    {
        $types = array_values(array_unique(array_filter(array_map(fn ($r) => trim((string) ($r['print_type'] ?? '')), $rows))));

        return ['from_rows' => true, 'print_type' => Str::limit(implode(', ', $types), 60, ''), 'print_material' => null, 'print_sq_ft' => self::grandTotal($rows)];
    }

    public static function grandTotal(array $rows): float
    {
        return round(array_sum(array_map(fn ($r) => (float) ($r['sq_ft'] ?? 0), $rows)), 2);
    }
    /** Prepare Printing File, or a ticket sent back by Operations for corrections. */
    private static function editable(DesignTask $task): bool
    {
        return $task->status === DesignTask::STATUS_PREPARE_PRINTING_FILE || $task->awaitsOperationsRework()
            || ($task->status === DesignTask::STATUS_INHOUSE_PRINT_REWORK && $task->isManagedInhouse());
    }

    private function guard(): void
    {
        abort_unless($this->task->canBePreparedForPrintingBy(Auth::user()), 403);
        abort_unless(self::editable($this->task), 403, 'This ticket is not in Prepare Printing File.');
    }

    private function guardNotCorrection(): void
    {
        abort_if($this->task->awaitsOperationsRework(), 403, 'Earlier submission details cannot be changed during an Operations correction.');
    }

    /** Files and links changed while fixing an Operations correction go to the Screen 03 History of the next cycle. */
    private function correctionLog(DesignTask $task, string $event, string $description): void
    {
        if (! $task->awaitsOperationsRework()) {
            return;
        }

        $cycleNo = (int) OperationsReviewCycle::query()->where('design_task_id', $task->id)->max('cycle_no') + 1;
        app(OperationsActivityLogger::class)->log($task, 'files', $event, $description, Auth::user(), null, ['cycle_no' => $cycleNo]);
    }

    /** Runs a change against the locked row, re-checking owner and stage inside the transaction. */
    private function mutate(Closure $change): void
    {
        DB::transaction(function () use ($change) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($this->task->id);

            abort_unless($locked->canBePreparedForPrintingBy(Auth::user()) && self::editable($locked), 403);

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
            'grandTotal' => self::grandTotal($this->detailRows),
            'rowGroups' => self::editable($this->task) ? $this->fileGroups() : [],
            'previewCheck' => self::editable($this->task) && ! $this->task->awaitsOperationsRework() ? $this->previewCheck() : null,
            'previewUrl' => fn (string $key, string $size) => route('tasks.printing-attachments.preview.picture', [$this->task, ...explode('-', $key), $size]),
            'progressFiles' => self::editable($this->task) ? app(TaskAttachmentCatalog::class)->progressFiles($this->task) : [],
            'badRows' => self::incompleteRows($this->detailRows),
            'sectionTotals' => collect($this->detailRows)->groupBy(fn ($r) => $r['section'] !== '' ? $r['section'] : '—')->map(fn ($g) => ['count' => $g->count(), 'sq_ft' => round($g->sum(fn ($r) => (float) $r['sq_ft']), 2)]),
            'correctionMode' => $this->task->awaitsOperationsRework(),
            'uploadVersion' => OperationsReworkService::uploadVersion($this->task),
            'submittedVersion' => OperationsReworkService::submittedVersion($this->task),
            'openRemarks' => $this->task->awaitsOperationsRework() ? app(OperationsReworkService::class)->openRemarks($this->task) : collect(),
            'reworkDeadline' => OperationsReworkService::reworkDeadline($this->task),
            'verticalLabel' => IncomingSubmissionService::verticalLabel($this->task->vertical),
            'teamLocked' => DesignTask::defaultOperationsTeamFor($this->task->vertical) !== null,
            'checkStates' => $states = $this->verifying ? app(DesignerHandoverChecklistService::class)->states($this->task) : [],
            'verifiedCount' => $states === [] ? 0 : app(DesignerHandoverChecklistService::class)->verifiedCount($states),
            'stageDefs' => HandoverChecklist::STAGES,
            'inhouseJob' => $this->task->isManagedInhouse(),
            'inhouseRemarks' => $this->task->status === DesignTask::STATUS_INHOUSE_PRINT_REWORK ? \App\Services\InhouseProjectService::openRemarks($this->task) : collect(),
            // BD Rework: Move to BD stays disabled until a corrected printing file is uploaded.
            'needsNewFile' => $this->task->status === DesignTask::STATUS_INHOUSE_PRINT_REWORK && ! \App\Services\OperationsHandoverService::hasNewInhouseFile($this->task),
        ]);
    }
}
