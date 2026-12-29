<?php

namespace App\Livewire\Designer;

use App\Models\DesignTask;
use App\Models\DesignTaskBdReview;
use App\Models\DesignTaskComment;
use App\Models\DesignTaskCommentAttachment;
use App\Models\DesignTaskEditHistory;
use App\Models\DesignTaskEodRecord;
use App\Models\DesignTaskRequest;
use App\Models\DesignTaskStatusHistory;
use App\Models\FileUpload;
use App\Services\CloudMultipartUploadService;
use App\Services\CommentReadStateService;
use App\Services\DesignTaskPipelineService;
use App\Services\DesignTaskProgressService;
use App\Services\DesignTaskReportingService;
use App\Services\DesignTaskRequestService;
use App\Services\DesignTaskStatusService;
use App\Services\TaskNotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;

class TaskDetail extends Component
{
    use WithFileUploads;

    public DesignTask $task;

    public string $comment = '';

    public array $attachments = [];

    /** Comma-separated FileUpload ids, set by multi-file-upload.js once each chat attachment has finished uploading. */
    public ?string $commentUploadId = null;

    /** @mention tokens of the chat message being written ("u:<id>,r:<role>"; js/chat-mentions.js). */
    public string $chatMentions = '';

    public string $clarificationMessage = '';

    public array $clarificationAttachments = [];

    protected $listeners = [
        'request-created' => '$refresh',
        // Lets nested components refresh this page's status pill/tabs without a reload.
        'task-status-changed' => '$refresh',
    ];

    public ?int $eodCompletedCount = null;

    /** FileUpload id, set by public/js/large-zip-upload.js once the direct-to-Spaces upload completes. */
    public ?string $taskUpdateUploadId = null;

    public ?string $reworkUploadId = null;

    public ?int $reworkCompletedCount = null;

    public bool $swapInitiatorReadOnly = false;

    public bool $selfDeclinedReadOnly = false;

    /** For a split-requester opening the child task assigned to another Designer. */
    public bool $splitRequesterReadOnly = false;

    public int $commentUnreadCount = 0;

    private function isSwapShadowTask(?DesignTask $task = null): bool
    {
        $task ??= $this->task;
        $requirements = $task->requirements ?? [];

        if ((bool) data_get($requirements, '_swap_shadow', false)) {
            return true;
        }

        $userId = (int) Auth::id();

        if (
            (int) ($requirements['_swap_original_designer_id'] ?? 0) === $userId
            || (int) ($requirements['_swap_previous_designer_id'] ?? 0) === $userId
        ) {
            return true;
        }

        $swapRequestId = (int) ($requirements['_swap_request_id'] ?? 0);

        if ($swapRequestId > 0) {
            return DesignTaskRequest::query()
                ->whereKey($swapRequestId)
                ->where('request_type', 'swap')
                ->where('requested_by', $userId)
                ->where('overall_status', 'approved')
                ->exists();
        }

        return DesignTaskRequest::query()
            ->where('design_task_id', $task->id)
            ->where('request_type', 'swap')
            ->where('requested_by', $userId)
            ->where('overall_status', 'approved')
            ->exists();
    }

    private function canViewTaskUpdation(?DesignTask $task = null): bool
    {
        $task ??= $this->task;

        return in_array($task->status, [
            'in_progress',
            'waiting_confirmation',
            'rework',
            'completed',
        ], true);
    }

    private function canInteractFully(?DesignTask $task = null): bool
    {
        $task ??= $this->task;

        return (int) $task->designer_id === (int) Auth::id()
            && ! $this->isSwapShadowTask($task);
    }

    /**
     * Resolves the FileUpload a large-zip-upload.js session finished for this
     * task — never trusts the raw id without re-checking ownership/purpose/
     * status, since it's just a Livewire property set from client JS.
     */
    private function resolveCompletedUpload(?string $uploadId, string $purpose, string $errorField, string $errorMessage): FileUpload
    {
        $upload = ($uploadId !== null && $uploadId !== '')
            ? FileUpload::query()
                ->where('id', $uploadId)
                ->where('user_id', Auth::id())
                ->where('design_task_id', $this->task->id)
                ->where('purpose', $purpose)
                ->where('status', 'completed')
                ->whereNull('consumed_at')
                ->first()
            : null;

        if (! $upload) {
            throw ValidationException::withMessages([$errorField => $errorMessage]);
        }

        return $upload;
    }

