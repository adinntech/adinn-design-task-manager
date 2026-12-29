<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\DesignTaskComment;
use App\Models\User;
use App\Notifications\JobChatMentionNotification;
use App\Services\CloudMultipartUploadService;
use App\Services\TaskNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Job Chat: the one task chat of a job (design_task_comments, every message but the clarification thread), shared
 * by BD, the Designer, and, once the job is with Operations, the Operational Team, Operational Head, Printing
 * Manager and Printers. The operations roles see the whole conversation, BD <-> Designer history included.
 *
 * Who may use it: BD and the Designer as before (their own task pages and controllers); an operations role
 * user only for a job they may open (IncomingSubmissionService::scopeFor): the Operational Team of the job's
 * vertical, the Head (every vertical), the Printing Manager (approved jobs), a Printer once a machine is allocated.
 *
 * Messages may tag (@mention) people or a role group of the job; tags are kept in design_task_comments.recipients.
 */
class JobGroupChatService
{
    /** The operations roles that use this chat through the Job Chat panel (BD and the Designer use their task page). */
    public const ROLES = ['operations', 'operations_head', 'printing_manager', 'printer', 'designer_head'];

    public const ROLE_LABELS = [
        'bd' => 'BD',
        'designer' => 'Designer',
        'designer_head' => 'Designer Head',
        'operations' => 'Operational Team',
        'operations_head' => 'Operational Head',
        'printing_manager' => 'Printing Manager',
        'printer' => 'Printer',
    ];

    /** Order of the people in the chat (participants()). */
    private const GROUP_ORDER = ['bd', 'designer', 'designer_head', 'operations_head', 'operations', 'printing_manager', 'printer'];

    /**
     * Tag People: the roles whose people can be tagged, in the order they are listed (BD, Designer, Operational
     * Head, Designer Head, Printing Manager, the Printers). Individual people only: there are no role-group tags.
     */
    public const TAG_ORDER = ['bd', 'designer', 'operations_head', 'designer_head', 'printing_manager', 'printer'];

    public const MAX_MESSAGE = 10000;

    /** @var array<string, bool> Schema checks, once per request. */
    private static array $schema = [];

    /**
     * Whether the chat's own storage exists: design_task_comments.recipients (tags) and design_task_chat_reads
     * (read state). Until their migrations run, the chat still works: messages are stored untagged, and no
     * unread count is shown.
     */
    public static function storesTags(): bool
    {
        return self::$schema['tags'] ??= Schema::hasColumn('design_task_comments', 'recipients');
    }

    public static function tracksReads(): bool
    {
        return self::$schema['reads'] ??= Schema::hasTable('design_task_chat_reads');
    }

    public function __construct(private readonly IncomingSubmissionService $jobs) {}

    public static function roleLabel(?string $role): string
    {
        return self::ROLE_LABELS[$role] ?? User::ROLE_LABELS[$role] ?? ucwords(str_replace('_', ' ', (string) $role));
    }

    /** An operations role user who may open this job (and so its chat). */
    public function canAccess(?User $user, DesignTask $task): bool
    {
        return $user !== null
            && $user->is_active
            && in_array($user->role, self::ROLES, true)
            && $this->jobs->scopeFor($user)->whereKey($task->id)->exists();
    }

    /** The job by its Print Job ID (task_id), or 404 when the user may not open it (no hint that it exists). */
    public function task(User $user, string $printJobId): DesignTask
    {
        $task = DesignTask::query()->where('task_id', $printJobId)->first();
        abort_unless($task && $this->canAccess($user, $task), 404);

        return $task;
    }

