<?php

namespace App\Http\Controllers\Api\Operations;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Operations\SubmissionFileController;
use App\Models\DesignTask;
use App\Models\OperationsReviewStage;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\SubmissionReviewService;
use App\Support\Operations\ReviewChecklist;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Job Review API (Sanctum, role operations): Start Review with the Production Method, the six review
 * stages, Mark as Correction and final approval. Same service and rules as the web page:
 * the job must be in the user's verticals (404 otherwise), only reviewers of that vertical may change
 * it (403), the review must be open, and every stage, item, reason and remark is validated on the
 * server (422 with field errors).
 */
class ReviewController extends Controller
{
    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly SubmissionReviewService $review,
    ) {}

    /** All six stages with their items, reasons, saved results, remarks, voice and the review progress. */
    public function show(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->task($request, $printJobId);

        return response()->json(['data' => $this->payload($task, $request)]);
    }

    /**
     * Start Review (multipart for Outsource). printing_method in_house needs deadline_date (Y-m-d) and
     * deadline_time (H:i); outsource needs outsource_reason, media_type, square_feet, zoho_url,
     * vendor_name, vendor_contact (phone), vendor_address, printing_file (zoho_po_document, vendor_attachments[] optional;
     * square_feet is taken from the job Overview when it has one). A resubmitted job
     * keeps its method and needs no fields. 201 with the review.
     */
    public function start(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $method = $request->string('printing_method')->toString() ?: null;
        $deadline = $this->deadline($request);

        $this->review->startReview($task, $request->user(), $method, $deadline, $this->outsourceData($request), $this->outsourceFiles($request));

        return response()->json(['data' => $this->payload($task->fresh(), $request), 'message' => 'Review started.'], 201);
    }

    /** Reason dropdown of a stage: the reasons selected (the crossed items' reasons always stay). */
    public function updateReasons(Request $request, string $printJobId, string $stage): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $data = $request->validate(['reasons' => ['present', 'array', 'max:20'], 'reasons.*' => ['string', 'max:60']]);
        $this->review->saveReasons($task, $request->user(), $stage, $data['reasons']);

        return response()->json(['data' => $this->stagePayload($task->fresh(), $stage)]);
    }

    /** Mark as Correction: every crossed item of the review goes to the Designer as one rework round. */
    public function correction(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $remarks = $this->review->sendCorrectionRequest($task, $request->user());

        return response()->json([
            'message' => 'Job marked for correction and sent to the Designer.',
            'rework_round' => (int) $task->fresh()->operations_rework_count + 1,
            'corrections' => $remarks->map(fn ($r) => ['code' => $r->remark_code, 'stage' => $r->stage_key, 'item' => $r->item_key, 'issue' => $r->issue, 'remark' => $r->instruction])->values(),
        ], 201);
    }

    /**
     * Final approval (multipart for Outsource): every item of all six stages must be ticked. In-house
     * confirms deadline_date + deadline_time; Outsource confirms the outsource fields (files optional
     * when saved, sent to replace them).
     */
    public function approve(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $this->review->completeVerification($task, $request->user(), $this->deadline($request), $this->outsourceData($request), $this->outsourceFiles($request));
        $fresh = $task->fresh();

        return response()->json([
            'message' => 'Job approved.',
            'job_status' => $fresh->operationsStage(),
            'printing_method' => $fresh->printing_method,
            'flex_ready_deadline_at' => $fresh->flex_ready_deadline_at?->toIso8601String(),
        ]);
    }

    /** Sets one checklist item to passed (tick) or failed (cross); not_checked clears it. Its reason follows automatically. */
    public function updateItem(Request $request, string $printJobId, string $stage, string $item): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $data = $request->validate(['status' => ['required', 'string']]);
        $this->review->setItemStatus($task, $request->user(), $stage, $item, $data['status']);

        return response()->json(['data' => $this->stagePayload($task->fresh(), $stage)]);
    }

    public function updateRemark(Request $request, string $printJobId, string $stage): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $data = $request->validate(['remark' => ['present', 'nullable', 'string']]);
        $this->review->saveRemark($task, $request->user(), $stage, $data['remark']);

        return response()->json(['data' => $this->stagePayload($task->fresh(), $stage)]);
    }

    public function uploadVoice(Request $request, string $printJobId, string $stage): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $this->review->saveStageVoice($task, $request->user(), $stage, $request->file('voice'));

        return response()->json(['data' => $this->stagePayload($task->fresh(), $stage)], 201);
    }

    public function voice(Request $request, string $printJobId, string $stage): Response
    {
        $task = $this->task($request, $printJobId);
        $row = $this->stageRow($task, $stage);
        abort_if($row === null, 404);

        return SubmissionFileController::streamStageVoice($task, (int) $row->id);
    }

    public function deleteVoice(Request $request, string $printJobId, string $stage): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $this->review->deleteStageVoice($task, $request->user(), $stage);

        return response()->json(['data' => $this->stagePayload($task->fresh(), $stage)]);
    }

    /** Completes a stage: every item assessed, reasons = the failed items' reasons, remark when any failed. */
    public function complete(Request $request, string $printJobId, string $stage): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $data = $request->validate([
            'results' => ['required', 'array'],
            'results.*' => ['string'],
            'reasons' => ['present', 'array'],
            'reasons.*' => ['string'],
            'remark' => ['nullable', 'string'],
        ]);
        $row = $this->review->completeStage($task, $request->user(), $stage, $data['results'], $data['reasons'], $data['remark'] ?? null);

        return response()->json([
            'data' => $this->stagePayload($task->fresh(), $stage),
            'message' => $row->result === OperationsReviewStage::RESULT_VERIFIED
                ? 'Stage completed: all items Passed.'
                : 'Stage completed with failed items. The remaining stages can still be reviewed; final approval stays blocked.',
        ]);
    }

    /** Final approval check from the database: 200 when every item of all six stages is ticked, else 422. */
    public function approvalCheck(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->task($request, $printJobId);
        $check = $this->review->approvalCheck($this->review->currentCycle($task));

        return response()->json([
            'ok' => $check['ok'],
            'message' => $check['ok'] ? 'All six stages are completed and every item is marked ✓.' : 'Approve is not available.',
            'errors' => $check['ok'] ? [] : $this->review->approvalMessages($check),
            'stages' => $check['stages'],
        ], $check['ok'] ? 200 : 422);
    }

    // ------------------------------------------------------------------------------------------

    /** deadline_date + deadline_time => "Y-m-dTH:i" (validated by the service); null when neither is sent. */
    private function deadline(Request $request): ?string
    {
        $date = trim((string) $request->input('deadline_date', ''));
        $time = trim((string) $request->input('deadline_time', ''));

        return $date === '' && $time === '' ? null : $date.'T'.substr($time, 0, 5);
    }

    private function outsourceData(Request $request): array
    {
        return array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $request->only(['outsource_reason', 'media_type', 'square_feet', 'zoho_url', 'vendor_code', 'vendor_name', 'vendor_contact', 'vendor_address', 'outsource_deadline']));
    }

    private function outsourceFiles(Request $request): array
    {
        $vendor = $request->file('vendor_attachments');

        return [
            'zoho_po_document' => $request->file('zoho_po_document'),
            'vendor_attachments' => is_array($vendor) ? $vendor : array_filter([$vendor]),
            'printing_file' => $request->file('printing_file'),
        ];
    }

    private function task(Request $request, string $printJobId): DesignTask
    {
        $task = $this->submissions->findFor($request->user(), $printJobId);
        abort_if($task === null, 404, 'This job was not found in your verticals.');

        return $task;
    }

    private function stageRow(DesignTask $task, string $stage): ?OperationsReviewStage
    {
        abort_unless(ReviewChecklist::hasStage($stage), 404, 'Unknown review stage.');

        return $this->review->stages($this->review->currentCycle($task))->get($stage);
    }

    private function payload(DesignTask $task, Request $request): array
    {
        $cycle = $this->review->currentCycle($task);
        $stages = [];
        foreach (ReviewChecklist::stageKeys() as $key) {
            $stages[] = $this->stagePayload($task, $key, $cycle);
        }

        return [
            'task_id' => $task->task_id,
            'print_id' => IncomingSubmissionService::printIdOf($task),
            'review_id' => $cycle?->id,
            'cycle_no' => $cycle?->cycle_no,
            'review_status' => $cycle?->status,
            'job_status' => $task->operationsStage(),
            'job_status_label' => $task->operationsStageBadge()['label'],
            'printing_method' => $task->printing_method,
            'flex_ready_deadline_at' => $task->flex_ready_deadline_at?->toIso8601String(),
            'can_update' => $this->submissions->canReview($request->user(), $task) && (bool) $cycle?->isOpen() && $task->operationsStage() !== 'hold',
            'progress' => [
                'completed_stages' => collect($stages)->whereIn('status', ['completed', 'failed'])->count(),
                'total_stages' => count($stages),
            ],
            'stages' => $stages,
            'approval' => $this->review->approvalCheck($cycle),
        ];
    }

    private function stagePayload(DesignTask $task, string $key, $cycle = null): array
    {
        $cycle ??= $this->review->currentCycle($task);
        $form = $this->review->stageForm($cycle, $key);
        $row = $this->review->stages($cycle)->get($key);
        $reasons = ReviewChecklist::itemReasons($key);
        $byItem = collect($reasons)->mapWithKeys(fn ($r, $rk) => [$r['item'] => $rk]);

        return [
            'number' => ReviewChecklist::stageNumber($key),
            'key' => $key,
            'label' => ReviewChecklist::stageLabel($key),
            'status' => match ($row?->result) {
                OperationsReviewStage::RESULT_VERIFIED => 'completed',
                OperationsReviewStage::RESULT_CORRECTION => 'failed',
                OperationsReviewStage::RESULT_INCOMPLETE => 'in_progress',
                default => 'not_started',
            },
            'items' => collect(ReviewChecklist::items($key))->map(fn ($label, $item) => [
                'key' => $item,
                'label' => $label,
                'status' => $form['results'][$item],
                'failure_reason' => $byItem[$item] ?? null,
            ])->values()->all(),
            // Every reason of the stage; 'item' is set for a reason added automatically when that item is crossed.
            'reasons' => collect(ReviewChecklist::reasons($key))->map(fn ($label, $rk) => ['key' => $rk, 'label' => $label, 'item' => $reasons[$rk]['item'] ?? null])->values()->all(),
            'selected_reasons' => $form['reasons'],
            'remark' => $form['remark'],
            'remark_by' => $row?->remarks_by,
            'remark_at' => $row?->remarks_at?->toIso8601String(),
            'voice' => $form['voice'] ? [
                'url' => url('/api/v1/operations/submissions/'.$task->task_id.'/review/stages/'.$key.'/voice'),
                'mime' => $row?->voice_mime,
                'uploaded_by' => $row?->voice_by,
                'uploaded_at' => $row?->voice_at?->toIso8601String(),
            ] : null,
            'counts' => [
                'total' => count($form['results']),
                'passed' => count(array_filter($form['results'], fn ($s) => $s === 'passed')),
                'failed' => count(array_filter($form['results'], fn ($s) => $s === 'failed')),
                'not_checked' => count(array_filter($form['results'], fn ($s) => $s === 'not_checked')),
            ],
            'completed_by' => $row?->reviewed_by,
            'completed_at' => in_array($row?->result, [OperationsReviewStage::RESULT_VERIFIED, OperationsReviewStage::RESULT_CORRECTION], true) ? $row->saved_at?->toIso8601String() : null,
        ];
    }
}
