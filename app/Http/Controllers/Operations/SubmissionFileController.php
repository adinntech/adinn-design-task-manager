<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewItem;
use App\Models\OperationsReviewStage;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsReworkService;
use App\Services\Operations\OutsourceDetailsService;
use App\Services\Operations\SubmissionReviewService;
use App\Services\Printing\AllocationFlow;
use App\Services\TaskAttachmentCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Screen 03 file access: Designer creative files (design_tasks.printing_attachments, every version)
 * and Original BD References (files in the ticket's requirements). Files are addressed by index into
 * the server's own list, never by a path from the browser, and only inside the user's verticals.
 * Preview is limited to images and PDF, served inline with nosniff; everything else downloads.
 */
class SubmissionFileController extends Controller
{
    /** Extension => MIME type of formats the browser may show inline. */
    /**
     * Only audio is opened inside the application (the client call recording plays in the page).
     * Design files (images, PDF, ZIP, ...) are downloaded and checked in another application.
     */
    public const PREVIEWABLE = [
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'webm' => 'audio/webm',
    ];

    public function __construct(private readonly IncomingSubmissionService $submissions) {}

    public static function canPreview(string $name): bool
    {
        return isset(self::PREVIEWABLE[strtolower(pathinfo($name, PATHINFO_EXTENSION))]);
    }

    public function creative(Request $request, string $printJobId, int $index, string $mode): Response
    {
        $task = $this->task($request, $printJobId);
        $file = array_values($task->printing_attachments ?? [])[$index] ?? null;

        if ($mode === 'view') {
            return $this->latestInline($task, $file);
        }
        if ($mode === 'version') {
            return $this->versionInline($task, $file);
        }

        return $this->serve($file, $mode);
    }

    /**
     * Rework Progress: any version Operations received (V1 included), PDF or image, inline in a new tab. Earlier
     * versions are previewed only; the review page offers no download for them.
     */
    private function versionInline(DesignTask $task, ?array $file): Response
    {
        abort_unless(is_array($file) && ! empty($file['path']), 404);
        abort_unless(OperationsReworkService::fileVersion($file) <= OperationsReworkService::submittedVersion($task), 404);

        $name = str_replace(["\r", "\n", '"', '/', '\\'], '', (string) ($file['name'] ?? basename($file['path'])));
        $type = AllocationFlow::PREVIEW_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        abort_if($type === null, 415, 'This file type cannot be previewed.');

        $disk = Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        return $disk->response($file['path'], $name, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ], 'inline');
    }

    /**
     * Review tab: the latest printing file version shown in the page (PDF or image, inline). Earlier
     * versions are never shown here; other file types are downloaded instead.
     */
    private function latestInline(DesignTask $task, ?array $file): Response
    {
        abort_unless(is_array($file) && ! empty($file['path']), 404);
        $versions = collect(array_values($task->printing_attachments ?? []))->filter(fn ($f) => is_array($f))
            ->map(fn (array $f) => OperationsReworkService::fileVersion($f))
            ->filter(fn (int $v) => $v <= OperationsReworkService::submittedVersion($task));
        abort_unless(OperationsReworkService::fileVersion($file) === (int) $versions->max(), 404);

        $name = str_replace(["\r", "\n", '"', '/', '\\'], '', (string) ($file['name'] ?? basename($file['path'])));
        $type = AllocationFlow::PREVIEW_TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        abort_if($type === null, 415, 'This file type cannot be previewed. Download it instead.');

        $disk = Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        return $disk->response($file['path'], $name, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ], 'inline');
    }

    public function reference(Request $request, string $printJobId, int $index, string $mode, TaskAttachmentCatalog $catalog): Response
    {
        $task = $this->task($request, $printJobId);
        $file = $catalog->referenceFiles($task)[$index] ?? null;

        return $this->serve($file, $mode);
    }

    /** Voice remark of a failed checklist item of this job (streamed inline for the audio player). */
    public function voice(Request $request, string $printJobId, int $item): Response
    {
        $task = $this->task($request, $printJobId);
        $row = OperationsReviewItem::query()->whereKey($item)
            ->whereHas('stage.cycle', fn ($q) => $q->where('design_task_id', $task->id))->first();
        abort_if($row === null || blank($row->voice_path), 404);

        $disk = Storage::disk(SubmissionReviewService::VOICE_DISK);
        abort_unless($disk->exists($row->voice_path), 404);
        $ext = strtolower(pathinfo($row->voice_path, PATHINFO_EXTENSION));

        return $disk->response($row->voice_path, 'voice-remark-'.$row->id.'.'.$ext, [
            'Content-Type' => self::PREVIEWABLE[$ext] ?? 'audio/webm',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; media-src 'self'",
        ], 'inline');
    }

    /** Voice recording of a review stage (Review tab). The stage must belong to this job's review. */
    public function stageVoice(Request $request, string $printJobId, int $stage): Response
    {
        $task = $this->task($request, $printJobId);

        return self::streamStageVoice($task, $stage);
    }

    /** Shared with the API: streams the stage's recording inline, or 404. */
    public static function streamStageVoice(DesignTask $task, int $stage): Response
    {
        $row = OperationsReviewStage::query()->whereKey($stage)->whereHas('cycle', fn ($q) => $q->where('design_task_id', $task->id))->first();
        abort_if($row === null || blank($row->voice_path), 404);

        $disk = Storage::disk(SubmissionReviewService::VOICE_DISK);
        abort_unless($disk->exists($row->voice_path), 404);
        $ext = strtolower(pathinfo($row->voice_path, PATHINFO_EXTENSION));

        return $disk->response($row->voice_path, 'stage-voice-'.$row->id.'.'.$ext, [
            'Content-Type' => self::PREVIEWABLE[$ext] ?? 'audio/webm',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; media-src 'self'",
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    /** Outsource task files: the Zoho PO document, vendor attachments and the verified design file. */
    public function outsource(Request $request, string $printJobId, string $kind, int $index): Response
    {
        $task = $this->task($request, $printJobId);
        $job = OperationsOutsourceJob::query()->where('design_task_id', $task->id)->first();
        abort_if($job === null, 404);

        $file = match ($kind) {
            'po' => $index === 0 ? $job->zoho_po_document : null,
            'vendor' => ($job->vendor_attachments ?? [])[$index] ?? null,
            'design' => $index === 0 ? $job->design_file : null,
            default => null,
        };

        return $this->serve($file ? $file + ['disk' => OutsourceDetailsService::DISK] : null, 'download');
    }

    private function task(Request $request, string $printJobId): DesignTask
    {
        $task = $this->submissions->findFor($request->user(), $printJobId);
        abort_if($task === null, 404);

        return $task;
    }

    private function serve(?array $file, string $mode): Response
    {
        abort_unless($file !== null && ! empty($file['path']), 404);

        $disk = Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        $name = str_replace(["\r", "\n", '"', '/', '\\'], '', (string) ($file['name'] ?? basename($file['path'])));

        if ($mode === 'preview') {
            $type = self::PREVIEWABLE[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
            abort_if($type === null, 415, 'Only audio files open in the application. Download this file instead.');

            return $disk->response($file['path'], $name, [
                'Content-Type' => $type,
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; media-src 'self'",
            ], 'inline');
        }

        return $disk->download($file['path'], $name, ['X-Content-Type-Options' => 'nosniff']);
    }
}
