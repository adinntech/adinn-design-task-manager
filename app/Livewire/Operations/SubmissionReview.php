<?php

namespace App\Livewire\Operations;

use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsCorrectionRemark;
use App\Models\OperationsDeadlineHistory;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\OperationsReviewStage;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\SubmissionOverview;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Operational Team -> Job Review (reached from Submission Job > View; tabs Overview, History and,
 * once a correction was sent, Rework Details).
 * The page only holds form state; every read goes through IncomingSubmissionService (vertical scope)
 * and every write through SubmissionReviewService, which re-checks access and state under a row lock.
 *
 * Flow: Overview > Start Review > the six-stage review workspace opens at the top of the Overview tab.
 * Each item is marked with a tick or a cross; Stage 6 ends with Approve Job (every item ticked: the
 * popup asks In-house or Outsource, then the Flex Ready Deadline or the Outsource Printing Details) or
 * Return to Correction (any item crossed).
 */
class SubmissionReview extends Component
{
    use WithFileUploads;

    public const TABS = ['overview', 'history', 'rework'];

    #[Locked]
    public int $taskId;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    // Final approval popup: In-house or Outsource, when the job has no Production Method yet.
    public string $printingMethod = '';

    // Outsource Printing Details (final approval).
    public string $outReason = '';

    public string $outMediaType = '';

    public string $outSqFt = '';

    public string $outZohoUrl = '';

    /** Outsource Deadline ("2026-12-25T18:00"), mandatory for an Outsource job. */
    public string $outDeadline = '';

    public string $outVendorCode = '';

    public string $outVendorName = '';

    public string $outVendorPhone = '';

    public string $outVendorAddress = '';

    public $outPoDocument = null;

    public array $outVendorFiles = [];

    public $outPrintingFile = null;

    // Review workspace: the selected stage and its form.
    #[Url(except: ReviewChecklist::FIRST_STAGE)]
    public string $stage = ReviewChecklist::FIRST_STAGE;

    /** item key => passed | failed | not_checked (mirrors the database; every mark is saved at once) */
    public array $results = [];

    /** Reasons selected in the stage's Reason dropdown (the crossed items' reasons plus extra ones). */
    public array $reasons = [];

    /** Stage remark: required when any item is crossed. */
    public string $remark = '';

    /** A new voice recording for this stage (Livewire temporary upload), stored as soon as it arrives. */
    public $stageVoice = null;

    /** Return to Correction popup: by when the Designer must resubmit ("2026-12-25T18:00"). */
    public string $reworkDeadline = '';

    // Final approval popup (In-house): the Flex Ready Deadline, entered or edited.
    public string $confirmAt = '';

    public string $holdReason = '';

    #[Url(as: 'filter', except: 'all')]
    public string $historyFilter = 'all';

    public function mount(int $taskId): void
    {
        $this->taskId = $taskId;
        $task = $this->task();
        $review = app(SubmissionReviewService::class);

        $this->tab = in_array($this->tab, self::TABS, true) ? $this->tab : 'overview';
        if ($this->tab === 'rework' && ! OperationsCorrectionRemark::query()->where('design_task_id', $task->id)->exists()) {
            $this->tab = 'overview';
        }
        $this->stage = ReviewChecklist::hasStage($this->stage) ? $this->stage : ReviewChecklist::FIRST_STAGE;
        $this->historyFilter = array_key_exists($this->historyFilter, OperationsActivityLog::FILTERS) ? $this->historyFilter : 'all';
        $this->printingMethod = (string) $task->printing_method;
        $this->fillSavedDetails($task);

        $cycle = $review->currentCycle($task);
        if (! $this->reachable($this->stage, $review->stages($cycle))) {
            $this->stage = $this->firstOpenStage($review->stages($cycle));
        }

        $review->markYetToReview($task, Auth::user());
        $review->recordOpened($task, Auth::user());
        $this->loadStage();
    }

