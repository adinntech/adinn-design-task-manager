<?php

namespace App\Http\Controllers\Api\Operations;

use App\Http\Controllers\Controller;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\PrintQueueService;
use App\Services\Operations\ReworkQueueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Rework and Approved Jobs lists (Sanctum, role operations), limited to the user's verticals like the
 * web pages. Filters are validated by IncomingSubmissionService (an invalid value is a 422).
 */
class QueueController extends Controller
{
    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly ReworkQueueService $rework,
        private readonly PrintQueueService $queue,
    ) {}

    /** GET /rework?zoho=&vertical=&media_type=&designer=&search=&per_page=&page= */
    public function rework(Request $request): JsonResponse
    {
        $filters = $this->submissions->validateFilters($request->user(), $request->except('status'));
        $valid = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:'.IncomingSubmissionService::MAX_PER_PAGE], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $this->rework->paginate($request->user(), $filters, (int) ($valid['per_page'] ?? 10), (int) ($valid['page'] ?? 1));

        return response()->json([
            'data' => collect($page->items())->map(function ($cycle) {
                $row = $this->rework->row($cycle);

                return ['date' => $row['date']?->toIso8601String()] + $row;
            })->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** GET /approved?tab=in_house|outsource&search= */
    public function approved(Request $request): JsonResponse
    {
        $data = $request->validate(['tab' => ['sometimes', 'in:in_house,outsource'], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $filters = filled($data['search'] ?? null) ? ['search' => trim($data['search'])] : [];
        $tab = $data['tab'] ?? 'in_house';
        $rows = $tab === 'in_house' ? $this->queue->inHouse($request->user(), $filters) : $this->queue->outsource($request->user(), false, $filters);

        return response()->json([
            'counts' => $this->queue->approvedCounts($request->user()),
            'tab' => $tab,
            'data' => collect($rows)->map(fn ($r) => collect($r)->except(['job', 'files', 'approved_ts'])->all())->values(),
        ]);
    }
}
