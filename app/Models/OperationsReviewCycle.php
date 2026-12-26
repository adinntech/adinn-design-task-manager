<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One review round of a Print Job (Screen 03). Cycle 1 is the original submission; each Designer
 * resubmission after a correction opens the next cycle. A finished cycle is never changed again.
 */
class OperationsReviewCycle extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_CORRECTION_REQUESTED = 'correction_requested';

    public const STATUS_VERIFIED = 'verified';

    protected $fillable = [
        'design_task_id', 'cycle_no', 'rework_no', 'status', 'printing_method',
        'resubmitted_by', 'resubmitted_at', 'resubmission_note',
        'started_by', 'started_at', 'completed_at', 'outcome',
        'correction_requested_by', 'correction_requested_at', 'rework_deadline_at', 'reviewed_links', 'verified_by', 'verified_at', 'approved_version',
    ];

    protected function casts(): array
    {
        return [
            'cycle_no' => 'integer',
            'rework_no' => 'integer',
            'resubmitted_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'correction_requested_at' => 'datetime',
            'rework_deadline_at' => 'datetime',
            'reviewed_links' => 'array',
            'verified_at' => 'datetime',
            'approved_version' => 'integer',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(OperationsReviewStage::class, 'review_cycle_id');
    }

    public function remarks(): HasMany
    {
        return $this->hasMany(OperationsCorrectionRemark::class, 'review_cycle_id')->orderBy('sequence');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** Review results can still be saved (started, not yet sent for correction or verified). */
    public function isOpen(): bool
    {
        return $this->status === self::STATUS_IN_REVIEW;
    }

    public function label(): string
    {
        return self::labelFor($this->rework_no);
    }

    public static function labelFor(int $reworkNo): string
    {
        return $reworkNo === 0 ? 'Original Submission' : 'Rework '.$reworkNo;
    }
}