    public function openStage(string $stage, SubmissionReviewService $review): void
    {
        abort_unless(ReviewChecklist::hasStage($stage), 404);

        $task = $this->task();
        $cycle = $review->currentCycle($task);
        if (! $this->reachable($stage, $review->stages($cycle))) {
            throw ValidationException::withMessages(['stage' => 'Complete the current stage first.']);
        }

        // The remark typed on the stage being left is kept (marks are saved as they are clicked).
        if ($cycle?->isOpen() && app(IncomingSubmissionService::class)->canReview(Auth::user(), $task)
            && $task->operationsStage() !== 'hold' && $this->remark !== $review->stageForm($cycle, $this->stage)['remark']) {
            $review->saveRemark($task, Auth::user(), $this->stage, $this->remark);
        }

        $this->stage = $stage;
        $this->resetErrorBag();
        $this->loadStage();
        $review->recordStageStarted($task, Auth::user(), $stage);
        $this->dispatch('review-clean');
    }

    /** Start Review: opens the review workspace. In-house or Outsource is asked at final approval. */
    public function startReview(SubmissionReviewService $review): void
    {
        $this->resetErrorBag();
        $task = $this->task();

        $cycle = $review->startReview($task, Auth::user(), null, null);

        $this->stage = $this->firstOpenStage($review->stages($cycle));
        $this->loadStage();
        $fresh = $this->task();
        $this->fillSavedDetails($fresh);
        $review->recordStageStarted($fresh, Auth::user(), $this->stage);
        $this->tab = 'overview';
        $this->dispatch('ops-open-tab', tab: 'overview');
        $this->dispatch('ops-close-modal');
        $this->dispatch('review-clean');
    }

    /** Next: completes (validates and saves) this stage, then opens the next one. */
    public function saveAndNext(SubmissionReviewService $review): void
    {
        $this->completeCurrentStage($review, true);
    }

    public function saveStage(SubmissionReviewService $review): void
    {
        $this->completeCurrentStage($review, false);
    }

    /**
     * Stage 6 > Approve or Mark as Correction: completes Stage 6 first, then opens the confirmation
     * popup when the saved review allows it (checked again on the server when it is confirmed).
     */
    public function finalAction(string $action, SubmissionReviewService $review): void
    {
        abort_unless(in_array($action, ['approve', 'correction'], true), 404);

        $this->completeCurrentStage($review, false);
        $task = $this->task();
        $cycle = $review->currentCycle($task);

        if ($action === 'approve') {
            $check = $review->approvalCheck($cycle);
            if (! $check['ok']) {
                throw ValidationException::withMessages(['verification' => ['Approve is not available: every checklist item in all six stages must be marked ✓.', ...$review->approvalMessages($check)]]);
            }
            $this->fillSavedDetails($task);
            $this->dispatch('ops-open-modal', modal: 'approve');

            return;
        }

        if (! $review->stages($cycle)->contains(fn ($s) => $s->result === 'correction_required' && ReviewChecklist::hasStage($s->stage_key))) {
            throw ValidationException::withMessages(['correction' => 'Mark as Correction needs at least one item marked ✗.']);
        }
        $this->dispatch('ops-open-modal', modal: 'return');
    }

    private function completeCurrentStage(SubmissionReviewService $review, bool $advance): void
    {
        $this->resetErrorBag();
        $saved = $review->completeStage($this->task(), Auth::user(), $this->stage, $this->results, $this->reasons, $this->remark);
        $label = ReviewChecklist::stageLabel($this->stage);

        $keys = ReviewChecklist::stageKeys();
        $next = $keys[array_search($this->stage, $keys, true) + 1] ?? null;
        if ($advance && $next !== null) {
            $this->stage = $next;
            $review->recordStageStarted($this->task(), Auth::user(), $next);
        }

        $this->loadStage();
        $this->dispatch('review-clean');
        $this->dispatch('review-saved', stage: $label, ok: $saved->result === 'verified');
    }

    /** One checklist item: passed (tick) or failed (cross). Saved at once; its reason follows automatically. */
    public function setItem(string $item, string $status, SubmissionReviewService $review): void
    {
        if (! in_array($status, ['passed', 'failed'], true)) {
            throw ValidationException::withMessages(['results' => 'Mark the item with ✓ or ✗.']);
        }

        $hadErrors = $this->getErrorBag()->isNotEmpty();
        $this->resetErrorBag(['results', 'reasons', 'item', 'status']);
        $review->setItemStatus($this->task(), Auth::user(), $this->stage, $item, $status);
        $form = $review->stageForm($review->currentCycle($this->task()), $this->stage);
        $this->results = $form['results'];
        $this->reasons = $form['reasons'];
        $this->savedQuietly($hadErrors);
    }

