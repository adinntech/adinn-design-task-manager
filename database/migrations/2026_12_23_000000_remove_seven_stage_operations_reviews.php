<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Operational Team: removes Job Reviews saved under the earlier (seven-stage and first Screen 03)
 * checklists and puts those jobs back to New, so they are reviewed again with the six stages.
 *
 * A job is affected when any of its review stages is stored under a key that is not one of the six
 * current stage keys. For each affected job it deletes the review rounds (with their stages and
 * checklist items), rework corrections, Flex Ready Deadline history and any outsource details, and
 * resets the job: operations_status = received, Production Method / deadline / rework count / hold
 * cleared. A job sent back to the Designer (status rework) returns to Operations as completed.
 *
 * Kept: the job itself (Task ID, Print ID, handover, files, links) and its Job History
 * (operations_activity_logs), with one new entry recording the removal. Recorded files on disk are
 * not deleted. Jobs already approved / sent to outsource are left untouched.
 *
 * Irreversible: down() cannot bring the deleted review data back. Back up the database first.
 */
return new class extends Migration
{
    /** The six current stage keys (fixed here so this migration does not change with the app code). */
    private const SIX_STAGES = [
        'content_verification', 'size_dimension_check', 'media_material_check',
        'artwork_quality_check', 'reference_matching_check', 'final_file_check',
    ];

    /** Finished jobs keep their review records. */
    private const FINISHED = ['approved', 'outsource_pending', 'outsource_details_pending'];

    public function up(): void
    {
        $taskIds = DB::table('operations_review_stages as s')
            ->join('operations_review_cycles as c', 'c.id', '=', 's.review_cycle_id')
            ->whereNotIn('s.stage_key', self::SIX_STAGES)
            ->distinct()->orderBy('c.design_task_id')->pluck('c.design_task_id');

        foreach ($taskIds as $taskId) {
            DB::transaction(function () use ($taskId) {
                $task = DB::table('design_tasks')->where('id', $taskId)->lockForUpdate()->first();
                if (! $task || in_array($task->operations_status, self::FINISHED, true)) {
                    return;
                }

                $cycles = DB::table('operations_review_cycles')->where('design_task_id', $taskId)->count();
                $remarks = DB::table('operations_correction_remarks')->where('design_task_id', $taskId)->delete();
                DB::table('operations_deadline_histories')->where('design_task_id', $taskId)->delete();
                DB::table('operations_outsource_jobs')->where('design_task_id', $taskId)->delete();
                // Stages and checklist items go with their cycle (ON DELETE CASCADE); History rows keep
                // their entry with review_cycle_id set to NULL (ON DELETE SET NULL).
                DB::table('operations_review_cycles')->where('design_task_id', $taskId)->delete();

                $now = now();
                $status = $task->status === 'rework' ? 'completed' : $task->status;
                DB::table('design_tasks')->where('id', $taskId)->update([
                    'status' => $status,
                    'operations_status' => 'received',
                    'printing_method' => null,
                    'printing_method_set_by' => null,
                    'printing_method_set_at' => null,
                    'flex_ready_deadline_initial_at' => null,
                    'flex_ready_deadline_at' => null,
                    'operations_rework_count' => 0,
                    'operations_status_before_hold' => null,
                    'operations_held_at' => null,
                    'operations_held_by' => null,
                    // assigned_at is defined ON UPDATE CURRENT_TIMESTAMP: keep its value.
                    'assigned_at' => DB::raw('`assigned_at`'),
                    'updated_at' => $now,
                ]);

                if ($status !== $task->status) {
                    DB::table('design_task_status_histories')->insert([
                        'design_task_id' => $taskId,
                        'from_status' => $task->status,
                        'to_status' => $status,
                        'changed_by' => $task->operations_handed_over_by ?? $task->assigned_by,
                        'change_source' => 'operations_review_reset',
                        'note' => 'Earlier Operations review removed; the job is back with Operations as New.',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                DB::table('operations_activity_logs')->insert([
                    'design_task_id' => $taskId,
                    'review_cycle_id' => null,
                    'cycle_no' => null,
                    'category' => 'review',
                    'event' => 'old_review_removed',
                    'description' => "Review saved with the earlier checklist removed ({$cycles} review ".($cycles === 1 ? 'round' : 'rounds').", {$remarks} rework ".($remarks === 1 ? 'correction' : 'corrections').'). The job is back to New for a fresh six-stage review.',
                    'user_id' => null,
                    'user_role' => null,
                    'stage_key' => null,
                    'remark_code' => null,
                    'meta' => json_encode(['from' => $task->operations_status, 'to' => 'received']),
                    'created_at' => $now,
                ]);
            });
        }
    }

    public function down(): void
    {
        // Irreversible: the removed review data cannot be restored (use the database backup).
    }
};
