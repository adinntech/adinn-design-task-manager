<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive: a new table only. One row per Operations rework round: what the Designer sent to BD (answers to the failed
 * checklist items, remarks, files and links at that moment) and BD's verification. The Operations checklist and remarks
 * of the round stay in operations_review_* / operations_correction_remarks. review_cycle_id is unique, so a round can
 * be submitted only once. Files are references to design_tasks.printing_attachments, never copies.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('operations_rework_submissions')) {
            return;
        }

        Schema::create('operations_rework_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('design_task_id')->constrained('design_tasks')->cascadeOnDelete();
            $table->foreignId('review_cycle_id')->unique()->constrained('operations_review_cycles')->cascadeOnDelete();
            $table->unsignedSmallInteger('rework_no'); // 1 = first rework
            $table->json('checklist');
            $table->text('remarks')->nullable();
            $table->json('files');
            $table->json('links')->nullable();
            // The Designer's previous handover (six-stage checklist, Print Details): a new one is made after the rework.
            $table->json('previous_handover')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('submitted_at');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operations_rework_submissions');
    }
};
