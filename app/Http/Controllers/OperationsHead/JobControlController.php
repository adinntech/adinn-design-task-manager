<?php

namespace App\Http\Controllers\OperationsHead;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsHeadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The Operations Head's controls on a job, from the calendar's job popup: Hold (reason required),
 * Continue (takes the hold off) and Abort (permanent; reason required). JSON in / out; the work and
 * the notifications are in OperationsHeadService, which re-checks the role and the job every time.
 */
class JobControlController extends Controller
{
    public function __construct(private readonly OperationsHeadService $control, private readonly IncomingSubmissionService $submissions) {}

    public function hold(Request $request, string $printJobId): JsonResponse
    {
        $this->control->hold($this->task($request, $printJobId), $request->user(), $this->text($request));

        return response()->json(['message' => 'The job is On Hold. The Printing Manager and Printing Operator are notified.']);
    }

    public function resume(Request $request, string $printJobId): JsonResponse
    {
        $this->control->release($this->task($request, $printJobId), $request->user());

        return response()->json(['message' => 'The job continues. The Printing Manager and Printing Operator are notified.']);
    }

    public function abort(Request $request, string $printJobId): JsonResponse
    {
        $this->control->abort($this->task($request, $printJobId), $request->user(), $this->text($request));

        return response()->json(['message' => 'The job is aborted. The Printing Manager and Printing Operator are notified.']);
    }

    private function task(Request $request, string $printJobId): DesignTask
    {
        return $this->submissions->findFor($request->user(), $printJobId) ?? abort(404);
    }

    private function text(Request $request): ?string
    {
        $value = $request->input('reason');

        return is_string($value) ? $value : null;
    }
}
