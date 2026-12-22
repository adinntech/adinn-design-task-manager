<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The saved state of one of the six Designer verification stages of a ticket. */
class DesignerHandoverStage extends Model
{
    public const OPEN = 'open';

    public const VERIFIED = 'verified';

    public const NOT_VERIFIED = 'not_verified';

    protected $fillable = ['design_task_id', 'stage_key', 'status', 'visited_at', 'saved_at', 'saved_by'];

    protected function casts(): array
    {
        return ['visited_at' => 'datetime', 'saved_at' => 'datetime'];
    }
}
