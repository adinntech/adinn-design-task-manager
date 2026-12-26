<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only History timeline of a Print Job (Screen 03 -> History). Rows are created through
 * OperationsActivityLogger and can never be updated or deleted through the model.
 */
class OperationsActivityLog extends Model
{
    public const UPDATED_AT = null;

    /** History filter => what it matches. Designer / Operations match the actor's role, the rest the category. */
    public const FILTERS = [
        'all' => 'All Activities',
        'designer' => 'Designer Activities',
        'operations' => 'Operations Activities',
        'files' => 'File Uploads',
        'review' => 'Review Decisions',
        'approval' => 'Approval Activities',
    ];

    /** History tab groups (filter chips), in display order. */
    public const GROUPS = [
        'submission' => 'Submission & Files',
        'review' => 'Review',
        'correction' => 'Corrections & Rework',
        'setup' => 'Production Setup',
        'approval' => 'Approval',
        'status' => 'Hold & Status',
    ];

    /** Events of the review category that change the job's state rather than review it. */
    private const STATUS_EVENTS = ['job_held', 'job_resumed', 'reset_to_new', 'status_yet_to_review'];

    /** History group of an activity from its category and event (unknown categories fall under Review). */
    public static function groupOf(?string $category, ?string $event = null): string
    {
        if (in_array($event, self::STATUS_EVENTS, true) || $category === 'head') {
            return 'status';
        }

        return match ($category) {
            'submission', 'files' => 'submission',
            'correction', 'rework' => 'correction',
            'setup' => 'setup',
            'approval' => 'approval',
            default => 'review',
        };
    }

    protected $fillable = [
        'design_task_id', 'review_cycle_id', 'cycle_no', 'category', 'event', 'description',
        'user_id', 'user_role', 'stage_key', 'remark_code', 'meta', 'created_at',
    ];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime', 'cycle_no' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Operations history records are read-only.'));
        static::deleting(fn () => throw new LogicException('Operations history records cannot be deleted.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
