<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive and nullable. In-house Projects: an In-house task (task_category = in_house) waits for the
 * Designer Head (status pending_head_approval) before it reaches the designer's Kanban.
 *  - inhouse_sq_ft: Total Sq. Ft. entered when the In-house task is created
 *  - dh_approval_status: pending | approved | rejected | aborted (null for every other task)
 *  - dh_decided_by / dh_decided_at / dh_reason: who decided, when, and the reason (Reject / Abort)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (! Schema::hasColumn('design_tasks', 'inhouse_sq_ft')) {
                $table->decimal('inhouse_sq_ft', 12, 2)->nullable();
            }
            if (! Schema::hasColumn('design_tasks', 'dh_approval_status')) {
                $table->string('dh_approval_status', 20)->nullable()->index();
            }
            if (! Schema::hasColumn('design_tasks', 'dh_decided_by')) {
                $table->foreignId('dh_decided_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('design_tasks', 'dh_decided_at')) {
                $table->dateTime('dh_decided_at')->nullable();
            }
            if (! Schema::hasColumn('design_tasks', 'dh_reason')) {
                $table->text('dh_reason')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('design_tasks', function (Blueprint $table) {
            if (Schema::hasColumn('design_tasks', 'dh_decided_by')) {
                $table->dropConstrainedForeignId('dh_decided_by');
            }
            foreach (['inhouse_sq_ft', 'dh_approval_status', 'dh_decided_at', 'dh_reason'] as $column) {
                if (Schema::hasColumn('design_tasks', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
