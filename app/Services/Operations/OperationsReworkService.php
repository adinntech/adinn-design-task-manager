<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\TaskNotificationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\Operations\OperationsTaskWriter;

/**
 * The Designer's side of a Screen 03 correction. The ticket sits in the Designer's Rework column
 * (status=rework, operations_status=correction_required); the Designer uploads the revised files on
 * the ticket's Operations tab (a new creative version, older versions are kept) and resubmits. The
 * Print Job ID stays the same, the rework count goes up and the next review cycle is opened.
 */
class OperationsReworkService
{
    public function __construct(
        private readonly OperationsActivityLogger $activity,
        private readonly TaskNotificationService $notifications,
    ) {}

    /** Creative version that new uploads get: 1 before the first handover, rework count + 2 during a correction. */
    public static function uploadVersion(DesignTask $task): int
    {
        return $task->awaitsOperationsRework() ? (int) $task->operations_rework_count + 2 : 1;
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

    /** The open correction remarks the Designer has to fix (latest correction request). @return Collection<int, OperationsCorrectionRemark> */
    public function openRemarks(DesignTask $task): Collection
    {
        $cycle = OperationsReviewCycle::query()->where('design_task_id', $task->id)
            ->where('status', OperationsReviewCycle::STATUS_CORRECTION_REQUESTED)->orderByDesc('cycle_no')->first();

        return $cycle ? $cycle->remarks()->with('creator:id,name')->get() : collect();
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

    public function resubmit(DesignTask $task, User $designer, ?string $note = null): DesignTask
    {
        $note = trim((string) $note);

        if (mb_strlen($note) > 1000) {
            throw ValidationException::withMessages(['resubmitNote' => 'The note may not be longer than 1000 characters.']);
        }

        $cycle = DB::transaction(function () use ($task, $designer, $note) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

            if (! $locked->canBePreparedForPrintingBy($designer)) {
                throw new AuthorizationException('You are not allowed to resubmit this ticket.');
            }

            if (! $locked->awaitsOperationsRework()) {
                throw ValidationException::withMessages(['resubmit' => 'This ticket is not waiting for an Operations correction. It may have been resubmitted already.']);
            }

            // Operations Head Hold / Reject: the job cannot move on.
            if ($block = $locked->headControlBlock()) {
                throw ValidationException::withMessages(['resubmit' => $block]);
            }

            $version = self::uploadVersion($locked);
            $newFiles = collect($locked->printing_attachments ?? [])->filter(fn ($f) => self::fileVersion($f) === $version);

            if ($newFiles->isEmpty()) {
                throw ValidationException::withMessages(['uploadIds' => "Upload the revised creative file (Version {$version}) before resubmitting."]);
            }

            $current = OperationsReviewCycle::query()->where('design_task_id', $locked->id)->orderByDesc('cycle_no')->lockForUpdate()->firstOrFail();

            OperationsCorrectionRemark::query()->where('review_cycle_id', $current->id)->where('resolution_status', 'open')
                ->update(['resolution_status' => 'addressed']);

            $reworkNo = (int) $locked->operations_rework_count + 1;
            OperationsTaskWriter::update($locked, [
                'status' => 'completed',
                'operations_status' => 'resubmitted',
                'operations_rework_count' => $reworkNo,
            ]);

            $next = OperationsReviewCycle::query()->create([
                'design_task_id' => $locked->id,
                'cycle_no' => $current->cycle_no + 1,
                'rework_no' => $reworkNo,
                'status' => OperationsReviewCycle::STATUS_PENDING,
                'printing_method' => $locked->printing_method,
                'resubmitted_by' => $designer->id,
                'resubmitted_at' => now(),
                'resubmission_note' => $note === '' ? null : $note,
            ]);

            // to_status=completed keeps the ticket in the Designer's Completed column (see OperationsHandoverService).
            DesignTaskStatusHistory::query()->create([
                'design_task_id' => $locked->id,
                'from_status' => 'rework',
                'to_status' => 'completed',
                'changed_by' => $designer->id,
                'change_source' => 'operations_rework_resubmitted',
                'note' => "Resubmitted to Operations after corrections (Rework {$reworkNo}, creative Version {$version}).",
            ]);

            $this->activity->log($locked, 'rework', 'rework_resubmitted', "Job resubmitted by the Designer: Rework {$reworkNo} with creative Version {$version} (".$newFiles->pluck('name')->join(', ').'). Rework count: '.$reworkNo.'. Previous versions are kept.'.($note !== '' ? ' Note: '.Str::limit($note, 500) : ''), $designer, $next, [
                'meta' => ['version' => $version, 'files' => $newFiles->pluck('name')->values()->all()],
                'from' => 'correction_required',
                'to' => 'resubmitted',
                'remarks' => $note !== '' ? $note : null,
            ]);

            return $next;
        });

        $fresh = $task->fresh();
        $this->notifications->operationsReworkResubmitted($fresh, $designer, $cycle->rework_no);

        return $fresh;
    }
}
