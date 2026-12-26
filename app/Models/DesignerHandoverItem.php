<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The explicit Verified / Not Verified result of one Designer checklist item. */
class DesignerHandoverItem extends Model
{
    public const VERIFIED = 'verified';

    public const NOT_VERIFIED = 'not_verified';

    protected $fillable = ['design_task_id', 'stage_key', 'item_key', 'result', 'checked_by', 'checked_at'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime'];
    }
}
