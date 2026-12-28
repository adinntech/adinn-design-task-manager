<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Operations\SubmissionFileController;
use App\Models\DesignTask;
use App\Models\OperationsCorrectionRemark;
use App\Services\Operations\SubmissionReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** Plays the voice remark of a failed Operations checklist item, for whoever may open the ticket's printing files. */
class OperationsRemarkVoiceController extends Controller
{
    public function __invoke(Request $request, DesignTask $task, OperationsCorrectionRemark $remark): Response
    {
        abort_unless(PrintingAttachmentDownloadController::allows($request->user(), $task), 403);
        abort_unless((int) $remark->design_task_id === (int) $task->id && filled($remark->voice_path), 404);

        $disk = Storage::disk(SubmissionReviewService::VOICE_DISK);
        abort_unless($disk->exists($remark->voice_path), 404);
        $ext = strtolower(pathinfo($remark->voice_path, PATHINFO_EXTENSION));

        return $disk->response($remark->voice_path, 'operations-remark-'.$remark->id.'.'.$ext, [
            'Content-Type' => SubmissionFileController::PREVIEWABLE[$ext] ?? 'audio/webm',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; media-src 'self'",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }
}
