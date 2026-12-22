<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operations Head control of a job: On Hold (temporary, released by the Head) or Rejected (permanent).
 * Additive only: four nullable columns. The job's own statuses (status, operations_status, the printing
 * allocation) are never changed by the Head, so Release returns the job exactly to where it was.
 * Every Hold / Release / Reject is also written to the append-only operations_activity_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('design_tasks', 'head_control')) {
                $table->string('head_control', 20)->nullable()->index(); // null | hold | rejected
            }
            if (! Schema::hasColumn('design_tasks', 'head_control_reason')) {
                $table->text('head_control_reason')->nullable();
            }
            if (! Schema::hasColumn('design_tasks', 'head_control_at')) {
                $table->dateTime('head_control_at')->nullable();
            }
            if (! Schema::hasColumn('design_tasks', 'head_control_by')) {
                $table->foreignId('head_control_by')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        // Only the columns this migration added.
        Schema::table('design_tasks', function (Blueprint $table) {
            if (Schema::hasColumn('design_tasks', 'head_control_by')) {
                $table->dropConstrainedForeignId('head_control_by');
            }
            foreach (['head_control_at', 'head_control_reason', 'head_control'] as $column) {
                if (Schema::hasColumn('design_tasks', $column)) {
                    if ($column === 'head_control') {
                        $table->dropIndex(['head_control']);
                    }
                    $table->dropColumn($column);
                }
            }
        });
    }
};
