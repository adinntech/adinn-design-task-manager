<?php

namespace App\Services\Operations;

use App\Events\Operations\SubmissionVerified;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsActivityLog;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsDeadlineHistory;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Services\TaskNotificationService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Operations\OperationsTaskWriter;

/**
 * Job Review (Overview / History with the six-stage review workspace). Every write re-checks, under
 * a row lock on the Print Job, that the user is an Operations Executive of its vertical and that the
 * review is in the right state, so double clicks, two tabs and forged Livewire calls cannot create
 * duplicates or skip a step.
 *
 * Start Review opens the six-stage review. A job whose items are all ticked is approved
 * (operations_status 'approved', listed under Approved Jobs): the Production Method is chosen at that
 * point with its details (In-house: Flex Ready Deadline; Outsource: the Outsource Printing Details), or
 * confirmed again when it was already set; any crossed item sends one grouped correction to the Designer.
 */
class SubmissionReviewService
{
    public const ISSUE_MAX = 1000;

    public const REMARKS_MAX = 2000;

    /** Voice remarks: private disk, streamed only through the Operations voice route. */
    public const VOICE_DISK = 'local';

    public const VOICE_MAX_KB = 10240;

    public const VOICE_MIMES = 'webm,weba,ogg,oga,opus,mp3,mpga,m4a,mp4,aac,wav';

    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly OperationsActivityLogger $activity,
        private readonly TaskNotificationService $notifications,
        private readonly OutsourceDetailsService $outsource,
    ) {}

    public function currentCycle(DesignTask $task): ?OperationsReviewCycle
    {
        return OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();
    }

    /** Start Review is offered: a new submission/resubmission, nothing in review yet. */
    public function canStart(DesignTask $task, ?OperationsReviewCycle $cycle): bool
    {
        if ($task->status !== 'completed' || $task->operationsStage() === 'hold') {
            return false;
        }

        return $cycle === null
            ? in_array($task->operationsStage(), ['received', 'under_review'], true)
            : $cycle->status === OperationsReviewCycle::STATUS_PENDING;
    }

    // ---------------------------------------------------------------- Start Review

    /**
     * Saves the Production Method the first time with its details (In-house: the Flex Ready Deadline,
     * one date-and-time value; Outsource: the Outsource Printing Details and their files), then opens
     * the review cycle. A rework cycle starts with every item that passed last time (locked); only the
     * items marked ✗ are checked again. Calling it again while the cycle is open returns the same cycle.
     *
     * @param  array<string, mixed>  $outsource  outsource_reason, media_type, square_feet, zoho_url, vendor_name
     * @param  array<string, mixed>  $outsourceFiles  zoho_po_document, vendor_attachments, printing_file
     */
    public function startReview(DesignTask $task, User $user, ?string $method, ?string $deadline, array $outsource = [], array $outsourceFiles = []): OperationsReviewCycle
    {
        $this->authorize($user, $task);

        // The Production Method is normally chosen at final approval; a caller may still send it here.
        $setup = $task->printing_method === null && filled($method) ? $this->validateSetup($method, $deadline) : null;
        $details = null;
        $stored = ['files' => [], 'paths' => []];

        if ($setup !== null && $setup['method'] === 'outsource') {
            $details = $this->outsource->validateDetails($outsource, $outsourceFiles, $this->outsource->forTask($task), $task);
            $stored = $this->outsource->storeDetailFiles($task, $outsourceFiles);
        }

        try {
            $cycle = $this->openReview($task, $user, $setup, $details, $stored['files']);
        } catch (\Throwable $e) {
            $this->outsource->discard($stored['paths']);

            throw $e;
        }

        return $cycle->fresh();
    }

    private function openReview(DesignTask $task, User $user, ?array $setup, ?array $details, array $files): OperationsReviewCycle
    {
        return DB::transaction(function () use ($task, $user, $setup, $details, $files) {
            $locked = $this->lockTask($task, $user);
            $cycle = OperationsReviewCycle::query()->where('design_task_id', $locked->id)->orderByDesc('cycle_no')->lockForUpdate()->first();

            if ($cycle && $cycle->status === OperationsReviewCycle::STATUS_IN_REVIEW) {
                return $cycle;
            }

            if (! $this->canStart($locked, $cycle)) {
                throw ValidationException::withMessages(['review' => 'This job cannot be reviewed at its current stage.']);
            }

            if ($locked->printing_method !== null) {
                $setup = null; // a second tab saved it meanwhile
            } elseif ($setup !== null) {
                OperationsTaskWriter::update($locked, [
                    'printing_method' => $setup['method'],
                    'printing_method_set_by' => $user->id,
                    'printing_method_set_at' => now(),
                    'flex_ready_deadline_initial_at' => $setup['deadline'],
                    'flex_ready_deadline_at' => $setup['deadline'],
                ]);

                if ($setup['deadline'] !== null) {
                    OperationsDeadlineHistory::query()->create([
                        'design_task_id' => $locked->id,
                        'kind' => 'initial',
                        'deadline_at' => $setup['deadline'],
                        'changed_by' => $user->id,
                    ]);
                }
            }

            $isNew = $cycle === null;
            $from = $locked->operationsStage();
            $cycle ??= OperationsReviewCycle::query()->create([
                'design_task_id' => $locked->id,
                'cycle_no' => 1,
                'rework_no' => (int) $locked->operations_rework_count,
            ]);

            if (! $isNew && $cycle->cycle_no > 1) {
                $this->carryOverPassedStages($locked, $cycle, $user);
            }

            $cycle->update([
                'status' => OperationsReviewCycle::STATUS_IN_REVIEW,
                'printing_method' => $locked->printing_method,
                'started_by' => $user->id,
                'started_at' => now(),
            ]);

            if ($setup !== null) {
                $this->activity->log($locked, 'setup', 'printing_method_selected', 'Production Method selected: '.DesignTask::PRINTING_METHODS[$setup['method']].'.', $user, $cycle);
                if ($setup['deadline'] !== null) {
                    $this->activity->log($locked, 'setup', 'initial_deadline_recorded', 'Flex Ready Deadline entered: '.$setup['deadline']->format('d-M-Y g:i A').' (the printing file must be ready for collection by the Operations Team).', $user, $cycle);
                }
                if ($details !== null) {
                    $this->outsource->writeDetails($locked, $user, $cycle, $details, $files, false);
                }
            }

            OperationsTaskWriter::update($locked, ['operations_status' => 'under_review']);
            $this->activity->log($locked, 'review', 'review_started', ($isNew || $cycle->rework_no === 0 ? 'Review started' : 'Review of Rework '.$cycle->rework_no.' started').'. Status: Yet to Review.', $user, $cycle, ['from' => $from, 'to' => 'under_review']);

            return $cycle;
        });
    }

    /** @return array{method: string, deadline: ?Carbon} */
    private function validateSetup(?string $method, ?string $deadline): array
    {
        validator(['printingMethod' => $method], [
            'printingMethod' => ['required', 'string', Rule::in(array_keys(DesignTask::PRINTING_METHODS))],
        ], [
            'printingMethod.required' => 'Select the Production Method.',
            'printingMethod.in' => 'Select In-house or Outsource.',
        ])->validate();

        // The Flex Ready Deadline is asked for both methods: In-house and Outsource.
        return ['method' => $method, 'deadline' => $this->futureDeadline($deadline)];
    }

    /** Rework Deadline (Y-m-dTH:i from a datetime-local field): required at Return to Correction and in the future. */
    private function reworkDeadline(string $value): Carbon
    {
        $value = trim($value);
        $deadline = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d\TH:i', $value) : false;

        if ($value === '') {
            throw ValidationException::withMessages(['reworkDeadline' => 'Select the Rework Deadline date and time.']);
        }
        if (! $deadline) {
            throw ValidationException::withMessages(['reworkDeadline' => 'Enter a valid Rework Deadline date and time.']);
        }
        if ($deadline->lte(now())) {
            throw ValidationException::withMessages(['reworkDeadline' => 'The Rework Deadline must be in the future.']);
        }

        return $deadline->second(0);
    }

    /** One date-and-time value (Y-m-dTH:i, as sent by a datetime-local field) that must lie in the future. */
    private function futureDeadline(?string $value): Carbon
    {
        $value = trim((string) $value);

        if ($value === '') {
            throw ValidationException::withMessages(['flexDeadline' => 'Select the Printing File Deadline date and time.']);
        }

        $deadline = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) ? Carbon::createFromFormat('Y-m-d\TH:i', $value) : false;

        if (! $deadline) {
            throw ValidationException::withMessages(['flexDeadline' => 'Enter a valid Printing File Deadline date and time.']);
        }

        // Today may be chosen (a time still ahead); a past date never, even when typed in by hand.
        if ($deadline->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['flexDeadline' => 'The Printing File Deadline cannot be a past date. Select today or a later date.']);
        }
        if ($deadline->lte(now())) {
            throw ValidationException::withMessages(['flexDeadline' => 'The Printing File Deadline must be in the future.']);
        }

        return $deadline->seconds(0);
    }

    /**
     * A rework cycle keeps every item that passed in the previous cycle: a stage that fully passed is
     * kept as completed, and in a stage with ✗ items only those items are left to check again. The
     * kept items are locked (see carriedItems), so after a rework only the items marked ✗ are verified.
     */
    private function carryOverPassedStages(DesignTask $task, OperationsReviewCycle $cycle, User $user): void
    {
        $previous = $this->reworkSource($cycle);

        // Only a rework keeps the passed items; a cycle reopened after a verified one is reviewed in full.
        if ($previous === null) {
            return;
        }

        foreach ($this->stages($previous) as $key => $stage) {
            if (! ReviewChecklist::hasStage($key) || OperationsReviewStage::query()->where('review_cycle_id', $cycle->id)->where('stage_key', $key)->exists()) {
                continue;
            }
            $passed = $stage->items->filter(fn (OperationsReviewItem $i) => $i->result === OperationsReviewItem::PASSED);
            $whole = $stage->result === OperationsReviewStage::RESULT_VERIFIED;
            if (! $whole && $passed->isEmpty()) {
                continue;
            }

            $copy = OperationsReviewStage::query()->create($whole
                ? ['review_cycle_id' => $cycle->id, 'stage_key' => $key, 'result' => $stage->result, 'remarks' => $stage->remarks, 'reviewed_by' => $stage->reviewed_by, 'saved_at' => $stage->saved_at]
                : ['review_cycle_id' => $cycle->id, 'stage_key' => $key, 'result' => OperationsReviewStage::RESULT_INCOMPLETE]);

            foreach ($passed as $item) {
                OperationsReviewItem::query()->create([
                    'review_stage_id' => $copy->id, 'item_key' => $item->item_key, 'result' => $item->result,
                    'reviewed_by' => $item->reviewed_by, 'reviewed_at' => $item->reviewed_at,
                ]);
            }
        }

        $this->activity->log($task, 'review', 'stages_carried_over', 'Items verified in the previous round were kept; only the items marked ✗ are checked again.', $user, $cycle);
    }

    /** The previous cycle when $cycle is a rework of it (the Designer resubmitted after its correction request). */
    private function reworkSource(OperationsReviewCycle $cycle): ?OperationsReviewCycle
    {
        if ($cycle->cycle_no < 2) {
            return null;
        }
        $previous = OperationsReviewCycle::query()->where('design_task_id', $cycle->design_task_id)->where('cycle_no', $cycle->cycle_no - 1)->first();

        return $previous?->status === OperationsReviewCycle::STATUS_CORRECTION_REQUESTED ? $previous : null;
    }

    /**
     * Items that passed in the previous round of a rework: stage key => item keys. They stay ✓ and
     * cannot be changed; only the other items (the ones marked ✗ last time) are checked again.
     *
     * @return array<string, array<int, string>>
     */
    public function carriedItems(?OperationsReviewCycle $cycle): array
    {
        $previous = $cycle ? $this->reworkSource($cycle) : null;
        if ($previous === null) {
            return [];
        }

        return $this->stages($previous)
            ->map(fn (OperationsReviewStage $s) => $s->items->where('result', OperationsReviewItem::PASSED)->pluck('item_key')->values()->all())
            ->filter()
            ->all();
    }

    private function assertNotCarried(OperationsReviewCycle $cycle, string $stage, array $statuses): void
    {
        $carried = $this->carriedItems($cycle)[$stage] ?? [];
        foreach ($carried as $item) {
            if (array_key_exists($item, $statuses) && $statuses[$item] !== 'passed') {
                throw ValidationException::withMessages(['item' => rtrim(ReviewChecklist::items($stage)[$item] ?? $item, '.').' was verified in the previous round and cannot be changed. Only the items marked ✗ last time are checked again.']);
            }
        }
    }

    // ---------------------------------------------------------------- Stages

    /**
     * Updates one checklist item of the open cycle (a draft: saved at once, so a refresh or another
     * device shows it). $status is passed (tick), failed (cross) or not_checked (clears the mark; the
     * web page never sends it). A crossed item adds its own reason to the stage's selected reasons;
     * ticking it removes that reason. The stage becomes "incomplete" until it is completed again.
     */
    public function setItemStatus(DesignTask $task, User $user, string $stage, string $item, string $status): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertItem($stage, $item);

        if (! array_key_exists($status, OperationsReviewItem::STATUS_TO_RESULT)) {
            throw ValidationException::withMessages(['status' => 'The status must be Passed, Failed or Not checked.']);
        }

        return DB::transaction(function () use ($task, $user, $stage, $item, $status) {
            $locked = $this->lockTask($task, $user);
            $cycle = $this->openCycle($locked);
            $this->assertNotCarried($cycle, $stage, [$item => $status]);
            $row = $this->stageRow($cycle, $stage);
            $result = OperationsReviewItem::STATUS_TO_RESULT[$status];
            $reason = $status === 'failed' ? ReviewChecklist::reasonFor($stage, $item) : null;
            $current = $row->items()->where('item_key', $item)->first();

            if ($current?->result === $result && ($current->reason_key ?? null) === $reason) {
                return $row->fresh('items');
            }

            OperationsReviewItem::query()->updateOrCreate(['review_stage_id' => $row->id, 'item_key' => $item], [
                'result' => $result,
                'reason_key' => $reason,
                'issue' => $reason ? ReviewChecklist::reasonLabel($stage, $reason) : null,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            // Any change re-opens a completed stage: it has to be completed (validated) again.
            $selected = array_values(array_diff((array) $row->reasons, [ReviewChecklist::reasonFor($stage, $item)]));
            if ($reason !== null) {
                $selected[] = $reason;
            }
            $row->update(['result' => OperationsReviewStage::RESULT_INCOMPLETE, 'reasons' => ReviewChecklist::orderReasons($stage, $selected)]);
            $this->logStageStarted($locked, $user, $cycle, $stage);
            $this->activity->log($locked, 'review', 'item_marked', ReviewChecklist::stageLabel($stage).' - '.rtrim(ReviewChecklist::itemLabel($stage, $item), '.').': '
                .match ($status) { 'passed' => '✓ marked.', 'failed' => '✗ marked (reason: '.ReviewChecklist::reasonLabel($stage, $reason).').', default => 'mark cleared.' }, $user, $cycle, ['stage_key' => $stage]);

            return $row->fresh('items');
        });
    }

    /**
     * Saves the reasons selected in the stage's Reason dropdown (a draft). Crossing an item adds its
     * reason (setItem); the reviewer may add any reason of this stage and remove any reason, also one
     * added by a cross: removing a reason never changes an item's result or the remark requirement.
     * Reasons are kept only while at least one item is crossed.
     *
     * @param  array<int, mixed>  $reasons
     */
    public function saveReasons(DesignTask $task, User $user, string $stage, array $reasons): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertStage($stage);

        $given = array_values(array_filter($reasons, 'is_string'));
        if (count($given) !== count($reasons) || array_diff($given, array_keys(ReviewChecklist::reasons($stage))) !== []) {
            throw ValidationException::withMessages(['reasons' => 'A selected reason does not belong to this stage.']);
        }

        return DB::transaction(function () use ($task, $user, $stage, $given) {
            $locked = $this->lockTask($task, $user);
            $row = $this->stageRow($this->openCycle($locked), $stage);
            $failed = $row->items()->where('result', OperationsReviewItem::FAILED)->pluck('item_key')->all();
            $selected = $failed === [] ? [] : ReviewChecklist::orderReasons($stage, $given);

            // Stored as a list, also when empty: null marks a stage saved before reasons were stored.
            if ($selected !== $row->reasons) {
                $row->update(['reasons' => $selected]);
            }

            return $row->fresh('items');
        });
    }

    /** Saves the stage remark as typed (a draft; completeStage() checks that it is filled when items failed). */
    public function saveRemark(DesignTask $task, User $user, string $stage, ?string $remark): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertStage($stage);
        $remark = $this->text($remark);
        $this->assertRemarkLength($remark);

        return DB::transaction(function () use ($task, $user, $stage, $remark) {
            $locked = $this->lockTask($task, $user);
            $row = $this->stageRow($this->openCycle($locked), $stage);

            if ((string) $row->remarks !== $remark) {
                $row->update(['remarks' => $remark === '' ? null : $remark, 'remarks_by' => $remark === '' ? null : $user->id, 'remarks_at' => $remark === '' ? null : now()]);
            }

            return $row->fresh('items');
        });
    }

    /** Stores the stage's voice recording (optional), replacing an earlier one. The file goes to the private disk. */
    public function saveStageVoice(DesignTask $task, User $user, string $stage, mixed $voice): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertStage($stage);

        if (! $voice instanceof UploadedFile || validator(['voice' => $voice], ['voice' => ['required', 'file', 'max:'.self::VOICE_MAX_KB, 'mimes:'.self::VOICE_MIMES]])->fails()) {
            throw ValidationException::withMessages(['voice' => 'The voice recording must be an audio file (webm, ogg, mp3, m4a or wav) of up to 10 MB.']);
        }

        $ext = strtolower($voice->guessExtension() ?: $voice->getClientOriginalExtension() ?: 'webm');
        $path = $voice->storeAs('operations/voice-remarks/'.$task->task_id, $stage.'-'.Str::uuid().'.'.$ext, self::VOICE_DISK);
        $old = null;

        try {
            $row = DB::transaction(function () use ($task, $user, $stage, $voice, $path, &$old) {
                $locked = $this->lockTask($task, $user);
                $row = $this->stageRow($this->openCycle($locked), $stage);
                $old = $row->voice_path;
                $row->update([
                    'voice_path' => $path, 'voice_mime' => Str::limit((string) $voice->getMimeType(), 100, ''), 'voice_size' => (int) $voice->getSize(),
                    'voice_by' => $user->id, 'voice_at' => now(),
                ]);
                $this->activity->log($locked, 'review', 'voice_recorded', ReviewChecklist::stageLabel($stage).': voice note '.($old ? 're-recorded' : 'recorded').'.', $user, $row->cycle, ['stage_key' => $stage]);

                return $row->fresh('items');
            });
        } catch (\Throwable $e) {
            Storage::disk(self::VOICE_DISK)->delete($path);

            throw $e;
        }

        $this->deleteVoiceFile($old);

        return $row;
    }

    public function deleteStageVoice(DesignTask $task, User $user, string $stage): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertStage($stage);
        $old = null;

        $row = DB::transaction(function () use ($task, $user, $stage, &$old) {
            $locked = $this->lockTask($task, $user);
            $row = $this->stageRow($this->openCycle($locked), $stage);
            $old = $row->voice_path;
            $row->update(['voice_path' => null, 'voice_mime' => null, 'voice_size' => null, 'voice_by' => null, 'voice_at' => null]);
            if ($old) {
                $this->activity->log($locked, 'review', 'voice_deleted', ReviewChecklist::stageLabel($stage).': voice note deleted.', $user, $row->cycle, ['stage_key' => $stage]);
            }

            return $row->fresh('items');
        });

        $this->deleteVoiceFile($old);

        return $row;
    }

    /**
     * Saves the written remark of one item marked ✗ (a draft, saved as typed; web Review tab). The remark
     * is stored on the item (its instruction), which the correction request already sends to the Designer
     * for that item. Clearing the remark of a completed stage re-opens the stage, so it is validated again.
     */
    public function saveItemRemark(DesignTask $task, User $user, string $stage, string $item, ?string $remark): OperationsReviewItem
    {
        $this->authorize($user, $task);
        $this->assertItem($stage, $item);
        $remark = $this->text($remark);
        $this->assertRemarkLength($remark);

        return DB::transaction(function () use ($task, $user, $stage, $item, $remark) {
            $locked = $this->lockTask($task, $user);
            $row = $this->stageRow($this->openCycle($locked), $stage);
            $current = $this->failedItem($row, $stage, $item);

            if ((string) $current->instruction !== $remark) {
                $current->update(['instruction' => $remark === '' ? null : $remark]);
                if ($remark === '' && $row->isComplete()) {
                    $row->update(['result' => OperationsReviewStage::RESULT_INCOMPLETE]);
                }
            }

            return $current->fresh();
        });
    }

    /** Stores the optional voice note of one item marked ✗, replacing an earlier one. The file goes to the private disk. */
    public function saveItemVoice(DesignTask $task, User $user, string $stage, string $item, mixed $voice): OperationsReviewItem
    {
        $this->authorize($user, $task);
        $this->assertItem($stage, $item);

        if (! $voice instanceof UploadedFile || validator(['voice' => $voice], ['voice' => ['required', 'file', 'max:'.self::VOICE_MAX_KB, 'mimes:'.self::VOICE_MIMES]])->fails()) {
            throw ValidationException::withMessages(['voice' => 'The voice recording must be an audio file (webm, ogg, mp3, m4a or wav) of up to 10 MB.']);
        }

        $ext = strtolower($voice->guessExtension() ?: $voice->getClientOriginalExtension() ?: 'webm');
        $path = $voice->storeAs('operations/voice-remarks/'.$task->task_id, $stage.'-'.$item.'-'.Str::uuid().'.'.$ext, self::VOICE_DISK);
        $old = null;

        try {
            $saved = DB::transaction(function () use ($task, $user, $stage, $item, $voice, $path, &$old) {
                $locked = $this->lockTask($task, $user);
                $row = $this->stageRow($this->openCycle($locked), $stage);
                $current = $this->failedItem($row, $stage, $item);
                $old = $current->voice_path;
                $current->update(['voice_path' => $path, 'voice_mime' => Str::limit((string) $voice->getMimeType(), 100, ''), 'voice_size' => (int) $voice->getSize()]);
                $this->activity->log($locked, 'review', 'voice_recorded', ReviewChecklist::stageLabel($stage).' - '.rtrim(ReviewChecklist::itemLabel($stage, $item), '.').': voice note '.($old ? 're-recorded' : 'recorded').'.', $user, $row->cycle, ['stage_key' => $stage]);

                return $current->fresh();
            });
        } catch (\Throwable $e) {
            Storage::disk(self::VOICE_DISK)->delete($path);

            throw $e;
        }

        $this->deleteVoiceFile($old);

        return $saved;
    }

    public function deleteItemVoice(DesignTask $task, User $user, string $stage, string $item): OperationsReviewItem
    {
        $this->authorize($user, $task);
        $this->assertItem($stage, $item);
        $old = null;

        $saved = DB::transaction(function () use ($task, $user, $stage, $item, &$old) {
            $locked = $this->lockTask($task, $user);
            $row = $this->stageRow($this->openCycle($locked), $stage);
            $current = $row->items()->where('item_key', $item)->first();
            abort_if($current === null, 404);
            $old = $current->voice_path;
            $current->update(['voice_path' => null, 'voice_mime' => null, 'voice_size' => null]);
            if ($old) {
                $this->activity->log($locked, 'review', 'voice_deleted', ReviewChecklist::stageLabel($stage).' - '.rtrim(ReviewChecklist::itemLabel($stage, $item), '.').': voice note deleted.', $user, $row->cycle, ['stage_key' => $stage]);
            }

            return $current->fresh();
        });

        $this->deleteVoiceFile($old);

        return $saved;
    }

    /** The saved item of this stage, which must be marked ✗ (a remark or voice note belongs only to a failed item). */
    private function failedItem(OperationsReviewStage $row, string $stage, string $item): OperationsReviewItem
    {
        $current = $row->items()->where('item_key', $item)->first();
        if ($current?->result !== OperationsReviewItem::FAILED) {
            throw ValidationException::withMessages(['itemRemarks.'.$item => 'Mark '.rtrim(ReviewChecklist::itemLabel($stage, $item), '.').' with ✕ before adding a remark.']);
        }

        return $current;
    }

    /**
     * Completes one stage of the open cycle, validated on the server:
     *  - $results: item key => passed (tick) | failed (cross), for every item of the stage; none may be unmarked;
     *  - $reasons: the reasons of the crossed items, plus optional extra reasons of this stage (no
     *    duplicates, nothing from another stage; none at all when every item is ticked);
     *  - $remark: required (not only spaces) when any item is crossed, optional otherwise.
     * The stage becomes verified (all ticked) or correction_required. Crossed items do not stop the
     * reviewer from completing the next stages; they block only the final approval.
     * $perItemRemarks (web Review tab): instead of the stage remark, every item marked ✗ needs its own
     * written remark (saved with saveItemRemark), and those remarks are kept. Without it (the API) the
     * stage remark rule applies exactly as before.
     */
    public function completeStage(DesignTask $task, User $user, string $stage, array $results, array $reasons, ?string $remark, bool $perItemRemarks = false): OperationsReviewStage
    {
        $this->authorize($user, $task);
        $this->assertStage($stage);

        $items = ReviewChecklist::items($stage);
        if (array_diff(array_keys($results), array_keys($items)) !== []) {
            throw ValidationException::withMessages(['results' => 'The checklist contains an unknown item. Reload the page and try again.']);
        }

        $statuses = [];
        foreach ($items as $key => $label) {
            $value = is_string($results[$key] ?? null) ? $results[$key] : 'not_checked';
            if (! array_key_exists($value, OperationsReviewItem::STATUS_TO_RESULT)) {
                throw ValidationException::withMessages(['results' => 'Each checklist item must be marked with ✓ or ✗.']);
            }
            $statuses[$key] = $value;
        }

        $notChecked = array_keys(array_filter($statuses, fn ($s) => $s === 'not_checked'));
        $failed = array_keys(array_filter($statuses, fn ($s) => $s === 'failed'));
        $remark = $this->text($remark);
        $errors = [];

        if ($notChecked !== []) {
            $errors['results'] = 'Mark every checklist item with ✓ or ✗ before moving on. Not marked: '.implode(', ', array_map(fn ($k) => rtrim($items[$k], '.'), $notChecked)).'.';
        }

        $given = array_values(array_filter(array_map(fn ($r) => is_string($r) ? $r : '', $reasons)));
        if (count($given) !== count(array_unique($given))) {
            $errors['reasons'] = 'A reason was selected more than once.';
        } elseif (array_diff($given, array_keys(ReviewChecklist::reasons($stage))) !== []) {
            $errors['reasons'] = 'A selected reason does not belong to this stage.';
        } elseif ($failed === [] && $given !== []) {
            $errors['reasons'] = 'Reasons can be selected only when an item is marked ✗.';
        }

        if ($perItemRemarks && $failed !== []) {
            $written = $this->currentItemRemarks($task, $stage);
            foreach ($failed as $key) {
                if (($written[$key] ?? '') === '') {
                    $errors['itemRemarks.'.$key] = 'Add a remark for this failed item.';
                }
            }
        } elseif ($failed !== [] && $remark === '') {
            $errors['remark'] = 'A remark is required because '.count($failed).' '.Str::plural('item', count($failed)).' '.(count($failed) === 1 ? 'is' : 'are').' marked ✗.';
        }
        $this->assertRemarkLength($remark, $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $result = $failed === [] ? OperationsReviewStage::RESULT_VERIFIED : OperationsReviewStage::RESULT_CORRECTION;
        $selected = ReviewChecklist::orderReasons($stage, $given);

        return DB::transaction(function () use ($task, $user, $stage, $items, $statuses, $failed, $remark, $result, $selected, $perItemRemarks) {
            $locked = $this->lockTask($task, $user);
            $cycle = $this->openCycle($locked);
            $this->assertNotCarried($cycle, $stage, $statuses);
            $row = $this->stageRow($cycle, $stage);
            $existing = $row->items()->get()->keyBy('item_key');
            $obsolete = [];
            if ($perItemRemarks) {
                $missing = array_filter($failed, fn ($k) => trim((string) $existing->get($k)?->instruction) === '');
                if ($missing !== []) {
                    throw ValidationException::withMessages(collect($missing)->mapWithKeys(fn ($k) => ['itemRemarks.'.$k => 'Add a remark for this failed item.'])->all());
                }
            }

            foreach ($statuses as $key => $status) {
                $reason = $status === 'failed' ? ReviewChecklist::reasonFor($stage, $key) : null;
                $old = $existing->get($key);
                $changed = $old?->result !== OperationsReviewItem::STATUS_TO_RESULT[$status];

                if ($status === 'passed' && $old?->voice_path) {
                    $obsolete[] = $old->voice_path; // an item voice from the earlier per-item remarks
                }

                OperationsReviewItem::query()->updateOrCreate(['review_stage_id' => $row->id, 'item_key' => $key], [
                    'result' => OperationsReviewItem::STATUS_TO_RESULT[$status],
                    'reason_key' => $reason,
                    'issue' => $reason ? ReviewChecklist::reasonLabel($stage, $reason) : null,
                    // Per-item remarks (web) stay with the failed items; the stage-remark flow clears them as before.
                    ...($perItemRemarks && $status === 'failed' ? [] : ['instruction' => null]),
                    ...($status === 'passed' ? ['voice_path' => null, 'voice_mime' => null, 'voice_size' => null] : []),
                    ...($changed || ! $old ? ['reviewed_by' => $user->id, 'reviewed_at' => now()] : []),
                ]);
            }

            $remarkChanged = (string) $row->remarks !== $remark;
            $row->update([
                'result' => $result,
                'reasons' => $selected,
                'remarks' => $remark === '' ? null : $remark,
                'remarks_by' => $remark === '' ? null : ($remarkChanged ? $user->id : ($row->remarks_by ?? $user->id)),
                'remarks_at' => $remark === '' ? null : ($remarkChanged ? now() : ($row->remarks_at ?? now())),
                'reviewed_by' => $user->id,
                'saved_at' => now(),
            ]);

            $label = ReviewChecklist::stageLabel($stage);
            $passed = count($statuses) - count($failed);
            $description = $result === OperationsReviewStage::RESULT_VERIFIED
                ? "{$label}: stage completed, all items marked ✓ ({$passed} of ".count($statuses).').'
                : "{$label}: stage completed with ".count($failed).' '.Str::plural('item', count($failed)).' marked ✗ ('.$passed.' of '.count($statuses).' marked ✓). '
                    .collect($failed)->map(fn ($k) => rtrim($items[$k], '.').' - '.ReviewChecklist::reasonLabel($stage, ReviewChecklist::reasonFor($stage, $k)).'.')->join(' ')
                    .($row->voice_path ? ' Voice note attached.' : '');

            $this->logStageStarted($locked, $user, $cycle, $stage);
            if ($selected !== []) {
                $this->activity->log($locked, 'correction', 'reasons_selected', $label.': reasons selected - '.collect($selected)->map(fn ($r) => ReviewChecklist::reasonLabel($stage, $r))->join(', ').'.', $user, $cycle, ['stage_key' => $stage]);
            }
            if ($remark !== '' && $remarkChanged) {
                $this->activity->log($locked, 'review', 'remark_submitted', $label.': remark submitted.', $user, $cycle, ['stage_key' => $stage, 'remarks' => $remark]);
            }
            $this->activity->log($locked, $result === OperationsReviewStage::RESULT_VERIFIED ? 'review' : 'correction', 'stage_saved', $description, $user, $cycle, [
                'stage_key' => $stage,
                'meta' => ['result' => $result, 'failed' => $failed, 'reasons' => $selected],
                'remarks' => $remark !== '' ? $remark : null,
            ]);

            if ($this->allStagesVerified($this->stages($cycle))) {
                $this->activity->log($locked, 'review', 'all_stages_verified', 'All six review stages completed with every item marked ✓. Ready for final approval.', $user, $cycle);
            }

            DB::afterCommit(fn () => array_map(fn ($p) => $this->deleteVoiceFile($p), $obsolete));

            return $row->fresh('items');
        });
    }

    /**
     * Final approval check, read from the database: all six stages completed and every item ticked.
     * Each stage that blocks approval is listed with its number, name, failed items (with reasons) and
     * items not checked.
     *
     * @return array{ok: bool, stages: array<int, array{number: int, key: string, label: string, status: string, failed: array<int, array{item: string, label: string, reason: ?string}>, not_checked: array<int, array{item: string, label: string}>}>}
     */
    public function approvalCheck(?OperationsReviewCycle $cycle): array
    {
        $stages = $this->stages($cycle);
        $blocking = [];

        foreach (ReviewChecklist::STAGES as $key => $definition) {
            $row = $stages->get($key);
            $items = $row?->items->keyBy('item_key') ?? collect();
            $failed = [];
            $notChecked = [];

            foreach ($definition['items'] as $itemKey => $label) {
                $item = $items->get($itemKey);
                if ($item?->result === OperationsReviewItem::FAILED) {
                    $failed[] = ['item' => $itemKey, 'label' => rtrim($label, '.'), 'reason' => ReviewChecklist::reasonLabel($key, $item->reason_key) ?? $item->issue];
                } elseif ($item?->result !== OperationsReviewItem::PASSED) {
                    $notChecked[] = ['item' => $itemKey, 'label' => rtrim($label, '.')];
                }
            }

            $status = match (true) {
                $row === null => 'not_started',
                $row->result === OperationsReviewStage::RESULT_VERIFIED => 'completed',
                $row->result === OperationsReviewStage::RESULT_CORRECTION => 'failed',
                default => 'incomplete',
            };

            if ($status !== 'completed' || $failed !== [] || $notChecked !== []) {
                $blocking[] = [
                    'number' => ReviewChecklist::stageNumber($key), 'key' => $key, 'label' => $definition['label'],
                    'status' => $status, 'failed' => $failed, 'not_checked' => $notChecked,
                ];
            }
        }

        return ['ok' => $cycle !== null && $blocking === [], 'stages' => $blocking];
    }

    /** The approval check as validation messages, one line per blocking stage. */
    public function approvalMessages(array $check): array
    {
        return array_map(function (array $s) {
            $parts = [];
            if ($s['failed'] !== []) {
                $parts[] = 'Marked ✗: '.implode('; ', array_map(fn ($f) => $f['label'].' ('.$f['reason'].')', $s['failed']));
            }
            if ($s['not_checked'] !== []) {
                $parts[] = 'Not marked yet: '.implode('; ', array_column($s['not_checked'], 'label'));
            }
            if ($parts === []) {
                $parts[] = 'The stage is not completed';
            }

            return 'Stage '.$s['number'].' - '.$s['label'].': '.implode('. ', $parts).'.';
        }, $check['stages']);
    }

    /** Stage row of the cycle, created (incomplete) the first time something is saved for it. */
    private function stageRow(OperationsReviewCycle $cycle, string $stage): OperationsReviewStage
    {
        return OperationsReviewStage::query()->firstOrCreate(
            ['review_cycle_id' => $cycle->id, 'stage_key' => $stage],
            ['result' => OperationsReviewStage::RESULT_INCOMPLETE],
        );
    }

    private function assertStage(string $stage): void
    {
        if (! ReviewChecklist::hasStage($stage)) {
            throw ValidationException::withMessages(['stage' => 'Unknown review stage.']);
        }
    }

    private function assertItem(string $stage, string $item): void
    {
        $this->assertStage($stage);

        if (! array_key_exists($item, ReviewChecklist::items($stage))) {
            throw ValidationException::withMessages(['item' => 'Unknown checklist item for this stage.']);
        }
    }

    private function assertRemarkLength(string $remark, ?array &$errors = null): void
    {
        if (mb_strlen($remark) <= self::REMARKS_MAX) {
            return;
        }

        $message = 'The remarks may not be longer than '.self::REMARKS_MAX.' characters.';
        if ($errors === null) {
            throw ValidationException::withMessages(['remark' => $message]);
        }
        $errors['remark'] = $message;
    }

    /** Deletes a voice file unless a correction remark sent to the Designer still points to it. */
    private function deleteVoiceFile(?string $path): void
    {
        if (blank($path) || OperationsCorrectionRemark::query()->where('voice_path', $path)->exists()) {
            return;
        }

        Storage::disk(self::VOICE_DISK)->delete($path);
    }

    /** History: "<stage>: verification started", once per stage per review cycle (opening the stage). */
    public function recordStageStarted(DesignTask $task, User $user, string $stage): void
    {
        $cycle = $this->currentCycle($task);

        if (ReviewChecklist::hasStage($stage) && $cycle?->isOpen() && $this->submissions->canReview($user, $task)) {
            $this->logStageStarted($task, $user, $cycle, $stage);
        }
    }

    private function logStageStarted(DesignTask $task, User $user, OperationsReviewCycle $cycle, string $stage): void
    {
        if (! OperationsActivityLog::query()->where('review_cycle_id', $cycle->id)->where('event', 'stage_started')->where('stage_key', $stage)->exists()) {
            $this->activity->log($task, 'review', 'stage_started', ReviewChecklist::stageLabel($stage).': verification started.', $user, $cycle, ['stage_key' => $stage]);
        }
    }

    /** History: "Operational Team opened the submission", once per user per review cycle. */
    public function recordOpened(DesignTask $task, User $user): void
    {
        if (! $this->submissions->canReview($user, $task)) {
            return;
        }

        $cycle = $this->currentCycle($task);
        $seen = OperationsActivityLog::query()->where('design_task_id', $task->id)->where('event', 'submission_opened')
            ->where('user_id', $user->id)->where('cycle_no', $cycle?->cycle_no ?? 1)->exists();

        if (! $seen) {
            $this->activity->log($task, 'review', 'submission_opened', 'Operational Team opened the submission.', $user, $cycle, ['cycle_no' => $cycle?->cycle_no ?? 1]);
        }
    }

    /**
     * New -> Yet to Review: the first time an Operations reviewer of the job's vertical opens it.
     * Done under the row lock so two reviewers opening it together log it once.
     */
    public function markYetToReview(DesignTask $task, User $user): void
    {
        if (! $this->submissions->canReview($user, $task) || $task->operationsStage() !== 'received' || $task->status !== 'completed') {
            return;
        }

        DB::transaction(function () use ($task, $user) {
            $locked = DesignTask::query()->lockForUpdate()->find($task->id);
            if (! $locked || $locked->operationsStage() !== 'received' || $locked->head_control !== null) {
                return;
            }

            OperationsTaskWriter::update($locked, ['operations_status' => 'under_review']);
            $this->activity->log($locked, 'review', 'status_yet_to_review', 'Job opened by the Operational Team. Status: Yet to Review.', $user, $this->currentCycle($locked), ['from' => 'received', 'to' => 'under_review']);
        });

        $task->refresh();
    }

    /** Hold is offered: the job is with Operations (New, Yet to Review or Resubmitted). */
    public function canHold(DesignTask $task): bool
    {
        return $task->status === 'completed' && in_array($task->operationsStage(), DesignTask::OPERATIONS_HOLDABLE, true);
    }

    /** Pauses the job. The review cannot continue until it is resumed. A reason is required. */
    public function hold(DesignTask $task, User $user, ?string $reason): void
    {
        $this->authorize($user, $task);

        $reason = $this->text($reason);
        validator(['holdReason' => $reason], ['holdReason' => ['required', 'string', 'max:500']], [
            'holdReason.required' => 'Enter the reason for putting this job on hold.',
            'holdReason.max' => 'The reason may not be longer than 500 characters.',
        ])->validate();

        DB::transaction(function () use ($task, $user, $reason) {
            $locked = $this->lockTask($task, $user, allowHold: true);

            if (! $this->canHold($locked)) {
                throw ValidationException::withMessages(['holdReason' => $locked->operationsStage() === 'hold'
                    ? 'This job is already on hold.'
                    : 'This job cannot be put on hold at its current status.']);
            }

            $from = $locked->operationsStage();
            OperationsTaskWriter::update($locked, [
                'operations_status' => 'hold',
                'operations_status_before_hold' => $from,
                'operations_held_at' => now(),
                'operations_held_by' => $user->id,
            ]);
            $this->activity->log($locked, 'review', 'job_held', 'Job put on Hold.', $user, $this->currentCycle($locked), ['from' => $from, 'to' => 'hold', 'remarks' => $reason]);
        });
    }

    /** Takes the job off Hold and returns it to the status it had. */
    public function resume(DesignTask $task, User $user): void
    {
        $this->authorize($user, $task);

        DB::transaction(function () use ($task, $user) {
            $locked = $this->lockTask($task, $user, allowHold: true);

            if ($locked->operationsStage() !== 'hold') {
                throw ValidationException::withMessages(['review' => 'This job is not on hold.']);
            }

            $to = in_array($locked->operations_status_before_hold, DesignTask::OPERATIONS_HOLDABLE, true) ? $locked->operations_status_before_hold : 'under_review';
            OperationsTaskWriter::update($locked, [
                'operations_status' => $to,
                'operations_status_before_hold' => null,
                'operations_held_at' => null,
                'operations_held_by' => null,
            ]);
            $this->activity->log($locked, 'review', 'job_resumed', 'Job resumed from Hold.', $user, $this->currentCycle($locked), ['from' => 'hold', 'to' => $to]);
        });
    }

    public function allStagesVerified(Collection $stages): bool
    {
        return collect(ReviewChecklist::stageKeys())->every(fn ($key) => $stages->get($key)?->result === OperationsReviewStage::RESULT_VERIFIED);
    }

    /** stage key => saved stage (with items) for a cycle. @return Collection<string, OperationsReviewStage> */
    public function stages(?OperationsReviewCycle $cycle): Collection
    {
        if ($cycle === null) {
            return collect();
        }

        return OperationsReviewStage::query()->with(['items', 'reviewer:id,name'])->where('review_cycle_id', $cycle->id)->get()->keyBy('stage_key');
    }

    /**
     * The saved values of one stage, ready for the form: item key => passed | failed | not_checked, the
     * failure reasons selected for the failed items, the stage remark, the stage voice recording (stage id)
     * and voice remarks recorded per item by the earlier review screen (item key => item id).
     *
     * @return array{results: array<string, string>, reasons: array<int, string>, remark: string, voice: ?int, legacy_voices: array<string, int>, status: ?string}
     */
    public function stageForm(?OperationsReviewCycle $cycle, string $stage): array
    {
        $saved = $this->stages($cycle)->get($stage);
        $items = $saved?->items->keyBy('item_key') ?? collect();
        $results = [];
        $legacyVoices = [];
        $legacyRemarks = [];

        foreach (ReviewChecklist::items($stage) as $key => $label) {
            $item = $items->get($key);
            $results[$key] = OperationsReviewItem::statusOf($item?->result);
            if ($item?->result === OperationsReviewItem::FAILED && filled($item->voice_path)) {
                $legacyVoices[$key] = (int) $item->id;
            }
            if ($item?->result === OperationsReviewItem::FAILED && filled($item->instruction)) {
                $legacyRemarks[] = rtrim($label, '.').': '.$item->instruction;
            }
        }

        $failed = array_keys(array_filter($results, fn ($s) => $s === 'failed'));

        return [
            'results' => $results,
            // As selected (a cross adds its reason; any reason can be removed). Stages saved before reasons
            // were stored (reasons null) show the crossed items' reasons.
            'reasons' => $failed === [] ? [] : ReviewChecklist::orderReasons($stage, $saved?->reasons === null ? ReviewChecklist::reasonsForFailed($stage, $failed) : (array) $saved->reasons),
            // Stages saved by the earlier screen kept one remark per item: offered as the stage remark.
            'remark' => (string) ($saved?->remarks ?? implode("\n", $legacyRemarks)),
            'voice' => $saved && filled($saved->voice_path) ? (int) $saved->id : null,
            'legacy_voices' => $legacyVoices,
            // Web Review tab: the stage remark as saved (no per-item fallback), and the written remark of
            // each item marked ✗ (its voice note is in legacy_voices).
            'stage_remark' => (string) $saved?->remarks,
            'item_remarks' => $items->filter(fn ($i) => $i->result === OperationsReviewItem::FAILED && array_key_exists($i->item_key, ReviewChecklist::items($stage)))
                ->mapWithKeys(fn ($i) => [$i->item_key => (string) $i->instruction])->all(),
            'status' => $saved?->result,
        ];
    }

    /** item key => written remark of the open cycle's stage (failed items with a remark only). */
    private function currentItemRemarks(DesignTask $task, string $stage): array
    {
        $row = $this->stages($this->currentCycle($task))->get($stage);

        return $row ? $row->items->where('result', OperationsReviewItem::FAILED)
            ->mapWithKeys(fn ($i) => [$i->item_key => trim((string) $i->instruction)])->all() : [];
    }

    /** True when all six stages of the cycle are saved with an explicit result for every item. */
    public function allStagesComplete(Collection $stages): bool
    {
        return collect(ReviewChecklist::stageKeys())->every(fn ($key) => $stages->get($key)?->isComplete());
    }

    /**
     * The failed items of a cycle grouped by stage, in checklist order, numbered across stages.
     * Stages without failures are listed with no issues. Once sent, each issue carries its remark ID.
     *
     * @return array<int, array{key: string, label: string, issues: array<int, array>}>
     */
    public function correctionSummary(OperationsReviewCycle $cycle, ?Collection $stages = null): array
    {
        $stages ??= $this->stages($cycle);
        $remarks = OperationsCorrectionRemark::query()->where('review_cycle_id', $cycle->id)->get()->keyBy(fn ($r) => $r->stage_key.'|'.$r->item_key);
        $number = 0;
        $summary = [];

        foreach (ReviewChecklist::STAGES as $key => $definition) {
            $stageRow = $stages->get($key);
            $items = $stageRow?->result === OperationsReviewStage::RESULT_CORRECTION ? $stageRow->items->keyBy('item_key') : collect();
            $issues = [];

            foreach ($definition['items'] as $itemKey => $label) {
                $item = $items->get($itemKey);

                if ($item?->result !== 'failed') {
                    continue;
                }

                $remark = $remarks->get($key.'|'.$itemKey);
                $reasonText = $this->itemReasonText($key, $item, $stageRow);
                $issues[] = [
                    'number' => ++$number,
                    'item' => $label,
                    'reason' => $reasonText['reason'],
                    'issue' => $remark?->issue ?? $reasonText['issue'],
                    'instruction' => $remark?->instruction ?? (string) ($item->instruction ?: $stageRow->remarks),
                    'has_voice' => filled($item->voice_path) || filled($stageRow->voice_path),
                    'item_id' => (int) $item->id,
                    'remark_code' => $remark?->remark_code,
                ];
            }

            $summary[] = ['key' => $key, 'label' => $definition['label'], 'issues' => $issues];
        }

        return $summary;
    }

    /**
     * The reasons of one crossed item as saved with its stage: the item's own reason while it is still
     * selected, plus the selected reasons that belong to no crossed item of the stage. A reason the
     * reviewer removed is left out; the item stays crossed either way. Stages saved before reasons were
     * stored (reasons null) keep the item's own reason.
     *
     * @return array{reason: string, issue: string}
     */
    private function itemReasonText(string $stage, OperationsReviewItem $item, ?OperationsReviewStage $row): array
    {
        $selected = $row?->reasons === null ? null : (array) $row->reasons;
        $own = $item->reason_key ?? ReviewChecklist::reasonFor($stage, (string) $item->item_key);
        $ownLabel = $own !== null && ($selected === null || in_array($own, $selected, true))
            ? (ReviewChecklist::reasonLabel($stage, $own) ?? $item->issue) : null;
        $failedOwn = $row ? $row->items->where('result', OperationsReviewItem::FAILED)
            ->map(fn ($i) => $i->reason_key ?? ReviewChecklist::reasonFor($stage, (string) $i->item_key))->filter()->values()->all() : [];
        $extra = collect($selected ?? [])->reject(fn ($r) => in_array($r, $failedOwn, true))
            ->map(fn ($r) => ReviewChecklist::reasonLabel($stage, $r))->filter()->join(', ');

        if ($ownLabel === null && $extra === '') {
            return ['reason' => 'No reason selected', 'issue' => 'Reason: not selected'];
        }

        return [
            'reason' => implode('; ', array_filter([$ownLabel, $extra !== '' ? $extra : null])),
            'issue' => $ownLabel !== null
                ? 'Reason: '.$ownLabel.($extra !== '' ? '. Other reasons: '.$extra : '')
                : 'Reason: '.$extra,
        ];
    }

    // ---------------------------------------------------------------- Correction request

    /**
     * Sends every failed item of the open cycle to the Designer as one correction request: remark IDs
     * are numbered per Print Job under the row lock (and protected by unique keys), the job goes to
     * Correction Required and the ticket back to the Designer's Rework column.
     *
     * @return Collection<int, OperationsCorrectionRemark>
     */
    public function sendCorrectionRequest(DesignTask $task, User $user, ?string $method = null, ?string $deadline = null, ?string $reworkDeadline = null): Collection
    {
        $this->authorize($user, $task);
        // Rework Deadline: by when the Designer must resubmit the corrected files (asked at Return to Correction).
        $reworkDue = $reworkDeadline !== null ? $this->reworkDeadline($reworkDeadline) : null;
        // Return to Correction may also fix the Production Method (In-house: with the Flex Ready Deadline,
        // which the Designer then sees on the rework). The outsource details are entered at final approval.
        $setup = filled($method) && DesignTask::query()->whereKey($task->id)->value('printing_method') === null
            ? $this->validateSetup($method, $deadline) : null;

        $remarks = DB::transaction(function () use ($task, $user, $setup, $reworkDue) {
            $locked = $this->lockTask($task, $user);
            $cycle = OperationsReviewCycle::query()->where('design_task_id', $locked->id)->orderByDesc('cycle_no')->lockForUpdate()->first();

            if ($cycle?->status === OperationsReviewCycle::STATUS_CORRECTION_REQUESTED) {
                throw ValidationException::withMessages(['correction' => 'The correction request for this review cycle has already been sent.']);
            }

            $cycle = $this->openCycle($locked, $cycle);

            if ($setup !== null && $locked->printing_method === null) {
                OperationsTaskWriter::update($locked, [
                    'printing_method' => $setup['method'], 'printing_method_set_by' => $user->id, 'printing_method_set_at' => now(),
                    'flex_ready_deadline_initial_at' => $setup['deadline'], 'flex_ready_deadline_at' => $setup['deadline'],
                ]);
                $cycle->update(['printing_method' => $setup['method']]);
                $this->activity->log($locked, 'setup', 'printing_method_selected', 'Production Method selected at Return to Correction: '.DesignTask::PRINTING_METHODS[$setup['method']].'.', $user, $cycle);
                if ($setup['deadline'] !== null) {
                    OperationsDeadlineHistory::query()->create(['design_task_id' => $locked->id, 'review_cycle_id' => $cycle->id, 'kind' => 'initial', 'deadline_at' => $setup['deadline'], 'changed_by' => $user->id]);
                    $this->activity->log($locked, 'setup', 'initial_deadline_recorded', 'Flex Ready Deadline entered: '.$setup['deadline']->format('d-M-Y g:i A').' (shown to the Designer with the corrections).', $user, $cycle);
                }
            }
            $stages = $this->stages($cycle);

            $failed = [];
            foreach (ReviewChecklist::STAGES as $stageKey => $definition) {
                $saved = $stages->get($stageKey);
                // Only completed stages count: a stage still being assessed has no validated remark yet.
                $items = $saved?->result === OperationsReviewStage::RESULT_CORRECTION ? $saved->items->keyBy('item_key') : collect();

                foreach ($definition['items'] as $itemKey => $label) {
                    $item = $items->get($itemKey);
                    if ($item?->result === OperationsReviewItem::FAILED) {
                        $failed[] = [$stageKey, $itemKey, $label, $this->itemReasonText($stageKey, $item, $saved)['issue'], $item->instruction ?: ($saved->remarks ?: 'See the voice remark recorded by Operations.'), $item, $saved];
                    }
                }
            }

            if ($failed === []) {
                throw ValidationException::withMessages(['correction' => 'No completed stage has an item marked ✗. Mark the items, add the remark and complete the stage first.']);
            }

            $sequence = (int) OperationsCorrectionRemark::query()->where('design_task_id', $locked->id)->max('sequence');
            $created = collect();

            foreach ($failed as [$stageKey, $itemKey, $label, $issue, $instruction, $item, $stageRow]) {
                $sequence++;
                $created->push(OperationsCorrectionRemark::query()->create([
                    'design_task_id' => $locked->id,
                    'review_cycle_id' => $cycle->id,
                    'sequence' => $sequence,
                    'remark_code' => OperationsCorrectionRemark::codeFor($locked->task_id, $sequence),
                    'stage_key' => $stageKey,
                    'item_key' => $itemKey,
                    'item_label' => $label,
                    'reason_key' => $item->reason_key,
                    'issue' => $issue,
                    'instruction' => $instruction,
                    'voice_path' => $item->voice_path ?: $stageRow->voice_path,
                    'voice_mime' => $item->voice_path ? $item->voice_mime : $stageRow->voice_mime,
                    'resolution_status' => 'open',
                    'created_by' => $user->id,
                ]));
            }

            $cycle->update([
                'status' => OperationsReviewCycle::STATUS_CORRECTION_REQUESTED,
                'outcome' => 'correction_required',
                'completed_at' => now(),
                'correction_requested_by' => $user->id,
                'correction_requested_at' => now(),
                'rework_deadline_at' => $reworkDue,
                // The links reviewed in this round: shown as earlier links (plain text) once the Designer resubmits.
                'reviewed_links' => array_values($locked->wetransfer_links ?? []) ?: null,
            ]);

            $from = $locked->status;
            $opsFrom = $locked->operationsStage();
            OperationsTaskWriter::update($locked, ['status' => 'rework', 'operations_status' => 'correction_required']);

            DesignTaskStatusHistory::query()->create([
                'design_task_id' => $locked->id,
                'from_status' => $from,
                'to_status' => 'rework',
                'changed_by' => $user->id,
                'change_source' => 'operations_correction_requested',
                'note' => Str::limit('Operations requested corrections ('.$cycle->label().'): '.$created->pluck('remark_code')->join(', ').'.', 1000),
            ]);

            $stagesWithIssues = $created->pluck('stage_key')->unique()->map(fn ($k) => ReviewChecklist::stageLabel($k))->join(', ');
            $round = (int) $locked->operations_rework_count + 1;
            $this->activity->log($locked, 'correction', 'correction_requested', 'Job marked for correction: Rework '.$round.' sent to the Designer as one grouped correction request with '.$created->count().' '.Str::plural('remark', $created->count()).' ('.$created->pluck('remark_code')->join(', ').'). Stages with corrections: '.$stagesWithIssues.'.'.($reworkDue ? ' Rework Deadline: '.$reworkDue->format('d-M-Y g:i A').'.' : '').' Status: Correction Required.', $user, $cycle, [
                'meta' => ['remarks' => $created->pluck('remark_code')->all(), 'rework_deadline' => $reworkDue?->toIso8601String()],
                'from' => $opsFrom,
                'to' => 'correction_required',
            ]);
            $this->activity->log($locked, 'correction', 'rework_round_created', 'Rework round '.$round.' created with '.$created->count().' correction '.Str::plural('entry', $created->count()).' (listed on the Rework page).', $user, $cycle);

            foreach ($created as $remark) {
                $this->activity->log($locked, 'correction', 'remark_created', "{$remark->item_label} {$remark->issue}. Remark: {$remark->instruction}".($remark->voice_path ? ' (voice remark)' : ''), $user, $cycle, [
                    'stage_key' => $remark->stage_key,
                    'remark_code' => $remark->remark_code,
                ]);
            }

            $designer = $locked->designer()->first();
            $this->activity->log($locked, 'correction', 'designer_notified', 'Correction notification sent to Designer '.($designer?->name ?? '').'; the ticket is in the Designer\'s Operation Rework column.', $user, $cycle);

            return $created;
        });

        $this->notifications->operationsCorrectionRequested($task->fresh(), $user, $remarks->count());

        return $remarks;
    }

    // ---------------------------------------------------------------- Verification

    /**
     * Final approval: all six stages completed with every item ticked. The details of the Production
     * Method are confirmed again (both methods: the Flex Ready Deadline, editable; Outsource also every
     * Outsource Printing Detail, editable, files kept unless replaced). The cycle becomes verified, the
     * job Approved (Verified) with the approving user and time, and it moves to Approved Jobs.
     *
     * @param  array<string, mixed>  $outsource  outsource_reason, media_type, square_feet, zoho_url, vendor_name
     * @param  array<string, mixed>  $outsourceFiles  zoho_po_document, vendor_attachments, printing_file (each optional when saved)
     */
    public function completeVerification(DesignTask $task, User $user, ?string $deadline = null, array $outsource = [], array $outsourceFiles = [], ?string $method = null, ?string $campaignRemark = null): OperationsReviewCycle
    {
        $this->authorize($user, $task);
        // Optional: why the Printing File Deadline is after the Campaign Date (approval is not blocked by it).
        $campaignRemark = trim(preg_replace('/[ \t]+/', ' ', (string) $campaignRemark));
        if (mb_strlen($campaignRemark) > 1000) {
            throw ValidationException::withMessages(['campaignRemark' => 'The remarks may be at most 1000 characters.']);
        }
        // A job whose Production Method was not chosen yet gets it here, with its deadline or outsource details.
        $saved = DesignTask::query()->whereKey($task->id)->value('printing_method'); // the caller's model may predate it
        $chosen = $saved === null ? $this->validateSetup($method, $deadline)['method'] : null;
        $effective = $saved ?? $chosen;
        // Flex Ready Deadline: confirmed for In-house and for Outsource.
        $confirmed = $this->futureDeadline($deadline);
        $details = null;
        $stored = ['files' => [], 'paths' => []];

        if ($effective === 'outsource') {
            $details = $this->outsource->validateDetails($outsource, $outsourceFiles, $this->outsource->forTask($task), $task);
            $stored = $this->outsource->storeDetailFiles($task, $outsourceFiles);
        }

        try {
            return $this->approve($task, $user, $confirmed, $deadline, $details, $stored['files'], $chosen, $campaignRemark !== '' ? $campaignRemark : null);
        } catch (\Throwable $e) {
            $this->outsource->discard($stored['paths']);

            throw $e;
        }
    }

    private function approve(DesignTask $task, User $user, ?Carbon $confirmed, ?string $deadline, ?array $details, array $files, ?string $chosen = null, ?string $campaignRemark = null): OperationsReviewCycle
    {
        [$locked, $cycle] = DB::transaction(function () use ($task, $user, $confirmed, $deadline, $details, $files, $chosen, $campaignRemark) {
            $locked = $this->lockTask($task, $user);
            $cycle = $this->openCycle($locked);
            // Checked again from the database under the row lock: never from the page's state.
            $check = $this->approvalCheck($cycle);

            if (! $check['ok']) {
                throw ValidationException::withMessages(['verification' => ['The job cannot be approved yet. Every checklist item in all six stages must be marked ✓.', ...$this->approvalMessages($check)]]);
            }

            if ($chosen !== null) {
                if ($locked->printing_method !== null && $locked->printing_method !== $chosen) {
                    throw ValidationException::withMessages(['printingMethod' => 'The Production Method of this job was already set to '.$locked->printingMethodLabel().'. Reload the page.']);
                }
                if ($locked->printing_method === null) {
                    OperationsTaskWriter::update($locked, ['printing_method' => $chosen, 'printing_method_set_by' => $user->id, 'printing_method_set_at' => now()]);
                    $cycle->update(['printing_method' => $chosen]);
                    $this->activity->log($locked, 'setup', 'printing_method_selected', 'Production Method selected at final approval: '.DesignTask::PRINTING_METHODS[$chosen].'.', $user, $cycle);
                }
            }

            // The approved file: the newest creative version at approval time.
            $approvedVersion = collect($locked->printing_attachments ?? [])->map(fn ($f) => OperationsReworkService::fileVersion((array) $f))->max();

            $cycle->update([
                'status' => OperationsReviewCycle::STATUS_VERIFIED,
                'outcome' => 'verified',
                'completed_at' => now(),
                'verified_by' => $user->id,
                'verified_at' => now(),
                'approved_version' => $approvedVersion,
            ]);

            if (in_array($locked->printing_method, ['in_house', 'outsource'], true)) {
                $confirmed ??= $this->futureDeadline($deadline); // the caller's model may predate the method being set
                $previous = $locked->flex_ready_deadline_at;
                // After the Campaign Date (requested_delivery_at, never changed here): allowed, recorded with the optional remarks.
                $campaign = $locked->requested_delivery_at;
                $afterCampaign = $campaign !== null && $confirmed->gt($campaign);
                $campaignNote = $afterCampaign ? ' The deadline is after the Campaign Date ('.$campaign->format('d-M-Y g:i A').').'.($campaignRemark ? ' Remarks: '.$campaignRemark : '') : '';

                if (! $previous?->equalTo($confirmed)) {
                    OperationsDeadlineHistory::query()->create([
                        'design_task_id' => $locked->id,
                        'review_cycle_id' => $cycle->id,
                        'kind' => $previous ? 'revision' : 'initial',
                        'previous_deadline_at' => $previous,
                        'deadline_at' => $confirmed,
                        'reason' => 'Confirmed at final approval.'.$campaignNote,
                        'changed_by' => $user->id,
                    ]);
                }

                OperationsTaskWriter::update($locked, ['flex_ready_deadline_at' => $confirmed, 'flex_ready_deadline_initial_at' => $locked->flex_ready_deadline_initial_at ?? $confirmed]);
                $this->activity->log($locked, 'approval', $previous && ! $previous->equalTo($confirmed) ? 'deadline_modified' : 'deadline_confirmed', ($previous && ! $previous->equalTo($confirmed)
                    ? 'Flex Ready Deadline modified at final approval: '.$previous->format('d-M-Y g:i A').' to '.$confirmed->format('d-M-Y g:i A')
                    : 'Flex Ready Deadline confirmed: '.$confirmed->format('d-M-Y g:i A')).'.', $user, $cycle);
                if ($afterCampaign) {
                    $this->activity->log($locked, 'approval', 'deadline_after_campaign', 'Printing File Deadline '.$confirmed->format('d-M-Y g:i A').' is after the Campaign Date '.$campaign->format('d-M-Y g:i A').'.'.($campaignRemark ? ' Remarks: '.$campaignRemark : ' No remarks given.'), $user, $cycle, ['remarks' => $campaignRemark]);
                }
            }

            if ($locked->printing_method === 'outsource') {
                $this->outsource->writeDetails($locked, $user, $cycle, $details ?? throw ValidationException::withMessages(['outsource_reason' => 'Enter the outsource printing details.']), $files, true);
            }

            $from = $locked->operationsStage();
            OperationsTaskWriter::update($locked, ['operations_status' => 'approved']);

            OperationsCorrectionRemark::query()->where('design_task_id', $locked->id)->whereIn('resolution_status', ['open', 'addressed'])
                ->update(['resolution_status' => 'resolved', 'resolved_at' => now()]);

            $version = $approvedVersion ? ' Approved file: Version '.$approvedVersion.'.' : '';

            $this->activity->log($locked, 'approval', 'review_verified', 'Final approval: all six review stages passed. Production Method: '.$locked->printingMethodLabel().'.'.$version.' Approved by '.$user->name.'.', $user, $cycle, ['from' => $from, 'to' => 'approved']);

            if ($locked->printing_method === 'outsource') {
                $this->activity->log($locked, 'approval', 'moved_to_outsource', 'Job transferred to Outsource Printing (Approved Jobs > Outsource Printing) with the vendor details and attachments.', $user, $cycle);
            } else {
                $this->activity->log($locked, 'approval', 'moved_to_print_queue', 'Job transferred to In-house Printing (Approved Jobs > In-house Printing) with the approved printing file and the Flex Ready Deadline.', $user, $cycle);
            }

            return [$locked, $cycle];
        });

        SubmissionVerified::dispatch($locked->fresh(), $cycle->fresh(), $user);

        return $cycle->fresh();
    }

    /**
     * In-house job after a successful review: the deadline can be kept or revised. The initial
     * deadline is never changed; every revision is a new history row with its reason.
     */
    public function reviseDeadline(DesignTask $task, User $user, ?string $date, ?string $time, ?string $reason): DesignTask
    {
        $this->authorize($user, $task);

        $data = ['newDeadlineDate' => $date, 'newDeadlineTime' => $time, 'deadlineReason' => $this->text($reason)];
        validator($data, [
            'newDeadlineDate' => ['required', 'date_format:Y-m-d'],
            'newDeadlineTime' => ['required', 'date_format:H:i'],
            'deadlineReason' => ['required', 'string', 'max:500'],
        ], [
            'newDeadlineDate.required' => 'Enter the revised Deadline Date.',
            'newDeadlineDate.date_format' => 'Enter a valid Deadline Date.',
            'newDeadlineTime.required' => 'Enter the revised Deadline Time.',
            'newDeadlineTime.date_format' => 'Enter a valid Deadline Time.',
            'deadlineReason.required' => 'Enter the reason for changing the deadline.',
            'deadlineReason.max' => 'The reason may not be longer than 500 characters.',
        ])->validate();

        $deadline = Carbon::createFromFormat('Y-m-d H:i', $date.' '.$time)->seconds(0);

        return DB::transaction(function () use ($task, $user, $deadline, $data) {
            $locked = $this->lockTask($task, $user);

            if ($locked->operationsStage() !== 'approved' || $locked->printing_method !== 'in_house') {
                throw ValidationException::withMessages(['newDeadlineDate' => 'The deadline can be revised here only for an approved In-house job.']);
            }

            if ($locked->flex_ready_deadline_at?->equalTo($deadline)) {
                throw ValidationException::withMessages(['newDeadlineDate' => 'The revised deadline is the same as the current deadline.']);
            }

            $previous = $locked->flex_ready_deadline_at;
            OperationsTaskWriter::update($locked, ['flex_ready_deadline_at' => $deadline]);
            $cycle = $this->currentCycle($locked);

            OperationsDeadlineHistory::query()->create([
                'design_task_id' => $locked->id,
                'review_cycle_id' => $cycle?->id,
                'kind' => 'revision',
                'previous_deadline_at' => $previous,
                'deadline_at' => $deadline,
                'reason' => $data['deadlineReason'],
                'changed_by' => $user->id,
            ]);

            $this->activity->log($locked, 'approval', 'deadline_revised', 'Flex Ready Deadline changed from '.($previous?->format('d-M-Y g:i A') ?? '-').' to '.$deadline->format('d-M-Y g:i A').'. Reason: '.$data['deadlineReason'], $user, $cycle);

            return $locked->fresh();
        });
    }

    // ---------------------------------------------------------------- History

    /**
     * Read-only timeline grouped by review cycle (Original Submission, Rework 1, ...), oldest first.
     * The original Designer submission comes from the Design Tool's own status log; everything from
     * Operations onwards from operations_activity_logs.
     *
     * @return array<int, array{cycle_no: int, label: string, entries: array<int, array>}>
     */
    /** Timeline titles of the History tab, by activity event (any other event shows its key as words). */
    public const EVENT_TITLES = [
        'head_hold' => 'Put On Hold by the Operations Head',
        'head_released' => 'Released from Hold by the Operations Head',
        'head_rejected' => 'Rejected by the Operations Head',
        'submission_opened' => 'Job opened',
        'status_yet_to_review' => 'Status changed to Yet to Review',
        'printing_method_selected' => 'Production method selected',
        'initial_deadline_recorded' => 'Printing File Deadline set',
        'outsource_details_entered' => 'Outsource printing details saved',
        'review_started' => 'Review started',
        'stage_started' => 'Stage started',
        'item_marked' => 'Checklist item marked',
        'reasons_selected' => 'Correction reasons selected',
        'remark_submitted' => 'Remark added',
        'voice_recorded' => 'Voice note recorded',
        'voice_deleted' => 'Voice note deleted',
        'stage_saved' => 'Stage completed',
        'stages_carried_over' => 'Passed stages carried over',
        'all_stages_verified' => 'All stages passed',
        'deadline_confirmed' => 'Final production details confirmed',
        'deadline_modified' => 'Final production details confirmed',
        'deadline_revised' => 'Printing File Deadline revised',
        'deadline_after_campaign' => 'Printing File Deadline after the Campaign Date',
        'outsource_details_submitted' => 'Final production details confirmed',
        'review_verified' => 'Operational approval completed',
        'moved_to_print_queue' => 'Moved to In-house Printing',
        'moved_to_outsource' => 'Moved to Outsource Printing',
        'remark_created' => 'Correction record created',
        'correction_requested' => 'Sent for rework',
        'designer_notified' => 'Designer notified',
        'rework_round_created' => 'Rework round created',
        'rework_sent_to_bd' => 'Corrected work sent to BD',
        'rework_returned_by_bd' => 'Rework sent back to the Designer by BD',
        'rework_verified_by_bd' => 'Rework verified by BD',
        'rework_resubmitted' => 'Designer resubmitted',
        'file_superseded' => 'Previous file removed from submission',
        'job_held' => 'Job put on Hold',
        'job_resumed' => 'Job resumed',
        'reset_to_new' => 'Job reset to New',
        'old_review_removed' => 'Earlier review removed',
    ];

    public function history(DesignTask $task, string $filter = 'all'): array
    {
        $filter = array_key_exists($filter, OperationsActivityLog::FILTERS) ? $filter : 'all';
        $entries = collect();

        $firstCorrection = OperationsReviewCycle::query()->where('design_task_id', $task->id)->whereNotNull('correction_requested_at')->min('correction_requested_at');

        DesignTaskStatusHistory::query()->with('changedBy:id,name,role')
            ->where('design_task_id', $task->id)
            ->whereIn('change_source', ['moved_to_operations', 'printing_attachment_added', 'printing_attachment_removed', 'wetransfer_link_added', 'wetransfer_link_edited', 'wetransfer_link_removed'])
            ->when($firstCorrection, fn ($q) => $q->where('created_at', '<=', $firstCorrection))
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->each(function (DesignTaskStatusHistory $row) use ($entries) {
                $entries->push([
                    'at' => $row->created_at,
                    'cycle_no' => 1,
                    'category' => $row->change_source === 'moved_to_operations' ? 'submission' : 'files',
                    'title' => $row->change_source === 'moved_to_operations' ? 'Designer submission received' : 'Submitted files updated',
                    'description' => $row->change_source === 'moved_to_operations'
                        ? 'Original Designer submission sent to Operations. '.$row->note
                        : (string) $row->note,
                    'user' => $row->changedBy?->name,
                    'role' => $row->changedBy?->role,
                    'stage' => null,
                    'remark_code' => null,
                    'previous_status' => null,
                    'new_status' => $row->change_source === 'moved_to_operations' ? DesignTask::OPERATIONS_WORKFLOW['received']['label'] : null,
                    'remarks' => null,
                    'sort' => 'a'.$row->id,
                ]);
            });

        OperationsActivityLog::query()->with('user:id,name')->where('design_task_id', $task->id)->orderBy('created_at')->orderBy('id')->get()
            ->each(function (OperationsActivityLog $log) use ($entries) {
                $entries->push([
                    'at' => $log->created_at,
                    'cycle_no' => (int) ($log->cycle_no ?: 1),
                    'category' => $log->category,
                    'event' => $log->event,
                    'title' => self::EVENT_TITLES[$log->event] ?? Str::headline((string) $log->event),
                    'description' => $log->description,
                    'user' => $log->user?->name,
                    'role' => $log->user_role,
                    'stage' => $log->stage_key ? ReviewChecklist::stageLabel($log->stage_key) : null,
                    'remark_code' => $log->remark_code,
                    'previous_status' => self::statusLabel($log->meta['from'] ?? null),
                    'new_status' => self::statusLabel($log->meta['to'] ?? null),
                    'remarks' => self::remarksText($log->meta['remarks'] ?? null),
                    'sort' => 'b'.str_pad((string) $log->id, 12, '0', STR_PAD_LEFT),
                ]);
            });

        $entries = $entries->filter(fn ($e) => match ($filter) {
            'designer' => $e['role'] === 'designer',
            'operations' => in_array($e['role'], ['operations', 'operations_head'], true),
            'files' => in_array($e['category'], ['files', 'submission'], true),
            'review' => in_array($e['category'], ['setup', 'review', 'correction'], true),
            'approval' => $e['category'] === 'approval',
            default => true,
        });

        return $entries
            // Latest first: newest cycle on top, newest activity first inside each cycle.
            ->sortBy(fn ($e) => [$e['cycle_no'], $e['at']?->getTimestamp() ?? 0, $e['sort']])
            ->reverse()
            ->groupBy('cycle_no')
            ->map(fn ($group, $cycleNo) => [
                'cycle_no' => (int) $cycleNo,
                'label' => OperationsReviewCycle::labelFor(max(0, (int) $cycleNo - 1)),
                'entries' => $group->values()->map(fn ($e) => [
                    ...$e,
                    'group' => OperationsActivityLog::groupOf($e['category'] ?? null, $e['event'] ?? null),
                    'role_label' => $e['role'] ? (User::ROLE_LABELS[$e['role']] ?? ucwords(str_replace('_', ' ', $e['role']))) : null,
                ])->all(),
            ])
            ->sortKeysDesc()
            ->values()
            ->all();
    }

    // ---------------------------------------------------------------- Helpers

    /** Label of an operations status key for History (null when none was recorded). */
    /** History Remarks as text: older and grouped entries keep a list (e.g. the remark codes of a rework round). */
    public static function remarksText(mixed $remarks): ?string
    {
        if (is_array($remarks)) {
            $remarks = implode(', ', array_filter(array_map(fn ($r) => is_scalar($r) ? trim((string) $r) : null, \Illuminate\Support\Arr::flatten($remarks)), fn ($r) => $r !== null && $r !== ''));
        }

        return is_scalar($remarks) && trim((string) $remarks) !== '' ? (string) $remarks : null;
    }

    public static function statusLabel(?string $status): ?string
    {
        // Keys become labels; a stored label (Operations Head history: 'Ready for Printing') is shown as it is.
        return $status === null ? null : (DesignTask::OPERATIONS_WORKFLOW[$status]['label'] ?? ($status === strtolower($status) ? ucwords(str_replace('_', ' ', $status)) : $status));
    }

    private function authorize(User $user, DesignTask $task): void
    {
        if (! $this->submissions->canReview($user, $task)) {
            throw new AuthorizationException('You are not allowed to review this job.');
        }
    }

    /** Locks the Print Job and re-checks access on the locked row. A job on Hold refuses every review action. */
    private function lockTask(DesignTask $task, User $user, bool $allowHold = false): DesignTask
    {
        $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
        $this->authorize($user, $locked);

        // The Operations Head's Hold / Reject stops every review action, the Executive's Resume included.
        if ($block = $locked->headControlBlock()) {
            throw ValidationException::withMessages(['review' => $block]);
        }

        if (! $allowHold && $locked->operationsStage() === 'hold') {
            throw ValidationException::withMessages(['review' => 'This job is on Hold. Resume it before continuing the review.']);
        }

        return $locked;
    }

    private function openCycle(DesignTask $locked, ?OperationsReviewCycle $cycle = null): OperationsReviewCycle
    {
        $cycle ??= OperationsReviewCycle::query()->where('design_task_id', $locked->id)->orderByDesc('cycle_no')->lockForUpdate()->first();

        if (! $cycle?->isOpen()) {
            throw ValidationException::withMessages(['review' => 'This review is not open. Start the review from the Overview tab, or reload the page.']);
        }

        return $cycle;
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
