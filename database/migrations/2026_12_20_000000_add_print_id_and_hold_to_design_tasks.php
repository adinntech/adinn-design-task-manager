<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Operational Team: a stored, unique Print ID per job (given when the job is first received from the
 * Designer, never changed by rework) and the Hold status (the status to resume to, who held it, when).
 *
 * Additive only. The backfill writes only the new print_id column, and only where it is empty, for jobs
 * already handed over to Operations (same value the screens showed before: PF- + the Task ID number).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->string('print_id', 40)->nullable()->unique()->after('task_id');
            $table->string('operations_status_before_hold', 40)->nullable()->after('operations_status');
            $table->timestamp('operations_held_at')->nullable()->after('operations_status_before_hold');
            $table->foreignId('operations_held_by')->nullable()->after('operations_held_at')->constrained('users')->nullOnDelete();
        });

        DB::table('design_tasks')->whereNotNull('operations_status')->whereNull('print_id')->orderBy('id')
            ->select(['id', 'task_id'])
            ->chunkById(200, function ($rows) {
                foreach ($rows as $row) {
                    DB::table('design_tasks')->where('id', $row->id)->whereNull('print_id')
                        ->update(['print_id' => 'PF-'.preg_replace('/^DT-/i', '', (string) $row->task_id)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operations_held_by');
            $table->dropUnique(['print_id']);
            $table->dropColumn(['print_id', 'operations_status_before_hold', 'operations_held_at']);
        });
    }
};