    /** Everyone who takes part in this job's chat (who can be tagged), except $except. */
    public function participants(DesignTask $task, ?User $except = null): Collection
    {
        $people = User::query()->where('is_active', true)->whereKey(array_filter([$task->assigned_by, $task->designer_id]))
            ->get(['id', 'name', 'role', 'is_active'])
            ->filter(fn (User $u) => ((int) $u->id === (int) $task->assigned_by && $u->role === 'bd') || ((int) $u->id === (int) $task->designer_id && $u->role === 'designer'));

        $ops = User::query()->whereIn('role', self::ROLES)->where('is_active', true)
            ->get(['id', 'name', 'role', 'is_active', 'operation_verticals'])
            ->filter(fn (User $u) => $this->canAccess($u, $task));

        $order = array_flip(self::GROUP_ORDER);

        return $people->concat($ops)
            ->unique('id')
            ->reject(fn (User $u) => $except && (int) $u->id === (int) $except->id)
            ->sortBy(fn (User $u) => sprintf('%02d %s', $order[$u->role] ?? 99, mb_strtolower($u->name)))
            ->values();
    }

    /** The people the sender can tag in this job (Tag People and @), in TAG_ORDER; never the sender. */
    public function taggable(DesignTask $task, User $sender): Collection
    {
        $order = array_flip(self::TAG_ORDER);

        return $this->participants($task, $sender)
            ->filter(fn (User $u) => isset($order[$u->role]))
            ->sortBy(fn (User $u) => sprintf('%02d %010d', $order[$u->role], $u->id))
            ->values();
    }

    /**
     * What Tag People (and the @ list) offers: each person who can be tagged, by their registered name, with the
     * role they have in the job.
     *
     * @return array<int, array{token: string, label: string, sub: string, role: string, group: bool, empty: bool}>
     */
    public function mentionables(DesignTask $task, User $sender): array
    {
        return $this->taggable($task, $sender)
            ->map(fn (User $u) => ['token' => 'u:'.$u->id, 'label' => $u->name, 'sub' => self::roleLabel($u->role), 'role' => $u->role, 'group' => false, 'empty' => false])
            ->all();
    }

    /**
     * The people the tokens tag ("u:<id>", one person each), checked against the people who can be tagged in
     * this job (taggable()); a group token ("r:<role>") is refused. Returns the recipients snapshot to store, or null when nothing is tagged.
     *
     * @param  array<int, mixed>  $tokens
     */
    public function resolveMentions(User $sender, DesignTask $task, array $tokens): ?array
    {
        $tokens = array_values(array_unique(array_filter(array_map(fn ($t) => is_string($t) ? trim($t) : '', $tokens))));
        if ($tokens === []) {
            return null;
        }
        if (count($tokens) > 50) {
            throw ValidationException::withMessages(['mentions' => 'You can tag up to 50 people in one message.']);
        }

        $people = $this->taggable($task, $sender)->keyBy('id');
        $tagged = [];
        foreach ($tokens as $token) {
            if (preg_match('/^u:(\d+)$/', $token, $m)) {
                $u = $people[(int) $m[1]] ?? null;
                if (! $u) {
                    throw ValidationException::withMessages(['mentions' => 'You can tag only people who take part in this job\'s chat.']);
                }
                $tagged[$u->id] ??= ['id' => $u->id, 'name' => $u->name, 'role' => $u->role];
            } elseif (str_starts_with($token, 'r:')) {
                throw ValidationException::withMessages(['mentions' => 'Tag individual people: group tags are not used.']);
            } else {
                throw ValidationException::withMessages(['mentions' => 'A tag in this message is not valid.']);
            }
        }

        return array_values($tagged);
    }

