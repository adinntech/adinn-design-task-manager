<?php

namespace App\Http\Controllers;

use App\Models\DesignTask;
use App\Services\Printing\PreviewMatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Compares the printing files of a ticket with its Progress Update previews, in short steps, and shows the artwork cut from them. */
class PreviewCheckController extends Controller
{
    public function run(Request $request, DesignTask $task, PreviewMatchService $matches): JsonResponse
    {
        abort_unless($task->canBePreparedForPrintingBy($request->user()), 403);

        return response()->json($matches->advance($task))->header('Cache-Control', 'no-store');
    }

    public function artwork(Request $request, DesignTask $task, string $item, PreviewMatchService $matches): BinaryFileResponse
    {
        abort_unless(PrintingAttachmentDownloadController::allows($request->user(), $task), 403);
        $path = $matches->artwork($task, $item);
        abort_if($path === null, 404);

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400']);
    }
}
