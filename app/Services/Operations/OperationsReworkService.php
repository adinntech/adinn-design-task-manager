<?php

namespace App\Services\Operations;

use App\Models\DesignerHandoverItem;
use App\Models\DesignerHandoverStage;
use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReworkSubmission;
use App\Models\User;
use App\Services\TaskNotificationService;
use App\Services\TaskProgressSubmissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\Operations\OperationsTaskWriter;

/**
 * Operation Rework, after Operations sent corrections (status=rework, operations_status=correction_required):
 * Designer answers the checklist and adds the new creatives (a Progress Update) -> BD verifies (Operation Rework Review) -> Designer prepares the final file (Prepare
 * Printing File) -> back to Operations as the next review cycle. operations_status stays correction_required until that
 * last step. BD can also send the work back to the Designer (sendBackToDesigner). The Print Job ID stays the same; checklists, remarks, submissions and files of every round are kept.
 */
class OperationsReworkService
{
    public function __construct(
        private readonly OperationsActivityLogger $activity,
        private readonly TaskNotificationService $notifications,
        private readonly TaskProgressSubmissionService $progressUpdates,
    ) {}

    /** Creative version that new uploads get: 1 before the first handover, rework count + 2 while a correction is open. */
    public static function uploadVersion(DesignTask $task): int
    {
        return $task->hasOpenOperationsCorrection() ? (int) $task->operations_rework_count + 2 : 1;
    }

    /** Version Operations currently has: 1 = original submission, N = resubmission of Rework N-1. Its files are the active ones. */
    public static function submittedVersion(DesignTask $task): int
    {
        return (int) $task->operations_rework_count + 1;
    }

    public static function fileVersion(array $file): int
    {
        return max(1, (int) ($file['version'] ?? 1));
    }

    /** Rework Deadline of the open correction request (set at Return to Correction), or null. */
    public static function reworkDeadline(DesignTask $task): ?\Illuminate\Support\Carbon
    {
        if (! $task->awaitsOperationsRework()) {
            return null;
        }

        return OperationsReviewCycle::query()->where('design_task_id', $task->id)
            ->where('status', OperationsReviewCycle::STATUS_CORRECTION_REQUESTED)->orderByDesc('cycle_no')->first()?->rework_deadline_at;
    }

    /** Every remark ever sent for the Print Job (kept across cycles). @return Collection<int, OperationsCorrectionRemark> */
    public function allRemarks(DesignTask $task): Collection
    {
        return OperationsCorrectionRemark::query()->with('cycle:id,cycle_no,rework_no')->where('design_task_id', $task->id)->orderBy('sequence')->get();
    }

    /** A corrected printing file of the open rework is saved and still active. */
    public static function hasRevisedFile(DesignTask $task): bool
    {
        return self::revisedFiles($task) !== [];
    }

    /** @return list<array<string, mixed>> */
    private static function revisedFiles(DesignTask $task): array
    {
        $version = self::uploadVersion($task);

        return array_values(array_filter($task->printing_attachments ?? [], fn ($f) => self::fileVersion($f) === $version && empty($f['removed_at'])));
    }

