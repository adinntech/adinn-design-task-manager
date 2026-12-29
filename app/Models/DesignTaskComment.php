<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DesignTaskComment extends Model
{
    /** Messages sent from the Job Chat panel before it was merged into the task chat; they are part of the one thread. */
    public const CONTEXT_OPERATIONS_GROUP = 'operations_group';

    protected $fillable = [
        'design_task_id',
        'user_id',
        'status_at_comment',
        'context',
        'recipients',
        'comment',
    ];

    protected $casts = [
        // The people a message tagged (@mentions): [{id, name, role, via?, via_label?}]. NULL for untagged messages.
        'recipients' => 'array',
    ];

    /** The job's one chat thread (every role): every message except the clarification thread's. */
    public static function thread(int $taskId): Builder
    {
        return static::query()
            ->where('design_task_id', $taskId)
            ->where(fn (Builder $q) => $q->whereNull('context')->orWhere('context', '!=', 'clarification'));
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(DesignTaskCommentAttachment::class);
    }
}
