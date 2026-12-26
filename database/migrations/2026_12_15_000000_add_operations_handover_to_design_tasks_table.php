<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operations handover. `design_tasks.status` stays the Designer-workflow status
 * (BD's "Move to Operations" sets it to `completed` for the Designer), while the
 * independent `operations_status` tracks the Operations workflow. A non-null
 * operations_status means the task is an active Operations task.
 *
 * Legacy `prepare_printing_file` tasks are converted (never deleted): the Designer
 * side becomes `completed`, the task enters Operations as `received`, a status
 * history row records the conversion, and any WeTransfer links from the old
 * Printing File mails are carried over. design_task_printing_file_mails is kept
 * untouched as a historical record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->string('operations_status', 40)->nullable()->index();
            $table->timestamp('operations_handed_over_at')->nullable();
            $table->foreignId('operations_handed_over_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('wetransfer_links')->nullable();
        });

        $now = now();

        DB::table('design_tasks')->where('status', 'prepare_printing_file')->orderBy('id')->each(function ($task) use ($now) {
            $links = [];

            if (Schema::hasTable('design_task_printing_file_mails')) {
                foreach (DB::table('design_task_printing_file_mails')->where('design_task_id', $task->id)->get() as $mail) {
                    $decoded = json_decode((string) ($mail->transfer_urls ?? ''), true);
                    foreach (is_array($decoded) ? $decoded : [$mail->transfer_url ?? null] as $url) {
                        if (is_string($url) && trim($url) !== '') {
                            $links[] = trim($url);
                        }
                    }
                }
            }

            DB::table('design_tasks')->where('id', $task->id)->update([
                'status' => 'operations',
                'operations_status' => 'received',
                'operations_handed_over_at' => $now,
                'wetransfer_links' => $links ? json_encode(array_values(array_unique($links))) : null,
            ]);

            DB::table('design_task_status_histories')->insert([
                'design_task_id' => $task->id,
                'from_status' => 'prepare_printing_file',
                'to_status' => 'operations',
                'changed_by' => $task->assigned_by,
                'change_source' => 'operations_migration',
                'note' => 'Legacy Prepare Printing File task handed over to Operations.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operations_handed_over_by');
            $table->dropColumn(['operations_status', 'operations_handed_over_at', 'wetransfer_links']);
        });
    }
};