    /**
     * Designer: sends the corrected work to BD (Operation Rework Review). Every failed checklist item must be marked
     * Corrected and the new creatives uploaded: they become a Progress Update of the task (update_type operation_rework).
     * The printing file is prepared later, after BD verified. The Operations checklist and the previous handover are kept.
     *
     * @param  array<int|string, array{corrected?: mixed, remark?: mixed}>  $answers  by correction remark id
     * @param  ?string  $uploadIds  comma-separated ids of finished uploads (purpose "rework")
     */
    public function submitForReview(DesignTask $task, User $designer, array $answers, ?string $remarks, ?string $uploadIds, int $creatives): OperationsReworkSubmission
    {
        $remarks = trim((string) $remarks);
        if (mb_strlen($remarks) > 1000) {
            throw ValidationException::withMessages(['note' => 'The remarks may not be longer than 1000 characters.']);
        }

        $submission = DB::transaction(function () use ($task, $designer, $answers, $remarks, $uploadIds, $creatives) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->canBePreparedForPrintingBy($designer)) {
                throw new AuthorizationException('You are not allowed to submit this ticket.');
            }
            if (! $locked->awaitsOperationsRework()) {
                throw ValidationException::withMessages(['resubmit' => 'This ticket is not waiting for an Operations correction. It may have been submitted already.']);
            }
            $this->assertNotStopped($locked, 'resubmit');

            $cycle = $this->openCycle($locked);
            $failed = $cycle->remarks()->get();
            $errors = [];
            foreach ($failed as $remark) {
                $text = trim((string) (is_scalar($answers[$remark->id]['remark'] ?? null) ? $answers[$remark->id]['remark'] : ''));
                if (! filter_var($answers[$remark->id]['corrected'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $errors['rework.'.$remark->id] = 'Mark this item as corrected.';
                } elseif (mb_strlen($text) > 1000) {
                    $errors['rework.'.$remark->id] = 'The remark may not be longer than 1000 characters.';
                }
            }
            if ($creatives < 1 || $creatives > (int) $locked->total_creatives) {
                $errors['creatives'] = 'Enter the number of reworked creatives (1 to '.(int) $locked->total_creatives.').';
            }
            $uploads = [];
            try {
                $uploads = $this->progressUpdates->resolveCompletedUploads($designer, $locked, $uploadIds, 'rework', 'Upload the new creative files before submitting.');
            } catch (ValidationException $e) {
                $errors['uploadIds'] = collect($e->errors())->flatten()->first();
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors + ['resubmit' => 'Mark every failed item as corrected and add the new creatives.']);
            }

            $byItem = $failed->keyBy(fn ($r) => $r->stage_key.'|'.$r->item_key);
            $checklist = array_map(fn ($stage) => [
                'key' => $stage['key'],
                'label' => $stage['label'],
                // Only the failed items are answered by the Designer; the others keep the Operations result.
                'items' => array_map(fn ($item) => [
                    'key' => $item['key'],
                    'label' => $item['label'],
                    'operations' => $item['status'],
                    'answer' => ($r = $byItem->get($stage['key'].'|'.$item['key'])) ? 'corrected' : null,
                    'remark' => $r ? (trim((string) ($answers[$r->id]['remark'] ?? '')) ?: null) : null,
                ], $stage['items']),
            ], app(OperationsReworkRecord::class)->checklist($locked, $cycle));

            $round = (int) $cycle->rework_no + 1;
            $files = $this->progressUpdates->recordOperationRework($designer, $locked, $round, $creatives, $uploads);
            $submission = OperationsReworkSubmission::query()->create([
                'design_task_id' => $locked->id,
                'review_cycle_id' => $cycle->id,
                'rework_no' => $round,
                'attempt' => (int) OperationsReworkSubmission::query()->where('review_cycle_id', $cycle->id)->max('attempt') + 1,
                'checklist' => $checklist,
                'remarks' => $remarks === '' ? null : $remarks,
                'files' => $files,
                'previous_handover' => app(DesignerSubmissionRecord::class)->for($locked),
                'submitted_by' => $designer->id,
                'submitted_at' => now(),
            ]);

            OperationsTaskWriter::update($locked, ['status' => DesignTask::STATUS_OPERATION_REWORK_REVIEW]);

            $names = implode(', ', array_column($files, 'name'));
            $this->statusRow($locked, 'rework', DesignTask::STATUS_OPERATION_REWORK_REVIEW, $designer, 'operation_rework_submitted', "Operation Rework {$round}: {$creatives} new creative(s) sent to BD for review ({$names}).");
            $this->activity->log($locked, 'rework', 'rework_sent_to_bd', "Rework {$round}: corrected by the Designer and sent to BD for verification ({$names}). {$failed->count()} failed ".Str::plural('item', $failed->count()).' marked corrected.', $designer, $cycle, [
                'meta' => ['files' => array_column($files, 'name')],
                'remarks' => $remarks !== '' ? $remarks : null,
            ]);

            return $submission;
        });