    /**
     * Same checks as resolveCompletedUpload() for a comma-separated id list
     * (several separate files). Several files / non-ZIP files must total below
     * the ZIP-only threshold, matching the browser-side rule.
     *
     * @return array<int, FileUpload> in the order they were listed
     */
    private function resolveCompletedUploads(?string $uploadIds, string $purpose, string $errorField, string $errorMessage): array
    {
        $ids = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $uploadIds)), 'ctype_digit')));

        if ($ids === [] || count($ids) > 20) {
            throw ValidationException::withMessages([$errorField => $errorMessage]);
        }

        $found = FileUpload::query()
            ->whereIn('id', $ids)
            ->where('user_id', Auth::id())
            ->where('design_task_id', $this->task->id)
            ->where('purpose', $purpose)
            ->where('status', 'completed')
            ->whereNull('consumed_at')
            ->get()
            ->keyBy('id');

        if ($found->count() !== count($ids)) {
            throw ValidationException::withMessages([$errorField => $errorMessage]);
        }

        $uploads = array_map(fn ($id) => $found[(int) $id], $ids);
        $singleZip = count($uploads) === 1 && strtolower(pathinfo($uploads[0]->original_filename, PATHINFO_EXTENSION)) === 'zip';

        if (! $singleZip && array_sum(array_map(fn ($u) => (int) $u->size_bytes, $uploads)) >= CloudMultipartUploadService::PROGRESS_UPDATE_ZIP_ONLY_THRESHOLD_BYTES) {
            throw ValidationException::withMessages([$errorField => 'Files totalling 350 MB or more must be uploaded as one ZIP.']);
        }

        return $uploads;
    }

    /**
     * Promotes every upload after the first to its own final path and returns
     * the list stored in design_task_eod_records.extra_attachments.
     *
     * @param  array<int, FileUpload>  $extraUploads
     * @return array<int, array{disk: string, path: string, name: string}>|null
     */
    private function promoteExtraUploads(array $extraUploads, string $directory, string $baseName): ?array
    {
        $extra = [];

        foreach (array_values($extraUploads) as $n => $upload) {
            $extension = strtolower(pathinfo($upload->original_filename, PATHINFO_EXTENSION)) ?: 'bin';
            $path = $directory.'/'.$baseName.'-'.($n + 2).'.'.$extension;
            app(CloudMultipartUploadService::class)->promoteToFinalPath($upload, $path);
            $extra[] = ['disk' => 'spaces', 'path' => $path, 'name' => $upload->original_filename];
        }

        return $extra ?: null;
    }

    public function mount(DesignTask $task): void
    {
        $user = Auth::user();
        abort_unless($user?->role === 'designer', 403);

        $isCurrentDesigner = (int) $task->designer_id === (int) $user->id;

        $requirements = $task->requirements ?? [];
        $swapRequestId = (int) ($requirements['_swap_request_id'] ?? 0);
        $swapOriginalDesignerId = (int) ($requirements['_swap_original_designer_id'] ?? 0);
        $swapPreviousDesignerId = (int) ($requirements['_swap_previous_designer_id'] ?? 0);

        $isApprovedSwapInitiator = false;

        if ($swapOriginalDesignerId === (int) $user->id || $swapPreviousDesignerId === (int) $user->id) {
            $isApprovedSwapInitiator = true;
        }

        if (! $isApprovedSwapInitiator && $swapRequestId > 0) {
            $isApprovedSwapInitiator = DesignTaskRequest::query()
                ->whereKey($swapRequestId)
                ->where('request_type', 'swap')
                ->where('requested_by', $user->id)
                ->where('overall_status', 'approved')
                ->exists();
        }

        if (! $isApprovedSwapInitiator) {
            $isApprovedSwapInitiator = DesignTaskRequest::query()
                ->where('design_task_id', $task->id)
                ->where('request_type', 'swap')
                ->where('requested_by', $user->id)
                ->where('overall_status', 'approved')
                ->exists();
        }

        $isSelfDeclinedViewer = ! $isCurrentDesigner && DesignTaskRequest::query()
            ->where('design_task_id', $task->id)
            ->where('request_type', 'decline')
            ->where('requested_by', $user->id)
            ->where('overall_status', 'approved')
            ->exists();

        // The requester of an approved split can open the child task created for
        // another Designer (e.g. from their own "Split Tasks" Kanban column) to
        // track it, but never interacts with it — that Designer's own workspace
        // owns the workflow. Matched via split_details->created_task_id, the same
        // link the Kanban split-log listing itself is built from.
        $isSplitRequester = ! $isCurrentDesigner && DesignTaskRequest::query()
            ->where('request_type', 'split')
            ->where('overall_status', 'approved')
            ->where('requested_by', $user->id)
            ->where('split_details->created_task_id', $task->id)
            ->exists();

        abort_unless($isCurrentDesigner || $isApprovedSwapInitiator || $isSelfDeclinedViewer || $isSplitRequester, 403);

        $this->swapInitiatorReadOnly = $isApprovedSwapInitiator
            && (
                ! $isCurrentDesigner
                || (bool) data_get($requirements, '_swap_shadow', false)
            );

        $this->selfDeclinedReadOnly = $isSelfDeclinedViewer;

        $this->splitRequesterReadOnly = $isSplitRequester;

        $this->task = $task;

        $readState = app(CommentReadStateService::class);
        $this->commentUnreadCount = $readState->unreadCountFor($user, $task);
        $readState->markReadFor($user, $task);

        $this->reconcileCompletedRework();
    }

    private function reconcileCompletedRework(): void
    {
        // Operations corrections (Screen 03) wait for a resubmission to Operations, never auto-advance to BD review.
        if ($this->swapInitiatorReadOnly || $this->selfDeclinedReadOnly || $this->task->status !== 'rework' || $this->task->awaitsOperationsRework()) {
            return;
        }

        $progressService = app(DesignTaskProgressService::class);

        // 100% overall progress is the final completion signal.
        // Do not keep legacy Rework tasks stuck only because older rows do not
        // have a DesignTaskBdReview record for the current cycle.
        if (! $progressService->isComplete($this->task)) {
            return;
        }

        $moved = false;

        DB::transaction(function () use (&$moved): void {
            $task = DesignTask::query()->lockForUpdate()->findOrFail($this->task->id);
            $progressService = app(DesignTaskProgressService::class);

            if ($task->status !== 'rework' || $task->awaitsOperationsRework() || ! $progressService->isComplete($task)) {
                return;
            }

            $moved = true;
            $task->update(['status' => 'waiting_confirmation']);

            app(DesignTaskRequestService::class)->autoRejectPendingForStatus(
                $task,
                'waiting_confirmation',
                Auth::user()
            );

            DesignTaskStatusHistory::create([
                'design_task_id' => $task->id,
                'from_status' => 'rework',
                'to_status' => 'waiting_confirmation',
                'changed_by' => Auth::id(),
                'change_source' => 'rework_reconciled',
                'note' => 'Rework progress reached 100% and was automatically moved to Waiting for BD Review.',
            ]);
        });

        $this->task = $this->task->fresh();

        if ($moved) {
            app(TaskNotificationService::class)->statusChanged($this->task, 'waiting_confirmation', Auth::user());
        }
    }

    public function moveToNextStatus(): void
    {
        abort_unless($this->canInteractFully(), 403);

        abort_if($this->swapInitiatorReadOnly, 403, 'This swapped task is read-only for the original Designer.');

        abort_if($this->splitRequesterReadOnly, 403, 'This split task is read-only for the requester.');

        $nextStatus = app(DesignTaskStatusService::class)
            ->nextDesignerStatus($this->task->status);

        if ($nextStatus === null) {
            $this->addError('status', 'No further Designer status movement is available.');

            return;
        }

        $this->task = app(DesignTaskStatusService::class)
            ->moveAsDesigner($this->task, Auth::user(), $nextStatus, 'detail_button');

        $this->dispatch('task-status-changed', message: 'Task moved successfully.');
    }

    /**
     * Cheap fingerprint of the general conversation, polled by the floating chat so
     * a message sent by BD (or anyone else) appears without a manual reload. Renderless:
     * it never triggers a re-render itself — the page only calls $refresh when this changes.
     */
    #[\Livewire\Attributes\Renderless]
    public function chatState(): array
    {
        $query = DesignTaskComment::query()
            ->where('design_task_id', $this->task->id)
            ->where(fn ($q) => $q->whereNull('context')->orWhere('context', '!=', 'clarification'));

        return ['count' => (int) $query->count(), 'last' => (int) $query->max('id')];
    }

    public function addComment(): void
    {
        abort_if($this->selfDeclinedReadOnly || $this->splitRequesterReadOnly, 403);

        $this->validate([
            'comment' => ['required', 'string', 'max:10000'],
        ]);

        $uploads = app(CloudMultipartUploadService::class)->resolveCommentUploads(Auth::user(), $this->task, $this->commentUploadId);

        $recipients = app(\App\Services\Operations\JobGroupChatService::class)->resolveMentions(Auth::user(), $this->task, array_filter(explode(',', $this->chatMentions)));

        $this->persistComment($this->comment, [], null, 'comment', $uploads, $recipients);

        $this->reset(['comment', 'attachments', 'commentUploadId', 'chatMentions']);
        $this->dispatch('chat-comment-sent');
        $this->dispatch('comment-added', message: 'Comment added successfully.');
    }

    public function addClarification(): void
    {
        abort_if($this->selfDeclinedReadOnly || $this->splitRequesterReadOnly, 403);

        if ($this->task->status === 'completed') {
            $this->addError('clarificationMessage', 'Clarification is read-only once the task is completed.');

            return;
        }

        $this->validate([
            'clarificationMessage' => ['required', 'string', 'max:10000'],
            'clarificationAttachments' => ['array', 'max:10'],
            'clarificationAttachments.*' => ['file', 'max:102400'],
        ]);

        $this->persistComment($this->clarificationMessage, $this->clarificationAttachments, 'need_clarification', 'clarification');

        $this->reset(['clarificationMessage', 'clarificationAttachments']);
        $this->dispatch('comment-added', message: 'Clarification sent successfully.');
    }

    private function persistComment(string $message, array $files, ?string $statusAtComment = null, string $context = 'comment', array $uploads = [], ?array $recipients = null): void
    {
        $newComment = DB::transaction(function () use ($message, $files, $statusAtComment, $context, $uploads, $recipients) {
            $newComment = DesignTaskComment::create([
                'design_task_id' => $this->task->id,
                'user_id' => Auth::id(),
                'status_at_comment' => $statusAtComment ?? $this->task->status,
                'context' => $context,
                'comment' => trim($message),
            ] + \App\Services\Operations\JobGroupChatService::recipientsColumn($recipients)); // only tagged messages write the column

            foreach ($files as $index => $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                $originalBase = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                $extension = strtolower($file->getClientOriginalExtension());
                $safeBase = $originalBase !== '' ? $originalBase : 'attachment';

                $fileName = sprintf(
                    '%s__comment-%05d__%s__%s__%02d.%s',
                    $this->task->task_id,
                    $newComment->id,
                    $safeBase,
                    now()->format('Ymd-His-v'),
                    $index + 1,
                    $extension
                );

                $root = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/');
                $directory = implode('/', [
                    $root,
                    now()->format('Y'),
                    $this->task->vertical,
                    $this->task->task_id.'_'.Str::slug($this->task->task_name),
                    Str::slug($this->task->task_nature),
                    'comments',
                    'comment-'.$newComment->id,
                ]);

                $path = $file->storePubliclyAs($directory, $fileName, 'spaces');

                DesignTaskCommentAttachment::create([
                    'design_task_comment_id' => $newComment->id,
                    'disk' => 'spaces',
                    'path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ]);
            }

            if ($uploads !== []) {
                app(CloudMultipartUploadService::class)->attachToComment($newComment, $this->task, $uploads);
            }

            return $newComment;
        });

        app(TaskNotificationService::class)->commentAdded(
            $this->task->fresh(),
            Auth::user(),
            trim($message),
            $context === 'clarification'
        );
        if ($recipients) { // the selected recipients only
            app(\App\Services\Operations\JobGroupChatService::class)->notifyMentions($newComment, $this->task, Auth::user(), $recipients);
        }
    }

    public function submitEod(): void
    {
        abort_unless(Auth::user()?->role === 'designer' && $this->canInteractFully(), 403);

        if ($this->task->status !== 'in_progress') {
            $this->addError('eodCompletedCount', 'Task Updation is enabled only while the task is In Progress.');

            return;
        }

        $this->validate([
            'eodCompletedCount' => ['required', 'integer', 'min:1'],
        ], [
            'eodCompletedCount.required' => 'Enter the number of creatives added to progress.',
        ]);

        $uploads = $this->resolveCompletedUploads($this->taskUpdateUploadId, 'progress_update', 'taskUpdateUploadId', 'Upload at least one file for this Task Updation.');
        $fileUpload = $uploads[0];
        $extraUploads = array_slice($uploads, 1);
        $autoCompleted = false;

        DB::transaction(function () use ($fileUpload, $extraUploads, &$autoCompleted): void {
            $task = DesignTask::query()->lockForUpdate()->findOrFail($this->task->id);

            if ((int) $task->designer_id !== (int) Auth::id() || $task->status !== 'in_progress') {
                throw ValidationException::withMessages([
                    'eodCompletedCount' => 'Task Updation is no longer available for this task.',
                ]);
            }

            $progressService = app(DesignTaskProgressService::class);
            $alreadyCompleted = $progressService->completed($task);
            $remainingBefore = max(0, (int) $task->total_creatives - $alreadyCompleted);
            $progressAdded = (int) $this->eodCompletedCount;

            if ($remainingBefore <= 0) {
                throw ValidationException::withMessages([
                    'eodCompletedCount' => 'Creative progress is already 100%.',
                ]);
            }

            if ($progressAdded > $remainingBefore) {
                throw ValidationException::withMessages([
                    'eodCompletedCount' => 'You can add only '.$remainingBefore.' remaining creative'.($remainingBefore === 1 ? '' : 's').'.',
                ]);
            }

            $cumulativeCompleted = $alreadyCompleted + $progressAdded;
            $remainingAfter = max(0, (int) $task->total_creatives - $cumulativeCompleted);
            $root = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/');
            $directory = implode('/', [$root, now()->format('Y'), $task->vertical, $task->task_id.'_'.Str::slug($task->task_name), Str::slug($task->task_nature), 'task-updation']);
            $extension = strtolower(pathinfo($fileUpload->original_filename, PATHINFO_EXTENSION)) ?: 'zip';
            $fileName = $task->task_id.'__task-updation__'.now()->format('Ymd-His-v').'.'.$extension;
            $path = $directory.'/'.$fileName;
            app(CloudMultipartUploadService::class)->promoteToFinalPath($fileUpload, $path);
            $extraAttachments = $this->promoteExtraUploads($extraUploads, $directory, $task->task_id.'__task-updation__'.now()->format('Ymd-His-v'));

            DesignTaskEodRecord::create([
                'design_task_id' => $task->id,
                'designer_id' => Auth::id(),
                'update_type' => 'progress',
                'completed_count' => $progressAdded,
                'total_creatives_snapshot' => (int) $task->total_creatives,
                'cumulative_completed' => $cumulativeCompleted,
                'remaining_creatives' => $remainingAfter,
                'rework_count_snapshot' => null,
                'attachment_disk' => 'spaces',
                'attachment_path' => $path,
                'attachment_original_name' => $fileUpload->original_filename,
                'extra_attachments' => $extraAttachments,
                'submitted_at' => now(),
            ]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $task->id,
                'from_status' => $task->status,
                'to_status' => $task->status,
                'changed_by' => Auth::id(),
                'change_source' => 'task_updation',
                'note' => 'Task Updation submitted: '.$progressAdded.' progress added, '.$remainingAfter.' remaining.',
            ]);

            // Auto-advance only when creatives reach the exact total — never before.
            // Re-derived from the just-created record via isComplete(), not the locally
            // computed $cumulativeCompleted, so this stays correct if completion math
            // ever changes (e.g. rework send-backs already netted in via EOD sums).
            if ($progressService->isComplete($task)) {
                $fromStatus = $task->status;
                $task->update(['status' => 'waiting_confirmation']);

                app(DesignTaskRequestService::class)->autoRejectPendingForStatus(
                    $task,
                    'waiting_confirmation',
                    Auth::user()
                );

                DesignTaskStatusHistory::create([
                    'design_task_id' => $task->id,
                    'from_status' => $fromStatus,
                    'to_status' => 'waiting_confirmation',
                    'changed_by' => Auth::id(),
                    'change_source' => 'progress_completed',
                    'note' => 'All '.$task->total_creatives.' creative(s) completed. Automatically moved to Waiting for BD Review.',
                ]);

                $autoCompleted = true;
            }
        });

        $this->task = $this->task->fresh();
        $this->reset(['eodCompletedCount', 'taskUpdateUploadId']);
        $this->dispatch('eod-updated', message: 'Task Updation submitted successfully.');

        if ($autoCompleted) {
            app(TaskNotificationService::class)->statusChanged($this->task, 'waiting_confirmation', Auth::user());
            $this->dispatch('task-status-changed', message: 'All creatives completed. Ticket moved to Waiting for BD Review.');
        }
    }

    public function submitReworkUpdate(): void
    {
        abort_unless(Auth::user()?->role === 'designer' && $this->canInteractFully(), 403);

        if ($this->task->status !== 'rework') {
            $this->addError('reworkCompletedCount', 'Rework submission is available only while the task is in Rework.');

            return;
        }

        if ($this->task->awaitsOperationsRework()) {
            $this->addError('reworkCompletedCount', 'This ticket has Operations corrections. Answer the failed items and add the new creatives in the Operation Rework form.');

            return;
        }

        $progressService = app(DesignTaskProgressService::class);
        $pendingBefore = $progressService->currentReworkPending($this->task);

        $this->validate([
            'reworkCompletedCount' => ['required', 'integer', 'min:1', 'max:'.$pendingBefore],
        ], [
            'reworkCompletedCount.required' => 'Enter the number of reworked creatives being submitted.',
            'reworkCompletedCount.max' => 'You cannot submit more creatives than the current Rework pending count.',
        ]);

        $uploads = $this->resolveCompletedUploads($this->reworkUploadId, 'rework', 'reworkUploadId', 'Upload at least one file for this Rework.');
        $fileUpload = $uploads[0];
        $extraUploads = array_slice($uploads, 1);
        $submittedCount = (int) $this->reworkCompletedCount;
        $nextStage = 'rework';
        $pendingAfter = $pendingBefore;

        DB::transaction(function () use ($fileUpload, $extraUploads, $submittedCount, &$nextStage, &$pendingAfter): void {
            $task = DesignTask::query()->lockForUpdate()->findOrFail($this->task->id);

            if ((int) $task->designer_id !== (int) Auth::id() || $task->status !== 'rework') {
                throw ValidationException::withMessages([
                    'reworkCompletedCount' => 'Rework submission is no longer available for this task.',
                ]);
            }

            $progressService = app(DesignTaskProgressService::class);
            $reworkCount = $progressService->reworkCount($task);
            $pending = $progressService->currentReworkPending($task);

            if ($reworkCount < 1 || $pending < 1) {
                throw ValidationException::withMessages([
                    'reworkCompletedCount' => 'No pending creatives remain in the current Rework cycle.',
                ]);
            }

            if ($submittedCount > $pending) {
                throw ValidationException::withMessages([
                    'reworkCompletedCount' => 'You cannot submit more creatives than the current Rework pending count.',
                ]);
            }

            $root = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/');
            $directory = implode('/', [
                $root,
                now()->format('Y'),
                $task->vertical,
                $task->task_id.'_'.Str::slug($task->task_name),
                Str::slug($task->task_nature),
                'rework',
                'rework-'.$reworkCount,
            ]);

            $baseName = $task->task_id.'__rework-'.$reworkCount.'__'.now()->format('Ymd-His-v');
            $fileName = $baseName.'.'.(strtolower(pathinfo($fileUpload->original_filename, PATHINFO_EXTENSION)) ?: 'zip');
            $path = $directory.'/'.$fileName;
            app(CloudMultipartUploadService::class)->promoteToFinalPath($fileUpload, $path);
            $extraAttachments = $this->promoteExtraUploads($extraUploads, $directory, $baseName);

            // completed() includes this record, so calculate snapshots after create.
            DesignTaskEodRecord::create([
                'design_task_id' => $task->id,
                'designer_id' => Auth::id(),
                'update_type' => 'rework',
                'completed_count' => $submittedCount,
                'total_creatives_snapshot' => (int) $task->total_creatives,
                'cumulative_completed' => 0,
                'remaining_creatives' => 0,
                'rework_count_snapshot' => $reworkCount,
                'attachment_disk' => 'spaces',
                'attachment_path' => $path,
                'attachment_original_name' => $fileUpload->original_filename,
                'extra_attachments' => $extraAttachments,
                'submitted_at' => now(),
            ]);

            $completedNow = $progressService->completed($task);
            $remainingNow = $progressService->remaining($task);
            $pendingAfter = $progressService->currentReworkPending($task);

            DesignTaskEodRecord::query()
                ->where('design_task_id', $task->id)
                ->where('update_type', 'rework')
                ->where('rework_count_snapshot', $reworkCount)
                ->latest('id')
                ->limit(1)
                ->update([
                    'cumulative_completed' => $completedNow,
                    'remaining_creatives' => $remainingNow,
                ]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $task->id,
                'from_status' => 'rework',
                'to_status' => 'rework',
                'changed_by' => Auth::id(),
                'change_source' => 'rework_upload',
                'note' => 'Rework #'.$reworkCount.': '.$submittedCount.' creative(s) resubmitted. '.$pendingAfter.' rework creative(s) pending.',
            ]);

            $isFullyComplete = $progressService->isComplete($task);

            if ($isFullyComplete || $pendingAfter === 0) {
                $nextStage = $isFullyComplete
                    ? 'waiting_confirmation'
                    : 'in_progress';

                // At 100%, overall progress is authoritative. This prevents a task
                // being trapped in Rework because of stale cycle metadata.
                if ($isFullyComplete) {
                    $pendingAfter = 0;
                }

                $task->update(['status' => $nextStage]);

                app(DesignTaskRequestService::class)->autoRejectPendingForStatus(
                    $task,
                    $nextStage,
                    Auth::user()
                );

                DesignTaskStatusHistory::create([
                    'design_task_id' => $task->id,
                    'from_status' => 'rework',
                    'to_status' => $nextStage,
                    'changed_by' => Auth::id(),
                    'change_source' => 'rework_completed',
                    'note' => $nextStage === 'waiting_confirmation'
                        ? 'Rework #'.$reworkCount.' reached 100% and returned to Waiting for Confirmation.'
                        : 'Rework #'.$reworkCount.' completed and returned to In Progress because overall progress is below 100%.',
                ]);
            }
        });

        $this->task = $this->task->fresh();
        $this->reset(['reworkCompletedCount', 'reworkUploadId']);

        if ($nextStage === 'waiting_confirmation') {
            app(TaskNotificationService::class)->statusChanged($this->task, 'waiting_confirmation', Auth::user());
        }

        $message = $pendingAfter > 0
            ? 'Rework submitted. '.$pendingAfter.' creative(s) remain in this Rework cycle.'
            : ($nextStage === 'waiting_confirmation'
                ? 'Rework completed. Task sent to Waiting for Confirmation.'
                : 'Rework completed. Task returned to In Progress.');

        $this->dispatch('eod-updated', message: $message);
        $this->dispatch('task-status-changed', message: $message);
    }

    public function render()
    {
        $this->task->refresh()->load(['designer:id,name,role', 'assigner:id,name,role']);

        $comments = DesignTaskComment::query()
            ->with(['user:id,name,role', 'attachments'])
            ->where('design_task_id', $this->task->id)
            ->latest()
            ->get();

        $clarificationComments = $comments
            ->where('context', 'clarification')
            ->sortBy('created_at')
            ->values();

        $generalComments = $comments
            ->reject(fn ($c) => $c->context === 'clarification')
            ->values();

        $requirementAttachmentGroups = $this->collectRequirementAttachments(
            $this->task->requirements ?? []
        );

        $requirementAttachmentCount = collect($requirementAttachmentGroups)
            ->sum(fn (array $group) => count($group['files']));

        $audioFiles = $this->collectAudioFiles($this->task->requirements ?? []);

        $commentAttachmentCount = $comments->sum(
            fn (DesignTaskComment $comment) => $comment->attachments->count()
        );

        $requestRelations = [
            'requester:id,name,role',
            'targetDesigner:id,name',
            'approvedDesigner:id,name',
            'designerHeadActor:id,name,role',
            'adminActor:id,name,role',
            'task:id,task_id,task_name,designer_id,total_creatives',
        ];

        $splitRequests = DesignTaskRequest::query()
            ->with($requestRelations)
            ->where('request_type', 'split')
            ->where(function ($query) {
                $query->where('design_task_id', $this->task->id);

                $originatingRequestId = data_get($this->task->requirements, '_split_request_id');
                if ($originatingRequestId) {
                    $query->orWhere('id', $originatingRequestId);
                }
            })
            ->latest()
            ->get();

        $originTaskCode = data_get($this->task->requirements, '_split_from_task_id');
        $splitOriginTask = $originTaskCode
            ? DesignTask::query()->with('designer:id,name')->where('task_id', $originTaskCode)->first()
            : null;

        $eodRecords = DesignTaskEodRecord::query()
            ->with('designer:id,name,role')
            ->where('design_task_id', $this->task->id)
            ->latest('submitted_at')
            ->get();

        $progressService = app(DesignTaskProgressService::class);
        $eodCompletedTotal = $progressService->completed($this->task);
        $eodRemaining = $progressService->remaining($this->task, $eodCompletedTotal);
        $progressPercentage = $progressService->percentage($this->task, $eodCompletedTotal);
        $progressColorKey = $progressService->colorKey($progressPercentage);
        $reworkCount = $progressService->reworkCount($this->task);
        $currentReworkHasUpload = $progressService->currentReworkHasUpload($this->task, $eodCompletedTotal);

        $editHistory = collect();

        if (Schema::hasTable('design_task_edit_histories')) {
            $editHistory = DesignTaskEditHistory::query()
                ->with('editor:id,name,role')
                ->where('design_task_id', $this->task->id)
                ->latest('created_at')
                ->get()
                ->groupBy('edit_batch_id');
        }

        return view('livewire.designer.task-detail', [
            // Additive merge for display only — pending_bd_approval/bd_rejected are
            // deliberately kept out of DesignTaskStatusService::STATUSES (the real
            // state machine), same as the 'draft' status is.
            'statuses' => DesignTaskStatusService::STATUSES + DesignTask::HANDOVER_STAGE_LABELS + [
                'pending_bd_approval' => 'Awaiting BD Approval',
                'bd_rejected' => 'Rejected by BD',
            ] + DesignTask::INHOUSE_STATUS_LABELS,
            // An Operations correction is resubmitted through the Operation Rework form, never by a status move.
            'reworkRounds' => $this->task->isOperationRework()
                ? array_values(array_filter(app(\App\Services\Operations\OperationsReworkRecord::class)->rounds($this->task), fn ($r) => ! ($r['open'] && $this->task->awaitsOperationsRework() && $this->task->canBePreparedForPrintingBy(Auth::user()))))
                : [],
            'nextStatus' => ($this->swapInitiatorReadOnly || $this->selfDeclinedReadOnly || $this->splitRequesterReadOnly || $this->task->awaitsOperationsRework())
                ? null
                : app(DesignTaskStatusService::class)->nextDesignerStatus($this->task->status),
            'comments' => $comments,
            'generalComments' => $generalComments,
            'chatMentionables' => app(\App\Services\Operations\JobGroupChatService::class)->mentionables($this->task, Auth::user()),
            'clarificationComments' => $clarificationComments,
            'history' => $history = DesignTaskStatusHistory::query()
                ->with('changedBy:id,name,role')
                ->where('design_task_id', $this->task->id)
                ->latest()
                ->get(),
            'pipelineEvents' => app(DesignTaskPipelineService::class)->build($this->task, $history, $comments, $editHistory),
            'eodRecords' => $eodRecords,
            'progressTimeline' => app(DesignTaskReportingService::class)->progressTimeline($this->task),
            'eodCompletedTotal' => $eodCompletedTotal,
            'eodRemaining' => $eodRemaining,
            'progressPercentage' => $progressPercentage,
            'progressColorKey' => $progressColorKey,
            'reworkCount' => $reworkCount,
            'currentReworkHasUpload' => $currentReworkHasUpload,
            'currentReworkRequested' => $progressService->currentReworkRequested($this->task),
            'currentReworkCompleted' => $progressService->currentReworkCompleted($this->task),
            'currentReworkPending' => $progressService->currentReworkPending($this->task, $eodCompletedTotal),
            'latestReworkReview' => $latestReworkReview = DesignTaskBdReview::query()
                ->where('design_task_id', $this->task->id)
                ->where('action', 'rework')
                ->latest()
                ->first(),
            // BD's voice note for that rework, stored as an attachment of the rework comment.
            'latestReworkVoice' => $latestReworkReview
                ? DesignTaskCommentAttachment::query()
                    ->whereHas('comment', fn ($q) => $q->where('design_task_id', $this->task->id))
                    ->where('path', 'like', '%__rework-voice-'.$latestReworkReview->id.'\_\_%')
                    ->latest('id')
                    ->first()
                : null,
            'taskRating' => DesignTaskBdReview::query()
                ->with('submitter:id,name,role')
                ->where('design_task_id', $this->task->id)
                ->where('action', 'completed')
                ->latest()
                ->first(),
            'isCommentOnlySwap' => $this->isSwapShadowTask(),
            // Also picks up 'task', matching what swapRequests below needs — this
            // query used to be duplicated separately just to get that relation.
            'requests' => $requests = DesignTaskRequest::query()
                ->with($requestRelations)
                ->where('design_task_id', $this->task->id)
                ->latest()
                ->get(),
            'pendingRequestTypes' => $requests
                ->whereIn('overall_status', ['pending_approval', 'pending_designer_head', 'pending_admin'])
                ->pluck('request_type')
                ->unique()
                ->values()
                ->all(),
            'allowedRequestTypes' => ($this->swapInitiatorReadOnly || $this->selfDeclinedReadOnly || $this->splitRequesterReadOnly)
                ? []
                : app(DesignTaskRequestService::class)->allowedTypesForTask($this->task),
            'swapInitiatorReadOnly' => $this->swapInitiatorReadOnly,
            'selfDeclinedReadOnly' => $this->selfDeclinedReadOnly,
            'splitRequesterReadOnly' => $this->splitRequesterReadOnly,
            'showTaskUpdation' => $this->canViewTaskUpdation(),
            'splitRequests' => $splitRequests,
            'swapRequests' => $requests->where('request_type', 'swap')->values(),
            'statusChangeRequests' => $requests->where('request_type', 'status_change')->values(),
            'splitOriginTask' => $splitOriginTask,
            'requirementAttachmentGroups' => $requirementAttachmentGroups,
            'requirementAttachmentCount' => $requirementAttachmentCount,
            'commentAttachmentCount' => $commentAttachmentCount,
            'attachmentCount' => $requirementAttachmentCount + $commentAttachmentCount,
            'editHistory' => $editHistory,
            'audioFiles' => $audioFiles,
        ]);
    }

    private function shortPipelineTitle(string $title, ?string $source = null): string
    {
        $title = trim($title);
        $source = trim((string) $source);
        $lower = strtolower($title);

        if (str_contains($lower, 'swap request')) {
            if (str_contains($lower, 'reject') || str_contains($lower, 'declin')) {
                return 'Swap Request Declined';
            }
            if (str_contains($lower, 'approv')) {
                return 'Swap Request Approved';
            }

            return 'Swap Request Created';
        }

        if (str_contains($lower, 'split request')) {
            if (str_contains($lower, 'completed all creatives before')) {
                return 'Split Request Closed';
            }
            if (str_contains($lower, 'reject') || str_contains($lower, 'declin')) {
                return 'Split Request Declined';
            }
            if (str_contains($lower, 'approv')) {
                return 'Split Request Approved';
            }

            return 'Split Request Created';
        }

        if (str_contains($lower, 'decline request')) {
            if (str_contains($lower, 'reject') || str_contains($lower, 'declin')) {
                return 'Decline Request Declined';
            }
            if (str_contains($lower, 'approv')) {
                return 'Decline Request Approved';
            }

            return 'Decline Request Created';
        }

        if ($source === 'task_created' || str_starts_with($lower, 'task created')) {
            return 'Task Created';
        }

        if ($source === 'task_assigned' || str_starts_with($lower, 'task assigned')) {
            return 'Task Assigned';
        }

        if ($source === 'comment_added' || str_starts_with($lower, 'comment added')) {
            return 'Comment Added';
        }

        if (preg_match('/^(.+?)\s*(?:→|->)\s*(.+)$/u', $title, $matches)) {
            return 'Moved to '.trim($matches[2]);
        }

        $words = preg_split('/\s+/', $title) ?: [];

        return count($words) <= 9
            ? $title
            : implode(' ', array_slice($words, 0, 9)).'…';
    }

    private function buildPipelineEvents($history, $comments)
    {
        $events = collect();

        foreach ($history as $event) {
            $role = $event->changedBy?->role ?? 'default';

            $events->push([
                'type' => 'history',
                'title' => $this->shortPipelineTitle(
                    $event->note ?: trim(
                        ($event->from_status ? (DesignTaskStatusService::STATUSES[$event->from_status] ?? $event->from_status).' → ' : '')
                        .(DesignTaskStatusService::STATUSES[$event->to_status] ?? $event->to_status)
                    ),
                    $event->change_source
                ),
                'description' => 'By '.($event->changedBy?->name ?? 'System'),
                'role' => $role,
                'created_at' => $event->created_at,
            ]);
        }

        // Comments are part of the operational timeline. Including them here also
        // makes comments created before this enhancement visible in Pipeline History.
        foreach ($comments as $comment) {
            $role = $comment->user?->role ?? 'default';
            $statusLabel = DesignTaskStatusService::STATUSES[$comment->status_at_comment] ?? $comment->status_at_comment;
            $preview = Str::limit(trim((string) $comment->comment), 140);

            $events->push([
                'type' => 'comment',
                'title' => 'Comment Added',
                'description' => 'By '.($comment->user?->name ?? 'User').' · '.$statusLabel.($preview !== '' ? ' · “'.$preview.'”' : ''),
                'role' => $role,
                'created_at' => $comment->created_at,
            ]);
        }

        $hasCreatedEvent = $history->contains(fn ($event) => $event->change_source === 'task_created');
        $hasAssignedEvent = $history->contains(fn ($event) => $event->change_source === 'task_assigned');
        $assignerRole = $this->task->assigner?->role ?? 'bd';

        if (! $hasCreatedEvent) {
            $events->push([
                'type' => 'system',
                'title' => 'Task Created',
                'description' => 'Created by '.($this->task->assigner?->name ?? 'BD'),
                'role' => $assignerRole,
                'created_at' => $this->task->created_at,
            ]);
        }

        if (! $hasAssignedEvent && $this->task->designer_id) {
            $events->push([
                'type' => 'system',
                'title' => 'Task Assigned',
                'description' => 'Assigned by '.($this->task->assigner?->name ?? 'BD'),
                'role' => $assignerRole,
                'created_at' => $this->task->assigned_at ?: $this->task->created_at,
            ]);
        }

        return $events
            ->filter(fn (array $event) => $event['created_at'] !== null)
            ->sortByDesc(fn (array $event) => $event['created_at']->getTimestamp())
            ->values();
    }

    private function collectRequirementAttachments(array $requirements): array
    {
        $groups = [];

        foreach ($requirements as $key => $value) {
            // Client call recording gets its own dedicated "Audio Reference"
            // section (with a player) instead of the generic attachment list.
            if ($key === 'client_audio') {
                continue;
            }

            $files = [];
            $this->extractStoredFiles($value, $files);

            if ($files === []) {
                continue;
            }

            $groups[] = [
                'key' => (string) $key,
                'label' => Str::headline((string) $key),
                'files' => $files,
            ];
        }

        return $groups;
    }

    /**
     * The client phone-call recording reference, extracted separately so the
     * Task Overview can show it with a dedicated audio player + download.
     */
    private function collectAudioFiles(array $requirements): array
    {
        $files = [];
        $this->extractStoredFiles($requirements['client_audio'] ?? [], $files);

        return $files;
    }

    private function extractStoredFiles(mixed $value, array &$files): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->extractStoredFiles($item, $files);
            }

            return;
        }

        if (! is_string($value) || ! $this->looksLikeStoredFilePath($value)) {
            return;
        }

        $extension = strtolower(pathinfo($value, PATHINFO_EXTENSION));

        $files[] = [
            'path' => $value,
            'name' => basename($value),
            'extension' => $extension !== '' ? strtoupper($extension) : 'FILE',
            'url' => Storage::disk('spaces')->url($value),
        ];
    }

    private function looksLikeStoredFilePath(string $value): bool
    {
        $value = trim($value);

        if ($value === '' || filter_var($value, FILTER_VALIDATE_URL)) {
            return false;
        }

        if (! str_contains($value, '/')) {
            return false;
        }

        return pathinfo($value, PATHINFO_EXTENSION) !== '';
    }
}
