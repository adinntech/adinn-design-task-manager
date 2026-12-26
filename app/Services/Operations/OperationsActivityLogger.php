<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsActivityLog;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Writes the append-only Job Review History (operations_activity_logs). $extra may carry 'from' and
 * 'to' (operations status keys: Previous Status / New Status) and 'remarks' (the Remarks column);
 * they are kept in the row's meta.
 */
class OperationsActivityLogger
{
    public function log(
        DesignTask $task,
        string $category,
        string $event,
        string $description,
        ?User $user,
        ?OperationsReviewCycle $cycle = null,
        array $extra = []
    ): OperationsActivityLog {
        return OperationsActivityLog::query()->create([
            'design_task_id' => $task->id,
            'review_cycle_id' => $cycle?->id,
            'cycle_no' => $extra['cycle_no'] ?? $cycle?->cycle_no,
            'category' => $category,
            'event' => $event,
            'description' => Str::limit($description, 4000),
            'user_id' => $user?->id,
            'user_role' => $user?->role,
            'stage_key' => $extra['stage_key'] ?? null,
            'remark_code' => $extra['remark_code'] ?? null,
            'meta' => array_filter([
                ...($extra['meta'] ?? []),
                'from' => $extra['from'] ?? null,
                'to' => $extra['to'] ?? null,
                'remarks' => isset($extra['remarks']) ? Str::limit((string) $extra['remarks'], 2000) : null,
            ], fn ($v) => $v !== null && $v !== '' && $v !== []) ?: null,
            'created_at' => now(),
        ]);
    }
}
