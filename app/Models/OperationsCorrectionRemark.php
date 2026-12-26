<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One failed checklist item sent to the Designer, e.g. DP-2026-0101-R03. The code is sequential per
 * Print Job across every review cycle and is protected by unique keys.
 */
class OperationsCorrectionRemark extends Model
{
    public const RESOLUTION_LABELS = ['open' => 'Open', 'addressed' => 'Resubmitted', 'resolved' => 'Resolved'];

    protected $fillable = [
        'design_task_id', 'review_cycle_id', 'sequence', 'remark_code', 'stage_key', 'item_key', 'item_label', 'reason_key',
        'issue', 'instruction', 'voice_path', 'voice_mime', 'resolution_status', 'resolved_at', 'created_by',
    ];

    protected function casts(): array
    {
        return ['sequence' => 'integer', 'resolved_at' => 'datetime'];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(OperationsReviewCycle::class, 'review_cycle_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function codeFor(string $printJobId, int $sequence): string
    {
        return $printJobId.'-R'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
    }
}
