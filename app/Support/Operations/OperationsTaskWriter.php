<?php

namespace App\Support\Operations;

use App\Models\DesignTask;
use Illuminate\Support\Facades\DB;

/**
 * Saves Operational Team changes to a design task without touching its assignment time.
 *
 * design_tasks.assigned_at is defined ON UPDATE CURRENT_TIMESTAMP (an implicit MariaDB default from
 * the original migration), so any ordinary UPDATE of the row resets it to "now". Operations writes
 * go through here instead: the same single UPDATE Eloquent would run (dirty columns + updated_at),
 * plus `assigned_at = assigned_at`, which the database treats as an explicit value and so keeps.
 *
 * Only the Operational Team uses this; other modules and the column definition are unchanged.
 * DesignTask has no model events or observers, so none are skipped.
 */
final class OperationsTaskWriter
{
    /** Same contract as $task->update($attributes): fill, save the changes, return true. */
    public static function update(DesignTask $task, array $attributes): bool
    {
        $task->fill($attributes);

        if (! $task->isDirty()) {
            return true;
        }

        if ($task->usesTimestamps()) {
            $task->updateTimestamps();
        }

        $dirty = $task->getDirty();
        $task->newQueryWithoutScopes()->whereKey($task->getKey())->toBase()
            ->update($dirty + ['assigned_at' => DB::raw('`assigned_at`')]);

        $task->syncChanges();
        $task->syncOriginal();

        return true;
    }
}
