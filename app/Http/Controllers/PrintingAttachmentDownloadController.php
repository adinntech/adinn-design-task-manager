<?php

namespace App\Http\Controllers;

use App\Models\DesignTask;
use App\Models\User;
use App\Services\Operations\IncomingSubmissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Downloads a file saved on the Prepare Printing File stage, addressed by index (never by client path). */
class PrintingAttachmentDownloadController extends Controller
{
    public function __invoke(Request $request, DesignTask $task, int $index)
    {
        abort_unless(self::allows($request->user(), $task), 403);

        $file = array_values($task->printing_attachments ?? [])[$index] ?? null;
        abort_unless($file !== null, 404);

        $disk = Storage::disk($file['disk'] ?? 'spaces');
        abort_unless($disk->exists($file['path']), 404);

        return $disk->download($file['path'], str_replace(["\r", "\n", '"'], '', $file['name']));
    }

    /** Who may open the printing files of a ticket (download and preview). */
    public static function allows(User $user, DesignTask $task): bool
    {
        return match ($user->role) {
            'admin' => true,
            // Only submissions in the Operations user's own verticals (same rule as Incoming Submissions).
            'operations' => app(IncomingSubmissionService::class)->canView($user, $task),
            'designer' => (int) $task->designer_id === (int) $user->id,
            'bd' => (int) $task->assigned_by === (int) $user->id,
            default => false,
        };
    }
}
