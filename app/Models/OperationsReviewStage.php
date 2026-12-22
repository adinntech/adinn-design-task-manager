<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the seven verification stages in a review cycle: its status (verified = completed with every item
 * Passed, correction_required = completed with failed items, incomplete = items still being assessed or
 * changed since the stage was completed), the stage remark and its optional voice recording.
 */
class OperationsReviewStage extends Model
{
    public const RESULT_VERIFIED = 'verified';

    public const RESULT_CORRECTION = 'correction_required';

    public const RESULT_INCOMPLETE = 'incomplete';

    protected $fillable = [
        'review_cycle_id', 'stage_key', 'result', 'reasons', 'remarks', 'remarks_by', 'remarks_at', 'reviewed_by', 'saved_at',
        'voice_path', 'voice_mime', 'voice_size', 'voice_by', 'voice_at',
    ];

    protected function casts(): array
    {
        return ['saved_at' => 'datetime', 'remarks_at' => 'datetime', 'voice_at' => 'datetime', 'reasons' => 'array'];
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(OperationsReviewCycle::class, 'review_cycle_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OperationsReviewItem::class, 'review_stage_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Every checklist item has an explicit Verified / Failed result. */
    public function isComplete(): bool
    {
        return in_array($this->result, [self::RESULT_VERIFIED, self::RESULT_CORRECTION], true);
    }
}