    /**
     * A ✓ / ✕ mark, a reason or the remark is already shown by the page (Alpine): once it is saved the
     * page is not rendered again, which keeps each click fast. An error still renders (it is thrown
     * before this point), and a page that was showing an error is rendered once to clear it.
     */
    private function savedQuietly(bool $hadErrors): void
    {
        if (! $hadErrors) {
            $this->skipRender();
        }
    }

    /** Reason dropdown: the reviewer added or removed a reason (the crossed items' reasons always stay). */
    public function setReasons(array $reasons, SubmissionReviewService $review): void
    {
        $hadErrors = $this->getErrorBag()->isNotEmpty();
        $this->resetErrorBag('reasons');
        $review->saveReasons($this->task(), Auth::user(), $this->stage, array_values($reasons));
        $this->reasons = $review->stageForm($review->currentCycle($this->task()), $this->stage)['reasons'];
        $this->savedQuietly($hadErrors);
    }

    /** The remark is saved as it is typed (debounced), so it survives a refresh. */
    public function updatedRemark(SubmissionReviewService $review): void
    {
        $hadErrors = $this->getErrorBag()->isNotEmpty();
        $this->resetErrorBag('remark');
        $review->saveRemark($this->task(), Auth::user(), $this->stage, $this->remark);
        $this->savedQuietly($hadErrors);
    }

    /** A finished recording (uploaded by the recorder) is stored against this stage at once. */
    public function updatedStageVoice(SubmissionReviewService $review): void
    {
        $this->resetErrorBag('voice');
        try {
            $review->saveStageVoice($this->task(), Auth::user(), $this->stage, $this->stageVoice);
        } finally {
            $this->stageVoice = null;
        }
        $this->dispatch('stage-voice-saved');
    }

    public function deleteVoice(SubmissionReviewService $review): void
    {
        $review->deleteStageVoice($this->task(), Auth::user(), $this->stage);
    }

    public function removeVendorFile(int $index): void
    {
        unset($this->outVendorFiles[$index]);
        $this->outVendorFiles = array_values($this->outVendorFiles);
    }

    public function sendCorrectionRequest(SubmissionReviewService $review): void
    {
        $this->resetErrorBag();
        $task = $this->task();
        $reworkNo = (int) $task->operations_rework_count + 1;
        // Return to Correction asks only the Rework Deadline. In-house or Outsource is chosen at final approval.
        if (trim($this->reworkDeadline) === '') {
            throw ValidationException::withMessages(['reworkDeadline' => 'Select the Rework Deadline date and time.']);
        }
        $remarks = $review->sendCorrectionRequest($task, Auth::user(), null, null, preg_replace('/^(.*T\d{2}:\d{2}):\d{2}$/', '$1', trim($this->reworkDeadline)));

        session()->flash('popup', [
            'title' => 'Job marked for correction',
            'message' => 'Rework '.$reworkNo.': '.$remarks->count().' '.($remarks->count() === 1 ? 'correction was' : 'corrections were').' sent to the Designer together in one notification.',
            'detail' => 'The job is now on the Rework page. You will review it again when the Designer resubmits.',
            'tone' => 'success',
        ]);

        $this->redirect(route('operations.submissions.show', ['printJobId' => $task->task_id]));
    }

