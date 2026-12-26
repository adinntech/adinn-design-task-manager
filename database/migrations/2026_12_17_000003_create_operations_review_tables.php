<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operational Team -> Screen 03 (Submission Details & Creative Review). New tables only; nothing
 * existing is changed.
 *
 *  operations_review_cycles       one row per review round of a Print Job: cycle 1 is the original
 *                                 submission, cycle N+1 starts when the Designer resubmits after a
 *                                 correction (rework_no = N). Rows are never reused or overwritten.
 *  operations_review_stages       the saved result of one of the seven stages in a cycle
 *  operations_review_items        the saved result of one checklist item in a stage
 *  operations_correction_remarks  the failed items sent to the Designer, with remark IDs such as
 *                                 DP-2026-0101-R01; (design_task_id, sequence) and remark_code are
 *                                 unique so a remark ID can never be issued twice
 *  operations_deadline_histories  initial Flex Ready Deadline and every later revision (with reason)
 *  operations_activity_logs       append-only History timeline of the Print Job (no updated_at)
 *
 * Creative file versions stay in design_tasks.printing_attachments (the existing storage): each
 * entry now also carries version / uploaded_by / uploaded_at / review_cycle.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('operations_review_cycles')) {
            Schema::create('operations_review_cycles', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->unsignedSmallInteger('cycle_no');
                $table->unsignedSmallInteger('rework_no')->default(0);
                // pending (waiting for Start Review) | in_review | correction_requested | verified
                $table->string('status', 30)->default('pending');
                $table->string('printing_method', 20)->nullable();
                $table->foreignId('resubmitted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('resubmitted_at')->nullable();
                $table->text('resubmission_note')->nullable();
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('started_at')->nullable();
                $table->dateTime('completed_at')->nullable();
                // correction_required | verified
                $table->string('outcome', 30)->nullable();
                $table->foreignId('correction_requested_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('correction_requested_at')->nullable();
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('verified_at')->nullable();
                $table->timestamps();

                $table->unique(['design_task_id', 'cycle_no'], 'ops_review_cycles_task_cycle_unique');
            });
        }

        if (! Schema::hasTable('operations_review_stages')) {
            Schema::create('operations_review_stages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('review_cycle_id')->constrained('operations_review_cycles')->cascadeOnDelete();
                $table->string('stage_key', 40);
                // verified | correction_required | incomplete (saved with items not yet reviewed)
                $table->string('result', 30)->nullable();
                $table->text('remarks')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('saved_at')->nullable();
                $table->timestamps();

                $table->unique(['review_cycle_id', 'stage_key'], 'ops_review_stages_cycle_stage_unique');
            });
        }

        if (! Schema::hasTable('operations_review_items')) {
            Schema::create('operations_review_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('review_stage_id')->constrained('operations_review_stages')->cascadeOnDelete();
                $table->string('item_key', 60);
                // verified | failed | not_reviewed
                $table->string('result', 20)->default('not_reviewed');
                $table->text('issue')->nullable();
                $table->text('instruction')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->dateTime('reviewed_at')->nullable();
                $table->timestamps();

                $table->unique(['review_stage_id', 'item_key'], 'ops_review_items_stage_item_unique');
            });
        }

        if (! Schema::hasTable('operations_correction_remarks')) {
            Schema::create('operations_correction_remarks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->foreignId('review_cycle_id')->constrained('operations_review_cycles')->cascadeOnDelete();
                $table->unsignedInteger('sequence');
                $table->string('remark_code', 80)->unique();
                $table->string('stage_key', 40);
                $table->string('item_key', 60);
                $table->string('item_label', 255);
                $table->text('issue');
                $table->text('instruction');
                // open (sent to the Designer) | addressed (Designer resubmitted) | resolved (a later cycle was verified)
                $table->string('resolution_status', 20)->default('open');
                $table->dateTime('resolved_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['design_task_id', 'sequence'], 'ops_correction_remarks_task_seq_unique');
            });
        }

        if (! Schema::hasTable('operations_deadline_histories')) {
            Schema::create('operations_deadline_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->foreignId('review_cycle_id')->nullable()->constrained('operations_review_cycles')->nullOnDelete();
                // initial | revision
                $table->string('kind', 20);
                $table->dateTime('previous_deadline_at')->nullable();
                $table->dateTime('deadline_at');
                $table->text('reason')->nullable();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['design_task_id', 'created_at'], 'ops_deadline_histories_task_created_index');
            });
        }

        if (! Schema::hasTable('operations_activity_logs')) {
            Schema::create('operations_activity_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
                $table->foreignId('review_cycle_id')->nullable()->constrained('operations_review_cycles')->nullOnDelete();
                $table->unsignedSmallInteger('cycle_no')->nullable();
                // files | setup | review | correction | rework | approval
                $table->string('category', 20);
                $table->string('event', 60);
                $table->text('description');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_role', 30)->nullable();
                $table->string('stage_key', 40)->nullable();
                $table->string('remark_code', 80)->nullable();
                $table->json('meta')->nullable();
                $table->dateTime('created_at')->useCurrent();

                $table->index(['design_task_id', 'created_at'], 'ops_activity_logs_task_created_index');
            });
        }
    }

    public function down(): void
    {
        // Only the tables this migration created, children first.
        Schema::dropIfExists('operations_activity_logs');
        Schema::dropIfExists('operations_deadline_histories');
        Schema::dropIfExists('operations_correction_remarks');
        Schema::dropIfExists('operations_review_items');
        Schema::dropIfExists('operations_review_stages');
        Schema::dropIfExists('operations_review_cycles');
    }
};
