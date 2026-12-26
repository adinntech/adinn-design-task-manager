<?php

namespace App\Console\Commands;

use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Services\Operations\IncomingSubmissionService;
use App\Services\Operations\OperationsActivityLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use App\Support\Operations\OperationsTaskWriter;

/**
 * Operational module only: puts a Verified (In-house approved) job back to New so the
 * Operational Team can review it again from the start. Only operations_status changes on the
 * job; every other detail (Print ID, client, files, Production Method...) stays as it is.
 * Earlier review cycles are kept untouched (they stay in History); a new pending cycle is added
 * and reviewed in full. Dry run unless --force.
 */
class ResetOperationsJobToNew extends Command
{
    protected $signature = 'operations:reset-job-to-new {ref : Print ID (PF-2026-00112) or Task ID (DT-2026-00112)} {--force : Actually apply}';

    protected $description = 'Put a Verified Operations job back to New for a fresh Operational Team review';

    public function handle(OperationsActivityLogger $activity): int
    {
        $ref = (string) $this->argument('ref');
        $task = DesignTask::query()->where('print_id', $ref)->orWhere('task_id', $ref)->first();

        if (! $task) {
            $this->error('Job not found.');

            return self::FAILURE;
        }

        $cycle = OperationsReviewCycle::query()->where('design_task_id', $task->id)->orderByDesc('cycle_no')->first();

        if ($task->status !== 'completed' || $task->operations_status !== 'approved' || $cycle?->status !== OperationsReviewCycle::STATUS_VERIFIED) {
            $this->error("Only a Verified job can be reset (status '{$task->status}', operations status '{$task->operations_status}', latest cycle '".($cycle->status ?? 'none')."').");

            return self::FAILURE;
        }

        $printId = IncomingSubmissionService::printIdOf($task);
        $this->info("{$task->task_id} / {$printId} - {$task->task_name}");
        $this->line("Operations status: approved (Verified) -> received (New). New review cycle: ".($cycle->cycle_no + 1).'. Earlier cycles kept.');

        if (! $this->option('force')) {
            $this->warn('Dry run. Re-run with --force to apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($task, $activity, $printId) {
            $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);
            $last = OperationsReviewCycle::query()->where('design_task_id', $locked->id)->orderByDesc('cycle_no')->lockForUpdate()->first();

            if ($locked->operations_status !== 'approved' || $last?->status !== OperationsReviewCycle::STATUS_VERIFIED) {
                throw new \RuntimeException('The job changed meanwhile; nothing was reset.');
            }

            OperationsTaskWriter::update($locked, ['operations_status' => 'received']);

            $next = OperationsReviewCycle::query()->create([
                'design_task_id' => $locked->id,
                'cycle_no' => $last->cycle_no + 1,
                'rework_no' => (int) $locked->operations_rework_count,
                'status' => OperationsReviewCycle::STATUS_PENDING,
                'printing_method' => $locked->printing_method,
            ]);

            $activity->log($locked, 'review', 'reset_to_new', "Job reset to New for a fresh Operational Team review (Print ID {$printId} kept; earlier review cycles kept in History).", null, $next);
        });

        $this->info('Done. The job is New in Incoming Submissions.');

        return self::SUCCESS;
    }
}