    public function completeVerification(SubmissionReviewService $review): void
    {
        $this->resetErrorBag();
        $task = $this->task();
        // A job without a Production Method gets the one chosen in the approval popup.
        $method = $task->printing_method ?? (in_array($this->printingMethod, array_keys(DesignTask::PRINTING_METHODS), true) ? $this->printingMethod : null);
        if ($method === null) {
            throw ValidationException::withMessages(['printingMethod' => 'Select In-house or Outsource.']);
        }
        $outsource = $method === 'outsource';
        $review->completeVerification($task, Auth::user(),
            $this->deadline($this->confirmAt), // Flex Ready Deadline: In-house and Outsource
            $outsource ? $this->outsourceData() : [], $outsource ? $this->outsourceFiles() : [],
            $task->printing_method === null ? $method : null);

        session()->flash('popup', [
            'title' => 'Job approved',
            'message' => 'The job is approved and listed under Approved Jobs > '.($outsource ? 'Outsource Printing' : 'In-house Printing').'.',
            'tone' => 'success',
        ]);

        $this->redirect(route('operations.submissions.show', ['printJobId' => $task->task_id]));
    }

    public function holdJob(SubmissionReviewService $review): void
    {
        $this->resetErrorBag();
        $task = $this->task();
        $review->hold($task, Auth::user(), $this->holdReason);

        session()->flash('popup', ['title' => 'Job put on Hold', 'message' => 'The review is paused. Click Resume to continue it.', 'tone' => 'success']);
        $this->redirect(route('operations.submissions.show', ['printJobId' => $task->task_id, 'tab' => $this->tab]));
    }

    public function resumeJob(SubmissionReviewService $review): void
    {
        $this->resetErrorBag();
        $task = $this->task();
        $review->resume($task, Auth::user());

        session()->flash('popup', ['title' => 'Job resumed', 'message' => 'The job is back to '.$task->fresh()->operationsStageBadge()['label'].'.', 'tone' => 'success']);
        $this->redirect(route('operations.submissions.show', ['printJobId' => $task->task_id, 'tab' => $this->tab]));
    }

    public function setHistoryFilter(string $filter): void
    {
        $this->historyFilter = array_key_exists($filter, OperationsActivityLog::FILTERS) ? $filter : 'all';
    }

    /** Re-reads the Print Job inside the user's scope on every request (404 outside it). */
    /**
     * Voice notes of correction records, as routes that already stream them: the stage recording, or
     * the per-item recording of reviews saved by the earlier screen.
     *
     * @return array<int, string> remark id => URL
     */
    private function correctionVoices($remarks): array
    {
        $withVoice = collect($remarks)->filter(fn ($r) => filled($r->voice_path));
        if ($withVoice->isEmpty()) {
            return [];
        }

        $task = $this->task();
        $stages = OperationsReviewStage::query()->with('items:id,review_stage_id,item_key,voice_path')
            ->whereIn('review_cycle_id', $withVoice->pluck('review_cycle_id')->unique())->get(['id', 'review_cycle_id', 'stage_key', 'voice_path']);
        $urls = [];

        foreach ($withVoice as $remark) {
            $stage = $stages->first(fn ($s) => $s->review_cycle_id === $remark->review_cycle_id && $s->stage_key === $remark->stage_key);
            $item = $stage?->items->firstWhere('item_key', $remark->item_key);
            if ($item && filled($item->voice_path) && $item->voice_path === $remark->voice_path) {
                $urls[$remark->id] = route('operations.submissions.voice', [$task->task_id, $item->id]);
            } elseif ($stage && filled($stage->voice_path)) {
                $urls[$remark->id] = route('operations.submissions.stage-voice', [$task->task_id, $stage->id]);
            }
        }

        return $urls;
    }

    private function task(): DesignTask
    {
        $task = app(IncomingSubmissionService::class)->findFor(Auth::user(), $this->taskId);
        abort_if($task === null, 404);

        return $task;
    }

    /** The date and time field ("2026-12-25T18:00", without seconds); the service validates it. */
    private function deadline(string $value): string
    {
        if (trim($value) === '') {
            throw ValidationException::withMessages(['flexDeadline' => 'Select the Flex Ready Deadline date and time.']);
        }

        return preg_replace('/^(.*T\d{2}:\d{2}):\d{2}$/', '$1', trim($value));
    }

    private function outsourceData(): array
    {
        return [
            'outsource_reason' => $this->outReason, 'media_type' => $this->outMediaType, 'square_feet' => $this->outSqFt,
            'zoho_url' => $this->outZohoUrl, 'vendor_code' => $this->outVendorCode, 'vendor_name' => $this->outVendorName,
            'vendor_contact' => $this->outVendorPhone, 'vendor_address' => $this->outVendorAddress,
            'outsource_deadline' => $this->outDeadline,
        ];
    }