        $this->notifications->operationReworkSubmitted($task->fresh(), $designer, $submission->rework_no);

        return $submission;
    }

    /**
     * BD: verified the corrected work, so the ticket goes to the Designer's Prepare Printing File. The six-stage
     * verification starts again for the corrected files; the earlier answers are kept in the submission.
     */
    public function moveToPreparePrintingFile(DesignTask $task, User $bd): DesignTask
    {
        DB::transaction(function () use ($task, $bd) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            $this->assertBdReview($locked, $bd);

            $cycle = $this->openCycle($locked);
            $submission = $this->submissionWithBd($cycle);
            $submission->update(['verified_by' => $bd->id, 'verified_at' => now()]);

            DesignerHandoverItem::query()->where('design_task_id', $locked->id)->delete();
            DesignerHandoverStage::query()->where('design_task_id', $locked->id)->delete();

            OperationsTaskWriter::update($locked, ['status' => DesignTask::STATUS_PREPARE_PRINTING_FILE]);
            $this->statusRow($locked, DesignTask::STATUS_OPERATION_REWORK_REVIEW, DesignTask::STATUS_PREPARE_PRINTING_FILE, $bd, 'operation_rework_verified', "Operation Rework {$submission->rework_no}: verified by BD and moved to Prepare Printing File.");
            $this->activity->log($locked, 'rework', 'rework_verified_by_bd', "Rework {$submission->rework_no}: verified by BD. The Designer prepares the final printing file.", $bd, $cycle);
        });

        $fresh = $task->fresh();
        $this->notifications->movedToPreparePrintingFile($fresh, $bd);

        return $fresh;
    }

    /**
     * BD: the correction is not right, so the ticket returns to the Designer (Operation Rework) with the reason. The
     * submission stays as history; the Designer answers the failed items again and adds new creatives.
     */
    public function sendBackToDesigner(DesignTask $task, User $bd, string $reason): DesignTask
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages(['return_reason' => $reason === '' ? 'Tell the Designer what is still wrong.' : 'The reason may not be longer than 1000 characters.']);
        }

        DB::transaction(function () use ($task, $bd, $reason) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertBdReview($locked, $bd);

            $cycle = $this->openCycle($locked);
            $submission = $this->submissionWithBd($cycle);
            $submission->update(['returned_by' => $bd->id, 'returned_at' => now(), 'return_reason' => $reason]);

            OperationsTaskWriter::update($locked, ['status' => 'rework']);
            $this->statusRow($locked, DesignTask::STATUS_OPERATION_REWORK_REVIEW, 'rework', $bd, 'operation_rework_returned', "Operation Rework {$submission->rework_no}: sent back to the Designer by BD. Reason: {$reason}");
            $this->activity->log($locked, 'rework', 'rework_returned_by_bd', "Rework {$submission->rework_no}: BD sent the corrected work back to the Designer.", $bd, $cycle, ['remarks' => $reason]);
        });

        $fresh = $task->fresh();
        $this->notifications->operationReworkReturned($fresh, $bd, $reason);

        return $fresh;
    }

    /**
     * The handover after a rework, called by OperationsHandoverService inside its transaction (row locked, all of its
     * checks done): the job returns to Operations as Resubmitted and the next review cycle is opened.
     *
     * @param  array<string, mixed>  $details  Print Details columns
     */
    public function handBack(DesignTask $locked, User $designer, array $details): OperationsReviewCycle
    {
        $this->assertNotStopped($locked, 'handover');

        $files = self::revisedFiles($locked);
        if ($files === []) {
            throw ValidationException::withMessages(['uploadIds' => 'Upload the corrected printing file.', 'handover' => 'Upload the corrected printing file before moving this ticket to Operations.']);
        }

        $current = $this->openCycle($locked);
        $submission = OperationsReworkSubmission::query()->where('review_cycle_id', $current->id)->whereNotNull('verified_at')->first();
        if ($submission === null) {
            throw ValidationException::withMessages(['handover' => 'BD has not verified this Operation Rework yet.']);
        }

        OperationsCorrectionRemark::query()->where('review_cycle_id', $current->id)->where('resolution_status', 'open')
            ->update(['resolution_status' => 'addressed']);

        $version = self::uploadVersion($locked);
        $reworkNo = (int) $locked->operations_rework_count + 1;
        OperationsTaskWriter::update($locked, [
            'status' => 'completed',
            'operations_status' => 'resubmitted',
            'operations_rework_count' => $reworkNo,
        ] + $details);

        $next = OperationsReviewCycle::query()->create([
            'design_task_id' => $locked->id,
            'cycle_no' => $current->cycle_no + 1,
            'rework_no' => $reworkNo,
            'status' => OperationsReviewCycle::STATUS_PENDING,
            'printing_method' => $locked->printing_method,
            'resubmitted_by' => $designer->id,
            'resubmitted_at' => now(),
            'resubmission_note' => $submission->remarks,
        ]);

        // to_status=completed keeps the ticket in the Designer's Completed column (see OperationsHandoverService).
        $this->statusRow($locked, DesignTask::STATUS_PREPARE_PRINTING_FILE, 'completed', $designer, 'operations_rework_resubmitted', "Resubmitted to Operations after corrections (Rework {$reworkNo}, creative Version {$version}). Designer verification: 6 of 6 stages verified.");

        $names = array_column($files, 'name');
        $this->activity->log($locked, 'rework', 'rework_resubmitted', "Job resubmitted by the Designer: Rework {$reworkNo} with creative Version {$version} (".implode(', ', $names).'). Rework count: '.$reworkNo.'. Previous versions are kept.'.($submission->remarks ? ' Note: '.Str::limit($submission->remarks, 500) : ''), $designer, $next, [
            'meta' => ['version' => $version, 'files' => $names],
            'from' => 'correction_required',
            'to' => 'resubmitted',
            'remarks' => $submission->remarks,
        ]);

        return $next;
    }

    private function openCycle(DesignTask $locked): OperationsReviewCycle
    {
        return OperationsReviewCycle::query()->where('design_task_id', $locked->id)
            ->where('status', OperationsReviewCycle::STATUS_CORRECTION_REQUESTED)->orderByDesc('cycle_no')->lockForUpdate()->firstOrFail();
    }

    /** The submission BD has to answer: neither verified nor sent back yet. */
    private function submissionWithBd(OperationsReviewCycle $cycle): OperationsReworkSubmission
    {
        return OperationsReworkSubmission::query()->where('review_cycle_id', $cycle->id)
            ->whereNull('verified_at')->whereNull('returned_at')->orderByDesc('attempt')->lockForUpdate()->firstOrFail();
    }

    private function assertBdReview(DesignTask $locked, User $bd): void
    {
        if ($bd->role !== 'bd' || (int) $locked->assigned_by !== (int) $bd->id) {
            throw new AuthorizationException('You are not allowed to verify this ticket.');
        }
        if ($locked->status !== DesignTask::STATUS_OPERATION_REWORK_REVIEW) {
            throw ValidationException::withMessages(['rework_review' => 'This ticket is not in Operation Rework Review. It may have been moved already.']);
        }
        $this->assertNotStopped($locked, 'rework_review');
    }

    /** Operations Head Hold / Abort: the job cannot move on. */
    private function assertNotStopped(DesignTask $locked, string $field): void
    {
        if ($block = $locked->headControlBlock()) {
            throw ValidationException::withMessages([$field => $block]);
        }
    }

    private function statusRow(DesignTask $task, string $from, string $to, User $by, string $source, string $note): void
    {
        DesignTaskStatusHistory::query()->create([
            'design_task_id' => $task->id, 'from_status' => $from, 'to_status' => $to,
            'changed_by' => $by->id, 'change_source' => $source, 'note' => Str::limit($note, 990),
        ]);
    }
}
