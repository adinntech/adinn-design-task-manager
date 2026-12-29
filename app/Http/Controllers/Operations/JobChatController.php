<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Services\Operations\JobGroupChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Job Chat panel (partials.job-group-chat) of the Operational Team, Operational Head, Printing Manager and Printers:
 * the job's one task chat, shared with BD and the Designer (App\Services\Operations\JobGroupChatService). Every
 * call checks that the user may open the job, whatever page it comes from.
 */
class JobChatController extends Controller
{
    public function __construct(private readonly JobGroupChatService $chat) {}

    /** The conversation. ?read=1 (the panel is open): everything shown counts as read. */
    public function show(Request $request, string $printJobId): JsonResponse
    {
        $user = $request->user();
        $task = $this->chat->task($user, $printJobId);
        $messages = $this->chat->messages($task);
        $lastRead = $this->chat->lastRead($user, $task);
        $unread = $messages->filter(fn ($c) => $c->id > $lastRead && (int) $c->user_id !== (int) $user->id)->count();
        if ($request->boolean('read') && $messages->isNotEmpty()) {
            $this->chat->markRead($user, $task, (int) $messages->last()->id);
        }
        $files = $messages->flatMap(fn ($c) => $c->attachments->map(fn ($a) => [
            'file' => $a,
            'by' => (int) $c->user_id === (int) $user->id ? 'You' : ($c->user?->name ?? 'User'),
            'at' => $c->created_at,
        ]));

        return response()->json([
            'job' => $task->task_id,
            'task' => (int) $task->id, // for the chat file uploader (the same one as the task chat)
            'title' => (string) $task->task_name,
            'count' => $messages->count(),
            'last' => (int) ($messages->last()?->id ?? 0),
            'unread' => $request->boolean('read') ? 0 : $unread,
            'files' => $files->count(),
            'mentionables' => $this->chat->mentionables($task, $user),
            'body' => view('partials.job-group-chat-messages', ['messages' => $messages, 'me' => $user, 'lastRead' => $lastRead])->render(),
            'files_html' => view('partials.job-group-chat-files', ['files' => $files])->render(),
        ]);
    }

    /** The unread count only (chat buttons). */
    public function unread(Request $request, string $printJobId): JsonResponse
    {
        $user = $request->user();

        return response()->json(['unread' => $this->chat->unreadCount($user, $this->chat->task($user, $printJobId))]);
    }

    public function store(Request $request, string $printJobId): JsonResponse
    {
        $data = $request->validate([
            'comment' => ['required', 'string', 'max:'.JobGroupChatService::MAX_MESSAGE],
            'mentions' => ['nullable', 'array', 'max:50'],
            'mentions.*' => ['string', 'max:40'],
            'upload_ids' => ['nullable', 'string', 'max:200'],
        ], [
            'comment.required' => 'Type a message.',
        ]);

        $user = $request->user();
        $task = $this->chat->task($user, $printJobId);
        $comment = $this->chat->post($user, $task, $data['comment'], $data['mentions'] ?? [], $data['upload_ids'] ?? null);

        return response()->json(['id' => $comment->id], 201);
    }
}
