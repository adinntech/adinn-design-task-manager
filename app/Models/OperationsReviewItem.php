<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The saved result of one checklist item: verified, failed or not_reviewed. A failed item carries the
 * stage reason (reason_key, its label in `issue`), the text remark (`instruction`) and an optional
 * voice remark (voice_path on the private local disk).
 */
class OperationsReviewItem extends Model
{
    public const RESULTS = ['verified', 'failed', 'not_reviewed'];

    /** Stored result => Review tab status (Passed / Failed / Not checked). */
    public const PASSED = 'verified';

    public const FAILED = 'failed';

    public const NOT_CHECKED = 'not_reviewed';

    /** Review tab / API status => stored result. */
    public const STATUS_TO_RESULT = ['passed' => self::PASSED, 'failed' => self::FAILED, 'not_checked' => self::NOT_CHECKED];

    public static function statusOf(?string $result): string
    {
        return match ($result) {
            self::PASSED => 'passed',
            self::FAILED => 'failed',
            default => 'not_checked',
        };
    }

    protected $fillable = ['review_stage_id', 'item_key', 'result', 'reason_key', 'issue', 'instruction', 'voice_path', 'voice_mime', 'voice_size', 'reviewed_by', 'reviewed_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime'];
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(OperationsReviewStage::class, 'review_stage_id');
    }
}
