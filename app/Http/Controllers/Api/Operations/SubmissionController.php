<?php

namespace App\Http\Controllers\Api\Operations;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsReworkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Incoming Submissions for the mobile app (Operational Team). Same service, filters and vertical
 * scope as the web screen: a user only ever sees handed-over tasks in their own verticals.
 */
class SubmissionController extends Controller
{
    /** Minutes a printing-file link stays valid. The link is issued only after the vertical check. */
    private const FILE_LINK_MINUTES = 10;

    public function __construct(private readonly IncomingSubmissionService $submissions) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.IncomingSubmissionService::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $filters = $this->submissions->validateFilters($user, $request->only(IncomingSubmissionService::FILTERS));
        $page = $this->submissions->paginate(
            $user,
            $filters,
            (int) $request->input('per_page', IncomingSubmissionService::DEFAULT_PER_PAGE),
            (int) $request->input('page', 1),
        );

        return response()->json([
            'data' => $page->getCollection()->map(fn (DesignTask $t) => $this->submissions->summary($t))->values(),
            'meta' => [
                'total' => $page->total(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
            'filters' => (object) $filters,
        ]);
    }

    /** Options for the filter controls, as ordered lists. Verticals are only the user's own. */
    public function filters(Request $request): JsonResponse
    {
        $options = $this->submissions->filterOptions($request->user());
        $list = fn (array $map) => collect($map)->map(fn ($label, $key) => ['key' => (string) $key, 'label' => $label])->values();

        return response()->json([
            'statuses' => $list($options['statuses']),
            'verticals' => $list($options['verticals']),
            'print_types' => $list($options['print_types']),
            'designers' => $options['designers'],
        ]);
    }

    public function show(Request $request, string $printJobId): JsonResponse
    {
        $task = $this->submissions->findFor($request->user(), $printJobId);

        abort_if($task === null, 404, 'This submission was not found in your verticals.');

        $links = collect($task->wetransfer_links ?? [])
            ->map(fn ($l) => is_array($l) ? ($l['url'] ?? null) : $l)
            ->filter(fn ($l) => is_string($l) && preg_match('#^https?://#i', $l))
            ->values();

        $files = collect(array_values($task->printing_attachments ?? []))->map(fn (array $file, int $i) => [
            'name' => (string) ($file['name'] ?? 'File '.($i + 1)),
            'size' => isset($file['size']) ? (int) $file['size'] : null,
            'url' => URL::temporarySignedRoute('api.operations.files', now()->addMinutes(self::FILE_LINK_MINUTES), ['task' => $task->id, 'index' => $i]),
            'version' => OperationsReworkService::fileVersion($file),
            // false = an earlier submission, kept for reference only.
            'is_active' => OperationsReworkService::fileVersion($file) === OperationsReworkService::submittedVersion($task),
        ])->filter(fn (array $f) => $f['version'] <= OperationsReworkService::submittedVersion($task))->values();

        return response()->json([
            'data' => $this->submissions->summary($task) + [
                'operations_team' => $task->operations_team,
                'operations_team_label' => DesignTask::OPERATIONS_TEAMS[$task->operations_team] ?? null,
                'total_creatives' => $task->total_creatives,
                'submitted_label' => $task->operations_handed_over_at?->format('d-M-Y g:i A'),
                'wetransfer_links' => $links,
                'files' => $files,
            ],
        ]);
    }

    /**
     * Streams one printing file. Reached only through a signed, short-lived URL from show() (the
     * phone downloads it without the API token, like other app file links).
     */
    public function file(DesignTask $task, int $index): Response
    {
        $file = array_values($task->printing_attachments ?? [])[$index] ?? null;
        abort_unless($file !== null && $task->operations_status !== null, 404);

        $disk = Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        return $disk->download($file['path'], str_replace(["\r", "\n", '"'], '', (string) ($file['name'] ?? basename($file['path']))));
    }
}
