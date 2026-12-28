<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What the Designer sent to BD for one Operations rework round, and BD's answer: verified, or sent back (then a new attempt follows). */
class OperationsReworkSubmission extends Model
{
    protected $fillable = [
        'design_task_id', 'review_cycle_id', 'rework_no', 'attempt', 'checklist', 'remarks', 'files', 'links', 'previous_handover',
        'submitted_by', 'submitted_at', 'verified_by', 'verified_at', 'returned_by', 'returned_at', 'return_reason',
    ];

    protected function casts(): array
    {
        return [
            'rework_no' => 'integer', 'attempt' => 'integer', 'checklist' => 'array', 'files' => 'array', 'links' => 'array', 'previous_handover' => 'array',
            'submitted_at' => 'datetime', 'verified_at' => 'datetime', 'returned_at' => 'datetime',
        ];
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(DesignTask::class, 'design_task_id');
    }

    public function cycle(): BelongsTo
    {
        return $this->belongsTo(OperationsReviewCycle::class, 'review_cycle_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }
}