    private function outsourceFiles(): array
    {
        return ['zoho_po_document' => $this->outPoDocument, 'vendor_attachments' => $this->outVendorFiles, 'printing_file' => $this->outPrintingFile];
    }

    /** Pre-fills the deadline and outsource fields with the saved values (final approval popup). */
    private function fillSavedDetails(DesignTask $task): void
    {
        $this->confirmAt = (string) $task->flex_ready_deadline_at?->format('Y-m-d\TH:i');

        $job = app(OutsourceDetailsService::class)->forTask($task);
        if ($job) {
            $this->outReason = array_key_exists($job->outsource_reason, OperationsOutsourceJob::REASONS) ? $job->outsource_reason : '';
            $this->outMediaType = (string) $job->media_type;
            $this->outSqFt = rtrim(rtrim(number_format((float) $job->square_feet, 2, '.', ''), '0'), '.');
            $this->outZohoUrl = (string) $job->zoho_url;
            $this->outVendorCode = (string) $job->vendor_code;
            $this->outVendorName = (string) $job->vendor_name;
            $this->outVendorPhone = (string) $job->vendor_contact;
            $this->outVendorAddress = (string) $job->vendor_address;
            $this->outDeadline = (string) $job->outsource_deadline_at?->format('Y-m-d\TH:i');
        }
        // Sq/Ft is taken from the job's Overview whenever it has one.
        if ($overviewSqFt = SubmissionOverview::squareFeet($task)) {
            $this->outSqFt = rtrim(rtrim(number_format($overviewSqFt, 2, '.', ''), '0'), '.');
        }
        $this->outPoDocument = $this->outPrintingFile = null;
        $this->outVendorFiles = [];
    }

    private function firstOpenStage($stages): string
    {
        return collect(ReviewChecklist::stageKeys())->first(fn ($k) => ! $stages->get($k)?->isComplete()) ?? ReviewChecklist::FINAL_STAGE;
    }

    /**
     * A stage can be opened when it was already started or completed, or it is the first stage not
     * completed yet; later stages stay locked. A completed stage with crossed items counts as completed.
     */
    private function reachable(string $stage, $stages): bool
    {
        $keys = ReviewChecklist::stageKeys();
        $firstOpen = collect($keys)->search(fn ($k) => ! $stages->get($k)?->isComplete());

        return $stages->has($stage) || $firstOpen === false || array_search($stage, $keys, true) <= $firstOpen;
    }

    private function loadStage(): void
    {
        $review = app(SubmissionReviewService::class);
        $form = $review->stageForm($review->currentCycle($this->task()), $this->stage);

        $this->results = $form['results'];
        $this->reasons = $form['reasons'];
        $this->remark = $form['remark'];
        $this->stageVoice = null;
    }