    /** Oldest first. */
    public function messages(DesignTask $task): Collection
    {
        return DesignTaskComment::thread($task->id)
            ->with(['user:id,name,role', 'attachments'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Posts a message from the Job Chat panel (operations roles), in the same thread BD and the Designer use.
     * Everyone who is told about every message today (BD, Designer, Designer Head, Admin) is told about it as
     * before; tagged operations role users get a mention notification.
     */
    public function post(User $sender, DesignTask $task, string $text, array $mentionTokens = [], ?string $uploadIds = null): DesignTaskComment
    {
        abort_unless($this->canAccess($sender, $task), 403);

        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withMessages(['comment' => 'Type a message.']);
        }
        if (mb_strlen($text) > self::MAX_MESSAGE) {
            throw ValidationException::withMessages(['comment' => 'A message can have up to '.self::MAX_MESSAGE.' characters.']);
        }

        $recipients = $this->resolveMentions($sender, $task, $mentionTokens);
        $uploads = app(CloudMultipartUploadService::class)->resolveCommentUploads($sender, $task, $uploadIds);

        $comment = DB::transaction(function () use ($sender, $task, $text, $recipients, $uploads) {
            $comment = DesignTaskComment::create([
                'design_task_id' => $task->id,
                'user_id' => $sender->id,
                'status_at_comment' => (string) $task->status,
                'context' => 'comment',
                'comment' => $text,
            ] + self::recipientsColumn($recipients));

            if ($uploads !== []) {
                app(CloudMultipartUploadService::class)->attachToComment($comment, $task, $uploads);
            }

            return $comment;
        });

        $this->markRead($sender, $task, (int) $comment->id);
        app(TaskNotificationService::class)->commentAdded($task->fresh(), $sender, $text);
        $this->notifyMentions($comment, $task, $sender, $recipients);

        return $comment;
    }

    /** Tagged operations role users (BD and the Designer already get the task chat's notification for every message). */
    /** The recipients column of a new message: only for a tagged message, and only once the column exists. */
    public static function recipientsColumn(?array $recipients): array
    {
        return $recipients && self::storesTags() ? ['recipients' => $recipients] : [];
    }

    /**
     * The targeted notification ("You were mentioned in Job Chat"): only the people the sender selected (To: or
     * @tag), of any role, who still take part in the job. Everyone with access still sees the message in the chat.
     */
    public function notifyMentions(DesignTaskComment $comment, DesignTask $task, User $sender, ?array $recipients = null): void
    {
        $ids = collect($recipients ?? $comment->recipients ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->all();
        if ($ids === []) {
            return;
        }
        $allowed = $this->participants($task, $sender)->pluck('id')->map(fn ($id) => (int) $id)->all();
        User::query()->whereKey(array_values(array_intersect($ids, $allowed)))->where('is_active', true)->get()
            ->each(function (User $u) use ($task, $sender, $comment) {
                try { // as TaskNotificationService::send(): a broadcast failure never stops the message
                    $u->notify(new JobChatMentionNotification($task, $sender, (string) $comment->comment));
                } catch (\Throwable $e) {
                    Log::warning('Job chat mention notification failed', ['recipient_id' => $u->id, 'error' => $e->getMessage()]);
                }
            });
    }

    public function lastRead(User $user, DesignTask $task): int
    {
        if (! self::tracksReads()) {
            return PHP_INT_MAX; // no read state yet: nothing counts as unread
        }

        return (int) DB::table('design_task_chat_reads')->where('user_id', $user->id)->where('design_task_id', $task->id)->value('last_read_comment_id');
    }

    /** Messages of others after what the user last read. */
    public function unreadCount(User $user, DesignTask $task): int
    {
        return DesignTaskComment::thread($task->id)->where('id', '>', $this->lastRead($user, $task))->where('user_id', '!=', $user->id)->count();
    }

    public function markRead(User $user, DesignTask $task, ?int $upTo = null): void
    {
        if (! self::tracksReads()) {
            return;
        }
        $upTo ??= (int) DesignTaskComment::thread($task->id)->max('id');
        if ($upTo <= $this->lastRead($user, $task)) {
            return;
        }
        DB::table('design_task_chat_reads')->upsert(
            [['user_id' => $user->id, 'design_task_id' => $task->id, 'last_read_comment_id' => $upTo, 'created_at' => now(), 'updated_at' => now()]],
            ['user_id', 'design_task_id'],
            ['last_read_comment_id', 'updated_at'],
        );
    }
}
