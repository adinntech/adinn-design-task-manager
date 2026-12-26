<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Initial Flex Ready Deadline and each later revision (with its reason). Rows are only ever added. */
class OperationsDeadlineHistory extends Model
{
    protected $fillable = ['design_task_id', 'review_cycle_id', 'kind', 'previous_deadline_at', 'deadline_at', 'reason', 'changed_by'];

    protected function casts(): array
    {
        return ['previous_deadline_at' => 'datetime', 'deadline_at' => 'datetime'];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
