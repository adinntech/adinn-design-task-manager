<?php

namespace App\Http\Controllers;

use App\Models\DesignTask;
use App\Services\Operations\SubmissionOverview;
use App\Services\PrintingFilePreviewService;
use App\Services\TaskAttachmentCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Preview of one printing file, or of one file sent with the Progress Updates of the same ticket, for whoever may
 * download it. The key is made from the stored path, so it stays with its file when others are removed.
 */
class PrintingAttachmentPreviewController extends Controller
{
    public function show(Request $request, DesignTask $task, string $key, PrintingFilePreviewService $previews): JsonResponse
    {
        $file = $this->file($request, $task, $key);
        $info = $previews->describe($file);

        return response()->json([
            'name' => $file['name'],
            'type' => strtoupper(pathinfo((string) $file['name'], PATHINFO_EXTENSION) ?: 'File'),
            'size' => ($size = (int) ($file['size'] ?? $info['bytes'] ?? 0)) ? SubmissionOverview::size($size) : '',
            'state' => $info['state'], 'kind' => $info['kind'], 'message' => $info['message'], 'reduced' => $info['reduced'], 'skipped' => $info['skipped'],
            'download' => $file['url'],
            'items' => array_map(fn (int $i) => [
                'name' => $info['items'][$i]['name'],
                'thumb' => route('tasks.printing-attachments.preview.picture', [$task, $key, $i, 'thumb']),
                'view' => route('tasks.printing-attachments.preview.picture', [$task, $key, $i, 'view']),
            ], array_keys($info['items'])),
        ])->header('Cache-Control', 'no-store');
    }

    public function picture(Request $request, DesignTask $task, string $key, int $item, string $size, PrintingFilePreviewService $previews): BinaryFileResponse
    {
        $file = $this->file($request, $task, $key);
        $path = $previews->picture($file, $item, $size);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => (@getimagesize($path) ?: [])['mime'] ?? 'image/jpeg', // only PNG / JPG files are ever kept
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** The file with this key among the files of this ticket only, with its download address as "url". */
    private function file(Request $request, DesignTask $task, string $key): array
    {
        abort_unless(PrintingAttachmentDownloadController::allows($request->user(), $task), 403);

        foreach (array_values($task->printing_attachments ?? []) as $index => $file) {
            if (hash_equals(PrintingFilePreviewService::keyFor($file), $key)) {
                return ['url' => route('tasks.printing-attachments.download', [$task, $index])] + $file;
            }
        }

        // Operations does not have the Progress Updates tab, so its files are not opened to that role here either.
        if ($request->user()->role !== 'operations') {
            foreach (app(TaskAttachmentCatalog::class)->progressFiles($task) as $file) {
                if (hash_equals(PrintingFilePreviewService::keyFor($file), $key)) {
                    return $file;
                }
            }
        }
        abort(404);
    }
}
