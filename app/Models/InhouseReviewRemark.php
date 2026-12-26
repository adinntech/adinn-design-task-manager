<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** BD's rework remark on one checklist item of an In-house job's printing files (see InhouseProjectService::sendBack()). */
class InhouseReviewRemark extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['design_task_id', 'review_no', 'stage_key', 'item_key', 'item_label', 'issue', 'instruction', 'created_by', 'resolved_at'];

    protected function casts(): array
    {
        return ['review_no' => 'integer', 'resolved_at' => 'datetime'];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
