<?php

namespace App\Http\Controllers\Printing;

use App\Http\Controllers\Controller;
use App\Models\PrintingCollection;
use App\Models\PrintingEvent;
use App\Services\Operations\PrintQueueService;
use App\Support\Printing\PrintingVoice;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Plays the Printing Operator's optional voice notes inside the job popup (Printing Manager and Printing
 * Operator). The job must be one the user can open; an unconfirmed handover entry only by the operator who
 * made it. The audio is streamed from the private disk, never by a storage URL.
 */
class PrintingVoiceController extends Controller
{
    public function __construct(private readonly PrintQueueService $queue) {}

    public function handover(Request $request, string $printJobId, int $entry): Response
    {
        $task = $this->queue->approvedTask($request->user(), $printJobId) ?? abort(404);
        $row = PrintingCollection::query()->whereKey($entry)->where('design_task_id', $task->id)->first() ?? abort(404);
        abort_unless($row->isConfirmed() || (int) $row->recorded_by === (int) $request->user()->id, 404);

        return PrintingVoice::stream($row->voice_path, 'handover-voice-'.$row->id);
    }

    public function pause(Request $request, string $printJobId, int $event): Response
    {
        $task = $this->queue->approvedTask($request->user(), $printJobId) ?? abort(404);
        $row = PrintingEvent::query()->whereKey($event)->where('design_task_id', $task->id)->where('action', 'stopped')->first() ?? abort(404);

        return PrintingVoice::stream($row->voice_path, 'pause-voice-'.$row->id);
    }
}