    public function render()
    {
        $user = Auth::user();
        $task = $this->task();
        $review = app(SubmissionReviewService::class);
        $overview = app(SubmissionOverview::class);
        $cycle = $review->currentCycle($task);
        $stages = $review->stages($cycle);
        $canReview = app(IncomingSubmissionService::class)->canReview($user, $task);
        $form = $review->stageForm($cycle, $this->stage);
        $onHold = $task->operationsStage() === 'hold';
        $approval = $review->approvalCheck($cycle);

        $progress = [];
        foreach (ReviewChecklist::STAGES as $key => $def) {
            $saved = $stages->get($key);
            $items = $saved?->items->whereIn('item_key', array_keys($def['items'])) ?? collect();
            $progress[$key] = [
                'done' => $items->where('result', 'verified')->count(),
                'failed' => $items->where('result', 'failed')->count(),
                'total' => count($def['items']),
                'state' => match ($saved?->result) {
                    'verified' => 'done',
                    'correction_required' => 'failed',
                    'incomplete' => 'progress',
                    default => 'pending',
                },
                'reachable' => $this->reachable($key, $stages),
            ];
        }

        // Stage 6 buttons: the other five stages as saved; Stage 6 itself is judged in the browser.
        $others = array_diff_key($progress, [ReviewChecklist::FINAL_STAGE => true]);
        $outsourceJob = app(OutsourceDetailsService::class)->forTask($task);
        $corrections = OperationsCorrectionRemark::query()->with(['cycle:id,cycle_no,rework_no,correction_requested_at,rework_deadline_at', 'creator:id,name'])
            ->where('design_task_id', $task->id)->orderBy('sequence')->get()
            ->groupBy('review_cycle_id')->sortKeys();

        return view('livewire.operations.submission-review', [
            'task' => $task,
            'badge' => $task->operationsStageBadge(),
            'printId' => IncomingSubmissionService::printIdOf($task),
            'onHold' => $onHold,
            'canHold' => $canReview && $review->canHold($task),
            'heldBy' => $onHold && $task->operations_held_by ? User::query()->find($task->operations_held_by, ['id', 'name']) : null,
            'job' => $overview->jobInformation($task),
            'design' => $overview->designDetails($task, $cycle),
            'delivery' => $overview->campaignDelivery($task),
            'vendors' => $canReview ? app(OutsourceDetailsService::class)->vendors() : [],
            'files' => $overview->downloadFiles($task),
            'bdGroups' => $overview->referenceGroups($task),
            'resubmission' => $overview->resubmission($task),
            'voiceMessages' => $overview->voiceMessages($task),
            'cycle' => $cycle,
            'stages' => $stages,
            'stageDefinitions' => ReviewChecklist::STAGES,
            'progress' => $progress,
            'othersVerified' => collect($others)->every(fn ($p) => $p['state'] === 'done'),
            'othersFailed' => collect($others)->contains(fn ($p) => $p['state'] === 'failed'),
            'savedVoice' => $form['voice'],
            'legacyVoices' => $form['legacy_voices'],
            'savedStatus' => $form['status'],
            'itemReasons' => ReviewChecklist::itemReasons($this->stage),
            'stageReasons' => ReviewChecklist::reasons($this->stage),
            'approval' => $approval,
            'canReview' => $canReview,
            'canStart' => $canReview && $review->canStart($task, $cycle),
            'isOpen' => (bool) $cycle?->isOpen(),
            'editable' => $canReview && ! $onHold && (bool) $cycle?->isOpen(),
            'allVerified' => $approval['ok'],
            'anyFailed' => $stages->contains(fn ($s) => $s->result === 'correction_required' && ReviewChecklist::hasStage($s->stage_key)),
            'summary' => $cycle ? $review->correctionSummary($cycle, $stages) : [],
            // Rework: items that passed last round stay ✓ and locked; only the items marked ✗ are checked again.
            'carried' => $review->carriedItems($cycle),
            // Rework Details: every correction record, oldest round first (read-only, never overwritten).
            'previousCorrections' => $corrections,
            'correctionVoices' => $this->correctionVoices($corrections->flatten(1)),
            'deadlineHistory' => OperationsDeadlineHistory::query()->with('changer:id,name')->where('design_task_id', $task->id)->orderBy('id')->get(),
            'methodSetBy' => $task->printing_method_set_by ? User::query()->find($task->printing_method_set_by, ['id', 'name']) : null,
            'outsourceJob' => $outsourceJob,
            'outsourceReasons' => OperationsOutsourceJob::REASONS,
            'overviewSqFt' => SubmissionOverview::squareFeet($task),
            'mediaTypes' => collect(DesignTask::MEDIA_TYPES)->map(fn ($t) => $t['label'])->all(),
            // Built only while the History tab is open (opening it asks the server), so the review
            // steps never rebuild the whole timeline.
            'history' => $this->tab === 'history' ? $review->history($task, $this->historyFilter) : [],
            'historyLoaded' => $this->tab === 'history',
            'historyFilters' => OperationsActivityLog::FILTERS,
            'printingMethods' => DesignTask::PRINTING_METHODS,
            'cycleStatus' => $cycle?->status,
            'correctionRequested' => $cycle?->status === OperationsReviewCycle::STATUS_CORRECTION_REQUESTED,
        ]);
    }
}
