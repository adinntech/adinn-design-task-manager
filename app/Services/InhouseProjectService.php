<?php

namespace App\Services;

use App\Models\DesignTask;
use App\Models\DesignTaskStatusHistory;
use App\Models\User;
use App\Notifications\InhouseProjectNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Printing\PrintingNotifier;
use App\Models\InhouseReviewRemark;
use App\Support\Operations\ReviewChecklist;
use App\Support\Operations\OperationsTaskWriter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * In-house Projects. Every In-house task (task_category = in_house) needs the Designer Head's approval
 * before it reaches the designer's Kanban:
 *  - created by BD: straight to the Head (status pending_head_approval);
 *  - created by a Designer: BD confirms it first (pending_bd_approval), then it goes to the Head.
 * Approve: the task becomes a New Assignment (assigned_tasks) of its designer. Reject (before any work)
 * and Abort (an approved task whose work has started, before it reaches Operations) close it, with a
 * reason. Every change is locked, checked again under the lock and written to the status history.
 *
 * Team scope (as on the Head's task pages): a Designer Head sees and decides the projects of the
 * designers in their team, and also those whose designer has no Designer Head, so none is left waiting.
 */
class InhouseProjectService
{
    public const STAGES = [
        'pending' => 'Waiting for Approval',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'completed' => 'Completed',
        'aborted' => 'Aborted',
    ];

    /** Columns that send a new In-house task to the Designer Head instead of the designer. */
    public static function pendingColumns(): array
    {
        return ['status' => DesignTask::STATUS_PENDING_HEAD_APPROVAL, 'dh_approval_status' => 'pending', 'dh_decided_by' => null, 'dh_decided_at' => null, 'dh_reason' => null];
    }

    /** Tell the designer's Designer Head (every active Head when the designer has none) that it is waiting. */
    public function submitted(DesignTask $task, User $actor): void
    {
        $headId = User::query()->whereKey($task->designer_id)->value('designer_head_id');
        User::query()->where('role', 'designer_head')->where('is_active', true)->when($headId, fn ($q) => $q->whereKey($headId))->get()
            ->each(fn (User $head) => $this->send($head, new InhouseProjectNotification($task, 'submitted', $actor)));
    }

    public function approve(DesignTask $task, User $head): DesignTask
    {
        $this->authorize($head);
        $approved = DB::transaction(function () use ($task, $head) {
            $locked = $this->locked($task, $head);
            if ($locked->status !== DesignTask::STATUS_PENDING_HEAD_APPROVAL) {
                $this->fail('This In-house project is not waiting for approval any more.');
            }
            $locked->update(['status' => 'assigned_tasks', 'assigned_at' => now(), 'dh_approval_status' => 'approved', 'dh_decided_by' => $head->id, 'dh_decided_at' => now(), 'dh_reason' => null]);
            $this->history($locked, DesignTask::STATUS_PENDING_HEAD_APPROVAL, 'assigned_tasks', $head, 'designer_head_approved', 'In-house project approved by the Designer Head.');

            return $locked->fresh();
        });

        // The designer gets it as a New Assignment, exactly like an assigned task.
        $designer = User::find($approved->designer_id);
        if ($designer) {
            app(TaskNotificationService::class)->taskAssigned($approved, User::find($approved->assigned_by) ?? $head, $designer);
        }
        $this->tellCreator($approved, 'approved', $head);

        return $approved;
    }

    public function reject(DesignTask $task, User $head, ?string $reason): DesignTask
    {
        $this->authorize($head);
        $reason = $this->reason($reason, 'rejecting');
        $rejected = DB::transaction(function () use ($task, $head, $reason) {
            $locked = $this->locked($task, $head);
            if ($locked->status !== DesignTask::STATUS_PENDING_HEAD_APPROVAL) {
                $this->fail('Only a project waiting for approval can be rejected. An approved project in progress can be aborted.');
            }
            $locked->update(['status' => DesignTask::STATUS_HEAD_REJECTED, 'dh_approval_status' => 'rejected', 'dh_decided_by' => $head->id, 'dh_decided_at' => now(), 'dh_reason' => $reason]);
            $this->history($locked, DesignTask::STATUS_PENDING_HEAD_APPROVAL, DesignTask::STATUS_HEAD_REJECTED, $head, 'designer_head_rejected', $reason);

            return $locked->fresh();
        });
        $this->tellCreator($rejected, 'rejected', $head, $reason);

        return $rejected;
    }

    public function abort(DesignTask $task, User $head, ?string $reason): DesignTask
    {
        $this->authorize($head);
        $reason = $this->reason($reason, 'aborting');
        $from = null;
        $aborted = DB::transaction(function () use ($task, $head, $reason, &$from) {
            $locked = $this->locked($task, $head);
            if (! self::canAbort($locked)) {
                $this->fail('Only an approved project still in design work can be aborted (not one that is completed or with Operations).');
            }
            $from = $locked->status;
            $locked->update(['status' => DesignTask::STATUS_HEAD_ABORTED, 'dh_approval_status' => 'aborted', 'dh_decided_by' => $head->id, 'dh_decided_at' => now(), 'dh_reason' => $reason]);
            $this->history($locked, $from, DesignTask::STATUS_HEAD_ABORTED, $head, 'designer_head_aborted', $reason);

            return $locked->fresh();
        });

        // The designer's board drops it; the designer and the creator are told why.
        $designer = User::find($aborted->designer_id);
        if ($designer) {
            $this->send($designer, new InhouseProjectNotification($aborted, 'aborted', $head, $reason));
            app(TaskNotificationService::class)->designerUnassigned($designer->id);
        }
        $this->tellCreator($aborted, 'aborted', $head, $reason, $designer?->id);

        return $aborted;
    }

    /** Approved, work started or not, and still in design work: not completed and not with Operations. */
    public static function canAbort(DesignTask $task): bool
    {
        return $task->task_category === 'in_house' && $task->dh_approval_status === 'approved'
            && ! in_array($task->status, ['completed', DesignTask::STATUS_OPERATIONS, DesignTask::STATUS_HEAD_REJECTED, DesignTask::STATUS_HEAD_ABORTED], true)
            && $task->operations_status === null;
    }

    /** Stage shown on the page: Completed = approved and printed (Printing completed). */
    public static function stageOf(DesignTask $task): string
    {
        $printed = $task->relationLoaded('printingAllocations')
            ? $task->printingAllocations->contains(fn ($a) => $a->status === 'completed')
            : $task->printingAllocations()->live()->where('status', 'completed')->exists();

        return match (true) {
            $task->dh_approval_status === 'approved' && $printed => 'completed',
            in_array($task->dh_approval_status, ['pending', 'approved', 'rejected', 'aborted'], true) => $task->dh_approval_status,
            default => 'pending',
        };
    }

    /** The person who created the In-house task: the Designer (when BD had to confirm it) or the BD. */
    public static function creatorOf(DesignTask $task): ?User
    {
        return $task->bd_approval_status !== null ? $task->designer : $task->assigner;
    }

    public function projects(User $head, string $stage, string $search): LengthAwarePaginator
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        return $this->stageQuery($head, $stage)
            ->with(['assigner:id,name', 'designer:id,name,designer_head_id', 'printingAllocations' => fn ($q) => $q->live()])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('task_id', 'like', $like)->orWhere('task_name', 'like', $like)))
            // Waiting for approval first, then the newest.
            ->orderByRaw("case when dh_approval_status = 'pending' then 0 else 1 end")
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20)->withQueryString();
    }

    /**
     * One project's Overview for the Head: the task, who created / confirmed / decided it, its files and its
     * status timeline. Only the projects listed on the Head's In-house Projects page open (404 otherwise).
     *
     * @return array{task: DesignTask, stage: string, creator: ?User, bd: ?User, decider: ?User, files: list<array{name: string, url: string, ext: string}>, history: \Illuminate\Support\Collection, canAbort: bool, ownTeam: bool}
     */
    public function overview(DesignTask $task, User $head): array
    {
        $this->authorize($head);
        $task = $this->stageQuery($head, '')->whereKey($task->id)
            ->with(['assigner:id,name,role', 'designer:id,name,designer_head_id', 'printingAllocations' => fn ($q) => $q->live()])
            ->first() ?? abort(404);
        $people = User::query()->whereIn('id', array_filter([$task->bd_decided_by, $task->dh_decided_by]))->get(['id', 'name'])->keyBy('id');

        $files = [];
        foreach ((array) ($task->requirements ?? []) as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            $value = (array) $value; // one file is a plain path
            array_walk_recursive($value, function ($path) use (&$files) {
                if (is_string($path) && str_contains($path, '/') && pathinfo($path, PATHINFO_EXTENSION) !== '' && ! filter_var($path, FILTER_VALIDATE_URL)) {
                    $files[] = ['name' => basename($path), 'url' => Storage::disk('spaces')->url($path), 'ext' => Str::upper(pathinfo($path, PATHINFO_EXTENSION))];
                }
            });
        }

        return [
            'task' => $task,
            'stage' => self::stageOf($task),
            'creator' => self::creatorOf($task),
            'bd' => $task->bd_approval_status !== null ? ($people[$task->bd_decided_by] ?? $task->assigner) : null,
            'decider' => $people[$task->dh_decided_by] ?? null,
            'files' => $files,
            'history' => DesignTaskStatusHistory::query()->with('changedBy:id,name')->where('design_task_id', $task->id)->oldest()->oldest('id')->get(),
            'rounds' => InhouseReviewRemark::query()->where('design_task_id', $task->id)->orderBy('id')->get()->groupBy('review_no'),
            'canAbort' => self::canAbort($task),
            'ownTeam' => (int) $task->designer?->designer_head_id === (int) $head->id,
        ];
    }

    /** @return array<string, array{sq_ft: float, jobs: int}> total, approved, rejected, completed, aborted (and pending) */
    public function cards(User $head): array
    {
        $out = [];
        foreach (['total', 'pending', 'approved', 'rejected', 'completed', 'aborted'] as $stage) {
            $q = $this->stageQuery($head, $stage === 'total' ? '' : $stage);
            $out[$stage] = ['sq_ft' => round((float) (clone $q)->sum('inhouse_sq_ft'), 2), 'jobs' => $q->count()];
        }

        return $out;
    }

    /** In-house tasks that went to the Designer Head (a designer-created one only once BD confirmed it). */
    private function stageQuery(User $head, string $stage): Builder
    {
        $printed = fn ($q) => $q->live()->where('status', 'completed');

        return DesignTask::query()->where('task_category', 'in_house')->whereNotNull('dh_approval_status')
            ->whereIn('designer_id', User::query()->select('id')->where(fn ($q) => $q->where('designer_head_id', $head->id)->orWhereNull('designer_head_id')))
            ->when(in_array($stage, ['pending', 'rejected', 'aborted'], true), fn ($q) => $q->where('dh_approval_status', $stage))
            ->when($stage === 'approved', fn ($q) => $q->where('dh_approval_status', 'approved'))
            ->when($stage === 'completed', fn ($q) => $q->where('dh_approval_status', 'approved')->whereHas('printingAllocations', $printed));
    }

    private function locked(DesignTask $task, User $head): DesignTask
    {
        $locked = DesignTask::query()->lockForUpdate()->whereKey($task->id)->where('task_category', 'in_house')->first();
        if (! $locked) {
            $this->fail('This is not an In-house project.');
        }
        $headId = User::query()->whereKey($locked->designer_id)->value('designer_head_id');
        if ($headId !== null && (int) $headId !== (int) $head->id) {
            throw new AuthorizationException('This In-house project belongs to another Designer Head\'s team.');
        }

        return $locked;
    }

    /** The Designer sent the printing files (OperationsHandoverService::sendToBd): the BD who owns the job reviews it. */
    public function sentToBd(DesignTask $task, User $designer): void
    {
        $bd = User::query()->whereKey($task->assigned_by)->first();
        if ($bd) {
            $this->send($bd, new InhouseProjectNotification($task, 'sent_to_bd', $designer));
        }
    }

    /**
     * BD's Review of an In-house job the Designer sent: the job (own, in Review) and the Designer's six verification
     * stages with their items. 404 for anything else, so a BD never opens another BD's job.
     *
     * @return array{task: DesignTask, stages: array, states: array, files: array, rows: array}
     */
    public function review(DesignTask $task, User $bd): array
    {
        $task = $this->bdJob($task, $bd, false);

        return [
            'task' => $task,
            // BD checks with the Operations Job Review checklist (six stages, ✓ / ✕, correction reasons, remarks).
            'stages' => ReviewChecklist::STAGES,
            'states' => app(DesignerHandoverChecklistService::class)->states($task),
            'files' => array_values($task->printing_attachments ?? []),
            'rows' => array_values((array) ($task->print_detail_rows ?? [])),
            'links' => array_values($task->wetransfer_links ?? []),
            'inReview' => $task->status === DesignTask::STATUS_INHOUSE_PRINT_REVIEW,
            'remarks' => InhouseReviewRemark::query()->with('creator:id,name')->where('design_task_id', $task->id)->orderByDesc('review_no')->orderBy('id')->get(),
            'carried' => self::carried($task),
            'history' => DesignTaskStatusHistory::query()->with('changedBy:id,name')->where('design_task_id', $task->id)->oldest()->oldest('id')->get(),
        ];
    }

    /** One printing file of BD's own In-house job, for the Review page. @return array{disk: string, path: string, name: string} */
    public function reviewFile(DesignTask $task, User $bd, int $index): array
    {
        $file = array_values($this->bdJob($task, $bd, false)->printing_attachments ?? [])[$index] ?? null;
        abort_if(! is_array($file) || empty($file['path']), 404);

        return ['disk' => $file['disk'] ?? 'spaces', 'path' => $file['path'], 'name' => (string) ($file['name'] ?? basename($file['path']))];
    }

    /**
     * Approve Job (Move to Print File): BD marked every item of the six Operations checklist stages ✓; the job goes
     * straight to the Printing Manager's Incoming with BD's Print File Ready deadline (an approved In-house printing
     * job, no Operations review). Locked, checked again under the lock and written to the status history.
     *
     * @param  array<string, array<string, string>>  $results  stage => item => passed|failed
     */
    public function moveToPrint(DesignTask $task, User $bd, array $results, ?string $deadline): DesignTask
    {
        $this->bdJob($task, $bd, false);
        if ($this->evaluate($results, [], array_fill_keys(ReviewChecklist::stageKeys(), '-'), self::carried($task)) !== []) {
            $this->fail('Approve is not available: items are marked ✕. Return the job to correction instead.', 'checklist');
        }
        $deadlineAt = $this->deadline($deadline);

        $moved = DB::transaction(function () use ($task, $bd, $deadlineAt) {
            $locked = DesignTask::query()->lockForUpdate()->whereKey($task->id)->first() ?? abort(404);
            $this->bdJob($locked, $bd, true);
            if ($locked->status !== DesignTask::STATUS_INHOUSE_PRINT_REVIEW) {
                $this->fail('This job is not waiting for your review. It may have been moved to Print File already.');
            }
            if (! app(DesignerHandoverChecklistService::class)->isComplete($locked)) {
                $this->fail('The Designer\'s verification is not complete. Send it back to the Designer.');
            }
            if (($locked->printing_attachments ?? []) === []) {
                $this->fail('This job has no printing file.');
            }

            OperationsTaskWriter::update($locked, [
                'status' => 'completed',
                'operations_status' => 'approved',
                'printing_method' => 'in_house',
                // Print File Ready deadline: set by BD (no Operations for an In-house project).
                'flex_ready_deadline_at' => $deadlineAt,
                'print_id' => $locked->print_id ?: IncomingSubmissionService::printId((string) $locked->task_id),
                'operations_handed_over_at' => now(),
                'operations_handed_over_by' => $bd->id,
            ]);
            $this->history($locked, DesignTask::STATUS_INHOUSE_PRINT_REVIEW, 'completed', $bd, 'inhouse_moved_to_print_file',
                'In-house project checked by BD (all six checklist stages passed) and moved to Print File with the deadline '.$deadlineAt->format('d M Y, h:i A').'. Sent to the Printing Manager\'s Incoming.');

            return $locked;
        });

        $moved->loadMissing('designer');
        if ($moved->designer) {
            $this->send($moved->designer, new InhouseProjectNotification($moved, 'sent_to_print', $bd));
        }
        app(PrintingNotifier::class)->inhouseFromBd($moved, $bd);

        return $moved;
    }

    /**
     * Return to Correction: BD marked at least one checklist item ✕ (the Operations Job Review checklist). Every
     * crossed item is saved with its correction reason and the stage remark (new rows, never changed), and the job
     * goes to BD Rework; the Designer fixes the printing files and moves it to BD again.
     *
     * @param  array<string, array<string, string>>  $results  stage => item => passed|failed
     * @param  array<string, array<int, string>>  $reasons  stage => correction reason keys
     * @param  array<string, string>  $remarks  stage => written remark
     */
    public function sendBack(DesignTask $task, User $bd, array $results, array $reasons, array $remarks): DesignTask
    {
        $this->bdJob($task, $bd, false);
        $rows = $this->evaluate($results, $reasons, $remarks, self::carried($task));
        if ($rows === []) {
            $this->fail('Mark at least one item ✕ to return the job to correction.', 'correction');
        }

        $returned = DB::transaction(function () use ($task, $bd, $rows) {
            $locked = DesignTask::query()->lockForUpdate()->whereKey($task->id)->first() ?? abort(404);
            $this->bdJob($locked, $bd, true);
            if ($locked->status !== DesignTask::STATUS_INHOUSE_PRINT_REVIEW) {
                $this->fail('This job is not waiting for your review. It may have been moved already.');
            }

            $reviewNo = (int) InhouseReviewRemark::query()->where('design_task_id', $locked->id)->max('review_no') + 1;
            foreach ($rows as $row) {
                InhouseReviewRemark::query()->create($row + ['design_task_id' => $locked->id, 'review_no' => $reviewNo, 'created_by' => $bd->id, 'created_at' => now()]);
            }
            OperationsTaskWriter::update($locked, ['status' => DesignTask::STATUS_INHOUSE_PRINT_REWORK]);
            $this->history($locked, DesignTask::STATUS_INHOUSE_PRINT_REVIEW, DesignTask::STATUS_INHOUSE_PRINT_REWORK, $bd, 'inhouse_print_rework',
                'BD returned the printing files to correction ('.count($rows).' '.(count($rows) === 1 ? 'item' : 'items').'): '.collect($rows)->map(fn ($r) => rtrim($r['item_label'], '.').' - '.$r['issue'])->implode('; '));

            return $locked;
        });

        $returned->loadMissing('designer');
        if ($returned->designer) {
            $this->send($returned->designer, new InhouseProjectNotification($returned, 'print_rework', $bd, collect($rows)->pluck('issue')->unique()->implode('; ')));
        }

        return $returned;
    }

    /**
     * Checks BD's checklist exactly as the Operations Job Review does: every item of all six stages is marked ✓ or
     * ✕; a stage with a ✕ needs a written remark and keeps the reasons of its crossed items (extra reasons of the
     * stage may be added). Returns one row per crossed item (empty when everything passed).
     *
     * @return array<int, array{stage_key: string, item_key: string, item_label: string, issue: string, instruction: string}>
     */
    private function evaluate(array $results, array $reasons, array $remarks, array $carried = []): array
    {
        // Items that passed in the last review stay Passed: BD checks only the items returned to correction.
        foreach ($carried as $stage => $items) {
            foreach ($items as $item) {
                $results[$stage][$item] = 'passed';
            }
        }
        $rows = [];
        $errors = [];
        $unmarked = 0;
        foreach (ReviewChecklist::STAGES as $stage => $definition) {
            $stageResults = is_array($results[$stage] ?? null) ? $results[$stage] : [];
            $failed = [];
            foreach (array_keys($definition['items']) as $item) {
                $value = $stageResults[$item] ?? null;
                if (! in_array($value, ['passed', 'failed'], true)) {
                    $unmarked++;
                } elseif ($value === 'failed') {
                    $failed[] = $item;
                }
            }
            if ($failed === []) {
                continue;
            }

            $remark = trim((string) (is_string($remarks[$stage] ?? null) ? $remarks[$stage] : ''));
            if ($remark === '') {
                $errors["remarks.$stage"] = ReviewChecklist::stageLabel($stage).': a written remark is required because an item is marked ✕.';

                continue;
            }
            if (mb_strlen($remark) > 2000) {
                $errors["remarks.$stage"] = ReviewChecklist::stageLabel($stage).': the remark can be at most 2000 characters.';

                continue;
            }

            // The reasons of the crossed items are always kept; any other reason of the stage may be added.
            $chosen = array_values(array_intersect(array_map('strval', array_filter((array) ($reasons[$stage] ?? []), 'is_string')), array_keys(ReviewChecklist::reasons($stage))));
            $auto = array_values(array_filter(array_map(fn ($item) => ReviewChecklist::reasonFor($stage, $item), $failed)));
            $extra = array_values(array_diff($chosen, $auto));
            foreach ($failed as $i => $item) {
                $labels = array_filter([ReviewChecklist::reasonLabel($stage, ReviewChecklist::reasonFor($stage, $item))]);
                if ($i === 0) {
                    $labels = array_merge($labels, array_map(fn ($r) => ReviewChecklist::reasonLabel($stage, $r), $extra));
                }
                $rows[] = ['stage_key' => $stage, 'item_key' => $item, 'item_label' => ReviewChecklist::itemLabel($stage, $item), 'issue' => implode('; ', array_unique($labels)) ?: 'Correction required', 'instruction' => $remark];
            }
        }
        if ($unmarked > 0) {
            $errors = ['results' => 'Mark every item with ✓ or ✕ in all six stages ('.$unmarked.' left).'] + $errors;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $rows;
    }

    /**
     * Items that passed in BD's last review, per stage. After a Return to Correction, the next review checks only
     * the items marked ✕ last time; the others are kept as Passed (as in the Operations rework review).
     *
     * @return array<string, array<int, string>>
     */
    public static function carried(DesignTask $task): array
    {
        $last = InhouseReviewRemark::query()->where('design_task_id', $task->id)->max('review_no');
        if (! $last) {
            return [];
        }
        $failed = InhouseReviewRemark::query()->where('design_task_id', $task->id)->where('review_no', $last)->get(['stage_key', 'item_key'])
            ->map(fn ($r) => $r->stage_key.'.'.$r->item_key)->all();
        $out = [];
        foreach (ReviewChecklist::STAGES as $stage => $def) {
            $out[$stage] = array_values(array_filter(array_keys($def['items']), fn ($item) => ! in_array("$stage.$item", $failed, true)));
        }

        return $out;
    }

    /** BD's open rework remarks the Designer has to fix (latest review). */
    public static function openRemarks(DesignTask $task): \Illuminate\Support\Collection
    {
        return InhouseReviewRemark::query()->with('creator:id,name')->where('design_task_id', $task->id)->whereNull('resolved_at')->orderBy('id')->get();
    }

    /** Print File Ready deadline set by BD at Move to Print File: required, in the future, within 60 days. */
    private function deadline(?string $value): \Illuminate\Support\Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            $this->fail('Select the Print File Ready deadline (date and time).', 'deadline');
        }
        try {
            $at = \Illuminate\Support\Carbon::parse($value);
        } catch (Throwable) {
            $this->fail('Enter a valid date and time for the deadline.', 'deadline');
        }
        if ($at->lte(now())) {
            $this->fail('The deadline must be later than now.', 'deadline');
        }
        if ($at->gt(now()->addDays(60))) {
            $this->fail('The deadline can be at most 60 days ahead.', 'deadline');
        }

        return $at;
    }

    /** BD's own Designer-Head-approved In-house job (404 for another BD's job or any other task). */
    private function bdJob(DesignTask $task, User $bd, bool $locked): DesignTask
    {
        if ($bd->role !== 'bd' || ! $bd->is_active) {
            throw new AuthorizationException('Only BD reviews In-house projects.');
        }
        $job = $locked ? $task : DesignTask::query()->managedInhouse()->with(['designer:id,name', 'assigner:id,name'])->whereKey($task->id)->first();
        abort_if($job === null || ! $job->isManagedInhouse() || (int) $job->assigned_by !== (int) $bd->id, 404);

        return $job;
    }

    private function history(DesignTask $task, ?string $from, string $to, User $by, string $source, string $note): void
    {
        DesignTaskStatusHistory::create(['design_task_id' => $task->id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $by->id, 'change_source' => $source, 'note' => $note]);
    }

    private function tellCreator(DesignTask $task, string $event, User $head, ?string $reason = null, ?int $skip = null): void
    {
        $creator = self::creatorOf($task);
        if ($creator && $creator->id !== $head->id && $creator->id !== $skip) {
            $this->send($creator, new InhouseProjectNotification($task, $event, $head, $reason));
        }
    }

    private function reason(?string $reason, string $action): string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            $this->fail('Enter the reason for '.$action.' this project.', 'reason');
        }
        if (mb_strlen($reason) > 2000) {
            $this->fail('The reason can be at most 2000 characters.', 'reason');
        }

        return $reason;
    }

    private function authorize(User $user): void
    {
        if ($user->role !== 'designer_head' || ! $user->is_active) {
            throw new AuthorizationException('Only the Designer Head can decide In-house projects.');
        }
    }

    private function send(User $user, InhouseProjectNotification $notification): void
    {
        try {
            $user->notify($notification);
        } catch (Throwable $e) {
            Log::warning('In-house project notification failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    private function fail(string $message, string $key = 'project'): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
