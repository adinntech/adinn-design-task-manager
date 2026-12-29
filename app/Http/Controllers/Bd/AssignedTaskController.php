<?php

namespace App\Http\Controllers\Bd;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\DesignTaskBdReview;
use App\Models\DesignTaskComment;
use App\Models\DesignTaskCommentAttachment;
use App\Models\DesignTaskEditHistory;
use App\Models\DesignTaskEodRecord;
use App\Models\DesignTaskRequest;
use App\Models\DesignTaskStatusHistory;
use App\Services\CommentReadStateService;
use App\Services\DesignTaskPipelineService;
use App\Services\DesignTaskProgressService;
use App\Services\DesignTaskReportingService;
use App\Services\DesignTaskStatusService;
use App\Services\CloudMultipartUploadService;
use App\Services\Operations\OperationsReworkRecord;
use App\Services\Operations\OperationsReworkService;
use App\Services\TaskNotificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AssignedTaskController extends Controller
{
    /** BD's optional rework voice note: 10 MB, the audio formats browsers record or phones save. */
    public const REWORK_VOICE_MAX_KB = 10240;

    public const REWORK_VOICE_MIMES = 'webm,weba,ogg,oga,opus,mp3,mpga,m4a,mp4,aac,wav';

    public function index(Request $request): View
    {
        abort_unless($request->user()?->role === 'bd', 403);

        return view('bd.tasks.index');
    }

    public function show(Request $request, DesignTask $task): View
    {
        abort_unless(
            $request->user()?->role === 'bd'
            && (int) $task->assigned_by === (int) $request->user()->id,
            403
        );

        $task->load(['designer:id,name,email,role,experienced_verticals,skills', 'assigner:id,name,email,role']);

        $readState = app(CommentReadStateService::class);
        $commentUnreadCount = $readState->unreadCountFor($request->user(), $task);
        $readState->markReadFor($request->user(), $task);

        $comments = DesignTaskComment::query()
            ->with(['user:id,name,role', 'attachments'])
            ->where('design_task_id', $task->id)
            ->latest()
            ->get();

        $clarificationComments = $comments
            ->where('context', 'clarification')
            ->sortBy('created_at')
            ->values();

        $generalComments = $comments
            ->reject(fn ($c) => $c->context === 'clarification')
            ->values();

        $history = DesignTaskStatusHistory::query()
            ->with('changedBy:id,name,role')
            ->where('design_task_id', $task->id)
            ->latest()
            ->get();

        $requestRelations = [
            'requester:id,name,role',
            'targetDesigner:id,name',
            'approvedDesigner:id,name',
            'designerHeadActor:id,name,role',
            'adminActor:id,name,role',
        ];

        // Split/swap/decline/status_change were previously 4 separate queries
        // (each re-loading the same 5 relations) — fetched together here since
        // they all read the same table, then split back into the same 4
        // collections in PHP. ->latest() ordering survives Collection::where()
        // filtering (it preserves relative order), so each subset is ordered
        // identically to before.
        $splitOriginRequestId = data_get($task->requirements, '_split_request_id');
        $swapOriginRequestId = data_get($task->requirements, '_swap_request_id');

        $allRequests = DesignTaskRequest::query()
            ->with($requestRelations)
            ->whereIn('request_type', ['split', 'swap', 'decline', 'status_change'])
            ->where(function ($query) use ($task, $splitOriginRequestId, $swapOriginRequestId) {
                $query->where('design_task_id', $task->id);

                if ($splitOriginRequestId) {
                    $query->orWhere('id', $splitOriginRequestId);
                }

                if ($swapOriginRequestId) {
                    $query->orWhere('id', $swapOriginRequestId);
                }
            })
            ->latest()
            ->get();

        $splitRequests = $allRequests->where('request_type', 'split')->values();
        $swapRequests = $allRequests->where('request_type', 'swap')->values();
        $declineRequests = $allRequests->where('request_type', 'decline')->values();
        $statusChangeRequests = $allRequests->where('request_type', 'status_change')->values();

        $eodRecords = DesignTaskEodRecord::query()
            ->with('designer:id,name,role')
            ->where('design_task_id', $task->id)
            ->latest('submitted_at')
            ->get();

        $progressService = app(DesignTaskProgressService::class);
        $eodCompletedTotal = $progressService->completed($task);
        $eodRemaining = $progressService->remaining($task, $eodCompletedTotal);
        $progressPercentage = $progressService->percentage($task, $eodCompletedTotal);
        $progressColorKey = $progressService->colorKey($progressPercentage);
        $reworkCount = $progressService->reworkCount($task);

        $editHistory = collect();
        if (Schema::hasTable('design_task_edit_histories')) {
            $editHistory = DesignTaskEditHistory::query()
                ->with('editor:id,name,role')
                ->where('design_task_id', $task->id)
                ->latest('created_at')
                ->get()
                ->groupBy('edit_batch_id');
        }

        $requirementAttachmentGroups = $this->collectRequirementAttachments($task->requirements ?? []);
        $requirementAttachmentCount = collect($requirementAttachmentGroups)
            ->sum(fn (array $group) => count($group['files']));
        $commentAttachmentCount = $comments->sum(fn ($comment) => $comment->attachments->count());
        $audioFiles = $this->collectAudioFiles($task->requirements ?? []);

        $pipelineEvents = app(DesignTaskPipelineService::class)->build(
            $task,
            $history,
            $comments,
            $editHistory
        );

        $bdReviews = DesignTaskBdReview::query()
            ->with('submitter:id,name,role')
            ->where('design_task_id', $task->id)
            ->latest()
            ->get();

        $taskRating = $bdReviews
            ->first(fn (DesignTaskBdReview $review) => $review->action === 'completed');

        return view('bd.tasks.show', [
            'task' => $task,
            // Additive merge for display only — pending_bd_approval/bd_rejected are
            // deliberately kept out of DesignTaskStatusService::STATUSES itself.
            'statuses' => DesignTaskStatusService::STATUSES + DesignTask::HANDOVER_STAGE_LABELS + [
                'pending_bd_approval' => 'Waiting for Confirmation',
                'bd_rejected' => 'Rejected by BD',
            ] + DesignTask::INHOUSE_STATUS_LABELS,
            'comments' => $comments,
            'generalComments' => $generalComments,
            'clarificationComments' => $clarificationComments,
            'pipelineEvents' => $pipelineEvents,
            'splitRequests' => $splitRequests,
            'swapRequests' => $swapRequests,
            'declineRequests' => $declineRequests,
            'statusChangeRequests' => $statusChangeRequests,
            'eodRecords' => $eodRecords,
            'progressTimeline' => app(DesignTaskReportingService::class)->progressTimeline($task),
            'eodCompletedTotal' => $eodCompletedTotal,
            'eodRemaining' => $eodRemaining,
            'progressPercentage' => $progressPercentage,
            'progressColorKey' => $progressColorKey,
            'reworkCount' => $reworkCount,
            'editHistory' => $editHistory,
            'requirementAttachmentGroups' => $requirementAttachmentGroups,
            'requirementAttachmentCount' => $requirementAttachmentCount,
            'commentAttachmentCount' => $commentAttachmentCount,
            'attachmentCount' => $requirementAttachmentCount + $commentAttachmentCount,
            'bdReviews' => $bdReviews,
            'taskRating' => $taskRating,
            'audioFiles' => $audioFiles,
            'commentUnreadCount' => $commentUnreadCount,
            'chatMentionables' => app(\App\Services\Operations\JobGroupChatService::class)->mentionables($task, $request->user()),
            'reworkRounds' => $task->isOperationRework() ? app(OperationsReworkRecord::class)->rounds($task) : [],
        ]);
    }

    public function submitRework(Request $request, DesignTask $task): RedirectResponse
    {
        $this->authorizeBdTask($request, $task);

        $data = $request->validate([
            'number_of_creatives' => ['required', 'integer', 'min:1', 'max:'.$task->total_creatives],
            // A voice note may stand in for the typed comments, so the comment is required only without one.
            'comment' => ['required_without:voice_note', 'nullable', 'string', 'max:10000'],
            'attachment' => ['nullable', 'file', 'mimes:zip', 'max:'.(6 * 1024 * 1024)], // 6 GB
            'voice_note' => ['nullable', 'file', 'max:'.self::REWORK_VOICE_MAX_KB, 'mimes:'.self::REWORK_VOICE_MIMES],
        ], [
            'number_of_creatives.required' => 'Enter the number of creatives requiring rework.',
            'number_of_creatives.max' => 'Rework creatives cannot exceed the total number of creatives.',
            'comment.required_without' => 'Enter the rework comments or record a voice note.',
            'attachment.mimes' => 'Rework attachment accepts ZIP files only.',
            'voice_note.mimes' => 'The voice note must be an audio file (MP3, M4A, WAV, OGG or WEBM).',
            'voice_note.max' => 'The voice note may not be larger than 10 MB.',
        ]);

        $data['comment'] = trim((string) ($data['comment'] ?? '')) !== '' ? trim((string) $data['comment']) : 'Voice note attached.';

        DB::transaction(function () use ($request, $task, $data) {
            $lockedTask = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if ($lockedTask->status !== 'waiting_confirmation') {
                throw ValidationException::withMessages(['status' => 'Rework can be requested only while the task is Waiting for Confirmation.']);
            }

            if ((int) $data['number_of_creatives'] > (int) $lockedTask->total_creatives) {
                throw ValidationException::withMessages([
                    'number_of_creatives' => 'Rework creatives cannot exceed the current total number of creatives.',
                ]);
            }

            $review = DesignTaskBdReview::create([
                'design_task_id' => $lockedTask->id,
                'submitted_by' => $request->user()->id,
                'action' => 'rework',
                'number_of_creatives' => (int) $data['number_of_creatives'],
                'comment' => trim($data['comment']),
            ]);

            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');

                $root = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/');
                $directory = implode('/', [
                    $root,
                    now()->format('Y'),
                    $lockedTask->vertical,
                    $lockedTask->task_id.'_'.Str::slug($lockedTask->task_name),
                    Str::slug($lockedTask->task_nature),
                    'rework-request',
                    'review-'.$review->id,
                ]);

                $fileName = $lockedTask->task_id.'__rework-request-'.$review->id.'__'.now()->format('Ymd-His-v').'.zip';
                $path = $file->storePubliclyAs($directory, $fileName, 'spaces');

                $review->update([
                    'attachment_disk' => 'spaces',
                    'attachment_path' => $path,
                    'attachment_original_name' => $file->getClientOriginalName(),
                    'attachment_size' => $file->getSize(),
                ]);
            }

            $reworkComment = DesignTaskComment::create([
                'design_task_id' => $lockedTask->id,
                'user_id' => $request->user()->id,
                'status_at_comment' => $lockedTask->status,
                'comment' => 'Rework requested for '.(int) $data['number_of_creatives'].' creative(s).'."\n".trim($data['comment']),
            ]);

            // BD's voice note travels with the rework comment as an attachment (no extra table): the
            // "__rework-voice-{review id}__" file name lets the Designer's rework panel find it again.
            if ($request->hasFile('voice_note')) {
                $voice = $request->file('voice_note');
                $extension = strtolower($voice->guessExtension() ?: $voice->getClientOriginalExtension() ?: 'webm');
                $directory = implode('/', [
                    trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/'),
                    now()->format('Y'),
                    $lockedTask->vertical,
                    $lockedTask->task_id.'_'.Str::slug($lockedTask->task_name),
                    Str::slug($lockedTask->task_nature),
                    'rework-request',
                    'review-'.$review->id,
                ]);
                $fileName = $lockedTask->task_id.'__rework-voice-'.$review->id.'__'.now()->format('Ymd-His-v').'.'.$extension;
                $path = $voice->storePubliclyAs($directory, $fileName, 'spaces');

                DesignTaskCommentAttachment::create([
                    'design_task_comment_id' => $reworkComment->id,
                    'disk' => 'spaces',
                    'path' => $path,
                    'original_name' => 'Rework voice note.'.$extension,
                    'mime_type' => $voice->getMimeType() ?: 'audio/'.$extension,
                    'size' => $voice->getSize(),
                ]);
            }

            $fromStatus = $lockedTask->status;
            $lockedTask->update(['status' => 'rework']);

            DesignTaskStatusHistory::create([
                'design_task_id' => $lockedTask->id,
                'from_status' => $fromStatus,
                'to_status' => 'rework',
                'changed_by' => $request->user()->id,
                'change_source' => 'bd_rework',
                'note' => 'BD requested rework for '.(int) $data['number_of_creatives'].' creative(s).',
            ]);
        });

        $reworkCount = app(DesignTaskProgressService::class)->reworkCount($task->fresh());
        app(TaskNotificationService::class)->reworkRequested(
            $task->fresh(),
            $reworkCount,
            (int) $data['number_of_creatives'],
            trim($data['comment']),
            $request->user()
        );

        return redirect()
            ->route('bd.tasks.show', ['task' => $task, 'tab' => 'eod'])
            ->with('success', 'Task moved to Rework.');
    }

    /** Operation Rework Review: BD verified the corrected work, so the ticket goes to Prepare Printing File. */
    public function verifyOperationRework(Request $request, DesignTask $task, OperationsReworkService $rework): RedirectResponse
    {
        $this->authorizeBdTask($request, $task);
        $rework->moveToPreparePrintingFile($task, $request->user());

        return redirect()
            ->route('bd.tasks.show', ['task' => $task, 'tab' => 'operation-rework'])
            ->with('success', $task->task_id.' moved to Prepare Printing File.');
    }

    /** Operation Rework Review: the correction is not right yet, so it returns to the Designer with the reason. */
    public function returnOperationRework(Request $request, DesignTask $task, OperationsReworkService $rework): RedirectResponse
    {
        $this->authorizeBdTask($request, $task);
        $data = $request->validate(['return_reason' => ['required', 'string', 'max:1000']], ['return_reason.required' => 'Tell the Designer what is still wrong.']);
        $rework->sendBackToDesigner($task, $request->user(), $data['return_reason']);

        return redirect()
            ->route('bd.tasks.show', ['task' => $task, 'tab' => 'operation-rework'])
            ->with('success', $task->task_id.' sent back to the Designer.');
    }

    public function completeWithRating(Request $request, DesignTask $task): RedirectResponse
    {
        $this->authorizeBdTask($request, $task);

        $halfStarRule = function (string $attribute, mixed $value, \Closure $fail): void {
            $number = (float) $value;
            if ($number < 0.5 || $number > 5 || abs(($number * 2) - round($number * 2)) > 0.0001) {
                $fail('Each rating must be between 0.5 and 5 stars in 0.5-star increments.');
            }
        };

        $missingRatingMessage = 'Please provide a star rating before completing this task.';

        $data = $request->validate([
            'designer_attitude' => ['required', 'numeric', $halfStarRule],
            'design_satisfaction' => ['required', 'numeric', $halfStarRule],
            'rework_iteration' => ['required', 'numeric', $halfStarRule],
            'meeting_deadline' => ['required', 'numeric', $halfStarRule],
            'client_satisfaction' => ['required', 'numeric', $halfStarRule],
            'rating_comment' => ['nullable', 'string', 'max:10000'],
            'completion_type' => ['required', 'in:completed,operations,prepare_printing_file'],
        ], [
            'designer_attitude.required' => $missingRatingMessage,
            'design_satisfaction.required' => $missingRatingMessage,
            'rework_iteration.required' => $missingRatingMessage,
            'meeting_deadline.required' => $missingRatingMessage,
            'client_satisfaction.required' => $missingRatingMessage,
            'completion_type.required' => 'Choose Move to Completed or Move to Prepare Printing File.',
        ]);

        // BD never hands over to Operations directly: both values enter Prepare Printing File
        // ('operations' is still accepted so a page or client from before this change keeps working).
        $toPrintingFile = in_array($data['completion_type'], ['operations', 'prepare_printing_file'], true);
        $targetStatus = $toPrintingFile ? DesignTask::STATUS_PREPARE_PRINTING_FILE : 'completed';

        // Snap the average to the nearest 0.5 so the stored overall rating is always
        // a valid half-star value (0.5, 1, 1.5 ... 5) — averaging five independently
        // valid half-star numbers can otherwise land on 4.7, 4.4, etc.
        $overall = DesignTaskBdReview::roundToHalfStar((
            (float) $data['designer_attitude']
            + (float) $data['design_satisfaction']
            + (float) $data['rework_iteration']
            + (float) $data['meeting_deadline']
            + (float) $data['client_satisfaction']
        ) / 5);

        if ($overall < 3 && trim((string) ($data['rating_comment'] ?? '')) === '') {
            return back()
                ->withErrors(['rating_comment' => 'Comments are mandatory when the overall rating is below 3 stars.'])
                ->withInput();
        }

        DB::transaction(function () use ($request, $task, $data, $overall, $targetStatus, $toPrintingFile) {
            $lockedTask = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if ($lockedTask->status !== 'waiting_confirmation') {
                throw ValidationException::withMessages(['status' => 'A task can be completed only from Waiting for Confirmation.']);
            }

            $progress = app(DesignTaskProgressService::class)->percentage($lockedTask);
            if ($progress < 100) {
                throw ValidationException::withMessages(['status' => 'The task cannot be completed until creative progress reaches 100%.']);
            }

            if (DesignTaskBdReview::query()->where('design_task_id', $lockedTask->id)->where('action', 'completed')->exists()) {
                throw ValidationException::withMessages(['status' => 'A completion rating has already been submitted for this task.']);
            }

            DesignTaskBdReview::create([
                'design_task_id' => $lockedTask->id,
                'submitted_by' => $request->user()->id,
                'action' => 'completed',
                'number_of_creatives' => (int) $lockedTask->total_creatives,
                'comment' => trim((string) ($data['rating_comment'] ?? '')) ?: null,
                'designer_attitude' => $data['designer_attitude'],
                'design_satisfaction' => $data['design_satisfaction'],
                'rework_iteration' => $data['rework_iteration'],
                'meeting_deadline' => $data['meeting_deadline'],
                'client_satisfaction' => $data['client_satisfaction'],
                'overall_rating' => $overall,
            ]);

            $fromStatus = $lockedTask->status;
            $lockedTask->update(['status' => $targetStatus]);

            DesignTaskStatusHistory::create([
                'design_task_id' => $lockedTask->id,
                'from_status' => $fromStatus,
                'to_status' => $targetStatus,
                'changed_by' => $request->user()->id,
                'change_source' => $toPrintingFile ? 'bd_move_to_prepare_printing_file' : 'bd_completion_rating',
                'note' => $toPrintingFile
                    ? 'Task moved to Prepare Printing File by BD with an overall rating of '.number_format($overall, 2).' / 5.'
                    : 'Task completed by BD with an overall rating of '.number_format($overall, 2).' / 5.',
            ]);
        });

        if ($toPrintingFile) {
            app(TaskNotificationService::class)->movedToPreparePrintingFile($task->fresh(), $request->user());

            return redirect()
                ->route('bd.tasks.show', ['task' => $task, 'tab' => 'eod'])
                ->with('success', $task->task_id.' moved to Prepare Printing File.');
        }

        $review = DesignTaskBdReview::query()
            ->with('submitter:id,name,role')
            ->where('design_task_id', $task->id)
            ->where('action', 'completed')
            ->latest()
            ->first();

        if ($review) {
            app(TaskNotificationService::class)->taskRated($task->fresh(), $review);
        }

        return redirect()
            ->route('bd.tasks.show', ['task' => $task, 'tab' => 'ratings'])
            ->with('success', 'Task completed and rating submitted successfully.');
    }

    private function authorizeBdTask(Request $request, DesignTask $task): void
    {
        abort_unless(
            $request->user()?->role === 'bd'
            && (int) $task->assigned_by === (int) $request->user()->id,
            403
        );
    }

    public function addComment(Request $request, DesignTask $task): RedirectResponse
    {
        abort_unless(
            $request->user()?->role === 'bd'
            && (int) $task->assigned_by === (int) $request->user()->id,
            403
        );

        $isClarificationReply = $request->input('redirect_tab') === 'overview';

        abort_if($isClarificationReply && $task->status === 'completed', 403, 'Clarification is read-only once the task is completed.');

        $data = $request->validate([
            'comment' => ['required', 'string', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:102400'],
            'upload_ids' => ['nullable', 'string', 'max:200'],
            'mentions' => ['nullable', 'array', 'max:50'], // @tags of the job chat (JobGroupChatService)
            'mentions.*' => ['string', 'max:40'],
        ]);

        // Task-chat files arrive as finished direct-to-Spaces uploads (ids), not as form files.
        $chatUploads = app(CloudMultipartUploadService::class)->resolveCommentUploads($request->user(), $task, $data['upload_ids'] ?? null);
        $jobChat = app(\App\Services\Operations\JobGroupChatService::class);
        $recipients = $isClarificationReply ? null : $jobChat->resolveMentions($request->user(), $task, $data['mentions'] ?? []);

        $newComment = DB::transaction(function () use ($request, $task, $data, $isClarificationReply, $chatUploads, $recipients) {
            $newComment = DesignTaskComment::create([
                'design_task_id' => $task->id,
                'user_id' => $request->user()->id,
                'status_at_comment' => $isClarificationReply ? 'need_clarification' : $task->status,
                'context' => $isClarificationReply ? 'clarification' : 'comment',
                'comment' => trim($data['comment']),
            ] + \App\Services\Operations\JobGroupChatService::recipientsColumn($recipients)); // only tagged messages write the column

            foreach ($request->file('attachments', []) as $index => $file) {
                $originalBase = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                $extension = strtolower($file->getClientOriginalExtension());
                $safeBase = $originalBase !== '' ? $originalBase : 'attachment';

                $fileName = sprintf(
                    '%s__comment-%05d__%s__%s__%02d.%s',
                    $task->task_id,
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
                    $task->vertical,
                    $task->task_id.'_'.Str::slug($task->task_name),
                    Str::slug($task->task_nature),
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

            if ($chatUploads !== []) {
                app(CloudMultipartUploadService::class)->attachToComment($newComment, $task, $chatUploads);
            }

            return $newComment;
        });

        app(TaskNotificationService::class)->commentAdded($task->fresh(), $request->user(), trim($data['comment']), $isClarificationReply);
        $jobChat->notifyMentions($newComment, $task, $request->user(), $recipients); // the selected recipients only

        $redirectTab = in_array($request->input('redirect_tab'), ['overview', 'comments'], true)
            ? $request->input('redirect_tab')
            : 'comments';

        return redirect()
            ->route('bd.tasks.show', ['task' => $task, 'tab' => $redirectTab])
            ->with('success', 'Comment added successfully.');
    }

    private function statusTitle(?string $from, ?string $to): string
    {
        $statuses = DesignTaskStatusService::STATUSES;

        return $from
            ? 'Moved to '.($statuses[$to] ?? Str::headline((string) $to))
            : ($statuses[$to] ?? Str::headline((string) $to));
    }

    private function collectRequirementAttachments(array $requirements): array
    {
        $groups = [];
        foreach ($requirements as $key => $value) {
            // Client call recording gets its own dedicated "Audio Reference"
            // section (with a player) instead of the generic attachment list.
            if (str_starts_with((string) $key, '_') || $key === 'client_audio') {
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

        $files[] = [
            'path' => $value,
            'name' => basename($value),
            'extension' => strtoupper(pathinfo($value, PATHINFO_EXTENSION) ?: 'FILE'),
            'url' => Storage::disk('spaces')->url($value),
        ];
    }

    private function looksLikeStoredFilePath(string $value): bool
    {
        $value = trim($value);

        return $value !== ''
            && ! filter_var($value, FILTER_VALIDATE_URL)
            && str_contains($value, '/')
            && pathinfo($value, PATHINFO_EXTENSION) !== '';
    }
}
